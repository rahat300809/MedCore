(function () {
  const btn = document.getElementById('mc-menu-btn');
  const menu = document.getElementById('mc-menu');
  if (btn && menu) {
    btn.addEventListener('click', function () {
      const open = menu.hasAttribute('hidden');
      if (open) {
        menu.removeAttribute('hidden');
        menu.classList.add('open');
      } else {
        menu.setAttribute('hidden', '');
        menu.classList.remove('open');
      }
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  const railToggle = document.getElementById('mcRailToggle');
  const railBody = document.getElementById('mcRailBody');
  const tabMore = document.getElementById('mcTabMore');
  if (railToggle && railBody) {
    const setMenu = function (open) {
      railBody.classList.toggle('open', open);
      [railToggle, tabMore].forEach(function (b) { if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
    };
    const toggle = function () { setMenu(!railBody.classList.contains('open')); };
    railToggle.addEventListener('click', toggle);
    if (tabMore) tabMore.addEventListener('click', toggle);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && railBody.classList.contains('open')) { setMenu(false); railToggle.focus(); }
    });
    document.addEventListener('click', function (e) {
      if (!railBody.classList.contains('open')) return;
      if (!e.target.closest('.mc-rail') && !e.target.closest('#mcTabMore')) setMenu(false);
    });
  }

  // On phones each table row becomes a card, so every cell needs its column name
  document.querySelectorAll('.mc-app-main table.lab-table, .mc-app-main table.mc-table').forEach(function (table) {
    const heads = Array.from(table.querySelectorAll('thead th')).map(function (th) { return th.textContent.trim(); });
    if (!heads.length) return;
    table.querySelectorAll('tbody tr').forEach(function (tr) {
      Array.from(tr.children).forEach(function (td, i) { if (!td.hasAttribute('data-label')) td.setAttribute('data-label', heads[i] || ''); });
    });
    heads.forEach(function (h, i) {
      if (/^actions?$/i.test(h)) table.querySelectorAll('tr > :nth-child(' + (i + 1) + '):not([colspan])').forEach(function (c) { c.classList.add('is-actions'); });
    });
    table.classList.add('is-stacked');
  });

  // Status codes such as IN_PROGRESS read better as ordinary words
  document.querySelectorAll('.lab-status, .mc-badge').forEach(function (el) {
    el.childNodes.forEach(function (n) {
      if (n.nodeType !== 3) return;
      const t = n.textContent.trim();
      if (t.length > 3 && /^[A-Z][A-Z_ ]+$/.test(t)) n.textContent = ' ' + t.charAt(0) + t.slice(1).toLowerCase().replace(/_/g, ' ');
    });
  });

  // Stop double submissions of saved forms
  document.addEventListener('submit', function (e) {
    if (e.defaultPrevented || (e.target.method || '').toLowerCase() !== 'post') return;
    const b = e.submitter;
    if (b) setTimeout(function () { b.setAttribute('aria-busy', 'true'); setTimeout(function () { b.removeAttribute('aria-busy'); }, 8000); }, 0);
  });

  // Scroll reveal — calm entrance for public sections
  const nodes = document.querySelectorAll('.mc-reveal');
  if (!nodes.length || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    nodes.forEach(function (el) { el.classList.add('is-in'); });
  } else if ('IntersectionObserver' in window) {
    const io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-in');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -10% 0px' });
    nodes.forEach(function (el) { io.observe(el); });
    // Above-fold / already visible: show immediately
    requestAnimationFrame(function () {
      nodes.forEach(function (el) {
        const rect = el.getBoundingClientRect();
        if (rect.top < window.innerHeight * 0.92) el.classList.add('is-in');
      });
    });
  } else {
    nodes.forEach(function (el) { el.classList.add('is-in'); });
  }

  // Nav solidifies slightly after scroll
  const nav = document.getElementById('mc-nav');
  if (nav) {
    const onScroll = function () {
      nav.classList.toggle('is-scrolled', window.scrollY > 12);
    };
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
  }
})();

/* Long lists: <tbody|div data-show-first="12" data-show-word="doctors"> shows the first items and
   a button for more. Without JavaScript the whole list is shown. */
(function () {
  document.querySelectorAll('[data-show-first]').forEach(function (list) {
    const step = parseInt(list.dataset.showFirst, 10) || 12;
    const items = Array.from(list.children);
    if (items.length <= step + 2) return;
    let shown = step;
    const wrap = document.createElement('div');
    wrap.className = 'mc-show-more';
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mc-btn mc-btn-secondary mc-btn-sm';
    wrap.appendChild(btn);
    const draw = function () {
      items.forEach(function (el, i) { el.hidden = i >= shown; });
      const left = items.length - shown;
      wrap.hidden = left <= 0;
      btn.textContent = 'Show ' + Math.min(left, step * 2) + ' more ' + (list.dataset.showWord || '') + ' (' + left + ' left)';
    };
    btn.addEventListener('click', function () {
      const next = items[shown];
      shown += step * 2;
      draw();
      if (next) { next.tabIndex = -1; next.focus({ preventScroll: true }); }
    });
    const host = list.tagName === 'TBODY' ? list.closest('table') : list;
    host.insertAdjacentElement('afterend', wrap);
    draw();
  });
})();
