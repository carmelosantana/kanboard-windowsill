import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../Assets/js/windowsill-settings.js', import.meta.url), 'utf8');

const ORIGIN = 'https://kb.example';
const SEARCH = '/?controller=WindowsillController&action=search&plugin=Windowsill';
const INVALID = 'Enter 2 to 100 characters.';

// A small fake DOM: attributes, a tree, listeners and the few selector forms the script uses
// (tag, [attr], [attr="value"], descendant). Assigning innerHTML on any of its elements throws.
function matchCompound(node, compound) {
  const m = compound.match(/^([a-z]+)?((?:\[[^\]]+\])*)$/);
  if (!m) {
    throw new Error('selector not supported by the fake DOM: ' + compound);
  }
  if (m[1] && node.tag !== m[1]) {
    return false;
  }
  for (const [, key, , value] of m[2].matchAll(/\[([^\]=]+)(="([^"]*)")?\]/g)) {
    if (!(key in node.attrs) || (value !== undefined && node.attrs[key] !== value)) {
      return false;
    }
  }
  return true;
}

function matches(node, selector) {
  const parts = selector.trim().split(/\s+/);
  if (!matchCompound(node, parts.at(-1))) {
    return false;
  }
  let ancestor = node.parentNode;
  for (let i = parts.length - 2; i >= 0; i--) {
    while (ancestor && !(ancestor.attrs && matchCompound(ancestor, parts[i]))) {
      ancestor = ancestor.parentNode;
    }
    if (!ancestor) {
      return false;
    }
    ancestor = ancestor.parentNode;
  }
  return true;
}

function descendants(node) {
  return node.children.flatMap((child) => [child, ...descendants(child)]);
}

let focused = null;

function h(tag, attrs = {}, content = []) {
  const node = {
    tag, attrs: { ...attrs }, children: [], parentNode: null, listeners: {}, text: '', submitted: 0, disabled: false,
    value: attrs.value ?? '',
    getAttribute(key) { return key in this.attrs ? this.attrs[key] : null; },
    setAttribute(key, value) { this.attrs[key] = String(value); },
    removeAttribute(key) { delete this.attrs[key]; },
    hasAttribute(key) { return key in this.attrs; },
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); },
    dispatch(type) {
      const event = { type, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
      (this.listeners[type] || []).forEach((fn) => fn(event));
      return event;
    },
    focus() { focused = this; },
    submit() { this.submitted++; },
    matches(selector) { return matches(this, selector); },
    querySelectorAll(selector) { return descendants(this).filter((n) => matches(n, selector)); },
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; },
    replaceChild(next, old) {
      this.children[this.children.indexOf(old)] = next;
      next.parentNode = this;
      old.parentNode = null;
      return old;
    },
    get textContent() { return this.text; },
    set textContent(value) { this.text = String(value); },
  };
  Object.defineProperty(node, 'innerHTML', { set() { throw new Error('innerHTML must not be assigned on a page element'); } });
  if (typeof content === 'string') {
    node.text = content;
  } else {
    content.forEach((child) => { node.children.push(child); child.parentNode = node; });
  }
  return node;
}

function pickForm(name) {
  return h('form', { method: 'post', action: '/?controller=WindowsillController&action=save&plugin=Windowsill' }, [
    h('input', { type: 'hidden', name: 'csrf_token', value: 'tok' }),
    h('input', { type: 'hidden', name: 'name', value: name }),
    h('button', { type: 'submit', 'data-windowsill-busy-label': 'Saving…' }, 'Use this place'),
  ]);
}

// The section as Template/settings/search.php renders it.
function searchSection({ query = '', error = null, places = null, action = SEARCH } = {}) {
  const kids = [
    h('form', { 'data-part': 'body', method: 'post', action, 'data-windowsill-invalid': INVALID }, [
      h('input', { type: 'hidden', name: 'csrf_token', value: 'tok' }),
      h('input', {
        type: 'text', name: 'q', id: 'form-q', value: query,
        'aria-describedby': 'windowsill-search-desc' + (error ? ' windowsill-search-error' : ''),
        ...(error ? { 'aria-invalid': 'true' } : {}),
      }),
      h('p', { 'data-part': 'error', id: 'windowsill-search-error', ...(error ? {} : { hidden: '' }) }, error || ''),
      h('button', { type: 'submit', 'data-windowsill-busy-label': 'Searching…' }, 'Search'),
    ]),
  ];
  if (places !== null) {
    kids.push(h('div', { 'data-part': 'body', 'data-windowsill-results': '' }, [
      h('p', { role: 'status', tabindex: '-1' }, places.length + ' places'),
      ...places.map(pickForm),
    ]));
  }
  return h('section', { 'data-slot': 'settings-section', 'data-windowsill-search': '' }, kids);
}

// A page holding the section. <template> parsing is a lookup: fragments maps response text to top-level elements.
function page(section, fragments = {}) {
  focused = null;
  const root = h('div', { 'data-slot': 'settings-page' }, [section]);
  const doc = {
    readyState: 'loading', root,
    location: { href: ORIGIN + '/?controller=WindowsillController&action=settings&plugin=Windowsill', origin: ORIGIN },
    addEventListener() {},
    querySelectorAll: (selector) => root.querySelectorAll(selector),
    createElement(tag) {
      assert.equal(tag, 'template');
      const tpl = { content: { children: [] } };
      Object.defineProperty(tpl, 'innerHTML', { set(text) { tpl.content.children = fragments[text] || [h('div')]; } });
      return tpl;
    },
  };
  return doc;
}

function load(doc) {
  const win = { location: doc.location, addEventListener() {}, fetch() { throw new Error('tests inject fetch'); } };
  new Function('window', 'document', src)(win, doc);
  return win.KBWindowsillSettings;
}

const response = (body, extra = {}) => ({ ok: true, redirected: false, text: () => Promise.resolve(body), ...extra });
const settle = () => new Promise((resolve) => setImmediate(resolve));

function recorder(result) {
  const calls = [];
  const fn = (url, options) => { calls.push([url, options]); return typeof result === 'function' ? result() : Promise.resolve(result); };
  fn.calls = calls;
  return fn;
}

const parts = (section) => ({
  form: section.querySelector('form[data-part="body"]'),
  input: section.querySelector('input[name="q"]'),
  error: section.querySelector('[data-part="error"]'),
  button: section.querySelector('button[type="submit"]'),
});

test('a search posts the form token and text to the form action, as a scripted same-origin request', async () => {
  const section = searchSection({ query: ' Berlin ' });
  const doc = page(section);
  const fetchFn = recorder(response('ANSWER'));
  load(doc).bindSearch(doc, section, fetchFn);

  const event = parts(section).form.dispatch('submit');
  await settle();

  assert.equal(event.defaultPrevented, true);
  assert.equal(fetchFn.calls.length, 1);
  const [url, options] = fetchFn.calls[0];
  assert.equal(url, ORIGIN + SEARCH);
  assert.equal(options.method, 'POST');
  assert.equal(options.credentials, 'same-origin');
  assert.equal(options.headers['X-Requested-With'], 'XMLHttpRequest');
  assert.equal(options.body.toString(), new URLSearchParams({ csrf_token: 'tok', q: ' Berlin ' }).toString());
});

test('the button says it is searching and a second submit sends nothing more', async () => {
  const section = searchSection({ query: 'Berlin' });
  const doc = page(section);
  let finish;
  const fetchFn = recorder(() => new Promise((resolve) => { finish = resolve; }));
  load(doc).bindSearch(doc, section, fetchFn);
  const { form, button } = parts(section);

  form.dispatch('submit');
  assert.equal(button.textContent, 'Searching…');
  assert.equal(button.disabled, true);
  assert.equal(button.getAttribute('aria-busy'), 'true');
  assert.equal(section.getAttribute('aria-busy'), 'true');
  await settle(); // the request itself leaves on the next tick

  const again = form.dispatch('submit');
  assert.equal(again.defaultPrevented, true);
  assert.equal(fetchFn.calls.length, 1);
  finish(response('ANSWER'));
  await settle();
});

test('the answer replaces the section, focus lands on the count and the new form searches again', async () => {
  const section = searchSection({ query: 'Berlin' });
  const fresh = searchSection({ query: 'Berlin', places: ['Berlin', 'Bernau'] });
  const doc = page(section, { ANSWER: [fresh] });
  const fetchFn = recorder(response('ANSWER'));
  const api = load(doc);
  api.bindSearch(doc, section, fetchFn);

  parts(section).form.dispatch('submit');
  await settle();

  assert.deepEqual(doc.root.children, [fresh]);
  assert.equal(focused, fresh.querySelector('[data-windowsill-results] [role="status"]'));
  parts(fresh).form.dispatch('submit');
  await settle();
  assert.equal(fetchFn.calls.length, 2);
});

test('places in the answer guard against a double click', async () => {
  const section = searchSection({ query: 'Berlin' });
  const fresh = searchSection({ query: 'Berlin', places: ['Berlin'] });
  const doc = page(section, { ANSWER: [fresh] });
  load(doc).bindSearch(doc, section, recorder(response('ANSWER')));
  parts(section).form.dispatch('submit');
  await settle();

  const pick = fresh.querySelector('[data-windowsill-results] form');
  const first = pick.dispatch('submit');
  const second = pick.dispatch('submit');

  assert.equal(first.defaultPrevented, false, 'the first click posts the form as the browser would');
  assert.equal(second.defaultPrevented, true);
  assert.equal(pick.querySelector('button[type="submit"]').textContent, 'Saving…');
});

test('an answer with an error puts focus back in the field', async () => {
  const section = searchSection({ query: 'Berlin' });
  const fresh = searchSection({ query: 'Berlin', error: 'Too many searches. Try again in a minute.' });
  const doc = page(section, { ANSWER: [fresh] });
  load(doc).bindSearch(doc, section, recorder(response('ANSWER')));

  parts(section).form.dispatch('submit');
  await settle();

  assert.deepEqual(doc.root.children, [fresh]);
  assert.equal(focused, parts(fresh).input);
});

for (const [name, typed] of Object.entries({ empty: '', 'one letter': 'a', 'only spaces': '    ', 'too long': 'x'.repeat(101) })) {
  test(`text that cannot be searched (${name}) never leaves the page and says why on the field`, async () => {
    const section = searchSection({ query: typed });
    const doc = page(section);
    const fetchFn = recorder(response('ANSWER'));
    load(doc).bindSearch(doc, section, fetchFn);
    const { form, input, error } = parts(section);

    const event = form.dispatch('submit');
    await settle();

    assert.equal(event.defaultPrevented, true);
    assert.equal(fetchFn.calls.length, 0);
    assert.equal(form.submitted, 0);
    assert.equal(error.textContent, INVALID);
    assert.equal(error.hasAttribute('hidden'), false);
    assert.equal(input.getAttribute('aria-invalid'), 'true');
    assert.equal(input.getAttribute('aria-describedby'), 'windowsill-search-desc windowsill-search-error');
    assert.equal(focused, input);
  });
}

test('typing clears the error', () => {
  const section = searchSection({ query: 'a', error: INVALID });
  const doc = page(section);
  load(doc).bindSearch(doc, section, recorder(response('ANSWER')));
  const { input, error } = parts(section);

  input.value = 'ab';
  input.dispatch('input');

  assert.equal(input.hasAttribute('aria-invalid'), false);
  assert.equal(input.getAttribute('aria-describedby'), 'windowsill-search-desc');
  assert.equal(error.hasAttribute('hidden'), true);
  assert.equal(error.textContent, '');
});

const failures = {
  'not ok': () => Promise.resolve(response('ANSWER', { ok: false, status: 403 })),
  redirected: () => Promise.resolve(response('ANSWER', { redirected: true })),
  'a page that is not the search section': () => Promise.resolve(response('LOGIN')),
  'two sections': () => Promise.resolve(response('TWO')),
  'a rejected fetch': () => Promise.reject(new TypeError('network down')),
  'a throwing fetch': () => { throw new Error('blocked'); },
};

for (const [name, result] of Object.entries(failures)) {
  test(`when the scripted search fails (${name}) the form is posted the ordinary way, once`, async () => {
    const section = searchSection({ query: 'Berlin' });
    const two = [searchSection(), searchSection()];
    const doc = page(section, { LOGIN: [h('form', { action: '/login' })], TWO: two });
    load(doc).bindSearch(doc, section, recorder(result));
    const { form } = parts(section);

    form.dispatch('submit');
    await settle();

    assert.equal(form.submitted, 1);
    assert.deepEqual(doc.root.children, [section], 'the page is left for the browser to replace');
  });
}

test('a form that would post to another origin is left to the browser', async () => {
  const section = searchSection({ query: 'Berlin', action: 'https://evil.example/search' });
  const doc = page(section);
  const fetchFn = recorder(response('ANSWER'));
  load(doc).bindSearch(doc, section, fetchFn);

  const event = parts(section).form.dispatch('submit');
  await settle();

  assert.equal(event.defaultPrevented, false);
  assert.equal(fetchFn.calls.length, 0);
});

test('a busy form shows its busy label, refuses a second submit and is released when the page is shown again', () => {
  const form = pickForm('Berlin');
  const doc = page(h('section', {}, [form]));
  const api = load(doc);
  const button = form.querySelector('button[type="submit"]');
  api.bindBusy(form);

  assert.equal(form.dispatch('submit').defaultPrevented, false);
  assert.equal(button.textContent, 'Saving…');
  assert.equal(button.getAttribute('aria-busy'), 'true');
  assert.equal(form.dispatch('submit').defaultPrevented, true);

  api.release(doc);
  assert.equal(button.textContent, 'Use this place');
  assert.equal(button.hasAttribute('aria-busy'), false);
  assert.equal(form.dispatch('submit').defaultPrevented, false);
});

test('binding a form twice still marks it busy once', () => {
  const form = pickForm('Berlin');
  const doc = page(h('section', {}, [form]));
  const api = load(doc);
  api.bindBusy(form);
  api.bindBusy(form);

  assert.equal(form.dispatch('submit').defaultPrevented, false);
});

test('the script only parses into a detached template and stays on its own origin', () => {
  assert.equal((src.match(/innerHTML\s*=/g) || []).length, 1);
  assert.match(src, /tpl\.innerHTML\s*=/);
  assert.doesNotMatch(src, /\b(eval|document\.write|insertAdjacentHTML|outerHTML)\b/);
  assert.doesNotMatch(src, /\.style\b/);
  assert.match(src, /location\.origin/);
});
