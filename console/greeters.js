/**
 * The console's Greeters panel (Austin 2026-11-28; src/AdminGreeters.php, src/Greeters.php): every player who
 * has opted in as a greeter, been rated or been barred, on the Players tab under the Night sky panel. Each row
 * names the player, whether they are a trainee or a full greeter (or out, or barred and why), their Great!s and
 * Meh.s, and offers Graduate (a trainee), Revoke (an opted-in greeter: the badge goes for 30 days) and Clear bar
 * (a barred one). Revoke asks first. Each press is one line in the Activity log (kind greeter,
 * console.js greeterLogWords).
 *
 * I922: under them, the chat helpers (src/ChatHelpers.php): Make a chat helper on a greeter's row, and the lines the
 * helpers have hidden, each with Show again and Delete, until an administrator has looked.
 *
 * Its own module beside console.js, with its own REST nonce (as sky.js). GET admin/greeters each time the Players
 * tab shows, and after each press.
 */

/** PURE: what a greeter row says: the status words and the counts. */
export function greeterStatus(row, now = Math.floor(Date.now() / 1000)) {
  if (!row) return '';
  const counts = `${row.great} Great!, ${row.meh} Meh.`;
  if (row.barredUntil > now) {
    const why = { blocked: 'blocked by a new player they greeted', reported: 'reported by a new player they greeted', meh: 'too many Meh.', admin: 'revoked here' }[row.barredWhy] || 'barred';
    const day = new Date(row.barredUntil * 1000).toLocaleDateString('en-US', { month: 'long', day: 'numeric', timeZone: 'UTC' });
    return `Barred until ${day} (${why}) · ${counts}`;
  }
  if (!row.opted) return `Not greeting now${row.graduated ? ' (graduated)' : ''} · ${counts}`;
  return `${row.seed ? 'Full greeter (Austin)' : row.graduated ? 'Full greeter' : 'Trainee'} · ${counts}`;
}

/** PURE: the presses a row offers: Graduate a trainee (or one who is out), Revoke an opted-in one, Clear a bar. */
export function greeterPresses(row, now = Math.floor(Date.now() / 1000)) {
  if (!row) return [];
  const out = [];
  const barred = row.barredUntil > now;
  if (!row.graduated && !barred) out.push({ op: 'graduate', label: 'Graduate', confirm: '' });
  if (row.opted && !row.seed) out.push({ op: 'revoke', label: 'Revoke', confirm: `Take ${row.name}'s Greeter Badge away? They can opt in again in 30 days, or when you clear the bar.` });
  if (barred) out.push({ op: 'clear', label: 'Clear bar', confirm: '' });
  return out;
}

/** PURE: what stands over the hidden lines. */
export function hiddenWords(n) {
  return n === 0 ? 'Nothing is hidden.' : n === 1 ? '1 line is waiting for you.' : `${n} lines are waiting for you.`;
}

function el(tag, attrs = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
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
  if (!panel || panel.querySelector('[data-console-greeters]')) return;
  const api = createApi();
  const list = el('ul', { class: 'console-greeters-list', 'data-console-greeters-list': '' });
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-greeters-status': '' }, 'Asking the site.');
  const section = el('section', { class: 'console-panel console-greeters', 'aria-labelledby': 'console-greeters-title', 'data-console-greeters': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-greeters-title' }, 'Greeters'),
      el('p', { class: 'console-hint' }, 'Players level 10 and up who finished the tutorial opt in from the game. Trainees are called to new players too and graduate after 3 Great! ratings, each new player counting once; 3 Meh. with fewer Great! than Meh., or a block or report from a new player they greeted, takes the badge for 30 days.')),
    list, status);
  const cols = panel.querySelectorAll('.console-col');
  const col = cols[cols.length - 1] || panel;
  const bans = col.querySelector('.console-bans');
  col.insertBefore(section, bans || null);

  // I922: the lines the chat helpers hid.
  const hiddenList = el('ul', { class: 'console-greeters-list', 'data-console-hidden-list': '' });
  const hiddenSaid = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-hidden-status': '' });
  section.after(el('section', { class: 'console-panel console-greeters', 'aria-labelledby': 'console-hidden-title', 'data-console-hidden': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-hidden-title' }, 'Hidden by chat helpers'),
      el('p', { class: 'console-hint' }, 'A chat helper is a greeter you choose above. They can hide a line in Global Chat, Live Help or the Trade Channel until you have looked, 10 an hour, and slow a channel to one line every 30 seconds for an hour. They cannot delete or ban.')),
    hiddenList, hiddenSaid));
  let helpers = new Set();

  let busy = false;

  function render(rows, now) {
    list.replaceChildren();
    if (!rows.length) {
      status.textContent = 'Nobody has opted in as a greeter yet.';
      return;
    }
    for (const row of rows) {
      const li = el('li', { 'data-console-greeter': row.id },
        el('strong', {}, row.name), document.createTextNode(` #${row.id} `),
        el('span', { class: 'console-sub' }, greeterStatus(row, now)));
      for (const p of greeterPresses(row, now)) {
        li.append(el('button', { type: 'button', 'data-console-greeter-press': p.op, disabled: busy, onclick: () => press(row, p) }, p.label));
      }
      const helps = helpers.has(row.id);
      if (row.opted || helps) {
        li.append(el('button', { type: 'button', 'data-console-greeter-helper': row.id, 'aria-pressed': String(helps), disabled: busy, onclick: () => send('chat-helpers', { player: row.id, on: !helps }, status) }, helps ? 'Stop as chat helper' : 'Make a chat helper'));
      }
      list.append(li);
    }
  }

  function renderHidden(rows) {
    hiddenList.replaceChildren(...rows.map((r) => el('li', { 'data-console-hidden-line': r.lid },
      el('strong', {}, r.author.name), document.createTextNode(` #${r.author.id} `),
      el('span', { class: 'console-sub' }, `${r.channel}${r.reply ? ', in a thread' : ''}, ${new Date(r.at * 1000).toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' })}, hidden by ${r.by.name}`),
      el('p', { class: 'console-board-body' }, r.text),
      el('button', { type: 'button', disabled: busy, 'data-console-hidden-press': 'show', onclick: () => send('chat-hidden', { lid: r.lid, op: 'show' }, hiddenSaid) }, 'Show again'),
      el('button', { type: 'button', disabled: busy, 'data-console-hidden-press': 'delete', onclick: () => send('chat-hidden', { lid: r.lid, op: 'delete' }, hiddenSaid) }, 'Delete'))));
    hiddenSaid.textContent = hiddenWords(rows.length);
    // The tab counts them, so they are seen from any tab.
    const count = document.querySelector('[data-console-hidden-count]');
    if (count) count.textContent = rows.length ? String(rows.length) : '';
  }

  async function send(path, body, said) {
    if (busy) return;
    busy = true;
    let text = '';
    try {
      text = (await api.call(path, { method: 'POST', body })).text || '';
    } catch (err) {
      text = err.message;
    }
    busy = false;
    await load();
    said.textContent = text;
  }

  async function loadHidden() {
    try {
      const chat = await api.call('chat-helpers');
      helpers = new Set((chat.helpers || []).map((h) => h.id));
      renderHidden(chat.hidden || []);
    } catch (err) {
      hiddenSaid.textContent = err.message;
    }
  }

  async function load() {
    await loadHidden();
    try {
      const data = await api.call('greeters');
      render(data.greeters || [], data.now);
      if (data.greeters?.length) status.textContent = '';
    } catch (err) {
      status.textContent = err.message;
    }
  }

  async function press(row, p) {
    if (busy) return;
    if (p.confirm && !globalThis.confirm?.(p.confirm)) return;
    busy = true;
    try {
      const r = await api.call('greeters', { method: 'POST', body: { player: row.id, op: p.op } });
      status.textContent = r.text || '';
    } catch (err) {
      status.textContent = err.message;
    }
    busy = false;
    const said = status.textContent;
    await load();
    status.textContent = said;
  }

  const wake = () => {
    if (!panel.hidden && document.visibilityState !== 'hidden') load();
  };
  new MutationObserver(wake).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  if (panel.hidden) loadHidden();
  wake();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
