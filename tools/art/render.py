#!/usr/bin/env python3
"""Render Windowsill's weather scene art on a ComfyUI box and write the shipped WebP files.

Usage (from the plugin root):
    python3 -I tools/art/render.py --png-dir /abs/scratch/pngs [--comfy http://comfyui:8188]
        [--style realistic|toon] [--only <slug>[,<slug>...]] [--force]

Reads tools/art/scenes.json, submits one Z-Image Turbo job at a time (waiting behind anyone else's queue),
keeps the full-size PNG in --png-dir (never in the repo), writes Assets/art/<style>/<slug>.webp and records each
image's provenance (the exact prompt and seed ComfyUI ran, its prompt id and the WebP's SHA-256) in
Assets/art/manifest.json. Existing WebP files are skipped unless --force.
"""
import argparse
import hashlib
import io
import json
import os
import sys
import time
import urllib.parse
import urllib.request

from PIL import Image

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SPEC = os.path.join(ROOT, 'tools', 'art', 'scenes.json')
ART = os.path.join(ROOT, 'Assets', 'art')
MANIFEST = os.path.join(ART, 'manifest.json')


def graph(spec, prompt, seed, prefix):
    return {
        '1': {'class_type': 'UNETLoader', 'inputs': {'unet_name': spec['model'], 'weight_dtype': 'default'}},
        '2': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': 'qwen_3_4b.safetensors', 'type': 'lumina2', 'device': 'default'}},
        '3': {'class_type': 'VAELoader', 'inputs': {'vae_name': 'ae.safetensors'}},
        '4': {'class_type': 'ModelSamplingAuraFlow', 'inputs': {'model': ['1', 0], 'shift': 3.0}},
        '5': {'class_type': 'CLIPTextEncode', 'inputs': {'clip': ['2', 0], 'text': prompt}},
        '6': {'class_type': 'ConditioningZeroOut', 'inputs': {'conditioning': ['5', 0]}},
        '7': {'class_type': 'EmptySD3LatentImage', 'inputs': {'width': spec['width'], 'height': spec['height'], 'batch_size': 1}},
        '8': {'class_type': 'KSampler', 'inputs': {
            'model': ['4', 0], 'positive': ['5', 0], 'negative': ['6', 0], 'latent_image': ['7', 0],
            'seed': seed, 'steps': spec['steps'], 'cfg': 1.0, 'sampler_name': 'res_multistep',
            'scheduler': 'simple', 'denoise': 1.0}},
        '9': {'class_type': 'VAEDecode', 'inputs': {'samples': ['8', 0], 'vae': ['3', 0]}},
        '10': {'class_type': 'SaveImage', 'inputs': {'images': ['9', 0], 'filename_prefix': prefix}},
    }


def prompt_for(spec, style, scene):
    s = spec['styles'][style]
    weather = scene.get(style + '_weather', scene['weather'])
    return f"{s['prefix']} {spec['setting']}, {weather}. {s['suffix']}"


def get_json(url, data=None):
    req = urllib.request.Request(url, data=None if data is None else json.dumps(data).encode(),
                                 headers={'Content-Type': 'application/json'})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read())


def wait_for_idle(comfy):
    while True:
        q = get_json(comfy + '/queue')
        if not q.get('queue_running') and not q.get('queue_pending'):
            return
        time.sleep(5)


def run_one(comfy, g):
    wait_for_idle(comfy)
    pid = get_json(comfy + '/prompt', {'prompt': g, 'client_id': 'windowsill-art'})['prompt_id']
    while True:
        time.sleep(3)
        h = get_json(comfy + '/history/' + pid)
        if pid in h:
            entry = h[pid]
            if entry.get('status', {}).get('status_str') == 'error':
                raise RuntimeError('ComfyUI job failed: ' + pid)
            for out in entry.get('outputs', {}).values():
                for img in out.get('images', []):
                    q = urllib.parse.urlencode({'filename': img['filename'], 'subfolder': img['subfolder'], 'type': img['type']})
                    with urllib.request.urlopen(comfy + '/view?' + q, timeout=60) as r:
                        return pid, entry['prompt'][2], r.read()
            raise RuntimeError('ComfyUI job has no image: ' + pid)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--comfy', default=os.environ.get('COMFYUI_URL', 'http://comfyui:8188'))
    ap.add_argument('--png-dir', required=True)
    ap.add_argument('--style', choices=['realistic', 'toon'])
    ap.add_argument('--only')
    ap.add_argument('--force', action='store_true')
    a = ap.parse_args()

    spec = json.load(open(SPEC))
    manifest = json.load(open(MANIFEST)) if os.path.exists(MANIFEST) else {'images': {}}
    only = set(a.only.split(',')) if a.only else None
    styles = [a.style] if a.style else list(spec['styles'])
    os.makedirs(a.png_dir, exist_ok=True)

    for style in styles:
        os.makedirs(os.path.join(ART, style), exist_ok=True)
        for scene in spec['scenes']:
            slug = scene['slug']
            if only and slug not in only:
                continue
            webp = os.path.join(ART, style, slug + '.webp')
            if os.path.exists(webp) and not a.force:
                continue
            seed = scene['seed'] + (0 if style == 'realistic' else 100000)
            prompt = prompt_for(spec, style, scene)
            t0 = time.time()
            pid, ran, png = run_one(a.comfy, graph(spec, prompt, seed, f'windowsill/{style}/{slug}'))
            with open(os.path.join(a.png_dir, f'{style}-{slug}.png'), 'wb') as f:
                f.write(png)
            o = spec['output']
            img = Image.open(io.BytesIO(png)).convert('RGB').resize((o['width'], o['height']), Image.LANCZOS)
            img.save(webp, 'WEBP', quality=o['quality'], method=6)
            data = open(webp, 'rb').read()
            # Provenance comes from what ComfyUI ran (its history), never retyped.
            manifest['images'][f'{style}/{slug}'] = {
                'prompt': ran['5']['inputs']['text'],
                'seed': ran['8']['inputs']['seed'],
                'model': ran['1']['inputs']['unet_name'],
                'steps': ran['8']['inputs']['steps'],
                'size': [ran['7']['inputs']['width'], ran['7']['inputs']['height']],
                'prompt_id': pid,
                'sha256': hashlib.sha256(data).hexdigest(),
            }
            manifest['images'] = dict(sorted(manifest['images'].items()))
            with open(MANIFEST, 'w') as f:
                json.dump(manifest, f, indent=1)
                f.write('\n')
            print(f'{style}/{slug} {len(data)} B {time.time() - t0:.0f}s', flush=True)


if __name__ == '__main__':
    sys.exit(main())
