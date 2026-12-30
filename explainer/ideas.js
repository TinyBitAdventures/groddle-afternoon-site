/**
 * The Explainer's ideas list (/explainer/ideas, src/AdminExplainerPage.php ideasDocument): the one place
 * for every idea from players, Glitch and us, with filters in the rail and a card per idea: the game today
 * beside the idea, Claude's recommendation, and who asked. Austin marks an idea to build (whole or smaller),
 * likes or declines it, sets any status, and leaves a note (autosaved). Claude reads the changes back with
 * ideas-pull, and adds recommendations and pictures with ideas-design (bin/explainer.php).
 * Data: groddle/v1/admin/explainer/ideas (src/AdminIdeas.php).
 */

const { statusPicker } = await import(`./picker.js${new URL(import.meta.url).search}`);

/** ideas.json's statuses, in the words Austin sees. */
const STATUS_NAMES = {
  new: 'New',
  liked: 'Liked',
  planned: 'To build',
  built: 'Built',
  declined: 'Declined',
  'as-glitch': 'As Glitch',
};
const STATUS_WORDS = {
  new: 'Not decided yet',
  liked: 'Good idea, not now',
  planned: 'Marked to build',
  built: 'Shipped or built',
  declined: 'Not doing it',
  'as-glitch': 'Kept as Glitch had it',
};
const PICS = { yes: 'With a mockup', no: 'No mockup' };
const STATUSES = Object.keys(STATUS_NAMES);
/** What kind of idea it is: a restoration puts back what Glitch had, so it needs no mockup (Austin 2026-12-29). */
const GLITCH_NAMES = {
  new: 'New idea',
  restoration: 'Restoration',
  unbuilt: 'Glitch planned it',
  unknown: 'Not checked',
};
/** The quick decisions on a card, each with what it says once chosen. 'smaller' is To build with scope smaller. */
const QUICK = {
  planned: ['Build this', 'Marked to build'],
  smaller: ['Build smaller', 'Marked to build smaller'],
  liked: ['Like, for later', 'Liked, for later'],
  declined: ['Not doing it', 'Not doing it'],
  built: ['Already in the game, close it', 'Closed, already in the game'],
};
/** What Claude recommends, in the rail's order. */
const RECS = { next: 'Build next', build: 'Build', smaller: 'Build a smaller version', later: 'Later', skip: 'Skip', done: 'Already in the game', none: 'Not looked at yet' };
const REC_WORDS = { build: 'I would build this', smaller: 'I would build a smaller version', later: 'I would leave this for later', skip: 'I would skip this', done: 'Already in the game' };
/** The decision that follows each recommendation. */
const REC_PICK = { build: 'planned', smaller: 'smaller', later: 'liked', skip: 'declined', done: 'built' };
const OPEN = ['new', 'liked', 'planned'];
/** The quick decision an idea stands at. */
const pickOf = (idea) => (idea.status === 'planned' && idea.scope === 'smaller' ? 'smaller' : idea.status);
const PAGE = 60;

function init(shell) {
  const els = {
    search: shell.querySelector('[data-idea-search]'),
    status: shell.querySelector('[data-idea-status]'),
    glitch: shell.querySelector('[data-idea-glitch]'),
    pic: shell.querySelector('[data-idea-pic]'),
    rec: shell.querySelector('[data-idea-rec]'),
    view: shell.querySelector('[data-idea-view]'),
    area: shell.querySelector('[data-idea-area]'),
    content: shell.querySelector('[data-idea-content]'),
    railOpen: shell.querySelector('[data-exp-rail-open]'),
    railClose: shell.querySelector('[data-exp-rail-close]'),
    saveMobile: shell.querySelector('[data-exp-save-mobile]'),
  };

  let nonce = '';
  async function freshNonce() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = r.ok ? (await r.text()).trim() : '';
    nonce = /^[0-9a-f]{10}$/.test(t) ? t : '';
    return nonce;
  }

  async function api(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await freshNonce();
    const res = await fetch(`/wp-json/groddle/v1/admin/explainer/ideas${path}`, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
      ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
    });
    const data = await res.json().catch(() => null);
    if (res.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      await freshNonce();
      return api(path, { method, body }, true);
    }
    if (!res.ok) throw new Error(data?.message || `Request failed (${res.status})`);
    return data;
  }

  const initialIdea = shell.dataset.initialIdea || '';
  const state = {
    status: initialIdea ? 'all' : 'new',
    glitch: '',
    pic: '',
    area: '',
    q: initialIdea,
    rec: '',
    sort: 'worth',
    ideas: [],
    next: [],
    counts: null,
    total: 0,
    shown: PAGE,
    noteTimers: new Map(),
  };
  if (initialIdea) els.search.value = initialIdea;

  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  };
  const clock = () => new Date().toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', second: '2-digit' });
  const fmtTime = (iso) => {
    const d = iso ? new Date(iso) : null;
    return d && !Number.isNaN(d.getTime()) ? d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
  };

  function setSave(kind, text) {
    for (const pill of [shell.querySelector('[data-exp-save-pill]'), els.saveMobile].filter(Boolean)) {
      pill.textContent = text;
      pill.classList.remove('is-saving', 'is-saved', 'is-error');
      if (kind) pill.classList.add(`is-${kind}`);
    }
  }

  function setCardSave(card, kind, text) {
    const badge = card?.querySelector('[data-exp-card-save]');
    if (!badge) return;
    badge.textContent = text;
    badge.classList.remove('is-saving', 'is-saved', 'is-error');
    if (kind) badge.classList.add(`is-${kind}`);
  }

  /** A source chip: a report number opens the report in the console. */
  function sourceChip(src) {
    const ticket = /^#(\d+)/.exec(src);
    if (ticket) {
      const a = el('a', 'exp-chip', src);
      a.href = `/console/reports/${ticket[1]}/`;
      a.target = '_blank';
      a.rel = 'noopener';
      return a;
    }
    const chip = el('span', 'exp-chip', src);
    chip.title = src;
    return chip;
  }

  // Rail facets

  function facet(list, items, current, onPick) {
    list.replaceChildren(...items.map(([value, label, n]) => {
      const li = el('li');
      const btn = el('button', 'exp-facet');
      btn.type = 'button';
      btn.dataset.value = value;
      if (value === current) btn.classList.add('is-active');
      btn.setAttribute('aria-pressed', String(value === current));
      btn.append(el('span', 'exp-facet-name', label));
      if (n != null) btn.append(el('span', 'exp-facet-n', String(n)));
      btn.addEventListener('click', () => {
        shell.classList.remove('is-rail-open');
        onPick(value);
      });
      li.append(btn);
      return li;
    }));
  }

  function renderFacets() {
    const c = state.counts || { status: {}, area: [], unread: 0, noted: 0 };
    facet(els.status, [
      ['all', 'All', state.total],
      ...STATUSES.map((s) => [s, STATUS_NAMES[s], c.status?.[s] ?? 0]),
      ['noted', 'With your notes', c.noted ?? 0],
      ['unread', 'Changed, not read back yet', c.unread ?? 0],
    ], state.status, (v) => { state.status = v; reload(); });
    facet(els.rec, [['', 'Any'], ...Object.entries(RECS).map(([k, v]) => [k, v, c.rec?.[k] ?? 0])], state.rec, (v) => { state.rec = v; reload(); });
    facet(els.glitch, [['', 'Any'], ...Object.entries(GLITCH_NAMES).map(([k, v]) => [k, v, c.glitch?.[k] ?? 0])], state.glitch, (v) => { state.glitch = v; reload(); });
    facet(els.pic, [['', 'Any'], ...Object.entries(PICS).map(([k, v]) => [k, v, c.pic?.[k] ?? 0])], state.pic, (v) => { state.pic = v; reload(); });
    facet(els.area, [['', 'Any area'], ...(c.area || []).map((a) => [a.area, a.area || 'None', a.n])], state.area, (v) => { state.area = v; reload(); });
  }

  // Cards

  async function savePatch(idea, patch, card) {
    setSave('saving', 'Saving...');
    setCardSave(card, 'saving', 'Saving...');
    try {
      const out = await api(`/${idea.id}`, { method: 'PUT', body: patch });
      const before = idea.status;
      Object.assign(idea, out.idea);
      setSave('saved', `Saved ${clock()}`);
      setCardSave(card, 'saved', 'Saved');
      syncAll(idea);
      if (before !== idea.status && state.counts?.status) {
        state.counts.status[before] = Math.max(0, (state.counts.status[before] || 0) - 1);
        state.counts.status[idea.status] = (state.counts.status[idea.status] || 0) + 1;
        renderFacets();
      }
    } catch (err) {
      setSave('error', 'Save failed');
      setCardSave(card, 'error', err.message || 'Save failed');
      syncAll(idea);
    }
  }

  /** The card in the list and the same idea in the large view. */
  function syncAll(idea) {
    for (const card of shell.querySelectorAll(`[data-idea="${idea.id}"]`)) syncCard(card, idea);
  }

  function syncCard(card, idea) {
    for (const s of STATUSES) card.classList.toggle(`is-${s}`, idea.status === s);
    card.querySelector('[data-idea-status-pick]')?.set?.(idea.status);
    for (const b of card.querySelectorAll('[data-idea-quick]')) {
      const on = b.dataset.ideaQuick === pickOf(idea);
      b.classList.toggle('is-chosen', on);
      b.setAttribute('aria-pressed', String(on));
      b.textContent = QUICK[b.dataset.ideaQuick][on ? 1 : 0];
      b.title = on ? 'Click again to set it back to New' : '';
    }
    const hist = card.querySelector('[data-idea-hist-btn]');
    if (hist) hist.textContent = `History (${idea.historyCount || 0})`;
    const stamp = card.querySelector('[data-idea-stamp]');
    if (stamp) stamp.textContent = idea.changedAt ? `Changed ${fmtTime(idea.changedAt)}${idea.unread ? ', not read back yet' : ''}` : '';
  }

  /** The decisions for one idea; the recommended one is outlined. */
  function quickRow(idea, card) {
    const d = idea.design;
    const row = el('div', 'exp-alt-picks');
    row.setAttribute('role', 'group');
    row.setAttribute('aria-label', `Your decision on ${idea.id}`);
    const picks = d?.verdict === 'done' ? ['built', 'planned', 'liked'] : ['planned', ...(d?.verdict ? ['smaller'] : []), 'liked', 'declined'];
    for (const value of picks) {
      const b = el('button', 'exp-alt-btn', QUICK[value][0]);
      b.type = 'button';
      b.dataset.ideaQuick = value;
      if (value === 'planned' || value === 'smaller') b.classList.add('exp-alt-build');
      if (d && REC_PICK[d.verdict] === value) b.classList.add('is-rec');
      b.addEventListener('click', () => savePatch(idea, pickOf(idea) === value ? { status: 'new' }
        : value === 'smaller' ? { status: 'planned', scope: 'smaller' } : { status: value, scope: '' }, card));
      row.append(b);
    }
    return row;
  }

  /** One half of an idea's picture (one file holds both: today on the left, the idea on the right). */
  function half(idea, side) {
    const d = idea.design;
    const img = el('img', `exp-half is-${side}`);
    img.src = d.picture;
    img.width = 1280;
    img.height = 960;
    img.loading = 'lazy';
    img.decoding = 'async';
    img.alt = side === 'before' ? `The game today: ${d.today}` : `The idea: ${d.after}`;
    return img;
  }

  /** Today beside the idea; either opens the large view. */
  function pair(idea) {
    const d = idea.design;
    const box = el('div', 'exp-pair');
    for (const [side, title, words] of [['before', 'Today', d.today], ['after', 'The idea', d.after]]) {
      const fig = el('figure', `exp-side is-${side}`);
      fig.append(el('figcaption', '', title));
      if (d.picture) {
        const b = el('button', 'exp-side-pic');
        b.type = 'button';
        b.setAttribute('aria-label', `Enlarge: ${idea.title}, ${title.toLowerCase()}`);
        b.append(half(idea, side));
        b.addEventListener('click', () => openView(idea.id));
        fig.append(b);
      }
      if (words) fig.append(el('p', '', words));
      if (side === 'before' && d.beforeNote) fig.append(el('small', '', d.beforeNote));
      box.append(fig);
    }
    return box;
  }

  /** What Claude would do and why. Only while the idea is open: a settled one says where it stands instead. */
  function recBlock(idea) {
    const d = idea.design;
    const box = el('div', `exp-rec is-${d.verdict}`);
    const top = el('div', 'exp-rec-top');
    top.append(el('strong', '', REC_WORDS[d.verdict]));
    if (d.size) top.append(el('span', '', `${d.size} job`));
    if (d.impact) top.append(el('span', '', `${d.impact} impact`));
    box.append(top);
    if (d.rec) box.append(el('p', '', d.rec));
    return box;
  }

  function detailsBlock(idea) {
    const d = idea.design;
    const part = (title, value) => {
      if (!value?.length) return null;
      const box = el('div', 'exp-context-block');
      box.append(el('h4', '', title));
      if (Array.isArray(value)) {
        const ul = el('ul');
        ul.append(...value.map((t) => el('li', '', t)));
        box.append(ul);
      } else box.append(el('p', '', value));
      return box;
    };
    const parts = [part('How it would work', d.how), part('Yours to decide', d.ask), part('What could go wrong', d.risk), part('Did Glitch have it?', d.glitchNote)].filter(Boolean);
    if (d.with?.length) {
      const box = el('div', 'exp-context-block');
      const chips = el('div', 'exp-card-chips');
      for (const id of d.with) {
        const known = state.ideas.find((i) => i.id === id);
        const a = el('a', 'exp-chip', known ? `${id} ${known.design?.nav || known.title}` : id);
        a.href = `/explainer/ideas/${encodeURIComponent(id)}`;
        chips.append(a);
      }
      box.append(el('h4', '', 'Goes with'), chips);
      parts.push(box);
    }
    if (!parts.length) return null;
    const more = el('details', 'exp-idea-more');
    const grid = el('div', 'exp-context');
    grid.append(...parts);
    more.append(el('summary', '', d.ask?.length ? 'How it would work, and what is yours to decide' : 'How it would work'), grid);
    return more;
  }

  // The large view: both pictures, the recommendation and the decisions, arrows through the list shown.

  let viewAt = -1;
  const pictured = () => state.ideas.filter((i) => i.design?.picture);
  function openView(id) {
    const all = pictured();
    viewAt = all.findIndex((i) => i.id === id);
    if (viewAt < 0) return;
    const idea = all[viewAt];
    const turn = (n) => openView(all[(viewAt + n + all.length) % all.length].id);
    const bar = el('div', 'exp-view-bar');
    const btn = (label, fn) => {
      const b = el('button', 'exp-btn', label);
      b.type = 'button';
      b.addEventListener('click', fn);
      return b;
    };
    const nav = el('div', 'exp-view-nav');
    const mini = el('span', 'exp-mini-save', '');
    mini.dataset.expCardSave = '';
    nav.append(mini, el('span', 'exp-view-n', `${viewAt + 1} of ${all.length}`), btn('Previous', () => turn(-1)), btn('Next', () => turn(1)), btn('Close', () => els.view.close()));
    bar.append(el('h2', '', `${idea.id} ${idea.title}`), nav);
    const pics = el('div', 'exp-pair');
    for (const [side, title] of [['before', 'Today'], ['after', 'The idea']]) {
      const fig = el('figure', `exp-side is-${side}`);
      fig.append(el('figcaption', '', title), half(idea, side));
      pics.append(fig);
    }
    const body = el('div', 'exp-view-body');
    body.dataset.idea = idea.id;
    body.append(bar, pics);
    if (OPEN.includes(idea.status)) {
      if (idea.design.verdict) body.append(recBlock(idea));
      body.append(quickRow(idea, body));
    }
    els.view.replaceChildren(body);
    syncCard(body, idea);
    if (!els.view.open) els.view.showModal();
  }
  els.view.addEventListener('click', (e) => { if (e.target === els.view) els.view.close(); });
  els.view.addEventListener('keydown', (e) => {
    const n = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
    const all = pictured();
    if (n && all.length) { e.preventDefault(); openView(all[(viewAt + n + all.length) % all.length].id); }
  });

  /** The short list to build next, over the undecided ideas. */
  function nextStrip() {
    const box = el('section', 'exp-next');
    box.append(el('h3', '', 'What I would build next'));
    const row = el('ol');
    for (const n of state.next) {
      const li = el('li');
      const a = el('a');
      a.href = `/explainer/ideas/${n.id}`;
      if (n.picture) {
        const img = el('img', 'exp-half is-after');
        img.src = n.picture;
        img.alt = '';
        img.loading = 'lazy';
        a.append(img);
      } else a.append(el('span', 'exp-next-none', 'No picture needed'));
      a.append(el('strong', '', n.nav), el('span', '', n.why));
      li.append(a);
      row.append(li);
    }
    box.append(row);
    return box;
  }

  function renderCard(idea) {
    const d = idea.design;
    const card = el('article', `exp-card exp-idea is-${idea.status}`);
    card.dataset.idea = idea.id;

    const head = el('div', 'exp-card-head');
    const titleGroup = el('div', 'exp-card-title-group');
    const titleRow = el('div', 'exp-card-title-row');
    const num = el('a', 'exp-card-num exp-idea-num', idea.id);
    num.href = `/explainer/ideas/${idea.id}`;
    num.title = `Link to ${idea.id}`;
    titleRow.append(num, el('h3', 'exp-card-title', idea.title));
    titleGroup.append(titleRow);

    const chips = el('div', 'exp-card-chips');
    const kind = el('span', `exp-chip exp-chip-glitch is-${idea.glitch}`, GLITCH_NAMES[idea.glitch] || idea.glitch);
    if (idea.glitch === 'restoration') kind.title = 'Glitch had this, so it is rebuilt from the original and needs no mockup';
    chips.append(kind);
    if (idea.area) chips.append(el('span', 'exp-chip', idea.area));
    if (idea.mentions > 1) chips.append(el('span', 'exp-chip exp-chip-strong', `${idea.mentions} asked`));
    if (idea.origin && idea.origin !== 'player') chips.append(el('span', 'exp-chip', `From ${idea.origin}`));
    if (idea.firstSeen) chips.append(el('span', 'exp-chip', `First ${idea.firstSeen}`));
    for (const r of idea.register || []) chips.append(el('span', 'exp-chip', r));
    titleGroup.append(chips);

    const right = el('div', 'exp-card-head-right');
    const pick = statusPicker({
      label: `Status for ${idea.id}`,
      value: idea.status,
      options: STATUSES,
      words: STATUS_WORDS,
      names: STATUS_NAMES,
      onChange: (next) => savePatch(idea, { status: next }, card),
    });
    pick.dataset.ideaStatusPick = '';
    right.append(pick);
    head.append(titleGroup, right);
    card.append(head);

    const open = OPEN.includes(idea.status);
    if (d && (d.picture || d.today || d.after)) {
      if (open) card.append(pair(idea));
      else {
        const seen = el('details', 'exp-idea-more');
        seen.append(el('summary', '', d.picture ? 'The pictures from when it was an idea' : 'What was proposed'), pair(idea));
        card.append(seen);
      }
    }
    if (open && d?.verdict) card.append(recBlock(idea));
    if (open) card.append(quickRow(idea, card));

    const body = el('div', 'exp-context');
    const what = el('div', 'exp-context-block');
    what.append(el('h4', '', 'The idea'), el('p', '', idea.detail || idea.title));
    body.append(what);
    if (idea.who?.length || idea.sources?.length) {
      const from = el('div', 'exp-context-block');
      from.append(el('h4', '', 'Who asked'));
      if (idea.who?.length) from.append(el('p', '', idea.who.join(', ')));
      if (idea.sources?.length) {
        const src = el('div', 'exp-card-chips');
        for (const s of idea.sources) src.append(sourceChip(s));
        from.append(src);
      }
      body.append(from);
    }
    const stands = idea.outcome || (open ? d?.stands : '');
    if (stands) {
      const out = el('div', 'exp-context-block');
      out.append(el('h4', '', 'Where it stands'), el('p', '', stands));
      body.append(out);
    }
    card.append(body);
    const more = open && d ? detailsBlock(idea) : null;
    if (more) card.append(more);

    const notes = el('div', 'exp-notes-block');
    const notesHead = el('div', 'exp-notes-head');
    const noteId = `idea-note-${idea.id}`;
    const label = el('label', '', 'Your notes');
    label.htmlFor = noteId;
    const mini = el('span', 'exp-mini-save', '');
    mini.dataset.expCardSave = '';
    notesHead.append(label, mini);
    const ta = el('textarea', 'exp-textarea');
    ta.id = noteId;
    ta.rows = idea.notes ? 3 : 1;
    ta.placeholder = 'How you want it, what to leave out, questions (autosaves)...';
    ta.value = idea.notes || '';
    ta.addEventListener('focus', () => { if (ta.rows < 3) ta.rows = 3; });
    const scheduleSave = (now = false) => {
      clearTimeout(state.noteTimers.get(idea.id));
      if (ta.value === (idea.notes || '')) return;
      const run = () => {
        state.noteTimers.delete(idea.id);
        if (ta.value !== (idea.notes || '')) savePatch(idea, { notes: ta.value }, card);
      };
      if (now) run();
      else {
        setCardSave(card, 'saving', 'Typing...');
        state.noteTimers.set(idea.id, setTimeout(run, 450));
      }
    };
    ta.addEventListener('input', () => scheduleSave(false));
    ta.addEventListener('blur', () => scheduleSave(true));
    notes.append(notesHead, ta);
    card.append(notes);

    const foot = el('div', 'exp-card-foot');
    const stamp = el('span', '', '');
    stamp.dataset.ideaStamp = '';
    const histBtn = el('button', 'exp-btn exp-btn-subtle', '');
    histBtn.type = 'button';
    histBtn.dataset.ideaHistBtn = '';
    const histPanel = el('div', 'exp-hist-panel');
    histPanel.hidden = true;
    histBtn.addEventListener('click', async () => {
      if (!histPanel.hidden) { histPanel.hidden = true; return; }
      histPanel.hidden = false;
      histPanel.replaceChildren(el('p', 'exp-rail-empty', 'Loading history...'));
      try {
        const rows = (await api(`/${idea.id}/history`)).history || [];
        if (!rows.length) { histPanel.replaceChildren(el('p', 'exp-rail-empty', 'No changes recorded yet.')); return; }
        const ul = el('ul', 'exp-hist-list');
        for (const h of rows) {
          const li = el('li', 'exp-hist-row');
          const meta = el('div', 'exp-hist-meta');
          const what = h.action === 'status'
            ? `Status ${STATUS_NAMES[h.prev] || h.prev} -> ${STATUS_NAMES[h.next] || h.next}`
            : h.action === 'created' ? 'Added to the list' : 'Updated notes';
          meta.append(el('strong', '', what), el('span', '', `by ${h.actorName || 'admin'}`), el('span', '', fmtTime(h.at)));
          li.append(meta);
          if (h.notes) li.append(el('p', 'exp-hist-note', h.notes));
          ul.append(li);
        }
        histPanel.replaceChildren(ul);
      } catch (err) {
        histPanel.replaceChildren(el('p', 'exp-rail-empty', err.message));
      }
    });
    foot.append(stamp, histBtn);
    card.append(foot, histPanel);
    syncCard(card, idea);
    return card;
  }

  function renderList() {
    els.content.replaceChildren();
    const head = el('header', 'exp-round-head');
    const inner = el('div', 'exp-round-head-inner');
    const top = el('div', 'exp-round-head-top');
    const titleBox = el('div');
    const heading = state.status === 'all' ? 'All ideas'
      : state.status === 'noted' ? 'Ideas with your notes'
        : state.status === 'unread' ? 'Changed, not read back yet'
          : `${STATUS_NAMES[state.status]} ideas`;
    titleBox.append(el('h2', 'exp-round-title', heading));
    const bits = [`${state.ideas.length} shown of ${state.total}`];
    if (state.area) bits.push(state.area);
    if (state.glitch) bits.push(GLITCH_NAMES[state.glitch]);
    if (state.pic) bits.push(PICS[state.pic]);
    if (state.rec) bits.push(RECS[state.rec]);
    if (state.q) bits.push(`matching "${state.q}"`);
    titleBox.append(el('p', 'exp-round-summary', bits.join(' · ')));

    const controls = el('div', 'exp-round-controls');
    const pill = el('span', 'exp-save-pill is-saved', 'Autosave on');
    pill.dataset.expSavePill = '';
    const sort = statusPicker({
      label: 'Sort',
      value: state.sort,
      options: ['worth', 'newest', 'mentions', 'changed', 'oldest'],
      names: { worth: 'Most worth it', newest: 'Newest', mentions: 'Most asked', changed: 'Recently changed', oldest: 'Oldest' },
      words: { worth: 'What I recommend, then impact and size', newest: 'Highest I-number first', mentions: 'Most players asked', changed: 'Your latest changes first', oldest: 'Lowest I-number first' },
      onChange: (v) => { state.sort = v; reload(); },
    });
    sort.classList.add('exp-sort');
    controls.append(pill, sort);
    top.append(titleBox, controls);
    inner.append(top);
    head.append(inner);
    els.content.append(head);

    const body = el('div', 'exp-inner');
    if (state.next.length && state.status === 'new' && !state.rec && !state.area && !state.glitch && !state.pic && !state.q.trim()) body.append(nextStrip());
    if (!state.ideas.length) {
      body.append(el('div', 'exp-empty-state', 'No ideas match.'));
      els.content.append(body);
      return;
    }
    const list = el('div', 'exp-calls');
    for (const idea of state.ideas.slice(0, state.shown)) list.append(renderCard(idea));
    body.append(list);
    if (state.ideas.length > state.shown) {
      const more = el('button', 'exp-btn exp-more', `Show ${Math.min(PAGE, state.ideas.length - state.shown)} more`);
      more.type = 'button';
      more.addEventListener('click', () => {
        const from = state.shown;
        state.shown += PAGE;
        for (const idea of state.ideas.slice(from, state.shown)) list.append(renderCard(idea));
        if (state.ideas.length <= state.shown) more.remove();
        else more.textContent = `Show ${Math.min(PAGE, state.ideas.length - state.shown)} more`;
      });
      body.append(more);
    }
    els.content.append(body);
  }

  async function reload() {
    const params = new URLSearchParams();
    if (state.status !== 'all') params.set('status', state.status);
    if (state.glitch) params.set('glitch', state.glitch);
    if (state.pic) params.set('pic', state.pic);
    if (state.area) params.set('area', state.area);
    if (state.rec) params.set('rec', state.rec);
    if (state.q.trim()) params.set('q', state.q.trim());
    if (state.sort !== 'newest') params.set('sort', state.sort);
    try {
      const data = await api(params.toString() ? `?${params}` : '');
      state.ideas = data.ideas || [];
      state.next = data.next || [];
      state.counts = data.counts || null;
      state.total = data.total || 0;
      state.shown = PAGE;
      renderFacets();
      renderList();
      if (!state.total) {
        els.content.replaceChildren(el('div', 'exp-empty-state', 'No ideas yet. Claude adds them with bin/explainer.php ideas-add.'));
      }
    } catch (err) {
      els.content.replaceChildren(el('div', 'exp-empty-state', err.message));
    }
  }

  let searchTimer = null;
  els.search.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      state.q = els.search.value;
      if (state.q && state.status !== 'all' && /^I\d+$/i.test(state.q.trim())) state.status = 'all';
      reload();
    }, 220);
  });
  els.railOpen?.addEventListener('click', () => shell.classList.add('is-rail-open'));
  els.railClose?.addEventListener('click', () => shell.classList.remove('is-rail-open'));

  reload();
}

const root = document.querySelector('[data-ideas]');
if (root) init(root);
