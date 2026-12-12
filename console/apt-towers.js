/**
 * The console's Apartment towers card (lane apttower; src/AdminAptTowers.php, the realtime server's apt_towers.go,
 * the game's js/apartment-tower-restore.js). Ours: Glitch never restored a street to an earlier look. Each tower's
 * restoration is a street project that ships dormant (Austin 2026-12-12: Glitchmas first). The card shows each
 * tower as dormant, running (its phase) or restored, and one press per tower: Start, which puts the project on the
 * tower's street and in its lobby for everyone online. It cannot be taken back, so it asks first. Each press is one
 * line in the Activity log (kind apt_tower, console.js aptTowerLogWords).
 *
 * It sits on the Players tab under the Glitchmas Tree card, its own module with its own REST nonce (as sky.js).
 * GET admin/apt-towers every POLL_MS while the Players tab shows.
 */

export const POLL_MS = 30000;

/** PURE: how one tower stands, in a line (a row of the GET's answer). */
export function towerWords(t) {
  if (!t || !t.state) return 'The realtime server is not answering.';
  if (t.state === 'dormant') return 'Dormant: players see the ruin and no project.';
  if (t.state === 'restored') return 'Restored: players see the clean tower and lobby.';
  const waiting = t.ready && t.ready > Date.now() ? ', waiting for the phase to open' : `, ${t.perc}% of this phase in`;
  return `Running: phase ${t.phase} of ${t.phases}${waiting}.`;
}

/** PURE: a press's answer in words. */
export function pressWords(name, r) {
  switch (r?.delivery) {
    case 'live':
      return `${name}: the restoration is on. Players there see its board now.`;
    case 'started':
      return `${name} was already started.`;
    default:
      return 'The realtime server did not answer. Nothing was started.';
  }
}

function el(tag, attrs = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'text') n.textContent = String(v);
    else n.setAttribute(k, v === true ? '' : String(v));
  }
  for (const k of kids) if (k != null) n.append(k);
  return n;
}

function createApi() {
  let nonce = '';
  async function fresh() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = (await r.text()).trim();
    nonce = r.ok && /^[0-9a-f]{10}$/.test(t) ? t : '';
  }
  async function call(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await fresh();
    const r = await fetch(`/wp-json/groddle/v1/admin/${path}`, {
      method, credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await r.json().catch(() => null);
    if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      nonce = '';
      return call(path, { method, body }, true);
    }
    if (!r.ok) throw Object.assign(new Error(data?.message || 'That did not work.'), { status: r.status, code: data?.code });
    return data;
  }
  return { call };
}

const NAMES = Object.freeze({ gregarious: 'Gregarious Towers', sabudana: 'Sabudana Drama Towers' });

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="players"]');
  if (!panel || panel.querySelector('[data-console-apt]')) return;
  const api = createApi();
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-apt-status': '' });
  const rows = {};
  const list = el('div', { 'data-console-apt-list': '' });
  for (const [id, name] of Object.entries(NAMES)) {
    const line = el('p', { class: 'console-quote', 'data-console-apt-line': id }, 'Asking the server.');
    const btn = el('button', { type: 'button', class: 'console-primary', 'data-console-apt-start': id }, `Start ${name}`);
    rows[id] = { line, btn, name };
    list.append(el('div', { 'data-console-apt-tower': id }, el('h3', { text: name }), line, el('div', { class: 'console-reply-foot console-sky-buttons' }, btn)));
  }
  const section = el('section', { class: 'console-panel console-sky', 'aria-labelledby': 'console-apt-title', 'data-console-apt': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-apt-title' }, 'Apartment towers'),
      el('p', { class: 'console-hint' }, 'Each tower stands as the old ruin until you start its restoration. Start puts a three-phase street project on the tower\'s street and in its lobby for everyone online. When it is done, the tower and its lobby are clean for everyone. It cannot be undone.')),
    list, status);
  const after = panel.querySelector('[data-console-xmas]') || panel.querySelector('[data-console-sky]');
  const cols = panel.querySelectorAll('.console-col');
  const col = after?.parentElement || cols[cols.length - 1] || panel;
  col.insertBefore(section, after ? after.nextSibling : null);

  let last = null;
  let busy = false;

  function render() {
    for (const [id, row] of Object.entries(rows)) {
      const t = last?.server === 'up' ? last.towers?.find((x) => x.tower === id) : null;
      row.line.textContent = towerWords(t);
      row.btn.disabled = busy || t?.state !== 'dormant';
    }
  }

  async function load() {
    try {
      last = await api.call('apt-towers');
    } catch (err) {
      status.textContent = err.message;
    }
    render();
  }

  async function press(id) {
    if (busy) return;
    const name = rows[id].name;
    if (!globalThis.confirm?.(`Start restoring ${name}? Its project goes up on its street and in its lobby for everyone online. This cannot be undone.`)) return;
    busy = true;
    render();
    try {
      const r = await api.call('apt-towers', { method: 'POST', body: { op: 'start', tower: id } });
      status.textContent = pressWords(name, r);
      last = r;
    } catch (err) {
      status.textContent = err.message;
    }
    busy = false;
    await load();
  }
  for (const [id, row] of Object.entries(rows)) row.btn.addEventListener('click', () => press(id));

  let poll = 0;
  const showing = () => !panel.hidden && document.visibilityState !== 'hidden';
  const wake = () => {
    if (showing()) {
      if (!poll) { load(); poll = setInterval(load, POLL_MS); }
    } else {
      clearInterval(poll);
      poll = 0;
    }
  };
  new MutationObserver(wake).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  document.addEventListener('visibilitychange', wake);
  wake();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
