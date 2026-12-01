// Checks the hotspot pages in a real browser (Playwright + Chromium):
//   behaviour: CHAP / PAP login, Arabic digits, saved cards (save, quick login, delete, undo, failed card),
//              tabs, copy, live status, logout confirmation, countdowns, translated router errors
//   layout:    no horizontal scroll, no overlapping or clipped items at 320–438 px wide
//   node tools/test.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');
const crypto = require('crypto');
const OUT = path.join(os.tmpdir(), 'madix-wifi-test');
execFileSync(process.execPath, [path.join(__dirname, 'preview.js'), OUT], { stdio: 'ignore' });
const TYPES = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'application/javascript', '.woff2': 'font/woff2', '.svg': 'image/svg+xml' };
const server = http.createServer((req, res) => {
  const f = path.join(OUT, decodeURIComponent(req.url.split('?')[0]).replace(/\.\.+/g, ''));
  fs.readFile(f, (e, data) => {
    if (e) { res.writeHead(404); return res.end('not found'); }
    res.writeHead(200, { 'Content-Type': TYPES[path.extname(f)] || 'application/octet-stream' });
    res.end(data);
  });
});

async function behaviour(BASE) {
  let pass = 0, fail = 0;
  function ok(cond, msg) { if (cond) { pass++; console.log('  ok  ' + msg); } else { fail++; console.log('  FAIL ' + msg); } }
  function md5(s) { return crypto.createHash('md5').update(Buffer.from(s, 'latin1')).digest('hex'); }

  const b = await chromium.launch();
  const ctx = await b.newContext({ viewport: { width: 375, height: 700 }, hasTouch: true, isMobile: true });
  const errors = [];
  let posted = null;
  await ctx.route('**/login.html', async (route) => {
    const r = route.request();
    if (r.method() === 'POST') { posted = new URLSearchParams(r.postData() || ''); return route.fulfill({ status: 200, contentType: 'text/html', body: '<html><body>posted</body></html>' }); }
    return route.continue();
  });
  const p = await ctx.newPage();
  p.on('pageerror', (e) => errors.push(e.message));

  console.log('login page');
  await p.goto(BASE + '/login.html');
  await p.evaluate(() => localStorage.clear());
  await p.reload();
  ok(await p.isHidden('#cards-n'), 'badge hidden with no saved cards');
  // empty username -> no submit, alert + shake
  await p.click('#go');
  await p.waitForTimeout(200);
  ok(posted === null, 'empty username does not submit');
  ok(await p.isVisible('#alert'), 'alert shown for empty username');
  ok((await p.getAttribute('.field', 'class')).includes('bad'), 'username field marked');
  // show / hide password
  await p.fill('#password', 'pw1');
  await p.click('#eye');
  ok((await p.getAttribute('#password', 'type')) === 'text', 'eye shows password');
  await p.click('#eye');
  ok((await p.getAttribute('#password', 'type')) === 'password', 'eye hides password again');
  // CHAP login with Arabic-Indic digits typed
  await p.fill('#username', '١٢٣٤٥٦٧٨٩');
  await p.fill('#password', '٤٢');
  await Promise.all([p.waitForURL('**/login.html'), p.click('#go')]);
  const chapId = String.fromCharCode(0o371), chal = String.fromCharCode(0o123, 0o045, 0o377);
  ok(posted && posted.get('username') === '123456789', 'Arabic digits converted, username sent: ' + (posted && posted.get('username')));
  ok(posted && posted.get('password') === md5(chapId + '42' + chal), 'CHAP password = md5(chap-id + password + challenge)');
  ok(posted && posted.get('dst') === 'http://example.com/', 'dst sent');

  console.log('alogin saves the card');
  await p.goto(BASE + '/alogin.html');
  const cards = await p.evaluate(() => JSON.parse(localStorage.getItem('madix.cards')));
  ok(cards && cards.length === 1 && cards[0].u === '123456789' && cards[0].n === 1 && cards[0].p === '42', 'card saved after successful login');
  ok((await p.textContent('#cd')) === '3', 'countdown starts at 3');
  await p.waitForURL('**/status.html', { timeout: 6000 });
  ok(true, 'alogin redirects to status page');

  console.log('status page');
  const up1 = await p.textContent('#v-up');
  await p.waitForTimeout(2100);
  const up2 = await p.textContent('#v-up');
  ok(up1 !== up2, 'uptime ticks: ' + up1 + ' -> ' + up2);
  const left = await p.textContent('#h-left');
  ok(/^\d\d:\d\d:\d\d$/.test(left), 'hero countdown format ' + left);
  ok((await p.textContent('#h-total')) === '1.42 KB', 'total usage 641+809 B = 1.42 KB');
  ok((await p.textContent('#v-down')) === '809 B' && (await p.textContent('#v-upl')) === '641 B', 'download = bytes-out, upload = bytes-in');
  ok(/^ينتهي الاتصال الساعة \d+:\d\d (ص|م)$/.test(await p.textContent('#h-end')), 'expiry time: ' + await p.textContent('#h-end'));
  // copy IP row
  await p.click('.row[data-copy="10.220.0.252"]');
  await p.waitForTimeout(300);
  ok((await p.textContent('#toast')).includes('تم نسخ عنوان IP'), 'tap on IP row copies it');
  // background refresh keeps working
  await p.evaluate(() => { window.__r = 0; });
  // logout with confirmation
  await p.click('#logout');
  await p.waitForTimeout(500);
  ok((await p.getAttribute('#sheet-logout', 'class')).includes('open'), 'logout asks for confirmation');
  await p.click('#sheet-logout [data-close].btn');
  await p.waitForTimeout(500);
  ok(!(await p.getAttribute('#sheet-logout', 'class')).includes('open'), 'cancel closes the sheet');
  await p.click('#logout');
  await p.waitForTimeout(450);
  await Promise.all([p.waitForURL(/logout\.html\?erase-cookie=on/), p.click('#logout-yes')]);
  ok(true, 'confirm goes to logout with erase-cookie=on');

  console.log('logout page');
  ok(await p.isVisible('#sum'), 'session summary shown');
  ok((await p.textContent('#sum-time')) === '1h24m37s', 'session time ' + await p.textContent('#sum-time'));
  await p.waitForURL('**/login.html', { timeout: 7000 });
  ok(true, 'logout redirects to login after countdown');

  console.log('saved cards');
  ok((await p.textContent('#cards-n')) === '1' && !(await p.isHidden('#cards-n')), 'badge shows 1');
  await p.click('#open-cards');
  await p.waitForTimeout(500);
  ok((await p.locator('.citem').count()) === 1, 'one card in the sheet');
  ok((await p.textContent('.citem .cmeta')).includes('كلمة المرور: ••••••••'), 'card with password is marked');
  // delete + undo
  await p.click('.citem .del');
  await p.waitForTimeout(400);
  ok((await p.locator('.citem').count()) === 0, 'card deleted');
  ok((await p.isHidden('#cards-n')), 'badge hidden after delete');
  await p.click('#toast button');
  await p.waitForTimeout(300);
  ok((await p.locator('.citem').count()) === 1, 'undo brings the card back');
  // quick login from the sheet
  posted = null;
  await Promise.all([p.waitForURL('**/login.html'), p.click('.citem .go')]);
  ok(posted && posted.get('username') === '123456789' && posted.get('password') === md5(chapId + '42' + chal), 'quick login sends the saved card with CHAP');

  console.log('failed login marks the card');
  await p.goto(BASE + '/login-error.html');
  // the pending card from the quick login failed with "invalid username or password"
  const c2 = await p.evaluate(() => JSON.parse(localStorage.getItem('madix.cards')));
  ok(c2[0].s === 'invalid', 'card marked invalid after the router error');
  ok((await p.textContent('#alert-text')).includes('غير صحيحة'), 'English router error shown in Arabic');

  console.log('tabs');
  await p.goto(BASE + '/login.html');
  await p.click('.tab[data-tab="info"]');
  await p.waitForTimeout(300);
  ok(p.url().endsWith('#info') && await p.isVisible('#view-info') && await p.isHidden('#view-home'), 'info tab');
  await p.goBack();
  await p.waitForTimeout(300);
  ok(await p.isVisible('#view-home') && await p.isHidden('#view-info'), 'back button returns to home');
  await p.click('.tab[data-tab="info"]');
  await p.click('.tab[data-tab="home"]');
  await p.waitForTimeout(300);
  ok(await p.isVisible('#view-home'), 'home tab');
  await p.click('.tab[data-tab="info"]');
  await p.click('[data-copy="0595679770"] >> nth=0');
  await p.waitForTimeout(300);
  ok((await p.textContent('#toast')).includes('تم نسخ الرقم'), 'copy number shows toast');
  ok((await p.getAttribute('a[href^="tel:"]', 'href')) === 'tel:+970595679770', 'call link');
  ok((await p.getAttribute('a[href*="wa.me"]', 'href')) === 'https://wa.me/970595679770', 'WhatsApp link');

  console.log('PAP (no CHAP)');
  posted = null;
  await p.goto(BASE + '/login-pap.html');
  await p.fill('#username', 'abc');
  await p.fill('#password', 'secret');
  await Promise.all([p.waitForURL('**/login.html'), p.click('#go')]);
  ok(posted && posted.get('username') === 'abc' && posted.get('password') === 'secret', 'PAP sends the password as typed');

  console.log('remember off');
  await p.goto(BASE + '/login.html');
  await p.evaluate(() => localStorage.clear());
  await p.reload();
  await p.click('.check');
  await p.fill('#username', '555');
  await Promise.all([p.waitForURL('**/login.html'), p.click('#go')]);
  await p.goto(BASE + '/alogin.html');
  ok(!(await p.evaluate(() => localStorage.getItem('madix.cards'))), 'card not saved when "save" is off');
  await p.goto(BASE + '/login.html');
  ok(!(await p.isChecked('#remember')), 'remember choice kept');

  console.log('error page');
  await p.goto(BASE + '/error.html');
  ok((await p.textContent('#msg')) === 'انتهى الوقت المتاح لهذه البطاقة.', 'error page translated');

  console.log(errors.length ? 'PAGE ERRORS: ' + errors.join(' | ') : 'no page errors');
  console.log(`\n${pass} passed, ${fail} failed`);
  await b.close();
  return fail + errors.length;
}

async function layout(BASE) {
  const widths = [320, 340, 360, 375, 393, 412, 438];
  const pages = [
    ['login.html', null], ['login.html#info', null], ['login.html', 'sheet'], ['login-error.html', null], ['login-trial.html', null],
    ['alogin.html', null], ['logout.html', null], ['status.html', null], ['status-quota.html', null], ['status-unlimited.html', null], ['status.html', 'confirm'], ['error.html', null],
  ];
  const cards = [
    { u: '123456789', p: '', n: 7, t: Date.now() }, { u: 'user-with-a-long-name-99', p: 'x', n: 12, t: Date.now() - 6e5 }, { u: '1', p: '12345678', n: 1, t: Date.now() - 9e5, s: 'expired' },
  ];

  const b = await chromium.launch();
  let problems = 0;
  for (const w of widths) {
    for (const [file, action] of pages) {
      const ctx = await b.newContext({ viewport: { width: w, height: 740 }, hasTouch: true, isMobile: true });
      const p = await ctx.newPage();
      await p.addInitScript((c) => { try { localStorage.setItem('madix.cards', JSON.stringify(c)); } catch (e) {} let cfg; Object.defineProperty(window, 'MADIX_CONFIG', { configurable: true, get() { return cfg; }, set(v) { v.aloginSeconds = 999; v.logoutSeconds = 999; cfg = v; } }); }, cards);
      await p.goto(BASE + '/' + file);
      await p.evaluate(() => document.fonts.ready);
      await p.waitForTimeout(900);
      if (action === 'sheet') { await p.click('#open-cards'); await p.waitForTimeout(600); }
      if (action === 'confirm') { await p.click('#logout'); await p.waitForTimeout(600); }
      const res = await p.evaluate(() => {
        const out = [];
        const de = document.documentElement;
        if (de.scrollWidth > window.innerWidth + 1) out.push('horizontal scroll ' + de.scrollWidth + '>' + window.innerWidth);
        const rows = document.querySelectorAll('.topbar,.brand,.sec-head,.field,.opts,.btn,.ccard .top,.numbox,.tip,.citem .crow,.citem .cmeta,.row,.hero-top,.hero-body,.hero-foot,.qh,.foot .about,.tabbar,.sheet-head,.links,.sum');
        const vis = (e) => { const r = e.getBoundingClientRect(); const cs = getComputedStyle(e); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && cs.position !== 'absolute' && cs.position !== 'fixed'; };
        rows.forEach((row) => {
          if (!vis(row) && !row.classList.contains('tabbar')) return;
          const kids = Array.from(row.children).filter(vis);
          for (let i = 0; i < kids.length; i++) for (let j = i + 1; j < kids.length; j++) {
            const a = kids[i].getBoundingClientRect(), c = kids[j].getBoundingClientRect();
            const ix = Math.min(a.right, c.right) - Math.max(a.left, c.left), iy = Math.min(a.bottom, c.bottom) - Math.max(a.top, c.top);
            if (ix > 1 && iy > 1) out.push('overlap in .' + row.className.split(' ').join('.') + ': ' + kids[i].className + ' / ' + kids[j].className + ' (' + ix.toFixed(1) + 'x' + iy.toFixed(1) + ')');
          }
          // children outside the row box (clipped)
          const R = row.getBoundingClientRect();
          kids.forEach((k) => { const r = k.getBoundingClientRect(); if (r.left < R.left - 1 || r.right > R.right + 1) out.push('outside .' + row.className.split(' ')[0] + ': ' + (k.className.baseVal !== undefined ? k.className.baseVal : k.className) + ' ' + r.left.toFixed(0) + '..' + r.right.toFixed(0) + ' vs ' + R.left.toFixed(0) + '..' + R.right.toFixed(0)); });
        });
        // text that overflows its own box (cut words)
        document.querySelectorAll('h1,h2,h3,h4,p,b,span,a,button,label').forEach((e) => {
          if (!vis(e)) return;
          const cs = getComputedStyle(e);
          if (cs.overflow === 'hidden' && cs.textOverflow === 'ellipsis' && e.scrollWidth > e.clientWidth + 1) out.push('ellipsis used: ' + e.className + ' "' + e.textContent.trim().slice(0, 30) + '"');
        });
        return out;
      });
      const real = res.filter((x) => !x.startsWith('ellipsis used: cname'));
      if (real.length) { problems += real.length; console.log(`[${w}] ${file} ${action || ''}\n   - ` + real.join('\n   - ')); }
      await ctx.close();
    }
  }
  console.log(problems ? `\n${problems} problem(s)` : 'no overlaps, no horizontal scroll, nothing clipped at ' + widths.join('/') + ' px');
  await b.close();
  return problems;
}

server.listen(0, '127.0.0.1', async () => {
  const BASE = 'http://127.0.0.1:' + server.address().port;
  let bad = 0;
  try {
    console.log('== behaviour');
    bad += await behaviour(BASE);
    console.log('\n== layout');
    bad += await layout(BASE);
  } catch (e) { console.error(e); bad++; }
  server.close();
  console.log(bad ? '\nFAILED' : '\nALL GOOD');
  process.exit(bad ? 1 : 0);
});
