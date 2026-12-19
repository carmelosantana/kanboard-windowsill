"""Check the Windowsill icon inventory and its static SVG subset."""
import re
import xml.etree.ElementTree as ET
from pathlib import Path

ICONS = Path(__file__).resolve().parents[2] / "Assets" / "icons"
NAMES = """
clear-day clear-night mainly-clear-day mainly-clear-night partly-cloudy-day
partly-cloudy-night overcast fog rime-fog drizzle freezing-drizzle rain rain-heavy
freezing-rain snow snow-heavy snow-grains showers-day showers-night snow-showers
thunder thunder-hail unknown humidity wind uv aqi sunrise sunset thermometer umbrella
""".split()
SVG = "{http://www.w3.org/2000/svg}"
ROOT = {"viewBox": "0 0 64 64", "width": "64", "height": "64"}
ELEMENTS = set("""
svg defs g path rect circle ellipse line polygon polyline linearGradient
radialGradient stop clipPath filter feGaussianBlur
""".split())
ATTRIBUTES = set("""
id viewBox width height x y x1 y1 x2 y2 cx cy r rx ry fx fy d points
fill fill-opacity fill-rule stroke stroke-width stroke-linecap stroke-linejoin
stroke-opacity opacity transform offset stop-color stop-opacity gradientUnits
gradientTransform clip-path clip-rule filter stdDeviation
""".split())


def check(path):
    try:
        data = path.read_bytes()
        if len(data) >= 6000:
            yield f"{len(data)} bytes (must be under 6000)"
        source = data.decode("utf-8")
        if "<!" in source or "<?" in source:
            yield "declarations and processing instructions are not allowed"
            return
        root = ET.fromstring(source)
    except (ET.ParseError, UnicodeError, OSError) as error:
        yield str(error)
        return
    if root.tag != SVG + "svg" or root.attrib != ROOT:
        yield "expected a 64x64 SVG with viewBox=\"0 0 64 64\""
    ids = set()
    refs = set()
    if len(list(root.iter(SVG + "feGaussianBlur"))) > 1:
        yield "more than one blur"
    for node in root.iter():
        tag = node.tag.removeprefix(SVG)
        if node.tag != SVG + tag or tag not in ELEMENTS:
            yield f"forbidden element {tag}"
        if (node.text or "").strip() or (node.tail or "").strip():
            yield "unexpected text content"
        for key, value in node.items():
            if key not in ATTRIBUTES:
                yield f"forbidden attribute {key}"
            elif key == "id":
                if not value.startswith(path.stem + "-") or value in ids:
                    yield f"invalid or duplicate id {value}"
                ids.add(value)
            elif key in {"fill", "stroke", "clip-path", "filter", "stop-color"}:
                ref = re.fullmatch(r"url\(#([\w.-]+)\)", value)
                if ref:
                    refs.add(ref[1])
                elif not re.fullmatch(r"#[0-9a-fA-F]{3,8}|none|white|black", value):
                    yield f"expected a color or local reference in {key}={value}"
            elif re.search(r"url\s*\(|@import|://", value, re.I):
                yield f"unexpected reference in {key}"
    for ref in sorted(refs - ids):
        yield f"missing local id {ref}"


def main():
    files = {path.stem: path for path in ICONS.glob("*.svg")}
    errors = [f"missing {name}.svg" for name in NAMES if name not in files]
    for name in sorted(files):
        if name not in NAMES:
            errors.append(f"unexpected {name}.svg")
        errors.extend(f"{name}.svg: {issue}" for issue in check(files[name]))
    if errors:
        print("\n".join(errors))
        return 1
    print(f"OK: {len(files)} SVG icons")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
