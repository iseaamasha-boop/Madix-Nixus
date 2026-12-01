#!/usr/bin/env node
/*
 * التمرير الناعم في اللوحة (طلب صاحب المشروع 2026-12-02):
 *   node tests/browser/scroll.js http://127.0.0.1:8090 [--theme=light|dark|black]
 * بيانات الدخول: MNX_TENANT (اسم الحساب)، MNX_USER/MNX_PASS (مالك الشبكة).
 *
 * الجوال (390، لمس): كل صفحات القائمة بلا تمدد أفقي وبلا صندوق تمرير داخل الصفحة يحبس الإصبع، والسحب بإصبع يمرّر الصفحة؛
 *   قوائم لوحة التحكم الطويلة: أول ستة عناصر وزر «عرض الكل» يفتحها في مكانها؛
 *   الخريطة: إصبع واحد يمرّر الصفحة (والخريطة ثابتة مع تلميحة)، وإصبعان يحرّكان الخريطة.
 * الكمبيوتر (1280): العجلة فوق الخريطة تمرّر الصفحة، وCtrl مع العجلة يكبّر الخريطة ولا يمرّر الصفحة؛
 *   وقوائم لوحة التحكم بارتفاعها المحدود وتمريرها الداخلي كما كانت.
 */
'use strict';

const { chromium } = require('playwright');

const argv = process.argv.slice(2);
const BASE = (argv.find((a) => /^https?:/.test(a)) || 'http://127.0.0.1:8090').replace(/\/$/, '');
const opt = Object.fromEntries(argv.filter((a) => a.startsWith('--')).map((a) => { const [k, v] = a.slice(2).split('='); return [k, v === undefined ? '1' : v]; }));
const TENANT = process.env.MNX_TENANT || 'demo';
const USER = process.env.MNX_USER || 'owner';
const PASS = process.env.MNX_PASS || 'OwnerPass123';
const THEME = opt.theme || 'light';

let fails = 0;
function ok(cond, msg) {
  if (cond) { console.log('  ✔ ' + msg); } else { fails++; console.log('  ✘ ' + msg); }
}

async function session(browser, w, h, mobile) {
  const ctx = await browser.newContext({ locale: 'ar', viewport: { width: w, height: h }, isMobile: mobile, hasTouch: mobile, colorScheme: THEME === 'light' ? 'light' : 'dark' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(String(e.message || e)));
  await page.goto(BASE + '/' + TENANT + '/login');
  await page.fill('input[name=username]', USER);
  await page.fill('input[name=password]', PASS);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return { ctx, page, errors, cdp: await ctx.newCDPSession(page) };
}

/** سحب بإصبع واحد (أحداث لمس حقيقية) من نقطة إلى أعلى بمقدار dy */
async function drag(cdp, x, y, dy, fingers) {
  const pts = (yy) => (fingers === 2 ? [{ x: x - 50, y: yy, id: 1 }, { x: x + 50, y: yy, id: 2 }] : [{ x, y: yy, id: 1 }]);
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: pts(y) });
  const steps = 12;
  for (let i = 1; i <= steps; i++) { await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: pts(y - (dy * i) / steps) }); }
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
}

/** موضع أول علامتين على الخريطة: يتغير كلاهما بالتحريك، وتتغير المسافة بينهما بالتكبير */
const markersOf = (page) => page.evaluate(() => {
  const m = Array.from(document.querySelectorAll('#net-map .leaflet-marker-icon')).slice(0, 2).map((e) => { const r = e.getBoundingClientRect(); return [r.left + r.width / 2, r.top + r.height / 2]; });
  return m.length === 2 ? { a: m[0], d: Math.hypot(m[0][0] - m[1][0], m[0][1] - m[1][1]) } : null;
});

async function phone(browser) {
  console.log('\n390px touch: no scroll traps, every page scrolls with a finger');
  const s = await session(browser, 390, 844, true);
  const p = s.page;
  const links = Array.from(new Set(await p.$$eval('.sidebar-nav a[href]', (as) => as.map((a) => a.getAttribute('href')))))
    .filter((h) => h && h.startsWith('/') && !/logout|\/print|export|download/.test(h));
  const bad = [];
  for (const href of links) {
    await p.goto(BASE + href, { waitUntil: 'load' }).catch(() => {});
    await p.waitForTimeout(350);
    const r = await p.evaluate(() => {
      const de = document.documentElement;
      const traps = [];
      document.querySelectorAll('body *').forEach((el) => {
        const cs = getComputedStyle(el);
        if (!/(auto|scroll)/.test(cs.overflowY) || cs.visibility === 'hidden' || el.offsetParent === null) { return; }
        if (el.closest('.sidebar, dialog, .chat-log, .cmdk-list, .dropdown-menu')) { return; }
        const b = el.getBoundingClientRect();
        if (el.scrollHeight > el.clientHeight + 20 && el.clientHeight > 200 && b.right > 0 && b.left < innerWidth) { traps.push((el.className || el.tagName) + ' ' + el.clientHeight + '/' + el.scrollHeight); }
      });
      return { over: de.scrollWidth - de.clientWidth, traps, room: de.scrollHeight - innerHeight };
    });
    let moved = null;
    if (r.room > 120) {
      await p.evaluate(() => window.scrollTo(0, 0));
      await drag(s.cdp, 120, 700, 420, 1);
      await p.waitForTimeout(350);
      moved = await p.evaluate(() => window.scrollY);
    }
    if (r.over > 0 || r.traps.length || (moved !== null && moved < 150)) {
      bad.push(href + (r.over > 0 ? ' overflow ' + r.over + 'px' : '') + (r.traps.length ? ' traps ' + r.traps.join(', ') : '') + (moved !== null && moved < 150 ? ' finger scroll ' + moved : ''));
    }
  }
  ok(links.length >= 30, 'pages checked: ' + links.length);
  ok(bad.length === 0, 'no horizontal overflow, no scroll box trapping the finger, every page scrolls ' + bad.join(' | '));

  // لوحة التحكم: قائمة طويلة بأول ستة عناصر وزر «عرض الكل»
  await p.goto(BASE + '/' + TENANT + '/');
  await p.waitForTimeout(500);
  const box = await p.evaluate(() => Array.from(document.querySelectorAll('.scroll-box')).map((b) => ({
    items: b.querySelectorAll(':scope > .list-item').length,
    shown: Array.from(b.querySelectorAll(':scope > .list-item')).filter((li) => li.offsetHeight > 0).length,
    inner: b.scrollHeight > b.clientHeight + 2,
    more: !!(b.nextElementSibling && b.nextElementSibling.classList.contains('scroll-more')),
  })));
  const long = box.find((b) => b.items > 6);
  ok(box.length >= 1 && box.every((b) => !b.inner), 'dashboard lists flow with the page (no inner scroll)');
  if (long) {
    ok(long.shown === 6 && long.more, 'a long list shows its first six items and «show all» (' + long.items + ')');
    const btn = p.locator('.scroll-box + .scroll-more').first();
    await btn.click();
    const opened = await p.evaluate(() => { const b = document.querySelector('.scroll-more').previousElementSibling; return Array.from(b.querySelectorAll(':scope > .list-item')).filter((li) => li.offsetHeight > 0).length; });
    ok(opened === long.items && /عرض أقل/.test(await btn.textContent()), '«show all» opens the whole list in place');
    await btn.click();
    ok(/عرض الكل/.test(await btn.textContent()), '«show less» folds it back');
  } else {
    ok(true, 'no long list on this dashboard');
  }

  // الخريطة: إصبع واحد يمرّر الصفحة والخريطة ثابتة، وإصبعان يحرّكانها
  await p.goto(BASE + '/' + TENANT + '/map');
  await p.waitForSelector('#net-map .leaflet-marker-icon', { timeout: 15000 }).catch(() => {});
  await p.waitForTimeout(800);
  const m0 = await markersOf(p);
  const box0 = await p.$eval('#net-map', (e) => { const r = e.getBoundingClientRect(); return [r.left + r.width / 2, r.top + r.height / 2]; });
  await p.evaluate(() => window.scrollTo(0, 0));
  await drag(s.cdp, box0[0], box0[1] + 120, 260, 1);
  await p.waitForTimeout(300);
  const y1 = await p.evaluate(() => window.scrollY);
  const hint = await p.evaluate(() => { const h = document.querySelector('#net-map .map-hint'); return !!h && h.classList.contains('is-on'); });
  const m1 = await markersOf(p);
  ok(y1 > 100, 'one finger on the map scrolls the page (' + y1 + 'px)');
  ok(m0 && m1 && Math.abs(m1.a[1] + y1 - m0.a[1]) <= 3, 'the map itself stayed put under the finger');
  ok(hint, 'a hint says two fingers move the map');
  await p.evaluate(() => window.scrollTo(0, 0));
  await p.waitForTimeout(300);
  const m2 = await markersOf(p);
  await drag(s.cdp, box0[0], box0[1] + 60, 140, 2);
  await p.waitForTimeout(700);
  const m3 = await markersOf(p);
  const yy = await p.evaluate(() => window.scrollY);
  ok(m2 && m3 && Math.abs(m3.a[1] + yy - m2.a[1]) > 30, 'two fingers move the map (' + (m2 && m3 ? Math.round(m3.a[1] + yy - m2.a[1]) : '?') + 'px)');
  ok(s.errors.length === 0, 'no JavaScript errors ' + s.errors.join(' | '));
  await s.ctx.close();
}

async function desktop(browser) {
  console.log('\n1280px: the wheel scrolls the page over the map; Ctrl + wheel zooms it');
  const s = await session(browser, 1280, 800, false);
  const p = s.page;
  await p.goto(BASE + '/' + TENANT + '/map');
  await p.waitForSelector('#net-map .leaflet-marker-icon', { timeout: 15000 }).catch(() => {});
  await p.waitForTimeout(800);
  const room = await p.evaluate(() => document.documentElement.scrollHeight - innerHeight);
  const c = await p.$eval('#net-map', (e) => { const r = e.getBoundingClientRect(); return [r.left + r.width / 2, r.top + Math.min(r.height / 2, 300)]; });
  await p.mouse.move(c[0], c[1]);
  const d0 = (await markersOf(p) || {}).d;
  await p.mouse.wheel(0, 300);
  await p.waitForTimeout(600);
  const y1 = await p.evaluate(() => window.scrollY);
  const d1 = (await markersOf(p) || {}).d;
  ok(room < 50 || y1 > 50, 'the wheel over the map scrolls the page (' + y1 + 'px of ' + room + ')');
  ok(d0 && d1 && Math.abs(d1 - d0) < 1, 'the wheel alone does not zoom the map');
  await p.evaluate(() => window.scrollTo(0, 0));
  await p.waitForTimeout(300);
  const c2 = await p.$eval('#net-map', (e) => { const r = e.getBoundingClientRect(); return [r.left + r.width / 2, r.top + Math.min(r.height / 2, 300)]; });
  await p.mouse.move(c2[0], c2[1]);
  await p.keyboard.down('Control');
  await p.mouse.wheel(0, -240);
  await p.keyboard.up('Control');
  await p.waitForTimeout(900);
  const d2 = (await markersOf(p) || {}).d;
  const y2 = await p.evaluate(() => window.scrollY);
  ok(d0 && d2 && d2 > d0 * 1.5 && y2 === 0, 'Ctrl + wheel zooms the map in place (' + Math.round(d0 || 0) + ' → ' + Math.round(d2 || 0) + '), the page stays');
  // لوحة التحكم على الكمبيوتر كما كانت: القوائم بارتفاعها المحدود
  await p.goto(BASE + '/' + TENANT + '/');
  await p.waitForTimeout(500);
  const lists = await p.$$eval('.scroll-box', (bs) => bs.map((b) => b.clientHeight));
  ok(lists.length >= 1 && lists.every((h) => h <= 330), 'computer: dashboard lists keep their height (' + lists.join(', ') + ')');
  ok(await p.$$eval('.scroll-more', (b) => b.length) === 0, 'computer: no «show all» buttons');
  ok(s.errors.length === 0, 'no JavaScript errors ' + s.errors.join(' | '));
  await s.ctx.close();
}

(async () => {
  const browser = await chromium.launch({ args: ['--no-proxy-server'] });
  try {
    await phone(browser);
    await desktop(browser);
  } finally {
    await browser.close();
  }
  console.log('\n' + (fails ? fails + ' failed' : 'all passed'));
  process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
