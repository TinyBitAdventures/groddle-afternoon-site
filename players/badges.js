/**
 * Earned-badges search and category filter on /players/<name>/achievements/ (#1299, I478;
 * src/PlayerPages.php badgesSection). The page works without this script (GET ?q=&cat=);
 * with it, typing or picking a category filters the rendered list in place and keeps the URL
 * in sync via history.replaceState.
 */
(() => {
  const form = document.querySelector('[data-profile-badges-tools]');
  const list = document.querySelector('[data-profile-badges-list]');
  if (!form || !list) return;
  document.documentElement.classList.add('profile-badges-js');

  const searchInput = form.querySelector('input[name="q"]');
  const catSelect = form.querySelector('select[name="cat"]');
  const statusEl = document.querySelector('[data-profile-badges-status]');
  const emptyEl = document.querySelector('[data-profile-badges-empty]');
  const resetLink = document.querySelector('[data-profile-badges-reset]');
  const items = [...list.querySelectorAll('li[data-badge-cat]')];
  const total = items.length;

  const fold = (s) => String(s || '')
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();

  const indexed = items.map((el) => ({
    el,
    cat: (el.dataset.badgeCat || '').toLowerCase(),
    text: fold(el.dataset.badgeSearch || el.textContent || ''),
  }));

  function syncUrl(q, cat) {
    if (!window.history?.replaceState) return;
    const params = new URLSearchParams();
    if (q) params.set('q', q);
    if (cat) params.set('cat', cat);
    const qs = params.toString();
    const next = location.pathname + (qs ? `?${qs}` : '') + location.hash;
    if (next !== location.pathname + location.search + location.hash) {
      history.replaceState(history.state, '', next);
    }
  }

  function apply({ updateUrl = true } = {}) {
    const rawQuery = (searchInput?.value || '').trim();
    const cat = (catSelect?.value || '').trim().toLowerCase();
    const tokens = rawQuery ? fold(rawQuery).split(/\s+/).filter(Boolean) : [];
    const active = Boolean(rawQuery || cat);
    let shown = 0;

    for (const row of indexed) {
      let ok = !cat || row.cat === cat;
      if (ok && tokens.length) {
        for (const tok of tokens) {
          if (!row.text.includes(tok)) {
            ok = false;
            break;
          }
        }
      }
      row.el.hidden = !ok;
      if (ok) shown += 1;
    }

    if (statusEl) {
      statusEl.hidden = !active;
      statusEl.textContent = active
        ? `Showing ${shown.toLocaleString()} of ${total.toLocaleString()} ${total === 1 ? 'badge' : 'badges'}`
        : '';
    }
    if (emptyEl) emptyEl.hidden = shown > 0;
    if (updateUrl) syncUrl(rawQuery, cat);
  }

  searchInput?.addEventListener('input', () => apply());
  catSelect?.addEventListener('change', () => apply());
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    apply();
  });
  resetLink?.addEventListener('click', (e) => {
    e.preventDefault();
    if (searchInput) searchInput.value = '';
    if (catSelect) catSelect.value = '';
    apply();
    searchInput?.focus();
  });

  // Sync initial DOM state (e.g. bfcache restore with filled inputs).
  if ((searchInput?.value || '').trim() || (catSelect?.value || '').trim()) {
    apply({ updateUrl: false });
  }
})();
