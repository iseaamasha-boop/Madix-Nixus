#!/usr/bin/env node
/*
 * صفحة جهاز MikroTik: أسهم الأقسام وعرض الجوال الكامل (طلب صاحب المشروع 2026-12-01):
 *   node tests/browser/router-tabs.js http://127.0.0.1:8090 [--theme=light|dark|black]
 * بيانات الدخول: MNX_TENANT (اسم الحساب)، MNX_USER/MNX_PASS (مالك الشبكة).
 *
 * 390 و360: سهم «التالي» ظاهر و«السابق» مخفي أول الشريط؛ السهم يحرّك الشريط فقط ولا يفتح قسماً (2026-12-02)،
 *           وفي نهاية الشريط لا سهم تالٍ؛ بطاقات الأرقام واللوحات بعرض الصفحة كلوحة التحكم (16px من الطرفين)،
 *           والجداول في بطاقة واحدة؛ والشريط فوق المحتوى لا يتحرك حين يظهر السهمان؛ بلا تمدد أفقي.
 * 1280: لوحة واحدة بإطارها والأقسام داخلها كما كانت، والسهمان حين لا يتسع الشريط.
 * التبويبات داخل الصفحة ([data-tabs]) تبقى تعمل حين يُلف شريطها بالسهمين.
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
  page.on('console', (m) => { if (m.type() === 'error' && !/ERR_|favicon|status of 4\d\d/.test(m.text())) { errors.push('console: ' + m.text()); } });
  await page.goto(BASE + '/' + TENANT + '/login');
  await page.fill('input[name=username]', USER);
  await page.fill('input[name=password]', PASS);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  await page.evaluate(async (t) => {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const base = document.querySelector('meta[name="base-url"]').content;
    await fetch(base + '/account/theme', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' }, body: JSON.stringify({ theme: t }) });
  }, THEME);
  return { ctx, page, errors };
}

async function firstRouter(page) {
  await page.goto(BASE + '/' + TENANT + '/routers');
  const href = await page.$$eval('a[href]', (as) => as.map((a) => a.getAttribute('href')).find((h) => /\/routers\/\d+$/.test(h || '')));
  return href;
}

const tabState = (page) => page.evaluate(() => {
  const bar = document.querySelector('.router-tabs .tabs-bar');
  const prev = bar.querySelector('[data-tabs-prev]'), next = bar.querySelector('[data-tabs-next]');
  const tabs = Array.from(bar.querySelectorAll('.tab'));
  const active = bar.querySelector('.tab.is-active');
  const g = bar.querySelector('.tabs').getBoundingClientRect(), a = active.getBoundingClientRect();
  return {
    prev: !prev.hidden, next: !next.hidden, index: tabs.indexOf(active), count: tabs.length, label: active.textContent.trim(),
    activeVisible: a.left >= g.left - 1 && a.right <= g.right + 1, overflow: bar.querySelector('.tabs').scrollWidth > bar.querySelector('.tabs').clientWidth + 1,
  };
});

async function phone(browser, w) {
  console.log('\n' + w + 'px: sections arrows and full width');
  const s = await session(browser, w, 800, true);
  const p = s.page;
  const href = await firstRouter(p);
  ok(!!href, 'a MikroTik device to open: ' + href);
  await p.goto(BASE + href);
  await p.waitForTimeout(400);
  let st = await tabState(p);
  ok(st.overflow && st.next && !st.prev && st.index === 0, 'first section: next arrow shown, previous hidden');
  ok(st.count >= 10, 'all sections in the strip (' + st.count + ')');
  // المحتوى بعرض الصفحة: بطاقات الأرقام كلوحة التحكم
  const geo = await p.evaluate(() => {
    const vw = document.documentElement.clientWidth;
    const stats = document.querySelector('.router-tab-body .stats').getBoundingClientRect();
    const outer = getComputedStyle(document.querySelector('.router-tabs'));
    const panel = document.querySelector('.router-tab-body .grid .panel');
    const pr = panel ? panel.getBoundingClientRect() : null;
    return { vw, left: stats.left, right: vw - stats.right, border: outer.borderTopWidth, bg: outer.backgroundColor, shadow: outer.boxShadow, pl: pr ? pr.left : null, pr: pr ? vw - pr.right : null, sw: document.documentElement.scrollWidth };
  });
  ok(Math.abs(geo.left - 16) <= 1 && Math.abs(geo.right - 16) <= 1, 'number cards span the page like the dashboard (' + Math.round(geo.left) + ' / ' + Math.round(geo.right) + ')');
  ok(geo.pl !== null && Math.abs(geo.pl - 16) <= 1 && Math.abs(geo.pr - 16) <= 1, 'panels span the page (' + geo.pl + ' / ' + geo.pr + ')');
  ok(geo.border === '0px' && /rgba\(0, 0, 0, 0\)|transparent/.test(geo.bg) && geo.shadow === 'none', 'no frame around the sections on the phone');
  ok(geo.sw <= geo.vw, 'no horizontal overflow');
  // لوحة التحكم للمقارنة
  const dash = await (async () => { await p.goto(BASE + '/' + TENANT + '/'); const r = await p.$eval('.stats', (e) => { const b = e.getBoundingClientRect(); return [b.left, document.documentElement.clientWidth - b.right]; }); return r; })();
  ok(Math.abs(dash[0] - geo.left) <= 1 && Math.abs(dash[1] - geo.right) <= 1, 'same width as the dashboard cards (' + dash.map(Math.round).join(' / ') + ')');
  await p.goto(BASE + href);
  await p.waitForTimeout(300);
  // السهم يحرّك الشريط فقط: لا ينتقل إلى قسم ولا يغيّر القسم المفتوح (طلب صاحب المشروع 2026-12-02)
  const y0 = await p.$eval('.router-tabs .tabs', (e) => e.getBoundingClientRect().top);
  const url0 = p.url();
  const firstLeft = () => p.$eval('.router-tabs .tab', (t) => Math.round(t.getBoundingClientRect().left));
  const x0 = await firstLeft();
  let navigated = false;
  const onNav = (f) => { if (f === p.mainFrame()) { navigated = true; } };
  p.on('framenavigated', onNav);
  await p.click('.router-tabs [data-tabs-next]');
  await p.waitForTimeout(700);
  st = await tabState(p);
  const x1 = await firstLeft();
  ok(!navigated && p.url() === url0 && st.index === 0, 'next arrow does not open a section (still: ' + st.label + ')');
  ok(x1 !== x0, 'next arrow moved the strip (' + x0 + ' → ' + x1 + ')');
  ok(st.prev, 'the previous arrow appears once the strip has moved');
  ok(Math.abs((await p.$eval('.router-tabs .tabs', (e) => e.getBoundingClientRect().top)) - y0) <= 1, 'the strip did not move up or down');
  // حتى نهاية الشريط: يختفي سهم «التالي»
  for (let i = 0; i < 8 && (await tabState(p)).next; i++) {
    await p.click('.router-tabs [data-tabs-next]');
    await p.waitForTimeout(500);
  }
  st = await tabState(p);
  ok(!st.next && st.prev && st.index === 0 && !navigated, 'end of the strip: no next arrow, still the same section');
  // «السابق» يعيد الشريط إلى أوله
  for (let i = 0; i < 8 && (await tabState(p)).prev; i++) {
    await p.click('.router-tabs [data-tabs-prev]');
    await p.waitForTimeout(500);
  }
  st = await tabState(p);
  ok(!st.prev && st.next && st.index === 0 && Math.abs((await firstLeft()) - x0) <= 2 && !navigated, 'previous arrow brings the strip back, no section opened');
  p.off('framenavigated', onNav);
  // اختيار قسم بالنقر عليه ما زال يفتحه
  await Promise.all([p.waitForNavigation(), p.click('.router-tabs .tab:nth-child(2)')]);
  st = await tabState(p);
  ok(/tab=hotspot/.test(p.url()) && st.index === 1 && st.activeVisible, 'a tapped section still opens: ' + st.label);
  // جدول في بطاقة واحدة
  await p.goto(BASE + href + '?tab=active');
  await p.waitForTimeout(500);
  const card = await p.evaluate(() => { const b = document.querySelector('.router-tab-body'); const c = getComputedStyle(b); const r = b.getBoundingClientRect(); return { cls: b.className, border: c.borderTopWidth, left: r.left, right: document.documentElement.clientWidth - r.right }; });
  ok(/panel/.test(card.cls) && card.border !== '0px' && Math.abs(card.left - 16) <= 1, 'tables in one card at the page edge');
  // القسم الأخير
  const last = await p.$$eval('.router-tabs .tab', (t) => t[t.length - 1].getAttribute('href'));
  await p.goto(BASE + last);
  await p.waitForTimeout(400);
  st = await tabState(p);
  ok(st.index === st.count - 1 && st.prev && !st.next && st.activeVisible, 'last section: no next arrow, the section in view');
  ok(s.errors.length === 0, 'no JavaScript errors ' + s.errors.join(' | '));
  await s.ctx.close();
}

async function desktop(browser) {
  console.log('\n1280px: one panel with the sections as before');
  const s = await session(browser, 1280, 900, false);
  const p = s.page;
  const href = await firstRouter(p);
  await p.goto(BASE + href);
  await p.waitForTimeout(400);
  const look = await p.evaluate(() => {
    const outer = getComputedStyle(document.querySelector('.router-tabs'));
    const inner = getComputedStyle(document.querySelector('.router-tab-body'));
    return { outer: outer.borderTopWidth, innerBorder: inner.borderTopWidth };
  });
  ok(look.outer !== '0px' && look.innerBorder === '0px', 'framed panel, no frame inside it');
  const st = await tabState(p);
  ok(!st.overflow ? !st.next && !st.prev : st.next, 'arrows only when the strip does not fit (' + (st.overflow ? 'does not fit' : 'fits') + ')');
  await p.goto(BASE + href + '?tab=active');
  const inner = await p.evaluate(() => getComputedStyle(document.querySelector('.router-tab-body')).borderTopWidth);
  ok(inner === '0px', 'table section: no second frame on the computer');
  ok(s.errors.length === 0, 'no JavaScript errors ' + s.errors.join(' | '));
  await s.ctx.close();
}

async function inPage(browser) {
  console.log('\nin-page tabs keep working inside the arrows strip');
  const s = await session(browser, 360, 800, true);
  const p = s.page;
  await p.goto(BASE + '/' + TENANT + '/hotspot');
  await p.waitForTimeout(400);
  const res = await p.evaluate(() => {
    const g = document.querySelector('[data-tabs]');
    if (!g) { return null; }
    // شريط ضيق: يُلف بالسهمين، والتبويب الثاني يُظهر لوحته
    g.style.maxWidth = '120px';
    window.dispatchEvent(new Event('resize'));
    return true;
  });
  if (res === null) { ok(true, 'no in-page tabs on this page'); await s.ctx.close(); return; }
  await p.waitForTimeout(400);
  const wrapped = await p.evaluate(() => !!document.querySelector('[data-tabs]').closest('.tabs-bar'));
  ok(wrapped, 'a narrow in-page strip gets the arrows');
  const before = await p.evaluate(() => { const a = document.querySelector('[data-tabs] .tab.is-active'); return a ? a.getAttribute('data-tab') : ''; });
  const nextVisible = await p.evaluate(() => { const b = document.querySelector('[data-tabs]').closest('.tabs-bar').querySelector('[data-tabs-next]'); return b && !b.hidden; });
  if (nextVisible) {
    const sl = () => p.evaluate(() => Math.round(document.querySelector('[data-tabs]').scrollLeft));
    const s0 = await sl();
    await p.click('[data-tabs-next]');
    await p.waitForTimeout(600);
    const after = await p.evaluate(() => {
      const a = document.querySelector('[data-tabs] .tab.is-active');
      return a ? a.getAttribute('data-tab') : '';
    });
    ok(after === before && (await sl()) !== s0, 'the next arrow moves the in-page strip without switching the tab (' + before + ')');
    // النقر على تبويب ما زال يبدّله ويُظهر لوحته
    const other = await p.evaluate(() => { const t = Array.from(document.querySelectorAll('[data-tabs] .tab')).find((x) => !x.classList.contains('is-active')); return t ? t.getAttribute('data-tab') : ''; });
    if (other) {
      await p.click('[data-tabs] .tab[data-tab="' + other + '"]');
      await p.waitForTimeout(300);
      const shown = await p.evaluate((n) => { const panel = document.querySelector('[data-tab-panel="' + n + '"]'); return !!panel && panel.classList.contains('is-active'); }, other);
      ok(shown, 'a tapped in-page tab still shows its panel (' + other + ')');
    }
  } else {
    ok(true, 'single in-page tab');
  }
  ok(s.errors.length === 0, 'no JavaScript errors ' + s.errors.join(' | '));
  await s.ctx.close();
}

(async () => {
  const browser = await chromium.launch({ args: ['--no-proxy-server'] });
  try {
    await phone(browser, 390);
    await phone(browser, 360);
    await desktop(browser);
    await inPage(browser);
  } finally {
    await browser.close();
  }
  console.log('\n' + (fails ? fails + ' failed' : 'all passed'));
  process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
