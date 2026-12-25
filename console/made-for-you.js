/**
 * The console's Made for you card (I838, Austin 2026-12-25; ours; src/MadeForYou.php): the pieces of clothing testers
 * asked for, each with everything said about it, a place to send a version back (the drawing's SVG file, with a
 * note) and Can't make this. Give a set sends one or more drawings to any player, tester or not, with or without a
 * free slot (Austin 2026-12-25); they may wear every version of it. A version reaches the player at once, so what is sent here is what was checked.
 *
 * On the Players tab, its own module with its own REST nonce (as maps.js). GET admin/clothing/requests every
 * POLL_MS while the tab shows, but not while a reply is being written. Player text goes in with textContent only.
 */

export const POLL_MS = 60000;

const STATES = { waiting: 'Waiting for you', ready: 'With the player', kept: 'Kept', declined: 'Declined' };
/** PURE: a request's state in words. */
export const stateWords = (r) => (r?.gift ? (r.state === 'waiting' ? 'A set you gave: they wrote back' : 'A set you gave') : STATES[r?.state] || '');
/** PURE: how many wait for a version. */
export const waitingCount = (list) => (list || []).filter((r) => r?.state === 'waiting').length;
/** PURE: a request's lines as text, versions numbered. */
export function lineWords(lines) {
  let n = 0;
  return (lines || []).map((l) => {
    if (l.kind === 'piece') n += 1;
    const who = l.kind === 'piece' ? `Version ${n}, ${l.name}` : l.kind === 'answer' ? 'Your answer' : 'Player';
    return { who, text: l.text || '', at: String(l.at || '').slice(0, 10), id: l.kind === 'piece' ? l.id : 0 };
  });
}

function el(tag, attrs = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'text') n.textContent = String(v);
    else if (typeof v === 'function') n.addEventListener(k, v);
    else n.setAttribute(k, v === true ? '' : String(v));
  }
  for (const k of kids.flat()) if (k != null) n.append(k);
  return n;
}

function createApi() {
  let nonce = '';
  async function call(path, body, retried = false) {
    if (!nonce) {
      const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = (await r.text()).trim();
      nonce = r.ok && /^[0-9a-f]{10}$/.test(t) ? t : '';
    }
    const r = await fetch(`/wp-json/groddle/v1/${path}`, {
      method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await r.json().catch(() => null);
    if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) { nonce = ''; return call(path, body, true); }
    if (!r.ok) throw new Error(data?.message || 'That did not work.');
    return data;
  }
  return { call };
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="players"]');
  if (!panel || panel.querySelector('[data-console-made]')) return;
  const api = createApi();
  const list = el('ul', { class: 'console-list', 'aria-label': 'Clothing requests' });
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite' });
  const count = el('span', { class: 'console-count' });
  panel.append(el('section', { class: 'console-panel', 'aria-labelledby': 'console-made-title', 'data-console-made': '' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'console-made-title' }, 'Made for you ', count),
      el('p', { class: 'console-hint' }, 'Clothing testers asked for, one slot each. Send a version as the Clothing maker\'s SVG file; the player sees it at once and can ask for changes.')),
    el('details', { 'data-console-made-give': '' }, el('summary', {}, 'Give a player a set'), giveForm()),
    list, status));

  let rows = [];
  let open = 0;
  let busy = false;

  /** Any player, by exact name, id or a report's number, and one drawing or several. */
  function giveForm() {
    const who = el('input', { type: 'text', autocomplete: 'off', placeholder: 'Player\'s name, id, or #report', 'aria-label': 'Player' });
    const title = el('input', { type: 'text', maxlength: 48, placeholder: 'What to call the set', 'aria-label': 'Name of the set' });
    const files = el('input', { type: 'file', accept: '.svg,image/svg+xml', multiple: true, 'aria-label': 'The drawings (SVG)' });
    const note = el('textarea', { maxlength: 600, placeholder: 'A note to go with it', 'aria-label': 'Note to the player' });
    const say = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite' });
    const go = el('button', { type: 'submit', class: 'console-primary' }, 'Give the set');
    const form = el('form', { class: 'console-reply', submit: async (e) => {
      e.preventDefault();
      if (!files.files.length) { say.textContent = 'Choose at least one drawing.'; return; }
      go.disabled = true;
      say.textContent = 'Sending';
      try {
        const pieces = await Promise.all([...files.files].map(async (f) => ({ svg: await f.text() })));
        const r = await api.call('admin/clothing/gifts', { player: who.value, title: title.value, note: note.value, pieces });
        say.textContent = `${r.player.name} has ${pieces.length === 1 ? 'it' : `all ${pieces.length}`}. They see it the next time they open the game.`;
        form.reset();
        load(true);
      } catch (err) { say.textContent = err.message; }
      go.disabled = false;
    } }, who, title, files, note, el('div', { class: 'console-reply-foot' }, say, go));
    return form;
  }

  async function act(r, body) {
    if (busy) return;
    busy = true;
    status.textContent = 'Sending';
    try {
      await api.call(`admin/clothing/requests/${r.id}`, body);
      status.textContent = body.act === 'send' ? `Sent to ${r.character}.` : body.act === 'withdraw' ? `Taken back from ${r.character}.` : `${r.character} has your answer.`;
      open = 0;
    } catch (err) { status.textContent = err.message; }
    busy = false;
    if (!open) load(true);
  }

  function reply(r) {
    const file = el('input', { type: 'file', accept: '.svg,image/svg+xml', 'aria-label': 'The drawing (SVG)' });
    const note = el('textarea', { maxlength: 600, 'aria-label': 'Note to the player', placeholder: 'A note to go with it' });
    const started = r.lines.some((l) => l.kind === 'piece');
    return el('form', { class: 'console-reply', submit: async (e) => {
      e.preventDefault();
      const svg = await file.files?.[0]?.text();
      if (!svg) { status.textContent = 'Choose the SVG file first.'; return; }
      act(r, { act: 'send', svg, note: note.value });
    } }, file, note, el('div', { class: 'console-reply-foot' },
      r.gift ? el('button', { type: 'button', click: () => act(r, { act: 'withdraw' }) }, 'Take the set back') : started ? el('span') : el('button', { type: 'button', click: () => { if (note.value.trim()) act(r, { act: 'decline', note: note.value }); else status.textContent = 'Say why in the note first.'; } }, 'Can\'t make this'),
      el('button', { type: 'submit', class: 'console-primary' }, 'Send version')));
  }

  function look(id) {
    api.call(`clothing/made/${id}`).then((p) => {
      const url = URL.createObjectURL(new Blob([p.svg], { type: 'text/plain' }));
      const a = el('a', { href: url, download: `made-${id}.svg` });
      a.click();
      setTimeout(() => URL.revokeObjectURL(url), 5000);
    }).catch((err) => { status.textContent = err.message; });
  }

  function render() {
    list.replaceChildren(...rows.map((r) => el('li', { style: 'display: block; padding: 14px 0; border-top: 1px solid var(--row-line)', 'data-made-request': r.id, 'data-made-state': r.state },
      el('div', { class: 'console-draft-main' },
        el('b', { text: r.character || 'A player' }), el('span', { class: 'console-sub', text: ` #${r.player}. ${stateWords(r)}${r.title ? `: ${r.title}` : ''}. Request ${r.id}.` }),
        lineWords(r.lines).map((l) => el('p', { style: 'white-space: pre-line; overflow-wrap: anywhere; margin: 6px 0 0' },
          el('span', { class: 'console-sub', text: `${l.who}, ${l.at} ` }), l.id ? el('button', { type: 'button', click: () => look(l.id) }, 'Download') : null, el('span', { text: l.text ? `\n${l.text}` : '' }))),
        open === r.id ? reply(r) : null),
      ['waiting', 'ready'].includes(r.state) && open !== r.id ? el('div', { class: 'console-reply-foot' }, el('button', { type: 'button', click: () => { open = r.id; render(); } }, 'Reply')) : null)));
    if (!rows.length) list.replaceChildren(el('li', { class: 'console-empty' }, 'Nobody has asked for anything yet.'));
    count.textContent = waitingCount(rows) || '';
  }

  async function load(keep = false) {
    if (open || busy) return;
    try {
      rows = (await api.call('admin/clothing/requests'))?.requests || [];
      if (!keep) status.textContent = '';
    } catch (err) { status.textContent = err.message; }
    render();
  }

  const showing = () => !panel.hidden && document.visibilityState !== 'hidden';
  let timer = 0;
  const wake = () => {
    clearInterval(timer);
    if (!showing()) return;
    load();
    timer = setInterval(() => { if (showing()) load(); }, POLL_MS);
  };
  new MutationObserver(wake).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  document.addEventListener('visibilitychange', wake);
  wake();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
