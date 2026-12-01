/*!
 * Madix WiFi — MikroTik hotspot pages
 * ES5 only (old Android / iOS captive browsers), no libraries, no network requests outside the router.
 * Values from the router arrive through `window.MT` (inline script in each page) and hidden elements.
 */
(function (w, d) {
  var CFG = w.MADIX_CONFIG || {};
  var MT = w.MT || {};
  var MONTHS = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
  var DAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
  var RAW = '$' + '(';           // a router variable that was not replaced (page opened outside the router)
  var K_CARDS = 'madix.cards', K_PENDING = 'madix.pending', K_REMEMBER = 'madix.remember';

  // ------------------------------------------------------------------ helpers
  function el(id) { return d.getElementById(id); }
  function all(sel, root) { return (root || d).querySelectorAll(sel); }
  function on(node, ev, fn) { if (node) { node.addEventListener(ev, fn, false); } }
  function trim(s) { return String(s == null ? '' : s).replace(/^\s+|\s+$/g, ''); }
  function pad(n) { return n < 10 ? '0' + n : String(n); }
  function now() { return new Date().getTime(); }
  function val(s) { s = trim(s); return s.indexOf(RAW) >= 0 ? '' : s; }
  function text(node, s) { if (node) { node.textContent = s; } }
  function addC(n, c) { if (n && (' ' + n.className + ' ').indexOf(' ' + c + ' ') < 0) { n.className = trim(n.className + ' ' + c); } }
  function remC(n, c) { if (n) { n.className = trim((' ' + n.className + ' ').replace(' ' + c + ' ', ' ')); } }
  function buzz(ms) { try { if (navigator.vibrate) { navigator.vibrate(ms || 8); } } catch (e) { /* no vibration */ } }
  function store(key, value) {
    try {
      if (value === undefined) { return JSON.parse(w.localStorage.getItem(key)); }
      if (value === null) { w.localStorage.removeItem(key); } else { w.localStorage.setItem(key, JSON.stringify(value)); }
    } catch (e) { /* private mode or storage blocked */ }
    return null;
  }
  // ٠١٢٣ / ۰۱۲۳ -> 0123 (Arabic keyboards type these, cards use Latin digits)
  function latinDigits(s) {
    return String(s).replace(/[٠-٩]/g, function (c) { return String(c.charCodeAt(0) - 0x0660); })
      .replace(/[۰-۹]/g, function (c) { return String(c.charCodeAt(0) - 0x06F0); });
  }
  function icon(name, cls) {
    var NS = 'http://www.w3.org/2000/svg', s = d.createElementNS(NS, 'svg'), u = d.createElementNS(NS, 'use');
    s.setAttribute('class', 'ico' + (cls ? ' ' + cls : ''));
    s.setAttribute('aria-hidden', 'true');
    u.setAttributeNS('http://www.w3.org/1999/xlink', 'xlink:href', '#i-' + name);
    s.appendChild(u);
    return s;
  }
  function make(tag, cls, txt) {
    var n = d.createElement(tag);
    if (cls) { n.className = cls; }
    if (txt != null) { n.appendChild(d.createTextNode(txt)); }
    return n;
  }

  // ------------------------------------------------------------------ formatting
  function time12(dt, latin) {
    var h = dt.getHours(), pm = h >= 12;
    h = h % 12 || 12;
    return h + ':' + pad(dt.getMinutes()) + ' ' + (latin ? (pm ? 'PM' : 'AM') : (pm ? 'م' : 'ص'));
  }
  function dateLong(dt) { return MONTHS[dt.getMonth()] + ' ' + dt.getDate() + ', ' + dt.getFullYear(); }
  function dateShort(dt) { return dt.getDate() + ' ' + MONTHS[dt.getMonth()]; }
  function secondsWord(n) { return n >= 3 && n <= 10 ? 'ثوانٍ' : 'ثانية'; }

  // 1h24m35s like the router writes it
  function fmtMT(s) {
    s = Math.max(0, Math.floor(s));
    if (!s) { return '0s'; }
    var wk = Math.floor(s / 604800), dd = Math.floor(s % 604800 / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (wk ? wk + 'w' : '') + (dd ? dd + 'd' : '') + (h ? h + 'h' : '') + (m ? m + 'm' : '') + (x ? x + 's' : '');
  }
  // 01:24:35 (with days in front when needed)
  function fmtClock(s) {
    s = Math.max(0, Math.floor(s));
    var dd = Math.floor(s / 86400);
    s = s % 86400;
    return (dd ? dd + 'd ' : '') + pad(Math.floor(s / 3600)) + ':' + pad(Math.floor(s % 3600 / 60)) + ':' + pad(s % 60);
  }
  // "1h24m35s", "2d3h", "00:05:00" or seconds -> seconds
  function parseMT(t) {
    t = val(t);
    if (!t) { return NaN; }
    if (/^\d+$/.test(t)) { return +t; }
    var m = t.match(/^(\d+):(\d\d):(\d\d)$/);
    if (m) { return (+m[1]) * 3600 + (+m[2]) * 60 + (+m[3]); }
    var mul = { w: 604800, d: 86400, h: 3600, m: 60, s: 1 }, re = /(\d+)\s*([wdhms])/g, x, total = 0, found = false;
    while ((x = re.exec(t))) { total += (+x[1]) * mul[x[2]]; found = true; }
    return found ? total : NaN;
  }
  function fmtBytes(n) {
    n = +n || 0;
    if (n < 1024) { return n + ' B'; }
    var units = ['KB', 'MB', 'GB', 'TB'], i = -1;
    do { n = n / 1024; i++; } while (n >= 1024 && i < units.length - 1);
    return String(parseFloat(n.toFixed(n >= 100 ? 0 : n >= 10 ? 1 : 2))) + ' ' + units[i];
  }
  function num(s) { s = val(s); return /^\d+$/.test(s) ? +s : NaN; }

  // router messages in English (default errors.txt or RADIUS) -> Arabic
  var TR = [
    [/invalid username or password|invalid password|wrong password/i, 'اسم المستخدم أو كلمة المرور غير صحيحة، تأكد من البيانات وحاول مجدداً.'],
    [/no more sessions are allowed|session limit|already logged in|simultaneous/i, 'هذه البطاقة مستخدمة الآن على جهاز آخر.'],
    [/uptime limit|has reached uptime|time.*(expired|over)/i, 'انتهى الوقت المتاح لهذه البطاقة.'],
    [/traffic limit|has reached traffic|quota/i, 'انتهى رصيد البيانات لهذه البطاقة.'],
    [/not allowed to log in from this mac|mac address is not yours|invalid mac/i, 'هذه البطاقة مرتبطة بجهاز آخر.'],
    [/radius server is not responding|radius.*timeout/i, 'الخادم لا يستجيب الآن، حاول بعد قليل.'],
    [/already authorizing|retry later/i, 'جارٍ تسجيل الدخول، انتظر لحظة ثم حاول مجدداً.'],
    [/challenge response|enable javascript|chap/i, 'انتهت صلاحية الصفحة، أعد المحاولة.'],
    [/no more free addresses|ip pool|ippool/i, 'لا توجد عناوين متاحة الآن، حاول بعد قليل.'],
    [/not logged in/i, 'أنت غير متصل حالياً، سجّل الدخول أولاً.'],
    [/expired|expire/i, 'انتهت صلاحية هذه البطاقة.'],
    [/shutting down/i, 'الخدمة متوقفة مؤقتاً، حاول بعد قليل.'],
    [/internal error|configuration error|config/i, 'حدث خطأ في الشبكة، حاول بعد قليل.']
  ];
  function tr(s) {
    s = val(s);
    if (!s || /[؀-ۿ]/.test(s)) { return s; }
    for (var i = 0; i < TR.length; i++) { if (TR[i][0].test(s)) { return TR[i][1]; } }
    return s;
  }

  // ------------------------------------------------------------------ shared UI
  function clock() {
    var ds = all('[data-date]'), ts = all('[data-time]'), ys = all('[data-year]');
    function tick() {
      var t = new Date(), i;
      for (i = 0; i < ds.length; i++) { text(ds[i], dateLong(t)); }
      for (i = 0; i < ts.length; i++) { text(ts[i], time12(t, true)); }
      for (i = 0; i < ys.length; i++) { text(ys[i], String(t.getFullYear())); }
    }
    tick();
    setInterval(tick, 5000);
  }

  function netState() {
    var box = el('net');
    if (!box) { return; }
    var dot = box.querySelector('.dot'), lbl = box.querySelector('.lbl'), base = dot.className;
    function upd() {
      var up = navigator.onLine !== false;
      text(lbl, box.getAttribute(up ? 'data-on' : 'data-off'));
      dot.className = up ? base : 'dot off';
    }
    upd();
    on(w, 'online', upd);
    on(w, 'offline', upd);
  }

  var toastTimer = 0;
  function toast(msg, action, fn) {
    var t = el('toast');
    if (!t) { return; }
    while (t.firstChild) { t.removeChild(t.firstChild); }
    t.appendChild(icon('check'));
    t.appendChild(d.createTextNode(msg));
    if (action) {
      var b = make('button', '', action);
      b.type = 'button';
      on(b, 'click', function () { hide(); if (fn) { fn(); } });
      t.appendChild(b);
    }
    t.className = 'toast show';
    clearTimeout(toastTimer);
    toastTimer = setTimeout(hide, action ? 4500 : 2200);
    function hide() { t.className = 'toast'; }
  }

  function copyText(value, done) {
    if (navigator.clipboard && w.isSecureContext) {
      navigator.clipboard.writeText(value).then(function () { done(true); }, function () { done(legacyCopy(value)); });
      return;
    }
    done(legacyCopy(value));
  }
  function legacyCopy(value) {
    var ok = false, ta = d.createElement('textarea');
    ta.value = value;
    ta.setAttribute('readonly', '');
    ta.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;font-size:16px';
    d.body.appendChild(ta);
    try {
      var r = d.createRange(), sel = w.getSelection();
      r.selectNodeContents(ta);
      sel.removeAllRanges();
      sel.addRange(r);
      ta.setSelectionRange(0, value.length);
      ok = d.execCommand('copy');
      sel.removeAllRanges();
    } catch (e) { ok = false; }
    d.body.removeChild(ta);
    return ok;
  }
  function bindCopy() {
    var bs = all('[data-copy]');
    for (var i = 0; i < bs.length; i++) {
      on(bs[i], 'click', function (e) {
        var b = this, v = b.getAttribute('data-copy') || '', label = b.getAttribute('data-copied') || 'تم النسخ';
        if (b.tagName === 'A') { e.preventDefault(); }
        if (!val(v)) { return; }
        buzz(10);
        copyText(v, function (ok) { toast(ok ? label : 'انسخه يدوياً: ' + v); });
      });
    }
  }

  // bottom sheet: open/close, tap outside, Esc, drag down to close
  function sheet(id) {
    var s = el(id);
    if (!s) { return null; }
    var panel = s.querySelector('.sheet-panel'), last = null, api;
    function open() {
      last = d.activeElement;
      s.className = 'sheet open';
      s.setAttribute('aria-hidden', 'false');
      d.body.style.overflow = 'hidden';
      buzz(6);
    }
    function close() {
      s.className = 'sheet';
      s.setAttribute('aria-hidden', 'true');
      d.body.style.overflow = '';
      if (last && last.focus) { try { last.focus(); } catch (e) { /* ignore */ } }
    }
    var cs = s.querySelectorAll('[data-close]');
    for (var i = 0; i < cs.length; i++) { on(cs[i], 'click', close); }
    on(d, 'keydown', function (e) { if ((e.keyCode || e.which) === 27 && s.className.indexOf('open') >= 0) { close(); } });
    // drag the top of the sheet down to close it
    var y0 = null, dy = 0, grab = s.querySelector('.sheet-grab') || panel;
    on(grab, 'touchstart', function (e) {
      if (panel.scrollTop > 0) { y0 = null; return; }
      y0 = e.touches[0].clientY;
      dy = 0;
    });
    on(grab, 'touchmove', function (e) {
      if (y0 === null) { return; }
      dy = Math.max(0, e.touches[0].clientY - y0);
      if (dy > 4) {
        addC(panel, 'drag');
        panel.style.webkitTransform = panel.style.transform = 'translateY(' + dy + 'px)';
      }
    });
    on(grab, 'touchend', function () {
      if (y0 === null) { return; }
      remC(panel, 'drag');
      panel.style.webkitTransform = panel.style.transform = '';
      if (dy > 90) { close(); }
      y0 = null;
    });
    api = { open: open, close: close, node: s };
    return api;
  }

  function countdown(seconds, url) {
    var n = el('cd'), unit = el('cd-unit'), left = Math.max(1, seconds | 0);
    function paint() { text(n, String(left)); text(unit, secondsWord(left)); }
    paint();
    var t = setInterval(function () {
      left--;
      if (left <= 0) {
        clearInterval(t);
        if (url) { w.location.href = url; }
        return;
      }
      paint();
    }, 1000);
  }

  // ------------------------------------------------------------------ saved cards
  function cardsGet() { var c = store(K_CARDS); return c && c.length ? c : []; }
  function cardsSet(c) { store(K_CARDS, c); }
  function cardsMax() { return Math.max(1, CFG.savedCardsMax | 0 || 3); }

  // alogin: the login went through, keep the card (when "save" was ticked)
  function commitCard(username) {
    var p = store(K_PENDING);
    store(K_PENDING, null);
    if (!p || !p.u || !p.r) { return; }
    if (username && p.u.toLowerCase() !== username.toLowerCase()) { return; }
    if (now() - (p.t || 0) > 15 * 60 * 1000) { return; }
    var cards = cardsGet(), card = null;
    for (var i = 0; i < cards.length; i++) { if (cards[i].u === p.u) { card = cards.splice(i, 1)[0]; break; } }
    card = card || { u: p.u, n: 0 };
    card.p = p.p || '';
    card.n = (card.n || 0) + 1;
    card.t = now();
    card.s = '';
    cards.unshift(card);
    cardsSet(cards.slice(0, cardsMax()));
  }

  // login page came back with an error: remember why that card failed
  function markCard(p, raw) {
    if (!p || !p.u) { return; }
    var cards = cardsGet(), s = '';
    if (/uptime|traffic|limit|expire|انته/i.test(raw)) { s = 'expired'; } else if (/invalid|غير صحيح/i.test(raw)) { s = 'invalid'; }
    if (!s) { return; }
    for (var i = 0; i < cards.length; i++) { if (cards[i].u === p.u) { cards[i].s = s; cardsSet(cards); return; } }
  }

  // ------------------------------------------------------------------ login page
  function loginPage() {
    var f = d.forms.login;
    if (!f) { return; }
    var U = f.username, P = f.password, go = el('go'), rem = el('remember'), busy = false, alertBox = el('alert');

    if (rem) {
      if (store(K_REMEMBER) === false) { rem.checked = false; }
      on(rem, 'change', function () { store(K_REMEMBER, !!rem.checked); buzz(5); });
    }

    // the router sends the reason of a failed login in the hidden #mt-error element
    var raw = el('mt-error') ? trim(el('mt-error').textContent) : '';
    var pending = store(K_PENDING);
    store(K_PENDING, null);
    if (val(raw)) {
      showAlert(tr(raw));
      markCard(pending, raw);
      if (pending && pending.u && !val(U.value)) { U.value = pending.u; }
      addC(U.parentNode, 'bad');
    }

    function showAlert(msg) {
      if (!alertBox) { return; }
      text(el('alert-text'), msg);
      alertBox.hidden = false;
    }
    function bad(input, msg) {
      var fld = input.parentNode;
      remC(fld, 'bad');
      void fld.offsetWidth;            // restart the shake animation
      addC(fld, 'bad');
      showAlert(msg);
      buzz(30);
      try { input.focus(); } catch (e) { /* ignore */ }
    }
    function setBusy(b) {
      busy = b;
      if (!go) { return; }
      if (b) { addC(go, 'busy'); text(el('go-text'), 'جارٍ الاتصال...'); } else { remC(go, 'busy'); text(el('go-text'), go.getAttribute('data-text')); }
    }

    // returns true when the browser should send the form itself (PAP), false when handled here (CHAP / invalid)
    function doLogin() {
      if (busy) { return false; }
      var u = latinDigits(trim(U.value)), p = latinDigits(P.value);
      U.value = u;
      if (p !== P.value) { P.value = p; }
      if (!u) { bad(U, 'أدخل اسم المستخدم أو رقم البطاقة أولاً.'); return false; }
      if (alertBox) { alertBox.hidden = true; }
      setBusy(true);
      buzz(12);
      store(K_PENDING, { u: u, p: p, r: rem ? !!rem.checked : true, t: now() });
      setTimeout(function () { setBusy(false); }, 15000);
      var chapId = MT.chapId || '';
      if (chapId && chapId.indexOf(RAW) < 0 && typeof w.hexMD5 === 'function') {
        var s = d.forms.sendin;
        s.username.value = u;
        s.password.value = w.hexMD5(chapId + p + (MT.chapChallenge || ''));
        s.submit();
        return false;
      }
      return true;
    }
    on(f, 'submit', function (e) { if (!doLogin()) { e.preventDefault(); } });

    // When the page is linked to the MADIX NEXUS system, its library handles the login in the capture phase
    // and stops the event; this listener runs before it (registered first) so the card is still remembered.
    function remember() {
      var u = latinDigits(trim(U.value));
      if (u) { store(K_PENDING, { u: u, p: latinDigits(P.value), r: rem ? !!rem.checked : true, t: now() }); }
    }
    d.addEventListener('submit', function (e) { if (e.target === f) { remember(); } }, true);
    d.addEventListener('click', function (e) { if (go && (e.target === go || go.contains(e.target))) { remember(); } }, true);
    d.addEventListener('keydown', function (e) { if ((e.keyCode || e.which) === 13 && (e.target === U || e.target === P)) { remember(); } }, true);
    on(U, 'input', function () { remC(U.parentNode, 'bad'); });
    on(w, 'pageshow', function () { setBusy(false); });

    // show / hide password
    var eye = el('eye');
    on(eye, 'click', function () {
      var shown = P.type === 'text';
      P.type = shown ? 'password' : 'text';
      eye.className = shown ? 'eye' : 'eye on';
      eye.setAttribute('aria-label', shown ? 'إظهار كلمة المرور' : 'إخفاء كلمة المرور');
      buzz(5);
    });

    // focus ring on the whole field
    var fs = all('.field');
    for (var i = 0; i < fs.length; i++) {
      (function (fld) {
        var inp = fld.querySelector('input');
        on(inp, 'focus', function () { addC(fld, 'focus'); });
        on(inp, 'blur', function () { remC(fld, 'focus'); });
        on(fld, 'click', function (e) { if (e.target === fld || e.target.tagName.toLowerCase() === 'svg' || e.target.tagName.toLowerCase() === 'use') { inp.focus(); } });
      })(fs[i]);
    }

    // saved cards
    var sh = sheet('sheet-cards');
    on(el('open-cards'), 'click', function () { renderCards(); if (sh) { sh.open(); } });
    renderBadge();

    function renderBadge() {
      var n = cardsGet().length, b = el('cards-n');
      if (!b) { return; }
      text(b, String(n));
      b.hidden = !n;
    }
    function renderCards() {
      var list = el('cards-list'), cards = cardsGet();
      if (!list) { return; }
      while (list.firstChild) { list.removeChild(list.firstChild); }
      text(el('cards-max'), String(cardsMax()));
      if (!cards.length) {
        var e = make('div', 'empty'), box = make('div', 'ebox');
        box.appendChild(icon('card'));
        e.appendChild(box);
        e.appendChild(make('b', '', 'لا توجد بطاقات محفوظة بعد'));
        e.appendChild(d.createTextNode('فعّل «حفظ بيانات الدخول» وسجّل دخولك، وستظهر بطاقتك هنا للدخول بلمسة واحدة.'));
        list.appendChild(e);
        return;
      }
      for (var i = 0; i < cards.length; i++) { list.appendChild(cardItem(cards[i], i)); }
      list.appendChild(make('p', 'sheet-note', 'البطاقات محفوظة على هذا الجهاز فقط.'));
    }
    function cardItem(c, idx) {
      var item = make('div', 'citem'), row = make('div', 'crow'), av = make('div', 'avatar'), info = make('div', 'cinfo');
      item.style.webkitAnimationDelay = item.style.animationDelay = (idx * 60) + 'ms';
      av.appendChild(icon('user'));
      var name = make('b', 'cname'), nm = make('span', '', c.u);
      nm.setAttribute('dir', 'ltr');
      name.appendChild(nm);
      info.appendChild(name);
      var dt = new Date(c.t || now());
      info.appendChild(make('span', 'cdate', 'آخر دخول: ' + dateShort(dt) + ' - ' + time12(dt, false)));
      var goBtn = make('button', 'btn btn-gold go press', 'دخول');
      goBtn.type = 'button';
      goBtn.appendChild(icon('chev'));
      var del = make('button', 'del press');
      del.type = 'button';
      del.setAttribute('aria-label', 'حذف البطاقة ' + c.u);
      del.appendChild(icon('trash'));
      row.appendChild(av);
      row.appendChild(info);
      row.appendChild(goBtn);
      row.appendChild(del);
      item.appendChild(row);

      var meta = make('div', 'cmeta'), cnt = make('span', '', 'مرات الدخول: ');
      cnt.appendChild(make('b', '', String(c.n || 1)));
      if (c.s) { cnt.appendChild(make('span', 'tag', c.s === 'expired' ? 'منتهية' : 'غير صالحة')); }
      meta.appendChild(cnt);
      meta.appendChild(make('span', '', c.p ? 'كلمة المرور: ••••••••' : 'بدون كلمة سر'));
      item.appendChild(meta);

      on(goBtn, 'click', function () {
        U.value = c.u;
        P.value = c.p || '';
        if (rem) { rem.checked = true; }
        if (sh) { sh.close(); }
        if (doLogin()) { f.submit(); }
      });
      on(del, 'click', function () {
        var cards = cardsGet(), removed = null, at = 0;
        for (var j = 0; j < cards.length; j++) { if (cards[j].u === c.u) { removed = cards.splice(j, 1)[0]; at = j; break; } }
        cardsSet(cards);
        addC(item, 'gone');
        buzz(15);
        setTimeout(function () { renderCards(); renderBadge(); }, 260);
        toast('تم حذف البطاقة', 'تراجع', function () {
          if (!removed) { return; }
          var now2 = cardsGet();
          now2.splice(Math.min(at, now2.length), 0, removed);
          cardsSet(now2.slice(0, cardsMax()));
          renderCards();
          renderBadge();
        });
      });
      return item;
    }

    // bottom tabs: home / info (#info keeps the back button working)
    var tabs = all('.tab');
    function route() {
      var name = w.location.hash === '#info' ? 'info' : 'home', views = all('.view'), i;
      for (i = 0; i < views.length; i++) { views[i].hidden = views[i].getAttribute('data-view') !== name; }
      for (i = 0; i < tabs.length; i++) {
        var is = tabs[i].getAttribute('data-tab') === name;
        if (is) { addC(tabs[i], 'on'); } else { remC(tabs[i], 'on'); }
        tabs[i].setAttribute('aria-selected', is ? 'true' : 'false');
      }
      d.title = (name === 'info' ? 'معلومات' : 'تسجيل الدخول') + ' - Madix WiFi';
    }
    for (var t = 0; t < tabs.length; t++) {
      on(tabs[t], 'click', function () {
        var name = this.getAttribute('data-tab');
        buzz(5);
        if (name === 'info') {
          if (w.location.hash !== '#info') { w.location.hash = 'info'; }
        } else if (w.location.hash === '#info') {
          if (w.history.replaceState) { w.history.replaceState(null, '', w.location.pathname + w.location.search); route(); } else { w.location.hash = ''; }
        }
        w.scrollTo(0, 0);
      });
    }
    on(w, 'hashchange', function () { route(); w.scrollTo(0, 0); });
    route();
  }

  // ------------------------------------------------------------------ alogin page
  function aloginPage() {
    var user = el('mt-user') ? val(el('mt-user').textContent) : '';
    commitCard(user);
    var next = el('next'), url = next ? next.getAttribute('href') : '', orig = next ? val(next.getAttribute('data-orig')) : '';
    if (CFG.afterLogin === 'original' && orig) { url = orig; next.setAttribute('href', orig); }
    if (val(url)) { countdown(CFG.aloginSeconds || 3, url); }
  }

  // ------------------------------------------------------------------ logout page
  function logoutPage() {
    var next = el('next'), url = next ? val(next.getAttribute('href')) : '';
    var m = el('mtd');
    if (m) {
      var up = num(m.getAttribute('data-u')), upTxt = val(m.getAttribute('data-ut')), bi = num(m.getAttribute('data-i')), bo = num(m.getAttribute('data-o'));
      var sum = el('sum');
      if (sum && (upTxt || !isNaN(up) || !isNaN(bi))) {
        text(el('sum-time'), !isNaN(up) ? fmtMT(up) : upTxt);
        text(el('sum-data'), fmtBytes((isNaN(bi) ? 0 : bi) + (isNaN(bo) ? 0 : bo)));
        sum.hidden = false;
      }
    }
    if (url) { countdown(CFG.logoutSeconds || 5, url); }
  }

  // ------------------------------------------------------------------ error page
  function errorPage() {
    var m = el('msg');
    if (!m) { return; }
    var t = tr(m.textContent);
    text(m, t || 'تعذّر إتمام العملية، حاول مجدداً.');
  }

  // ------------------------------------------------------------------ status page
  function statusPage() {
    var data = readData(el('mtd')), base = now();
    if (!data) { return; }
    var seen = store('madix.status.seen');
    if (seen && now() - seen < 120000) { addC(d.body, 'calm'); }   // reloaded a moment ago: no entrance animation
    store('madix.status.seen', now());

    function readData(n) {
      if (!n) { return null; }
      return {
        up: num(n.getAttribute('data-u')), upTxt: val(n.getAttribute('data-ut')),
        left: num(n.getAttribute('data-l')), leftTxt: val(n.getAttribute('data-lt')),
        bin: num(n.getAttribute('data-i')), bout: num(n.getAttribute('data-o')),
        remain: num(n.getAttribute('data-r')), limit: num(n.getAttribute('data-lim'))
      };
    }
    function fromHtml(html) {
      var m = html.match(/<i id="mtd"([^>]*)>/);
      if (!m) { return null; }
      var tag = m[1], o = {};
      tag.replace(/data-([a-z]+)="([^"]*)"/g, function (all2, k, v) { o[k] = v; return all2; });
      return {
        up: num(o.u), upTxt: val(o.ut), left: num(o.l), leftTxt: val(o.lt),
        bin: num(o.i), bout: num(o.o), remain: num(o.r), limit: num(o.lim)
      };
    }
    function secs(v, t) { return !isNaN(v) ? v : parseMT(t); }

    var reloadAt = 0;
    function paint() {
      var gone = (now() - base) / 1000;
      var up = secs(data.up, data.upTxt), left = secs(data.left, data.leftTxt);
      var hasLeft = !!data.leftTxt && !isNaN(left);
      if (!isNaN(up)) { text(el('v-up'), fmtMT(up + gone)); }
      if (hasLeft) {
        var l = Math.max(0, left - gone);
        text(el('v-left'), fmtMT(l));
        text(el('h-left'), fmtClock(l));
        if (l <= 0 && !reloadAt) { reloadAt = setTimeout(function () { w.location.reload(); }, 4000); }
      }
    }
    function paintStatic() {
      var left = secs(data.left, data.leftTxt), hasLeft = !!data.leftTxt && !isNaN(left);
      var hl = el('h-left'), vl = el('v-left');
      if (!hasLeft) {
        text(hl, 'غير محدود');
        addC(hl, 'inf');
        text(vl, 'غير محدود');
        text(el('h-end'), 'وقت مفتوح بلا حدود');
      } else {
        remC(hl, 'inf');
        var end = new Date(now() + Math.max(0, left - (now() - base) / 1000) * 1000), today = new Date(), tm = new Date(today.getTime() + 86400000);
        var when = end.toDateString() === today.toDateString() ? 'الساعة ' : end.toDateString() === tm.toDateString() ? 'غداً الساعة ' : DAYS[end.getDay()] + ' ' + dateShort(end) + ' - ';
        text(el('h-end'), 'ينتهي الاتصال ' + when + time12(end, false));
      }
      if (!isNaN(data.bout)) { text(el('v-down'), fmtBytes(data.bout)); }
      if (!isNaN(data.bin)) { text(el('v-upl'), fmtBytes(data.bin)); }
      if (!isNaN(data.bin) || !isNaN(data.bout)) { text(el('h-total'), fmtBytes((data.bin || 0) + (data.bout || 0))); }
      var q = el('quota');
      if (q) {
        if (!isNaN(data.remain)) {
          q.hidden = false;
          text(el('q-left'), fmtBytes(data.remain));
          var bar = el('q-bar');
          if (!isNaN(data.limit) && data.limit > 0) {
            var pct = Math.max(0, Math.min(100, data.remain / data.limit * 100));
            bar.style.width = pct.toFixed(1) + '%';
            text(el('q-of'), fmtBytes(data.limit));
            el('q-of-w').hidden = false;
          } else {
            bar.parentNode.hidden = true;
          }
        } else {
          q.hidden = true;
        }
      }
    }
    paintStatic();
    paint();
    setInterval(paint, 1000);

    // refresh the numbers quietly instead of reloading the page
    var every = Math.max(10, CFG.statusRefresh | 0 || 30) * 1000;
    function refresh() {
      if (!w.XMLHttpRequest) { return; }
      var x = new XMLHttpRequest(), href = w.location.href.replace(/#.*$/, '');
      try {
        x.open('GET', href + (href.indexOf('?') < 0 ? '?' : '&') + 'r=' + now(), true);
        x.setRequestHeader('Cache-Control', 'no-cache');
      } catch (e) { return; }
      x.onreadystatechange = function () {
        if (x.readyState !== 4) { return; }
        if (x.status === 200) {
          var fresh = fromHtml(x.responseText || '');
          if (!fresh) { w.location.reload(); return; }   // session ended: let the router show the right page
          data = fresh;
          base = now();
          paintStatic();
          paint();
        }
      };
      x.send(null);
    }
    setInterval(refresh, every);

    // copy IP / MAC / username with a tap
    var rows = all('.row[data-copy]');
    for (var i = 0; i < rows.length; i++) { addC(rows[i], 'copyable'); }

    // logout with confirmation
    var sh = sheet('sheet-logout');
    on(el('logout'), 'click', function () { if (sh) { sh.open(); } else { d.forms.logout.submit(); } });
    on(el('logout-yes'), 'click', function () {
      var b = this;
      addC(b, 'busy');
      buzz(20);
      d.forms.logout.submit();
      setTimeout(function () { remC(b, 'busy'); }, 8000);
    });
  }

  // ------------------------------------------------------------------ start
  function start() {
    clock();
    netState();
    bindCopy();
    var page = MT.page || d.body.getAttribute('data-page');
    if (page === 'login') { loginPage(); }
    if (page === 'alogin') { aloginPage(); }
    if (page === 'logout') { logoutPage(); }
    if (page === 'error') { errorPage(); }
    if (page === 'status') { statusPage(); }
  }
  if (d.readyState === 'loading') { on(d, 'DOMContentLoaded', start); } else { start(); }
})(window, document);
