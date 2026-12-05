/*
 * Aghimuan pjax router.
 * Swaps only #pjax-root (page content) and page-level inline scripts/styles,
 * so the shared chrome (top bar, account widget, member list, DM widget) stays
 * mounted and keeps its live state across page switches.
 *
 * Security notes (see .kilo/plans/1795927612339-pjax-seamless-navigation.md):
 *  - GET only, same-origin only. POST forms and excluded areas never swap.
 *  - credentials: 'same-origin' so the session cookie rides along normally.
 *  - no-store on the request; HTML is already no-store from the server.
 *  - nodes are inserted with importNode/replaceChild, never innerHTML strings.
 */
(function () {
  'use strict';
  if (window.__aghiPjaxInit) return;
  window.__aghiPjaxInit = true;

  var EXCLUDE = [
    /^\/admin(\/|\.|$)/,
    /^\/library(\/|\.|$)/,
    /^\/reviewers(\/|\.|$)/,
    /^\/login(\/|\.|$)/,
    /^\/signup(\/|\.|$)/,
    /^\/feedback(\/|\.|$)/,
    /^\/api(\/|\.|$)/
  ];

  var reduceMotion = false;
  try {
    reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  } catch (e) {}

  var scrollMap = {};
  var inFlight = null;
  var liveRegion = null;

  function keyOf(path, search) {
    return path + (search || '');
  }

  function isExcluded(path) {
    for (var i = 0; i < EXCLUDE.length; i++) {
      if (EXCLUDE[i].test(path)) return true;
    }
    return false;
  }

  function ensureLiveRegion() {
    if (liveRegion) return liveRegion;
    liveRegion = document.getElementById('pjax-announcer');
    if (!liveRegion) {
      liveRegion = document.createElement('div');
      liveRegion.id = 'pjax-announcer';
      liveRegion.setAttribute('aria-live', 'polite');
      liveRegion.setAttribute('aria-atomic', 'true');
      liveRegion.style.position = 'absolute';
      liveRegion.style.width = '1px';
      liveRegion.style.height = '1px';
      liveRegion.style.padding = '0';
      liveRegion.style.margin = '-1px';
      liveRegion.style.overflow = 'hidden';
      liveRegion.style.clip = 'rect(0 0 0 0)';
      liveRegion.style.whiteSpace = 'nowrap';
      liveRegion.style.border = '0';
      document.body.appendChild(liveRegion);
    }
    return liveRegion;
  }

  function announce(msg) {
    var region = ensureLiveRegion();
    region.textContent = '';
    window.setTimeout(function () {
      region.textContent = msg;
    }, 30);
  }

  function shouldIntercept(a, e) {
    if (e.defaultPrevented) return false;
    if (e.button !== 0) return false;
    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return false;
    var target = a.getAttribute('target');
    if (target && target !== '_self') return false;
    if (a.hasAttribute('download')) return false;
    if (a.hasAttribute('data-no-pjax') || a.hasAttribute('data-pjax-ignore')) return false;
    var url;
    try {
      url = new URL(a.href, window.location.href);
    } catch (err) {
      return false;
    }
    if (url.origin !== window.location.origin) return false;
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return false;
    if (isExcluded(url.pathname)) return false;
    return true;
  }

  function isSameDocument(url) {
    return url.pathname === window.location.pathname && url.search === window.location.search;
  }

  function reexecScripts(doc) {
    var live = document.querySelectorAll('script[data-pjax-script]');
    for (var i = 0; i < live.length; i++) {
      if (live[i].parentNode) live[i].parentNode.removeChild(live[i]);
    }
    var nodes = doc.querySelectorAll('script[data-pjax-script]');
    for (var j = 0; j < nodes.length; j++) {
      var srcNode = nodes[j];
      var n = document.createElement('script');
      for (var k = 0; k < srcNode.attributes.length; k++) {
        var at = srcNode.attributes[k];
        if (at.name === 'data-pjax-script') continue;
        if (at.name === 'src') {
          n.setAttribute('src', srcNode.getAttribute('src'));
        } else {
          n.setAttribute(at.name, at.value);
        }
      }
      n.setAttribute('data-pjax-script', '');
      n.textContent = srcNode.textContent;
      n.onerror = function (e) {
        console.error('PJAX script error:', e);
      };
      document.body.appendChild(n);
    }
  }

  function swapStyles(doc) {
    var newStyles = doc.querySelectorAll('style[data-pjax-style]');
    var liveStyles = document.querySelectorAll('style[data-pjax-style]');
    for (var i = 0; i < newStyles.length; i++) {
      if (liveStyles[i]) {
        liveStyles[i].textContent = newStyles[i].textContent;
      } else {
        var n = document.createElement('style');
        n.setAttribute('data-pjax-style', '');
        n.textContent = newStyles[i].textContent;
        document.head.appendChild(n);
      }
    }
    for (var j = newStyles.length; j < liveStyles.length; j++) {
      if (liveStyles[j].parentNode) liveStyles[j].parentNode.removeChild(liveStyles[j]);
    }
  }

  function focusMain() {
    var main = document.getElementById('main');
    if (!main) return;
    if (!main.hasAttribute('tabindex')) main.setAttribute('tabindex', '-1');
    try {
      main.focus({ preventScroll: true });
    } catch (e) {
      try { main.focus(); } catch (e2) {}
    }
  }

  function normPath(p) {
    if (!p) return '/index.html';
    p = String(p).split('?')[0].split('#')[0];
    if (p === '/' || p === '') return '/index.html';
    if (p.length > 1 && p.charAt(p.length - 1) === '/') p = p.slice(0, -1);
    if (p === '/creation.html') return '/creations/index.html';
    if (p === '/resources/suggest.html') return '/resources/index.html';
    if (p === '/creations/submit.html') return '/creations/index.html';
    if (p === '/resources/index.html') return '/resources';
    if (p === '/creations/index.html') return '/creations';
    return p;
  }

  function navLinkPath(a) {
    var raw = a.getAttribute('href') || '';
    try {
      return new URL(raw, window.location.origin + '/').pathname;
    } catch (e) {
      return '';
    }
  }

  function positionGlow() {
    var links = document.querySelector('.topnav-links');
    if (!links) return;
    var glow = links.querySelector('.topnav-glow');
    if (!glow) {
      glow = document.createElement('span');
      glow.className = 'topnav-glow';
      glow.setAttribute('aria-hidden', 'true');
      links.appendChild(glow);
    }
    var active = links.querySelector('a.is-active');
    if (!active || !active.offsetWidth) {
      glow.style.opacity = '0';
      return;
    }
    glow.style.width = active.offsetWidth + 'px';
    glow.style.transform = 'translateX(' + active.offsetLeft + 'px)';
    glow.style.opacity = '1';
  }

  function updateActiveNav() {
    var current = normPath(window.location.pathname);
    var containers = document.querySelectorAll('.topnav-links, .tabbar, .drawer-nav');
    for (var i = 0; i < containers.length; i++) {
      var links = containers[i].querySelectorAll('a[href]');
      for (var j = 0; j < links.length; j++) {
        var on = normPath(navLinkPath(links[j])) === current;
        links[j].classList.toggle('is-active', on);
        if (on) links[j].setAttribute('aria-current', 'page');
        else links[j].removeAttribute('aria-current');
      }
    }
    positionGlow();
    syncTopNavAction(current);
    if (window.AghiNavDrawerSetAction) {
      window.AghiNavDrawerSetAction(current);
    }
  }

  var TOPNAV_ACTIONS = {
    '/resources': { label: 'Suggest', href: 'suggest.html' },
    '/creations': { label: 'Submit', href: 'submit.html' }
  };

  function syncTopNavAction(current) {
    var topnav = document.querySelector('.topnav');
    if (!topnav) return;

    var account = topnav.querySelector('.topnav-account');
    if (!account) return;

    var cfg = TOPNAV_ACTIONS[current];
    if (!cfg) return;

    var existing = account.querySelector('.topnav-action');
    if (existing) {
      existing.remove();
    }

    var btn = document.createElement('a');
    btn.className = 'btn btn-primary btn-sm topnav-action';
    btn.href = cfg.href;
    btn.innerHTML =
      '<svg class="ic" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>' +
      '<span class="btn-label">' + cfg.label + '</span>';
    account.insertBefore(btn, account.querySelector('#membersBtn') || null);
  }

  function navigate(url, push) {
    if (inFlight) {
      try { inFlight.abort(); } catch (e) {}
    }
    var ctrl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
    inFlight = ctrl;

    if (push) {
      scrollMap[keyOf(window.location.pathname, window.location.search)] =
        window.scrollY || window.pageYOffset || 0;
    }

    var opts = { credentials: 'same-origin', cache: 'no-store' };
    if (ctrl) opts.signal = ctrl.signal;
    opts.headers = { 'X-PJAX': '1', Accept: 'text/html' };

    var pjaxUrl = url + (url.indexOf('?') === -1 ? '?' : '&') + '_pjax=' + Date.now();

    fetch(pjaxUrl, opts)
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        var ct = r.headers.get('content-type') || '';
        if (ct && ct.indexOf('text/html') === -1) throw new Error('not html');
        return r.text();
      })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var newRoot = doc.getElementById('pjax-root');
        var liveRoot = document.getElementById('pjax-root');
        if (!newRoot || !liveRoot || !liveRoot.parentNode) throw new Error('no root');
        swapStyles(doc);
        var imported = document.importNode(newRoot, true);
        liveRoot.parentNode.replaceChild(imported, liveRoot);
        var _onerror = window.onerror;
        window.onerror = function () { return true; };
        try { reexecScripts(doc); } finally { window.onerror = _onerror; }
        if (doc.title) document.title = doc.title;
        var u = new URL(url, window.location.href);
        if (push) {
          history.pushState({ pjax: true, url: url }, '', url);
          window.scrollTo(0, 0);
        } else {
          var pos = scrollMap[keyOf(u.pathname, u.search)];
          window.scrollTo(0, pos || 0);
        }
        focusMain();
        updateActiveNav();
        if ((u.pathname === '/' || u.pathname === '/index.html') && window.loadAnnouncements) {
          window.loadAnnouncements();
        }
        if ((u.pathname === '/' || u.pathname === '/index.html') && window.loadEvents) {
          window.loadEvents();
        }
        var np = normPath(u.pathname);
        if ((np === '/resources' || np === '/creations') && window.boot) {
          window.boot();
        }
        announce(document.title);
        if (u.hash) {
          var el = null;
          try { el = document.getElementById(u.hash.slice(1)); } catch (e) {}
          if (el && el.scrollIntoView) el.scrollIntoView();
        }
        inFlight = null;
      })
      .catch(function (err) {
        if (err && err.name === 'AbortError') return;
        window.location.href = url;
      });
  }

  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) return;
    if (!shouldIntercept(a, e)) return;
    var url = new URL(a.href, window.location.href);
    if (isSameDocument(url)) {
      e.preventDefault();
      if (url.hash) {
        var el = null;
        try { el = document.getElementById(url.hash.slice(1)); } catch (e2) {}
        if (el && el.scrollIntoView) el.scrollIntoView();
      } else {
        window.scrollTo({ top: 0, behavior: reduceMotion ? 'auto' : 'smooth' });
      }
      return;
    }
    e.preventDefault();
    navigate(url.pathname + url.search + (url.hash || ''), true);
  });

  window.addEventListener('popstate', function (e) {
    var st = e.state;
    if (st && st.pjax && st.url) {
      navigate(st.url, false);
    }
  });

  try {
    history.scrollRestoration = 'manual';
  } catch (e) {}

  updateActiveNav();
  var resizeTimer = null;
  window.addEventListener('resize', function () {
    if (resizeTimer) window.clearTimeout(resizeTimer);
    resizeTimer = window.setTimeout(positionGlow, 120);
  });
})();