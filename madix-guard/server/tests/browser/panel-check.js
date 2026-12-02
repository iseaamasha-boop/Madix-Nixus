// Usage: start the panel (see tests/browser/README) then: node tests/browser/panel-check.js OUTPUT_DIR
// End-to-end check of the panel in Chromium: login, settings, add device, real phone pairing, map, commands.
const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = process.env.GUARD_URL || 'http://127.0.0.1:8090';
const OUT = process.argv[2];
const SERVER = path.resolve(__dirname, '..', '..');
const env = { ...process.env, PHONE_STATE: path.join(OUT, 'phone.json') };
const phone = (...args) => execFileSync('php', [path.join(SERVER, 'tests/sim/phone.php'), ...args], { env, encoding: 'utf8' }).trim();

(async () => {
  const browser = await chromium.launch();
  const problems = [];
  const tile = require('fs').readFileSync(path.join(__dirname, 'tile.png'));
  const context = await browser.newContext({ viewport: { width: 1360, height: 900 }, deviceScaleFactor: 1, locale: 'ar' });
  // Map tile servers are unreachable from this sandbox: serve a plain grid tile instead.
  await context.route(/tile\.openstreetmap\.org|arcgisonline\.com/, (route) => route.fulfill({ status: 200, contentType: 'image/png', body: tile }));
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') problems.push('console: ' + m.text()); });
  page.on('pageerror', (e) => problems.push('pageerror: ' + e.message));
  page.on('response', (r) => { if (r.status() >= 500) problems.push('HTTP ' + r.status() + ' ' + r.url()); });

  // login
  await page.goto(BASE + '/login');
  await page.screenshot({ path: path.join(OUT, '01-login.png') });
  await page.fill('#username', 'owner');
  await page.fill('#password', 'wrong-password');
  await page.click('button[type=submit]');
  const err = await page.textContent('.flash.error');
  if (!err.includes('غير صحيحة')) problems.push('wrong password message missing');
  await page.fill('#username', 'owner');
  await page.fill('#password', 'Test-Pass-2026!');
  await page.click('button[type=submit]');
  await page.waitForURL(BASE + '/');
  await page.screenshot({ path: path.join(OUT, '02-dashboard-empty.png'), fullPage: true });

  // settings: PINs and alerts
  await page.goto(BASE + '/settings');
  await page.fill('#f-owner_pin', '482913');
  await page.fill('#f-owner_pin_confirm', '482913');
  await page.fill('#f-sms_code', '7391');
  await page.click('#pins button[type=submit]');
  if (!(await page.textContent('.flash')).includes('حُفظت الرموز')) problems.push('pins not saved: ' + await page.textContent('.flash'));
  await page.fill('#f-trusted', '+970599000001\n0598000002');
  await page.fill('#f-lock_message', 'هذا الجوال مسروق ومراقب. أعده مقابل مكافأة.');
  await page.fill('#f-contact_number', '+970599000001');
  await page.click('#alerts button[type=submit]');
  if (!(await page.textContent('.flash')).includes('حُفظت إعدادات التنبيه')) problems.push('alerts not saved');
  await page.screenshot({ path: path.join(OUT, '03-settings.png'), fullPage: true });

  // add device
  await page.goto(BASE + '/');
  await page.fill('#dev-name', 'الجوال الثاني');
  await page.click('#add button[type=submit]');
  await page.waitForSelector('#pair .qr svg');
  const code = (await page.textContent('.code-big')).replace(/[^A-Z0-9]/g, '');
  await page.screenshot({ path: path.join(OUT, '04-pairing.png'), fullPage: true });

  // a pretend phone pairs over HTTP and reports
  console.log(phone('pair', BASE, code));
  console.log(phone('trail', BASE, '40'));
  console.log(phone('photo', BASE));

  const devUrl = page.url().split('#')[0];
  await page.goto(devUrl);
  await page.waitForTimeout(2500);
  if (await page.$('#pair')) problems.push('pairing card still shown after pairing');
  if (!(await page.textContent('#prot-title + ul')).includes('مالك الجهاز')) problems.push('protection list missing');
  const count = await page.textContent('[data-live="count"]');
  if (count.trim() !== '40') problems.push('map points: ' + count);
  await page.screenshot({ path: path.join(OUT, '05-device.png'), fullPage: true });

  // command buttons (sent in the background) and the phone picks them up
  await page.click('form:has(input[name=type][value=locate]) button');
  await page.waitForSelector('.toast:not([hidden])');
  const toast = await page.textContent('.toast');
  if (!toast.includes('أُرسل أمر')) problems.push('toast: ' + toast);
  await page.click('form:has(input[name=type][value=alarm]):has(input[name=seconds]) button');
  page.once('dialog', (d) => d.accept());
  await page.click('form:has(input[value=silent]) button');
  await page.waitForTimeout(700);
  const polled = phone('poll', BASE);
  console.log(polled);
  if (!polled.includes('locate') || !polled.includes('alarm') || !polled.includes('mode')) problems.push('phone did not get the commands: ' + polled);

  // a wrong owner PIN on a dangerous command is refused
  await page.click('#danger-cmds summary');
  await page.fill('#pin-wipe', '000000');
  page.once('dialog', (d) => d.accept());
  await page.click('form:has(input[value=wipe]) button.danger');
  await page.waitForTimeout(700);
  const t2 = await page.textContent('.toast');
  if (!t2.includes('رمز المالك غير صحيح')) problems.push('wrong PIN toast: ' + t2);

  await page.goto(devUrl);
  await page.waitForTimeout(2000);
  await page.screenshot({ path: path.join(OUT, '06-device-after-commands.png'), fullPage: true });

  await page.goto(BASE + '/commands');
  await page.screenshot({ path: path.join(OUT, '07-commands.png'), fullPage: true });
  await page.goto(BASE + '/');
  await page.screenshot({ path: path.join(OUT, '08-dashboard.png'), fullPage: true });

  // dark mode and phone width
  const dark = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: 'dark', deviceScaleFactor: 1, storageState: await context.storageState() });
  await dark.route(/tile\.openstreetmap\.org|arcgisonline\.com/, (route) => route.fulfill({ status: 200, contentType: 'image/png', body: tile }));
  const p2 = await dark.newPage();
  p2.on('pageerror', (e) => problems.push('dark pageerror: ' + e.message));
  await p2.goto(devUrl);
  await p2.waitForTimeout(2000);
  if (!(await p2.textContent('#prot-title + ul')).includes('مالك الجهاز')) problems.push('status lost after an empty sync');
  await p2.screenshot({ path: path.join(OUT, '09-device-dark-mobile.png'), fullPage: true });
  const overflow = await p2.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  if (overflow > 1) problems.push('horizontal scroll on phone width: ' + overflow + 'px');
  await p2.goto(BASE + '/commands');
  await p2.screenshot({ path: path.join(OUT, '10-commands-dark-mobile.png'), fullPage: true });
  const overflow2 = await p2.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  if (overflow2 > 1) problems.push('commands page horizontal scroll: ' + overflow2 + 'px');

  // logout
  await page.click('.nav form button');
  await page.waitForURL(BASE + '/login');
  const after = await page.goto(BASE + '/');
  if (!page.url().endsWith('/login')) problems.push('still logged in after logout');

  await browser.close();
  const tileNoise = (p) => /tile\.openstreetmap|arcgisonline|ERR_TUNNEL|net::ERR/.test(p);
  const real = problems.filter((p) => !tileNoise(p));
  console.log('ignored (map tiles unreachable from this sandbox): ' + (problems.length - real.length));
  require('fs').writeFileSync(path.join(OUT, 'problems.txt'), problems.join('\n'));
  if (real.length) { console.log('PROBLEMS:\n' + real.map((p) => p.split('\n')[0]).join('\n')); process.exit(1); }
  console.log('panel check: OK');
})().catch((e) => { console.error(e); process.exit(1); });
