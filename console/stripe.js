/**
 * The console's Stripe panel, in the Contribute tab under the ledger (Austin 2026-12-05: "On Console I should be able
 * to add Stripe test key pairs"; 2026-12-07: "I want live keys wired in this release"; src/AdminStripe.php over
 * src/StripeKeys.php and src/Supports.php):
 *
 * - Mode: Test or Live, named on the panel's head (Live in a warning tone) and on the supports list. Live is refused
 *   until the live publishable key, secret key and webhook signing secret are saved; the panel names the missing ones.
 *   Checkout and Manage support use the active mode's keys. In live mode, test payments never reach the ledger.
 * - The switch (Austin 2026-12-06, off by default): support through the site, the chooser and the Contribute page's
 *   Support, shows only with keys ready AND the switch on. Off, the chooser is the site's 404 and Support goes to
 *   GitHub Sponsors; the webhook and Manage support keep working for supporters already there.
 * - Keys, two sets (Test keys, Live keys): the publishable key (pk_test_ / pk_live_), the secret key (sk_ or rk_ of
 *   the set's mode) and the webhook signing secret (whsec_), each in a password box; a blank box keeps the saved key.
 *   A key of the other mode is refused here and by the site. Once saved a key never comes back: the panel shows
 *   "sk_live_…4242", when it was set, and whether it is sealed at rest. Remove a set's webhook secret alone, or the
 *   set. Test connection asks Stripe for the balance with that set's key.
 * - Webhook: the address to give Stripe, one endpoint in each mode with its own signing secret (or
 *   `stripe listen --forward-to` locally).
 * - Settings: Stripe's Customer Portal login link for supporters who gave without signing in, and a line saying
 *   every payment goes on the Contribute ledger (Austin 2026-12-06; no toggle: automatic, owed until the import).
 * - Recent supports: amount, one time or monthly, status, date, and the Stripe dashboard link. Never a card detail
 *   (the site has none). No "named" column: support names no one, on the site or the ledger (Austin 2026-12-06:
 *   support gives nothing back).
 *
 * Its own module beside contribute.js, with its own REST nonce; GET admin/stripe the first time the tab shows.
 */

/** PURE: cents as the console writes them: $5, $7.50. */
export function money(cents) {
  const n = Math.round(Number(cents) || 0);
  const abs = Math.abs(n);
  const body = abs % 100 ? (abs / 100).toFixed(2) : String(abs / 100);
  return `${n < 0 ? '−' : ''}$${body.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;
}

/** The refusal for a live key in the test boxes (the site's StripeKeys::LIVE says the same). */
export const LIVE = 'That is a live key: paste it in the Live keys boxes.';

/** The refusal for a test key in the live boxes (StripeKeys::TEST). */
export const TEST = 'That is a test key: paste it in the Test keys boxes.';

/** The Stripe events the site handles, for the webhook endpoint (StripeWebhook, Supports::handleEvent). */
export const EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'invoice.paid', 'customer.subscription.updated', 'customer.subscription.deleted'];

/** PURE: what is wrong with a key typed into a box of a set ('' when it looks right or the box is empty): the site checks again. */
export function keyProblem(field, value, mode = 'test') {
  const v = String(value || '').trim();
  if (!v) return '';
  const m = mode === 'live' ? 'live' : 'test';
  if (m === 'test' && /^(pk|sk|rk)_live_/.test(v)) return LIVE;
  if (m === 'live' && /^(pk|sk|rk)_test_/.test(v)) return TEST;
  const ok = { publishable: new RegExp(`^pk_${m}_[A-Za-z0-9]{16,240}$`), secret: new RegExp(`^(sk|rk)_${m}_[A-Za-z0-9]{16,240}$`), webhook: /^whsec_[A-Za-z0-9+/=]{16,200}$/ }[field];
  if (ok && ok.test(v)) return '';
  return { publishable: `The publishable key starts pk_${m}_.`, secret: `The secret key starts sk_${m}_ (or rk_${m}_).`, webhook: 'The webhook signing secret starts whsec_.' }[field] || 'Not a Stripe key.';
}

/** PURE: a mode's name as the panel shows it. */
export function modeName(mode) {
  return mode === 'live' ? 'Live mode' : 'Test mode';
}

/** PURE: what live mode still needs, in words ('' when nothing). */
export function missingWords(missing) {
  const names = { publishable: 'the live publishable key', secret: 'the live secret key', webhook: 'the live webhook signing secret' };
  const w = (missing || []).map((f) => names[f] || f);
  if (!w.length) return '';
  return `Live mode needs ${w.length > 1 ? `${w.slice(0, -1).join(', ')} and ${w[w.length - 1]}` : w[0]} saved first.`;
}

/** PURE: the Stripe CLI line that forwards test webhooks to this site. */
export function listenCommand(url) {
  return `stripe listen --forward-to ${url}`;
}

/** PURE: what happens to payments on the Contribute ledger, before and after the ledger's import. */
export function ledgerWords(imported) {
  return imported
    ? 'Every payment is added to the Contribute ledger as "Stripe (one time)" or "Stripe (monthly)", without the supporter\'s name.'
    : 'Every payment is added to the Contribute ledger when the ledger is imported (above). Payments that come in before then are added at the import.';
}

/** PURE: the switch's state in words: what the site shows now. */
export function switchWords(enabled, ready) {
  if (enabled && ready) return 'On: the Contribute page\'s Support opens the chooser.';
  if (enabled) return 'On, but waiting for keys: save the active mode\'s publishable and secret key below.';
  return 'Off: the chooser is hidden (the site\'s 404) and the Contribute page\'s Support goes to GitHub Sponsors. The webhook and Manage support keep working for supporters already there.';
}

/** PURE: a support's status in words. */
export function statusWords(s) {
  if (s.status === 'active' && s.cancelAtEnd) return 'active, ends this month';
  return ({ open: 'at Checkout', failed: 'did not start', paid: 'paid', processing: 'being confirmed', canceled: 'cancelled', past_due: 'payment due', expired: 'left unfinished' })[s.status] || String(s.status || '').replace(/_/g, ' ');
}

/** PURE: a support's row as words: [date, mode, amount, how often, status, who, paid so far]. */
export function supportCells(s) {
  return [
    String(s.created || '').slice(0, 10),
    s.live ? 'live' : 'test',
    money(s.cents),
    s.kind === 'month' ? 'monthly' : 'one time',
    statusWords(s),
    s.signedIn ? (s.name || 'a player') : 'not signed in',
    s.payments ? `${money(s.paidCents)} (${s.payments})` : '',
  ];
}

/** PURE: a Unix time as a short day and time. */
export function when(t) {
  if (!t) return '';
  return new Date(t * 1000).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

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
  async function call(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await fresh();
    const r = await fetch(`/wp-json/groddle/v1/admin/stripe${path}`, {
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

function field(words, input, cls = '') {
  return el('label', { class: `ctb-field${cls ? ` ${cls}` : ''}` }, el('span', { text: words }), input);
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="contribute"]');
  if (!panel || panel.querySelector('[data-cst]')) return;
  const api = createApi();
  let state = null;
  let busy = false;

  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-cst-status': '' }, 'Asking the site.');
  const switchBox = el('div', { class: 'cst-switch', 'data-cst-switch': '' });
  const modeBox = el('div', { class: 'cst-switch cst-modebox', 'data-cst-modebox': '' });
  const badge = el('span', { class: 'cst-mode', 'data-cst-mode': '', text: 'Test mode' });
  const listBadge = el('span', { class: 'cst-mode', 'data-cst-list-mode': '', text: 'Test mode' });
  const keysBox = el('div', { 'data-cst-keys': '' });
  const hookBox = el('div', { 'data-cst-webhook': '' });
  const settingsBox = el('div', { 'data-cst-settings': '' });
  const supportsBox = el('div', { 'data-cst-supports': '' });

  panel.append(
    el('section', { class: 'console-panel ctb cst', 'aria-labelledby': 'cst-title', 'data-cst': '' },
      el('div', { class: 'console-panel-head' }, el('h2', { id: 'cst-title' }, 'Stripe'), badge, status),
      el('p', { class: 'console-hint' }, 'One-time and monthly support through Stripe Checkout. With the active mode\'s keys saved and the switch on, the Contribute page\'s Support opens ',
        el('a', { href: '/contribute/support/', target: '_blank', rel: 'noopener' }, 'the chooser'), '.'),
      modeBox, switchBox, keysBox, hookBox, settingsBox),
    el('section', { class: 'console-panel ctb cst', 'aria-labelledby': 'cst-supports-title' },
      el('div', { class: 'console-panel-head' }, el('h2', { id: 'cst-supports-title' }, 'Recent supports'), listBadge), supportsBox));

  const say = (text, bad = false) => {
    status.textContent = text;
    status.classList.toggle('ctb-bad', bad);
  };

  async function run(path, opts, okText) {
    if (busy) return null;
    busy = true;
    panel.classList.add('hz-loading');
    try {
      const next = await api.call(path, opts);
      state = next;
      say(next.text || okText || 'Saved.', next.ok === false);
      draw();
      return next;
    } catch (err) {
      say(err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.'), true);
      return null;
    } finally {
      busy = false;
      panel.classList.remove('hz-loading');
    }
  }

  function drawSwitch() {
    const ready = !!state.keys.ready;
    const on = el('input', { type: 'checkbox', role: 'switch', 'data-cst-enabled': '', checked: !!state.enabled, disabled: !ready && !state.enabled });
    on.addEventListener('change', () => run('/settings', { method: 'PUT', body: { enabled: on.checked } }));
    switchBox.replaceChildren(
      el('label', { class: 'cst-check cst-switch-row' }, on, el('span', {}, el('b', { text: 'Take support on the site' }), ' (the chooser and the Contribute page\'s Support)')),
      el('p', { class: `console-hint cst-switch-state${state.enabled && ready ? ' cst-on' : ''}`, 'data-cst-switch-state': '', text: switchWords(!!state.enabled, ready) }),
      ...(!ready && !state.enabled ? [el('p', { class: 'console-hint', text: `Save a ${state.mode === 'live' ? 'live' : 'test'} publishable and secret key first.` })] : []));
  }

  function drawMode() {
    const live = state.mode === 'live';
    for (const b of [badge, listBadge]) {
      b.textContent = modeName(state.mode);
      b.classList.toggle('cst-live', live);
    }
    const missing = state.keys.liveMissing || [];
    const pick = (mode, words) => {
      const r = el('input', { type: 'radio', name: 'cst-mode', value: mode, checked: state.mode === mode, 'data-cst-mode-pick': mode });
      r.addEventListener('change', () => {
        if (!r.checked) return;
        if (mode === 'live' && !window.confirm('Switch to Live mode? Checkout then takes real payments' + (state.enabled ? '.' : ' once support is switched on.'))) { draw(); return; }
        run('/mode', { method: 'PUT', body: { mode } }).then((done) => { if (!done) draw(); });
      });
      return el('label', { class: `cst-check${mode === 'live' ? ' cst-live-pick' : ''}` }, r, el('span', {}, el('b', { text: modeName(mode) }), ` ${words}`));
    };
    modeBox.classList.toggle('cst-live', live);
    modeBox.replaceChildren(
      el('p', { class: 'cst-modeline', 'data-cst-mode-line': '' }, el('b', { text: live ? 'Live mode is on: Checkout takes real payments.' : 'Test mode is on: no real money moves.' })),
      el('div', { class: 'cst-modes', role: 'radiogroup', 'aria-label': 'Stripe mode' },
        pick('test', '(test keys, the test card, no real money)'),
        pick('live', '(live keys, real payments)')),
      ...(missing.length ? [el('p', { class: 'console-hint', 'data-cst-live-missing': '', text: missingWords(missing) })] : []),
      el('p', { class: 'console-hint', text: live
        ? 'Test payments that still come in (a test support left open) settle but are never added to the ledger and get no email.'
        : 'Test payments are added to the ledger while in test mode. Live mode adds live payments only.' }));
  }

  function drawSet(mode) {
    const k = state.keys.sets?.[mode] || (mode === state.mode ? state.keys : {});
    const live = mode === 'live';
    const m = live ? 'live' : 'test';
    const box = el('div', { class: `cst-set${live ? ' cst-set-live' : ''}`, 'data-cst-set': mode });
    box.append(el('h3', { class: 'cst-sub', text: live ? 'Live keys' : 'Test keys' }));
    const line = (label, value, at) => el('li', {}, el('b', { text: `${label}: ` }), el('code', { text: value || 'not set' }), at ? el('span', { class: 'console-hint', text: ` set ${when(at)}` }) : null);
    box.append(el('ul', { class: 'cst-keys', 'data-cst-saved': mode },
      line('Publishable key', k.publishable, k.setAt),
      line('Secret key', k.secret, k.setAt),
      line('Webhook signing secret', k.webhook, k.webhookSetAt)));
    const notes = [];
    if (k.secret && !k.opens) notes.push('The saved secret can\'t be opened (the site\'s wp-config keys changed): add the keys again.');
    if (k.secret || k.webhook) notes.push(k.sealed ? 'Secrets are sealed at rest with a key from wp-config.php.' : 'Secrets are stored as typed: this site has no SECURE_AUTH_KEY to seal them with.');
    else if (k.sealing === false) notes.push('This site has no SECURE_AUTH_KEY, so saved secrets would be stored as typed.');
    for (const n of notes) box.append(el('p', { class: 'console-hint', text: n }));

    const input = (name, placeholder) => el('input', { type: 'password', autocomplete: 'off', spellcheck: 'false', placeholder, 'data-cst-key': name });
    const pk = input('publishable', k.publishable ? 'Keep the saved key' : `pk_${m}_...`);
    const sk = input('secret', k.secret ? 'Keep the saved key' : `sk_${m}_... or rk_${m}_...`);
    const wh = input('webhook', k.webhook ? 'Keep the saved secret' : (live ? 'whsec_... (needed for live)' : 'whsec_... (optional)'));
    const form = el('form', { class: 'ctb-form', 'data-cst-form': mode },
      field('Publishable key', pk, 'ctb-wide'), field('Secret key', sk, 'ctb-wide'), field('Webhook signing secret', wh, 'ctb-wide'),
      el('div', { class: 'ctb-buttons' }, el('button', { type: 'submit', class: 'console-primary' }, k.publishable || k.secret ? 'Replace' : `Save ${m} keys`)),
      el('p', { class: 'console-hint', text: `From Stripe's dashboard in ${m} mode (Developers, API keys; the signing secret from the ${m} webhook endpoint). A blank box keeps the saved key. Saved keys are never shown again.` }));
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = { mode, publishable: pk.value.trim(), secret: sk.value.trim(), webhook: wh.value.trim() };
      for (const f of ['publishable', 'secret', 'webhook']) {
        const p = keyProblem(f, body[f], mode);
        if (p) { say(p, true); return; }
      }
      if (!body.publishable && !body.secret && !body.webhook) { say('Paste a key to save.', true); return; }
      const done = await run('/keys', { method: 'PUT', body });
      if (done) form.reset();
    });
    box.append(form);
    const lockedLive = live && state.mode === 'live';
    box.append(el('div', { class: 'ctb-buttons cst-acts' },
      el('button', { type: 'button', class: 'console-primary', 'data-cst-test': mode, disabled: !k.secret, onclick: () => run('/test', { method: 'POST', body: { mode } }) }, 'Test connection'),
      k.webhook ? el('button', { type: 'button', class: 'console-small', 'data-cst-remove-webhook': mode, disabled: lockedLive, onclick: () => {
        if (window.confirm(`Remove the ${m} webhook signing secret? ${m === 'test' ? 'Test payments still settle from the thanks page.' : ''}`)) run(`/keys?mode=${mode}&only=webhook`, { method: 'DELETE' });
      } }, 'Remove webhook secret') : null,
      k.publishable || k.secret ? el('button', { type: 'button', class: 'console-small console-danger', 'data-cst-remove': mode, disabled: lockedLive, onclick: () => {
        if (window.confirm(`Remove every ${m} key?${mode === state.mode ? ' The Contribute page goes back to GitHub Sponsors, and the webhook and Manage support stop for this mode.' : ''}`)) run(`/keys?mode=${mode}`, { method: 'DELETE' });
      } }, `Remove ${m} keys`) : null),
      ...(lockedLive ? [el('p', { class: 'console-hint', text: 'Switch to Test mode to remove live keys.' })] : []));
    return box;
  }

  function drawKeys() {
    keysBox.replaceChildren(drawSet('test'), drawSet('live'));
  }

  function drawWebhook() {
    hookBox.replaceChildren(
      el('h3', { class: 'cst-sub', text: 'Webhook' }),
      el('p', { class: 'console-hint', 'data-cst-events': '' }, `Stripe tells the site about payments here. Add this address as an endpoint in test mode and again in live mode (each gives its own whsec_ signing secret, saved with that mode's keys), with these events: ${EVENTS.join(', ')}.`),
      el('p', {}, el('code', { class: 'cst-url', 'data-cst-webhook-url': '', text: state.webhookUrl })),
      el('p', { class: 'console-hint' }, 'Locally, with the Stripe CLI: ', el('code', { text: listenCommand(state.webhookUrl) }), ' and save the whsec_ it prints. Without a webhook, payments still settle when the supporter lands on the thanks page.'));
  }

  function drawSettings() {
    settingsBox.replaceChildren(el('h3', { class: 'cst-sub', text: 'Settings' }));
    settingsBox.append(el('p', { class: 'console-hint', 'data-cst-gifts': '', text: ledgerWords(!!state.ledgerImported) }));
    const login = el('input', { type: 'url', value: state.portalLogin || '', placeholder: 'https://billing.stripe.com/p/login/test_...', 'data-cst-portal': '' });
    const form = el('form', { class: 'ctb-form' }, field('Customer Portal login link', login, 'ctb-wide'),
      el('div', { class: 'ctb-buttons' }, el('button', { type: 'submit' }, 'Save link')),
      el('p', { class: 'console-hint', text: 'Optional. Stripe\'s Settings, Billing, Customer portal gives a login link; the chooser shows it to supporters who paid without signing in, so they can manage a monthly support by email.' }));
    form.addEventListener('submit', (e) => { e.preventDefault(); run('/settings', { method: 'PUT', body: { portalLogin: login.value.trim() } }); });
    settingsBox.append(form);
  }

  function drawSupports() {
    supportsBox.replaceChildren();
    const list = state.supports || [];
    if (!list.length) { supportsBox.append(el('p', { class: 'console-empty', text: 'No supports yet.' })); return; }
    const body = el('tbody');
    for (const s of list) {
      const cells = supportCells(s);
      body.append(el('tr', { 'data-cst-support': String(s.id) },
        ...cells.map((c, i) => el('td', { class: i === 2 || i === 6 ? 'console-num' : (i === 1 && s.live ? 'cst-live-cell' : null), text: c })),
        el('td', {}, s.dashboard ? el('a', { href: s.dashboard, target: '_blank', rel: 'noopener' }, 'Stripe') : '')));
    }
    const head = ['Date', 'Mode', 'Amount', 'How often', 'Status', 'Supporter', 'Paid so far', ''];
    supportsBox.append(el('div', { class: 'ctb-table-wrap' }, el('table', { class: 'console-table ctb-table cst-table' },
      el('thead', {}, el('tr', {}, ...head.map((h, i) => el('th', { scope: 'col', class: i === 2 || i === 6 ? 'console-num' : null, text: h })))), body)));
  }

  function draw() {
    if (!state) return;
    drawMode();
    drawSwitch();
    drawKeys();
    drawWebhook();
    drawSettings();
    drawSupports();
  }

  async function load() {
    try {
      state = await api.call('');
      const m = state.mode === 'live' ? 'live' : 'test';
      say(state.offered ? `Support is on in ${m} mode: Checkout is open.` : state.keys.ready ? `${m === 'live' ? 'Live' : 'Test'} keys saved, support switched off: the Contribute page uses GitHub Sponsors.` : `No ${m} keys yet: the Contribute page uses GitHub Sponsors.`);
      draw();
    } catch (err) {
      say(err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.'), true);
    }
  }

  let loaded = false;
  const maybe = () => { if (!panel.hidden && !loaded) { loaded = true; load(); } };
  document.querySelector('[data-console-tab="contribute"]')?.addEventListener('click', () => setTimeout(maybe, 0));
  new MutationObserver(maybe).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  maybe();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
