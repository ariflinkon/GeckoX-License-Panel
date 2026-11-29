/*
 * GeckoX License Admin: click-to-copy.
 * Any element with data-copy="text" copies that text when clicked (the license key box and its
 * Copy button). Served from /assets (the Content-Security-Policy allows only same-origin scripts).
 */
(function () {
  'use strict';

  function fallbackCopy(text) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.className = 'gx-offscreen';
    document.body.appendChild(ta);
    ta.select();
    ta.setSelectionRange(0, text.length);
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(ta);
    return ok;
  }

  function copy(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return fallbackCopy(text); });
    }
    return Promise.resolve(fallbackCopy(text));
  }

  function selectText(el) {
    var target = el.querySelector('[data-copy-text]') || el;
    var range = document.createRange();
    range.selectNodeContents(target);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
  }

  function announce(msg) {
    var live = document.getElementById('gx-live');
    if (live) { live.textContent = ''; setTimeout(function () { live.textContent = msg; }, 30); }
  }

  // Keyboard: Enter or Space on a focused copy box.
  document.addEventListener('keydown', function (ev) {
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches && ev.target.matches('[data-copy][role=button]')) {
      ev.preventDefault();
      ev.target.click();
    }
  });

  document.addEventListener('click', function (ev) {
    var el = ev.target.closest('[data-copy]');
    if (!el) { return; }
    ev.preventDefault();
    var box = el.closest('.gx-copybox') || el;
    var text = el.getAttribute('data-copy');
    copy(text).then(function (ok) {
      var labels = box.querySelectorAll('[data-copy-label]');
      if (ok) {
        box.classList.add('is-copied');
        labels.forEach(function (l) { l.textContent = 'Copied'; });
        announce('Copied to clipboard');
        clearTimeout(box._gxTimer);
        box._gxTimer = setTimeout(function () {
          box.classList.remove('is-copied');
          labels.forEach(function (l) { l.textContent = l.getAttribute('data-copy-label') || 'Copy'; });
        }, 2000);
      } else {
        selectText(box);                                   // last resort: leave it selected for Ctrl+C
        announce('Press Ctrl+C to copy');
        labels.forEach(function (l) { l.textContent = 'Press Ctrl+C'; });
      }
    });
  });
})();
