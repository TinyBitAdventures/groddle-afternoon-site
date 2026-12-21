/**
 * The Explainer's Next Release / "What's New" preview (/explainer/release, src/AdminExplainerPage.php).
 * Reads live release readiness directly from research/reports/ledger.sqlite + play/whats-new.json
 * via GET /wp-json/groddle/v1/admin/explainer/release (src/AdminRelease.php).
 */

const BUCKET_META = {
  features: { label: 'New & Improved', desc: 'UI updates, new features, and player ideas' },
  fixes: { label: 'Bug Fixes & Polish', desc: 'Bug fixes, parity repairs, and performance updates' },
};

const STATE_LABEL = {
  verified: 'Verified',
  fixed: 'Needs verify',
  fixing: 'In progress',
  reproduced: 'Reproduced',
};

const OWNER_LABEL = {
  neon: 'Neon',
  claude: 'Claude',
  austin: 'Austin',
  unassigned: 'Unassigned',
};

function init(shell) {
  const els = {
    search: shell.querySelector('[data-rel-search]'),
    status: shell.querySelector('[data-rel-status]'),
    bucket: shell.querySelector('[data-rel-bucket]'),
    owner: shell.querySelector('[data-rel-owner]'),
    players: shell.querySelector('[data-rel-players]'),
    content: shell.querySelector('[data-rel-content]'),
    railOpen: shell.querySelector('[data-exp-rail-open]'),
    railClose: shell.querySelector('[data-exp-rail-close]'),
    saveMobile: shell.querySelector('[data-exp-save-mobile]'),
    badge: shell.querySelector('[data-release-badge]'),
  };

  let nonce = '';
  async function freshNonce() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = r.ok ? (await r.text()).trim() : '';
    nonce = /^[0-9a-f]{10}$/.test(t) ? t : '';
    return nonce;
  }

  async function fetchSnapshot(retried = false) {
    if (!nonce) await freshNonce();
    const res = await fetch('/wp-json/groddle/v1/admin/explainer/release', {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce },
    });
    const data = await res.json().catch(() => null);
    if (res.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      await freshNonce();
      return fetchSnapshot(true);
    }
    if (!res.ok) throw new Error(data?.message || `Request failed (${res.status})`);
    return data;
  }

  const state = {
    data: null,
    status: 'ready',
    bucket: '',
    owner: '',
    player: '',
    q: '',
    previewOpen: true,
    recentOpen: false,
  };

  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  };

  const fmtTime = (iso) => {
    const d = iso ? new Date(iso) : null;
    return d && !Number.isNaN(d.getTime())
      ? d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
      : '';
  };

  function setPill(kind, text) {
    for (const pill of [shell.querySelector('[data-exp-save-pill]'), els.saveMobile].filter(Boolean)) {
      pill.textContent = text;
      pill.classList.remove('is-saving', 'is-saved', 'is-error');
      if (kind) pill.classList.add(`is-${kind}`);
    }
  }

  function matchesStatus(item, status) {
    if (status === 'ready') return item.ready;
    if (status === 'verified') return item.state === 'verified';
    if (status === 'fixed') return item.state === 'fixed';
    if (status === 'in_progress') return !item.ready;
    return true;
  }

  function filteredItems() {
    const items = state.data?.items || [];
    const q = state.q.trim().toLowerCase();
    return items.filter((it) => {
      if (!matchesStatus(it, state.status)) return false;
      if (state.bucket && it.bucket !== state.bucket) return false;
      if (state.owner && it.owner !== state.owner) return false;
      if (state.player && !(it.players || []).includes(state.player)) return false;
      if (!q) return true;
      const hay = [
        it.id,
        it.title,
        it.summary,
        it.owner,
        it.track,
        ...(it.players || []),
        ...(it.commits || []),
      ].join(' ').toLowerCase();
      return hay.includes(q);
    });
  }

  function readyItems() {
    return (state.data?.items || []).filter((it) => it.ready);
  }

  function buildMarkdownDraft() {
    const d = state.data;
    const ready = readyItems();
    const features = ready.filter((it) => it.bucket === 'features');
    const fixes = ready.filter((it) => it.bucket === 'fixes');
    const lines = [];
    const ver = d?.version?.next || 'Next Release';
    lines.push(`# What's New in ${ver} (${ready.length} items ready)`);
    lines.push('');
    if (features.length) {
      lines.push(`## New & Improved (${features.length})`);
      for (const it of features) lines.push(`- ${it.summary} (${it.id})`);
      lines.push('');
    }
    if (fixes.length) {
      lines.push(`## Bug Fixes & Polish (${fixes.length})`);
      for (const it of fixes) lines.push(`- ${it.summary} (${it.id})`);
      lines.push('');
    }
    return lines.join('\n').trim() + '\n';
  }

  function renderFacetList(listEl, rows, active, onPick) {
    listEl.replaceChildren();
    for (const row of rows) {
      const li = document.createElement('li');
      const btn = el('button', `exp-facet${active === row.key ? ' is-active' : ''}`);
      btn.type = 'button';
      btn.append(el('span', 'exp-facet-name', row.label), el('span', 'exp-facet-n', String(row.count)));
      btn.addEventListener('click', () => {
        onPick(row.key);
        shell.classList.remove('is-rail-open');
      });
      li.append(btn);
      listEl.append(li);
    }
  }

  function renderRail() {
    const d = state.data;
    if (!d) return;
    const c = d.counts || {};
    if (els.badge) els.badge.textContent = String(c.readyTotal ?? 0);

    renderFacetList(
      els.status,
      [
        { key: 'ready', label: 'Ready to ship', count: c.readyTotal || 0 },
        { key: 'verified', label: 'Verified', count: c.verified || 0 },
        { key: 'fixed', label: 'Needs verify', count: c.fixed || 0 },
        { key: 'in_progress', label: 'In progress', count: c.inProgress || 0 },
      ],
      state.status,
      (k) => { state.status = k; renderAll(); }
    );

    renderFacetList(
      els.bucket,
      [
        { key: '', label: 'All sections', count: c.readyTotal || 0 },
        { key: 'features', label: 'New & Improved', count: c.byBucket?.features || 0 },
        { key: 'fixes', label: 'Bug Fixes & Polish', count: c.byBucket?.fixes || 0 },
      ],
      state.bucket,
      (k) => { state.bucket = k; renderAll(); }
    );

    renderFacetList(
      els.owner,
      [
        { key: '', label: 'All agents', count: c.readyTotal || 0 },
        { key: 'neon', label: 'Neon', count: c.byOwner?.neon || 0 },
        { key: 'claude', label: 'Claude', count: c.byOwner?.claude || 0 },
      ],
      state.owner,
      (k) => { state.owner = k; renderAll(); }
    );

    els.players.replaceChildren();
    const players = d.players || [];
    if (!players.length) {
      els.players.append(el('span', 'exp-rel-player-empty', 'None queued yet.'));
    } else {
      for (const p of players) {
        const btn = el('button', `exp-rel-player-chip${state.player === p.name ? ' is-active' : ''}`);
        btn.type = 'button';
        btn.append(document.createTextNode(p.name), el('span', 'exp-rel-player-n', String(p.count)));
        btn.addEventListener('click', () => {
          state.player = state.player === p.name ? '' : p.name;
          shell.classList.remove('is-rail-open');
          renderAll();
        });
        els.players.append(btn);
      }
    }
  }

  function renderWhatsNewPreview(d) {
    const ready = readyItems();
    const features = ready.filter((it) => it.bucket === 'features');
    const fixes = ready.filter((it) => it.bucket === 'fixes');

    const card = el('section', 'exp-rel-whatsnew');
    const head = el('div', 'exp-rel-whatsnew-head');
    const left = el('div');
    left.append(
      el('h3', 'exp-rel-whatsnew-title', `What's New preview for ${d.version?.next || 'Next release'}`),
      el('p', 'exp-rel-whatsnew-sub', ready.length
        ? `${ready.length} ready change${ready.length === 1 ? '' : 's'} (${features.length} new & improved, ${fixes.length} bug fixes). The in-game loading card distills these into up to 5 short highlight lines.`
        : 'Nothing verified or fixed in the queue yet. Completed items from Neon and Claude show up here automatically.')
    );
    const right = el('div', 'exp-rel-whatsnew-actions');
    const toggleBtn = el('button', 'exp-btn exp-btn-subtle', state.previewOpen ? 'Hide preview' : 'Show preview');
    toggleBtn.type = 'button';
    toggleBtn.addEventListener('click', () => {
      state.previewOpen = !state.previewOpen;
      renderPane();
    });
    const copyBtn = el('button', 'exp-btn', 'Copy draft');
    copyBtn.type = 'button';
    copyBtn.disabled = !ready.length;
    copyBtn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(buildMarkdownDraft());
        const prev = copyBtn.textContent;
        copyBtn.textContent = 'Copied!';
        setTimeout(() => { copyBtn.textContent = prev; }, 1600);
      } catch {
        setPill('error', 'Clipboard blocked');
      }
    });
    right.append(copyBtn, toggleBtn);
    head.append(left, right);
    card.append(head);

    if (!state.previewOpen || !ready.length) return card;

    const body = el('div', 'exp-rel-whatsnew-body');
    const groups = [
      { key: 'features', items: features },
      { key: 'fixes', items: fixes },
    ].filter((g) => g.items.length > 0);

    for (const g of groups) {
      const sec = el('div', 'exp-rel-wn-group');
      const secTitle = el('h4', 'exp-rel-wn-heading');
      secTitle.append(
        document.createTextNode(BUCKET_META[g.key].label),
        el('span', 'exp-rel-wn-count', String(g.items.length))
      );
      sec.append(secTitle);
      const ul = el('ul', 'exp-rel-wn-list');
      for (const it of g.items) {
        const li = el('li', 'exp-rel-wn-item');
        const text = el('span', 'exp-rel-wn-text', it.summary || it.title);
        const tag = it.url
          ? Object.assign(el('a', 'exp-rel-wn-ref', it.id), { href: it.url })
          : el('span', 'exp-rel-wn-ref', it.id);
        const agent = el('span', `exp-rel-owner is-${it.owner}`, OWNER_LABEL[it.owner] || it.owner);
        const meta = el('span', 'exp-rel-wn-meta');
        meta.append(tag, agent);
        if (it.state !== 'verified') meta.append(el('span', 'exp-rel-unverified', 'needs verify'));
        li.append(text, meta);
        ul.append(li);
      }
      sec.append(ul);
      body.append(sec);
    }

    card.append(body);
    return card;
  }

  function renderItemCard(it) {
    const card = el('article', `exp-card exp-rel-card is-state-${it.state}`);
    const head = el('div', 'exp-card-head');
    const left = el('div', 'exp-card-head-left');

    const idChip = it.url
      ? Object.assign(el('a', 'exp-num exp-idea-num', it.id), { href: it.url, title: `Open ${it.id} in Console` })
      : el('span', 'exp-num exp-idea-num', it.id);
    left.append(idChip);

    const titleWrap = el('div', 'exp-card-title-wrap');
    const title = el('h3', 'exp-card-title', it.kind === 'work' ? it.title : it.title);
    const chips = el('div', 'exp-chips');
    chips.append(
      el('span', `exp-chip exp-rel-state is-${it.state}`, STATE_LABEL[it.state] || it.state),
      el('span', `exp-chip exp-rel-owner is-${it.owner}`, OWNER_LABEL[it.owner] || it.owner),
      el('span', 'exp-chip', BUCKET_META[it.bucket]?.label || it.track)
    );
    if (it.root) chips.append(el('span', 'exp-chip', it.root));
    for (const p of it.players || []) {
      const pChip = el('button', 'exp-chip exp-rel-player-inline', p);
      pChip.type = 'button';
      pChip.title = `Filter by ${p}`;
      pChip.addEventListener('click', () => {
        state.player = state.player === p ? '' : p;
        renderAll();
      });
      chips.append(pChip);
    }
    titleWrap.append(title, chips);
    left.append(titleWrap);
    head.append(left);
    card.append(head);

    if (it.summary) {
      const sumBox = el('div', 'exp-rel-summary-box');
      sumBox.append(el('span', 'exp-rel-summary-kicker', "What's New wording"), el('p', 'exp-rel-summary-text', it.summary));
      card.append(sumBox);
    }

    const foot = el('div', 'exp-card-foot');
    const metaParts = [];
    if (it.commits?.length) metaParts.push(it.commits.join(', '));
    if (it.verifiedNote) metaParts.push(`Verified: ${it.verifiedNote}`);
    else if (it.source) metaParts.push(`Source: ${it.source}`);
    foot.append(
      el('span', 'exp-rel-meta-line', metaParts.join(' · ') || 'No commit recorded yet'),
      el('span', 'exp-rel-time', fmtTime(it.updatedAt))
    );
    card.append(foot);
    return card;
  }

  function renderRecentSection(d) {
    const recent = d.version?.recent || [];
    if (!recent.length) return null;
    const sec = el('section', 'exp-rel-recent');
    const head = el('div', 'exp-rel-recent-head');
    head.append(el('h3', 'exp-rel-section-title', 'Recent shipped releases (for size comparison)'));
    const btn = el('button', 'exp-btn exp-btn-subtle', state.recentOpen ? 'Collapse' : `Show last ${recent.length}`);
    btn.type = 'button';
    btn.addEventListener('click', () => {
      state.recentOpen = !state.recentOpen;
      renderPane();
    });
    head.append(btn);
    sec.append(head);

    if (!state.recentOpen) {
      const strip = el('div', 'exp-rel-recent-strip');
      for (const r of recent.slice(0, 4)) {
        const pill = el('span', 'exp-chip');
        pill.textContent = `${r.version}${r.itemCount != null ? ` · ${r.itemCount} items` : ''} (${r.date})`;
        strip.append(pill);
      }
      sec.append(strip);
      return sec;
    }

    const grid = el('div', 'exp-rel-recent-grid');
    for (const r of recent) {
      const box = el('article', 'exp-rel-recent-card');
      const top = el('div', 'exp-rel-recent-top');
      top.append(
        el('strong', '', r.version),
        el('span', 'exp-rel-recent-meta', `${r.date}${r.itemCount != null ? ` · ${r.itemCount} items shipped` : ''}`)
      );
      const ul = el('ul', 'exp-rel-recent-lines');
      for (const line of r.lines || []) ul.append(el('li', '', line));
      box.append(top, ul);
      grid.append(box);
    }
    sec.append(grid);
    return sec;
  }

  function renderPane() {
    const d = state.data;
    els.content.replaceChildren();
    if (!d) {
      els.content.append(el('div', 'exp-loading', 'Loading next release preview...'));
      return;
    }
    if (!d.available) {
      els.content.append(el('div', 'exp-empty-state', 'Local report ledger (research/reports/ledger.sqlite) is not available on this host.'));
      return;
    }

    const c = d.counts || {};
    const v = d.version || {};
    const lastCount = v.recent?.[0]?.itemCount ?? null;

    const sticky = el('header', 'exp-round-head');
    const innerHead = el('div', 'exp-round-head-inner');
    const top = el('div', 'exp-round-head-top');
    const titleCol = el('div');
    titleCol.append(
      el('h2', 'exp-round-title', `Next Release · ${v.next || 'Upcoming'}`),
      el('p', 'exp-round-summary', v.latest
        ? `Running total since ${v.latest} (${v.latestDate || 'recent'}${lastCount != null ? `, which shipped ${lastCount} items` : ''}). Auto-updates live from the report ledger.`
        : 'Running total of verified and fixed items queued for the next release.')
    );

    const controls = el('div', 'exp-round-controls');
    const pill = el('span', 'exp-save-pill is-saved', c.fixed > 0 ? `${c.verified}/${c.readyTotal} verified` : `All ${c.readyTotal} verified`);
    pill.dataset.expSavePill = '';
    const refreshBtn = el('button', 'exp-btn', 'Refresh');
    refreshBtn.type = 'button';
    refreshBtn.addEventListener('click', () => load());
    controls.append(pill, refreshBtn);
    top.append(titleCol, controls);

    const kpis = el('div', 'exp-rel-kpis');
    const kpi = (num, label, sub, tone = '') => {
      const box = el('div', `exp-rel-kpi${tone ? ` is-${tone}` : ''}`);
      box.append(el('strong', 'exp-rel-kpi-num', String(num)), el('span', 'exp-rel-kpi-label', label));
      if (sub) box.append(el('small', 'exp-rel-kpi-sub', sub));
      return box;
    };
    kpis.append(
      kpi(c.readyTotal || 0, 'Ready to release', `${c.readyReports || 0} reports · ${c.readyWork || 0} chat/work`, c.readyTotal >= 15 ? 'good' : ''),
      kpi(`${c.verified || 0}/${c.readyTotal || 0}`, 'Verified', c.fixed > 0 ? `${c.fixed} still needs verify` : '100% verified', c.fixed > 0 ? 'warn' : 'good'),
      kpi(`${c.byBucket?.features || 0} / ${c.byBucket?.fixes || 0}`, 'Features / Fixes', `${c.byOwner?.claude || 0} Claude · ${c.byOwner?.neon || 0} Neon`),
      kpi(c.playersCount || 0, 'Players to notify', c.openTraced ? `${c.openTraced} open reports waiting` : 'Zero backlog')
    );

    innerHead.append(top, kpis);
    sticky.append(innerHead);
    els.content.append(sticky);

    const inner = el('div', 'exp-inner exp-rel-body');
    inner.append(renderWhatsNewPreview(d));

    const recentSec = renderRecentSection(d);
    if (recentSec) inner.append(recentSec);

    const listHead = el('div', 'exp-rel-list-head');
    const visible = filteredItems();
    const activeFilters = [];
    if (state.status !== 'ready') activeFilters.push(STATE_LABEL[state.status] || state.status);
    if (state.bucket) activeFilters.push(BUCKET_META[state.bucket]?.label || state.bucket);
    if (state.owner) activeFilters.push(OWNER_LABEL[state.owner] || state.owner);
    if (state.player) activeFilters.push(`player: ${state.player}`);
    if (state.q.trim()) activeFilters.push(`"${state.q.trim()}"`);

    listHead.append(
      el('h3', 'exp-rel-section-title', `Queued items (${visible.length})`),
      activeFilters.length
        ? (() => {
            const btn = el('button', 'exp-btn exp-btn-subtle', `Clear filters (${activeFilters.join(' · ')})`);
            btn.type = 'button';
            btn.addEventListener('click', () => {
              state.status = 'ready';
              state.bucket = '';
              state.owner = '';
              state.player = '';
              state.q = '';
              els.search.value = '';
              renderAll();
            });
            return btn;
          })()
        : el('span', 'exp-rel-hint', 'Click any ticket number to open it in Console.')
    );
    inner.append(listHead);

    if (!visible.length) {
      inner.append(el('div', 'exp-empty-state', 'No items match the current filters.'));
    } else {
      const stack = el('div', 'exp-rel-stack');
      for (const it of visible) stack.append(renderItemCard(it));
      inner.append(stack);
    }

    els.content.append(inner);
  }

  function renderAll() {
    renderRail();
    renderPane();
  }

  async function load() {
    setPill('saving', 'Refreshing...');
    try {
      state.data = await fetchSnapshot();
      renderAll();
      const c = state.data?.counts || {};
      setPill('saved', c.fixed > 0 ? `${c.verified}/${c.readyTotal} verified` : `All ${c.readyTotal} verified`);
    } catch (err) {
      setPill('error', 'Load error');
      els.content.replaceChildren(el('div', 'exp-empty-state', err?.message || 'Could not load release preview.'));
    }
  }

  els.search?.addEventListener('input', () => {
    state.q = els.search.value || '';
    renderPane();
  });
  els.railOpen?.addEventListener('click', () => shell.classList.add('is-rail-open'));
  els.railClose?.addEventListener('click', () => shell.classList.remove('is-rail-open'));

  load();
}

const shell = document.querySelector('[data-release]');
if (shell) init(shell);
