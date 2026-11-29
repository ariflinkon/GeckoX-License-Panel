/*
 * GeckoX License Admin: small progressive enhancements (every page works without this file).
 * - mobile sidebar toggle, "/" focuses the search box, Escape closes open menus
 * - only one top-bar menu open at a time, click outside closes it
 * - click-to-copy:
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

  // Mobile sidebar.
  document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-nav-toggle]')) {
      document.body.classList.toggle('gx-nav-open');
    } else if (ev.target.closest('[data-nav-close]')) {
      document.body.classList.remove('gx-nav-open');
    }
    // Close other open menus (details.gx-menu) when clicking elsewhere.
    document.querySelectorAll('details.gx-menu[open]').forEach(function (d) {
      if (!d.contains(ev.target)) { d.removeAttribute('open'); }
    });
  });

  document.addEventListener('keydown', function (ev) {
    var t = ev.target;
    var typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
    if (ev.key === '/' && !typing && !ev.ctrlKey && !ev.metaKey) {
      var s = document.querySelector('[data-search]');
      if (s) { ev.preventDefault(); s.focus(); s.select(); }
    }
    if (ev.key === 'Escape') {
      document.querySelectorAll('details.gx-menu[open]').forEach(function (d) { d.removeAttribute('open'); });
      document.body.classList.remove('gx-nav-open');
    }
  });

  // Forms with data-confirm ask once before submitting (destructive actions keep their CSS modal as well).
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (f.hasAttribute('data-busy')) { ev.preventDefault(); return; }
    f.setAttribute('data-busy', '');                       // stops double submits (double-issued keys)
    setTimeout(function () { f.removeAttribute('data-busy'); }, 4000);
  });

  // Two-step sign-in setup: draw the otpauth:// QR code (assets/qrcode.js is loaded only on that page).
  document.addEventListener('DOMContentLoaded', function () {
    var box = document.querySelector('[data-qr]');
    if (!box || typeof window.qrcode !== 'function') { return; }
    var qr = window.qrcode(0, 'M');
    qr.addData(box.getAttribute('data-qr'));
    qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 2, scalable: true });
    var svg = box.querySelector('svg');
    if (svg) { svg.setAttribute('class', 'h-full w-full'); svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', 'QR code for your authenticator app'); }
  });
})();
