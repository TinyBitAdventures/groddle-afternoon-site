/**
 * The console's Stuck tab (I390, report #1087; src/StuckPresses.php over GET admin/stuck). Online, the game's
 * "I'm stuck" (the Menu's row and /stuck) quietly records where the player was before it moved them: the street,
 * the exact place, a small picture of the street (other players and speech bubbles left out) and what the game
 * knew (build, screen, gravity, the last positions and speeds, the line under the feet). No ticket is made: the
 * presses gather here by street and spot (a 100 px square), most pressed first, each spot with its count, how
 * many players and its newest presses. Read only. /console/stuck/ opens it (console.js owns the address).
 */

import { fmt, el, createApi } from './charts.js';

/** admin/stuck's ranges (days), in the buttons' order. */
export const RANGES = Object.freeze([[7, '7 days'], [30, '30 days'], [90, '90 days']]);

/** What each move /stuck made reads as. */
export const PLAN_WORDS = Object.freeze({ arrival: 'back to the arrival', 'home-door': 'to the door at home', 'tower-door': 'to the tower door', 'quest-room': 'out of the quest room' });

/** PURE: a spot in words: "x 600 to 700, y 300 to 400". */
export function spotWords(spot, size = 100) {
  const x = Number(spot?.x) || 0;
  const y = Number(spot?.y) || 0;
  return `x ${x} to ${x + size}, y ${y} to ${y + size}`;
}

/** PURE: an ISO time as a short local date and time ("Dec 8, 14:05"). */
export function atWords(iso) {
  const t = Date.parse(iso || '');
  if (!Number.isFinite(t)) return '';
  return new Date(t).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

const n1 = (v) => (Number.isFinite(Number(v)) ? String(Math.round(Number(v) * 10) / 10) : '?');

/** PURE: the trail, newest last: "-1.8s 612,330 (0,-1.2) · ... ". */
export function trailWords(trail) {
  return (Array.isArray(trail) ? trail : []).map((s) => `${s.t != null ? `${n1(s.t / 1000)}s ` : ''}${n1(s.x)},${n1(s.y)} (${n1(s.vx)},${n1(s.vy)})${s.g === true ? ' ground' : s.g === false ? ' air' : ''}`).join(' · ');
}

/** PURE: a press's facts as [label, words] rows, in the order they are read. */
export function pressRows(p) {
  const c = p?.context || {};
  const s = p?.stuck || {};
  const u = s.under;
  const rows = [
    ['Place', `${n1(s.x ?? p?.x)}, ${n1(s.y ?? p?.y)}`],
    ['Speed', `${n1(s.vx)}, ${n1(s.vy)}${s.onGround === true ? ', on the ground' : s.onGround === false ? ', in the air' : ''}`],
    ['Gravity', `${s.gravity == null ? '?' : n1(s.gravity)}${s.physics?.length ? ` (${s.physics.join(', ')})` : ''}`],
    ['Under the feet', u && u.id ? `${u.id} at y ${n1(u.y)} (${n1(u.dy)} px below${u.perm != null ? `, perm ${u.perm}` : ''})` : 'no line'],
    ['Last positions', trailWords(s.trail) || '-'],
    ['Moved', PLAN_WORDS[p?.plan] || p?.plan || '?'],
    ['Build', c.build || '?'],
    ['Screen', c.screen || '?'],
  ];
  if (s.questRoom) rows.push(['Quest room', s.questRoom]);
  if (c.panels) rows.push(['Panels', c.panels]);
  if (c.gpu) rows.push(['Graphics', c.gpu]);
  if (c.agent) rows.push(['Browser', c.agent]);
  if (c.errors?.length) rows.push(['Errors', c.errors.join(' | ')]);
  return rows;
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="stuck"]');
  if (!panel || panel.querySelector('[data-stuck-list]')) return;
  const api = createApi();
  const state = { days: 30, data: null, loading: false };

  const status = el('p', { class: 'console-sub hz-status', role: 'status', 'aria-live': 'polite', 'data-stuck-status': '' });
  const rangeButtons = RANGES.map(([n, label]) => el('button', { type: 'button', class: 'console-small', 'data-stuck-days': String(n), 'aria-pressed': String(n === state.days), onclick: () => setDays(n) }, label));
  const list = el('div', { class: 'stuck-list', 'data-stuck-list': '' });
  const empty = el('p', { class: 'console-empty', hidden: true, 'data-stuck-empty': '' }, 'Nobody pressed I\'m stuck in this range.');
  panel.append(el('section', { class: 'console-panel stuck-panel', 'aria-labelledby': 'console-stuck-title' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-stuck-title' }, 'Stuck ', el('span', { class: 'console-count', 'data-stuck-count': '' })),
      status),
    el('p', { class: 'console-hint' }, 'Where players pressed I\'m stuck online, before the game moved them, grouped by street and spot. Each press keeps a small picture of the street (other players and chat left out) and what the game knew. No report is made; at most 10 a player a day.'),
    el('div', { class: 'hz-ranges', role: 'group', 'aria-label': 'Days' }, ...rangeButtons),
    empty, list));

  function press(p) {
    return el('li', { class: 'stuck-press', 'data-stuck-press': String(p.id) },
      el('p', { class: 'stuck-press-head' },
        el('b', { text: p.player?.name || '?' }), el('span', { class: 'console-sub', text: ` #${p.player?.id ?? '?'} · ${atWords(p.at)} · press ${p.id}` })),
      p.picture ? el('a', { href: p.picture.url, target: '_blank', rel: 'noopener', class: 'stuck-pic' },
        el('img', { src: p.picture.url, width: String(p.picture.width), height: String(p.picture.height), alt: `The street as ${p.player?.name || 'the player'} saw it before moving`, loading: 'lazy' })) : null,
      el('dl', { class: 'stuck-facts' }, ...pressRows(p).flatMap(([k, v]) => [el('dt', { text: k }), el('dd', { text: v })])));
  }

  function spot(s, open) {
    return el('details', { class: 'stuck-spot', 'data-stuck-spot': `${s.street}:${s.spot.x}:${s.spot.y}`, open },
      el('summary', { class: 'stuck-summary' },
        el('span', { class: 'stuck-street', text: s.streetName || s.street }),
        el('span', { class: 'console-sub', text: `${s.street} · ${spotWords(s.spot)}` }),
        el('span', { class: 'console-chip stuck-chip', text: `${fmt(s.count)} ${s.count === 1 ? 'press' : 'presses'}` }),
        el('span', { class: 'console-sub', text: `${fmt(s.players)} ${s.players === 1 ? 'player' : 'players'} · last ${atWords(s.lastAt)}` })),
      el('ul', { class: 'stuck-presses' }, ...(s.presses || []).map(press)));
  }

  function draw() {
    for (const b of rangeButtons) b.setAttribute('aria-pressed', String(Number(b.dataset.stuckDays) === state.days));
    const d = state.data;
    list.replaceChildren();
    if (!d || d.failed) return;
    const spots = d.spots || [];
    panel.querySelector('[data-stuck-count]').textContent = d.total ? String(d.total) : '';
    status.textContent = `${fmt(d.total || 0)} ${d.total === 1 ? 'press' : 'presses'} at ${fmt(spots.length)} ${spots.length === 1 ? 'spot' : 'spots'} in the last ${d.days} days`;
    empty.hidden = spots.length > 0;
    list.append(...spots.map((s, i) => spot(s, i < 3)));
  }

  async function load() {
    if (state.loading) return;
    state.loading = true;
    panel.classList.add('hz-loading');
    try {
      state.data = await api.call(`admin/stuck?days=${state.days}`);
    } catch (err) {
      state.data = { failed: true };
      status.textContent = err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.');
    } finally {
      state.loading = false;
      panel.classList.remove('hz-loading');
    }
    draw();
  }
  function setDays(n) {
    if (state.days === n && state.data) return;
    state.days = n;
    load();
  }

  let loaded = false;
  const maybe = () => { if (!panel.hidden && !loaded) { loaded = true; load(); } };
  // Its address (/console/stuck/) is console.js's: showTab writes it, and opening it shows this panel.
  document.querySelector('[data-console-tab="stuck"]')?.addEventListener('click', () => setTimeout(maybe, 0));
  new MutationObserver(maybe).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  maybe();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
