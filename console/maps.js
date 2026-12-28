/**
 * The console's Proposed for Ur card (#1551, Austin 2026-12-18 pick A; ours: Glitch had no player
 * maps). A player's shared map can be proposed for Ur by its maker (the map maker's Propose for Ur,
 * src/PlayerMaps.php propose); this card lists them from GET admin/maps/proposals (src/MapVotes.php)
 * with the map's Play link, its maker, votes and plays, and Accept / Decline. A press only records
 * the decision (POST admin/maps/proposals/{id}); linking a map into the world stays a manual step
 * with the builder CLI (tools/builder/cli.mjs link-world), never done from here. The maker sees the
 * decision in the map maker.
 *
 * It sits on the Builder tab (/console/drafts/) above the drafts, or on the Players tab when the
 * builder is off, its own module with its own REST nonce. GET every POLL_MS while its tab shows.
 * Player text (titles, names) goes in with textContent only.
 */

export const POLL_MS = 60000;

/** PURE: a proposal's state in words: "Waiting since <date>", "Accepted <date>", "Declined <date>". */
export function proposalState(p) {
  const day = (iso) => (typeof iso === 'string' && iso ? iso.slice(0, 10) : '');
  const state = p?.ur?.state;
  if (state === 'accepted') return `Accepted ${day(p.ur.decidedAt)}`.trim();
  if (state === 'declined') return `Declined ${day(p.ur.decidedAt)}`.trim();
  return `Waiting since ${day(p?.ur?.proposedAt)}`.trim();
}

/** PURE: the notes that matter before linking a map: not shared any more, archived, the maker no longer let in. */
export function proposalFlags(p) {
  const out = [];
  if (p?.archived) out.push('archived');
  else if (p && p.shared === false) out.push('no longer shared');
  if (p && p.ownerAllowed === false) out.push('maker no longer allowed to make maps');
  return out;
}

/** PURE: "3 votes, 12 plays". */
export function proposalCounts(p) {
  const n = (v, one, many) => `${Number(v) || 0} ${(Number(v) || 0) === 1 ? one : many}`;
  return `${n(p?.votes, 'vote', 'votes')}, ${n(p?.plays, 'play', 'plays')}`;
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
  const panel = document.querySelector('[data-console-tabpanel="builder"]') || document.querySelector('[data-console-tabpanel="players"]');
  if (!panel || panel.querySelector('[data-console-proposals]')) return;
  const api = createApi();
  const list = el('ul', { class: 'console-list', 'aria-label': 'Maps proposed for Ur', 'data-console-proposals-list': '' });
  const empty = el('p', { class: 'console-empty', 'data-console-proposals-empty': '', hidden: true }, 'No maps are proposed for Ur.');
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-console-proposals-status': '' });
  const count = el('span', { class: 'console-count', 'data-console-proposals-count': '' });
  const section = el('section', { class: 'console-panel console-proposals', 'aria-labelledby': 'console-proposals-title', 'data-console-proposals': '' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-proposals-title' }, 'Proposed for Ur ', count),
      el('p', { class: 'console-hint' }, 'Players\' shared maps their makers proposed for the world. Accept or Decline only records your decision and shows it to the maker. Linking a map into Ur stays your own step with tools/builder/cli.mjs link-world.')),
    list, empty, status);
  // On the Players tab (the builder is off on live) the panels stand in columns: beside the first one, wherever that is.
  const first = panel.querySelector('.console-panel');
  if (first) first.before(section); else panel.append(section);

  let rows = [];
  let busy = '';

  function row(p) {
    const state = p?.ur?.state || 'proposed';
    const flags = proposalFlags(p);
    const decideBtn = (decision, label, cls) => {
      const on = (decision === 'accept' && state === 'accepted') || (decision === 'decline' && state === 'declined');
      const b = el('button', { type: 'button', class: cls, 'aria-pressed': String(on), 'data-console-proposal-decide': decision, disabled: Boolean(busy) || on }, label);
      b.addEventListener('click', () => decide(p, decision));
      return b;
    };
    return el('li', { class: 'console-draft console-proposal', 'data-proposal': p.id, 'data-proposal-state': state },
      el('div', { class: 'console-draft-main' },
        el('a', { href: p.play, target: '_blank', rel: 'noopener', class: 'console-proposal-title', text: p.title || p.id }),
        el('span', { class: 'console-sub', text: ` by ${p.owner?.name || 'a player'} (#${Number(p.owner?.id) || 0})` }),
        el('div', { class: 'console-sub' },
          el('span', { text: `${proposalCounts(p)}. ${proposalState(p)}.` }),
          flags.length ? el('b', { class: 'console-proposal-flags', text: ` ${flags.join(', ')}.` }) : null,
          el('span', { text: ' ' }),
          el('a', { href: p.card, target: '_blank', rel: 'noopener', text: 'Card' }),
          el('span', { class: 'console-sub', text: ` Map id ${p.id}` }))),
      el('div', { class: 'console-reply-foot' },
        decideBtn('accept', 'Accept', 'console-primary'),
        decideBtn('decline', 'Decline', '')));
  }

  function render() {
    list.replaceChildren(...rows.map(row));
    empty.hidden = rows.length > 0;
    const waiting = rows.filter((p) => (p?.ur?.state || 'proposed') === 'proposed').length;
    count.textContent = waiting ? String(waiting) : '';
  }

  async function load() {
    try {
      const r = await api.call('maps/proposals');
      rows = Array.isArray(r?.proposals) ? r.proposals : [];
      status.textContent = '';
    } catch (err) {
      status.textContent = err.code === 'maps_disabled' ? 'The map maker is off on this site.' : err.message;
    }
    render();
  }

  async function decide(p, decision) {
    if (busy) return;
    busy = p.id;
    render();
    try {
      await api.call(`maps/proposals/${encodeURIComponent(p.id)}`, { method: 'POST', body: { decision } });
      status.textContent = `${p.title || p.id}: ${decision === 'accept' ? 'accepted' : 'declined'}. Nothing was linked; that is still link-world.`;
    } catch (err) {
      status.textContent = err.message;
    }
    busy = '';
    await load();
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
