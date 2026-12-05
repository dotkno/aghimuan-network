/* Shared mobile navigation drawer.
   Injects a menu button into .topnav and a slide-in drawer with all primary
   links. Desktop keeps the full top nav; the button and drawer only matter
   under 860px (see styles.css). No globals, vanilla JS. */
(function () {
  'use strict';

  var drawer = null;

  var ITEMS = [
    { href: '/index.html', label: 'Home', icon: 'i-home', match: function (p) { return p === '/' || /\/index\.html$/.test(p); } },
    { href: '/about.html', label: 'About', icon: 'i-info', match: function (p) { return /\/about\.html$/.test(p); } },
    { href: '/faq.html', label: 'FAQ', icon: 'i-help', match: function (p) { return /\/faq\.html$/.test(p); } },
    { href: '/reviewers.php', label: 'Reviewers', icon: 'i-book', match: function (p) { return /\/reviewers\.php$/.test(p); } },
    { href: '/resources/index.html', label: 'Resources', icon: 'i-link', match: function (p) { return /\/resources\//.test(p); }, pjaxIgnore: true },
    { href: '/creations/index.html', label: 'Creations', icon: 'i-chip', match: function (p) { return /\/creations\//.test(p) || /\/creation\.html$/.test(p); }, pjaxIgnore: true },
    { href: '/games/index.html', label: 'Games', icon: 'i-game', match: function (p) { return /\/games\//.test(p); } },
    { href: '/feedback.php', label: 'Feedback', icon: 'i-help', feedback: true, match: function () { return false; } }
  ];

  var DRAWER_ACTIONS = {
    '/resources': { label: 'Suggest', href: 'suggest.html' },
    '/creations': { label: 'Submit', href: 'submit.html' }
  };

  function icon(id) {
    return '<svg class="ic" aria-hidden="true"><use href="#' + id + '"/></svg>';
  }

  function build() {
    if (document.getElementById('aghiDrawer')) return;

    var path = location.pathname || '/';
    var topnav = document.querySelector('.topnav');
    if (topnav && !topnav.querySelector('.topnav-menu')) {
      var menu = document.createElement('button');
      menu.type = 'button';
      menu.className = 'topnav-menu';
      menu.setAttribute('aria-label', 'Open menu');
      menu.setAttribute('aria-expanded', 'false');
      menu.setAttribute('aria-controls', 'aghiDrawer');
      menu.innerHTML = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>';
      topnav.insertBefore(menu, topnav.firstChild);
    }

    var overlay = document.createElement('div');
    overlay.className = 'drawer-overlay';
    overlay.hidden = true;
    document.body.appendChild(overlay);

    var drawerEl = document.createElement('aside');
    drawerEl.className = 'drawer';
    drawerEl.id = 'aghiDrawer';
    drawerEl.setAttribute('aria-hidden', 'true');
    drawerEl.setAttribute('aria-label', 'Menu');
    drawer = drawerEl;

    var links = ITEMS.map(function (it) {
      var active = it.match(path);
      var pjaxAttr = it.pjaxIgnore ? ' data-pjax-ignore' : '';
      return '<a class="drawer-link' + (active ? ' is-active' : '') + (it.feedback ? ' js-feedback' : '') + '"' +
        (active ? ' aria-current="page"' : '') + ' href="' + it.href + '"' + pjaxAttr + '>' +
        icon(it.icon) + '<span>' + it.label + '</span></a>';
    }).join('');

    drawer.innerHTML =
      '<div class="drawer-head">' +
        '<span class="drawer-title">Menu</span>' +
        '<button type="button" class="drawer-close" aria-label="Close menu">' +
          '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>' +
        '</button>' +
      '</div>' +
      '<nav class="drawer-nav">' + links + '</nav>';

    drawer.inert = true;
    document.body.appendChild(drawer);

    var menuBtn = topnav ? topnav.querySelector('.topnav-menu') : null;
    var closeBtn = drawer.querySelector('.drawer-close');
    var lastFocus = null;

    function focusables() {
      return drawer.querySelectorAll('a[href], button:not([disabled])');
    }

    function open() {
      lastFocus = document.activeElement;
      overlay.hidden = false;
      drawer.inert = false;
      drawer.classList.add('open');
      overlay.classList.add('open');
      drawer.setAttribute('aria-hidden', 'false');
      if (menuBtn) menuBtn.setAttribute('aria-expanded', 'true');
      document.body.classList.add('drawer-open');
      var f = focusables();
      if (f.length) f[0].focus();
    }

    function close() {
      drawer.classList.remove('open');
      overlay.classList.remove('open');
      drawer.setAttribute('aria-hidden', 'true');
      drawer.inert = true;
      if (menuBtn) menuBtn.setAttribute('aria-expanded', 'false');
      document.body.classList.remove('drawer-open');
      window.setTimeout(function () { overlay.hidden = true; }, 200);
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    if (menuBtn) menuBtn.addEventListener('click', open);
    if (closeBtn) closeBtn.addEventListener('click', close);
    overlay.addEventListener('click', close);

    document.addEventListener('keydown', function (e) {
      if (!drawer.classList.contains('open')) return;
      if (e.key === 'Escape') { close(); return; }
      if (e.key !== 'Tab') return;
      var f = focusables();
      if (!f.length) return;
      var first = f[0];
      var last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });

    // Hide the feedback item when the form is off. Fail-soft.
    try {
      fetch('/api/feedback.php', { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d || d.enabled !== false) return;
          drawer.querySelectorAll('.js-feedback').forEach(function (el) { el.style.display = 'none'; });
        })
        .catch(function () {});
    } catch (e) {}

    setActionButton(path);
  }

  function setActionButton(current) {
    var nav = drawer.querySelector('.drawer-nav');
    if (!nav) return;

    var existing = nav.querySelector('.drawer-action');
    if (existing) {
      existing.remove();
    }

    var cfg = DRAWER_ACTIONS[current];
    if (!cfg) return;

    var link = document.createElement('a');
    link.className = 'drawer-link drawer-action';
    link.href = cfg.href;
    link.innerHTML =
      '<svg class="ic" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>' +
      '<span>' + cfg.label + '</span>';
    nav.appendChild(link);
  }

  window.AghiNavDrawerSetAction = setActionButton;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', build);
  } else {
    build();
  }
})();