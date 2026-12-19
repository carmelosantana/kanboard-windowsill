// Windowsill live check: one run per stack, every spec flow a browser can see (F1–F7, F9) plus F10 over JSON-RPC.
//   docker compose -f Windowsill/Test/e2e/docker-compose.e2e.yml up -d
//   PLAYWRIGHT=~/.claude/render-harness/node_modules/playwright \
//     node Windowsill/Test/e2e/windowsill-e2e.mjs harbor <out-dir>    # :8094, Windowsill + Harbor
//     node Windowsill/Test/e2e/windowsill-e2e.mjs bare <out-dir>      # :8095, Windowsill alone
// Exit 0: every check passed. 1: a check failed (listed). 3: the stack was already seeded (use a fresh one).
// People and places are made up; the weather is real (Open-Meteo), so values differ run to run, never the checks.
import { createRequire } from 'node:module';
import { spawnSync } from 'node:child_process';
import { mkdirSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { dockerSqlite, tableCounts } from '../../../scripts/e2e/clean-seed.mjs';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');

const STACKS = {
  harbor: { port: 8094, container: 'kb-e2e-windowsill', harbor: true },
  bare: { port: 8095, container: 'kb-e2e-windowsill-bare', harbor: false },
};
const mode = process.argv[2];
const out = process.argv[3];
if (!STACKS[mode] || !out) {
  console.error('usage: windowsill-e2e.mjs harbor|bare <out-dir>');
  process.exit(2);
}
const { port, container, harbor } = STACKS[mode];
const BASE = `http://localhost:${port}`;
const sql = dockerSqlite(container);
mkdirSync(out, { recursive: true });

const PEOPLE = {
  alice: { password: 'e2e-alice-pass', place: 'Berlin', units: 'metric' },
  bob: { password: 'e2e-bob-pass', place: 'Boston', units: 'us' },
};
const DESKTOP = { width: 1280, height: 800 };
const PHONE = { width: 375, height: 812 };
const SETTINGS = '/?controller=WindowsillController&action=settings&plugin=Windowsill';

const failures = [];
const passed = [];
function check(name, ok, detail = '') {
  (ok ? passed : failures).push(ok ? name : `${name}${detail ? `: ${detail}` : ''}`);
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${!ok && detail ? ` — ${detail}` : ''}`);
}

async function rpc(method, params, user = 'jsonrpc', password = appToken()) {
  const res = await fetch(`${BASE}/jsonrpc.php`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Authorization: 'Basic ' + Buffer.from(`${user}:${password}`).toString('base64') },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
  });
  return { status: res.status, body: await res.json().catch(() => null) };
}
function appToken() {
  return sql("SELECT value FROM settings WHERE option = 'api_token'")[0].value;
}

// ---- Seed (made-up people) ----
const TABLES = ['users', 'user_has_metadata', 'windowsill_cache'];
if (Number(sql("SELECT COUNT(*) AS n FROM users WHERE username = 'alice'")[0].n) > 0) {
  console.error('stack already seeded: bring it down with down -v and up again');
  process.exit(3);
}
sql("INSERT OR REPLACE INTO settings (option, value) VALUES ('application_url', ?)", [`${BASE}/`]);
for (const [username, p] of Object.entries(PEOPLE)) {
  const r = await rpc('createUser', { username, password: p.password, name: username[0].toUpperCase() + username.slice(1) + ' Example' });
  if (!(r.body?.result > 0)) throw new Error(`createUser ${username}: ${JSON.stringify(r.body)}`);
}
console.log('seeded: ' + JSON.stringify(tableCounts(sql, TABLES)));

const setTheme = (username, theme) => sql('UPDATE users SET theme = ? WHERE username = ?', [theme, username]);
const expectedScene = (code, isDay) => {
  const r = spawnSync('docker', ['exec', '-i', container, 'php', '-r',
    `require '/var/www/app/plugins/Windowsill/Model/WeatherCodes.php'; echo \\Kanboard\\Plugin\\Windowsill\\Model\\WeatherCodes::scene((int) $argv[1], (bool) $argv[2]);`,
    String(code), isDay ? '1' : '0'], { encoding: 'utf8' });
  return r.stdout.trim();
};

const browser = await chromium.launch();
const consoleErrors = [];

async function session(username, viewport = DESKTOP, options = {}) {
  const context = await browser.newContext({ viewport, ...options });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(`${username}: ${m.text()}`); });
  page.on('pageerror', (e) => consoleErrors.push(`${username}: ${e.message}`));
  await page.goto(`${BASE}/?controller=AuthController&action=login`);
  await page.fill('input[name="username"]', username);
  await page.fill('input[name="password"]', PEOPLE[username].password);
  await Promise.all([page.waitForNavigation(), page.click('button[type="submit"], input[type="submit"]')]);
  return { context, page };
}

async function dashboard(page) {
  await page.goto(`${BASE}/?controller=DashboardController&action=show`);
  await page.waitForSelector('section.windowsill[data-windowsill-state="fresh"], section.windowsill[data-windowsill-state="unavailable"]', { timeout: 45000 });
  await page.waitForLoadState('networkidle');
}

async function shot(page, name, full = false) {
  const png = join(out, `${name}.png`);
  if (full) await page.screenshot({ path: png, fullPage: true });
  else await page.locator('section.windowsill').screenshot({ path: png });
  const webp = join(out, `${name}.webp`);
  spawnSync('convert', [png, '-strip', '-quality', '80', webp]);
  unlinkSync(png);
  return webp;
}

// ---- F7 first half: pick a place through the settings page ----
async function pickPlace(page, username) {
  const p = PEOPLE[username];
  await page.goto(BASE + SETTINGS);
  await page.fill('input[name="q"]', p.place);
  await Promise.all([page.waitForNavigation(), page.click('form:has(input[name="q"]) button[type="submit"]')]);
  const pick = page.locator('[data-part="record"] form').first();
  await pick.locator('select[name="units"]').selectOption(p.units);
  await Promise.all([page.waitForNavigation(), pick.locator('button[type="submit"]').click()]);
}

async function setArt(page, art) {
  await page.goto(BASE + SETTINGS);
  await page.selectOption('select[name="art"]', art);
  await Promise.all([page.waitForNavigation(), page.click('form[data-settings-form] [data-slot="save-bar"] button[type="submit"]')]);
}

// ---- Alice: metric, Realistic ----
const alice = await session('alice');
await pickPlace(alice.page, 'alice');
const artSelect = await alice.page.locator('select[name="art"]').inputValue();
check('F7 card art defaults to Realistic', artSelect === 'realistic', artSelect);
check('F7 settings label targets the art select', await alice.page.locator('label[for="form-art"]').count() === 1);
await alice.page.locator('[data-slot="settings-page"]').screenshot({ path: join(out, 'settings.png') });
spawnSync('convert', [join(out, 'settings.png'), '-strip', '-quality', '80', join(out, `${mode}-settings.webp`)]);
unlinkSync(join(out, 'settings.png'));

await dashboard(alice.page);
const card = alice.page.locator('section.windowsill');
check('dashboard card is fresh after the JS refresh', await card.getAttribute('data-windowsill-state') === 'fresh');

// F10 over JSON-RPC, with alice's own API token.
const aliceToken = 'e2e' + 'a'.repeat(57);
sql("UPDATE users SET api_access_token = ? WHERE username = 'alice'", [aliceToken]);
const mine = await rpc('getMyWeather', [], 'alice', aliceToken);
const weather = mine.body?.result;
check('F10 getMyWeather keys', JSON.stringify(Object.keys(weather ?? {})) === JSON.stringify(['state', 'label', 'units', 'art', 'fetched_at', 'forecast', 'almanac']), JSON.stringify(mine.body).slice(0, 200));
check('F10 no coordinates', !/"lat"|"lon"|latitude|longitude/.test(JSON.stringify(weather)));
check('F10 own data', weather?.label?.startsWith('Berlin') && weather?.units === 'metric', weather?.label);
const app = await rpc('getMyWeather', []);
check('F10 application token refused', !!app.body?.error || app.status === 401 || app.status === 403, JSON.stringify(app.body).slice(0, 120));

// F1: header art matches the current weather, glass panels, today bar.
const current = weather.forecast.current;
const scene = expectedScene(current.code, current.is_day);
const heroSrc = await card.locator('img.windowsill-hero-art').getAttribute('src');
check('F1 hero art is the current scene in Realistic', heroSrc?.endsWith(`Assets/art/realistic/${scene}.webp`), `${heroSrc} vs ${scene}`);
check('F1 hero art loaded', await card.locator('img.windowsill-hero-art').evaluate((i) => i.complete && i.naturalWidth === 1200));
check('F1 place, temperature (°C), condition, feels like', await card.locator('.windowsill-label').innerText() !== ''
  && /°C$/.test(await card.locator('.windowsill-temp').innerText())
  && (await card.locator('.windowsill-condition').innerText()).length > 0
  && /^Feels like -?\d+°$/.test(await card.locator('.windowsill-feels').innerText()));
check('F1 today bar has a marker', await card.locator('.windowsill-today .windowsill-range-marker').count() === 1);
const glass = await card.locator('.windowsill-now').evaluate((e) => getComputedStyle(e).backdropFilter);
check('F1 glass panel blurs over art', glass !== 'none' && glass !== '', glass);

// F2: gauges.
const gaugeValue = (g) => card.locator(`[data-windowsill-gauge="${g}"] .windowsill-gauge-value`).innerText();
check('F2 humidity ring', /^\d+%$/.test(await gaugeValue('humidity')));
check('F2 UV ring with a level', /^(\d+|—)$/.test(await gaugeValue('uv')));
const aqiLabel = await card.locator('[data-windowsill-gauge="aqi"] .windowsill-gauge-label').innerText();
check('F2/F8 AQI is the European scale for metric with a category', /^European AQI · \S/.test(aqiLabel) || (await gaugeValue('aqi')) === '—', aqiLabel);
check('F2/F8 wind in km/h', / km\/h$/.test(await gaugeValue('wind')));
check('F2 daylight bar', await card.locator('[data-windowsill-gauge="daylight"] [data-slot="progress-track"]').count() === 1);
const rings = await card.locator('.windowsill-ring:not(.windowsill-ring-plain)').evaluateAll((els) => els.map((e) => getComputedStyle(e, '::before').backgroundImage));
check('F2 rings draw (conic gradient)', rings.length === 3 && rings.every((b) => b.includes('conic-gradient')), rings.join(' | ').slice(0, 160));

// F3: hourly.
const hourTimes = await card.locator('.windowsill-hour-time').allInnerTexts();
check('F3 24 hours, starting now', hourTimes.length === 24 && hourTimes[0] === 'Now', `${hourTimes.length} ${hourTimes[0]}`);
check('F3/F8 24-hour times for metric', hourTimes.slice(1).every((t) => /^\d{2}:00$/.test(t)), hourTimes.slice(1, 4).join(','));

// F6: tabs.
check('F6 tab strip shown, hourly selected', await card.locator('[role="tablist"]').isVisible()
  && await card.locator('#windowsill-tab-hourly').getAttribute('aria-selected') === 'true');
check('F6 only the hourly panel shows', await card.locator('#windowsill-panel-hourly').isVisible()
  && !(await card.locator('#windowsill-panel-days').isVisible()) && !(await card.locator('#windowsill-panel-almanac').isVisible()));
await shot(alice.page, `${mode}-desktop-light-hourly`);

await card.locator('#windowsill-tab-days').click();
check('F6 a click shows 7 days', await card.locator('#windowsill-panel-days').isVisible() && !(await card.locator('#windowsill-panel-hourly').isVisible()));
// F4: 7 days.
const days = card.locator('.windowsill-day');
check('F4 seven days from today', await days.count() === 7 && await days.first().locator('.windowsill-day-name').innerText() === 'Today');
const dayArt = await card.locator('img.windowsill-day-art').evaluateAll((els) => els.map((e) => e.getAttribute('src')));
check('F4 each day has faint Realistic art', dayArt.length === 7 && dayArt.every((s) => /Assets\/art\/realistic\/[a-z-]+\.webp$/.test(s)));
const fills = await card.locator('.windowsill-range-fill').evaluateAll((els) => els.map((e) => e.getAttribute('style')));
check('F4 range bars on one scale', fills.length === 7 && fills.every((s) => /^--from: \d+%; --to: \d+%$/.test(s)), fills[0]);
await shot(alice.page, `${mode}-desktop-light-days`);

await card.locator('#windowsill-tab-days').press('ArrowRight');
check('F6 arrow key moves to Almanac', await card.locator('#windowsill-tab-almanac').getAttribute('aria-selected') === 'true'
  && await alice.page.evaluate(() => document.activeElement?.id) === 'windowsill-tab-almanac');
// F5: almanac.
const ago = await card.locator('tr[data-windowsill-ago]').evaluateAll((rows) => rows.map((r) => [r.dataset.windowsillAgo, r.innerText.replace(/\s+/g, ' ').trim()]));
check('F5 four past years', ago.map((r) => r[0]).join(',') === '1,10,50,100', JSON.stringify(ago));
check('F5 100 years ago says records start in 1940', /Records start in 1940/.test(ago.find((r) => r[0] === '100')?.[1] ?? ''));
check('F5 past years show a high and a difference', ago.slice(0, 3).every((r) => /-?\d+° -?\d+° (?:[+−]\d+°|±0°)$/.test(r[1]) || /— —/.test(r[1])), JSON.stringify(ago.slice(0, 3)));
check('F5 today row', await card.locator('tr.windowsill-almanac-today').count() === 1);
await shot(alice.page, `${mode}-desktop-light-almanac`);

await alice.page.reload();
await alice.page.waitForSelector('section.windowsill[data-windowsill-tabs]');
check('F6 the last tab is remembered after a reload', await alice.page.locator('#windowsill-tab-almanac').getAttribute('aria-selected') === 'true');
await alice.page.locator('#windowsill-tab-hourly').click();

// Matrix: desktop and phone, light and dark.
for (const [vname, viewport] of [['desktop', DESKTOP], ['phone', PHONE]]) {
  for (const theme of ['light', 'dark']) {
    setTheme('alice', theme);
    const s = await session('alice', viewport);
    await dashboard(s.page);
    const overflow = await s.page.evaluate(() => document.scrollingElement.scrollWidth - window.innerWidth);
    check(`${vname} ${theme}: no sideways page scroll`, overflow <= 0, `${overflow}px`);
    if (vname === 'phone') {
      const hours = s.page.locator('.windowsill-hours');
      check(`F3 phone ${theme}: hours scroll sideways inside the card`, await hours.evaluate((e) => e.scrollWidth > e.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(e).overflowX)));
    }
    await shot(s.page, `${mode}-${vname}-${theme}`, vname === 'phone');
    await s.context.close();
  }
}
setTheme('alice', 'light');

// F9: reduced transparency gives solid panels; reduced motion turns transitions off.
{
  const s = await session('alice');
  const cdp = await s.context.newCDPSession(s.page);
  await cdp.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-transparency', value: 'reduce' }, { name: 'prefers-reduced-motion', value: 'reduce' }] });
  await dashboard(s.page);
  const solid = await s.page.locator('.windowsill-now').evaluate((e) => [getComputedStyle(e).backdropFilter, getComputedStyle(e).backgroundColor]);
  check('F9 reduced transparency: no blur, opaque panel', solid[0] === 'none' && !/rgba\([^)]*, 0(\.\d+)?\)$/.test(solid[1]), solid.join(' '));
  const motion = await s.page.locator('#windowsill-tab-days').evaluate((e) => getComputedStyle(e).transitionDuration);
  check('F9 reduced motion: no transitions', motion.split(',').every((d) => parseFloat(d) <= 0.01), motion);
  await shot(s.page, `${mode}-desktop-reduced-transparency`);
  await s.context.close();
}

// F6: without JavaScript every panel shows and the tab strip stays hidden.
{
  const s = await session('alice', DESKTOP, { javaScriptEnabled: false });
  await s.page.goto(`${BASE}/?controller=DashboardController&action=show`);
  const c = s.page.locator('section.windowsill');
  check('F6 no JS: all three panels show', await c.locator('#windowsill-panel-hourly').isVisible()
    && await c.locator('#windowsill-panel-days').isVisible() && await c.locator('#windowsill-panel-almanac').isVisible());
  check('F6 no JS: tab strip hidden', !(await c.locator('[role="tablist"]').isVisible()));
  await shot(s.page, `${mode}-desktop-nojs`);
  await s.context.close();
}

// F7: None gives a plain card; per user.
await setArt(alice.page, 'none');
await dashboard(alice.page);
check('F7 None: no art, no glass blur', await card.locator('img.windowsill-hero-art, img.windowsill-day-art').count() === 0
  && await card.getAttribute('data-windowsill-art') === 'none'
  && await card.locator('.windowsill-now').evaluate((e) => getComputedStyle(e).backdropFilter) === 'none');
check('F7 None: icons still show', await card.locator('img.windowsill-icon-now').count() === 1);
await shot(alice.page, `${mode}-desktop-light-none`);
await alice.context.close();

// ---- Bob: US units, Toon, dark ----
setTheme('bob', 'dark');
const bob = await session('bob');
await pickPlace(bob.page, 'bob');
await setArt(bob.page, 'toon');
await dashboard(bob.page);
const bcard = bob.page.locator('section.windowsill');
check('F7 Toon art for bob', /Assets\/art\/toon\/[a-z-]+\.webp$/.test(await bcard.locator('img.windowsill-hero-art').getAttribute('src') ?? ''));
check('F7 per user: alice stays None', sql("SELECT value FROM user_has_metadata m JOIN users u ON u.id = m.user_id WHERE u.username = 'alice' AND m.name = 'windowsill_art'")[0]?.value === 'none');
check('F8 US: °F and mph', /°F$/.test(await bcard.locator('.windowsill-temp').innerText()) && / mph$/.test(await bcard.locator('[data-windowsill-gauge="wind"] .windowsill-gauge-value').innerText()));
const bobHours = await bcard.locator('.windowsill-hour-time').allInnerTexts();
check('F3/F8 12-hour times for US', bobHours.slice(1).every((t) => /^\d{1,2} (AM|PM)$/.test(t)), bobHours.slice(1, 4).join(','));
const bobDaylight = await bcard.locator('.windowsill-daylight-labels').innerText();
check('F8 US: sunrise and sunset on the 12-hour clock', /\d{1,2}:\d{2} AM[\s\S]*\d{1,2}:\d{2} PM/.test(bobDaylight), bobDaylight.replace(/\s+/g, ' '));
const bobAqi = await bcard.locator('[data-windowsill-gauge="aqi"] .windowsill-gauge-label').innerText();
check('F8 US AQI for US units', /^US AQI · \S/.test(bobAqi) || (await bcard.locator('[data-windowsill-gauge="aqi"] .windowsill-gauge-value').innerText()) === '—', bobAqi);
await shot(bob.page, `${mode}-desktop-dark-toon`);
await bob.context.close();

// Harbor on or off.
{
  const s = await session('bob');
  const loaded = await s.page.evaluate(() => [...document.styleSheets].map((x) => x.href || '').filter((h) => /Harbor/i.test(h)).length);
  check(harbor ? 'F9 Harbor CSS present' : 'F9 bare: no Harbor CSS', harbor ? loaded > 0 : loaded === 0, String(loaded));
  await s.context.close();
}

const pluginErrors = consoleErrors.filter((e) => !/favicon/i.test(e));
check('no console errors', pluginErrors.length === 0, pluginErrors.slice(0, 5).join(' | '));

await browser.close();
console.log(`\n${mode}: ${passed.length} passed, ${failures.length} failed`);
if (failures.length) {
  console.log(failures.map((f) => ' - ' + f).join('\n'));
  process.exit(1);
}
