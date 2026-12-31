/**
 * The console's Races tab (Austin 2026-12-31; src/AdminRaces.php over GET admin/races): how many races, rounds of
 * the Game of Crowns and cubimal races were played, by day and by course, and how they ended. Counts only: the
 * realtime server's record holds no player, so there is nobody to show here, and no chat. Days are UTC. Days from
 * before the record come from the site's credits (GET admin/races/older) in a table of their own, since the site
 * only knew the tickets spent, the ones sent back and the wins paid. Read only. /console/races/ opens it.
 */

import { fmt, el, createApi } from './charts.js';

/** The ranges (days), in the buttons' order. */
export const RANGES = Object.freeze([[7, '7 days'], [30, '30 days'], [90, '90 days']]);

/** How a race ended, in the columns' order: [key, column, what it means]. */
export const ENDS = Object.freeze([
  ['won', 'Finished', 'somebody won'],
  ['off', 'Called off', 'somebody left or never started, or the challenge was taken back'],
  ['nobody', 'Nobody came', 'nobody answered in time'],
]);

export const KIND_WORDS = Object.freeze({ race: 'Races', crowns: 'Game of Crowns rounds', cubimal: 'Cubimal races' });

const blank = () => ({ won: 0, off: 0, nobody: 0, asked: 0, far: 0, all: 0 });
function fold(into, r) {
  for (const k of ['won', 'off', 'nobody', 'asked', 'far']) into[k] += Number(r[k]) || 0;
  into.all += (Number(r.won) || 0) + (Number(r.off) || 0) + (Number(r.nobody) || 0);
}

/** PURE: the record's rows as { kinds: {race, crowns, cubimal}, courses: [...most first], days: [...newest first] }. */
export function sums(rows) {
  const kinds = { race: blank(), crowns: blank(), cubimal: blank() };
  const courses = new Map();
  const days = new Map();
  for (const r of Array.isArray(rows) ? rows : []) {
    if (!kinds[r.kind]) continue;
    fold(kinds[r.kind], r);
    if (!courses.has(r.course)) courses.set(r.course, { course: r.course, title: r.title || r.course, kind: r.kind, ...blank() });
    fold(courses.get(r.course), r);
    if (!days.has(r.day)) days.set(r.day, { day: r.day, race: blank(), crowns: blank(), cubimal: blank() });
    fold(days.get(r.day)[r.kind], r);
  }
  return {
    kinds,
    courses: [...courses.values()].sort((a, b) => b.all - a.all || a.title.localeCompare(b.title)),
    days: [...days.values()].sort((a, b) => (a.day < b.day ? 1 : -1)),
  };
}

/** PURE: the older days as [{day, tickets, back, begun, won, courses: 'Canyon Run 2, …'}], newest first. */
export function olderDays(data) {
  const days = new Map();
  const at = (day) => {
    if (!days.has(day)) days.set(day, { day, tickets: 0, back: 0, won: 0, parts: [] });
    return days.get(day);
  };
  for (const t of data?.tickets || []) {
    const d = at(t.day);
    d.tickets += t.used;
    d.parts.push([t.used, t.title]);
  }
  for (const p of data?.paid || []) {
    const d = at(p.day);
    d.back += p.back;
    d.won += p.won;
  }
  return [...days.values()].sort((a, b) => (a.day < b.day ? 1 : -1)).map(({ parts, ...d }) => ({
    ...d,
    begun: Math.max(0, d.tickets - d.back),
    courses: parts.sort((a, b) => b[0] - a[0]).map(([n, title]) => `${title} ${n}`).join(', '),
  }));
}

/** PURE: a UTC day in words ("Thu, Dec 31"). */
export function dayWords(day) {
  const t = Date.parse(`${day}T00:00:00Z`);
  return Number.isFinite(t) ? new Date(t).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' }) : String(day);
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="races"]');
  if (!panel || panel.querySelector('[data-races-body]')) return;
  const api = createApi();
  const state = { days: 30, data: null, older: null, turn: 0 };

  const status = el('p', { class: 'console-sub hz-status', role: 'status', 'aria-live': 'polite', 'data-races-status': '' });
  const rangeButtons = RANGES.map(([n, label]) => el('button', { type: 'button', class: 'console-small', 'data-races-days': String(n), 'aria-pressed': String(n === state.days), onclick: () => setDays(n) }, label));
  const body = el('div', { class: 'races-body', 'data-races-body': '' });
  const older = el('div', { class: 'races-older', 'data-races-older': '' });
  panel.append(el('section', { class: 'console-panel races-panel', 'aria-labelledby': 'console-races-title' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'console-races-title' }, 'Races'), status),
    el('p', { class: 'console-hint' }, 'Races between players, rounds of the Game of Crowns and cubimal races on the streets, by day (UTC) and by course. Counts only: no player is ever kept in this record.'),
    el('div', { class: 'hz-ranges', role: 'group', 'aria-label': 'Days' }, ...rangeButtons),
    body, older));

  const num = (n, cls = '') => el('td', { class: `races-n ${cls}${n ? '' : ' is-none'}`, text: fmt(n) });
  const th = (text, cls = '', title = null) => el('th', { scope: 'col', class: cls, title, text });
  /** How the ends share a row, as a bar; the numbers stand beside it, so it is not read out. */
  const bar = (r, most) => el('td', { class: 'races-bar-cell', 'aria-hidden': 'true' }, el('span', { class: 'races-bar', style: `width:${Math.max(3, Math.round((r.all / Math.max(1, most)) * 100))}%` },
    ...ENDS.filter(([k]) => r[k] > 0).map(([k]) => el('i', { class: `races-${k}`, style: `flex-grow:${r[k]}` }))));
  const table = (label, head, rows) => el('div', { class: 'races-table-wrap', role: 'region', 'aria-label': label, tabindex: '0' }, el('table', { class: 'console-table races-table' }, el('thead', {}, el('tr', {}, ...head)), el('tbody', {}, ...rows)));

  function tile(kind, k) {
    return el('div', { class: 'races-tile', 'data-races-kind': kind },
      el('p', { class: 'races-tile-name', text: KIND_WORDS[kind] }),
      el('p', { class: 'races-tile-n' }, el('b', { text: fmt(k.won) }), ' finished'),
      el('p', { class: 'console-sub', text: kind === 'cubimal' ? `${fmt(k.off)} picked up before the end` : `${fmt(k.off)} called off, ${fmt(k.nobody)} with nobody to play` }));
  }

  function draw() {
    for (const b of rangeButtons) b.setAttribute('aria-pressed', String(Number(b.dataset.racesDays) === state.days));
    const d = state.data;
    body.replaceChildren();
    if (!d || d.failed) return;
    if (!d.record) {
      status.textContent = '';
      body.append(el('p', { class: 'console-empty', 'data-races-norecord': '' }, 'The realtime server did not answer with its record. It may be down, or not updated yet.'));
      return;
    }
    const s = sums(d.rows);
    const asked = s.kinds.race.asked;
    status.textContent = `${fmt(s.kinds.race.won)} races finished in the last ${d.days} days. The record began ${dayWords(d.since)}.`;
    body.append(el('div', { class: 'races-tiles' }, ...Object.keys(KIND_WORDS).map((k) => tile(k, s.kinds[k]))));
    body.append(el('p', { class: 'console-hint', 'data-races-asked': '' }, asked
      ? `${fmt(asked)} ${asked === 1 ? 'challenge' : 'challenges'} asked everybody online, and ${fmt(s.kinds.race.far)} ${s.kinds.race.far === 1 ? 'was' : 'were'} taken by somebody on another street.`
      : 'No challenge asked everybody online in these days.'));
    if (!s.courses.length) {
      body.append(el('p', { class: 'console-empty' }, 'Nobody raced in these days.'));
      return;
    }
    const most = Math.max(...s.courses.map((c) => c.all));
    body.append(
      el('ul', { class: 'races-key', 'aria-label': 'What the columns count' }, ...ENDS.map(([k, label, words]) => el('li', {}, el('i', { class: `races-${k}`, 'aria-hidden': 'true' }), el('b', { text: label }), `: ${words}`))),
      el('h3', { text: 'By course' }),
      table('Races by course', [th('Course'), th('', 'races-bar-cell'), ...ENDS.map(([, label]) => th(label, 'races-n')), th('All', 'races-n')],
        s.courses.map((c) => el('tr', { 'data-races-course': c.course }, el('th', { scope: 'row', text: c.title }), bar(c, most), ...ENDS.map(([k]) => num(c[k])), num(c.all, 'races-all')))),
      el('h3', { text: 'By day' }),
      table('Races by day', [th('Day'), ...ENDS.map(([, label]) => th(`Races: ${label.toLowerCase()}`, 'races-n')), th('Asked everybody', 'races-n'), th('Crowns rounds', 'races-n', 'finished'), th('Cubimal races', 'races-n', 'finished')],
        s.days.map((x) => el('tr', { 'data-races-day': x.day }, el('th', { scope: 'row', text: dayWords(x.day) }), ...ENDS.map(([k]) => num(x.race[k])), num(x.race.asked), num(x.crowns.won), num(x.cubimal.won)))));
  }

  function drawOlder() {
    older.replaceChildren();
    const rows = olderDays(state.older);
    if (!rows.length) return;
    older.append(
      el('h3', {}, 'Before the record ', el('span', { class: 'console-chip', text: 'from credits' })),
      el('p', { class: 'console-hint' }, 'What the site\'s credits say about the days before the record: tickets spent on challenges, tickets sent back because no race began, and prizes paid to winners of races. The Game of Crowns pays its winners another way, so its games show as begun only.'),
      table('Races before the record, from credits', [th('Day'), th('Tickets spent', 'races-n'), th('Sent back', 'races-n'), th('Games begun', 'races-n'), th('Prizes paid', 'races-n'), th('Tickets')],
        rows.map((x) => el('tr', { 'data-races-old': x.day }, el('th', { scope: 'row', text: dayWords(x.day) }), num(x.tickets), num(x.back), num(x.begun), num(x.won), el('td', { class: 'races-courses', text: x.courses })))));
  }

  async function load() {
    const turn = ++state.turn;
    panel.classList.add('hz-loading');
    try {
      const data = await api.call(`admin/races?days=${state.days}`);
      if (turn !== state.turn) return;
      state.data = data;
      draw();
      const old = await api.call(`admin/races/older?days=${state.days}${data.since ? `&before=${data.since}` : ''}`).catch(() => null);
      if (turn !== state.turn) return;
      state.older = old;
      drawOlder();
    } catch (err) {
      if (turn !== state.turn) return;
      state.data = { failed: true };
      draw();
      status.textContent = err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.');
    } finally {
      if (turn === state.turn) panel.classList.remove('hz-loading');
    }
  }
  function setDays(n) {
    if (state.days === n && state.data && !state.data.failed) return;
    state.days = n;
    for (const b of rangeButtons) b.setAttribute('aria-pressed', String(Number(b.dataset.racesDays) === n));
    load();
  }

  let loaded = false;
  const maybe = () => { if (!panel.hidden && !loaded) { loaded = true; load(); } };
  // Its address (/console/races/) is console.js's: showTab writes it, and opening it shows this panel.
  document.querySelector('[data-console-tab="races"]')?.addEventListener('click', () => setTimeout(maybe, 0));
  new MutationObserver(maybe).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  maybe();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
