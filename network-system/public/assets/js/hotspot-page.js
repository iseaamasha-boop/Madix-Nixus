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

  // نسخة للعرض فقط: بلا سكربتات ولا إطارات ولا تحويل تلقائي ولا معالجات أحداث
  function sanitize(copy) {
    $$('script, noscript, iframe, object, embed, base, meta[http-equiv]', copy).forEach(function (x) { x.parentNode.removeChild(x); });
    $$('*', copy).forEach(function (el) {
      for (var a = el.attributes.length - 1; a >= 0; a--) {
        var at = el.attributes[a];
        if (/^on/i.test(at.name) || /^\s*javascript:/i.test(at.value) || at.name === 'target' || at.name === 'formaction') { el.removeAttribute(at.name); }
      }
    });
  }

  // وثيقة في إطار معاينة: روابط الصفحة وتحويلاتها تذهب إلى رابط في النظام يرد 204 فيبقى الإطار على الصفحة
  function setDoc(frame, html, sandbox) {
    frame.setAttribute('sandbox', sandbox);
    frame.setAttribute('srcdoc', html);
  }

  // ------------------------------------------------------------------
  // المعاينة: كل صفحة كاملة كما يراها الزبون على هاتفه (المربوطة بسكربتاتها، والمكتبة بواجهة وهمية ببيانات الشبكة:
  // بطاقة الوقت والرصيد والإعلانات ورسالة الخطأ بالعربية) في إطار جوال معزول (allow-scripts بلا نفس الأصل)،
  // وكل الصفحات معاً، والصورة والخط والصوت والفيديو كما هي، والأنماط والسكربتات والنصوص نصاً؛ والسهمان ينقلان بين الملفات
  // ------------------------------------------------------------------
  var preview = (function () {
    var dlg = $('[data-hp-preview-dialog]');
    if (!dlg) { return null; }
    var body = $('[data-hp-pv-body]', dlg), nameEl = $('[data-hp-pv-name]', dlg), metaEl = $('[data-hp-pv-meta]', dlg), countEl = $('[data-hp-pv-count]', dlg);
    var prevBtn = $('[data-hp-pv-prev]', dlg), nextBtn = $('[data-hp-pv-next]', dlg), dl = $('[data-hp-pv-download]', dlg), allBtn = $('[data-hp-pv-all]', dlg);
    var current = null, seq = 0, fontSeq = 0, observer = null;
    var READY = [['login', 'الدخول'], ['alogin', 'بعد الدخول'], ['status', 'الحالة'], ['logout', 'الخروج'], ['error', 'الخطأ']];
    var files = function () { return $$('[data-hp-file]').map(function (li) { return li.getAttribute('data-hp-file'); }); };
    var pages = function () { return $$('[data-hp-file][data-gallery]').map(function (li) { return li.getAttribute('data-hp-file'); }); };
    var row = function (path) { return $$('[data-hp-file]').filter(function (li) { return li.getAttribute('data-hp-file') === path; })[0] || null; };
    var el = function (tag, cls, text) {
      var n = document.createElement(tag);
      if (cls) { n.className = cls; }
      if (text != null) { n.textContent = text; }
      return n;
    };
    var clear = function () {
      if (observer) { observer.disconnect(); observer = null; }
      while (body.firstChild) { body.removeChild(body.firstChild); }
    };
    var open = function () { if (!dlg.open && window.SN) { SN.openModal(dlg); } };
    var title = function (text, isPath) {
      nameEl.textContent = text;
      nameEl.classList.toggle('mono', !!isPath);
      nameEl.setAttribute('dir', isPath ? 'ltr' : 'auto');
    };

    // الصفحة الكاملة في إطار جوال: سكربتاتها تعمل بلا نفس الأصل وبلا نماذج ولا نوافذ، وسياستها تمنع الاتصال بالشبكة.
    // تُعرض بعرض هاتف حقيقي (360×740) مصغّرة على قدر الإطار، فتظهر كما على الجوال تماماً
    var phone = function (html, label) {
      var ph = el('div', 'hp-phone hp-pv-phone'), screen = el('div', 'hp-screen'), frame = el('iframe');
      frame.setAttribute('title', label);
      setDoc(frame, html, 'allow-scripts');
      screen.appendChild(frame);
      ph.appendChild(screen);
      var fit = function () {
        var w = screen.clientWidth;
        if (w) { frame.style.transform = 'scale(' + (w / 360) + ')'; }
      };
      if ('ResizeObserver' in window) { new ResizeObserver(fit).observe(screen); } else { setTimeout(fit, 0); window.addEventListener('resize', fit); }
      return ph;
    };
    var pageHtml = function (d) {
      if (d.complete) { return d.html; }
      // صفحة بلا سكربتات (احتياط): نسخة للعرض فقط
      var copy = new DOMParser().parseFromString(d.html, 'text/html');
      sanitize(copy);
      $$('a[href]', copy).forEach(function (a) { a.setAttribute('href', '#'); });
      return '<!DOCTYPE html>' + copy.documentElement.outerHTML;
    };

    var draw = function (d) {
      clear();
      if (d.kind === 'page') {
        body.appendChild(phone(pageHtml(d), d.path));
      } else if (d.kind === 'image') {
        var box = el('div', 'hp-pv-img'), img = el('img');
        img.alt = '';
        img.onload = function () { if (current === d.path && img.naturalWidth) { metaEl.textContent += ' · ' + img.naturalWidth + '×' + img.naturalHeight; } };
        img.src = d.data;
        box.appendChild(img);
        body.appendChild(box);
      } else if (d.kind === 'font') {
        var family = 'hp-pv-font-' + (++fontSeq);
        var st = el('style');
        st.textContent = "@font-face{font-family:'" + family + "';src:url(" + d.data + ')}';
        var sample = el('div', 'hp-pv-font');
        sample.style.fontFamily = "'" + family + "', sans-serif";
        sample.appendChild(el('div', '', 'أبجد هوز حطي كلمن سعفص قرشت'));
        sample.appendChild(el('div', '', '0123456789 ٠١٢٣٤٥٦٧٨٩'));
        sample.appendChild(el('div', '', 'ABCDEFGHIJKLM abcdefghijklm'));
        body.appendChild(st);
        body.appendChild(sample);
      } else if (d.kind === 'media') {
        var media = el(/^video\//.test(d.mime) ? 'video' : 'audio', 'hp-pv-media');
        media.controls = true;
        media.preload = 'metadata';
        media.src = d.data;
        body.appendChild(media);
      } else {
        body.appendChild(el('pre', 'hp-pv-code', d.text + (d.cut ? '\n…' : '')));
        body.lastChild.setAttribute('dir', 'ltr');
      }
    };

    var fail = function (msg) {
      body.removeAttribute('aria-busy');
      clear();
      body.appendChild(el('div', 'hp-pv-error', msg || 'تعذّر عرض الملف.'));
    };
    var getFile = function (path) {
      return fetch(dlg.getAttribute('data-url') + '?path=' + encodeURIComponent(path), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json);
    };

    // ملف واحد، والسهمان بين ملفات المجلد
    var show = function (path) {
      var list = files(), i = list.indexOf(path), li = row(path), my = ++seq;
      if (i < 0) { return; }
      current = path;
      dlg.classList.remove('is-all');
      title(path, true);
      metaEl.textContent = li ? li.getAttribute('data-role') : '';
      countEl.textContent = (i + 1) + ' / ' + list.length;
      prevBtn.disabled = i <= 0;
      nextBtn.disabled = i >= list.length - 1;
      dl.setAttribute('href', li ? li.getAttribute('data-download') : '#');
      allBtn.hidden = pages().length < 2;
      clear();
      body.appendChild(el('span', 'spinner'));
      body.setAttribute('aria-busy', 'true');
      open();
      getFile(path).then(function (d) {
        if (my !== seq) { return; }
        body.removeAttribute('aria-busy');
        if (!d || !d.ok) { fail(d && d.message); return; }
        metaEl.textContent = (li ? li.getAttribute('data-role') + ' · ' : '') + kb(d.size);
        draw(d);
      })['catch'](function () { if (my === seq) { fail(); } });
    };

    // كل الصفحات معاً: لكل صفحة إطار جوال يُحمَّل حين يظهر
    var showAll = function (items) {
      var my = ++seq;
      current = null;
      dlg.classList.add('is-all');
      title('كل الصفحات', false);
      metaEl.textContent = 'الصفحات: ' + items.length;
      allBtn.hidden = true;
      clear();
      var grid = el('div', 'hp-pv-all');
      items.forEach(function (it) {
        var card = el('div', 'hp-pv-card'), slot = el('div', 'hp-pv-slot'), cap = el(it.path ? 'button' : 'div', 'hp-pv-cap');
        slot.appendChild(el('span', 'spinner'));
        if (it.path) {
          cap.type = 'button';
          cap.setAttribute('data-hp-preview', it.path);
        }
        cap.appendChild(el('b', '', it.label));
        if (it.path) { var nm = el('span', 'mono', it.path); nm.setAttribute('dir', 'ltr'); cap.appendChild(nm); }
        card.appendChild(slot);
        card.appendChild(cap);
        card._load = function () {
          if (card._started) { return; }
          card._started = true;
          it.load().then(function (html) {
            if (my !== seq) { return; }
            while (slot.firstChild) { slot.removeChild(slot.firstChild); }
            if (html === null) { slot.appendChild(el('div', 'hp-pv-error', 'تعذّر عرض الملف.')); return; }
            slot.appendChild(phone(html, it.label));
          })['catch'](function () {
            if (my !== seq) { return; }
            while (slot.firstChild) { slot.removeChild(slot.firstChild); }
            slot.appendChild(el('div', 'hp-pv-error', 'تعذّر عرض الملف.'));
          });
        };
        grid.appendChild(card);
      });
      body.appendChild(grid);
      open();
      var cards = $$('.hp-pv-card', grid);
      if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(function (entries) {
          entries.forEach(function (en) { if (en.isIntersecting) { en.target._load(); } });
        }, { root: body, rootMargin: '400px 0px' });
        cards.forEach(function (c) { observer.observe(c); });
      } else {
        cards.forEach(function (c) { c._load(); });
      }
    };
    var showFolder = function () {
      showAll(pages().map(function (p) {
        var li = row(p);
        return { path: p, label: li ? li.getAttribute('data-role') || p : p, load: function () {
          return getFile(p).then(function (d) { return d && d.ok && d.kind === 'page' ? pageHtml(d) : null; });
        } };
      }));
    };
    var showReady = function (form) {
      showAll(READY.map(function (x) {
        return { path: '', label: x[1], load: function () {
          var fd = new FormData(form);
          fd.append('page', x[0]);
          return fetch(form.getAttribute('data-preview'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': CSRF } })
            .then(json).then(function (d) { return d && d.ok ? d.html : null; });
        } };
      }));
    };

    var step = function (d) {
      if (current === null) { return; }
      var list = files(), i = list.indexOf(current);
      if (list[i + d] !== undefined) { show(list[i + d]); }
    };
    prevBtn.addEventListener('click', function () { step(-1); });
    nextBtn.addEventListener('click', function () { step(1); });
    allBtn.addEventListener('click', showFolder);
    // الأسهم في لوحة المفاتيح باتجاه الصفحة: في العربية السهم الأيسر للتالي
    document.addEventListener('keydown', function (e) {
      if (!dlg.open || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) { return; }
      if (e.target && /^(INPUT|TEXTAREA|SELECT|VIDEO|AUDIO)$/.test(e.target.tagName)) { return; }
      var rtl = (document.documentElement.getAttribute('dir') || 'rtl') === 'rtl';
      step((e.key === 'ArrowLeft') === rtl ? 1 : -1);
      e.preventDefault();
    });
    dlg.addEventListener('close', function () { seq++; current = null; clear(); });
    document.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target : null;
      if (!t) { return; }
      var b = t.closest('[data-hp-preview]');
      if (b) { e.preventDefault(); show(b.getAttribute('data-hp-preview')); return; }
      if (t.closest('[data-hp-preview-all]')) { e.preventDefault(); showFolder(); return; }
      var r = t.closest('[data-hp-ready-all]');
      if (r) { e.preventDefault(); var f = $('[data-hp-ready]'); if (f) { showReady(f); } }
    });
    // بعد الرفع: تظهر كل صفحات المجلد كاملة (أو أول ملف إن لم تكن صفحات)، ويُحذف الطلب من الرابط
    if (/[?&]preview=1(&|$)/.test(location.search)) {
      if (window.history && history.replaceState) { history.replaceState(null, '', location.pathname + location.search.replace(/([?&])preview=1(&|$)/, function (m, a, b) { return b ? a : ''; }) + location.hash); }
      if (pages().length) { showFolder(); } else if (files().length) { show(files()[0]); }
    }
    return { getFile: getFile, pageHtml: pageHtml };
  })();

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
    var any = $('[data-hp-color-any]', form);

    var refresh = function () {
      var fd = new FormData(form);
      fd.append('page', page);
      var my = ++seq;
      form.classList.add('is-previewing');
      fetch(form.getAttribute('data-preview'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': CSRF } })
        .then(json).then(function (d) {
          if (my !== seq || !d || !d.ok) { return; }
          setDoc(frame, d.html, 'allow-scripts');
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
      if (e.target.name === 'color' && any && e.target.value !== 'auto') { any.value = e.target.value; }
      // زر الدفع والبطاقات: الحقول تظهر مع تفعيل كل منهما
      var part = e.target.getAttribute && e.target.getAttribute('data-hp-toggle');
      if (part) { $$('[data-hp-part="' + part + '"]', form).forEach(function (x) { x.hidden = !e.target.checked; }); }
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
  // «صفحتي»: رفع ملفات الصفحة أو ملف zip أو مجلد كامل. الاختيار الذي يزيد على حد الخادم (عدد الملفات أو الحجم)
  // أو المختار مجلداً يُرسل على دفعات (الملف المضغوط وحده في دفعته) بمسار كل ملف داخل مجلد الصفحة.
  // ------------------------------------------------------------------
  var up = $('[data-hp-upload]');
  if (up) {
    var filesIn = $('[data-hp-files]', up), folderIn = $('[data-hp-folder]', up), picked = $('[data-hp-picked]', up);
    var folderBtn = $('[data-hp-folder-open]', up), progress = $('[data-hp-progress]', up), drop = $('[data-hp-drop]', up);
    // حدود الخادم (عدد الملفات وحجم الطلب) تُقرأ عند الإرسال
    var maxFiles = function () { return Math.max(1, parseInt(up.getAttribute('data-max-files'), 10) || 20); };
    var maxBytes = function () { return Math.max(1048576, parseInt(up.getAttribute('data-max-bytes'), 10) || 8388608); };
    var pickedText = picked ? picked.textContent : '';
    var folderList = [];

    // المجلد المختار: الجذر هو مجلد أقرب login.html، وإلا المجلد المختار نفسه؛ ما خارجه لا يُرسل
    var folderPaths = function (files) {
      var list = Array.prototype.slice.call(files).map(function (f) { return { file: f, path: String(f.webkitRelativePath || f.name).replace(/\\/g, '/') }; });
      var best = null;
      list.forEach(function (x) { if (/(^|\/)login\.html?$/i.test(x.path) && (!best || x.path.split('/').length < best.split('/').length)) { best = x.path; } });
      var root = best !== null ? best.replace(/[^\/]*$/, '') : (list.length && list[0].path.indexOf('/') > -1 ? list[0].path.split('/')[0] + '/' : '');
      return list.filter(function (x) { return x.path.indexOf(root) === 0 && x.path.length > root.length; })
        .map(function (x) { return { file: x.file, path: x.path.substr(root.length) }; });
    };
    var chosen = function () {
      var list = Array.prototype.slice.call(filesIn.files || []).map(function (f) { return { file: f, path: '' }; });
      return list.concat(folderList);
    };
    var describe = function () {
      var list = chosen();
      if (!picked) { return; }
      if (!list.length) { picked.textContent = pickedText; return; }
      var names = list.slice(0, 4).map(function (x) { return x.path || x.file.name; }).join(' · ');
      picked.textContent = list.length > 4 ? names + ' … (' + list.length + ')' : names;
    };
    if (folderBtn && folderIn && 'webkitdirectory' in folderIn && !/Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
      folderBtn.hidden = false;
      folderBtn.addEventListener('click', function () { folderIn.click(); });
      folderIn.addEventListener('change', function () {
        folderList = folderPaths(folderIn.files || []);
        filesIn.required = !folderList.length;
        describe();
      });
    }
    filesIn.addEventListener('change', describe);
    if (drop) {
      ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function () { drop.classList.add('is-over'); }); });
      ['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function () { drop.classList.remove('is-over'); }); });
    }

    // دفعات: الملفات المضغوطة كل منها وحده، ثم الصفحات، ثم الباقي، بحد عدد الملفات والحجم في الطلب الواحد
    var batches = function (list) {
      var zips = [], pages = [], rest = [], out = [], cur = [], size = 0;
      var per = Math.max(1, Math.min(maxFiles(), 40)), limit = maxBytes() * 0.8;
      list.forEach(function (x) {
        if (/\.zip$/i.test(x.file.name)) { zips.push(x); } else if (/\.html?$/i.test(x.file.name)) { pages.push(x); } else { rest.push(x); }
      });
      zips.forEach(function (x) { out.push([x]); });
      pages.concat(rest).forEach(function (x) {
        if (cur.length && (cur.length >= per || size + x.file.size > limit)) { out.push(cur); cur = []; size = 0; }
        cur.push(x);
        size += x.file.size;
      });
      if (cur.length) { out.push(cur); }
      return out;
    };

    var busy = false;
    var setBusy = function (on) {
      busy = on;
      $$('button', up).forEach(function (b) { b.disabled = on; });
      if (progress) { progress.hidden = !on; }
    };
    var send = function (groups) {
      var n = groups.length, i = 0, bar = $('[data-hp-bar]', up), count = $('[data-hp-count]', up);
      setBusy(true);
      var show = function () {
        if (bar) { bar.style.transform = 'scaleX(' + (n ? i / n : 0) + ')'; }
        if (count) { count.textContent = i + ' / ' + n; }
      };
      show();
      var next = function () {
        if (i >= n) {
          location.href = location.pathname + '?tab=custom&preview=1';
          return;
        }
        var fd = new FormData();
        fd.append('_token', CSRF);
        fd.append('batch', String(i + 1));
        fd.append('batches', String(n));
        groups[i].forEach(function (x, k) {
          fd.append('files[' + k + ']', x.file, x.file.name);
          if (x.path) { fd.append('paths[' + k + ']', x.path); }
        });
        fetch(up.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': CSRF } })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (!d || !d.ok) {
              if (window.SN) { SN.toast('error', (d && d.message) || 'تعذّر الرفع.'); }
              setBusy(false);
              return;
            }
            i++;
            show();
            next();
          })['catch'](function () {
            if (window.SN) { SN.toast('error', 'تعذّر الرفع.'); }
            setBusy(false);
          });
      };
      next();
    };

    up.addEventListener('submit', function (e) {
      if (busy) { e.preventDefault(); return; }
      var list = chosen();
      if (!list.length) { return; }
      var total = list.reduce(function (a, x) { return a + x.file.size; }, 0);
      if (!folderList.length && list.length <= maxFiles() && total <= maxBytes() * 0.8) {
        setTimeout(function () { setBusy(true); }, 0);
        return;
      }
      e.preventDefault();
      send(batches(list));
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
    sanitize(copy);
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
    setDoc(picker, '<!DOCTYPE html>' + copy.documentElement.outerHTML.replace('</body>', extra + '</body>'), step === 'done' ? '' : 'allow-forms');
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

  // صفحات المجلد في الإطار نفسه كاملة كما يراها الزبون (سكربتاتها والمكتبة بواجهة وهمية)، وشاشة التحديد بلا سكربتات
  var custPages = $('[data-hp-custom-pages]');
  var pageView = 'login';
  function markPage(pg) {
    pageView = pg;
    if (custPages) { $$('[data-page]', custPages).forEach(function (x) { x.classList.toggle('is-active', x.getAttribute('data-page') === pg); }); }
  }
  function stageShow(pg) {
    markPage(pg);
    fetch(picker.getAttribute('data-preview') + '?path=' + encodeURIComponent(pg + '.html'), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json).then(function (d) {
      if (!d || !d.ok || d.kind !== 'page' || pageView !== pg || step !== 'done') { return; }
      setDoc(picker, d.html, 'allow-scripts');
    })['catch'](function () {});
  }
  if (custPages) {
    $$('[data-page]', custPages).forEach(function (b) {
      b.addEventListener('click', function () {
        stop();
        step = 'done';
        if (steps) { steps.hidden = true; }
        stageShow(b.getAttribute('data-page'));
      });
    });
  }

  function open() {
    markPage('login');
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

  // المعاينة الأولى: صفحة الدخول كاملة
  step = 'done';
  stageShow('login');
  window.addEventListener('pagehide', stop);
})(window, document);
