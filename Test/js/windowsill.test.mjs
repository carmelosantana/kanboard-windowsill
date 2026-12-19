import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../Assets/js/windowsill.js', import.meta.url), 'utf8');

const ORIGIN = 'https://kb.example';
const FRESH = '<section class="windowsill" data-windowsill-state="fresh">…</section>';

// A fake element. Live elements throw on innerHTML so any HTML parsing into the page fails the test.
function el({ tag = 'section', classes = ['windowsill'], attrs = {}, forecast = false, live = true } = {}) {
  const node = {
    tag, classes, attrs, children: [], text: null, parentNode: null,
    getAttribute: (k) => (k in attrs ? attrs[k] : null),
    setAttribute: (k, v) => { attrs[k] = String(v); },
    removeAttribute: (k) => { delete attrs[k]; },
    matches: (sel) => sel === 'section.windowsill' && tag === 'section' && classes.includes('windowsill'),
    querySelector: (sel) => (sel === '.windowsill-now' && forecast ? {} : null),
    appendChild(child) { this.children.push(child); child.parentNode = this; return child; },
    set textContent(v) { this.text = v; this.children = []; },
    get textContent() { return this.text; },
  };
  if (live) {
    Object.defineProperty(node, 'innerHTML', { set() { throw new Error('innerHTML must not be assigned on a live element'); } });
  }
  return node;
}

// A fake document. <template> parsing is a lookup: fragments maps response text → top-level elements.
function fakeDoc(elements, fragments = {}) {
  const parent = {
    replaced: [],
    replaceChild(next, old) { this.replaced.push([next, old]); next.parentNode = this; old.parentNode = null; return old; },
  };
  elements.forEach((e) => { e.parentNode = parent; });
  return {
    readyState: 'loading', parent, // defers the automatic run; tests call refreshAll themselves
    location: { href: ORIGIN + '/?controller=DashboardController&action=show', origin: ORIGIN },
    querySelectorAll: (sel) => (sel === '[data-windowsill-refresh]' ? elements.filter((e) => e.getAttribute('data-windowsill-refresh') !== null) : []),
    addEventListener() {},
    createElement(tag) {
      if (tag === 'template') {
        const tpl = { content: { children: [] } };
        Object.defineProperty(tpl, 'innerHTML', {
          set(v) { tpl.content.children = fragments[v] || [el({ tag: 'div', classes: [], live: false })]; },
        });
        return tpl;
      }
      const node = el({ tag, classes: [], live: false });
      return node;
    },
  };
}

function load(doc, extra = {}) {
  const win = {
    fetch() { throw new Error('auto refresh must use the injected fetch in tests'); },
    setTimeout() { throw new Error('no timer expected'); },
    location: doc.location,
    ...extra,
  };
  new Function('window', 'document', src)(win, doc);
  return win.KBWindowsill;
}

const response = (body, extra = {}) => ({ ok: true, redirected: false, text: () => Promise.resolve(body), ...extra });

function recorder(result) {
  const calls = [];
  const fn = (url, opts) => { calls.push([url, opts]); return typeof result === 'function' ? result() : Promise.resolve(result); };
  fn.calls = calls;
  return fn;
}

const pending = (url = '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=t', forecast = false) =>
  el({ attrs: { 'data-windowsill-state': 'pending', 'data-windowsill-refresh': url }, forecast });

test('fetches a same-origin URL once and swaps in the fragment', async () => {
  const widget = pending();
  const fresh = el({ attrs: { 'data-windowsill-state': 'fresh' }, live: false });
  const doc = fakeDoc([widget], { [FRESH]: [fresh] });
  const fetchFn = recorder(response(FRESH));

  await load(doc).refreshAll(doc, fetchFn);

  assert.equal(fetchFn.calls.length, 1);
  assert.equal(fetchFn.calls[0][0], ORIGIN + '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=t');
  assert.equal(fetchFn.calls[0][1].credentials, 'same-origin');
  assert.equal(fetchFn.calls[0][1].headers['X-Requested-With'], 'XMLHttpRequest');
  assert.deepEqual(doc.parent.replaced, [[fresh, widget]]);
});

test('skips a cross-origin URL without fetching', async () => {
  const widget = pending('https://evil.example/x');
  const doc = fakeDoc([widget]);
  const fetchFn = recorder(response(FRESH));

  await load(doc).refreshAll(doc, fetchFn);

  assert.equal(fetchFn.calls.length, 0);
  assert.deepEqual(doc.parent.replaced, []);
});

test('does nothing when no element has the attribute', async () => {
  const doc = fakeDoc([el({ attrs: { 'data-windowsill-state': 'fresh' } })]);
  const fetchFn = recorder(response(FRESH));

  await load(doc).refreshAll(doc, fetchFn);

  assert.equal(fetchFn.calls.length, 0);
});

const LOGIN = '<form method="post" action="/?controller=AuthController&action=check"><input name="username"></form>';
const TWO = FRESH + FRESH;
const failures = {
  'not ok': () => Promise.resolve(response(FRESH, { ok: false, status: 500 })),
  redirected: () => Promise.resolve(response(FRESH, { redirected: true })),
  'a login page': () => Promise.resolve(response(LOGIN)),
  'two sections': () => Promise.resolve(response(TWO)),
  'a rejected fetch': () => Promise.reject(new TypeError('network down')),
};
const fragments = () => ({
  [FRESH]: [el({ live: false })],
  [TWO]: [el({ live: false }), el({ live: false })],
  [LOGIN]: [el({ tag: 'form', classes: [], live: false })],
});

for (const [name, result] of Object.entries(failures)) {
  test(`on ${name} a widget with a forecast keeps it and says it couldn't refresh`, async () => {
    const widget = pending(undefined, true);
    const doc = fakeDoc([widget], fragments());

    await load(doc).refreshAll(doc, recorder(result));

    assert.deepEqual(doc.parent.replaced, []);
    assert.equal(widget.text, null, 'content kept');
    assert.equal(widget.children.length, 1);
    assert.equal(widget.children[0].textContent, "Couldn't refresh.");
  });

  test(`on ${name} a placeholder shows the unavailable text`, async () => {
    const widget = pending();
    const doc = fakeDoc([widget], fragments());

    await load(doc).refreshAll(doc, recorder(result));

    assert.deepEqual(doc.parent.replaced, []);
    assert.equal(widget.text, 'Weather is unavailable right now.');
  });
}

// A fake setTimeout that records timers; the test fires them by hand.
function fakeTimers() {
  const timers = [];
  const setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
  return { timers, setTimeout };
}

const throttled = (n) => `<section class="windowsill" data-windowsill-state="pending" data-windowsill-retry-after="2">${n}</section>`;
const throttledEl = (url) =>
  el({ attrs: { 'data-windowsill-state': 'pending', 'data-windowsill-refresh': url, 'data-windowsill-retry-after': '2' }, live: false });

test('a throttled answer schedules exactly one retry after retry-after seconds', async () => {
  const widget = pending();
  const next = throttledEl('/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=t');
  const fresh = el({ attrs: { 'data-windowsill-state': 'fresh' }, live: false });
  const doc = fakeDoc([widget], { [throttled(1)]: [next], [FRESH]: [fresh] });
  const { timers, setTimeout } = fakeTimers();
  const bodies = [throttled(1), FRESH];
  const fetchFn = recorder(() => Promise.resolve(response(bodies.shift())));

  await load(doc, { setTimeout }).refreshAll(doc, fetchFn);

  assert.equal(timers.length, 1);
  assert.equal(timers[0].ms, 2000);
  assert.deepEqual(doc.parent.replaced, [[next, widget]]);

  await timers[0].fn();
  assert.equal(fetchFn.calls.length, 2);
  assert.deepEqual(doc.parent.replaced[1], [fresh, next]);
  assert.equal(timers.length, 1, 'a fresh answer schedules nothing');
});

test('after two retries a third throttled answer is left alone', async () => {
  const widget = pending();
  const url = '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=t';
  const els = [throttledEl(url), throttledEl(url), throttledEl(url)];
  const doc = fakeDoc([widget], { [throttled(1)]: [els[0]], [throttled(2)]: [els[1]], [throttled(3)]: [els[2]] });
  const { timers, setTimeout } = fakeTimers();
  const bodies = [throttled(1), throttled(2), throttled(3)];
  const fetchFn = recorder(() => Promise.resolve(response(bodies.shift())));

  await load(doc, { setTimeout }).refreshAll(doc, fetchFn);
  assert.equal(timers.length, 1);
  await timers[0].fn();
  assert.equal(timers.length, 2);
  await timers[1].fn();

  assert.equal(fetchFn.calls.length, 3);
  assert.equal(timers.length, 2, 'no third retry');
  assert.deepEqual(doc.parent.replaced[2], [els[2], els[1]]);
});

test('a pending answer without retry-after schedules nothing', async () => {
  const widget = pending();
  const body = '<section class="windowsill" data-windowsill-state="pending">x</section>';
  const doc = fakeDoc([widget], { [body]: [el({ attrs: { 'data-windowsill-state': 'pending', 'data-windowsill-refresh': '/x' }, live: false })] });

  await load(doc).refreshAll(doc, recorder(response(body)));

  assert.equal(doc.parent.replaced.length, 1);
});

// ---- Tabs ----

// A tab-aware fake: a section holding a tablist with buttons and the panels they control.
// Writes to `style` throw, so the script can never set inline styles.
function node(tag, attrs = {}) {
  const n = {
    tag, attrs: { ...attrs }, listeners: {}, children: [], parentNode: null, focused: false,
    getAttribute: (k) => (k in n.attrs ? n.attrs[k] : null),
    setAttribute: (k, v) => { if (k === 'style') throw new Error('style must not be written'); n.attrs[k] = String(v); },
    removeAttribute: (k) => { delete n.attrs[k]; },
    hasAttribute: (k) => k in n.attrs,
    addEventListener: (type, fn) => { (n.listeners[type] = n.listeners[type] || []).push(fn); },
    focus: () => { n.focused = true; },
    matches: (sel) => sel === 'section.windowsill' && tag === 'section',
    dispatch(type, extra = {}) {
      let prevented = false;
      const ev = { type, target: n, key: extra.key, preventDefault: () => { prevented = true; } };
      for (let cur = n; cur; cur = cur.parentNode) (cur.listeners[type] || []).forEach((fn) => fn(ev));
      return prevented;
    },
    append(...kids) { kids.forEach((k) => { k.parentNode = n; n.children.push(k); }); return n; },
    all() { return n.children.flatMap((c) => [c, ...c.all()]); },
    querySelectorAll(sel) {
      const m = sel.match(/^\[role="(\w+)"\]$/);
      return m ? n.all().filter((c) => c.attrs.role === m[1]) : [];
    },
    querySelector(sel) {
      if (sel.startsWith('#')) return n.all().find((c) => c.attrs.id === sel.slice(1)) || null;
      return n.querySelectorAll(sel)[0] || null;
    },
  };
  Object.defineProperty(n, 'style', { get() { throw new Error('style must not be touched'); }, set() { throw new Error('style must not be written'); } });
  return n;
}

const NAMES = ['hourly', 'days', 'almanac'];
function card() {
  const section = node('section', { class: 'windowsill' });
  const list = node('div', { role: 'tablist', hidden: '' });
  const tabs = NAMES.map((name, i) => node('button', {
    role: 'tab', id: `windowsill-tab-${name}`, 'aria-controls': `windowsill-panel-${name}`,
    'aria-selected': i === 0 ? 'true' : 'false', 'data-windowsill-tab': name, ...(i === 0 ? {} : { tabindex: '-1' }),
  }));
  list.append(...tabs);
  const panels = NAMES.map((name) => node('div', { role: 'tabpanel', id: `windowsill-panel-${name}` }));
  section.append(list, ...panels);
  return { section, list, tabs, panels };
}

function memory(initial = {}) {
  const data = { ...initial };
  return { data, getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); } };
}

const tabsApi = () => load(fakeDoc([]));
const selected = ({ tabs }) => tabs.filter((t) => t.attrs['aria-selected'] === 'true').map((t) => t.attrs['data-windowsill-tab']);
const shown = ({ panels }) => panels.filter((p) => !('hidden' in p.attrs)).map((p) => p.attrs.id);

test('binding turns the tabs on and shows only the first panel', () => {
  const c = card();
  tabsApi().bindTabs(c.section, memory());

  assert.ok(c.section.hasAttribute('data-windowsill-tabs'));
  assert.ok(!c.list.hasAttribute('hidden'), 'tablist shown');
  assert.deepEqual(selected(c), ['hourly']);
  assert.deepEqual(shown(c), ['windowsill-panel-hourly']);
});

test('a click selects that tab, hides the other panels and remembers it', () => {
  const c = card();
  const store = memory();
  tabsApi().bindTabs(c.section, store);

  c.tabs[2].dispatch('click');

  assert.deepEqual(selected(c), ['almanac']);
  assert.deepEqual(shown(c), ['windowsill-panel-almanac']);
  assert.equal(c.tabs[2].attrs.tabindex, '0');
  assert.equal(c.tabs[0].attrs.tabindex, '-1');
  assert.equal(store.data['windowsill.tab'], 'almanac');
});

test('arrow keys, Home and End move the selection and focus, wrapping around', () => {
  const c = card();
  tabsApi().bindTabs(c.section, memory());

  assert.ok(c.tabs[0].dispatch('keydown', { key: 'ArrowRight' }), 'handled keys prevent default');
  assert.deepEqual(selected(c), ['days']);
  assert.ok(c.tabs[1].focused);

  c.tabs[1].dispatch('keydown', { key: 'End' });
  assert.deepEqual(selected(c), ['almanac']);
  c.tabs[2].dispatch('keydown', { key: 'ArrowRight' });
  assert.deepEqual(selected(c), ['hourly'], 'wraps to the first');
  c.tabs[0].dispatch('keydown', { key: 'ArrowLeft' });
  assert.deepEqual(selected(c), ['almanac'], 'wraps to the last');
  c.tabs[2].dispatch('keydown', { key: 'Home' });
  assert.deepEqual(selected(c), ['hourly']);

  assert.equal(c.tabs[0].dispatch('keydown', { key: 'a' }), false, 'other keys pass through');
  assert.deepEqual(selected(c), ['hourly']);
});

test('the remembered tab is selected when binding', () => {
  const c = card();
  tabsApi().bindTabs(c.section, memory({ 'windowsill.tab': 'days' }));

  assert.deepEqual(selected(c), ['days']);
  assert.deepEqual(shown(c), ['windowsill-panel-days']);
});

test('a bad stored value is ignored', () => {
  const c = card();
  tabsApi().bindTabs(c.section, memory({ 'windowsill.tab': 'constructor' }));

  assert.deepEqual(selected(c), ['hourly']);
});

test('storage that throws is ignored, and so is no storage', () => {
  const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('quota'); } };
  const c = card();
  tabsApi().bindTabs(c.section, broken);
  c.tabs[1].dispatch('click');
  assert.deepEqual(selected(c), ['days']);

  const d = card();
  tabsApi().bindTabs(d.section, null);
  d.tabs[2].dispatch('click');
  assert.deepEqual(selected(d), ['almanac']);
});

test('binding twice does not double the listeners', () => {
  const c = card();
  const api = tabsApi();
  api.bindTabs(c.section, memory());
  api.bindTabs(c.section, memory());

  assert.equal(c.tabs[0].listeners.click.length, 1);
});

test('a card whose tab has no panel stays as it is', () => {
  const c = card();
  c.section.children.pop(); // drop the almanac panel
  tabsApi().bindTabs(c.section, memory());

  assert.ok(!c.section.hasAttribute('data-windowsill-tabs'));
  assert.ok(c.list.hasAttribute('hidden'));
  assert.equal(shown(c).length, 3, 'no panel hidden');
});

test('a refreshed card gets its tabs bound', async () => {
  const widget = pending();
  const c = card();
  c.section.parentNode = null;
  const doc = fakeDoc([widget], { [FRESH]: [c.section] });

  await load(doc, { localStorage: memory({ 'windowsill.tab': 'almanac' }) }).refreshAll(doc, recorder(response(FRESH)));

  assert.deepEqual(doc.parent.replaced, [[c.section, widget]]);
  assert.ok(c.section.hasAttribute('data-windowsill-tabs'));
  assert.deepEqual(selected(c), ['almanac']);
});

test('the script never writes style', () => {
  assert.doesNotMatch(src, /\.style\b|setAttribute\(\s*['"]style/);
});

test('a first load that fails stops saying the card is busy', async () => {
  const widget = el({ attrs: { 'data-windowsill-state': 'pending', 'data-windowsill-refresh': '/?controller=WindowsillController&action=widget&plugin=Windowsill&csrf_token=t', 'aria-busy': 'true' } });
  const doc = fakeDoc([widget]);

  await load(doc).refreshAll(doc, recorder(() => Promise.reject(new TypeError('network down'))));

  assert.equal(widget.getAttribute('aria-busy'), null);
  assert.equal(widget.textContent, 'Weather is unavailable right now.');
});
