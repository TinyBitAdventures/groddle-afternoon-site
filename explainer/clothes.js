/**
 * The Explainer's Clothes tab (/explainer/clothes, src/AdminExplainerPage.php clothesDocument): the "Made for you"
 * requests from live, and Claude's drafts for them, each on the player's own Glitch: standing, walking, jumping and
 * from behind. Austin says to send a draft or what to change in it, and may reword the note that goes with it
 * (autosaved). Nothing is sent from here: Claude sends what is marked, with bin/explainer.php clothes-send.
 * Data: groddle/v1/admin/explainer/clothes (src/AdminClothes.php). Players' words go in with textContent only.
 */

const { statusPicker } = typeof document === 'undefined' ? {} : await import(`./picker.js${new URL(import.meta.url).search}`);

/** The queue's stages, in the order they are shown. */
export const STAGES = {
  look: 'To look at',
  change: 'Changes for Claude',
  draw: 'Waiting for a drawing',
  send: 'Marked to send',
  player: 'With the player',
  done: 'Finished',
};
const POSES = { stand: 'Standing', walk: 'Walking', jump: 'Jumping', back: 'From behind' };
/** How old the copy may be before the page asks live again on its own. */
export const STALE_MS = 2 * 60000;

/** PURE: the requests in the order to work through them: by stage, the longest waiting first (finished: newest first). */
export function inOrder(requests) {
  const at = Object.keys(STAGES);
  return [...(requests || [])].sort((a, b) => at.indexOf(a.stage) - at.indexOf(b.stage)
    || (a.stage === 'player' || a.stage === 'done' ? -1 : 1) * String(a.updatedAt || '').localeCompare(String(b.updatedAt || '')));
}
/** The player picker's first choice: nobody in particular. */
export const EVERYONE = '*';
/** PURE: the players to pick from, A to Z, and the line under each: how many requests, and how many wait on somebody here. */
export function playerChoices(requests) {
  const by = new Map();
  for (const r of requests || []) {
    const p = by.get(r.character) || { all: 0, open: 0 };
    p.all += 1;
    if (r.stage !== 'player' && r.stage !== 'done') p.open += 1;
    by.set(r.character, p);
  }
  const line = ({ all, open }) => `${all} ${all === 1 ? 'request' : 'requests'}${open ? `, ${open} to do` : ''}`;
  const names = [...by.keys()].sort((a, b) => a.localeCompare(b));
  return {
    options: [EVERYONE, ...names],
    names: { [EVERYONE]: 'Everyone', ...Object.fromEntries(names.map((n) => [n, n])) },
    words: { [EVERYONE]: `${names.length} ${names.length === 1 ? 'player' : 'players'}`, ...Object.fromEntries(names.map((n) => [n, line(by.get(n))])) },
  };
}
/** PURE: what the player last asked for: their lines since the newest version sent, else everything they wrote. */
export function latestAsk(lines) {
  const all = lines || [];
  const sent = all.map((l) => l.kind).lastIndexOf('piece');
  const theirs = (list) => list.filter((l) => l.kind === 'ask' || l.kind === 'note');
  const since = theirs(all.slice(sent + 1));
  return since.length ? since : theirs(all);
}
/** PURE: whether the player wrote after this draft was drawn. */
export const wroteSince = (lines, draft) => (lines || []).some((l) => (l.kind === 'ask' || l.kind === 'note') && String(l.at) > String(draft.at));
/** PURE: the versions sent, newest first, numbered as the player sees them. */
export const versionsOf = (lines) => (lines || []).filter((l) => l.kind === 'piece').map((l, i) => ({ ...l, n: i + 1 })).reverse();
/** PURE: what the player already has, the newest of each name, newest first. */
export const heldOf = (lines) => versionsOf(lines).filter((v, i, all) => all.findIndex((x) => x.name === v.name) === i);

function init(shell) {
  const find = (s) => shell.querySelector(s);
  const content = find('[data-clothes-content]');
  const view = find('[data-clothes-view]');
  const mobilePill = find('[data-exp-save-mobile]');
  const state = { requests: [], pulledAt: null, here: true, stage: '', player: '', say: '' };
  const timers = new Map();
  let nonce = '';

  async function api(path = '', { method = 'GET', body } = {}, retried = false) {
    if (!nonce) {
      const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = r.ok ? (await r.text()).trim() : '';
      nonce = /^[0-9a-f]{10}$/.test(t) ? t : '';
    }
    const res = await fetch(`/wp-json/groddle/v1/admin/explainer/clothes${path}`, {
      method, credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      ...(body ? { body: JSON.stringify(body) } : {}),
    });
    const data = await res.json().catch(() => null);
    if (res.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) { nonce = ''; return api(path, { method, body }, true); }
    if (!res.ok) throw new Error(data?.message || `Request failed (${res.status})`);
    return data;
  }

  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  };
  const when = (iso) => {
    const d = iso ? new Date(iso) : null;
    return d && !Number.isNaN(d.getTime()) ? d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
  };
  function pill(kind, text) {
    for (const p of [find('[data-exp-save-pill]'), mobilePill].filter(Boolean)) {
      p.textContent = text;
      p.classList.remove('is-saving', 'is-saved', 'is-error');
      if (kind) p.classList.add(`is-${kind}`);
    }
  }
  const take = (data) => { state.requests = inOrder(data?.requests); state.pulledAt = data?.pulledAt || null; state.here = data?.here !== false; };
  const title = (r) => r.title || r.drafts[0]?.name || versionsOf(r.lines)[0]?.name || 'First request';

  /** Saves one draft's change; what is being typed elsewhere stays, so only a pick draws the page again. */
  async function save(draft, body, redraw) {
    pill('saving', 'Saving');
    try {
      const data = await api(`/drafts/${draft.id}`, { method: 'PUT', body });
      Object.assign(draft, body);
      if (redraw && !timers.size) { take(data); render(); }
      pill('saved', 'Saved');
    } catch (err) { pill('error', err.message); }
  }
  function later(draft, field, value) {
    const key = `${draft.id}-${field}`;
    clearTimeout(timers.get(key));
    pill('saving', 'Saving');
    timers.set(key, setTimeout(() => { timers.delete(key); save(draft, { [field]: value }); }, 700));
  }

  function poses(pics, name, small) {
    const row = el('div', `exp-poses${small ? ' is-small' : ''}`);
    for (const [pose, words] of Object.entries(POSES)) {
      if (!pics?.[pose]) continue;
      const b = el('button', 'exp-pose');
      b.type = 'button';
      const img = el('img');
      img.src = pics[pose];
      img.width = 420;
      img.height = 560;
      img.loading = 'lazy';
      img.alt = `${name}, ${words.toLowerCase()}`;
      b.append(img);
      b.addEventListener('click', () => closer(pics, name));
      row.append(b);
    }
    return row.childElementCount ? row : null;
  }
  function closer(pics, name) {
    const body = el('div', 'exp-view-body');
    const bar = el('div', 'exp-view-bar');
    const close = el('button', 'exp-btn', 'Close');
    close.type = 'button';
    close.addEventListener('click', () => view.close());
    bar.append(el('h2', '', name), close);
    const row = el('div', 'exp-poses');
    for (const [pose, words] of Object.entries(POSES)) {
      if (!pics[pose]) continue;
      const cell = el('div', 'exp-pose');
      const img = el('img');
      img.src = pics[pose];
      img.alt = words;
      cell.append(img);
      row.append(cell);
    }
    body.append(bar, row);
    view.replaceChildren(body);
    view.showModal();
  }
  view.addEventListener('click', (e) => { if (e.target === view) view.close(); });

  function field(draft, name, label, hint, rows) {
    const box = el('div', 'exp-notes-block');
    const head = el('div', 'exp-notes-head');
    const l = el('label', '', label);
    const t = el('textarea', 'exp-textarea');
    t.id = `clothes-${draft.id}-${name}`;
    l.htmlFor = t.id;
    t.rows = rows;
    t.placeholder = hint;
    t.value = draft[name] || '';
    if (name === 'note') t.maxLength = 600;
    t.addEventListener('input', () => later(draft, name, t.value));
    head.append(l);
    box.append(head, t);
    return box;
  }

  /** One version the player has, small, under the words for it. */
  function nowBlock(into, v, words) {
    const row = poses(v.pics, v.name, true);
    const now = el('section', 'exp-made-now');
    now.append(el('h5', '', words), ...(row ? [row] : []));
    into.append(now);
  }

  function draftBlock(r, draft) {
    const box = el('section', 'exp-made-draft');
    const held = heldOf(r.lines).find((v) => v.name === draft.name);
    const head = el('h4', '', `${held ? 'Update to' : 'New draft:'} ${draft.name}`);
    if (held) head.append(' ', el('span', 'exp-chip exp-made-has', `${r.character || 'The player'} has an older version`));
    box.append(head);
    const row = poses(draft.pics, draft.name);
    if (row) box.append(row);
    if (draft.changed) box.append(el('p', '', draft.changed));
    if (wroteSince(r.lines, draft)) box.append(el('p', 'exp-made-late', 'They wrote again after this was drawn. Their newest words are above.'));
    const acts = el('div', 'exp-made-acts');
    for (const [pick, words] of [['send', draft.state === 'send' ? 'Marked to send' : 'Looks good, send it'], ['change', 'Change something']]) {
      const b = el('button', `exp-alt-btn${pick === 'send' ? ' exp-alt-build' : ''}${draft.state === pick ? ' is-chosen' : ''}`, words);
      b.type = 'button';
      b.setAttribute('aria-pressed', String(draft.state === pick));
      b.addEventListener('click', async () => {
        await save(draft, { state: draft.state === pick ? 'new' : pick }, true);
        if (draft.state === 'change') document.getElementById(`clothes-${draft.id}-ask`)?.focus();
      });
      acts.append(b);
    }
    box.append(acts);
    if (draft.state === 'change' || draft.ask) box.append(field(draft, 'ask', 'What to change', 'Slimmer belt, a rounder duck...', 3));
    if (draft.state !== 'change') box.append(field(draft, 'note', `The note ${r.character || 'the player'} gets with it`, 'A line or two from you', 3));
    if (held) nowBlock(box, held, `The one ${r.character || 'the player'} has now`);
    return box;
  }

  function card(r) {
    const c = el('article', `exp-card exp-made is-${r.stage}`);
    c.id = `r${r.id}`;
    const head = el('div', 'exp-card-head');
    const group = el('div', 'exp-card-title-group');
    const line = el('div', 'exp-card-title-row');
    line.append(el('h3', 'exp-card-title', `${r.character || 'A player'}: ${title(r)}`));
    const chips = el('div', 'exp-card-chips');
    chips.append(el('span', `exp-chip exp-made-stage is-${r.stage}`, r.state === 'declined' ? 'Declined' : r.state === 'kept' ? 'They kept it' : STAGES[r.stage]));
    if (r.gift) chips.append(el('span', 'exp-chip', 'A set you gave'));
    const has = heldOf(r.lines).length;
    if (has) chips.append(el('span', 'exp-chip exp-made-has', `${r.character || 'The player'} has ${r.gift && has > 1 ? `all ${has}` : `version ${versionsOf(r.lines)[0].n}`}`));
    chips.append(el('span', 'exp-chip', `Asked ${when(r.lines[0]?.at)}`));
    if (!r.gift && ['waiting', 'ready'].includes(r.state)) chips.append(el('span', 'exp-chip', `${r.notesLeft} ${r.notesLeft === 1 ? 'change' : 'changes'} left`));
    group.append(line, chips);
    head.append(group);
    c.append(head);

    const asks = latestAsk(r.lines);
    if (asks.length) c.append(...asks.map((l) => el('blockquote', 'exp-made-ask', l.text)));
    for (const d of r.drafts) c.append(draftBlock(r, d));
    if (r.stage === 'draw') c.append(el('p', 'exp-round-summary', 'No drawing yet. Ask Claude to draw what is waiting.'));

    // The rest of what they have; one a draft would update is under that draft.
    const held = heldOf(r.lines);
    for (const v of r.gift ? held : held.slice(0, 1)) {
      if (r.drafts.some((d) => d.name === v.name)) continue;
      nowBlock(c, v, r.state === 'kept' && r.kept === v.id ? `The one they kept: ${v.name}` : `${r.character || 'The player'} already has this: ${v.name}`);
    }

    const more = el('details', 'exp-idea-more');
    more.append(el('summary', '', `Everything said (${r.lines.length})`));
    const log = el('ol', 'exp-made-log');
    let n = 0;
    for (const l of r.lines) {
      if (l.kind === 'piece') n += 1;
      const li = el('li');
      li.append(el('b', '', `${l.kind === 'piece' ? `Version ${n} sent, ${l.name}` : l.kind === 'answer' ? 'Your answer' : r.character || 'Player'}, ${when(l.at)}`), l.text || '');
      log.append(li);
    }
    more.append(log);
    c.append(more);
    return c;
  }

  function facets(list, rows, key) {
    list.replaceChildren(...rows.map(([value, name, n]) => {
      const li = el('li');
      const b = el('button', `exp-facet${state[key] === value ? ' is-active' : ''}`);
      b.type = 'button';
      b.setAttribute('aria-pressed', String(state[key] === value));
      b.append(el('span', 'exp-facet-name', name), el('span', 'exp-facet-n', n));
      b.addEventListener('click', () => { state[key] = state[key] === value ? '' : value; shell.classList.remove('is-rail-open'); render(); content.scrollTop = 0; });
      li.append(b);
      return li;
    }));
  }

  /** The player filter: a box to type a name in (Austin 2026-12-30: a row for each player gets long). Kept while its list is the same, so it keeps the focus. */
  let picker = null;
  let pickerFor = '';
  function pickPlayer(all) {
    const choices = playerChoices(all);
    const sig = JSON.stringify(choices);
    const value = choices.options.includes(state.player) ? state.player : EVERYONE;
    if (value === EVERYONE) state.player = '';
    if (picker && sig === pickerFor) { picker.set(value); return; }
    pickerFor = sig;
    picker = statusPicker({
      label: 'Player',
      value,
      ...choices,
      onChange: (v) => { state.player = v === EVERYONE ? '' : v; shell.classList.remove('is-rail-open'); render(); content.scrollTop = 0; },
    });
    find('[data-clothes-players]').replaceChildren(picker);
  }

  function render() {
    const all = state.requests;
    const count = (f) => all.filter(f).length;
    facets(find('[data-clothes-stages]'), [['', 'Everything', all.length], ...Object.entries(STAGES).map(([k, v]) => [k, v, count((r) => r.stage === k)])], 'stage');
    pickPlayer(all);
    const list = all.filter((r) => (!state.stage || r.stage === state.stage) && (!state.player || r.character === state.player));

    const head = el('header', 'exp-round-head');
    const inner = el('div', 'exp-round-head-inner');
    const top = el('div', 'exp-round-head-top');
    const box = el('div');
    const look = all.reduce((n, r) => n + r.drafts.filter((d) => d.state === 'new').length, 0);
    const draw = count((r) => r.stage === 'draw');
    const send = all.reduce((n, r) => n + r.drafts.filter((d) => d.state === 'send').length, 0);
    box.append(el('h2', 'exp-round-title', state.stage ? STAGES[state.stage] : 'Made for you'),
      el('p', 'exp-round-summary', state.here ? [look ? `${look} ${look === 1 ? 'draft' : 'drafts'} to look at` : 'No drafts to look at', draw ? `${draw} waiting for a drawing` : '', send ? `${send} marked to send` : ''].filter(Boolean).join(' · ') : 'The queue is kept on the team\'s own machine.'));
    const badge = find('.exp-mode.is-active .exp-mode-badge');
    if (badge) { badge.textContent = look; badge.hidden = !look; }
    const controls = el('div', 'exp-round-controls');
    const saved = el('span', 'exp-save-pill', state.pulledAt ? `Live copy from ${when(state.pulledAt)}` : '');
    saved.dataset.expSavePill = '';
    const again = el('button', 'exp-btn', 'Check for new');
    again.type = 'button';
    again.disabled = !state.here;
    again.addEventListener('click', () => refresh());
    controls.append(saved, again);
    top.append(box, controls);
    inner.append(top);
    head.append(inner);
    const body = el('div', 'exp-inner');
    const cards = el('div', 'exp-calls');
    cards.append(...list.map(card));
    body.append(list.length ? cards : el('div', 'exp-empty-state', all.length ? 'Nothing here.' : 'Nobody has asked for anything yet.'));
    content.replaceChildren(head, body);
  }

  const typing = () => timers.size > 0 || /^(TEXTAREA|INPUT)$/.test(document.activeElement?.tagName || '');
  async function refresh() {
    pill('saving', 'Asking the live site');
    try {
      const data = await api('/refresh', { method: 'POST' });
      if (typing()) { pill('', 'Ready'); return; }
      const top = content.scrollTop;
      take(data);
      render();
      content.scrollTop = top;
      if (mobilePill) { pill('saved', 'Up to date'); find('[data-exp-save-pill]').textContent = `Live copy from ${when(state.pulledAt)}`; }
    } catch (err) { pill('error', err.message); }
  }

  find('[data-exp-rail-open]')?.addEventListener('click', () => shell.classList.add('is-rail-open'));
  find('[data-exp-rail-close]')?.addEventListener('click', () => shell.classList.remove('is-rail-open'));
  api().then(async (data) => {
    take(data);
    render();
    if (state.here && !(Date.now() - Date.parse(state.pulledAt || 0) < STALE_MS)) await refresh();
    if (/^#r\d+$/.test(location.hash)) document.getElementById(location.hash.slice(1))?.scrollIntoView();
  }).catch((err) => content.replaceChildren(el('div', 'exp-empty-state', err.message)));
}

if (typeof document !== 'undefined') {
  const shell = document.querySelector('[data-clothes]');
  if (shell) init(shell);
}
