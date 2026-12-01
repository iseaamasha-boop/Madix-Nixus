#!/usr/bin/env node
/*
 * صفحة Hot Spot على أجهزة MikroTik في متصفح حقيقي (جهاز MikroTik وهمي يقدّم الصفحات ويستقبل الدخول):
 *   node tests/browser/hotspot-page.js http://127.0.0.1:8090 [--only=sdk,ready,custom,folder] [--theme=light|dark|black]
 * بيانات الدخول: MNX_TENANT (اسم الحساب)، MNX_USER/MNX_PASS (مالك الشبكة)، MNX_DB (قاعدة الشبكة لقراءة كرت تجريبي)
 *
 * sdk    : الربط التلقائي بصفحة MikroTik القياسية (CHAP إلى الجهاز الوهمي، الخطأ في عنصر الصفحة، بلا alert)،
 *          والصفحة القديمة بـ SNHotspot.login اليدوي كما هي (طلب واحد، بلا ربط مزدوج)، وفحص ES5 للمكتبة.
 * ready  : المعاينة الحيّة بإطار الجوال، والصفحة المولّدة بعرض 360 وهوية متصفح أندرويد قديم، والدخول منها.
 * custom : رفع صفحة الزبون، شاشة التحديد بالنقر، والحقن مرة واحدة.
 * folder : مجلد الصفحة كاملاً من ملف zip ومن ملفات على دفعات، المعاينة بالأنماط والصور، وصفحات الحالة والخطأ والدخول
 *          المربوطة على جهاز MikroTik الوهمي بعرض 360 وهوية أندرويد قديم (الوقت والرصيد من النظام، ورسائل MikroTik بالعربية).
 */
'use strict';

const crypto = require('crypto');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');

const argv = process.argv.slice(2);
const BASE = (argv.find((a) => /^https?:/.test(a)) || 'http://127.0.0.1:8090').replace(/\/$/, '');
const opt = Object.fromEntries(argv.filter((a) => a.startsWith('--')).map((a) => { const [k, v] = a.slice(2).split('='); return [k, v === undefined ? '1' : v]; }));
const TENANT = process.env.MNX_TENANT || 'demo';
const USER = process.env.MNX_USER || 'owner';
const PASS = process.env.MNX_PASS || 'OwnerPass123';
const DB = process.env.MNX_DB || ('mnxdev_' + TENANT.replace(/-/g, '_'));
const ONLY = opt.only ? opt.only.split(',') : ['sdk', 'ready', 'custom', 'folder', 'linked'];
const THEME = opt.theme || 'light';
const HS = 'http://10.5.50.1';
// متصفح أندرويد قديم (4.4) على هاتف صغير
const OLD_ANDROID = 'Mozilla/5.0 (Linux; U; Android 4.4.2; ar-ps; GT-I9300 Build/KOT49H) AppleWebKit/534.30 (KHTML, like Gecko) Version/4.0 Mobile Safari/534.30';
const CHAP_ID = '\\371';
const CHAP_CHALLENGE = '\\357\\015\\330\\013\\021\\234\\145\\245\\303\\253\\142\\246\\133\\175\\375\\316';
// صفحة بعد الدخول الافتراضية في RouterOS: تحويل تلقائي بعد ثانيتين وتحويل بسكربت عند التحميل
const MT_ALOGIN = '<html>\n<head>\n<title>mikrotik hotspot > redirect</title>\n<meta http-equiv="refresh" content="2; url=$(link-redirect)">\n'
  + '<meta http-equiv="pragma" content="no-cache">\n<script language="JavaScript">\n<!--\n    function startClock() {\n\t$(if popup == \'true\')\n'
  + '\topen(\'$(link-status)\', \'hotspot_status\', \'toolbar=0,location=0,directories=0,status=0,menubars=0,resizable=1,width=290,height=200\');\n\t$(endif)\n'
  + '\tlocation.href = unescape(\'$(link-redirect-esc)\');\n    }\n//-->\n</script>\n</head>\n<body onLoad="startClock()">\n'
  + '<table width="100%" height="100%"><tr><td align="center" valign="middle">You are logged in<br><br>If nothing happens, click <a href="$(link-redirect)">here</a></td></tr></table>\n</body>\n</html>\n';

let fails = 0;
function ok(cond, msg) {
  if (cond) { console.log('  ✔ ' + msg); } else { fails++; console.log('  ✘ ' + msg); }
}

function sql(q) {
  return execFileSync('mysql', ['-uroot', '-N', '-B', '-e', q, DB], { encoding: 'utf8' }).trim();
}

/** بايتات سلسلة CHAP كما يكتبها جهاز MikroTik داخل نص JavaScript (\371...) */
function octalBytes(s) {
  return Buffer.from(s.split('\\').filter(Boolean).map((o) => parseInt(o, 8)));
}

function chapHash(password) {
  return crypto.createHash('md5').update(Buffer.concat([octalBytes(CHAP_ID), Buffer.from(password, 'latin1'), octalBytes(CHAP_CHALLENGE)])).digest('hex');
}

/** متغيرات MikroTik بقيم تجريبية (كما يفعل جهاز MikroTik قبل إرسال الصفحة) */
function servlet(html, vars) {
  const v = Object.assign({
    'link-login-only': HS + '/login', 'link-login': HS + '/login?dst=http%3A%2F%2Fexample.com%2F', 'link-orig': 'http://example.com/',
    'link-logout': HS + '/logout', 'link-status': HS + '/status', 'link-redirect': 'http://example.com/', 'chap-id': CHAP_ID, 'chap-challenge': CHAP_CHALLENGE,
    mac: '02:AA:BB:CC:DD:01', ip: '10.5.50.77', username: '', error: '', identity: 'MikroTik', 'session-time-left': '', uptime: '1m2s',
    'bytes-in-nice': '1.2 MiB', 'bytes-out-nice': '24.5 MiB', 'refresh-timeout': '', 'refresh-timeout-secs': '0', popup: 'true', trial: 'no',
  }, vars || {});
  const val = (name) => {
    if (name.endsWith('-esc')) { return encodeURIComponent(v[name.slice(0, -4)] || '').replace(/%20/g, '+'); }
    return v[name] === undefined ? '' : v[name];
  };
  const test = (expr) => {
    const m = expr.trim().match(/^([\w-]+)\s*(==|!=)?\s*'?"?([^'"]*)'?"?$/);
    if (!m) { return false; }
    if (!m[2]) { return val(m[1]) !== ''; }
    return m[2] === '==' ? val(m[1]) === m[3] : val(m[1]) !== m[3];
  };
  // الشروط: $(if x) ... $(elif y) ... $(else) ... $(endif)
  let out = '';
  const stack = [];
  const live = () => stack.every((s) => s.on);
  const re = /\$\((if|elif|else|endif)(?:\s+([^)]*))?\)|\$\(([\w-]+)\)/g;
  let last = 0;
  let m;
  while ((m = re.exec(html))) {
    if (live()) { out += html.slice(last, m.index); }
    last = re.lastIndex;
    if (m[1] === 'if') { const on = live() && test(m[2] || ''); stack.push({ on, done: on }); }
    else if (m[1] === 'elif') { const s = stack[stack.length - 1]; s.on = !s.done && test(m[2] || ''); s.done = s.done || s.on; }
    else if (m[1] === 'else') { const s = stack[stack.length - 1]; s.on = !s.done; s.done = true; }
    else if (m[1] === 'endif') { stack.pop(); }
    else if (live()) { out += val(m[3]); }
  }
  return out + html.slice(last);
}

// صفحة الدخول القياسية في RouterOS (الأجزاء التي تهم الربط كما في التوثيق) + كتلة الربط التلقائي
const STANDARD = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Internet hotspot - Log in</title></head>
<body>
$(if chap-id)
<form name="sendin" action="$(link-login-only)" method="post" style="display:none">
<input type="hidden" name="username" /><input type="hidden" name="password" /><input type="hidden" name="dst" value="$(link-orig)" /><input type="hidden" name="popup" value="true" />
</form>
<script src="/md5.js"></script>
<script>
function doLogin() {
  document.sendin.username.value = document.login.username.value;
  document.sendin.password.value = hexMD5('$(chap-id)' + document.login.password.value + '$(chap-challenge)');
  document.sendin.submit();
  return false;
}
</script>
$(endif)
<div class="main"><div class="wrap">
<form name="login" action="$(link-login-only)" method="post" $(if chap-id) onSubmit="return doLogin()" $(endif)>
<input type="hidden" name="dst" value="$(link-orig)" /><input type="hidden" name="popup" value="true" />
<label><input name="username" type="text" value="$(username)" placeholder="Username" /></label>
<label><input name="password" type="password" placeholder="Password" /></label>
<input type="submit" value="Connect" />
<p class="error" style="display:none"></p>
</form>
</div></div>
__BLOCK__
</body></html>`;

const AUTO_BLOCK = `<script>
function snD(s){try{return decodeURIComponent(String(s).replace(/\\+/g,' '))}catch(e){return s}}
window.SN_MT={linkLogin:'$(link-login-only)',linkOrig:snD('$(link-orig-esc)'),chapId:'$(chap-id)',chapChallenge:'$(chap-challenge)',mac:'$(mac)',ip:'$(ip)',error:snD('$(error-esc)')};
</script>
<script src="sn-config.js"></script>
<script src="SDKNAME"></script>
<script>if(window.SNHotspot&&SNHotspot.auto){SNHotspot.auto();}</script>`;

// صفحة قديمة ربطها صاحبها يدوياً بالكود المنسوخ من «ربط Hot Spot» (يجب أن تبقى تعمل كما هي)
const LEGACY = `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head><body>
<form id="form"><input id="code"><input id="password" type="password"><button id="go">دخول</button></form><div id="message"></div>
<script>
  window.SN_MT = { linkLogin: '$(link-login-only)', linkOrig: '$(link-orig)', chapId: '$(chap-id)', chapChallenge: '$(chap-challenge)', mac: '$(mac)', ip: '$(ip)', error: '$(error)' };
</script>
<script src="sn-config.js"></script>
<script src="sohaibnet.js"></script>
<script>
  document.getElementById('form').onsubmit = function (e) {
    e.preventDefault();
    SNHotspot.login({
      code: document.getElementById('code').value,
      password: document.getElementById('password') ? document.getElementById('password').value : '',
      onError: function (err) { document.getElementById('message').textContent = err.message; }
    });
  };
</script></body></html>`;

async function fetchText(url) {
  const r = await fetch(url);
  return { status: r.status, text: await r.text() };
}

/**
 * جهاز MikroTik وهمي على http://10.5.50.1: يقدّم الصفحات (بعد تعبئة المتغيرات) والملفات، ويسجّل كل إرسال إلى /login.
 */
async function fakeRouter(ctx, files) {
  const posts = [];
  await ctx.route(HS + '/**', async (route) => {
    const req = route.request();
    const u = new URL(req.url());
    const name = u.pathname.replace(/^\//, '') || 'login';
    if (req.method() === 'POST' && name === 'login') {
      posts.push(Object.fromEntries(new URLSearchParams(req.postData() || '')));
      await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: '<!doctype html><title>ok</title><p id="alogin">ok</p>' });
      return;
    }
    const file = files[name] || files[name.replace(/\.html$/, '')];
    if (file === undefined) { await route.fulfill({ status: 404, body: '' }); return; }
    if (Buffer.isBuffer(file.body)) {
      // ملفات ثنائية (الخطوط والصور) كما هي
      const type = { woff2: 'font/woff2', png: 'image/png', jpg: 'image/jpeg' }[name.split('.').pop()] || 'application/octet-stream';
      await route.fulfill({ status: 200, contentType: type, body: file.body });
      return;
    }
    const isHtml = /\.html?$/.test(name) || name === 'login' || name === 'status' || name === 'logout';
    await route.fulfill({ status: 200, contentType: (isHtml ? 'text/html' : 'application/javascript') + '; charset=utf-8', body: isHtml ? servlet(file.body, file.vars) : file.body });
  });
  return posts;
}

async function newContext(browser, extra) {
  return browser.newContext(Object.assign({ locale: 'ar', viewport: { width: 360, height: 740 }, userAgent: OLD_ANDROID, colorScheme: THEME === 'light' ? 'light' : 'dark' }, extra || {}));
}

function watch(page) {
  const errors = [];
  const dialogs = [];
  page.on('pageerror', (e) => errors.push(String(e.message || e)));
  page.on('console', (m) => { if (m.type() === 'error' && !/favicon|ERR_|404/.test(m.text())) { errors.push('console: ' + m.text()); } });
  page.on('dialog', async (d) => { dialogs.push(d.message()); await d.dismiss(); });
  return { errors, dialogs };
}

async function sdkSuite(browser) {
  console.log('\nsdk: auto mode on the standard MikroTik page');
  const key = sql('SELECT router_key FROM routers WHERE is_active = 1 ORDER BY id LIMIT 1');
  const card = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 ORDER BY id DESC LIMIT 1").split('|');
  const cfg = await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/config/' + key + '.js');
  ok(cfg.status === 200 && !/"auto"/.test(cfg.text), 'sn-config.js never turns auto mode on by itself');
  const legacy = await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/sohaibnet.js');
  const sdkName = TENANT + '.js';
  const named = await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/' + sdkName);
  ok(named.status === 200 && named.text === legacy.text, 'the library under the network name (' + sdkName + ') is the same file as sohaibnet.js');
  const es5 = es5Errors({ [sdkName]: named.text });
  if (es5) { ok(es5.length === 0, 'the library parses as ES5 ' + es5.join(' | ')); } else { console.log('  - espree not installed: ES5 parse skipped'); }

  // 1) الصفحة القياسية + الربط التلقائي: CHAP صحيح إلى جهاز MikroTik، بلا doLogin (لا md5.js على الجهاز الوهمي)
  {
    const ctx = await newContext(browser);
    const apiCalls = [];
    const answers = [];
    ctx.on('request', (r) => { if (r.url().includes('/api/hotspot/login')) { apiCalls.push(r.url()); } });
    // الرد كما وصل للصفحة (يُقرأ قبل أن تنتقل الصفحة إلى جهاز MikroTik)
    await ctx.route('**/api/hotspot/login', async (route) => {
      const resp = await route.fetch();
      const body = await resp.text();
      try { answers.push(JSON.parse(body)); } catch (e) { answers.push(null); }
      await route.fulfill({ response: resp, body });
    });
    const files = { login: { body: STANDARD.replace('__BLOCK__', AUTO_BLOCK.replace('SDKNAME', sdkName)) }, 'sn-config.js': { body: cfg.text }, [sdkName]: { body: named.text } };
    const posts = await fakeRouter(ctx, files);
    const page = await ctx.newPage();
    const w = watch(page);
    await page.goto(HS + '/login');
    await page.fill('form[name=login] input[name=username]', card[0]);
    await page.fill('form[name=login] input[name=password]', card[1]);
    await page.click('input[type=submit]');
    await page.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
    ok(apiCalls.length === 1, 'one check with the system (' + apiCalls.length + ')');
    ok(answers[0] && answers[0].ok === true, 'the system accepted the card: ' + JSON.stringify(answers[0] || null).slice(0, 120));
    ok(posts.length === 1, 'one login sent to MikroTik (' + posts.length + ')');
    const p = posts[0] || {};
    const a = answers[0] || {};
    ok(p.username === a.username, 'MikroTik gets the username the system returned (' + p.username + ')');
    ok(p.password === chapHash(String(a.password || '')), 'CHAP password = md5(chap-id + password + chap-challenge)');
    ok(p.dst === 'http://example.com/' && p.popup === 'true', 'dst and popup kept');
    ok(w.errors.length === 0, 'no JavaScript errors ' + (w.errors.join(' | ') || ''));
    ok(w.dialogs.length === 0, 'no alert');
    await ctx.close();
  }

  // 2) رمز خاطئ: الرسالة في عنصر الخطأ الموجود في الصفحة (.error)، والزر يعود جاهزاً، ولا شيء يصل لجهاز MikroTik
  {
    const ctx = await newContext(browser);
    const files = { login: { body: STANDARD.replace('__BLOCK__', AUTO_BLOCK.replace('SDKNAME', sdkName)) }, 'sn-config.js': { body: cfg.text }, [sdkName]: { body: named.text } };
    const posts = await fakeRouter(ctx, files);
    const page = await ctx.newPage();
    const w = watch(page);
    await page.goto(HS + '/login');
    // كرت موجود بكلمة مرور خاطئة (الرمز غير المعروف قد يكون مستخدماً محلياً على جهاز MikroTik فيُمرَّر له)
    const bad = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 AND password IS NOT NULL AND password <> '' ORDER BY id DESC LIMIT 1 OFFSET 7").split('|');
    await page.fill('form[name=login] input[name=username]', bad[0]);
    await page.fill('form[name=login] input[name=password]', bad[1] + '9');
    await page.press('form[name=login] input[name=password]', 'Enter');
    await page.waitForFunction(() => { const e = document.querySelector('.error'); return e && e.textContent.trim() !== ''; }, null, { timeout: 15000 }).catch(() => {});
    const msg = await page.$eval('.error', (e) => ({ text: e.textContent.trim(), shown: e.offsetHeight > 0, role: e.getAttribute('role') }));
    ok(msg.text !== '' && msg.shown && msg.role === 'alert', 'the error shows in the page\'s own element: ' + msg.text);
    ok(posts.length === 0, 'nothing sent to MikroTik for a wrong code');
    ok(!(await page.$eval('input[type=submit]', (b) => b.disabled)), 'the button is ready again');
    ok(w.dialogs.length === 0 && w.errors.length === 0, 'no alert and no JavaScript errors ' + w.errors.join(' | '));
    // صفحة بلا عنصر خطأ: صندوق صغير من المكتبة
    await page.evaluate(() => { const e = document.querySelector('.error'); e.parentNode.removeChild(e); });
    await page.close();
    const page2 = await ctx.newPage();
    const files2 = { login: { body: STANDARD.replace('<p class="error" style="display:none"></p>', '').replace('__BLOCK__', AUTO_BLOCK.replace('SDKNAME', sdkName)) } };
    files.login = files2.login;
    await page2.goto(HS + '/login');
    await page2.fill('form[name=login] input[name=username]', '');
    await page2.click('input[type=submit]');
    await page2.waitForSelector('.sn-error', { timeout: 5000 }).catch(() => {});
    const box = await page2.$eval('.sn-error', (e) => ({ text: e.textContent, shown: e.offsetHeight > 0 })).catch(() => null);
    ok(box && box.shown && box.text.length > 0, 'without an error element the library adds a small box: ' + (box ? box.text : '—'));
    await ctx.close();
  }

  // 3) صفحة قديمة بـ SNHotspot.login اليدوي: تعمل كما هي، طلب تحقق واحد، ودخول واحد
  {
    const ctx = await newContext(browser);
    const apiCalls = [];
    ctx.on('request', (r) => { if (r.url().includes('/api/hotspot/login')) { apiCalls.push(r.url()); } });
    const card2 = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 ORDER BY id DESC LIMIT 1 OFFSET 3").split('|');
    const files = { login: { body: LEGACY }, 'sn-config.js': { body: cfg.text }, 'sohaibnet.js': { body: legacy.text } };
    const posts = await fakeRouter(ctx, files);
    const page = await ctx.newPage();
    const w = watch(page);
    await page.goto(HS + '/login');
    await page.fill('#code', card2[0]);
    await page.fill('#password', card2[1]);
    await page.click('#go');
    await page.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
    ok(apiCalls.length === 1 && posts.length === 1, 'legacy manual page: one check, one login (' + apiCalls.length + '/' + posts.length + ')');
    ok((posts[0] || {}).password === chapHash(card2[1] || card2[0]) || (posts[0] || {}).password === chapHash(card2[1]), 'legacy manual page: CHAP as before');
    ok(w.errors.length === 0 && w.dialogs.length === 0, 'legacy manual page: no errors');
    await ctx.close();
  }

  // 4) المكتبة محمّلة مرتين في الصفحة: تعمل مرة واحدة
  {
    const ctx = await newContext(browser);
    const apiCalls = [];
    ctx.on('request', (r) => { if (r.url().includes('/api/hotspot/login')) { apiCalls.push(r.url()); } });
    const twice = AUTO_BLOCK.replace('SDKNAME', sdkName).replace('<script src="' + sdkName + '"></script>', '<script src="' + sdkName + '"></script><script src="sohaibnet.js"></script>');
    const files = { login: { body: STANDARD.replace('__BLOCK__', twice + '<script>SNHotspot.auto();</script>') }, 'sn-config.js': { body: cfg.text }, [sdkName]: { body: named.text }, 'sohaibnet.js': { body: legacy.text } };
    const posts = await fakeRouter(ctx, files);
    const page = await ctx.newPage();
    const w = watch(page);
    await page.goto(HS + '/login');
    await page.fill('form[name=login] input[name=username]', card[0]);
    await page.fill('form[name=login] input[name=password]', card[1]);
    await page.click('input[type=submit]');
    await page.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
    ok(apiCalls.length === 1 && posts.length === 1, 'library loaded twice and auto() called twice: still one check and one login (' + apiCalls.length + '/' + posts.length + ')');
    ok(w.errors.length === 0, 'no JavaScript errors ' + w.errors.join(' | '));
    await ctx.close();
  }
}

async function ownerPage(browser, extra) {
  const ctx = await browser.newContext(Object.assign({ locale: 'ar', viewport: { width: 1366, height: 900 } }, extra || {}));
  const page = await ctx.newPage();
  const w = watch(page);
  await page.goto(BASE + '/' + TENANT + '/login');
  await page.fill('input[name=username]', USER);
  await page.fill('input[name=password]', PASS);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return { ctx, page, w };
}

async function readySuite(browser) {
  console.log('\nready: live preview and the generated page on an old Android phone');
  const o = await ownerPage(browser);
  const p = o.page;
  await p.goto(BASE + '/' + TENANT + '/hotspot/page');
  // الصفحة تفتح على «صفحتي» إن كانت للمالك صفحته ولا صفحة جاهزة محفوظة: تبويب الصفحة الجاهزة كما يفعل المالك
  await p.click('[data-hp-modes] [data-tab="ready"]');
  const frame = () => p.frameLocator('[data-hp-frame]');
  await frame().locator('#sn-code').waitFor({ timeout: 10000 });
  ok(await frame().locator('#sn-pass').isVisible(), 'preview: password field shown');
  // تبديل القالب والاسم واللون: المعاينة تتحدث
  await p.click('.hp-tpl:has(input[value="midnight"])');
  await p.fill('#hp-name', 'شبكة المعاينة');
  await p.waitForFunction(() => { const f = document.querySelector('[data-hp-frame]'); return f && /شبكة المعاينة/.test(f.getAttribute('srcdoc') || '') && /t-midnight/.test(f.getAttribute('srcdoc') || ''); }, null, { timeout: 8000 }).catch(() => {});
  const src = await p.$eval('[data-hp-frame]', (f) => f.getAttribute('srcdoc'));
  ok(/شبكة المعاينة/.test(src) && /class="t-midnight /.test(src), 'preview follows template and name');
  // البطاقات في تبويبها من الشريط السفلي
  await frame().locator('#sn-nav a[data-v="cards"]').click({ timeout: 6000 }).catch(() => {});
  ok(await frame().locator('.pc').first().waitFor({ timeout: 6000 }).then(() => true).catch(() => false), 'preview shows the network packages in the cards tab');
  await frame().locator('#sn-nav a[data-v="home"]').click({ timeout: 3000 }).catch(() => {});
  ok(await frame().locator('#sn-code').isVisible().catch(() => false), 'home tab: the login form again');
  await p.click('[data-hp-pages] [data-page="status"]');
  await p.waitForFunction(() => /تفاصيل اتصالك/.test((document.querySelector('[data-hp-frame]') || {}).getAttribute('srcdoc') || ''), null, { timeout: 8000 }).catch(() => {});
  ok(/تفاصيل اتصالك/.test(await p.$eval('[data-hp-frame]', (f) => f.getAttribute('srcdoc'))), 'status page preview');
  // صفحة بعد الدخول (فيها تحويل تلقائي بعد 5 ثوانٍ على الجهاز): تبقى في الإطار
  const away = [];
  const onNav = (f) => { if (f !== p.mainFrame() && !/^about:(srcdoc|blank)/.test(f.url())) { away.push(f.url()); } };
  p.on('framenavigated', onNav);
  await p.click('[data-hp-pages] [data-page="alogin"]');
  await p.waitForTimeout(6500);
  p.off('framenavigated', onNav);
  ok(away.length === 0 && /تم الدخول بنجاح/.test(await frame().locator('body').innerText().catch(() => '')), 'page after login stays in the frame after its redirect time ' + away.join(', '));
  // الخطأ في المعاينة: زر الدخول يعرض الرسالة في عنصر الصفحة
  await p.click('[data-hp-pages] [data-page="login"]');
  await p.waitForTimeout(900);
  await frame().locator('#sn-code').fill('123');
  await frame().locator('#sn-go').click();
  await frame().locator('#sn-error:not([hidden])').waitFor({ timeout: 5000 }).catch(() => {});
  ok(await frame().locator('#sn-error').isVisible().catch(() => false), 'preview: error message inside the page');
  // الحفظ
  await Promise.all([p.waitForNavigation(), p.click('[data-hp-ready] .form-actions .btn-primary')]);
  ok(/hotspot\/page/.test(p.url()), 'saved');
  ok(o.w.errors.length === 0 && o.w.dialogs.length === 0, 'panel: no JavaScript errors ' + o.w.errors.join(' | '));
  // 360px على متصفح أندرويد قديم: الصفحة المولّدة كما ينزّلها جهاز MikroTik
  const key = sql('SELECT router_key FROM routers WHERE is_active = 1 ORDER BY id LIMIT 1');
  const sdkName = TENANT + '.js';
  const get = async (f) => (await fetchText(BASE + '/' + TENANT + '/hotspot/page/files/' + key + '/' + f)).text;
  // صفحة الحالة بكرت نشط ومن جهازه نفسه (النظام لا يعرض رصيد الكرت لجهاز آخر)
  const active = sql("SELECT CONCAT(username, '|', last_mac) FROM cards WHERE status = 'active' AND last_mac IS NOT NULL ORDER BY id LIMIT 1").split('|');
  const files = { login: { body: await get('ready-login.html') }, 'status.html': { body: await get('ready-status.html'), vars: { username: active[0], mac: active[1] } },
    'sn-config.js': { body: (await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/config/' + key + '.js')).text }, [sdkName]: { body: (await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/' + sdkName)).text } };
  // خطوط التصميم من مجلد الصفحة على الجهاز
  const fontNames = Array.from(new Set(files.login.body.match(/fonts\/[a-z0-9.-]+\.woff2/g) || []));
  ok(fontNames.length === 4, 'the design font: four files on the device (' + fontNames.length + ')');
  for (const f of fontNames) {
    const r = await fetch(BASE + '/' + TENANT + '/hotspot/page/files/' + key + '/ready-' + f.replace('/', '--'));
    files[f] = { body: Buffer.from(await r.arrayBuffer()) };
    ok(r.status === 200 && files[f].body.length > 10000, f + ' served for the device (' + files[f].body.length + ' bytes)');
  }
  const es5 = es5Errors({ 'ready-login.html': files.login.body, 'ready-status.html': files['status.html'].body, 'ready-alogin.html': await get('ready-alogin.html'), 'ready-logout.html': await get('ready-logout.html'), 'ready-error.html': await get('ready-error.html'), 'sn-config.js': files['sn-config.js'].body, [sdkName]: files[sdkName].body });
  if (es5) { ok(es5.length === 0, 'ready pages, sn-config.js and the library parse as ES5 ' + es5.join(' | ')); } else { console.log('  - espree not installed: ES5 parse skipped'); }
  const ctx = await newContext(browser);
  const answers = [];
  await ctx.route('**/api/hotspot/login', async (route) => { const resp = await route.fetch(); const body = await resp.text(); try { answers.push(JSON.parse(body)); } catch (e) { answers.push(null); } await route.fulfill({ response: resp, body }); });
  const posts = await fakeRouter(ctx, files);
  const page = await ctx.newPage();
  const w = watch(page);
  await page.goto(HS + '/login');
  await page.waitForTimeout(400);
  const look = await page.evaluate(() => ({ w: document.documentElement.scrollWidth, vw: innerWidth, rtl: getComputedStyle(document.body).direction, pass: !!document.querySelector('#sn-pass') && document.querySelector('#sn-pass').offsetHeight > 0 }));
  ok(look.w <= look.vw + 1, '360px: no horizontal overflow (' + look.w + ')');
  ok(look.rtl === 'rtl', 'right to left');
  ok(look.pass, 'password field visible on the phone');
  const card = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 ORDER BY id DESC LIMIT 1 OFFSET 11").split('|');
  await page.fill('#sn-code', card[0]);
  await page.fill('#sn-pass', card[1]);
  await page.click('#sn-go');
  await page.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
  const a = answers[0] || {};
  ok(a.ok === true, 'system accepted the card');
  ok(posts.length === 1 && posts[0].username === a.username && posts[0].password === chapHash(String(a.password || '')), 'generated page: CHAP login to MikroTik');
  ok(w.errors.length === 0 && w.dialogs.length === 0, 'generated page: no JavaScript errors, no alert ' + w.errors.join(' | '));
  // رمز خاطئ: الرسالة في عنصر الصفحة
  const page2 = await ctx.newPage();
  const w2 = watch(page2);
  await page2.goto(HS + '/login');
  const bad = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 AND password <> '' ORDER BY id DESC LIMIT 1 OFFSET 13").split('|');
  await page2.fill('#sn-code', bad[0]);
  await page2.fill('#sn-pass', bad[1] + '7');
  await page2.press('#sn-pass', 'Enter');
  await page2.waitForSelector('#sn-error:not([hidden])', { timeout: 15000 }).catch(() => {});
  const err = await page2.$eval('#sn-error', (e) => ({ t: e.textContent.trim(), shown: e.offsetHeight > 0 }));
  ok(err.shown && err.t !== '', 'generated page: error in its own element (' + err.t + ')');
  ok(w2.errors.length === 0 && w2.dialogs.length === 0, 'no alert, no errors');
  // صفحة الحالة: الوقت والرصيد من النظام
  const page3 = await ctx.newPage();
  const fontFails = [];
  page3.on('response', (r) => { if (/\/fonts\//.test(r.url()) && r.status() !== 200) { fontFails.push(r.url()); } });
  await page3.goto(HS + '/status.html');
  await page3.waitForTimeout(1500);
  ok(fontFails.length === 0 && await page3.evaluate(() => document.fonts.check('16px "IBM Plex Sans Arabic"', 'مرحبا')), 'status page: the design font loaded from the device ' + fontFails.join(', '));
  ok(await page3.evaluate(() => { const el = document.getElementById('sn-plan'); return !!el && el.textContent.trim() !== '' && !el.parentNode.parentNode.hidden; }), 'status page shows the package from the system');
  await ctx.close();
  await o.ctx.close();
}

async function customSuite(browser) {
  console.log('\ncustom: upload, pick the fields by clicking inside the sandboxed frame');
  const o = await ownerPage(browser, { viewport: { width: 1366, height: 1200 } });
  const p = o.page;
  await p.goto(BASE + '/' + TENANT + '/hotspot/page#custom');
  const fs = require('fs');
  const os = require('os');
  // صفحة الدخول باسمها كما على جهاز MikroTik (حقل الرفع واحد لكل ملفات المجلد)
  const dir = fs.mkdtempSync(require('path').join(os.tmpdir(), 'mnx-custom-'));
  const file = require('path').join(dir, 'login.html');
  // صفحة بلا نموذج قياسي: حقل بمعرّف وزر div (لا يتعرّف عليها التلقائي)
  fs.writeFileSync(file, '<!doctype html><html><body><div class="box"><p>أدخل الكرت</p><input id="voucher" placeholder="code"><div class="go-btn" onclick="doIt()">اتصال</div></div><script>function doIt(){location.href="$(link-login-only)?username="+document.getElementById("voucher").value}</script></body></html>');
  await p.click('[data-hp-modes] [data-tab="custom"]');
  await p.setInputFiles('#hp-files', file);
  await Promise.all([p.waitForNavigation(), p.click('[data-tab-panel="custom"] form[action$="/hotspot/page/custom"] .btn-primary')]);
  fs.rmSync(dir, { recursive: true, force: true });
  // بعد الرفع تُفتح معاينة الصفحة: تُغلق للمتابعة
  ok(await p.waitForSelector('[data-hp-preview-dialog][open]', { timeout: 8000 }).then(() => true).catch(() => false), 'preview opened after the upload');
  await p.keyboard.press('Escape');
  await p.waitForFunction(() => !document.querySelector('[data-hp-preview-dialog]').open, null, { timeout: 3000 }).catch(() => {});
  await p.click('[data-hp-modes] [data-tab="custom"]');
  // قبل التحديد: الصفحة كاملة بسكربتاتها لكن بلا أصل اللوحة
  await p.waitForFunction(() => /voucher/.test((document.querySelector('[data-hp-picker]') || {}).getAttribute('srcdoc') || ''), null, { timeout: 8000 }).catch(() => {});
  const sandbox = await p.$eval('[data-hp-picker]', (f) => f.getAttribute('sandbox'));
  ok(sandbox === 'allow-scripts', 'stage: the page complete, scripts without the panel\'s origin (' + sandbox + ')');
  await p.click('[data-hp-pick-open]');
  await p.waitForFunction(() => /data-mdx/.test((document.querySelector('[data-hp-picker]') || {}).getAttribute('srcdoc') || ''), null, { timeout: 8000 }).catch(() => {});
  ok(!/allow-scripts|allow-same-origin/.test(await p.$eval('[data-hp-picker]', (f) => f.getAttribute('sandbox')) || ''), 'picking: frame without allow-scripts and allow-same-origin');
  const fr = p.frameLocator('[data-hp-picker]');
  await fr.locator('#voucher').waitFor({ timeout: 10000 });
  // الإطار كله ظاهر تحت الشريط العلوي الثابت قبل النقر داخله
  await p.waitForTimeout(500);
  await p.evaluate(() => window.scrollTo(0, 0));
  await p.waitForTimeout(300);
  ok(!/allow-scripts|allow-same-origin/.test(await p.$eval('[data-hp-picker]', (f) => f.getAttribute('sandbox')) || ''), 'still isolated while picking');
  await fr.locator('#voucher').click();
  await p.waitForFunction(() => document.querySelector('[data-sel="code"]').value !== '', null, { timeout: 8000 }).catch(() => {});
  ok(await p.$eval('[data-sel="code"]', (i) => i.value) === '#voucher', 'code field picked by clicking: #voucher');
  await fr.locator('.go-btn').waitFor({ timeout: 8000 });
  await p.evaluate(() => window.scrollTo(0, 0));
  await fr.locator('.go-btn').click();
  await p.waitForFunction(() => document.querySelector('[data-sel="submit"]').value !== '', null, { timeout: 8000 }).catch(() => {});
  ok(await p.$eval('[data-sel="submit"]', (i) => i.value) === 'div.go-btn', 'login button picked: div.go-btn');
  await Promise.all([p.waitForNavigation(), p.click('[data-hp-selectors] .btn-primary')]);
  const linked = (await p.evaluate(async (u) => (await fetch(u)).text(), BASE + '/' + TENANT + '/hotspot/page/custom/download/linked'));
  ok(linked.indexOf('#voucher') !== -1 && (linked.match(/madix:begin/g) || []).length === 1, 'saved: block with the picked selectors, once');
  ok(o.w.errors.length === 0, 'panel: no JavaScript errors ' + o.w.errors.join(' | '));
  await o.ctx.close();
}

/** محتوى ملف zip: [اسم => Buffer] (الدليل المركزي، والضغط deflate أو بلا ضغط) */
/**
 * «صفحتي» كما يربطها النظام وينشرها (الكتلة الحقيقية من التنزيل المربوط) على جهاز MikroTik وهمي بهوية أندرويد قديم:
 * كرت من النظام، وحساب مشترك، ومستخدم أُنشئ على جهاز MikroTik وحده — كل واحد يصل إلى الدخول على الجهاز
 */
async function linkedSuite(browser) {
  console.log('\nlinked: my page as the system links it, login with a card, an account and a MikroTik user');
  const fs = require('fs');
  const os = require('os');
  const path = require('path');
  const o = await ownerPage(browser);
  const p = o.page;
  await p.goto(BASE + '/' + TENANT + '/hotspot/page?tab=custom');
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mnx-linked-'));
  fs.writeFileSync(path.join(dir, 'login.html'), STANDARD.replace('__BLOCK__', ''));
  await p.setInputFiles('#hp-files', path.join(dir, 'login.html'));
  await Promise.all([p.waitForNavigation(), p.click('[data-hp-send]')]);
  fs.rmSync(dir, { recursive: true, force: true });
  const linked = await p.evaluate(async (u) => (await fetch(u)).text(), BASE + '/' + TENANT + '/hotspot/page/custom/download/linked');
  ok(/madix:begin/.test(linked), 'my page linked by the system');
  await o.ctx.close();
  const key = sql('SELECT router_key FROM routers WHERE is_active = 1 ORDER BY id LIMIT 1');
  const sdkName = TENANT + '.js';
  const files = { login: { body: linked }, 'sn-config.js': { body: (await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/config/' + key + '.js')).text }, [sdkName]: { body: (await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/' + sdkName)).text } };
  const tryLogin = async (label, user, pass) => {
    const ctx = await newContext(browser);
    const answers = [];
    await ctx.route('**/api/hotspot/login', async (route) => { const resp = await route.fetch(); const body = await resp.text(); try { answers.push(JSON.parse(body)); } catch (e) { answers.push({ raw: body.slice(0, 200), status: resp.status() }); } await route.fulfill({ response: resp, body }); });
    const posts = await fakeRouter(ctx, files);
    const page = await ctx.newPage();
    const w = watch(page);
    await page.goto(HS + '/login');
    await page.waitForTimeout(500);
    await page.fill('form[name=login] input[name=username]', user);
    await page.fill('form[name=login] input[name=password]', pass);
    await page.click('form[name=login] input[type=submit]');
    await page.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
    const err = await page.$eval('.error, [data-sn-error]', (e) => e.textContent.trim()).catch(() => '');
    const a = answers[0] || {};
    console.log('    ' + label + ': system ' + JSON.stringify(a).slice(0, 160) + ' · posts ' + JSON.stringify(posts).slice(0, 200) + (err ? ' · error ' + err : '') + (w.errors.length ? ' · js ' + w.errors.join(' | ') : ''));
    await ctx.close();
    return { a, posts, err, errors: w.errors };
  };
  const card = sql("SELECT CONCAT(username, '|', COALESCE(password, '')) FROM cards WHERE status = 'new' AND is_disabled = 0 ORDER BY id DESC LIMIT 1 OFFSET 21").split('|');
  const c = await tryLogin('card', card[0], card[1]);
  ok(c.a.ok === true && c.posts.length === 1 && c.posts[0].username === c.a.username && c.posts[0].password === chapHash(String(c.a.password || '')), 'card from the system: one CHAP login to MikroTik');
  ok(c.errors.length === 0, 'card: no JavaScript errors ' + c.errors.join(' | '));
  // قوالب شائعة: رقم الكرت وحده، حقل وزر بلا نموذج (onclick)، وإرسال تلقائي بعد كتابة الرقم (form.submit() بلا حدث)
  const SENDIN = '<form name="sendin" action="$(link-login-only)" method="post" style="display:none"><input type="hidden" name="username"><input type="hidden" name="password"><input type="hidden" name="dst" value="$(link-orig)"><input type="hidden" name="popup" value="true"></form>';
  const variants = {
    'card only': { page: '<!doctype html><html><head><meta charset="utf-8"><title>card</title></head><body>' + SENDIN
      + "<script>function doLogin(){document.sendin.username.value=document.login.username.value;document.sendin.password.value=hexMD5('$(chap-id)'+document.login.username.value+'$(chap-challenge)');document.sendin.submit();return false;}</script>"
      + '<form name="login" action="$(link-login-only)" method="post" onSubmit="return doLogin()"><input type="hidden" name="dst" value="$(link-orig)"><input type="hidden" name="popup" value="true"><input name="username" type="text" placeholder="رقم الكرت"><button type="submit">دخول</button><p class="error"></p></form></body></html>',
      fill: async (pg, u) => { await pg.fill('form[name=login] input[name=username]', u); await pg.click('form[name=login] button'); }, same: true },
    'no form': { page: '<!doctype html><html><head><meta charset="utf-8"><title>nf</title></head><body>' + SENDIN
      + '<div class="box"><input id="user" type="text" placeholder="رقم الكرت"><input id="pass" type="password" placeholder="كلمة المرور"><a href="#" id="go" class="btn" onclick="doLogin();return false;">دخول</a></div>'
      + "<script>function doLogin(){document.sendin.username.value=document.getElementById('user').value;document.sendin.password.value=hexMD5('$(chap-id)'+document.getElementById('pass').value+'$(chap-challenge)');document.sendin.submit();}</script></body></html>",
      fill: async (pg, u, pw) => { await pg.fill('#user', u); await pg.fill('#pass', pw); await pg.click('#go'); } },
    'auto submit': { page: '<!doctype html><html><head><meta charset="utf-8"><title>as</title></head><body>' + SENDIN
      + '<div class="box"><input id="code" type="text" placeholder="رقم الكرت" oninput="if(this.value.length>=8){go()}"></div>'
      + "<script>function go(){document.sendin.username.value=document.getElementById('code').value;document.sendin.password.value=document.getElementById('code').value;document.sendin.submit();}</script></body></html>",
      fill: async (pg, u) => { await pg.fill('#code', u); }, same: true },
  };
  const sameCard = () => {
    sql("UPDATE cards SET password = username WHERE id = (SELECT id FROM (SELECT id FROM cards WHERE status = 'new' AND is_disabled = 0 AND first_login_at IS NULL ORDER BY id DESC LIMIT 1 OFFSET 40) t)");
    return sql("SELECT CONCAT(username, '|', password) FROM cards WHERE status = 'new' AND is_disabled = 0 AND first_login_at IS NULL AND password = username ORDER BY id DESC LIMIT 1").split('|');
  };
  const linkPage = async (html) => {
    const vo = await ownerPage(browser);
    await vo.page.goto(BASE + '/' + TENANT + '/hotspot/page?tab=custom');
    const vd = fs.mkdtempSync(path.join(os.tmpdir(), 'mnx-variant-'));
    fs.writeFileSync(path.join(vd, 'login.html'), html);
    await vo.page.setInputFiles('#hp-files', path.join(vd, 'login.html'));
    await Promise.all([vo.page.waitForNavigation(), vo.page.click('[data-hp-send]')]);
    fs.rmSync(vd, { recursive: true, force: true });
    const out = await vo.page.evaluate(async (u) => (await fetch(u)).text(), BASE + '/' + TENANT + '/hotspot/page/custom/download/linked');
    await vo.ctx.close();
    return out;
  };
  const run = async (fill, user, pass, opts) => {
    const vctx = await newContext(browser);
    const answers = [];
    await vctx.route('**/api/hotspot/login', async (route) => {
      if (opts && opts.offline) { await route.abort(); return; }
      const resp = await route.fetch(); const body = await resp.text();
      try { answers.push(JSON.parse(body)); } catch (e) { answers.push({ raw: body.slice(0, 120) }); }
      await route.fulfill({ response: resp, body });
    });
    const vposts = await fakeRouter(vctx, files);
    const vp = await vctx.newPage();
    const vw = watch(vp);
    await vp.goto(HS + '/login');
    await vp.waitForTimeout(500);
    await fill(vp, user, pass);
    await vp.waitForSelector('#alogin', { timeout: 15000 }).catch(() => {});
    await vctx.close();
    return { a: answers[0] || {}, posts: vposts, errors: vw.errors };
  };
  for (const name of Object.keys(variants)) {
    const v = variants[name];
    files.login = { body: await linkPage(v.page) };
    const vc = v.same ? sameCard() : card;
    const r = await run(v.fill, vc[0], vc[1]);
    console.log('    ' + name + ': system ' + JSON.stringify(r.a).slice(0, 110) + ' · posts ' + JSON.stringify(r.posts).slice(0, 140) + (r.errors.length ? ' · js ' + r.errors.join(' | ') : ''));
    ok(r.a.ok === true && r.posts.length === 1 && r.posts[0].username === r.a.username && r.posts[0].password === chapHash(String(r.a.password || '')), name + ': the card goes through the system, one CHAP login to MikroTik');
  }
  // مستخدم أُنشئ على جهاز MikroTik وحده (من صفحة الجهاز في النظام): يدخل من صفحتي، وحالة أحرفه كما هي
  files.login = { body: await linkPage(STANDARD.replace('__BLOCK__', '')) };
  const mo = await ownerPage(browser);
  await mo.page.goto(BASE + '/' + TENANT + '/routers/1');
  const local = 'Mk.User' + String(Date.now()).slice(-5);
  const added = await mo.page.evaluate(async (a) => {
    const fd = new FormData();
    fd.append('op', 'user_add'); fd.append('name', a.name); fd.append('password', 'Pa55word'); fd.append('profile', 'default'); fd.append('tab', 'users');
    fd.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
    const r = await fetch(a.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': (document.querySelector('meta[name="csrf-token"]') || {}).content || '' } });
    return r.status;
  }, { url: BASE + '/' + TENANT + '/routers/1/action', name: local });
  await mo.ctx.close();
  ok(added < 400, 'MikroTik user added on the device from the router page (' + added + ')');
  const std = async (pg, u, pw) => { await pg.fill('form[name=login] input[name=username]', u); await pg.fill('form[name=login] input[name=password]', pw); await pg.click('form[name=login] input[type=submit]'); };
  const m = await run(std, local, 'Pa55word');
  console.log('    MikroTik user: system ' + JSON.stringify(m.a).slice(0, 110) + ' · posts ' + JSON.stringify(m.posts).slice(0, 140));
  ok(m.a.ok === true && m.a.type === 'local' && m.posts.length === 1 && m.posts[0].username === local && m.posts[0].password === chapHash('Pa55word'), 'MikroTik user: accepted by the system, its name as written, one CHAP login');
  const wrong = await run(std, local, 'wrong');
  ok(wrong.a.ok === false && wrong.posts.length === 0, 'MikroTik user with a wrong password: refused with a message, nothing sent');
  const off = await run(std, local, 'Pa55word', { offline: true });
  ok(off.posts.length === 1 && off.posts[0].username === local && off.posts[0].password === chapHash('Pa55word'), 'system unreachable: direct login with the name and password as written (' + JSON.stringify(off.posts).slice(0, 80) + ')');
  return { tryLogin };
}

/**
 * سكربتات الصفحات المضمّنة وملفات .js بمحلل حقيقي بقواعد ES5 (متصفحات أندرويد القديمة):
 * قائمة الأخطاء، أو null إن لم يكن espree مثبتاً
 */
function es5Errors(named) {
  let espree;
  try { espree = require('espree'); } catch (e) { return null; }
  const bad = [];
  Object.keys(named).forEach((name) => {
    const text = String(named[name] || '');
    const parts = /\.js$/.test(name) ? [text] : (text.match(/<script(?![^>]*\bsrc=)[^>]*>[\s\S]*?<\/script>/gi) || []).map((s) => s.replace(/^<script[^>]*>|<\/script>$/gi, ''));
    parts.forEach((js, i) => {
      // متغيرات MikroTik $(…) يكتبها الجهاز قبل الإرسال
      try { espree.parse(js.replace(/\$\((?:[^()]|\([^()]*\))*\)/g, 'x'), { ecmaVersion: 5 }); } catch (e) { bad.push(name + (parts.length > 1 ? '#' + i : '') + ': ' + e.message); }
    });
  });
  return bad;
}

function unzipBuffer(buf) {
  const zlib = require('zlib');
  const out = {};
  let eocd = buf.length - 22;
  while (eocd >= 0 && buf.readUInt32LE(eocd) !== 0x06054b50) { eocd--; }
  if (eocd < 0) { return out; }
  let p = buf.readUInt32LE(eocd + 16);
  const n = buf.readUInt16LE(eocd + 10);
  for (let i = 0; i < n; i++) {
    const method = buf.readUInt16LE(p + 10), csize = buf.readUInt32LE(p + 20), nlen = buf.readUInt16LE(p + 28), elen = buf.readUInt16LE(p + 30), clen = buf.readUInt16LE(p + 32), off = buf.readUInt32LE(p + 42);
    const name = buf.slice(p + 46, p + 46 + nlen).toString('utf8');
    const data = buf.slice(off + 30 + buf.readUInt16LE(off + 26) + buf.readUInt16LE(off + 28), off + 30 + buf.readUInt16LE(off + 26) + buf.readUInt16LE(off + 28) + csize);
    out[name] = method === 8 ? zlib.inflateRawSync(data) : data;
    p += 46 + nlen + elen + clen;
  }
  return out;
}

/** ملف zip من [اسم => نص أو Buffer] بلا ضغط (يكفي للاختبار) */
function zipBuffer(files) {
  const zlib = require('zlib');
  const crcTable = [];
  for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) { c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; } crcTable[n] = c >>> 0; }
  const crc32 = (b) => { let c = 0xFFFFFFFF; for (let i = 0; i < b.length; i++) { c = crcTable[(c ^ b[i]) & 0xFF] ^ (c >>> 8); } return (c ^ 0xFFFFFFFF) >>> 0; };
  const locals = [], centrals = [];
  let offset = 0;
  for (const [name, content] of Object.entries(files)) {
    const data = Buffer.isBuffer(content) ? content : Buffer.from(content, 'utf8');
    const nameBuf = Buffer.from(name, 'utf8');
    const crc = crc32(data);
    const lh = Buffer.alloc(30);
    lh.writeUInt32LE(0x04034b50, 0); lh.writeUInt16LE(20, 4); lh.writeUInt16LE(0x0800, 6); lh.writeUInt16LE(0, 8);
    lh.writeUInt32LE(crc, 14); lh.writeUInt32LE(data.length, 18); lh.writeUInt32LE(data.length, 22); lh.writeUInt16LE(nameBuf.length, 26);
    const ch = Buffer.alloc(46);
    ch.writeUInt32LE(0x02014b50, 0); ch.writeUInt16LE(20, 4); ch.writeUInt16LE(20, 6); ch.writeUInt16LE(0x0800, 8);
    ch.writeUInt32LE(crc, 16); ch.writeUInt32LE(data.length, 20); ch.writeUInt32LE(data.length, 24); ch.writeUInt16LE(nameBuf.length, 28); ch.writeUInt32LE(offset, 42);
    locals.push(lh, nameBuf, data);
    centrals.push(ch, nameBuf);
    offset += 30 + nameBuf.length + data.length;
  }
  const cd = Buffer.concat(centrals);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0); end.writeUInt16LE(Object.keys(files).length, 8); end.writeUInt16LE(Object.keys(files).length, 10);
  end.writeUInt32LE(cd.length, 12); end.writeUInt32LE(offset, 16);
  void zlib;
  return Buffer.concat([...locals, cd, end]);
}

// صورة PNG ‏1×1 حقيقية
const PNG1 = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

async function folderSuite(browser) {
  console.log('\nfolder: zip and files from the panel, linked status/error/login pages on an old Android phone');
  const fs = require('fs');
  const os = require('os');
  const path = require('path');
  const o = await ownerPage(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
  const p = o.page;
  const sdkName = TENANT + '.js';
  const files = {
    'hotspot/login.html': '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="css/style.css"></head><body><div class="card"><img src="img/logo.png" alt="">'
      + '<form name="login" action="$(link-login-only)" method="post"><input name="username"><input name="password" type="password"><button>دخول</button></form>$(if error)<p class="err">$(error)</p>$(endif)</div></body></html>',
    'hotspot/status.html': '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="css/style.css"></head><body><div class="card"><h1>$(username)</h1><p>$(uptime)</p><a href="$(link-logout)">خروج</a></div></body></html>',
    'hotspot/error.html': '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div class="card"><p id="msg">$(error)</p></div></body></html>',
    'hotspot/css/style.css': 'body{margin:0;font-family:sans-serif}.card{max-width:340px;margin:24px auto;padding:16px;border-radius:12px;background:#f1f5f9}',
    'hotspot/img/logo.png': PNG1,
    'hotspot/sn-config.js': 'old',
  };
  const zipFile = path.join(os.tmpdir(), 'mnx-folder-' + process.pid + '.zip');
  fs.writeFileSync(zipFile, zipBuffer(files));
  await p.goto(BASE + '/' + TENANT + '/hotspot/page?tab=custom');
  await p.setInputFiles('#hp-files', zipFile);
  await Promise.all([p.waitForNavigation(), p.click('[data-hp-send]')]);
  fs.unlinkSync(zipFile);
  const list = await p.$$eval('[data-hp-folder-list] .hp-file-path', (els) => els.map((e) => e.textContent.trim()));
  ok(['login.html', 'status.html', 'error.html', 'css/style.css', 'img/logo.png'].every((x) => list.includes(x)) && !list.includes('sn-config.js'), 'folder list: ' + list.join(', '));
  const chips = await p.$$eval('[data-hp-folder-list] .hp-file', (rows) => rows.filter((r) => r.querySelector('.hp-chip.is-ok')).map((r) => r.querySelector('.hp-file-path').textContent.trim()));
  ok(['login.html', 'status.html', 'error.html'].every((x) => chips.includes(x)), 'linked pages marked: ' + chips.join(', '));
  const width = await p.evaluate(() => ({ w: document.documentElement.scrollWidth, vw: innerWidth }));
  ok(width.w <= width.vw + 1, '390px: the page fits the phone (' + width.w + ')');
  // بعد الرفع تظهر كل صفحات المجلد معاً، كل صفحة كاملة كما يراها الزبون (المربوطة بسكربتاتها والمكتبة بواجهة وهمية)
  const all = await p.waitForSelector('[data-hp-preview-dialog][open].is-all .hp-pv-card iframe', { timeout: 10000 }).then(() => true).catch(() => false);
  ok(all, 'all pages open by themselves after the upload');
  ok(!/[?&]preview=1/.test(p.url()), 'and the link no longer asks for it (a refresh does not open it again)');
  const cards = await p.$$eval('.hp-pv-card .hp-pv-cap', (cs) => cs.map((c) => (c.querySelector('.mono') || {}).textContent || ''));
  ok(cards.join(',') === 'login.html,status.html,error.html', 'one phone per page, login first: ' + cards.join(', '));
  const frames = await p.$$eval('.hp-pv-card iframe', (fs) => fs.map((f) => ({ sandbox: f.getAttribute('sandbox'), csp: /connect-src 'none'/.test(f.getAttribute('srcdoc') || ''), sdk: /SNHotspot/.test(f.getAttribute('srcdoc') || '') })));
  ok(frames.length === 3 && frames.every((f) => f.sandbox === 'allow-scripts' && f.csp), 'scripts run without the panel\'s origin, network blocked by the page policy');
  // داخل الإطارات: بطاقة الوقت والرصيد في صفحة الحالة، ورسالة الخطأ بالعربية
  await p.waitForTimeout(1500);
  const inside = [];
  for (const f of p.frames()) {
    if (f === p.mainFrame()) { continue; }
    inside.push(await f.evaluate(() => ({ card: (document.querySelector('.sn-status') || {}).textContent || '', msg: (document.querySelector('#msg') || {}).textContent || '', w: innerWidth })).catch(() => ({ card: '', msg: '', w: 0 })));
  }
  ok(inside.some((x) => /الوقت المتبقي/.test(x.card) && /الرصيد المتبقي/.test(x.card)), 'status page: remaining time and data card from the (mock) system');
  ok(inside.some((x) => x.msg === 'رقم الكرت أو كلمة المرور غير صحيحة.'), 'error page: the MikroTik message in Arabic');
  ok(inside.filter((x) => x.w === 360).length >= 3, 'each page laid out at a real phone width (360)');
  // صفحة واحدة من البطاقة، والسهمان بين كل ملفات المجلد
  await p.click('.hp-pv-card button.hp-pv-cap[data-hp-preview="status.html"]');
  await p.waitForSelector('[data-hp-preview-dialog][open]:not(.is-all) [data-hp-pv-body] iframe', { timeout: 8000 }).catch(() => {});
  ok(await p.$eval('[data-hp-pv-name]', (e) => e.textContent) === 'status.html', 'a page opened from its phone');
  await p.click('[data-hp-pv-prev]');
  await p.waitForFunction(() => document.querySelector('[data-hp-pv-name]').textContent === 'login.html', null, { timeout: 5000 }).catch(() => {});
  const seen = {};
  for (let i = 0; i < 12; i++) {
    const cur = await p.$eval('[data-hp-pv-name]', (e) => e.textContent);
    await p.waitForFunction(() => !document.querySelector('[data-hp-pv-body]').hasAttribute('aria-busy'), null, { timeout: 8000 }).catch(() => {});
    seen[cur] = await p.$eval('[data-hp-pv-body]', (b) => {
      const img = b.querySelector('img');
      if (img) { return img.complete && img.naturalWidth > 0 ? 'image' : 'broken image'; }
      if (b.querySelector('pre')) { return 'text:' + b.querySelector('pre').textContent.slice(0, 10); }
      const f = b.querySelector('iframe');
      return f ? 'page:' + f.getAttribute('sandbox') : 'empty';
    });
    if (await p.$eval('[data-hp-pv-next]', (n) => n.disabled)) { break; }
    await p.click('[data-hp-pv-next]');
    await p.waitForFunction((c) => document.querySelector('[data-hp-pv-name]').textContent !== c, cur, { timeout: 5000 }).catch(() => {});
  }
  ok(seen['login.html'] === 'page:allow-scripts' && seen['status.html'] === 'page:allow-scripts' && seen['error.html'] === 'page:allow-scripts', 'pages shown complete: ' + JSON.stringify(seen));
  ok(seen['img/logo.png'] === 'image', 'image shown');
  ok(/^text:body/.test(seen['css/style.css'] || ''), 'stylesheet shown as text');
  await p.keyboard.press('ArrowRight');
  await p.waitForTimeout(500);
  ok(await p.$eval('[data-hp-pv-name]', (e) => e.textContent) !== Object.keys(seen).pop(), 'the arrow key goes back (right to left)');
  await p.click('[data-hp-pv-all]');
  ok(await p.waitForSelector('[data-hp-preview-dialog][open].is-all', { timeout: 5000 }).then(() => true).catch(() => false), 'back to all pages');
  await p.click('[data-hp-preview-dialog] [data-modal-close]');
  ok(!(await p.$eval('[data-hp-preview-dialog]', (d) => d.open)), 'closed');
  // من قائمة الملفات: معاينة ملف بعينه، ومعاينة الصفحات من رأس المجلد
  await p.click('[data-hp-folder-list] [data-hp-file="img/logo.png"] [data-hp-preview]');
  await p.waitForSelector('[data-hp-preview-dialog][open] [data-hp-pv-body] img', { timeout: 8000 }).catch(() => {});
  ok(await p.$eval('[data-hp-pv-name]', (e) => e.textContent) === 'img/logo.png', 'preview from the file row');
  await p.keyboard.press('Escape');
  await p.waitForTimeout(300);
  await p.click('[data-hp-preview-all]');
  ok(await p.waitForSelector('[data-hp-preview-dialog][open].is-all .hp-pv-card', { timeout: 5000 }).then(() => true).catch(() => false), 'all pages from the folder head');
  await p.keyboard.press('Escape');
  await p.waitForTimeout(300);
  // الإطار في الصفحة نفسها: الصفحة المختارة كاملة
  await p.click('[data-hp-custom-pages] [data-page="status"]');
  await p.waitForFunction(() => /statusBox/.test((document.querySelector('[data-hp-picker]') || {}).getAttribute('srcdoc') || ''), null, { timeout: 8000 }).catch(() => {});
  const prev = await p.$eval('[data-hp-picker]', (f) => ({ src: f.getAttribute('srcdoc') || '', sandbox: f.getAttribute('sandbox') }));
  ok(/d0012345/.test(prev.src) && /<style>body\{margin:0/.test(prev.src) && /statusBox/.test(prev.src), 'status page on the stage, complete with its styles');
  ok(prev.sandbox === 'allow-scripts', 'stage frame: scripts without the panel\'s origin');
  await p.click('[data-hp-custom-pages] [data-page="login"]');
  await p.waitForFunction(() => /data:image\/png;base64/.test((document.querySelector('[data-hp-picker]') || {}).getAttribute('srcdoc') || '') && /SNHotspot\.auto/.test((document.querySelector('[data-hp-picker]') || {}).getAttribute('srcdoc') || ''), null, { timeout: 8000 }).catch(() => {});
  ok(/data:image\/png;base64/.test(await p.$eval('[data-hp-picker]', (f) => f.getAttribute('srcdoc') || '')), 'login preview shows the logo from the folder');
  // صفحة بعد الدخول الافتراضية من MikroTik (تحويل تلقائي وتحويل بسكربت عند التحميل): المعاينة لا تغادر الصفحة
  const rdir = fs.mkdtempSync(path.join(os.tmpdir(), 'mnx-redirect-'));
  fs.writeFileSync(path.join(rdir, 'alogin.html'), MT_ALOGIN);
  await p.setInputFiles('#hp-files', [path.join(rdir, 'alogin.html')]);
  await Promise.all([p.waitForNavigation(), p.click('[data-hp-send]')]);
  fs.rmSync(rdir, { recursive: true, force: true });
  await p.waitForSelector('[data-hp-preview-dialog][open]', { timeout: 8000 }).catch(() => {});
  await p.keyboard.press('Escape');
  await p.waitForFunction(() => !document.querySelector('[data-hp-preview-dialog]').open, null, { timeout: 3000 }).catch(() => {});
  const left = [];
  const stays = [];
  const onLeft = (f) => { if (f !== p.mainFrame() && !/^about:(srcdoc|blank)/.test(f.url())) { left.push(f.url()); } };
  const onStay = (r) => { if (/\/hotspot\/page\/stay\//.test(r.url())) { stays.push(r.url()); } };
  p.on('framenavigated', onLeft);
  p.on('request', onStay);
  await p.click('[data-hp-folder-list] [data-hp-file="alogin.html"] [data-hp-preview]');
  await p.waitForSelector('[data-hp-pv-body] iframe', { timeout: 8000 }).catch(() => {});
  await p.waitForTimeout(3000);
  const af = await (await p.$('[data-hp-pv-body] iframe')).contentFrame();
  ok(left.length === 0 && af && af.url() === 'about:srcdoc' && /You are logged in/.test(await af.evaluate(() => document.body.innerText).catch(() => '')), 'MikroTik alogin.html: its redirect after login stays in the frame ' + left.join(', '));
  ok(stays.some((u) => /\/stay\/orig$/.test(u)), 'the redirect went to the stay link (204): ' + stays.join(', '));
  p.off('framenavigated', onLeft);
  p.off('request', onStay);
  await p.keyboard.press('Escape');
  await p.waitForTimeout(300);
  // الدفعات بعد ذلك
  // رفع على دفعات (اختيار أكبر من حد الخادم): المتصفح يرسل دفعتين ويعرض النتيجة
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'mnx-batch-'));
  fs.writeFileSync(path.join(tmp, 'logout.html'), '<html><body><div class="card"><p>$(uptime)</p></div></body></html>');
  fs.writeFileSync(path.join(tmp, 'extra.css'), '.extra{}');
  fs.writeFileSync(path.join(tmp, 'icon.png'), PNG1);
  await p.evaluate(() => document.querySelector('[data-hp-upload]').setAttribute('data-max-files', '1'));
  const posts = [];
  p.on('request', (r) => { if (r.method() === 'POST' && /\/hotspot\/page\/custom$/.test(r.url())) { posts.push(r.url()); } });
  await p.setInputFiles('#hp-files', ['logout.html', 'extra.css', 'icon.png'].map((x) => path.join(tmp, x)));
  await Promise.all([p.waitForNavigation({ timeout: 20000 }), p.click('[data-hp-send]')]);
  fs.rmSync(tmp, { recursive: true, force: true });
  ok(posts.length === 3, 'three batches for a server that takes one file at a time (' + posts.length + ')');
  const list2 = await p.$$eval('[data-hp-folder-list] .hp-file-path', (els) => els.map((e) => e.textContent.trim()));
  ok(['logout.html', 'extra.css', 'icon.png', 'status.html'].every((x) => list2.includes(x)), 'batched files added to the folder');
  ok(await p.$$eval('.toast', (t) => t.some((x) => /3/.test(x.textContent))), 'one message with the total');
  ok(o.w.errors.length === 0 && o.w.dialogs.length === 0, 'panel: no JavaScript errors ' + o.w.errors.join(' | '));
  // الصفحات المربوطة كما ينشرها النظام، على جهاز MikroTik الوهمي بعرض 360 وهوية أندرويد قديم
  const zip = unzipBuffer(Buffer.from(await p.evaluate(async (u) => { const r = await fetch(u); return Array.from(new Uint8Array(await r.arrayBuffer())); }, BASE + '/' + TENANT + '/hotspot/page/custom/zip/linked')));
  ok(zip['status.html'] && /madix:begin/.test(zip['status.html'].toString()) && zip[sdkName], 'linked folder download: status.html linked, library inside');
  // كل ما يضيفه النظام في الصفحات المربوطة، والمكتبة: ES5 بمحلل حقيقي
  const linkedNames = Object.keys(zip).filter((n) => /\.html$/.test(n) && /madix:begin/.test(zip[n].toString()));
  const blocks = { [sdkName]: zip[sdkName].toString() };
  linkedNames.forEach((n) => { blocks[n] = (zip[n].toString().match(/<!-- madix:begin -->[\s\S]*?<!-- madix:end -->/) || [''])[0]; });
  const es5 = es5Errors(blocks);
  if (es5) { ok(es5.length === 0 && linkedNames.length >= 4, 'what the system adds to ' + linkedNames.join(', ') + ' and the library parse as ES5 ' + es5.join(' | ')); } else { console.log('  - espree not installed: ES5 parse skipped'); }
  const key = sql('SELECT router_key FROM routers WHERE is_active = 1 ORDER BY id LIMIT 1');
  const cfg = (await fetchText(BASE + '/' + TENANT + '/hotspot/sdk/config/' + key + '.js')).text;
  // كرت متصل بجهازه (MAC) كما يكتبه جهاز MikroTik في الصفحة
  const [user, mac] = sql("SELECT CONCAT(username, '|', COALESCE(last_mac, '')) FROM cards WHERE status = 'active' ORDER BY id LIMIT 1").split('|');
  const served = {
    login: { body: zip['login.html'].toString(), vars: { error: 'no more sessions are allowed' } },
    'status.html': { body: zip['status.html'].toString(), vars: { username: user, mac: mac || '02:AA:BB:CC:DD:01' } },
    'error.html': { body: zip['error.html'].toString(), vars: { error: 'invalid username or password' } },
    'css/style.css': { body: zip['css/style.css'].toString() }, 'sn-config.js': { body: cfg }, [sdkName]: { body: zip[sdkName].toString() },
  };
  const ctx = await newContext(browser);
  await fakeRouter(ctx, served);
  const sp = await ctx.newPage();
  const ws = watch(sp);
  await sp.goto(HS + '/status.html');
  await sp.waitForSelector('.sn-status', { timeout: 15000 }).catch(() => {});
  const box = await sp.evaluate(() => {
    const b = document.querySelector('.sn-status');
    return b ? { text: b.textContent, inCard: !!b.closest('.card'), w: b.getBoundingClientRect().width, vw: innerWidth, sw: document.documentElement.scrollWidth } : null;
  });
  ok(box && /الوقت المتبقي|الرصيد المتبقي|الباقة/.test(box.text), 'status page: remaining time and data from the system (' + (box ? box.text.slice(0, 60) : '—') + ')');
  ok(box && box.inCard, 'the card sits inside the page\'s own container');
  ok(box && box.sw <= box.vw + 1, '360px: no horizontal overflow');
  ok(ws.errors.length === 0 && ws.dialogs.length === 0, 'status page: no JavaScript errors ' + ws.errors.join(' | '));
  const ep = await ctx.newPage();
  const we = watch(ep);
  await ep.goto(HS + '/error.html');
  await ep.waitForTimeout(400);
  ok(await ep.$eval('#msg', (e) => e.textContent.trim()) === 'رقم الكرت أو كلمة المرور غير صحيحة.', 'error page: the MikroTik message in Arabic');
  ok(we.errors.length === 0, 'error page: no JavaScript errors ' + we.errors.join(' | '));
  const lp = await ctx.newPage();
  const wl = watch(lp);
  await lp.goto(HS + '/login');
  await lp.waitForTimeout(600);
  ok(await lp.$eval('.err', (e) => e.textContent.trim()) === 'الكرت مستخدم الآن على جهاز آخر.', 'login page: the message MikroTik wrote in it, in Arabic');
  ok(wl.errors.length === 0 && wl.dialogs.length === 0, 'login page: no JavaScript errors ' + wl.errors.join(' | '));
  await ctx.close();
  await o.ctx.close();
}

(async () => {
  // جهاز MikroTik الوهمي على عنوان خاص والنظام على 127.0.0.1: في الواقع النظام على الإنترنت، فيُعطّل حجب «الشبكة الأكثر خصوصية» هنا فقط
  const browser = await chromium.launch({ args: ['--no-proxy-server', '--disable-features=BlockInsecurePrivateNetworkRequests,PrivateNetworkAccessSendPreflights,PrivateNetworkAccessRespectPreflightResults,LocalNetworkAccessChecks'] });
  try {
    if (ONLY.includes('sdk')) { await sdkSuite(browser); }
    if (ONLY.includes('ready')) { await readySuite(browser); }
    if (ONLY.includes('custom')) { await customSuite(browser); }
    if (ONLY.includes('folder')) { await folderSuite(browser); }
    if (ONLY.includes('linked')) { await linkedSuite(browser); }
  } finally {
    await browser.close();
  }
  console.log('\n' + (fails ? fails + ' failed' : 'all passed'));
  process.exit(fails ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
