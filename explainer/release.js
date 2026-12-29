/**
 * The Explainer's Next Release / "What's New" preview (/explainer/release, src/AdminExplainerPage.php).
 * The preview runs the game's own What's new window and loading card (js/ui/whats-new-window.js,
 * js/whats-new.js) in frames, fed the draft lines from research/release/whats-new-next.json, so it
 * shows exactly what ships. The full list of queued items is folded away under it.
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

/** Answers that make a line ship as text (spike tools/release/whats-new.mjs writtenHighlights). */
const SENT_BACK = ['again', 'text'];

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
    listOpen: false,
    rules: null,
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
      (k) => { state.status = k; state.listOpen = true; renderAll(); }
    );

    renderFacetList(
      els.bucket,
      [
        { key: '', label: 'All sections', count: c.readyTotal || 0 },
        { key: 'features', label: 'New & Improved', count: c.byBucket?.features || 0 },
        { key: 'fixes', label: 'Bug Fixes & Polish', count: c.byBucket?.fixes || 0 },
      ],
      state.bucket,
      (k) => { state.bucket = k; state.listOpen = true; renderAll(); }
    );

    renderFacetList(
      els.owner,
      [
        { key: '', label: 'All agents', count: c.readyTotal || 0 },
        { key: 'neon', label: 'Neon', count: c.byOwner?.neon || 0 },
        { key: 'claude', label: 'Claude', count: c.byOwner?.claude || 0 },
      ],
      state.owner,
      (k) => { state.owner = k; state.listOpen = true; renderAll(); }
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
          state.listOpen = true;
          shell.classList.remove('is-rail-open');
          renderAll();
        });
        els.players.append(btn);
      }
    }
  }

  /** The draft as the game's whats-new.json: the next release first, then the shipped ones. */
  function gameData(d) {
    const now = new Date();
    const date = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    const shipped = (d.version?.recent || []).map((r) => ({ version: r.version, date: r.date, lines: r.lines }));
    return {
      format: 'groddle-whats-new/1',
      releases: [{ version: d.version.next, date, lines: d.draft.lines.map((l) => l.text) }, ...shipped],
    };
  }

  /** The draft's picture highlights and full list, as the game's highlights.json and changes.json keep them (I967). */
  function gameLists(d) {
    const { version, date } = gameData(d).releases[0];
    const pictures = d.draft.lines.flatMap((l, i) => (l.pic && !SENT_BACK.includes(l.pic.pick) ? [{ size: 1, ...l.pic, version, covers: [i] }] : []));
    return { pictures, changes: d.draft.changes?.length ? [{ version, date, changes: d.draft.changes }] : [] };
  }

  /** On the game modules this page imports: a new address each load, so the preview runs the code as it is now. */
  const fresh = `?at=${Date.now()}`;

  /** The loading card as the play page has it now, without the shipped release's lines: { look, card }, or null. */
  async function loadingCard() {
    const res = await fetch(`/play/index.html${fresh}`, { cache: 'no-store' });
    const page = new DOMParser().parseFromString(res.ok ? await res.text() : '', 'text/html');
    const loader = page.getElementById('boot-loader');
    if (!loader) return null;
    loader.querySelectorAll('.boot-loader-news, #boot-news').forEach((n) => n.remove());
    return { look: page.getElementById('boot-look')?.outerHTML || '', card: loader.outerHTML };
  }

  /** A frame running the game's own code on the draft. `kind` is 'window', or 'phone' or 'desktop' for the loading card. */
  function gameFrame(kind, d) {
    const frame = el('iframe', `exp-rel-frame is-${kind}`);
    frame.title = kind === 'window' ? "The What's new window, as in the game" : `The loading card, as in the game on a ${kind === 'phone' ? 'phone' : 'computer'}`;
    const json = JSON.stringify({ data: gameData(d), lists: gameLists(d), seen: d.version.latest }).replace(/</g, '\\u003c');
    const setup = `
      const { data, lists, seen } = JSON.parse(document.getElementById('draft').textContent);
      const reply = (body) => ({ ok: true, status: 200, json: async () => body });
      const fakeFetch = async (url) => {
        const file = String(url).split('/').pop();
        if (file === 'whats-new.json') return reply(data);
        const shipped = await (await fetch('/play/' + file)).json();
        if (file === 'highlights.json') return reply({ ...shipped, highlights: [...lists.pictures, ...shipped.highlights] });
        return reply({ ...shipped, releases: [...(file === 'changes.json' ? lists.changes : [data.releases[0]]), ...shipped.releases] });
      };`;
    const run = kind === 'window'
      ? `import { createWhatsNewWindow } from '/js/ui/whats-new-window.js${fresh}';
         ${setup}
         // As a player who last read about the release before this one sees it.
         const since = async () => ({ version: seen, at: Date.now() - 24 * 60 * 60 * 1000 });
         const notes = createWhatsNewWindow(document, { fetch: fakeFetch, since });
         await notes.open();
         document.activeElement?.blur?.();
         // Got it and the X close it as in the game; here it comes back so the preview never goes empty.
         document.addEventListener('click', () => setTimeout(() => { if (!notes.isOpen()) notes.open(); }, 500));`
      : `import { startWhatsNew } from '/js/whats-new.js${fresh}';
         import { mountBootScene, showGrownTree } from '/js/boot-scene.js${fresh}';
         mountBootScene(document);
         showGrownTree(document);
         ${setup}
         const store = { getItem: () => JSON.stringify({ version: seen, at: Date.now() }), setItem() {} };
         await startWhatsNew(document, { fetch: fakeFetch, storage: store });`;
    const { look = '', card = '' } = (kind !== 'window' && state.card) || {};
    frame.srcdoc = `<!doctype html><html lang="en" data-ui="modern"><head><meta charset="utf-8"><base href="${location.origin}/">${look}
      <link rel="stylesheet" href="/style.css">
      <style>html,body{margin:0;height:100%;overflow:hidden;background:#cfe0b4}</style></head>
      <body class="${kind === 'window' ? '' : 'is-booting'}">${card}
      <script type="application/json" id="draft">${json}</script><script type="module">${run}</script></body></html>`;
    if (kind !== 'desktop') return frame;
    // A computer's window, drawn at its real size and shrunk to fit.
    const box = el('div', 'exp-rel-desktop');
    box.append(frame);
    new ResizeObserver(() => { frame.style.transform = `scale(${box.clientWidth / 1280})`; }).observe(box);
    return box;
  }

  /** Austin's answer to a picture, saved beside the draft; the previews are drawn again with it. */
  async function savePick(id, pick, note = '') {
    setPill('saving', 'Saving...');
    try {
      if (!nonce) await freshNonce();
      const send = () => fetch('/wp-json/groddle/v1/admin/explainer/release/picture', {
        method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, body: JSON.stringify({ id, pick, note }),
      });
      let res = await send();
      if (res.status === 403) { await freshNonce(); res = await send(); }
      const data = await res.json().catch(() => null);
      if (!res.ok) throw new Error(data?.message || `Not saved (${res.status})`);
      state.data.draft = data.draft;
      els.preview = null;
      const top = els.content.scrollTop;
      renderPane();
      els.content.scrollTop = top;
      setPill('saved', 'Saved');
    } catch (err) {
      setPill('error', err?.message || 'Not saved');
    }
  }

  /** Each highlight line with its picture: keep it, ask for another, or leave the line as text (Austin 2026-12-29). */
  function renderPictures(d) {
    const box = el('section', 'exp-rel-pics');
    const have = d.draft.lines.filter((l) => l.pic).length;
    const waiting = d.draft.lines.filter((l) => l.pic && !l.pic.pick).length;
    box.append(
      el('h3', 'exp-rel-section-title', 'Pictures'),
      el('p', 'exp-rel-hint', `${have} of ${d.draft.lines.length} lines have one${waiting ? `, ${waiting} for you to look at` : ''}. A line without a picture shows as text, which is fine too.`)
    );
    const list = el('div', 'exp-rel-pic-list');
    for (const line of d.draft.lines) {
      const { pic } = line;
      const card = el('article', `exp-rel-pic${pic ? '' : ' is-text'}${SENT_BACK.includes(pic?.pick) ? ' is-back' : ''}`);
      if (pic) {
        const img = el('img');
        img.src = `/play/whats-new/${encodeURIComponent(pic.file)}?at=${pic.sum || Date.now()}`;
        img.alt = pic.alt || '';
        img.width = 1080;
        img.height = 720;
        card.append(img);
      }
      const words = el('div', 'exp-rel-pic-words');
      words.append(el('strong', '', pic?.name || 'Text only'), el('p', '', line.text));
      if (!pic && line.shot) words.append(el('p', 'exp-rel-hint', /^better as text/i.test(line.shot) ? line.shot : `Picture idea: ${line.shot}`));
      if (pic) {
        const row = el('div', 'exp-rel-pic-picks');
        const ask = el('form', 'exp-rel-pic-ask');
        const note = el('input', 'exp-search');
        note.type = 'text';
        note.maxLength = 500;
        note.placeholder = 'What should it show instead?';
        note.setAttribute('aria-label', 'What should it show instead?');
        note.value = pic.note || '';
        const send = el('button', 'exp-btn exp-btn-primary', 'Save');
        send.type = 'submit';
        ask.append(note, send);
        ask.hidden = pic.pick !== 'again';
        ask.addEventListener('submit', (e) => { e.preventDefault(); savePick(pic.id, 'again', note.value); });
        for (const [key, label] of [['keep', 'Keep it'], ['again', 'Take another'], ['text', 'Leave as text']]) {
          const on = pic.pick === key;
          const btn = el('button', `exp-btn${on ? ' exp-btn-primary' : ''}`, label);
          btn.type = 'button';
          btn.setAttribute('aria-pressed', String(on));
          btn.addEventListener('click', () => {
            if (key === 'again' && !on) { ask.hidden = false; note.focus(); return; }
            savePick(pic.id, on ? '' : key);
          });
          row.append(btn);
        }
        words.append(row, ask);
      }
      card.append(words);
      list.append(card);
    }
    box.append(list);
    return box;
  }

  /** Ready items the draft says nothing about yet: neither in a line nor left out on purpose. */
  function unplacedItems(d) {
    const placed = new Set([...(d.draft?.leftOut || []), ...(d.draft?.lines || []).flatMap((l) => l.covers)]);
    return readyItems().filter((it) => !placed.has(it.id));
  }

  function itemLine(it) {
    const li = el('li');
    li.append(
      it.url ? Object.assign(el('a', 'exp-rel-wn-ref', it.id), { href: it.url }) : el('span', 'exp-rel-wn-ref', it.id),
      document.createTextNode(` ${it.summary || it.title}`)
    );
    return li;
  }

  function renderWhatsNewPreview(d) {
    const sec = el('section', 'exp-rel-game');
    const next = d.version?.next || 'the next release';
    if (!d.draft?.lines.length) {
      const n = readyItems().length;
      sec.append(el('div', 'exp-empty-state', `No What's New lines are written for ${next} yet${n ? ` (${n} item${n === 1 ? ' is' : 's are'} ready)` : ''}. Ask Claude or Neon to draft them.`));
      return sec;
    }

    const shots = el('div', 'exp-rel-shots');
    for (const [kind, title, sub] of [
      ['window', "What's New window", 'Opened from the welcome card, the Menu or See all notes, as somebody who played yesterday.'],
      ...(state.card ? [
        ['phone', 'Loading screen, phone', 'The first three lines, while the game loads.'],
        ['desktop', 'Loading screen, computer', 'The same, in a wide window. Day or night follows your Light or Dark choice.'],
      ] : []),
    ]) {
      const fig = el('figure', `exp-rel-shot is-${kind}`);
      const cap = el('figcaption');
      cap.append(el('strong', '', title), el('span', '', sub));
      fig.append(cap, gameFrame(kind, d));
      shots.append(fig);
    }
    sec.append(renderPictures(d), shots);

    // The game's own rules for the lines (length, count, dashes, ticket numbers).
    const problems = state.rules ? state.rules(gameData(d)).filter((p) => p.startsWith(next)) : [];
    const fresh = unplacedItems(d);
    const status = el('div', `exp-rel-draft-status${problems.length || fresh.length ? ' is-warn' : ''}`);
    if (!problems.length && !fresh.length) {
      status.append(el('strong', '', `Up to date with all ${readyItems().length} ready items.`));
    }
    if (fresh.length) {
      status.append(el('strong', '', `${fresh.length} ready item${fresh.length === 1 ? " isn't" : "s aren't"} considered in these lines yet:`));
      const ul = el('ul');
      for (const it of fresh) ul.append(itemLine(it));
      status.append(ul);
    }
    if (problems.length) {
      status.append(el('strong', '', "The game's checks would refuse these lines:"));
      const ul = el('ul');
      for (const p of problems) ul.append(el('li', '', p.slice(next.length + 2)));
      status.append(ul);
    }
    if (!d.draft.changes?.length) {
      status.classList.add('is-warn');
      status.append(el('strong', '', 'The full list for Every day and Versions is empty. A release would draft it from the commits.'));
    }
    sec.append(status);
    return sec;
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
    els.preview ??= renderWhatsNewPreview(d);
    inner.append(els.preview);

    const full = el('details', 'exp-rel-full');
    full.open = state.listOpen;
    full.addEventListener('toggle', () => { state.listOpen = full.open; });
    const fullBody = el('div', 'exp-rel-full-body');
    full.append(el('summary', '', `Everything in this release (${c.readyTotal || 0})`), fullBody);
    inner.append(full);

    const recentSec = renderRecentSection(d);
    if (recentSec) fullBody.append(recentSec);

    const listHead = el('div', 'exp-rel-list-head');
    const visible = filteredItems();
    const activeFilters = [];
    if (state.status !== 'ready') activeFilters.push(STATE_LABEL[state.status] || state.status);
    if (state.bucket) activeFilters.push(BUCKET_META[state.bucket]?.label || state.bucket);
    if (state.owner) activeFilters.push(OWNER_LABEL[state.owner] || state.owner);
    if (state.player) activeFilters.push(`player: ${state.player}`);
    if (state.q.trim()) activeFilters.push(`"${state.q.trim()}"`);

    const copyBtn = el('button', 'exp-btn exp-btn-subtle', 'Copy full list');
    copyBtn.type = 'button';
    copyBtn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(buildMarkdownDraft());
        copyBtn.textContent = 'Copied!';
        setTimeout(() => { copyBtn.textContent = 'Copy full list'; }, 1600);
      } catch {
        setPill('error', 'Clipboard blocked');
      }
    });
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
        : el('span', 'exp-rel-hint', 'Click any ticket number to open it in Console.'),
      copyBtn
    );
    fullBody.append(listHead);

    if (!visible.length) {
      fullBody.append(el('div', 'exp-empty-state', 'No items match the current filters.'));
    } else {
      const stack = el('div', 'exp-rel-stack');
      for (const it of visible) stack.append(renderItemCard(it));
      fullBody.append(stack);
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
      state.rules ??= await import(`/js/whats-new.js${fresh}`).then((m) => m.validateWhatsNew, () => null);
      [state.data, state.card] = await Promise.all([fetchSnapshot(), loadingCard().catch(() => null)]);
      els.preview = null;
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
    if (state.q) state.listOpen = true;
    renderPane();
  });
  els.railOpen?.addEventListener('click', () => shell.classList.add('is-rail-open'));
  els.railClose?.addEventListener('click', () => shell.classList.remove('is-rail-open'));

  load();
}

const shell = document.querySelector('[data-release]');
if (shell) init(shell);
