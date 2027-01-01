/**
 * The console's Fireworks card (src/AdminFireworks.php, groddle-afternoon-server new_ur.go):
 * fires a Happy New Ur style fireworks and sparkle show for everyone online at once.
 * Sits on the Players tab right below the Night sky card.
 */

export const FIREWORKS_CONFIRM = 'Fire fireworks and sparkles now for everyone online?';

function el(tag, attrs = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'text') n.textContent = String(v);
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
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
  async function call(path, { method = 'POST', body } = {}, retried = false) {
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
  if (!panel || panel.querySelector('[data-console-fireworks]')) return;
  const api = createApi();
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-fireworks-status': '' });
  const btn = el('button', { type: 'button', class: 'console-primary', 'data-console-fireworks-press': 'all' }, 'Fireworks now (everyone online)');
  let busy = false;
  btn.addEventListener('click', async () => {
    if (busy) return;
    if (!globalThis.confirm?.(FIREWORKS_CONFIRM)) return;
    busy = true;
    btn.disabled = true;
    try {
      const r = await api.call('fireworks', { method: 'POST', body: { scope: 'all', party: true } });
      status.textContent = r.text || '';
    } catch (err) {
      status.textContent = err.message;
    }
    busy = false;
    btn.disabled = false;
  });
  const section = el('section', { class: 'console-panel console-fireworks', 'aria-labelledby': 'console-fireworks-title', 'data-console-fireworks': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-fireworks-title' }, 'Fireworks'),
      el('p', { class: 'console-hint' }, 'Set off sparkles and fireworks for everyone online right now, or use /fireworks in Local chat for one street (/fireworks all for everyone).')),
    el('div', { class: 'console-reply-foot' }, btn),
    status);
  const cols = panel.querySelectorAll('.console-col');
  const col = cols[cols.length - 1] || panel;
  const sky = col.querySelector('[data-console-sky]');
  const bans = col.querySelector('.console-bans');
  if (sky && sky.nextSibling) col.insertBefore(section, sky.nextSibling);
  else col.insertBefore(section, bans || null);
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
