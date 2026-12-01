/* ==========================================================================
   MADIX NEXUS — السكربت العام
   ========================================================================== */
(function () {
  'use strict';

  var doc = document;
  var root = doc.documentElement;
  var csrf = (doc.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var base = (doc.querySelector('meta[name="base-url"]') || {}).content || '';
  var iconsUrl = (doc.querySelector('meta[name="icons-url"]') || {}).content || '';

  function $(sel, ctx) { return (ctx || doc).querySelector(sel); }
  function $$(sel, ctx) { return Array.prototype.slice.call((ctx || doc).querySelectorAll(sel)); }
  function on(el, ev, sel, fn) {
    el.addEventListener(ev, function (e) {
      var t = e.target.closest(sel);
      if (t && el.contains(t)) { fn.call(t, e, t); }
    });
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function icon(name, cls) {
    return '<svg class="icon' + (cls ? ' ' + cls : '') + '" aria-hidden="true"><use href="' + iconsUrl + '#i-' + name + '"></use></svg>';
  }

  // ------------------------------------------------------------------------
  // الوضع الفاتح/الداكن: فاتح دائماً ما لم يختر المستخدم الداكن، ولا يتبع إعداد الجهاز
  // ------------------------------------------------------------------------
  // الأسود الكامل (OLED، البند 88) يُرسم فوق الداكن: data-theme="dark" وdata-theme-pref="black"
  function applyTheme(pref) {
    var t = pref === 'dark' || pref === 'black' ? 'dark' : 'light';
    root.setAttribute('data-theme', t);
    root.setAttribute('data-theme-pref', pref === 'black' ? 'black' : t);
    doc.dispatchEvent(new CustomEvent('themechange', { detail: { theme: t, pref: pref } }));
  }
  on(doc, 'click', '[data-theme-set]', function (e, el) {
    e.preventDefault();
    var pref = el.getAttribute('data-theme-set');
    pref = pref === 'dark' || pref === 'black' ? pref : 'light';
    applyTheme(pref);
    try { localStorage.setItem('sn-theme', pref); } catch (err) {}
    if (doc.querySelector('meta[name="auth"]')) { api(base + '/account/theme', { method: 'POST', data: { theme: pref }, silent: true }).catch(function () {}); }
    closeDropdowns();
  });

  // ------------------------------------------------------------------------
  // انقطاع الاتصال: شريط صغير أعلى الشاشة ما دام الخادم غير متاح، والطلبات تنتظر عودته ثم تُعاد تلقائياً
  // بمفتاح منع التكرار نفسه، فلا تُنفَّذ عملية مرتين (لا بيع ولا دفعة مكررة)
  // ------------------------------------------------------------------------
  function uid() {
    var c = window.crypto || window.msCrypto;
    if (c && c.randomUUID) { return c.randomUUID().replace(/-/g, ''); }
    var a = new Uint8Array(16);
    if (c && c.getRandomValues) { c.getRandomValues(a); } else { for (var i = 0; i < 16; i++) { a[i] = Math.floor(Math.random() * 256); } }
    return Array.prototype.map.call(a, function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
  }
  var net = (function () {
    var down = false, bar = null, hideTimer = null, pingTimer = null, waiters = [];
    function show(back) {
      if (!doc.body) { return; }
      if (!bar) {
        bar = doc.createElement('div');
        bar.className = 'net-bar';
        bar.setAttribute('role', 'status');
        bar.setAttribute('aria-live', 'polite');
        doc.body.appendChild(bar);
      }
      clearTimeout(hideTimer);
      bar.classList.toggle('is-back', back);
      bar.innerHTML = back ? icon('wifi') + '<span>عاد الاتصال</span>' : icon('wifi-off') + '<span>انقطع الاتصال</span>';
      void bar.offsetWidth;
      bar.classList.add('is-visible');
      if (back) { hideTimer = setTimeout(function () { bar.classList.remove('is-visible'); }, 2200); }
    }
    function ping() {
      clearTimeout(pingTimer);
      if (!down) { return; }
      fetch(base + '/health', { cache: 'no-store', credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { if (r.status >= 500) { throw new Error('down'); } up(); })
        .catch(function () { pingTimer = setTimeout(ping, 4000); });
    }
    function goDown() {
      if (down) { return; }
      down = true;
      show(false);
      pingTimer = setTimeout(ping, navigator.onLine === false ? 4000 : 1500);
    }
    function up() {
      clearTimeout(pingTimer);
      if (!down) { return; }
      down = false;
      show(true);
      var w = waiters; waiters = [];
      w.forEach(function (f) { f(); });
    }
    function whenUp(fn) { if (down) { waiters.push(fn); } else { fn(); } }
    window.addEventListener('offline', goDown);
    window.addEventListener('online', function () { if (down) { ping(); } });
    doc.addEventListener('DOMContentLoaded', function () { if (navigator.onLine === false) { goDown(); } });
    return { down: goDown, up: up, whenUp: whenUp, isDown: function () { return down; } };
  })();
  /** انتظار عودة الاتصال، بحد أقصى ms */
  function waitUp(ms) {
    return new Promise(function (resolve, reject) {
      var t = setTimeout(function () { reject(new Error('offline')); }, Math.max(0, ms));
      net.whenUp(function () { clearTimeout(t); resolve(); });
    });
  }

  // ------------------------------------------------------------------------
  // الطلبات
  // ------------------------------------------------------------------------
  function api(url, opts) {
    opts = opts || {};
    var method = (opts.method || 'GET').toUpperCase();
    var headers = { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (opts.headers) { Object.keys(opts.headers).forEach(function (k) { headers[k] = opts.headers[k]; }); }
    var body = null;
    if (method !== 'GET') {
      headers['X-CSRF-Token'] = csrf;
      // مفتاح منع التكرار: واحد لهذه العملية، يبقى نفسه في كل إعادة محاولة
      var field = opts.form && opts.form.querySelector ? opts.form.querySelector('input[name="_idem"]') : null;
      headers['Idempotency-Key'] = opts.key || (field && field.value) || uid();
      if (opts.form) {
        body = opts.form instanceof FormData ? opts.form : new FormData(opts.form);
      } else {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(opts.data || {});
      }
    }
    // بلا رد من الخادم (انقطاع): انتظار عودة الاتصال ثم الطلب نفسه من جديد، حتى دقيقتين للتعديل و30 ثانية للقراءة
    var deadline = Date.now() + (opts.wait || (method === 'GET' ? 30000 : 120000));
    function send() {
      return fetch(url, { method: method, headers: headers, body: body, credentials: 'same-origin' })
        .then(function (res) {
          if (net.isDown()) { net.up(); }
          // الطلب نفسه ما زال قيد التنفيذ على الخادم (إعادة سابقة لم تنتهِ): انتظار قصير ثم النتيجة المحفوظة
          if (res.status === 409 && Date.now() < deadline && res.headers.get('Retry-After')) {
            return new Promise(function (r) { setTimeout(r, 1500); }).then(send);
          }
          return res;
        }, function (err) {
          if (opts.retry === false || Date.now() >= deadline) { throw err; }
          net.down();
          return waitUp(deadline - Date.now()).then(send, function () { throw err; });
        });
    }
    return send()
      .then(function (res) {
        return res.text().then(function (text) {
          var data;
          try { data = text ? JSON.parse(text) : {}; } catch (e) { data = { ok: false, message: 'استجابة غير صالحة من الخادم.' }; }
          if (!res.ok || data.ok === false) {
            var err = new Error(data.message || 'تعذّر تنفيذ الطلب.');
            err.data = data; err.status = res.status;
            if (res.status === 401) { window.location.href = base + '/login'; }
            throw err;
          }
          return data;
        });
      })
      .catch(function (err) {
        if (!err.status && !err.data) { err.message = 'تعذّر الاتصال بالخادم.'; }
        if (!opts.silent) { toast('error', err.message); }
        throw err;
      });
  }

  // ------------------------------------------------------------------------
  // الإشعارات العائمة
  // ------------------------------------------------------------------------
  // action (اختياري): زر داخل الإشعار {label, run} — «تراجع» بعد الحذف مثلاً
  function toast(type, message, timeout, action) {
    var box = $('.toasts');
    if (!box) { box = doc.createElement('div'); box.className = 'toasts'; doc.body.appendChild(box); }
    var icons = { success: 'circle-check', error: 'circle-x', danger: 'circle-x', warning: 'triangle-alert', info: 'info' };
    var el = doc.createElement('div');
    el.className = 'toast toast-' + type;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    el.innerHTML = icon(icons[type] || 'info') + '<div>' + esc(message) + '</div>' +
      (action ? '<button type="button" class="toast-action">' + esc(action.label) + '</button>' : '') +
      '<button type="button" class="toast-close" aria-label="إغلاق">' + icon('x', 'icon-sm') + '</button>';
    box.appendChild(el);
    var remove = function () {
      el.classList.add('is-leaving');
      setTimeout(function () { if (el.parentNode) { el.parentNode.removeChild(el); } }, 200);
    };
    el.querySelector('.toast-close').addEventListener('click', remove);
    if (action) {
      var btn = el.querySelector('.toast-action');
      btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.classList.add('is-loading');
        Promise.resolve(action.run()).then(remove, function () { btn.disabled = false; btn.classList.remove('is-loading'); });
      });
    }
    setTimeout(remove, timeout || (type === 'error' ? 7000 : 4500));
  }

  // التراجع عن الحذف: الإجراء يعيد العنصر كما كان ثم تُحدَّث الصفحة
  function undo(token, done) {
    return api(base + '/undo/' + encodeURIComponent(token), { method: 'POST' }).then(function (d) {
      toast('success', d.message || 'تم التراجع.');
      if (typeof done === 'function') { done(d); } else { setTimeout(function () { window.location.reload(); }, 500); }
    });
  }
  /** رسالة نجاح بزر «تراجع» بعد حذف من صفحة تفاعلية (ردّ JSON فيه undo) */
  function undoToast(message, token, done) {
    if (!token) { toast('success', message); return; }
    toast('success', message, 10000, { label: 'تراجع', run: function () { return undo(token, done); } });
  }

  // ------------------------------------------------------------------------
  // القوائم المنسدلة
  // ------------------------------------------------------------------------
  // القائمة المفتوحة تُنقل مؤقتاً إلى نهاية الصفحة وتُثبَّت تحت زرّها، فلا يغطيها أي قسم أو جدول أو بطاقة
  // ولا تُقص داخل حاوية قابلة للتمرير، وتعود إلى مكانها الأصلي عند الإغلاق.
  function menuOf(dd) { return dd._menu || $(':scope > .dropdown-menu', dd) || $('.dropdown-menu', dd); }
  function closeDropdowns(except) {
    $$('.dropdown.is-open').forEach(function (d) {
      if (d === except) { return; }
      d.classList.remove('is-open');
      var t = $('[data-dropdown]', d);
      if (t) { t.setAttribute('aria-expanded', 'false'); }
      var m = menuOf(d);
      if (m) {
        m.classList.remove('is-floating', 'is-up');
        m.style.left = m.style.top = m.style.width = m.style.maxHeight = '';
        if (m.parentNode !== d) { d.appendChild(m); }
      }
      d._menu = null;
    });
  }
  function placeDropdown(dd) {
    var m = dd._menu, t = $('[data-dropdown]', dd);
    if (!m || !t || !m.classList.contains('is-floating')) { return; }
    var r = t.getBoundingClientRect(), pad = 8, gap = 6;
    var vw = doc.documentElement.clientWidth, vh = window.innerHeight;
    if (r.bottom < 0 || r.top > vh || (!r.width && !r.height)) { closeDropdowns(); return; }
    m.style.maxHeight = '';
    m.style.width = '';
    var w = m.offsetWidth, h = m.offsetHeight;
    if (w > vw - pad * 2) { w = vw - pad * 2; m.style.width = w + 'px'; }
    var rtl = (doc.documentElement.getAttribute('dir') || 'rtl') === 'rtl';
    var alignStart = m.classList.contains('align-start');
    // مثل القائمة الأصلية: تُحاذى حافة القائمة مع حافة الزر (نهاية السطر افتراضياً، وبدايته مع align-start)
    var left = (rtl !== alignStart) ? r.left : r.right - w;
    left = Math.max(pad, Math.min(left, vw - pad - w));
    var below = vh - r.bottom - gap - pad, above = r.top - gap - pad;
    var up = h > below && above > below;
    var room = Math.max(120, up ? above : below);
    if (h > room) { m.style.maxHeight = room + 'px'; h = room; }
    m.classList.toggle('is-up', up);
    m.style.left = Math.round(left) + 'px';
    m.style.top = Math.round(up ? r.top - gap - h : r.bottom + gap) + 'px';
  }
  function openDropdown(dd) {
    var m = menuOf(dd);
    dd.classList.add('is-open');
    var t = $('[data-dropdown]', dd);
    if (t) { t.setAttribute('aria-expanded', 'true'); }
    if (!m) { return; }
    dd._menu = m;
    m.classList.add('is-floating');
    doc.body.appendChild(m);
    placeDropdown(dd);
  }
  var placeQueued = false;
  function placeOpen() {
    if (placeQueued) { return; }
    placeQueued = true;
    requestAnimationFrame(function () {
      placeQueued = false;
      $$('.dropdown.is-open').forEach(placeDropdown);
    });
  }
  window.addEventListener('scroll', placeOpen, true);
  window.addEventListener('resize', placeOpen);
  window.addEventListener('pagehide', function () { closeDropdowns(); });
  // مستمع واحد على المستند: فتح/إغلاق القائمة، وإغلاقها عند النقر خارجها أو على أحد عناصرها
  doc.addEventListener('click', function (e) {
    var toggle = e.target.closest('[data-dropdown]');
    if (toggle) {
      e.preventDefault();
      var dd = toggle.closest('.dropdown');
      var open = dd.classList.contains('is-open');
      closeDropdowns();
      if (!open) { openDropdown(dd); }
      return;
    }
    if (!e.target.closest('.dropdown-menu') || e.target.closest('.dropdown-item')) { closeDropdowns(); }
  });
  doc.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeDropdowns(); doc.body.classList.remove('sidebar-open'); }
  });

  // ------------------------------------------------------------------------
  // القائمة الجانبية على الجوال
  // ------------------------------------------------------------------------
  // إظهار الرابط النشط داخل القائمة بتمرير القائمة وحدها، دون تحريك الصفحة
  function revealActiveNav() {
    var nav = $('.sidebar-nav'), act = nav && $('.nav-link.is-active', nav);
    if (!act) { return; }
    var n = nav.getBoundingClientRect(), a = act.getBoundingClientRect();
    if (a.top < n.top || a.bottom > n.bottom) {
      nav.scrollTop += (a.top - n.top) - (nav.clientHeight - a.height) / 2;
    }
  }
  on(doc, 'click', '[data-sidebar-toggle]', function () {
    if (doc.body.classList.toggle('sidebar-open')) { revealActiveNav(); }
  });
  on(doc, 'click', '.backdrop', function () { doc.body.classList.remove('sidebar-open'); });
  on(doc, 'click', '[data-sidebar-close]', function () { doc.body.classList.remove('sidebar-open'); });

  // ------------------------------------------------------------------------
  // القائمة الجانبية: طي الأقسام (يُحفظ في المتصفح)، البحث السريع (Ctrl+K)، وتلاشي حواف التمرير
  // ------------------------------------------------------------------------
  (function () {
    var side = $('.sidebar[data-nav]'), nav = side && $('[data-nav-scroll]', side);
    if (!nav) { return; }
    var store = 'sn-nav-' + side.getAttribute('data-nav');
    var search = $('[data-nav-search]', side), empty = $('[data-nav-empty]', nav);
    var groups = $$('.nav-group', nav);
    var closed = [];
    try { closed = JSON.parse(localStorage.getItem(store) || '[]'); } catch (err) { closed = []; }
    if (!Array.isArray(closed)) { closed = []; }

    // ظلّا حافتي التمرير على الغلاف (لا على حاوية التمرير): يُحدَّثان مرة لكل إطار وعند التغيّر فقط
    var shell = nav.closest('[data-nav-body]') || nav, fadeNow = '', fadeQueued = false, lastY = 0, scrollable = null;
    function fadeApply() {
      fadeQueued = false;
      lastY = nav.scrollTop;
      var top = lastY > 2, bottom = lastY + nav.clientHeight < nav.scrollHeight - 2;
      // التمرير يبقى داخل القائمة حين يكون فيها ما يُمرَّر (CSS: .sidebar-nav.is-scrollable)
      var can = nav.scrollHeight > nav.clientHeight + 1;
      if (can !== scrollable) { scrollable = can; nav.classList.toggle('is-scrollable', can); }
      var v = (top ? 'top ' : '') + (bottom ? 'bottom' : '');
      if (v === fadeNow) { return; }
      fadeNow = v;
      if (v) { shell.setAttribute('data-fade', v.trim()); } else { shell.removeAttribute('data-fade'); }
    }
    function fade() {
      if (fadeQueued) { return; }
      fadeQueued = true;
      requestAnimationFrame(fadeApply);
    }
    // موضع التمرير يُحفظ للجلسة ويُستعاد قبل رسم الصفحة التالية (partials/nav-restore)، فلا تقفز القائمة عند التنقل.
    // يُقرأ أثناء التمرير (في إطار الرسم) لا عند مغادرة الصفحة: القراءة عند المغادرة تفرض حساب التخطيط وتؤخر فتح الصفحة التالية
    var saveTimer = null;
    function savePos() {
      try { sessionStorage.setItem(store + '-y', String(Math.round(lastY))); } catch (err) {}
    }
    function savePosSoon() {
      clearTimeout(saveTimer);
      saveTimer = setTimeout(savePos, 160);
    }
    function setGroup(g, collapse) {
      g.classList.toggle('is-collapsed', collapse);
      var t = $('[data-nav-toggle]', g);
      if (t) { t.setAttribute('aria-expanded', collapse ? 'false' : 'true'); }
    }

    // الأقسام المطوية سابقاً تُستعاد دون حركة، وقسم الصفحة الحالية يبقى مفتوحاً دائماً.
    // عادةً تكون مطوية مسبقاً قبل الرسم (partials/nav-restore): لا شيء يتغير فلا حاجة لإيقاف الحركة وإعادة حساب القائمة
    var pending = groups.filter(function (g) {
      var name = g.getAttribute('data-nav-group');
      return name && closed.indexOf(name) !== -1 && !$('.nav-link.is-active', g) && !g.classList.contains('is-collapsed');
    });
    if (pending.length) {
      nav.classList.add('no-anim');
      pending.forEach(function (g) { setGroup(g, true); });
      void nav.offsetHeight;
      nav.classList.remove('no-anim');
    }
    revealActiveNav();
    // ظلّا الحافتين يُضبطان فوراً عند فتح الصفحة بلا حركة تلاشٍ (الحركة للتمرير فقط)
    shell.classList.add('is-init');
    fadeApply();
    void shell.offsetHeight;
    requestAnimationFrame(function () { shell.classList.remove('is-init'); });
    nav.addEventListener('scroll', function () { fade(); savePosSoon(); }, { passive: true });
    window.addEventListener('resize', fade);
    window.addEventListener('pagehide', savePos);
    on(doc, 'click', '[data-sidebar-toggle]', function () { requestAnimationFrame(fade); });

    on(nav, 'click', '[data-nav-toggle]', function (e, t) {
      if (nav.classList.contains('is-searching')) { return; }
      var g = t.closest('.nav-group'), name = g.getAttribute('data-nav-group');
      var collapse = !g.classList.contains('is-collapsed');
      g.classList.add('is-toggling');
      setGroup(g, collapse);
      clearTimeout(g.navTimer);
      g.navTimer = setTimeout(function () { g.classList.remove('is-toggling'); fade(); }, 320);
      closed = closed.filter(function (n) { return n !== name; });
      if (collapse) { closed.push(name); }
      try { localStorage.setItem(store, JSON.stringify(closed)); } catch (err) {}
    });

    if (!search) { return; }
    // توحيد الكتابة العربية: الهمزات والتاء المربوطة والألف المقصورة والتشكيل
    function norm(s) {
      return String(s || '').toLowerCase().replace(/[ً-ْـ]/g, '')
        .replace(/[أإآٱ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').replace(/ؤ/g, 'و').replace(/ئ/g, 'ي')
        .replace(/\s+/g, ' ').trim();
    }
    var links = $$('.nav-link', nav).map(function (a) {
      var span = $('.nav-text', a), text = span ? span.textContent : '', g = a.closest('.nav-group');
      return { a: a, span: span, text: text, n: norm(text), g: g, gn: norm(g.getAttribute('data-nav-group') || '') };
    });
    function paint(it, words) {
      if (!it.span) { return; }
      if (!words.length || it.n.length !== it.text.length) { it.span.textContent = it.text; return; }
      var marks = [];
      words.forEach(function (w) { var i = it.n.indexOf(w); if (i >= 0) { marks.push([i, i + w.length]); } });
      marks.sort(function (x, y) { return x[0] - y[0]; });
      var html = '', at = 0;
      marks.forEach(function (m) {
        var from = Math.max(m[0], at);
        if (m[1] <= from) { return; }
        html += esc(it.text.slice(at, from)) + '<mark class="nav-hit">' + esc(it.text.slice(from, m[1])) + '</mark>';
        at = m[1];
      });
      it.span.innerHTML = html + esc(it.text.slice(at));
    }
    function visible() { return links.filter(function (it) { return !it.a.hidden && !it.g.hidden; }); }
    // كل كلمة يجب أن تظهر في اسم الصفحة أو اسم قسمها («سجل Hot Spot» ← سجل الدخول في قسم Hot Spot)
    function filter() {
      var q = norm(search.value), words = q ? q.split(' ') : [], any = false;
      nav.classList.toggle('is-searching', q !== '');
      groups.forEach(function (g) { g.navShown = 0; });
      links.forEach(function (it) {
        var hay = it.n + ' ' + it.gn;
        var hit = words.every(function (w) { return hay.indexOf(w) !== -1; });
        it.a.hidden = !hit;
        paint(it, hit ? words : []);
        if (hit) { it.g.navShown++; any = true; }
      });
      groups.forEach(function (g) { g.hidden = !g.navShown; });
      if (empty) { empty.hidden = any || q === ''; }
      if (q) { nav.scrollTop = 0; }
      fade();
    }
    search.addEventListener('input', filter);
    search.addEventListener('keydown', function (e) {
      var list = visible();
      if (e.key === 'Enter') {
        e.preventDefault();
        if (search.value.trim() !== '' && list[0]) { list[0].a.click(); }
      } else if (e.key === 'ArrowDown' && list[0]) {
        e.preventDefault();
        list[0].a.focus();
      } else if (e.key === 'Escape' && search.value !== '') {
        e.stopPropagation();
        search.value = '';
        filter();
      }
    });
    // الأسهم تتنقل بين الروابط الظاهرة، والسهم للأعلى من أول رابط يعود إلى البحث
    nav.addEventListener('keydown', function (e) {
      if ((e.key !== 'ArrowDown' && e.key !== 'ArrowUp') || !e.target.classList.contains('nav-link')) { return; }
      var list = visible().map(function (it) { return it.a; }), i = list.indexOf(e.target);
      if (i === -1) { return; }
      e.preventDefault();
      var next = e.key === 'ArrowDown' ? list[i + 1] : (i === 0 ? search : list[i - 1]);
      if (next) { next.focus(); }
    });
    doc.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || (e.code !== 'KeyK' && e.key !== 'k' && e.key !== 'K')) { return; }
      // لوحة الأوامر (إن وُجدت) تتولى Ctrl K
      if (doc.querySelector('meta[name="palette-src"]')) { return; }
      e.preventDefault();
      if (getComputedStyle(side).visibility === 'hidden') { doc.body.classList.add('sidebar-open'); }
      requestAnimationFrame(function () { search.focus(); search.select(); });
    });
    if (/Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
      var kbd = $('.nav-kbd bdi', side);
      if (kbd) { kbd.textContent = '⌘ K'; }
    }
    // العودة للصفحة من ذاكرة المتصفح قد تُبقي نص البحث
    if (search.value) { filter(); }
    window.addEventListener('pageshow', function () { if (search.value || nav.classList.contains('is-searching')) { filter(); } });
  })();

  // ------------------------------------------------------------------------
  // النوافذ المنبثقة
  // ------------------------------------------------------------------------
  function openModal(id) {
    var m = typeof id === 'string' ? doc.getElementById(id) : id;
    if (!m) { return null; }
    if (typeof m.showModal === 'function') { m.showModal(); } else { m.setAttribute('open', ''); }
    var f = m.querySelector('[autofocus], input:not([type=hidden]), select, textarea');
    if (f) { setTimeout(function () { f.focus(); }, 30); }
    return m;
  }
  function closeModal(m) {
    if (!m) { return; }
    if (typeof m.close === 'function') { m.close(); } else { m.removeAttribute('open'); }
  }
  on(doc, 'click', '[data-modal-open]', function (e, el) {
    e.preventDefault();
    var m = openModal(el.getAttribute('data-modal-open'));
    if (m) { m.dispatchEvent(new CustomEvent('modal:open', { detail: { trigger: el } })); }
  });
  on(doc, 'click', '[data-modal-close]', function (e, el) { e.preventDefault(); closeModal(el.closest('dialog')); });
  doc.addEventListener('click', function (e) {
    if (e.target.tagName === 'DIALOG' && e.target.classList.contains('modal')) {
      var r = e.target.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) { closeModal(e.target); }
    }
  });

  // نافذة التأكيد العامة
  function confirmDialog(message, opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      var dlg = doc.getElementById('confirm-dialog');
      if (!dlg) { resolve(window.confirm(message)); return; }
      dlg.querySelector('.confirm-text').textContent = message;
      var ok = dlg.querySelector('[data-confirm-ok]');
      ok.textContent = opts.okText || 'تأكيد';
      ok.className = 'btn ' + (opts.danger === false ? 'btn-primary' : 'btn-danger');
      dlg.querySelector('.modal-icon').className = 'modal-icon' + (opts.danger === false ? ' is-primary' : '');
      var done = function (val) {
        ok.removeEventListener('click', yes);
        dlg.removeEventListener('close', no);
        closeModal(dlg);
        resolve(val);
      };
      var yes = function () { done(true); };
      var no = function () { done(false); };
      ok.addEventListener('click', yes);
      dlg.addEventListener('close', no);
      openModal(dlg);
      setTimeout(function () { ok.focus(); }, 40);
    });
  }

  on(doc, 'submit', 'form[data-confirm]', function (e, form) {
    if (form.dataset.confirmed === '1') { return; }
    e.preventDefault();
    confirmDialog(form.getAttribute('data-confirm'), { danger: form.getAttribute('data-confirm-type') !== 'primary', okText: form.getAttribute('data-confirm-ok') })
      .then(function (yes) {
        if (yes) { form.dataset.confirmed = '1'; if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); } }
      });
  });
  on(doc, 'click', 'button[data-confirm]:not([type=submit]), a[data-confirm]', function (e, el) {
    e.preventDefault();
    confirmDialog(el.getAttribute('data-confirm'), { danger: el.getAttribute('data-confirm-type') !== 'primary' }).then(function (yes) {
      if (!yes) { return; }
      if (el.tagName === 'A') { window.location.href = el.href; }
      else { el.dispatchEvent(new CustomEvent('confirmed', { bubbles: true })); }
    });
  });
  on(doc, 'click', 'button[type=submit][data-confirm]', function (e, el) {
    if (el.dataset.confirmed === '1') { el.dataset.confirmed = ''; return; }
    e.preventDefault();
    confirmDialog(el.getAttribute('data-confirm'), { danger: el.getAttribute('data-confirm-type') !== 'primary' }).then(function (yes) {
      if (yes) { el.dataset.confirmed = '1'; el.click(); }
    });
  });

  // النماذج: مفتاح منع التكرار لكل نموذج في هذه الصفحة (إعادة الإرسال أو إعادة التحميل بعد انقطاع لا تكرر العملية)،
  // والإرسال بلا اتصال ينتظر عودته ثم يتم تلقائياً
  on(doc, 'submit', 'form', function (e, form) {
    if (e.defaultPrevented || String(form.getAttribute('method') || '').toLowerCase() !== 'post') { return; }
    var target;
    try { target = new URL(form.action, window.location.href); } catch (err) { return; }
    if (target.origin !== window.location.origin) { return; }
    var input = form.querySelector('input[name="_idem"]');
    if (!input) {
      input = doc.createElement('input');
      input.type = 'hidden'; input.name = '_idem';
      form.appendChild(input);
    }
    if (!input.value) { input.value = uid(); }
    if (navigator.onLine !== false && !net.isDown()) { return; }
    e.preventDefault();
    net.down();
    var btn = e.submitter && e.submitter.form === form ? e.submitter : null;
    if (btn) { btn.classList.add('is-loading'); }
    if (form.dataset.waitingNet === '1') { return; }
    form.dataset.waitingNet = '1';
    net.whenUp(function () {
      form.dataset.waitingNet = '';
      if (btn) { btn.classList.remove('is-loading'); }
      if (form.requestSubmit) { form.requestSubmit(btn || undefined); } else { form.submit(); }
    });
  });

  // ------------------------------------------------------------------------
  // الاستجابة الفورية (البند 70): النماذج الصغيرة المعلَّمة data-instant تُرسل في الخلفية والواجهة تتغير فوراً
  // دون انتظار الخادم ولا إعادة تحميل الصفحة؛ إن فشل الطلب تعود كما كانت مع رسالة الخطأ.
  //   data-instant="remove" : الصف يختفي (والحذف القابل للتراجع يُظهر «تراجع» يعيده)
  //   data-instant="read"   : العنصر يصبح مقروءاً
  //   data-instant="toggle" : الزر يتبدّل (data-on-* / data-off-*) والعنصر يُعلَّم is-off
  // الصف: أقرب [data-instant-row] أو tr أو li
  // ------------------------------------------------------------------------
  function instantRow(form) { return form.closest('[data-instant-row], tr, li'); }
  function badgeBy(href, d) {
    $$('.nav-link').forEach(function (a) {
      if (a.getAttribute('href') !== href) { return; }
      var b = $('.nav-badge', a);
      if (!b) { return; }
      var n = Math.max(0, (parseInt(b.textContent, 10) || 0) + d);
      b.hidden = n === 0;
      b.textContent = n > 99 ? '99+' : String(n);
    });
  }
  var instantApply = {
    remove: function (form, row) {
      if (!row) { return function () {}; }
      row.classList.add('is-leaving');
      var t = setTimeout(function () { row.hidden = true; }, 200);
      return function () { clearTimeout(t); row.hidden = false; row.classList.remove('is-leaving'); };
    },
    read: function (form, row) {
      var was = !!(row && row.classList.contains('is-unread'));
      if (row) { row.classList.remove('is-unread'); }
      form.hidden = true;
      if (was && form.getAttribute('data-badge')) { badgeBy(form.getAttribute('data-badge'), -1); }
      return function () {
        if (row && was) { row.classList.add('is-unread'); }
        form.hidden = false;
        if (was && form.getAttribute('data-badge')) { badgeBy(form.getAttribute('data-badge'), 1); }
      };
    },
    toggle: function (form, row) {
      var btn = $('button', form), off = form.getAttribute('data-state') !== 'off';
      function set(isOff) {
        form.setAttribute('data-state', isOff ? 'off' : 'on');
        if (row) { row.classList.toggle('is-off', isOff); }
        var k = isOff ? 'off' : 'on';
        if (btn && form.getAttribute('data-' + k + '-icon')) { btn.innerHTML = icon(form.getAttribute('data-' + k + '-icon')); }
        if (btn && form.getAttribute('data-' + k + '-title')) { btn.title = form.getAttribute('data-' + k + '-title'); }
      }
      set(off);
      return function () { set(!off); };
    }
  };
  on(doc, 'submit', 'form[data-instant]', function (e, form) {
    if (e.defaultPrevented) { return; }
    var apply = instantApply[form.getAttribute('data-instant')];
    if (!apply) { return; }
    e.preventDefault();
    var row = instantRow(form);
    var revert = apply(form, row);
    var fresh = function () { var k = $('input[name="_idem"]', form); if (k) { k.value = ''; } };
    api(form.action, { method: 'POST', form: form, silent: true, headers: { 'X-Instant': '1' } }).then(function (d) {
      if (form.getAttribute('data-instant') === 'remove') {
        undoToast(d.message || 'تم.', d.undo, function () { if (row) { row.hidden = false; row.classList.remove('is-leaving'); } });
      } else if (d.label !== undefined && row) {
        var l = $('[data-instant-label]', row);
        if (l) { l.textContent = d.label; if (d.labelClass) { l.className = d.labelClass; } }
      }
      // تبديل ثانٍ لاحقاً عملية جديدة بمفتاح منع تكرار جديد
      fresh();
    }, function (err) {
      revert();
      toast('error', err.message || 'تعذّر تنفيذ الطلب.');
      fresh();
    });
  });

  // منع الإرسال المزدوج وإظهار حالة التحميل
  on(doc, 'submit', 'form:not([data-no-loading])', function (e, form) {
    if (e.defaultPrevented) { return; }
    var btn = e.submitter || form.querySelector('[type=submit]');
    if (btn && !btn.hasAttribute('data-no-loading')) {
      setTimeout(function () { btn.classList.add('is-loading'); btn.disabled = true; }, 0);
      setTimeout(function () { btn.classList.remove('is-loading'); btn.disabled = false; }, 15000);
    }
  });

  // ------------------------------------------------------------------------
  // الجداول: تحديد الكل والإجراءات الجماعية
  // ------------------------------------------------------------------------
  function refreshBulk(scope) {
    var checks = $$('[data-row-check]', scope);
    var selected = checks.filter(function (c) { return c.checked; });
    checks.forEach(function (c) { var tr = c.closest('tr'); if (tr) { tr.classList.toggle('is-selected', c.checked); } });
    var all = $('[data-select-all]', scope);
    if (all) {
      all.checked = selected.length > 0 && selected.length === checks.length;
      all.indeterminate = selected.length > 0 && selected.length < checks.length;
    }
    var bar = $('.bulkbar', scope);
    if (bar) {
      bar.classList.toggle('is-visible', selected.length > 0);
      var c = $('[data-selected-count]', bar);
      if (c) { c.textContent = selected.length; }
    }
  }
  on(doc, 'change', '[data-select-all]', function (e, el) {
    var scope = el.closest('[data-bulk-scope]') || doc;
    $$('[data-row-check]', scope).forEach(function (c) { c.checked = el.checked; });
    refreshBulk(scope);
  });
  on(doc, 'change', '[data-row-check]', function (e, el) {
    refreshBulk(el.closest('[data-bulk-scope]') || doc);
  });
  // التحديد بمدى: Shift مع النقر يحدد (أو يلغي) كل الصفوف بين آخر صف ضُغط وهذا الصف
  var lastCheck = null;
  on(doc, 'click', '[data-row-check]', function (e, el) {
    var scope = el.closest('[data-bulk-scope]') || doc;
    if (e.shiftKey && lastCheck && lastCheck !== el && scope.contains(lastCheck)) {
      var list = $$('[data-row-check]', scope).filter(function (c) { return !c.disabled; });
      var a = list.indexOf(lastCheck), b = list.indexOf(el);
      if (a !== -1 && b !== -1) {
        list.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (c) { c.checked = el.checked; });
        refreshBulk(scope);
      }
    }
    lastCheck = el;
  });
  // إلغاء التحديد: زر الإغلاق في الشريط أو Escape
  function clearBulk(scope) {
    $$('[data-row-check]', scope).forEach(function (c) { c.checked = false; });
    refreshBulk(scope);
  }
  $$('.bulkbar').forEach(function (bar) {
    if ($('.bulkbar-close', bar)) { return; }
    var x = doc.createElement('button');
    x.type = 'button';
    x.className = 'btn btn-ghost btn-icon btn-sm bulkbar-close';
    x.setAttribute('aria-label', 'إلغاء التحديد');
    x.innerHTML = icon('x');
    bar.appendChild(x);
  });
  on(doc, 'click', '.bulkbar-close', function (e, x) { clearBulk(x.closest('[data-bulk-scope]') || doc); });
  doc.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || doc.querySelector('dialog[open]')) { return; }
    var bar = doc.querySelector('.bulkbar.is-visible');
    if (bar) { clearBulk(bar.closest('[data-bulk-scope]') || doc); }
  });
  // الإجراء الجماعي ينسخ المعرّفات المحددة إلى النموذج قبل الإرسال
  on(doc, 'submit', 'form[data-bulk-form]', function (e, form) {
    var scope = form.closest('[data-bulk-scope]') || doc;
    $$('input[data-bulk-id]', form).forEach(function (i) { i.parentNode.removeChild(i); });
    $$('[data-row-check]:checked', scope).forEach(function (c) {
      var i = doc.createElement('input');
      i.type = 'hidden'; i.name = 'ids[]'; i.value = c.value; i.setAttribute('data-bulk-id', '');
      form.appendChild(i);
    });
  });

  // ------------------------------------------------------------------------
  // أدوات صغيرة
  // ------------------------------------------------------------------------
  on(doc, 'change', '[data-autosubmit]', function (e, el) { el.form && el.form.submit(); });

  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var ta = doc.createElement('textarea');
      ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
      doc.body.appendChild(ta); ta.select();
      try { doc.execCommand('copy') ? resolve() : reject(); } catch (err) { reject(err); }
      doc.body.removeChild(ta);
    });
  }
  on(doc, 'click', '[data-copy], [data-copy-target]', function (e, el) {
    e.preventDefault();
    var text = el.getAttribute('data-copy');
    if (text === null) {
      var t = $(el.getAttribute('data-copy-target'));
      text = t ? (t.value !== undefined && t.tagName !== 'PRE' && t.tagName !== 'DIV' ? t.value : t.textContent) : '';
    }
    copyText(text).then(function () { toast('success', 'تم النسخ.'); }, function () { toast('error', 'تعذّر النسخ.'); });
  });

  on(doc, 'click', '.toggle-pass', function (e, el) {
    e.preventDefault();
    var input = el.parentNode.querySelector('input');
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    el.innerHTML = icon(show ? 'eye-off' : 'eye');
  });

  // كشف القيم المخفية (كلمات المرور في الجداول)
  on(doc, 'click', '[data-reveal]', function (e, el) {
    e.preventDefault();
    var v = el.getAttribute('data-reveal');
    el.outerHTML = '<span class="mono">' + esc(v) + '</span>';
  });

  // التبويب النشط يظهر كاملاً في شريط التبويبات القابل للتمرير (على الجوال)، بلا تحريك الصفحة
  // center: يوضع التبويب في وسط الشريط إن كان مخفياً (عند فتح الصفحة)
  function revealTab(el, center) {
    var g = el && el.closest('[data-tabs], .tabs');
    if (!g || g.scrollWidth <= g.clientWidth + 1) { return; }
    var gr = g.getBoundingClientRect(), r = el.getBoundingClientRect();
    if (r.left >= gr.left - 1 && r.right <= gr.right + 1) { return; }
    if (center) { g.scrollLeft += (r.left + r.width / 2) - (gr.left + gr.width / 2); }
    else if (r.left < gr.left) { g.scrollLeft -= gr.left - r.left + 16; }
    else { g.scrollLeft += r.right - gr.right + 16; }
  }

  // أشرطة التبويبات التي تنقل بين الصفحات (روابط ?tab=): يُحفظ موضع تمرير الشريط للجلسة ويُستعاد فور فتح الصفحة التالية،
  // ثم يُتأكد أن التبويب المختار ظاهر كاملاً، فلا يرجع الشريط إلى أول التبويبات عند الاختيار ولا بعد تحديث الصفحة
  (function () {
    $$('.tabs').forEach(function (g, i) {
      var key = 'sn-tabs:' + location.pathname + ':' + i, timer = null;
      var save = function () { try { sessionStorage.setItem(key, String(Math.round(g.scrollLeft))); } catch (err) {} };
      var active = $('.tab.is-active', g);
      if (g.scrollWidth > g.clientWidth + 1) {
        var saved = null;
        try { saved = sessionStorage.getItem(key); } catch (err) {}
        if (saved !== null && isFinite(+saved)) { g.scrollLeft = +saved; }
        if (active) { revealTab(active, true); }
      }
      // تغيّر عرض النص بعد تحميل الخطوط يغيّر مواضع التبويبات
      if (active && doc.fonts && doc.fonts.ready) { doc.fonts.ready.then(function () { revealTab(active, true); }); }
      g.addEventListener('scroll', function () { clearTimeout(timer); timer = setTimeout(save, 120); }, { passive: true });
      g.addEventListener('click', save);
      window.addEventListener('pagehide', save);
    });
  })();

  // أسهم الأقسام على طرفي شريط التبويبات حين لا يتسع لكل الأقسام: السهم يحرّك الشريط فقط (لا يفتح قسماً)،
  // ويظهر كل سهم حين تكون في جهته أقسام مخفية. الشريط الذي يتسع لأقسامه لا يتغير؛ والسهمان فوق طرفيه فلا تتحرك الصفحة عند ظهورهما.
  (function () {
    var arrow = function (kind) {
      var b = doc.createElement('button');
      b.type = 'button';
      b.className = 'tabs-arrow is-' + kind;
      b.setAttribute('data-tabs-' + kind, '');
      b.setAttribute('aria-label', kind === 'prev' ? 'الأقسام السابقة' : 'الأقسام التالية');
      b.title = b.getAttribute('aria-label');
      b.hidden = true;
      b.innerHTML = icon(kind === 'prev' ? 'chevron-right' : 'chevron-left');
      return b;
    };
    var tabsOf = function (g) {
      return $$('.tab', g).filter(function (t) { return !t.hidden && !t.disabled && t.offsetParent !== null; });
    };
    // «السابق» في بداية الشريط (اليمين بالعربية) و«التالي» في نهايته، بحسب اتجاه الصفحة
    var rtlOf = function (g) { return getComputedStyle(g).direction === 'rtl'; };
    var update = function (g) {
      var bar = g.parentNode, list = tabsOf(g), over = g.scrollWidth > g.clientWidth + 1;
      var gr = g.getBoundingClientRect(), left = Infinity, right = -Infinity;
      list.forEach(function (t) { var r = t.getBoundingClientRect(); if (r.left < left) { left = r.left; } if (r.right > right) { right = r.right; } });
      var moreLeft = over && left < gr.left - 2, moreRight = over && right > gr.right + 2, rtl = rtlOf(g);
      $('[data-tabs-prev]', bar).hidden = !(rtl ? moreRight : moreLeft);
      $('[data-tabs-next]', bar).hidden = !(rtl ? moreLeft : moreRight);
    };
    // تحريك الشريط نحو جهة السهم بمقدار معظم عرضه الظاهر
    var slide = function (g, kind) {
      var step = Math.max(120, Math.round(g.clientWidth * 0.7));
      var dx = (kind === 'next' ? 1 : -1) * (rtlOf(g) ? -1 : 1) * step;
      if (typeof g.scrollBy === 'function') { g.scrollBy({ left: dx, behavior: 'smooth' }); } else { g.scrollLeft += dx; }
    };
    var init = function (g) {
      var bar = g.parentNode;
      if (!bar || !bar.classList) { return; }
      if (!bar.classList.contains('tabs-bar')) {
        if (g.scrollWidth <= g.clientWidth + 1) { return; }
        bar = doc.createElement('div');
        bar.className = 'tabs-bar';
        g.parentNode.insertBefore(bar, g);
        bar.appendChild(g);
      }
      if (g.getAttribute('data-arrows')) { update(g); return; }
      g.setAttribute('data-arrows', '1');
      if (!$('[data-tabs-prev]', bar)) { bar.insertBefore(arrow('prev'), g); }
      if (!$('[data-tabs-next]', bar)) { bar.appendChild(arrow('next')); }
      $('[data-tabs-prev]', bar).addEventListener('click', function () { slide(g, 'prev'); });
      $('[data-tabs-next]', bar).addEventListener('click', function () { slide(g, 'next'); });
      var raf = 0;
      g.addEventListener('scroll', function () {
        if (raf) { return; }
        raf = (window.requestAnimationFrame || setTimeout)(function () { raf = 0; update(g); });
      }, { passive: true });
      g.addEventListener('click', function () { setTimeout(function () { update(g); }, 0); });
      update(g);
    };
    var all = function () { $$('.tabs').forEach(init); };
    all();
    if (doc.fonts && doc.fonts.ready) { doc.fonts.ready.then(all); }
    var rt = null;
    window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(all, 150); }, { passive: true });
  })();

  // القوائم الطويلة على اللمس (.scroll-box): أول ستة عناصر مع الصفحة وزر «عرض الكل» يفتحها في مكانها،
  // بدل صندوق تمرير داخل الصفحة يحبس الإصبع (على الكمبيوتر تبقى بارتفاعها المحدود)
  (function () {
    if (!window.matchMedia || !window.matchMedia('(hover: none), (pointer: coarse)').matches) { return; }
    $$('.scroll-box').forEach(function (box) {
      var n = Array.prototype.filter.call(box.children, function (c) { return c.classList.contains('list-item'); }).length;
      if (n <= 6) { return; }
      var more = 'عرض الكل' + ' (' + n + ')';
      var b = doc.createElement('button');
      b.type = 'button';
      b.className = 'scroll-more';
      b.innerHTML = '<span></span>' + icon('chevron-down');
      b.firstChild.textContent = more;
      b.setAttribute('aria-expanded', 'false');
      b.addEventListener('click', function () {
        var open = box.classList.toggle('is-open');
        b.firstChild.textContent = open ? 'عرض أقل' : more;
        b.setAttribute('aria-expanded', open ? 'true' : 'false');
        b.lastChild.style.transform = open ? 'rotate(180deg)' : '';
      });
      box.parentNode.insertBefore(b, box.nextSibling);
    });
  })();

  // التبويبات داخل الصفحة
  on(doc, 'click', '[data-tab]', function (e, el) {
    e.preventDefault();
    var group = el.closest('[data-tabs]');
    var name = el.getAttribute('data-tab');
    $$('[data-tab]', group).forEach(function (t) { t.classList.toggle('is-active', t === el); });
    // شريط فيه سهما الأقسام: لوحات التبويبات بجانب الشريط لا داخله
    var scope = group.parentNode.classList.contains('tabs-bar') ? group.parentNode.parentNode : group.parentNode;
    $$('[data-tab-panel]', scope).forEach(function (p) {
      if (p.closest('[data-tabs]') === group || p.parentNode === scope || scope.contains(p)) {
        p.classList.toggle('is-active', p.getAttribute('data-tab-panel') === name);
      }
    });
    if (group.hasAttribute('data-tabs-hash')) { history.replaceState(null, '', '#' + name); }
    revealTab(el);
  });

  // إظهار/إخفاء أقسام حسب قيمة حقل: data-show-when="field=value1,value2"
  function syncConditional() {
    $$('[data-show-when]').forEach(function (el) {
      var parts = el.getAttribute('data-show-when').split('=');
      var name = parts[0], values = (parts[1] || '').split(',');
      var inputs = $$('[name="' + name + '"]');
      var val = '';
      inputs.forEach(function (i) {
        if ((i.type === 'radio' || i.type === 'checkbox')) { if (i.checked) { val = i.value; } }
        else { val = i.value; }
      });
      if (inputs.length === 1 && inputs[0].type === 'checkbox') { val = inputs[0].checked ? '1' : '0'; }
      el.hidden = values.indexOf(val) === -1;
    });
  }
  doc.addEventListener('change', syncConditional);

  // ------------------------------------------------------------------------
  // لوحة الأوامر (Ctrl K): الصفحات والإجراءات والبحث في كل شيء من مكان واحد.
  // الإطار وخانة الكتابة يُبنيان هنا فوراً (تفتح لوحة المفاتيح على الهاتف بلا انتظار)، ومنطق النتائج في js/palette.js
  // يُحمَّل عند أول فتح فقط
  // ------------------------------------------------------------------------
  var palette = (function () {
    var meta = doc.querySelector('meta[name="palette-src"]');
    if (!meta) { return null; }
    var dlg = null, input = null, loading = false, back = null;
    function build() {
      // نافذة غير «modal»: showModal تجعل كل الصفحة خاملة (inert) فيُعاد حساب أنماط كل عناصرها عند الفتح،
      // وهذا بطيء في الصفحات الكبيرة على الهواتف؛ الطبقة الخلفية وEscape والتركيز تُدار هنا
      dlg = doc.createElement('dialog');
      dlg.className = 'cmdk';
      dlg.setAttribute('aria-label', 'بحث');
      dlg.setAttribute('aria-modal', 'true');
      dlg.innerHTML = '<div class="cmdk-box"><div class="cmdk-head">' + icon('search') +
        '<input type="search" class="cmdk-input" placeholder="بحث عن صفحة، مشترك، كرت، جهاز MikroTik..." aria-label="بحث" autocomplete="off" spellcheck="false" enterkeyhint="go" role="combobox" aria-expanded="true" aria-controls="cmdk-list">' +
        '<button type="button" class="cmdk-close icon-btn" aria-label="إغلاق">' + icon('x') + '</button></div>' +
        '<div class="cmdk-list" id="cmdk-list" role="listbox"></div></div>';
      doc.body.appendChild(dlg);
      input = dlg.querySelector('.cmdk-input');
      dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('.cmdk-close')) { close(); } });
      dlg.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.preventDefault(); close(); }
        else if (e.key === 'Tab') { e.preventDefault(); input.focus(); }
      });
      dlg.addEventListener('close', function () { if (back && back.focus) { back.focus({ preventScroll: true }); } });
    }
    function load() {
      if (window.SNPalette || loading) { return; }
      loading = true;
      var s = doc.createElement('script');
      s.src = meta.content;
      s.async = true;
      s.onload = function () { if (window.SNPalette) { window.SNPalette.init(dlg, { search: meta.getAttribute('data-search') || '' }); } };
      s.onerror = function () { loading = false; };
      doc.head.appendChild(s);
    }
    function open(text) {
      if (!dlg) { build(); }
      if (!dlg.open) {
        back = doc.activeElement;
        if (typeof dlg.show === 'function') { dlg.show(); } else { dlg.setAttribute('open', ''); }
      }
      if (typeof text === 'string') { input.value = text; }
      input.focus();
      input.select();
      load();
      if (window.SNPalette) { window.SNPalette.refresh(); }
    }
    function close() { if (dlg && dlg.open) { if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); } } }
    // الإطار يُبنى وقت الفراغ بعد اكتمال الصفحة (مخفياً): أول فتح أخف وأسرع استجابة
    window.addEventListener('load', function () { (window.requestIdleCallback || function (f) { setTimeout(f, 500); })(function () { if (!dlg) { build(); } }, { timeout: 3000 }); });
    doc.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || (e.code !== 'KeyK' && e.key !== 'k' && e.key !== 'K')) { return; }
      e.preventDefault();
      if (dlg && dlg.open) { close(); } else { open(); }
    });
    // خانة البحث في الشريط العلوي تفتح اللوحة (على الهاتف: زر البحث)
    var top = doc.querySelector('[data-global-search]');
    if (top) {
      top.addEventListener('pointerdown', function (e) { e.preventDefault(); });
      top.addEventListener('click', function (e) { e.preventDefault(); open(top.value); });
      top.addEventListener('focus', function () { top.blur(); open(top.value); });
    }
    return { open: open, close: close };
  })();

  // رؤوس الجداول الطويلة تبقى ظاهرة أثناء التمرير: js/tables.js يُحمَّل في الصفحات التي فيها جدول طويل فقط، بعد التحميل
  (function () {
    var meta = doc.querySelector('meta[name="palette-src"]');
    var src = meta && meta.getAttribute('data-tables');
    if (!src) { return; }
    function go() {
      if (!doc.querySelector('.table-wrap > table.table > tbody > tr:nth-child(20)')) { return; }
      var s = doc.createElement('script');
      s.src = src;
      s.async = true;
      doc.head.appendChild(s);
    }
    if (doc.readyState === 'complete') { go(); } else { window.addEventListener('load', go); }
  })();

  // المعاينة السريعة (البند 73): المرور بالفأرة على رابط مشترك أو جهاز MikroTik، أو التركيز عليه بلوحة المفاتيح،
  // يُظهر بطاقة بأهم بياناته؛ js/preview.js يُحمَّل عند أول مرور فقط. اللمس يفتح الرابط كما هو
  (function () {
    var meta = doc.querySelector('meta[name="palette-src"]');
    var src = meta && meta.getAttribute('data-preview');
    if (!src) { return; }
    var re = new RegExp('^' + base.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/(subscribers|routers)/(\\d+)$');
    var timer = null, loading = false, mouse = false;
    function target(a) {
      if (!a || a.target === '_blank' || a.closest('.sidebar, .cmdk, .qp-card, .dropdown-menu, .tabs, .pager')) { return null; }
      var u;
      try { u = new URL(a.href, window.location.href); } catch (e) { return null; }
      if (u.origin !== window.location.origin || u.search || u.hash || u.pathname === window.location.pathname) { return null; }
      return re.test(u.pathname) ? u.pathname + '/preview' : null;
    }
    function open(a, api) {
      if (window.SNPreview) { window.SNPreview.show(a, api); return; }
      if (loading) { return; }
      loading = true;
      var s = doc.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = function () { if (window.SNPreview && (a.matches(':hover') || doc.activeElement === a)) { window.SNPreview.show(a, api); } };
      doc.head.appendChild(s);
    }
    doc.addEventListener('pointerover', function (e) {
      mouse = e.pointerType === 'mouse';
      if (!mouse) { return; }
      var a = e.target.closest('a[href]'), api = target(a);
      if (!api) { return; }
      clearTimeout(timer);
      timer = setTimeout(function () { open(a, api); }, 450);
    });
    doc.addEventListener('pointerout', function (e) {
      var a = e.target.closest('a[href]');
      if (!a || a.contains(e.relatedTarget)) { return; }
      clearTimeout(timer);
      if (window.SNPreview && window.SNPreview.current() === a) { window.SNPreview.hideSoon(); }
    });
    // لوحة المفاتيح فقط (Tab): التركيز باللمس أو بالنقر لا يُظهر بطاقة
    doc.addEventListener('focusin', function (e) {
      var a = e.target.closest && e.target.closest('a[href]'), api = target(a);
      clearTimeout(timer);
      var keyboard = false;
      try { keyboard = !!a && a.matches(':focus-visible'); } catch (x) { keyboard = false; }
      if (api && keyboard) { timer = setTimeout(function () { open(a, api); }, 600); } else if (window.SNPreview) { window.SNPreview.hide(); }
    });
  })();

  // التعديل المباشر في الجدول (البند 79): النقر على خلية [data-edit] أو Enter عليها؛ js/inline.js يُحمَّل عند أول استعمال
  (function () {
    var meta = doc.querySelector('meta[name="palette-src"]');
    var src = meta && meta.getAttribute('data-inline');
    if (!src) { return; }
    var loading = false, waiting = null;
    function load() {
      if (loading || window.SNInline) { return; }
      loading = true;
      var s = doc.createElement('script');
      s.src = src;
      s.async = true;
      s.onload = function () { if (window.SNInline && waiting) { window.SNInline.start(waiting); waiting = null; } };
      s.onerror = function () { loading = false; };
      doc.head.appendChild(s);
    }
    function edit(cell) {
      if (window.SNInline) { window.SNInline.start(cell); return; }
      waiting = cell;
      load();
    }
    var cells = $$('[data-edit]');
    if (!cells.length) { return; }
    cells.forEach(function (c) { if (!c.hasAttribute('tabindex')) { c.tabIndex = 0; } });
    // صفحة فيها خلايا قابلة للتعديل: السكربت (1KB) يُحمَّل بعد اكتمال الصفحة وقت الفراغ، فيكون أول تعديل فورياً
    window.addEventListener('load', function () { (window.requestIdleCallback || function (f) { setTimeout(f, 300); })(load, { timeout: 2000 }); });
    on(doc, 'click', '[data-edit]', function (e, cell) {
      if (e.target.closest('a, button, input') || cell.classList.contains('is-editing')) { return; }
      edit(cell);
    });
    on(doc, 'keydown', '[data-edit]', function (e, cell) {
      if ((e.key === 'Enter' || e.key === 'F2') && e.target === cell) { e.preventDefault(); edit(cell); }
    });
  })();

  // السحب والإفلات لإعادة الترتيب (البند 80): js/sortable.js يُحمَّل وقت الفراغ في الصفحات التي فيها قائمة قابلة للترتيب فقط
  (function () {
    var meta = doc.querySelector('meta[name="palette-src"]');
    var src = meta && meta.getAttribute('data-sortable');
    if (!src || !doc.querySelector('[data-sortable] .drag-handle')) { return; }
    window.addEventListener('load', function () {
      (window.requestIdleCallback || function (f) { setTimeout(f, 300); })(function () {
        var s = doc.createElement('script');
        s.src = src;
        s.async = true;
        doc.head.appendChild(s);
      }, { timeout: 2000 });
    });
  })();

  // البحث العام
  on(doc, 'keydown', '[data-global-search]', function (e, el) {
    if (e.key === 'Enter' && el.value.trim() !== '') {
      e.preventDefault();
      window.location.href = base + '/search?q=' + encodeURIComponent(el.value.trim());
    }
  });
  doc.addEventListener('keydown', function (e) {
    if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test((doc.activeElement || {}).tagName)) {
      var s = $('[data-global-search]');
      if (s) { e.preventDefault(); s.focus(); }
    }
  });

  // ------------------------------------------------------------------------
  // تنسيق الأرقام
  // ------------------------------------------------------------------------
  function ltr(s) { return '\u2066' + s + '\u2069'; }
  function fmtBytes(b) {
    b = Number(b) || 0;
    if (b <= 0) { return ltr('0 B'); }
    var u = ['B', 'KB', 'MB', 'GB', 'TB'], i = Math.min(Math.floor(Math.log(b) / Math.log(1024)), u.length - 1);
    var v = b / Math.pow(1024, i);
    return ltr((i === 0 ? v.toFixed(0) : v.toFixed(1).replace(/\.0$/, '')) + ' ' + u[i]);
  }
  function fmtRate(bps) {
    bps = Number(bps) || 0;
    if (bps < 1000) { return ltr(bps.toFixed(0) + ' bps'); }
    var u = ['Kbps', 'Mbps', 'Gbps'], i = -1;
    while (bps >= 1000 && i < 2) { bps /= 1000; i++; }
    return ltr((bps >= 100 ? bps.toFixed(0) : bps.toFixed(1).replace(/\.0$/, '')) + ' ' + u[i]);
  }
  function fmtDuration(s) {
    s = Math.max(0, Math.floor(Number(s) || 0));
    var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), sec = s % 60;
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return (d > 0 ? d + (doc.documentElement.lang === 'en' ? 'd ' : 'ي ') : '') + p(h) + ':' + p(m) + (d > 0 ? '' : ':' + p(sec));
  }
  function fmtNum(n) { return (Number(n) || 0).toLocaleString('en-US'); }

  // ------------------------------------------------------------------------
  // عدّاد الأرقام (البند 44): الرقم الذي يتغيّر يعدّ إلى قيمته الجديدة خلال 300ms. لا يمس ما يظهر أول فتح الصفحة
  // (لا أثر على LCP ولا CLS)، والأرقام متساوية العرض فلا ترتجف. تقليل الحركة: القيمة مباشرة
  // ------------------------------------------------------------------------
  var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  function countTo(el, to, fmt) {
    if (!el) { return; }
    fmt = fmt || fmtNum;
    to = Number(to) || 0;
    var from = parseFloat(String(el.textContent).replace(/[^0-9.\-]/g, ''));
    if (reduceMotion || isNaN(from) || from === to || doc.hidden || !el.isConnected) { el.textContent = fmt(to); return; }
    var start = 0, dur = 300;
    if (el._countRaf) { cancelAnimationFrame(el._countRaf); }
    function step(now) {
      if (!start) { start = now; }
      var p = Math.min(1, (now - start) / dur), e = 1 - Math.pow(1 - p, 3);
      el.textContent = fmt(Math.round(from + (to - from) * e));
      el._countRaf = p < 1 ? requestAnimationFrame(step) : 0;
    }
    el._countRaf = requestAnimationFrame(step);
  }
  // أرقام البطاقات التي تحت الشاشة عند الفتح تعدّ من الصفر أول مرة تظهر
  (function () {
    if (reduceMotion || !('IntersectionObserver' in window)) { return; }
    var list = $$('.stat-value').filter(function (el) { return /^[0-9,]+$/.test(el.textContent.trim()) && el.getBoundingClientRect().top > window.innerHeight; });
    if (!list.length) { return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (!en.isIntersecting) { return; }
        io.unobserve(en.target);
        var v = parseFloat(en.target.textContent.replace(/,/g, '')) || 0;
        en.target.textContent = '0';
        countTo(en.target, v);
      });
    }, { threshold: 0.6 });
    list.forEach(function (el) { io.observe(el); });
  })();

  // ------------------------------------------------------------------------
  // تموج الضغط (البند 54): دائرة تكبر (scale) وتختفي (opacity) من موضع الضغط داخل طبقة قص داخلية،
  // فلا تُقص شارات الأزرار. data-no-ripple لإيقافه على زر
  // ------------------------------------------------------------------------
  if (!reduceMotion) {
    doc.addEventListener('pointerdown', function (e) {
      if (e.button > 0) { return; }
      var b = e.target.closest && e.target.closest('.btn, .icon-btn, .dropdown-item, .nav-link, a.list-item, .section-link');
      if (!b || b.disabled || b.hasAttribute('data-no-ripple') || b.closest('[data-no-ripple]')) { return; }
      var r = b.getBoundingClientRect(), size = Math.max(r.width, r.height);
      var wrap = doc.createElement('span');
      wrap.className = 'ripple-wrap';
      var dot = doc.createElement('span');
      dot.className = 'ripple';
      dot.style.width = dot.style.height = size + 'px';
      dot.style.left = (e.clientX - r.left - size / 2) + 'px';
      dot.style.top = (e.clientY - r.top - size / 2) + 'px';
      wrap.appendChild(dot);
      b.appendChild(wrap);
      setTimeout(function () { if (wrap.parentNode) { wrap.parentNode.removeChild(wrap); } }, 650);
    }, { passive: true });
  }

  // ------------------------------------------------------------------------
  // الرسوم البيانية
  // ------------------------------------------------------------------------
  function cssVar(name) { return getComputedStyle(root).getPropertyValue(name).trim(); }
  var charts = [];
  function chartTheme() {
    return {
      text: cssVar('--muted'), grid: cssVar('--chart-grid'), border: cssVar('--border'),
      colors: [cssVar('--chart-1'), cssVar('--chart-2'), cssVar('--chart-3'), cssVar('--chart-4'), cssVar('--chart-5')],
      surface: cssVar('--surface'), textStrong: cssVar('--text')
    };
  }
  function makeChart(canvas, config) {
    if (!window.Chart || !canvas) { return null; }
    var t = chartTheme();
    Chart.defaults.font.family = cssVar('--font') || 'system-ui';
    Chart.defaults.font.size = 12;
    Chart.defaults.color = t.text;
    var type = config.type || 'line';
    var datasets = (config.datasets || []).map(function (ds, i) {
      var c = ds.color || t.colors[i % t.colors.length];
      // نوع خاص لكل سلسلة (خط فوق أعمدة مثلاً)
      var dt = ds.type || type;
      var mixedLine = dt === 'line' && type !== 'line';
      var o = {
        label: ds.label, data: ds.data, borderColor: c,
        backgroundColor: dt === 'line' ? hexA(c, mixedLine || ds.fill === false ? 0 : 0.12) : (ds.colors || c),
        borderWidth: dt === 'line' ? 2 : 0, pointRadius: mixedLine ? 2 : 0, pointHoverRadius: 4, tension: 0.32,
        fill: dt === 'line' ? !mixedLine && ds.fill !== false : undefined, borderRadius: dt === 'bar' ? 5 : 0,
        maxBarThickness: 34, yAxisID: ds.yAxisID, order: mixedLine ? 0 : 1
      };
      if (ds.dash) { o.borderDash = ds.dash; o.borderWidth = 1.5; o.fill = false; o.backgroundColor = 'transparent'; o.tension = 0; }
      if (ds.spanGaps) { o.spanGaps = true; }
      if (ds.type) { o.type = ds.type; }
      return o;
    });
    var opts = {
      type: type,
      data: { labels: config.labels || [], datasets: datasets },
      options: {
        responsive: true, maintainAspectRatio: false, animation: { duration: config.animate === false ? 0 : 300 },
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { display: config.legend !== false && datasets.length > 1, position: 'bottom', align: 'start', labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, padding: 14 } },
          tooltip: {
            rtl: true, textDirection: 'rtl', backgroundColor: t.surface, titleColor: t.textStrong, bodyColor: t.textStrong,
            borderColor: t.border, borderWidth: 1, padding: 10, cornerRadius: 8, boxPadding: 4,
            callbacks: (function () {
              var cb = config.tooltip ? { label: function (ctx) { return ' ' + ctx.dataset.label + ': ' + config.tooltip(ctx.parsed.y, ctx); } } : {};
              if (config.xTime) { cb.title = function (items) { return items.length ? hhmm(items[0].parsed.x, true) : ''; }; }
              return cb;
            })()
          }
        },
        scales: type === 'doughnut' ? {} : {
          x: { grid: { display: false }, border: { color: t.border }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: config.xTicks || 8 }, reverse: false },
          y: { beginAtZero: config.fromZero !== false, suggestedMin: config.yMin, suggestedMax: config.yMax, grid: { color: t.grid }, border: { display: false }, ticks: { maxTicksLimit: 6, callback: config.yFormat || undefined }, stacked: !!config.stacked }
        }
      }
    };
    if (type === 'doughnut') {
      opts.data.datasets[0].backgroundColor = config.colors || t.colors;
      opts.data.datasets[0].borderColor = t.surface;
      opts.data.datasets[0].borderWidth = 2;
      opts.options.cutout = '68%';
      opts.options.plugins.legend.display = config.legend !== false;
      opts.options.plugins.legend.position = 'bottom';
    }
    if (config.stacked && opts.options.scales.x) { opts.options.scales.x.stacked = true; }
    // محور زمن حقيقي (نقاط {x: وقت، y: قيمة} بفواصل غير متساوية) ومحور ثانٍ لوحدة مختلفة (السرعة بجانب العدد)
    if (config.xTime && opts.options.scales.x) {
      opts.options.scales.x.type = 'linear';
      opts.options.scales.x.ticks.callback = function (v) { return hhmm(v); };
      opts.options.scales.x.ticks.maxTicksLimit = 7;
      if (config.xStep) { opts.options.scales.x.ticks.stepSize = config.xStep; }
      if (config.xMin != null) { opts.options.scales.x.min = config.xMin; }
      if (config.xMax != null) { opts.options.scales.x.max = config.xMax; }
    }
    if (config.y2 && type !== 'doughnut') {
      opts.options.scales.y2 = { position: 'right', beginAtZero: true, grid: { drawOnChartArea: false }, border: { display: false }, ticks: { maxTicksLimit: 6, callback: config.y2.format || undefined } };
    }
    var ch = new Chart(canvas, opts);
    ch._snConfig = config;
    charts.push(ch);
    return ch;
  }
  function hhmm(ms, sec) {
    var d = new Date(ms), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return p(d.getHours()) + ':' + p(d.getMinutes()) + (sec ? ':' + p(d.getSeconds()) : '');
  }
  function hexA(hex, a) {
    if (!hex || hex.charAt(0) !== '#') { return hex; }
    var h = hex.length === 4 ? hex.replace(/#(.)(.)(.)/, '#$1$1$2$2$3$3') : hex;
    var r = parseInt(h.substr(1, 2), 16), g = parseInt(h.substr(3, 2), 16), b = parseInt(h.substr(5, 2), 16);
    return 'rgba(' + r + ',' + g + ',' + b + ',' + a + ')';
  }
  // رسم عند الظهور: مكتبة الرسوم (data-lib على اللوحة) لا تُحمَّل ولا تُرسم حتى تقترب اللوحة من الشاشة،
  // فلا تؤخر فتح الصفحة على الجوال حيث الرسوم أسفلها
  var chartLib = { wait: [], loading: false };
  function loadChartLib(src, cb) {
    if (window.Chart) { cb(); return; }
    chartLib.wait.push(cb);
    if (chartLib.loading || !src) { return; }
    chartLib.loading = true;
    var s = doc.createElement('script');
    s.src = src;
    s.async = true;
    s.onload = function () { var w = chartLib.wait; chartLib.wait = []; w.forEach(function (f) { f(); }); };
    s.onerror = function () { chartLib.loading = false; };
    doc.head.appendChild(s);
  }
  function chartWhenSeen(canvas, config) {
    if (!canvas) { return; }
    var draw = function () { loadChartLib(canvas.getAttribute('data-lib'), function () { makeChart(canvas, config); }); };
    if (!('IntersectionObserver' in window)) { draw(); return; }
    var io = new IntersectionObserver(function (entries) {
      if (entries.some(function (e) { return e.isIntersecting; })) { io.disconnect(); draw(); }
    }, { rootMargin: '200px 0px' });
    io.observe(canvas.parentNode || canvas);
  }

  doc.addEventListener('themechange', function () {
    charts.slice().forEach(function (ch) {
      var canvas = ch.canvas, cfg = ch._snConfig;
      cfg.labels = ch.data.labels;
      cfg.datasets.forEach(function (d, i) { d.data = ch.data.datasets[i].data; });
      if (cfg.xTime) { cfg.xMin = ch.options.scales.x.min; cfg.xMax = ch.options.scales.x.max; }
      ch.destroy();
      charts.splice(charts.indexOf(ch), 1);
      cfg.animate = false;
      var n = makeChart(canvas, cfg);
      canvas.dispatchEvent(new CustomEvent('chart:recreated', { detail: n }));
    });
  });

  // ------------------------------------------------------------------------
  // التهيئة
  // ------------------------------------------------------------------------
  // شريط التقدّم الناعم أثناء الانتقال بين الصفحات
  var progress = null;
  var progressTimer = null;
  function startProgress() {
    if (!progress) {
      progress = doc.createElement('div');
      progress.className = 'nav-progress';
      doc.body.appendChild(progress);
    }
    var p = 8;
    progress.style.setProperty('--p', p + '%');
    progress.classList.add('is-active');
    clearInterval(progressTimer);
    clearTimeout(startProgress.guard);
    startProgress.guard = setTimeout(stopProgress, 12000);
    progressTimer = setInterval(function () {
      p = Math.min(92, p + (92 - p) * 0.12);
      progress.style.setProperty('--p', p + '%');
    }, 180);
  }
  function stopProgress() {
    clearInterval(progressTimer);
    if (!progress) { return; }
    progress.style.setProperty('--p', '100%');
    setTimeout(function () { progress.classList.remove('is-active'); progress.style.setProperty('--p', '0%'); }, 260);
  }
  doc.addEventListener('click', function (e) {
    var a = e.target.closest('a[href]');
    if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
    if (a.target && a.target !== '_self') { return; }
    if (a.hasAttribute('download') || a.hasAttribute('data-no-loading')) { return; }
    var href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#' || /^(mailto|tel|javascript):/i.test(href)) { return; }
    if (a.origin !== window.location.origin) { return; }
    if (/\/(export|download)(\/|\?|$)|[?&]format=/.test(a.pathname + a.search)) { return; }
    if (a.pathname === window.location.pathname && a.search === window.location.search && a.hash) { return; }
    startProgress();
  });
  doc.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || !f || f.hasAttribute('data-no-loading') || f.target === '_blank') { return; }
    if (!/export|download|print/.test(f.action)) { startProgress(); }
  });
  window.addEventListener('pageshow', stopProgress);
  window.addEventListener('pagehide', function () { setTimeout(stopProgress, 4000); });

  // لوحة المفاتيح على الهاتف: شريط الحقوق السفلي يختفي ما دامت ظاهرة، ويعود عند إغلاقها.
  // الشريط ثابت أسفل الشاشة، ورفعه فوق لوحة المفاتيح مع كل تمرير يجعله يتحرك مع الصفحة ثم يرجع؛
  // الإخفاء لا يتبع التمرير إطلاقاً (لا يُقرأ حدث التمرير)، فلا يتحرك شيء أثناء الكتابة والتمرير.
  (function () {
    var bar = doc.querySelector('.app-footer');
    if (!bar) { return; }
    var root = doc.documentElement, vv = window.visualViewport;
    var touch = !!(window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches);
    // open: الشريط مخفي · seen: ظهرت لوحة المفاتيح لهذا الحقل · armed: ركّز المستخدم على حقل كتابة
    var open = false, seen = false, armed = false, base = 0, lastW = 0, queued = false;
    function typing() {
      var a = doc.activeElement;
      if (!a || a === doc.body) { return null; }
      if (a.isContentEditable) { return a; }
      if (a.tagName === 'TEXTAREA') { return a.readOnly ? null : a; }
      if (a.tagName !== 'INPUT' || a.readOnly) { return null; }
      return /^(checkbox|radio|button|submit|reset|range|color|file|image|hidden)$/i.test(a.type) ? null : a;
    }
    // ارتفاع المنطقة الظاهرة وعرضها بمقياس الشاشة: لا يتغيران بالتكبير، والارتفاع ينقص بظهور لوحة المفاتيح
    function visibleHeight() { return vv ? vv.height * (vv.scale || 1) : window.innerHeight; }
    function visibleWidth() { return vv ? vv.width * (vv.scale || 1) : window.innerWidth; }
    function set(hide) {
      if (hide !== open) { open = hide; root.classList.toggle('kb-open', hide); }
    }
    function update() {
      queued = false;
      var field = typing(), h = visibleHeight(), w = visibleWidth();
      if (Math.abs(w - lastW) > 40) {
        // أول قراءة أو تدوير الشاشة: ارتفاع مرجعي جديد، وتبقى حالة الشريط كما هي حتى تتضح
        lastW = w; base = h; seen = false;
        if (!field) { armed = false; set(false); }
        return;
      }
      if (h > base) { base = h; }
      if (!field) { armed = false; seen = false; set(false); return; }
      if (base - h >= 120) { seen = true; set(true); return; }
      // حقل نشط ولوحة المفاتيح غير ظاهرة بعد: في الأجهزة اللمسية تظهر بعد لحظة من التركيز فيُخفى الشريط فوراً،
      // ويعود إن أُغلقت لوحة المفاتيح مع بقاء الحقل نشطاً (زر الرجوع في Android)
      set(touch && armed && !seen);
    }
    function schedule() { if (!queued) { queued = true; requestAnimationFrame(update); } }
    if (vv) { vv.addEventListener('resize', schedule); } else { window.addEventListener('resize', schedule); }
    doc.addEventListener('focusin', function () { if (typing()) { armed = true; seen = false; } schedule(); });
    doc.addEventListener('focusout', function () { setTimeout(schedule, 0); });
    update();
  })();

  // ظهور العناصر المتتابع حسب نمط الحركة المختار
  function stagger() {
    var root = doc.documentElement;
    var mode = root.getAttribute('data-motion');
    if (!mode || mode === 'none' || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) { return; }
    var content = doc.querySelector('.content, .admin-content, .login-card');
    if (!content) { return; }
    var list = [];
    var pick = function (el) { if (el && list.indexOf(el) === -1 && el.offsetParent !== null) { list.push(el); } };
    Array.prototype.forEach.call(content.children, function (el) {
      if (el.matches('.stats, .grid, .stack, .admin-grid, .dash-panels, .kpi-row')) {
        Array.prototype.forEach.call(el.children, function (c) {
          if (c.matches('.stack')) { Array.prototype.forEach.call(c.children, pick); } else { pick(c); }
        });
      } else if (!el.matches('script, dialog, style, .app-footer')) { pick(el); }
    });
    // أول أربع كتل فقط وبتأخير صغير، وصفوف الجداول تظهر مع جدولها: المحتوى يظهر فوراً والحركة لمسة خفيفة لا تؤخر الصفحة
    // التأخير يُضبط على العنصر نفسه (animation-delay لا يُورَّث) لا بمتغير CSS يُعيد حساب أنماط كل ما بداخل الكتلة
    list.slice(0, 4).forEach(function (el, i) {
      if (i) { el.style.animationDelay = 'calc(' + i + ' * var(--motion-stagger, 20ms))'; }
      el.classList.add('mx');
    });
    // البند 83: البطاقات التي تحت الشاشة تنتظر في بداية حركتها (متوقفة، لا إخفاء ولا إزاحة في التخطيط)
    // وتظهر متتالية حين تصل إليها: كل دفعة تبدأ من الصفر بتأخير 20ms لكل بطاقة (5 كحد أعلى)
    if (!('IntersectionObserver' in window)) { return; }
    var fold = window.innerHeight, waiting = [];
    Array.prototype.forEach.call(content.querySelectorAll('.stats > *, .grid > *, .admin-grid > *, .dash-panels > *'), function (el) {
      if (waiting.length >= 60 || el.parentElement.closest('.mx') || el.offsetParent === null || el.getBoundingClientRect().top <= fold) { return; }
      el.classList.add('mx', 'mx-wait');
      waiting.push(el);
    });
    if (!waiting.length) { return; }
    var io = new IntersectionObserver(function (entries) {
      var n = 0;
      entries.forEach(function (en) {
        if (!en.isIntersecting) { return; }
        io.unobserve(en.target);
        en.target.style.animationDelay = 'calc(' + Math.min(n++, 5) + ' * var(--motion-stagger, 20ms))';
        en.target.classList.remove('mx-wait');
      });
    }, { rootMargin: '0px 0px -24px 0px' });
    waiting.forEach(function (el) { io.observe(el); });
  }
  if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', stagger); } else { stagger(); }

  // اهتزاز خفيف عند اللمس (الهواتف والتطبيق)
  if (doc.documentElement.getAttribute('data-haptics') === '1' && navigator.vibrate && window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
    doc.addEventListener('pointerdown', function (e) {
      if (e.target.closest('.btn, .icon-btn, .nav-link, .tab, .dropdown-item, .switch, .segmented label, [data-haptic]')) {
        try { navigator.vibrate(8); } catch (x) { /* غير مدعوم */ }
      }
    }, { passive: true });
  }

  // نافذة Madix
  on(doc, 'click', '[data-madix-open]', function (e) {
    e.preventDefault();
    var d = doc.getElementById('madix-about');
    if (d && typeof d.showModal === 'function' && !d.open) { d.showModal(); }
  });
  on(doc, 'click', '[data-madix-close]', function (e, el) { e.preventDefault(); el.closest('dialog').close(); });
  doc.addEventListener('click', function (e) {
    if (e.target.classList && e.target.classList.contains('madix-dialog')) { e.target.close(); }
  });

  // معاينة شعار الشبكة قبل الحفظ
  // شعار النظام (لوحة المسؤول): معاينة قبل الحفظ، وملف SVG يُرسم في المتصفح صورةَ PNG شفافة 1024×1024 قبل الرفع
  // (الخادم لا يقبل SVG في مجلد الرفع لأنه قد يحوي شيفرة)
  on(doc, 'change', '[data-brand-logo-input]', function (e, input) {
    var form = input.closest('[data-brand-logo]');
    var file = input.files && input.files[0];
    var save = $('[data-brand-logo-save]', form), name = $('[data-brand-logo-name]', form);
    if (!file) { return; }
    save.disabled = true;
    var show = function (src) { $$('[data-logo-prev]').forEach(function (img) { img.src = src; }); };
    var isSvg = /svg/i.test(file.type) || /\.svg$/i.test(file.name);
    if (!isSvg) {
      name.textContent = file.name;
      var r = new FileReader();
      r.onload = function () { show(r.result); save.disabled = false; };
      r.readAsDataURL(file);
      return;
    }
    var url = URL.createObjectURL(file), img = new Image();
    img.onload = function () {
      var size = 1024, w = img.naturalWidth || size, h = img.naturalHeight || size;
      var k = Math.min(size / w, size / h);
      var c = doc.createElement('canvas');
      c.width = c.height = size;
      c.getContext('2d').drawImage(img, (size - w * k) / 2, (size - h * k) / 2, w * k, h * k);
      URL.revokeObjectURL(url);
      c.toBlob(function (blob) {
        if (!blob || typeof DataTransfer === 'undefined') { toast('error', 'تعذّر تحويل الملف إلى صورة. ارفع الشعار بصيغة PNG.'); return; }
        var dt = new DataTransfer();
        dt.items.add(new File([blob], file.name.replace(/\.svg$/i, '') + '.png', { type: 'image/png' }));
        input.files = dt.files;
        name.textContent = file.name + ' → PNG';
        show(c.toDataURL('image/png'));
        save.disabled = false;
      }, 'image/png');
    };
    img.onerror = function () { URL.revokeObjectURL(url); toast('error', 'تعذّرت قراءة الملف.'); };
    img.src = url;
  });

  on(doc, 'change', '[data-logo-input]', function (e, input) {
    var box = input.closest('[data-logo-picker]');
    var file = input.files && input.files[0];
    if (!box || !file) { return; }
    var name = box.querySelector('[data-logo-name]');
    if (name) { name.textContent = file.name; }
    var reader = new FileReader();
    reader.onload = function () {
      var prev = box.querySelector('[data-logo-preview]');
      if (prev) { prev.innerHTML = '<span class="net-mark net-mark-lg has-logo"><img alt="" src="' + reader.result + '"></span>'; }
    };
    reader.readAsDataURL(file);
  });

  // ------------------------------------------------------------------------
  // التحديثات المباشرة (الأرقام والرسوم ومن الموجود): كل جزء يسجّل مفتاحه، وتُطلب كلها معاً بطلب واحد،
  // ولا طلبات ما دام التبويب مخفياً؛ عند العودة إليه أو عودة الاتصال تُحدَّث فوراً
  // ------------------------------------------------------------------------
  var live = (function () {
    var subs = {}, timer = null, due = 0, every = 30000, busy = false, params = [];
    function keys() { return Object.keys(subs); }
    function extra() {
      var q = '';
      params.forEach(function (f) { var o = f() || {}; Object.keys(o).forEach(function (k) { q += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(o[k]); }); });
      return q;
    }
    function schedule(ms) { clearTimeout(timer); due = Date.now() + ms; timer = setTimeout(tick, ms); }
    function tick() {
      clearTimeout(timer);
      timer = null;
      if (!keys().length || doc.hidden || busy) { return; }
      busy = true;
      var answered = false;
      fetch(base + '/live?k=' + encodeURIComponent(keys().join(',')) + extra(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(function (r) {
          answered = true;
          if (net.isDown()) { net.up(); }
          if (r.status === 401) { window.location.href = base + '/login'; }
          return r.json();
        })
        .then(function (d) {
          var data = (d && d.data) || {};
          Object.keys(data).forEach(function (k) {
            (subs[k] || []).forEach(function (fn) { try { fn(data[k], d); } catch (e) { /* جزء واحد لا يوقف الباقي */ } });
          });
        })
        .catch(function () {
          // بلا اتصال: الشريط يظهر، والتحديث يُعاد فور عودة الاتصال
          if (!answered) { net.down(); net.whenUp(tick); }
        })
        .then(function () { busy = false; schedule(every); });
    }
    doc.addEventListener('visibilitychange', function () { if (doc.hidden) { clearTimeout(timer); } else { tick(); } });
    window.addEventListener('online', tick);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { tick(); } });
    return {
      on: function (key, fn, opts) {
        (subs[key] = subs[key] || []).push(fn);
        if (opts && opts.query) { params.push(opts.query); }
        if (opts && opts.every) { every = Math.max(5000, Math.min(every, opts.every)); }
        // اشتراك لاحق لا يؤخر طلباً أقرب كان منتظراً (اشتراك «الآن» ثم اشتراك عادي مثلاً)
        var ms = opts && opts.now ? 0 : every;
        if (!timer || Date.now() + ms < due) { schedule(ms); }
      },
      refresh: tick
    };
  })();

  // ------------------------------------------------------------------------
  // الرسم الحي لآخر ساعة (البند 45): <canvas data-live-chart="[[دقائق مضت، المتصلون، تنزيل kbps، رفع kbps]، ...]">
  // من قراءات المراقبة الحقيقية كل 5 دقائق، ثم نقطة من التحديث المجمّع (SN.live) كل 30 ثانية بلا طلب جديد؛ ما قبل الساعة يخرج.
  // مكتبة الرسوم لا تُحمَّل حتى يقترب الرسم من الشاشة، والرسم في تبويب مخفي لا يُرسم حتى يُفتح التبويب
  // ------------------------------------------------------------------------
  function liveChart(canvas) {
    var HOUR = 3600e3, now = Date.now(), series = [[], [], []], rows = [];
    try { rows = JSON.parse(canvas.getAttribute('data-live-chart')) || []; } catch (e) { rows = []; }
    rows.forEach(function (r) {
      var x = now - r[0] * 60000;
      series[0].push({ x: x, y: r[1] }); series[1].push({ x: x, y: r[2] * 1000 }); series[2].push({ x: x, y: r[3] * 1000 });
    });
    var cfg = {
      type: 'line', xTime: true, xMin: now - HOUR, xMax: now, xStep: 600e3, y2: { format: fmtRate },
      tooltip: function (v, ctx) { return ctx.dataset.yAxisID === 'y2' ? fmtRate(v) : fmtNum(v); },
      datasets: [
        { label: 'المتصلون', data: series[0] },
        { label: 'تنزيل', data: series[1], yAxisID: 'y2', fill: false },
        { label: 'رفع', data: series[2], yAxisID: 'y2', dash: [4, 3] }
      ]
    };
    chartWhenSeen(canvas, cfg);
    live.on(canvas.getAttribute('data-live-key') || 'dashboard', function (d) {
      var t = Date.now(), ch = window.Chart && Chart.getChart(canvas);
      [d.online, d.rx, d.tx].forEach(function (v, i) {
        var arr = ch ? ch.data.datasets[i].data : series[i];
        arr.push({ x: t, y: +v || 0 });
        while (arr.length > 2 && arr[0].x < t - HOUR) { arr.shift(); }
      });
      if (ch) { ch.options.scales.x.min = t - HOUR; ch.options.scales.x.max = t; ch.update('none'); } else { cfg.xMin = t - HOUR; cfg.xMax = t; }
    }, { every: 30000 });
  }
  $$('canvas[data-live-chart]').forEach(liveChart);

  // تخصيص لوحة التحكم (البند 108): سكربت التخصيص يُحمَّل عند أول ضغطة على «تخصيص» فقط، ونموذج لوحة الأنظمة في استوديو التصميم
  function dashScript(src, done) {
    if (window.SNDash) { done(); return; }
    var s = doc.createElement('script');
    s.src = src;
    s.async = true;
    s.onload = function () { if (window.SNDash) { done(); } };
    s.onerror = function () { toast('error', 'تعذّر التحميل.'); };
    doc.head.appendChild(s);
  }
  on(doc, 'click', '[data-dash-edit]', function (e, b) {
    e.preventDefault();
    if (b.classList.contains('is-loading')) { return; }
    b.classList.add('is-loading');
    dashScript(b.getAttribute('data-dash-edit'), function () { b.classList.remove('is-loading'); window.SNDash.start(b); });
  });
  $$('[data-dash-form]').forEach(function (f) { dashScript(f.getAttribute('data-dash-form'), function () { window.SNDash.form(f); }); });

  // البطاقات الزجاجية (البند 46): إضاءة تتبع الفأرة فوق بطاقة الرقم؛ تتحرك بـ transform مرة لكل إطار، للفأرة فقط ولا مع تقليل الحركة
  (function () {
    if (!(root.getAttribute('data-glass') === '1' || root.getAttribute('data-skin') === 'glass') || reduceMotion) { return; }
    var cur = null, raf = 0, px = 0, py = 0, touchTimer = 0;
    // هالات المسرح تتوقف حين يخرج من الشاشة (توفيرًا للبطارية)
    if (root.getAttribute('data-glass') === '1' && 'IntersectionObserver' in window) {
      var stageIo = new IntersectionObserver(function (es) {
        es.forEach(function (en) { en.target.classList.toggle('glass-still', !en.isIntersecting); });
      });
      [].forEach.call(doc.querySelectorAll('.stats, .kpi-row'), function (el) { stageIo.observe(el); });
    }
    function lit(s) {
      if (s === cur) { return; }
      if (cur) { cur.classList.remove('is-lit'); }
      cur = s;
      if (s) { s.classList.add('is-lit'); }
    }
    function spot(s, x, y) {
      var r = s.getBoundingClientRect();
      s.style.setProperty('--lx', Math.round(x - r.left) + 'px');
      s.style.setProperty('--ly', Math.round(y - r.top) + 'px');
    }
    // الإصبع: البطاقة تُضاء من موضع اللمس وترتفع قليلاً ثم تعود
    doc.addEventListener('pointerdown', function (e) {
      if (e.pointerType === 'mouse') { return; }
      var s = e.target.closest ? e.target.closest('.stat') : null;
      if (!s) { return; }
      spot(s, e.clientX, e.clientY);
      lit(s);
      clearTimeout(touchTimer);
      touchTimer = setTimeout(function () { lit(null); }, 700);
    }, { passive: true });
    if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) { return; }
    doc.addEventListener('pointermove', function (e) {
      if (e.pointerType !== 'mouse') { return; }
      lit(e.target.closest ? e.target.closest('.stat') : null);
      if (!cur) { return; }
      px = e.clientX; py = e.clientY;
      if (!raf) {
        raf = requestAnimationFrame(function () {
          raf = 0;
          if (!cur) { return; }
          var r = cur.getBoundingClientRect();
          cur.style.setProperty('--lx', Math.round(px - r.left) + 'px');
          cur.style.setProperty('--ly', Math.round(py - r.top) + 'px');
        });
      }
    }, { passive: true });
    doc.addEventListener('mouseout', function (e) { if (!e.relatedTarget) { lit(null); } });
  })();

  // ------------------------------------------------------------------------
  // أصوات خفيفة (البند 57): مطفأة إلا لمن شغّلها من حسابه (data-sounds على الصفحة). تُولَّد بـ Web Audio بلا ملفات:
  // «تشينغ» بعد حفظ بيع، وتنبيه حين يصل تنبيه انقطاع جديد لجهاز MikroTik أو منطقة (من التحديث المجمّع).
  // المتصفح لا يسمح بالصوت قبل أول تفاعل مع الموقع: السياق يُفتح عند أول ضغطة أو مفتاح
  // ------------------------------------------------------------------------
  var sound = (function () {
    var on = root.getAttribute('data-sounds') === '1', ctx = null;
    function audio() {
      if (!on) { return null; }
      var A = window.AudioContext || window.webkitAudioContext;
      if (!A) { return null; }
      if (!ctx) { try { ctx = new A(); } catch (e) { return null; } }
      if (ctx.state === 'suspended') { ctx.resume().catch(function () {}); }
      return ctx;
    }
    function tone(c, freq, at, dur, type, vol) {
      var o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
      o.type = type; o.frequency.setValueAtTime(freq, t);
      g.gain.setValueAtTime(0.0001, t);
      g.gain.exponentialRampToValueAtTime(vol, t + 0.012);
      g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
      o.connect(g); g.connect(c.destination);
      o.start(t); o.stop(t + dur + 0.02);
    }
    var kinds = {
      sale: function (c) { tone(c, 1318.5, 0, 0.32, 'sine', 0.12); tone(c, 1975.5, 0.07, 0.42, 'sine', 0.09); },
      alert: function (c) { tone(c, 880, 0, 0.16, 'triangle', 0.14); tone(c, 660, 0.2, 0.16, 'triangle', 0.14); tone(c, 494, 0.4, 0.24, 'triangle', 0.12); }
    };
    function play(kind) {
      var c = audio();
      if (!c || !kinds[kind]) { return false; }
      try { kinds[kind](c); return true; } catch (e) { return false; }
    }
    if (on) {
      var unlock = function () { audio(); doc.removeEventListener('pointerdown', unlock, true); doc.removeEventListener('keydown', unlock, true); };
      doc.addEventListener('pointerdown', unlock, true);
      doc.addEventListener('keydown', unlock, true);
      // تنبيه الانقطاع: الرقم الأول مرجع (لا صوت عند فتح الصفحة)، ثم صوت لكل زيادة؛ يُحفظ للتبويب فلا يتكرر بين الصفحات
      var last = null;
      try { last = parseInt(sessionStorage.getItem('mnx-snd-down'), 10); } catch (e) { last = null; }
      live.on('sound', function (d) {
        var id = parseInt(d && d.down, 10) || 0;
        if (last !== null && !isNaN(last) && id > last) { play('alert'); }
        last = id;
        try { sessionStorage.setItem('mnx-snd-down', String(id)); } catch (e) { /* بلا تخزين */ }
      }, { now: true });
    }
    return { enabled: function () { return on; }, play: play };
  })();

  // ------------------------------------------------------------------------
  // «مين موجود هلأ» (البند 107): صور الموظفين الذين يفتحون هذه الصفحة الآن، في الشريط العلوي.
  // النبضة داخل التحديث المجمّع كل 20 ثانية والتبويب ظاهر فقط (يتوقف حين يُخفى)؛ لكل تبويب رقم ثابت ما دام مفتوحاً
  // ------------------------------------------------------------------------
  (function () {
    var box = $('[data-presence]');
    if (!box) { return; }
    var tab = '';
    try { tab = sessionStorage.getItem('mnx-tab') || ''; } catch (e) { tab = ''; }
    if (!/^[A-Za-z0-9]{8,32}$/.test(tab)) {
      tab = uid().slice(0, 16);
      try { sessionStorage.setItem('mnx-tab', tab); } catch (e) { /* بلا تخزين: رقم لهذه الصفحة فقط */ }
    }
    var shown = '';
    live.on('presence', function (list) {
      list = Array.isArray(list) ? list : [];
      var key = list.map(function (p) { return p.id; }).join(',');
      if (key === shown) { return; }
      var old = shown ? shown.split(',') : [];
      shown = key;
      var max = 4, html = list.slice(0, max).map(function (p) {
        return '<span class="avatar av sm' + (old.indexOf(String(p.id)) === -1 ? ' is-new' : '') + '" style="--h:' + (parseInt(p.h, 10) || 0) + '" title="' + esc(p.name) + '">' + esc(p.i) + '</span>';
      }).join('');
      if (list.length > max) { html += '<span class="presence-more">+' + (list.length - max) + '</span>'; }
      box.innerHTML = html;
      box.setAttribute('aria-label', list.map(function (p) { return p.name; }).join('، '));
      box.hidden = !list.length;
    }, { every: 20000, now: true, query: function () { return { p: location.pathname, tab: tab }; } });
  })();
  // تبويبات مختصرة داخل لوحة: <input type="radio" data-range-tab value="x"> تُظهر [data-range-box="x"] في اللوحة نفسها
  on(doc, 'change', '[data-range-tab]', function (e, r) {
    var scope = r.closest('.panel') || doc;
    $$('[data-range-box]', scope).forEach(function (b) { b.hidden = b.getAttribute('data-range-box') !== r.value; });
  });

  // ------------------------------------------------------------------------
  // اختيار من قائمة كبيرة بالبحث في الخادم (المشتركون مثلاً): لا تُحمَّل القائمة كلها في الصفحة
  //   <input type="hidden" id="x-id" name="..."> <input data-remote-select="رابط البحث" data-remote-target="x-id">
  // ------------------------------------------------------------------------
  on(doc, 'input', '[data-remote-select]', function (e, input) {
    var target = doc.getElementById(input.getAttribute('data-remote-target'));
    if (target) { target.value = ''; }
    clearTimeout(input._rsTimer);
    var q = input.value.trim();
    var list = input._rsList;
    if (!list) {
      list = input._rsList = doc.createElement('div');
      list.className = 'rs-list';
      list.setAttribute('role', 'listbox');
      input.parentNode.style.position = 'relative';
      input.parentNode.appendChild(list);
      list.addEventListener('mousedown', function (ev) {
        var b = ev.target.closest('[data-rs-id]');
        if (!b) { return; }
        ev.preventDefault();
        if (target) { target.value = b.getAttribute('data-rs-id'); }
        input.value = b.getAttribute('data-rs-label');
        list.hidden = true;
      });
      input.addEventListener('blur', function () { setTimeout(function () { list.hidden = true; }, 120); });
      input.addEventListener('keydown', function (ev) {
        var items = $$('[data-rs-id]', list), cur = items.indexOf($('.is-active', list));
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
          ev.preventDefault();
          if (!items.length) { return; }
          var next = ev.key === 'ArrowDown' ? Math.min(items.length - 1, cur + 1) : Math.max(0, cur - 1);
          items.forEach(function (it, i) { it.classList.toggle('is-active', i === next); });
        } else if (ev.key === 'Enter' && cur >= 0) {
          ev.preventDefault();
          items[cur].dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        } else if (ev.key === 'Escape') {
          list.hidden = true;
        }
      });
    }
    if (q.length < 2) { list.hidden = true; return; }
    input._rsTimer = setTimeout(function () {
      var seq = input._rsSeq = (input._rsSeq || 0) + 1;
      api(input.getAttribute('data-remote-select') + '?q=' + encodeURIComponent(q), { silent: true }).then(function (d) {
        if (seq !== input._rsSeq) { return; }
        list.innerHTML = (d.items || []).map(function (it) {
          return '<button type="button" class="rs-item" role="option" data-rs-id="' + esc(it.id) + '" data-rs-label="' + esc(it.label) + '">'
            + '<span>' + esc(it.label) + '</span>' + (it.sub ? '<small dir="ltr">' + esc(it.sub) + '</small>' : '') + '</button>';
        }).join('') || '<div class="rs-empty">—</div>';
        list.hidden = false;
      }).catch(function () {});
    }, 220);
  });

  // ------------------------------------------------------------------------
  // أجزاء تُجلب بعد ظهور الصفحة (بيانات جهاز MikroTik الحية): الصفحة لا تنتظر الجهاز
  // ------------------------------------------------------------------------
  function fillLive(box, html) {
    box.innerHTML = html;
    box.removeAttribute('aria-busy');
    box.removeAttribute('data-stale');
    // السكربتات داخل الجزء الجديد تُنفَّذ كما لو كانت في الصفحة نفسها
    $$('script', box).forEach(function (old) {
      var s = doc.createElement('script');
      s.textContent = old.textContent;
      old.parentNode.replaceChild(s, old);
    });
    syncConditional();
    doc.dispatchEvent(new CustomEvent('live:loaded', { detail: box }));
  }
  function loadLive(box) {
    var answered = false;
    return fetch(box.getAttribute('data-live-tab'), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) {
        answered = true;
        if (net.isDown()) { net.up(); }
        if (r.status === 401) { window.location.href = base + '/login'; }
        return r.json();
      })
      .then(function (d) { fillLive(box, d.html || ''); })
      .catch(function () {
        // بلا اتصال: تبقى النسخة الظاهرة، وتُعاد المحاولة عند عودة الاتصال
        box.setAttribute('data-retry', '1');
        if (!answered) { net.down(); net.whenUp(retryLive); }
      });
  }
  function retryLive() {
    $$('[data-live-tab][data-retry]').forEach(function (b) { b.removeAttribute('data-retry'); loadLive(b); });
  }
  window.addEventListener('online', retryLive);

  doc.addEventListener('DOMContentLoaded', function () {
    $$('[data-live-tab]').forEach(loadLive);
    syncConditional();
    var flash = doc.getElementById('flash-data');
    if (flash) {
      try {
        JSON.parse(flash.textContent).forEach(function (f) {
          if (f.sound) { sound.play(f.sound); }
          if (f.undo) { toast('success', f.message, 10000, { label: 'تراجع', run: function () { return undo(f.undo); } }); return; }
          toast(f.type === 'error' ? 'error' : f.type, f.message);
        });
      } catch (e) {}
    }
    $$('[data-bulk-scope]').forEach(refreshBulk);
    // تبويب من الرابط
    if (location.hash) {
      var t = $('[data-tabs-hash] [data-tab="' + location.hash.substr(1) + '"]');
      if (t) { t.click(); }
    }
    $$('[data-tabs] [data-tab].is-active').forEach(revealTab);
    revealActiveNav();
  });

  window.SN = {
    api: api, toast: toast, confirm: confirmDialog, openModal: openModal, closeModal: closeModal,
    esc: esc, icon: icon, fmtBytes: fmtBytes, fmtRate: fmtRate, fmtDuration: fmtDuration, fmtNum: fmtNum,
    sound: sound, countTo: countTo, chart: makeChart, chartWhenSeen: chartWhenSeen, net: net, uid: uid, palette: palette, undo: undo, undoToast: undoToast, copy: copyText, base: base, csrf: csrf, $: $, $$: $$, on: on, syncConditional: syncConditional, live: live
  };
})();
