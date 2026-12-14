/*
 * Thai Most – cookie / consent banner pro Meta Pixel (GDPR)
 * Pixel je ve <head> inicializovaný s fbq('consent','revoke'), takže
 * PageView ani jiné události se neodešlou, dokud návštěvník nedá souhlas.
 * Tento skript ukáže lištu, uloží volbu do localStorage a podle ní
 * souhlas udělí (grant) nebo ponechá odvolaný (revoke).
 */
/* Odkud návštěvník přišel (reklama na Facebooku apod.) – zapamatuje se na dobu návštěvy i na podstránkách,
   kde neběží main.js (např. /darkove-poukazy/, kam vedla reklama). Stejná logika je v assets/js/main.js. */
(function () {
  try {
    if (sessionStorage.getItem('tmZdroj')) return;
    var q = new URLSearchParams(location.search), us = (q.get('utm_source') || '').trim(), uc = (q.get('utm_campaign') || '').trim(), z = '';
    if (us) z = us + (uc ? ' / ' + uc : '');
    else if (q.get('fbclid')) z = 'facebook (klik)';
    else if (q.get('gclid')) z = 'google ads';
    else if (document.referrer) {
      var h = new URL(document.referrer).hostname.replace(/^www\./, '');
      if (h && h !== location.hostname.replace(/^www\./, '')) z = h;
    }
    if (z) sessionStorage.setItem('tmZdroj', z.slice(0, 80));
  } catch (e) {}
})();

(function () {
  'use strict';

  var STORAGE_KEY = 'tm_consent_v1';
  var PRIVACY_URL = '/ochrana-osobnich-udaju/';

  // Texty podle jazyka stránky (<html lang="...">)
  var TEXTS = {
    cs: {
      msg: 'Používáme cookies pro měření návštěvnosti a účinnosti reklamy (Meta Pixel). Měření spustíme jen s vaším souhlasem.',
      accept: 'Přijmout',
      reject: 'Odmítnout',
      more: 'Více informací'
    },
    de: {
      msg: 'Wir verwenden Cookies zur Messung der Besucherzahlen und der Werbewirkung (Meta Pixel). Die Messung starten wir nur mit Ihrer Zustimmung.',
      accept: 'Akzeptieren',
      reject: 'Ablehnen',
      more: 'Mehr Informationen'
    },
    en: {
      msg: 'We use cookies to measure traffic and ad performance (Meta Pixel). We only start measuring with your consent.',
      accept: 'Accept',
      reject: 'Decline',
      more: 'More information'
    }
  };

  function getLang() {
    var l = (document.documentElement.getAttribute('lang') || 'cs').toLowerCase();
    if (l.indexOf('de') === 0) return 'de';
    if (l.indexOf('en') === 0) return 'en';
    return 'cs';
  }

  function grantConsent() {
    try { if (window.fbq) { window.fbq('consent', 'grant'); } } catch (e) {}
  }

  function store(value) {
    try { localStorage.setItem(STORAGE_KEY, value); } catch (e) {}
  }

  function read() {
    try { return localStorage.getItem(STORAGE_KEY); } catch (e) { return null; }
  }

  // Už rozhodnuto dříve?
  var prior = read();
  if (prior === 'granted') { grantConsent(); return; }
  if (prior === 'denied') { return; }

  function injectStyles() {
    if (document.getElementById('tm-consent-style')) return;
    var css = '' +
      '#tm-consent{position:fixed;left:16px;right:16px;bottom:16px;z-index:2147483000;' +
      'background:#fffdf9;color:#3a3127;border:1px solid #e7ddcf;border-radius:14px;' +
      'box-shadow:0 10px 30px rgba(58,49,39,.18);padding:16px 18px;' +
      'font-family:inherit;font-size:14px;line-height:1.5;' +
      'display:flex;gap:16px;align-items:center;max-width:960px;margin:0 auto;}' +
      '#tm-consent .tm-c-text{flex:1 1 auto;}' +
      '#tm-consent a{color:#b06a4f;text-decoration:underline;}' +
      '#tm-consent .tm-c-actions{flex:0 0 auto;display:flex;gap:10px;}' +
      '#tm-consent button{cursor:pointer;border-radius:10px;padding:10px 18px;' +
      'font-size:14px;font-family:inherit;font-weight:600;border:1px solid transparent;white-space:nowrap;}' +
      '#tm-consent .tm-c-accept{background:#b06a4f;color:#fff;}' +
      '#tm-consent .tm-c-accept:hover{background:#9a5942;}' +
      '#tm-consent .tm-c-reject{background:transparent;color:#6b5d4d;border-color:#d8ccbb;}' +
      '#tm-consent .tm-c-reject:hover{background:#f2ebe0;}' +
      '@media (max-width:640px){#tm-consent{flex-direction:column;align-items:stretch;gap:12px;}' +
      '#tm-consent .tm-c-actions{justify-content:flex-end;}}';
    var s = document.createElement('style');
    s.id = 'tm-consent-style';
    s.appendChild(document.createTextNode(css));
    document.head.appendChild(s);
  }

  function showBanner() {
    var t = TEXTS[getLang()];
    injectStyles();

    var bar = document.createElement('div');
    bar.id = 'tm-consent';
    bar.setAttribute('role', 'dialog');
    bar.setAttribute('aria-live', 'polite');
    bar.setAttribute('aria-label', 'Cookies');

    var textWrap = document.createElement('div');
    textWrap.className = 'tm-c-text';
    textWrap.appendChild(document.createTextNode(t.msg + ' '));
    var link = document.createElement('a');
    link.href = PRIVACY_URL;
    link.textContent = t.more;
    textWrap.appendChild(link);

    var actions = document.createElement('div');
    actions.className = 'tm-c-actions';

    var reject = document.createElement('button');
    reject.type = 'button';
    reject.className = 'tm-c-reject';
    reject.textContent = t.reject;
    reject.addEventListener('click', function () {
      store('denied');
      remove();
    });

    var accept = document.createElement('button');
    accept.type = 'button';
    accept.className = 'tm-c-accept';
    accept.textContent = t.accept;
    accept.addEventListener('click', function () {
      store('granted');
      grantConsent();
      remove();
    });

    actions.appendChild(reject);
    actions.appendChild(accept);
    bar.appendChild(textWrap);
    bar.appendChild(actions);
    document.body.appendChild(bar);

    function remove() {
      if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', showBanner);
  } else {
    showBanner();
  }
})();
