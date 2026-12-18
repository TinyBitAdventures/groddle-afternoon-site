/**
 * The console's Daily cleanups card (lane upkeep; src/AdminUpkeep.php, the realtime server's upkeep.go,
 * the game's js/upkeep.js). Ours: Glitch never had upkeep projects. Automatic cleanups run at 9 AM Eastern
 * on Mon, Wed, Fri, Sat (restored apartment towers in turn) and Sun, with Tue & Thu off. This card shows
 * the current cleanup and schedule status, lets an administrator pause or resume automatic starts, and lets
 * them start or force-start a cleanup now. Each press is one line in the Activity log (kind upkeep,
 * console.js upkeepLogWords).
 *
 * It sits on the Players tab right beside the Apartment towers card, its own module with its own REST nonce.
 * GET admin/upkeep every POLL_MS while the Players tab shows.
 */

export const POLL_MS = 30000;
export const SCHEDULE_NOTE = 'Mon, Wed, Fri, Sat (towers), Sun; Tue & Thu off';

export const UPKEEP_CHOICES = Object.freeze([
  ['', 'Auto (next scheduled)'],
  ['clean-gregarious', 'Gregarious Towers (tower)'],
  ['clean-sabudana', 'Sabudana Drama Towers (tower)'],
  ['clean-s01', 'Alpine Vista (Groddle Heights)'],
  ['clean-s02', 'Brunnan Bafflings (Alakol)'],
  ['clean-s03', 'Marylpole Mount (Groddle Meadow)'],
  ['clean-s04', 'Nandak Intention (Ilmenskie Deeps)'],
  ['clean-s05', 'Doon Way (Groddle Forest)'],
  ['clean-s06', 'Beesfast Heave (Groddle Heights)'],
  ['clean-s07', 'Simean Dims (Alakol)'],
  ['clean-s08', 'Peatland Moors (Shimla Mirch)'],
  ['clean-s09', 'Camsteeple Strat (Groddle Forest)'],
  ['clean-s10', 'Oktyabrya (Uralia)'],
  ['clean-s11', 'Northwest Passage (Groddle Forest)'],
  ['clean-s12', 'Fitadara Fry (Kalavana)'],
  ['clean-s13', 'Xhola Mades (Tamila)'],
  ['clean-s14', 'Mincedoathe Formation (Rasana)'],
  ['clean-s15', 'Ghara Gulley (Rasana)'],
  ['clean-s16', 'Hechey Track (Groddle Forest)'],
  ['clean-s17', 'Newcot Close (Groddle Heights)'],
  ['clean-s18', 'Tejj Trades (Tamila)'],
  ['clean-s19', 'Nandu Pitha (Kalavana)'],
  ['clean-s20', 'Karka Dakam (Rasana)'],
  ['clean-s21', 'Briarset Croft (Groddle Meadow)'],
  ['clean-s22', 'Tlemcen (Shimla Mirch)'],
  ['clean-s23', 'Bettano Testament (Muufo)'],
  ['clean-s24', 'Koita Clutter (Chakra Phool)'],
]);

/** PURE: how cleanups stand right now, in plain sentences (the GET's answer). */
export function upkeepWords(s) {
  if (!s || s.server !== 'up') return 'The realtime server is not answering.';
  const parts = [];
  if (s.job) {
    const name = s.label ? `Clean Up ${s.label} (${s.job})` : s.job;
    if (s.done) parts.push(`${name}: finished.`);
    else if (s.phases > 1) parts.push(`${name}: phase ${s.phase} of ${s.phases}, ${s.percent}% done.`);
    else parts.push(`${name}: ${s.percent}% done.`);
  } else {
    parts.push('No cleanup is running right now.');
  }
  if (s.paused) parts.push('Automatic mornings are paused.');
  else if (s.blocked) parts.push(`Automatic start ${s.blocked}.`);
  if (s.note) parts.push(`Last morning: ${s.note}.`);
  if (!s.paused && s.next > 0) {
    try {
      const when = new Intl.DateTimeFormat('en-US', {
        timeZone: 'America/New_York',
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
      }).format(new Date(s.next));
      parts.push(`Next scheduled: ${when} ET.`);
    } catch {
      // Ignore formatting failures in minimal test environments.
    }
  }
  return parts.join(' ');
}

/** PURE: a press's answer in words. */
export function pressWords(op, force, r) {
  switch (r?.delivery) {
    case 'live':
      if (op === 'pause') return 'Automatic daily cleanups are paused.';
      if (op === 'resume') return 'Automatic daily cleanups are resumed.';
      return r.label
        ? `${force ? 'Force-started' : 'Started'} Clean Up ${r.label} (${r.job}).`
        : `${force ? 'Force-started' : 'Started'} the cleanup.`;
    case 'blocked':
      return r.blocked ? `Could not start: ${r.blocked}. Use Force start to replace it.` : 'Could not start: another featured project is unfinished.';
    case 'unrest':
      return 'That apartment tower has not been restored yet.';
    case 'bad':
      return 'That cleanup could not be started.';
    case 'none':
      return 'Projects are not enabled on the realtime server.';
    default:
      return 'The realtime server did not answer.';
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

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="players"]');
  if (!panel || panel.querySelector('[data-console-upkeep]')) return;
  const api = createApi();
  const line = el('p', { class: 'console-quote', 'data-console-upkeep-line': '' }, 'Asking the server.');
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-upkeep-status': '' });
  const select = el('select', { 'aria-label': 'Cleanup to start', 'data-console-upkeep-job': '' });
  for (const [id, label] of UPKEEP_CHOICES) select.append(el('option', { value: id, text: label }));
  const toggleBtn = el('button', { type: 'button', 'data-console-upkeep-toggle': '' }, 'Pause');
  const startBtn = el('button', { type: 'button', class: 'console-primary', 'data-console-upkeep-start': '' }, 'Start now');
  const forceBtn = el('button', { type: 'button', class: 'console-danger', 'data-console-upkeep-force': '' }, 'Force start');
  const controls = el('div', { class: 'console-reply-foot console-sky-buttons' }, select, toggleBtn, startBtn, forceBtn);
  const section = el('section', { class: 'console-panel console-sky', 'aria-labelledby': 'console-upkeep-title', 'data-console-upkeep': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-upkeep-title' }, 'Daily cleanups'),
      el('p', { class: 'console-hint' }, `Schedule: ${SCHEDULE_NOTE}. Automatic starts run at 9 AM Eastern when no featured project is unfinished.`)),
    line, controls, status);
  const after = panel.querySelector('[data-console-apt]') || panel.querySelector('[data-console-xmas]') || panel.querySelector('[data-console-sky]');
  const cols = panel.querySelectorAll('.console-col');
  const col = after?.parentElement || cols[cols.length - 1] || panel;
  col.insertBefore(section, after ? after.nextSibling : null);

  let last = null;
  let busy = false;

  function render() {
    line.textContent = upkeepWords(last);
    const up = last?.server === 'up';
    toggleBtn.textContent = last?.paused ? 'Resume' : 'Pause';
    toggleBtn.disabled = busy || !up;
    select.disabled = busy || !up;
    startBtn.disabled = busy || !up || Boolean(last?.blocked);
    forceBtn.disabled = busy || !up;
  }

  async function load() {
    try {
      last = await api.call('upkeep');
    } catch (err) {
      status.textContent = err.message;
    }
    render();
  }

  async function press(op, force = false) {
    if (busy) return;
    const job = select.value;
    if (op === 'start' && force) {
      const target = select.options[select.selectedIndex]?.textContent || 'a cleanup';
      if (!globalThis.confirm?.(`Force start ${target}? This replaces the current featured cleanup if one is unfinished.`)) return;
    }
    busy = true;
    render();
    try {
      const body = op === 'start' ? { op, ...(job ? { job } : {}), ...(force ? { force: true } : {}) } : { op };
      const r = await api.call('upkeep', { method: 'POST', body });
      status.textContent = pressWords(op, force, r);
      last = r;
    } catch (err) {
      status.textContent = err.message;
    }
    busy = false;
    await load();
  }

  toggleBtn.addEventListener('click', () => press(last?.paused ? 'resume' : 'pause'));
  startBtn.addEventListener('click', () => press('start', false));
  forceBtn.addEventListener('click', () => press('start', true));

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
