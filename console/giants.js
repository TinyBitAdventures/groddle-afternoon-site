/**
 * The console's Speak as a Giant tab (I928; src/AdminGiantSays.php over admin/giant-says): pick one of the 11 Giants,
 * write a few words, see the screen players will get, and send it to everyone online, once every ten minutes at most.
 * Send asks first. In the game each player gets it when what they are doing is over (js/features/shrine-hint-feature.js).
 * /console/giants/ opens it.
 */

import { el } from './charts.js';

/** The Giants in the game's order, with their screen's name and colour (the game's js/giant-love.js GIANT_SCREEN). */
export const GIANTS = Object.freeze([
  ['alph', 'Alph', '#455637'], ['cosma', 'Cosma', '#3a475d'], ['friendly', 'Friendly', '#010b1c'], ['grendaline', 'Grendaline', '#053634'],
  ['humbaba', 'Humbaba', '#5f434a'], ['lem', 'Lem', '#476d57'], ['mab', 'Mab', '#4d5f43'], ['pot', 'Pot', '#32606e'],
  ['spriggan', 'Spriggan', '#44241c'], ['ti', 'Tii', '#2e3548'], ['zille', 'Zille', '#4e3e18'],
]);

/** The words' cap (AdminGiantSays::MAX). */
export const MAX = 140;

/** PURE: the words as they go out: one line, single spaces. */
export const plainWords = (s) => String(s ?? '').replace(/\s+/g, ' ').trim();

/** PURE: how many characters of the cap are left (an emoji is one or more, as the server counts). */
export const left = (s) => MAX - [...plainWords(s)].length;

/** PURE: a wait as words: 9:05. */
export const clock = (s) => `${Math.floor(Math.max(0, s) / 60)}:${String(Math.max(0, Math.floor(s)) % 60).padStart(2, '0')}`;

/** PURE: the line over the form: who is online and whether a Giant may speak. */
export function statusWords({ up, players, wait } = {}) {
  const who = !up ? 'The realtime server is not answering' : players === 1 ? '1 player online' : `${players ?? 0} players online`;
  return `${who}. ${wait > 0 ? `A Giant spoke a short while ago. The next may speak in ${clock(wait)}.` : up ? 'A Giant may speak now.' : 'Nothing can be sent right now.'}`;
}

/** PURE: what the last step asks. */
export const confirmWords = (name, players) => `${name} will say this to everyone online${players > 0 ? ` (${players === 1 ? '1 player' : `${players} players`})` : ''}, and to Global Chat. It cannot be taken back.`;

const portrait = (giant) => `/assets/sprites/giant-portraits/${giant}-cut.webp`;

function createApi() {
  let nonce = '';
  async function fresh() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = (await r.text()).trim();
    nonce = r.ok && /^[0-9a-f]{10}$/.test(t) ? t : '';
  }
  return async function call(body, retried = false) {
    if (!nonce) await fresh();
    const r = await fetch('/wp-json/groddle/v1/admin/giant-says', {
      method: body ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await r.json().catch(() => null);
    // A stale nonce is refused before anything is sent, so asking again never sends twice.
    if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      nonce = '';
      return call(body, true);
    }
    if (!r.ok) throw Object.assign(new Error(data?.message || 'That did not work.'), { status: r.status });
    return data;
  };
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="giants"]');
  if (!panel || panel.childElementCount) return;
  const api = createApi();
  const state = { giant: 'zille', up: null, players: 0, waitUntil: 0, asking: false, sending: false };
  const info = () => GIANTS.find(([id]) => id === state.giant);
  const waitNow = () => Math.max(0, Math.ceil((state.waitUntil - Date.now()) / 1000));

  const status = el('p', { class: 'console-sub', 'data-giants-status': '' }, 'Looking who is online…');
  const picks = GIANTS.map(([id, name, bg]) => el('label', { class: 'giants-pick', style: `--giant-bg:${bg}` },
    el('input', { type: 'radio', name: 'giants-giant', value: id, checked: id === state.giant, onchange: () => { state.giant = id; unask(); draw(); } }),
    el('img', { src: portrait(id), alt: '', loading: 'lazy', decoding: 'async' }),
    el('span', { text: name })));
  const words = el('textarea', { id: 'giants-words', rows: '2', autocomplete: 'off', 'aria-describedby': 'giants-left', placeholder: 'A few words', oninput: () => { unask(); draw(); } });
  const count = el('p', { class: 'console-sub giants-left', id: 'giants-left' });

  const pvArt = el('img', { alt: '', decoding: 'async' });
  const pvName = el('p', { class: 'giants-pv-name' });
  const pvWords = el('p', { class: 'giants-pv-words' });
  const preview = el('div', { class: 'giants-pv', role: 'group', 'aria-label': 'What players will see', 'data-giants-preview': '' }, pvArt, el('div', {}, pvName, pvWords));

  const send = el('button', { type: 'button', class: 'console-primary', 'data-giants-send': '', onclick: ask }, 'Send…');
  const sure = el('p', { id: 'giants-sure' });
  const yes = el('button', { type: 'button', class: 'console-primary', 'data-giants-yes': '', onclick: go }, 'Yes, send it');
  const no = el('button', { type: 'button', onclick: () => { unask(); draw(); send.focus(); } }, 'Not yet');
  const confirm = el('div', { class: 'giants-confirm', role: 'group', 'aria-labelledby': 'giants-sure', hidden: true }, sure, el('div', { class: 'giants-row' }, yes, no));
  const result = el('p', { class: 'giants-result', role: 'status', 'aria-live': 'polite', 'data-giants-result': '' });

  panel.append(el('section', { class: 'console-panel giants-panel', 'aria-labelledby': 'console-giants-title' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'console-giants-title' }, 'Speak as a Giant'), status),
    el('p', { class: 'console-hint' }, 'Everyone online sees the Giant\'s screen, each once their race, fight, talk, cooking or meditation is over. A click closes it. The words also go to Global Chat as one line. One message every ten minutes at most.'),
    el('fieldset', { class: 'giants-picks' }, el('legend', {}, 'Who speaks'), ...picks),
    el('div', { class: 'giants-cols' },
      el('div', { class: 'giants-words' }, el('label', { for: 'giants-words' }, 'The words'), words, count, el('div', { class: 'giants-row' }, send), confirm, result),
      el('div', {}, el('p', { class: 'giants-pv-title', 'aria-hidden': 'true' }, 'What players will see'), preview))));

  function unask() { state.asking = false; }

  function draw() {
    const [id, name, bg] = info();
    const said = plainWords(words.value);
    const over = left(words.value);
    count.textContent = over < 0 ? `${-over} too many` : `${over} left`;
    count.classList.toggle('is-over', over < 0);
    if (pvArt.dataset.giant !== id) { pvArt.dataset.giant = id; pvArt.src = portrait(id); }
    preview.style.setProperty('--giant-bg', bg);
    pvName.textContent = `${name} says...`;
    pvWords.textContent = said || 'Your words';
    pvWords.classList.toggle('is-empty', !said);
    const wait = waitNow();
    if (state.up !== null) status.textContent = statusWords({ up: state.up, players: state.players, wait });
    const may = Boolean(said) && over >= 0 && !wait && !state.sending && state.up === true;
    if (!may && !state.sending) unask();
    send.disabled = !may;
    send.hidden = state.asking;
    confirm.hidden = !state.asking;
    yes.disabled = no.disabled = state.sending;
    sure.textContent = confirmWords(name, state.players);
  }

  function ask() {
    result.textContent = '';
    state.asking = true;
    draw();
    yes.focus();
  }

  async function go() {
    if (state.sending || !state.asking) return;
    state.sending = true;
    draw();
    try {
      const r = await api({ giant: state.giant, text: plainWords(words.value) });
      result.textContent = r.text || '';
      state.waitUntil = Date.now() + (Number(r.wait) || 0) * 1000;
      if (r.delivery === 'live') words.value = '';
    } catch (err) {
      result.textContent = err?.status === 401 ? 'Signed out. Reload the page to sign in.' : err.message;
    }
    state.sending = false;
    unask();
    draw();
    words.focus();
  }

  async function look() {
    try {
      const r = await api();
      Object.assign(state, { up: r.up === true, players: Number(r.players) || 0, waitUntil: Date.now() + (Number(r.wait) || 0) * 1000 });
    } catch (err) {
      state.up = false;
      if (err?.status === 401) { status.textContent = 'Signed out. Reload the page to sign in.'; state.up = null; }
    }
    draw();
  }

  draw();
  let ticks = 0;
  // While the tab shows: the wait counts down each second, and who is online is asked for every half minute.
  setInterval(() => {
    if (panel.hidden || document.hidden) return;
    if (!state.sending && ticks++ % 30 === 0) look();
    else if (waitNow() > 0 || send.disabled) draw();
  }, 1000);
  const shown = () => { if (!panel.hidden) { ticks = 1; look(); } };
  new MutationObserver(shown).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  shown();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
