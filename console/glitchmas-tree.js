/**
 * The console's Glitchmas Tree card (G1375; src/AdminGlitchmasTree.php, the realtime server's glitchmas_tree.go,
 * the game's js/glitchmas-tree.js). Ours: Glitch never had a town tree. The server sets the tree out on Groddle
 * Forest Junction each Glitchmas (December 12 to January 3), sized once from yesterday's players; this card says
 * how it stands (phase, bulbs, helpers, size) and has three presses: a size (0.5x to 2x, only before anything is
 * in), Set it out now (a missed timer) and Start again (its row and Global lines cleared; keepsakes already given
 * stay given). Each press is one line in the Activity log (kind xmas_tree, console.js xmasTreeLogWords).
 *
 * It sits on the Players tab beside the Night sky panel, its own module with its own REST nonce (as sky.js).
 * GET admin/glitchmas-tree every POLL_MS while the Players tab shows.
 */

export const POLL_MS = 30000;
export const SIZES = Object.freeze([0.5, 0.75, 1, 1.5, 2]);
export const BULBS = 66;

/** PURE: how the tree stands, in a line or two (the GET's answer). */
export function treeWords(s) {
  if (!s || s.server !== 'up') return 'The realtime server is not answering.';
  if (!s.enabled) return 'The Glitchmas Tree is held back on this server (-glitchmas-tree=false).';
  if (!s.season) return 'It is not Glitchmas: the tree is set out on December 12 at midnight Ur time.';
  if (!s.job) return 'It is Glitchmas but no tree stands. Set it out now.';
  const size = `${s.scale}x`;
  const helped = `${s.helpers} ${s.helpers === 1 ? 'helper' : 'helpers'}`;
  if (s.done) return `${s.job}: lit, with ${helped}. Size ${size}.`;
  const waiting = s.ready && s.ready > Date.now() ? ' (waiting a Groddle day before this phase opens)' : '';
  const bulbs = s.phase >= 3 ? `, ${s.bulbs} of ${BULBS} bulbs` : '';
  return `${s.job}: phase ${s.phase} of ${s.phases}${waiting}${bulbs}, ${helped}. Size ${size}${s.scalable ? ' (can still be changed)' : ''}.`;
}

/** PURE: a press's answer in words. */
export function pressWords(op, r) {
  switch (r?.delivery) {
    case 'live':
      return op === 'scale' ? `Sized ${r.scale}x.` : op === 'spawn' ? 'The tree is out.' : 'Started again from the empty site.';
    case 'started':
      return 'Too late to resize: someone has already put something in.';
    case 'held':
      return 'The tree is held back on this server.';
    case 'closed':
      return 'It is not Glitchmas on the server\'s calendar.';
    case 'none':
      return 'No tree stands this season.';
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
  if (!panel || panel.querySelector('[data-console-xmas]')) return;
  const api = createApi();
  const line = el('p', { class: 'console-quote', 'data-console-xmas-line': '' }, 'Asking the server.');
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-xmas-status': '' });
  const size = el('select', { 'aria-label': 'Size', 'data-console-xmas-size': '' });
  for (const s of SIZES) size.append(el('option', { value: String(s), text: `${s}x` }));
  size.value = '1';
  const sizeBtn = el('button', { type: 'button', 'data-console-xmas-press': 'scale' }, 'Set the size');
  const spawnBtn = el('button', { type: 'button', class: 'console-primary', 'data-console-xmas-press': 'spawn' }, 'Set it out now');
  const resetBtn = el('button', { type: 'button', 'data-console-xmas-press': 'reset' }, 'Start again');
  const row = el('div', { class: 'console-reply-foot console-sky-buttons' }, size, sizeBtn, spawnBtn, resetBtn);
  const section = el('section', { class: 'console-panel console-sky', 'aria-labelledby': 'console-xmas-title', 'data-console-xmas': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-xmas-title' }, 'Glitchmas Tree'),
      el('p', { class: 'console-hint' }, 'The town tree on Groddle Forest Junction: set out each December 12, sized from yesterday\'s players (20 is 1x), lit when the 66th Bulb is strung, packed away after January 3. Every helper gets a felt Glitchmas Tree keepsake.')),
    line, row, status);
  const sky = panel.querySelector('[data-console-sky]');
  const cols = panel.querySelectorAll('.console-col');
  const col = sky?.parentElement || cols[cols.length - 1] || panel;
  col.insertBefore(section, sky ? sky.nextSibling : null);

  let last = null;
  let busy = false;

  function render() {
    line.textContent = treeWords(last);
    const up = last?.server === 'up' && last.enabled;
    sizeBtn.disabled = busy || !up || !last.scalable;
    size.disabled = sizeBtn.disabled;
    spawnBtn.disabled = busy || !up || !last.season || Boolean(last.job);
    resetBtn.disabled = busy || !up || !last.job;
    if (last?.scale && document.activeElement !== size) size.value = String(last.scale);
  }

  async function load() {
    try {
      last = await api.call('glitchmas-tree');
    } catch (err) {
      status.textContent = err.message;
    }
    render();
  }

  async function press(op) {
    if (busy) return;
    if (op === 'reset' && !globalThis.confirm?.('Start the Glitchmas Tree again from the empty site? Everything put in so far is lost (keepsakes already given stay given).')) return;
    busy = true;
    render();
    try {
      const body = op === 'scale' ? { op, scale: Number(size.value) } : { op };
      const r = await api.call('glitchmas-tree', { method: 'POST', body });
      status.textContent = pressWords(op, r);
      last = r;
    } catch (err) {
      status.textContent = err.message;
    }
    busy = false;
    await load();
  }
  sizeBtn.addEventListener('click', () => press('scale'));
  spawnBtn.addEventListener('click', () => press('spawn'));
  resetBtn.addEventListener('click', () => press('reset'));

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
