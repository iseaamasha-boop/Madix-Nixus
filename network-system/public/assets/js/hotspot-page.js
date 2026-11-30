/* ==========================================================================
   صفحة الدخول على أجهزة MikroTik: المعاينة الحيّة للصفحة الجاهزة، وشاشة تحديد حقول «صفحتي» بالنقر.
   شاشة التحديد: صفحة الزبون في إطار معزول (sandbox بلا allow-scripts وبلا allow-same-origin)؛ كل حقل وزر في نسخة العرض
   مغلّف برابط تحديد برمز سري يرد 204، واللوحة تقرأ آخر نقرة. المحدِّدات تُحسب هنا بمحلّل HTML نفسه الذي يستخدمه متصفح الزبون.
   ========================================================================== */
(function (window, document) {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var csrfMeta = $('meta[name="csrf-token"]');
  var CSRF = csrfMeta ? csrfMeta.getAttribute('content') : '';

  function json(r) { return r.json(); }
  function kb(b) { return (b / 1024).toFixed(1) + 'KB'; }

  // وضع النشر يتبع التبويب الظاهر
  var modeInput = $('[data-hp-mode]');
  $$('[data-hp-modes] [data-tab]').forEach(function (t) {
    t.addEventListener('click', function () { if (modeInput) { modeInput.value = t.getAttribute('data-tab'); } });
  });
  if (/^#(ready|custom)$/.test(location.hash)) {
    var pre = $('[data-hp-modes] [data-tab="' + location.hash.substr(1) + '"]');
    if (pre) { pre.click(); }
  }

  // ------------------------------------------------------------------
  // الصفحة الجاهزة: معاينة حيّة
  // ------------------------------------------------------------------
  var form = $('[data-hp-ready]');
  var frame = $('[data-hp-frame]');
  if (form && frame) {
    var page = 'login', timer = null, seq = 0;
    var bg = $('[data-hp-bg]', form);
    var any = $('[data-hp-color-any]', form);

    var refresh = function () {
      var fd = new FormData(form);
      fd.append('page', page);
      var my = ++seq;
      form.classList.add('is-previewing');
      fetch(form.getAttribute('data-preview'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': CSRF } })
        .then(json).then(function (d) {
          if (my !== seq || !d || !d.ok) { return; }
          frame.setAttribute('srcdoc', d.html);
          var l = $('[data-size-login]'), f = $('[data-size-folder]');
          if (l) { l.textContent = kb(d.sizes.login); l.classList.toggle('is-over', d.sizes.login > d.budget.login); }
          if (f) { f.textContent = kb(d.sizes.folder); f.classList.toggle('is-over', d.sizes.folder > d.budget.folder); }
        })['catch'](function () {}).then(function () { if (my === seq) { form.classList.remove('is-previewing'); } });
    };
    var soon = function () { clearTimeout(timer); timer = setTimeout(refresh, 260); };

    form.addEventListener('input', function (e) {
      if (e.target === any) { $$('input[name="color"]', form).forEach(function (r) { r.checked = false; }); }
      soon();
    });
    form.addEventListener('change', function (e) {
      if (e.target.name === 'template' && bg) { bg.hidden = e.target.value !== 'photo'; }
      if (e.target.name === 'color' && any) { any.value = e.target.value; }
      soon();
    });
    $$('[data-hp-pages] [data-page]').forEach(function (b) {
      b.addEventListener('click', function () {
        $$('[data-hp-pages] [data-page]').forEach(function (x) { x.classList.toggle('is-active', x === b); });
        page = b.getAttribute('data-page');
        refresh();
      });
    });
  }

  // ------------------------------------------------------------------
  // «صفحتي»: شاشة التحديد بالنقر
  // ------------------------------------------------------------------
  var picker = $('[data-hp-picker]');
  var selForm = $('[data-hp-selectors]');
  if (!picker || !selForm) { return; }
  var steps = $('[data-hp-steps]');
  var source = null, doc = null, items = [], token = null, pickUrl = '', last = null, poll = null, step = 'code';
  var picked = { code: null, submit: null };

  var TYPING = /^(text|tel|number|email|search|password|)$/;
  function kind(el) {
    var tag = el.tagName;
    if (tag === 'TEXTAREA') { return 'typing'; }
    if (tag === 'INPUT') {
      var t = (el.getAttribute('type') || '').toLowerCase();
      if (t === 'hidden') { return ''; }
      if (TYPING.test(t)) { return 'typing'; }
      if (/^(submit|button|image|reset)$/.test(t)) { return 'button'; }
      return '';
    }
    if (tag === 'BUTTON') { return 'button'; }
    if (tag === 'A') { return 'link'; }
    if (tag === 'SELECT') { return ''; }
    return 'other';
  }
  var CANDIDATES = 'input, textarea, button, a, [onclick], [role="button"]';

  function unique(sel) {
    try { return doc.querySelectorAll(sel).length === 1; } catch (e) { return false; }
  }
  var IDENT = /^[A-Za-z][\w-]*$/;
  function selectorFor(el) {
    if (el.id && IDENT.test(el.id) && unique('#' + el.id)) { return '#' + el.id; }
    var tag = el.tagName.toLowerCase();
    var name = el.getAttribute('name');
    if (name && IDENT.test(name)) {
      var byName = tag + '[name="' + name + '"]';
      if (unique(byName)) { return byName; }
      var f = el.form;
      if (f) {
        var fs = f.id && IDENT.test(f.id) && unique('#' + f.id) ? '#' + f.id : (f.getAttribute('name') && IDENT.test(f.getAttribute('name')) && unique('form[name="' + f.getAttribute('name') + '"]') ? 'form[name="' + f.getAttribute('name') + '"]' : '');
        if (fs && unique(fs + ' ' + byName)) { return fs + ' ' + byName; }
      }
    }
    var cls = (el.getAttribute('class') || '').trim().split(/\s+/).filter(function (c) { return IDENT.test(c); });
    for (var k = 1; k <= Math.min(3, cls.length); k++) {
      var byClass = tag + '.' + cls.slice(0, k).join('.');
      if (unique(byClass)) { return byClass; }
    }
    var parts = [], n = el;
    while (n && n.nodeType === 1 && n.tagName !== 'BODY' && n.tagName !== 'HTML') {
      if (n !== el && n.id && IDENT.test(n.id) && unique('#' + n.id)) { parts.unshift('#' + n.id); break; }
      var i = 1, s = n;
      while ((s = s.previousElementSibling)) { if (s.tagName === n.tagName) { i++; } }
      parts.unshift(n.tagName.toLowerCase() + ':nth-of-type(' + i + ')');
      n = n.parentElement;
    }
    if (parts.length && parts[0].charAt(0) !== '#') { parts.unshift('body'); }
    return parts.join(' > ');
  }

  // نسخة العرض: بلا سكربتات ولا معالجات، وكل حقل وزر يبلّغ عن النقر عليه
  function render() {
    var copy = new DOMParser().parseFromString(source, 'text/html');
    var list = $$(CANDIDATES, copy.body);
    $$('script, noscript, iframe, object, embed, base, meta[http-equiv]', copy).forEach(function (x) { x.parentNode.removeChild(x); });
    $$('*', copy).forEach(function (el) {
      for (var a = el.attributes.length - 1; a >= 0; a--) {
        var at = el.attributes[a];
        if (/^on/i.test(at.name) || /^\s*javascript:/i.test(at.value) || at.name === 'target' || at.name === 'formaction') { el.removeAttribute(at.name); }
      }
    });
    // نماذج الصفحة نفسها لا ترسل شيئاً (تذهب إلى رابط يرد 204)
    $$('form', copy).forEach(function (f) { f.setAttribute('action', pickUrl); f.setAttribute('method', 'get'); });
    var extra = '';
    // خارج التحديد: الصفحة للعرض فقط (لا روابط ولا نماذج)
    if (step === 'done') { $$('a[href]', copy).forEach(function (a) { a.setAttribute('href', '#'); }); }
    list.forEach(function (el, i) {
      var k = kind(el);
      if (step === 'done' || !k || (step === 'code' && k !== 'typing') || (step === 'submit' && k === 'typing')) { return; }
      el.setAttribute('data-mdx', String(i));
      if (k === 'button') {
        if (el.tagName === 'BUTTON' || el.getAttribute('type') !== 'image') { el.setAttribute('type', 'submit'); }
        el.setAttribute('form', 'mdx-f-' + i);
        extra += '<form id="mdx-f-' + i + '" action="' + pickUrl + '" method="get" hidden><input type="hidden" name="i" value="' + i + '"></form>';
        return;
      }
      if (k === 'link') {
        el.setAttribute('href', pickUrl + '?i=' + i);
        return;
      }
      if (el.closest && el.closest('a, button')) { return; }
      var wrap = copy.createElement('a');
      wrap.setAttribute('href', pickUrl + '?i=' + i);
      wrap.setAttribute('style', 'display:contents');
      el.parentNode.insertBefore(wrap, el);
      wrap.appendChild(el);
    });
    var mark = '';
    if (picked.code !== null) { mark += '[data-mdx-done="code"]{outline:3px solid #12b76a!important;outline-offset:2px}'; }
    if (picked.submit !== null) { mark += '[data-mdx-done="submit"]{outline:3px solid #f79009!important;outline-offset:2px}'; }
    ['code', 'submit'].forEach(function (key) {
      if (picked[key] !== null && list[picked[key]]) { list[picked[key]].setAttribute('data-mdx-done', key); }
    });
    var style = copy.createElement('style');
    style.textContent = '[data-mdx]{cursor:crosshair!important}[data-mdx]:hover,[data-mdx]:focus{outline:2px dashed #2453d6!important;outline-offset:2px}' + mark;
    (copy.head || copy.documentElement).appendChild(style);
    picker.setAttribute('sandbox', step === 'done' ? '' : 'allow-forms');
    picker.setAttribute('srcdoc', '<!DOCTYPE html>' + copy.documentElement.outerHTML.replace('</body>', extra + '</body>'));
  }

  function show(key, sel) {
    var input = $('[data-sel="' + key + '"]', selForm), out = $('[data-sel-show="' + key + '"]', selForm);
    if (input) { input.value = sel; }
    if (out) { out.textContent = sel || 'تلقائي'; }
  }

  function setStep(s) {
    step = s;
    if (steps) {
      steps.hidden = s === 'done';
      $$('[data-step]', steps).forEach(function (x) {
        x.classList.toggle('is-active', x.getAttribute('data-step') === s);
        x.classList.toggle('is-done', picked[x.getAttribute('data-step')] !== null);
      });
    }
    render();
  }

  function onPick(i) {
    var el = items[i];
    if (!el) { return; }
    var k = kind(el);
    if (step === 'code' && k === 'typing') {
      picked.code = i;
      show('code', selectorFor(el));
      var f = el.form;
      show('form', f ? selectorFor(f) : '');
      setStep('submit');
    } else if (step === 'submit' && k && k !== 'typing') {
      picked.submit = i;
      show('submit', selectorFor(el));
      // كلمة المرور: أول حقل password في النموذج نفسه
      var pw = el.form ? $('input[type="password"]', el.form) : null;
      if (!pw && picked.code !== null && items[picked.code].form) { pw = $('input[type="password"]', items[picked.code].form); }
      show('password', pw ? selectorFor(pw) : '');
      stop();
      setStep('done');
    }
  }

  function stop() { clearInterval(poll); poll = null; }

  function check() {
    fetch(picker.getAttribute('data-state') + '?t=' + encodeURIComponent(token), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(json).then(function (d) {
        if (!d || !d.ok) { stop(); return; }
        if (d.last && d.last !== last) {
          last = d.last;
          onPick(parseInt(d.last, 10));
        }
      })['catch'](function () {});
  }

  function open() {
    fetch(picker.getAttribute('data-source'), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json).then(function (d) {
      if (!d || !d.ok) { return null; }
      source = d.html;
      doc = new DOMParser().parseFromString(source, 'text/html');
      items = $$(CANDIDATES, doc.body);
      return fetch(picker.getAttribute('data-start'), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest' } }).then(json);
    }).then(function (t) {
      if (!t || !t.ok) { return; }
      token = t.token;
      pickUrl = t.url;
      last = null;
      picked = { code: null, submit: null };
      setStep('code');
      stop();
      poll = setInterval(check, 700);
      picker.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    })['catch'](function () {});
  }

  var openBtn = $('[data-hp-pick-open]');
  if (openBtn) { openBtn.addEventListener('click', open); }
  var doneBtn = $('[data-hp-pick-done]');
  if (doneBtn) { doneBtn.addEventListener('click', function () { stop(); setStep('done'); }); }

  // المعاينة الأولى: الصفحة بلا تحديد
  fetch(picker.getAttribute('data-source'), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json).then(function (d) {
    if (!d || !d.ok) { return; }
    source = d.html;
    doc = new DOMParser().parseFromString(source, 'text/html');
    items = $$(CANDIDATES, doc.body);
    step = 'done';
    render();
  })['catch'](function () {});
  window.addEventListener('pagehide', stop);
})(window, document);
