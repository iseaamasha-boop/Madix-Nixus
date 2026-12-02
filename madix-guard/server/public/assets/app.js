/* MADIX Guard panel: forms sent in the background, QR codes, copy buttons. */
(function () {
  'use strict';

  var csrfMeta = document.querySelector('meta[name="csrf"]');
  var csrf = csrfMeta ? csrfMeta.getAttribute('content') : '';
  var toastTimer = null;

  function toast(message, isError) {
    var el = document.querySelector('.toast');
    if (!el) {
      el = document.createElement('div');
      el.className = 'toast';
      el.setAttribute('role', 'status');
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.classList.toggle('error', !!isError);
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { el.hidden = true; }, isError ? 7000 : 4500);
  }
  window.guardToast = toast;

  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!(form instanceof HTMLFormElement)) return;
    var question = form.getAttribute('data-confirm');
    if (question && !window.confirm(question)) {
      ev.preventDefault();
      return;
    }
    if (!form.hasAttribute('data-ajax')) return;
    ev.preventDefault();
    var button = ev.submitter || form.querySelector('[type=submit]');
    var data = new FormData(form);
    if (ev.submitter && ev.submitter.name) data.append(ev.submitter.name, ev.submitter.value);
    if (button) button.disabled = true;
    fetch(form.action, {
      method: 'POST',
      body: data,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': csrf }
    }).then(function (res) {
      if (res.status === 401) { window.location.href = '/login'; return null; }
      return res.json().catch(function () { return {}; }).then(function (json) {
        var ok = res.ok && json.ok !== false;
        toast(json.message || (ok ? 'تم.' : 'تعذّر التنفيذ.'), !ok);
        if (ok) {
          if (form.hasAttribute('data-reset')) form.reset();
          document.dispatchEvent(new CustomEvent('guard:command'));
        }
      });
    }).catch(function () {
      toast('تعذّر الاتصال بالخادم.', true);
    }).then(function () {
      if (button) button.disabled = false;
    });
  });

  document.querySelectorAll('[data-qr]').forEach(function (el) {
    if (typeof window.qrcode !== 'function') return;
    var qr = window.qrcode(0, 'M');
    qr.addData(el.getAttribute('data-qr'));
    qr.make();
    el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true, alt: 'QR' });
  });

  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('[data-copy]') : null;
    if (!b) return;
    var text = b.getAttribute('data-copy');
    if (navigator.clipboard) {
      navigator.clipboard.writeText(text).then(function () { toast('نُسخ.'); }, function () { toast(text); });
    } else {
      toast(text);
    }
  });

  // Countdown for one-time codes: <span data-expires="unix seconds">
  document.querySelectorAll('[data-expires]').forEach(function (el) {
    var end = Number(el.getAttribute('data-expires')) * 1000;
    function tick() {
      var left = Math.max(0, Math.round((end - Date.now()) / 1000));
      el.textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
      if (left > 0) setTimeout(tick, 1000);
    }
    tick();
  });
})();
