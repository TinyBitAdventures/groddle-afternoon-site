/**
 * The console's Contribute tab (Austin 2026-12-03; src/AdminContribute.php over src/ContributeLedger.php): the
 * Contribute page's money ledger, kept in the database so a gift or a price shows on /contribute/ without a
 * deployment. Before the one-time import the tab shows data.json's ledger (the deployed game's) to read, and an
 * Import button; after it, plain forms:
 *
 * - Money in: add a gift (the day, where it came from, the amount), edit or delete one. Where it came from, never
 *   who: the source is a label like "GitHub Sponsors (one time)", and the form says not to type a sponsor's name.
 * - Recurring costs: add a cost (from a day this month or later), give one a new price from a day (added to its
 *   history: past months stay as they were charged), end one (not charged that day or after).
 *
 * Every change answers with the whole state, drawn again, and the site purges /contribute/ from the page cache.
 * Its own module beside console.js, with its own REST nonce (as greeters.js); its address /console/contribute/ is
 * console.js's (TAB_PATHS). GET admin/contribute the first time the tab shows.
 */

/** PURE: dollars as typed ("20", "$5.50", "1,200") to whole cents, or null when it is not an amount (more than two decimals, words). */
export function dollarsToCents(text) {
  const s = String(text ?? '').trim().replace(/^\$/, '').replace(/,/g, '').trim();
  if (!/^\d+(\.\d{1,2})?$/.test(s)) return null;
  const [whole, part = ''] = s.split('.');
  return Number(whole) * 100 + Number(part.padEnd(2, '0'));
}

/** PURE: cents as the page writes them: $20, $5.50, and a minus sign below zero. */
export function money(cents) {
  const n = Math.round(Number(cents) || 0);
  const abs = Math.abs(n);
  const body = abs % 100 ? (abs / 100).toFixed(2) : String(abs / 100);
  return `${n < 0 ? '−' : ''}$${body.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;
}

/** PURE: cents as a form shows them for editing ("20", "5.50"). */
export function centsToDollars(cents) {
  const n = Math.round(Number(cents) || 0);
  return n % 100 ? (n / 100).toFixed(2) : String(n / 100);
}

/** PURE: a day (YYYY-MM-DD) in words: "3 Dec 2026". */
export function dayWords(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(iso || ''));
  if (!m) return String(iso || '');
  return new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
}

/** PURE: a cost's state in words: "$100 a month", with "from", "until" or "ended". */
export function costWords(c, today) {
  const each = `${money(c.now)} a ${c.every}`;
  const first = c.prices?.[0]?.from || '';
  const bits = [each];
  if (first > today) bits.push(`starts ${dayWords(first)}`);
  if (c.ends) bits.push(c.ends <= today ? `ended ${dayWords(c.ends)}` : `ends ${dayWords(c.ends)}`);
  return bits.join(', ');
}

/** PURE: a cost's price history in words: "$50 from 1 Nov 2026, $100 from 1 Dec 2026". */
export function historyWords(prices = []) {
  return prices.map((p) => `${money(p.cents)} from ${dayWords(p.from)}`).join(', ');
}

/** PURE: what a gift form sends, or the reason it cannot: { body } | { error }. */
export function giftBody({ date, source, amount }) {
  const cents = dollarsToCents(amount);
  if (!/^\d{4}-\d{2}-\d{2}$/.test(String(date || ''))) return { error: 'Choose the day it came in.' };
  if (!String(source || '').trim()) return { error: 'Say where it came from, like GitHub Sponsors (one time).' };
  if (cents === null || cents <= 0) return { error: 'An amount in dollars, like 20 or 5.50.' };
  return { body: { date, source: String(source).trim(), cents } };
}

/** The words under the gift form: a label of where, never a name. */
export const NO_NAMES = 'Where it came from, never who: don\'t type a supporter\'s name, handle or email.';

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
    const r = await fetch(`/wp-json/groddle/v1/admin/contribute${path}`, {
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

/** A labelled field: <label>words<input></label>. */
function field(words, input, cls = '') {
  return el('label', { class: `ctb-field${cls ? ` ${cls}` : ''}` }, el('span', { text: words }), input);
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="contribute"]');
  if (!panel || panel.querySelector('[data-ctb]')) return;
  const api = createApi();
  let state = null;
  let busy = false;
  let editing = 0; // the gift id whose row is a form
  let costForm = null; // { id, kind: 'price' | 'end' }

  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-ctb-status': '' }, 'Asking the site.');
  const totals = el('div', { class: 'ctb-totals', 'data-ctb-totals': '' });
  const monthlyBox = el('div', { 'data-ctb-monthly': '' });
  const importBox = el('div', { class: 'ctb-import', hidden: true, 'data-ctb-import': '' });
  const giftsBox = el('div', { 'data-ctb-gifts': '' });
  const costsBox = el('div', { 'data-ctb-costs': '' });
  const sources = el('datalist', { id: 'ctb-sources' });

  panel.append(el('section', { class: 'console-panel ctb', 'aria-labelledby': 'ctb-title', 'data-ctb': '' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'ctb-title' }, 'Contribute ledger'), status),
    el('p', { class: 'console-hint' }, 'The money ledger on ', el('a', { href: '/contribute/', target: '_blank', rel: 'noopener' }, 'the Contribute page'),
      '. Changes show there at once. Days are the site\'s; amounts in US dollars.'),
    totals, monthlyBox, importBox, sources),
  el('section', { class: 'console-panel ctb', 'aria-labelledby': 'ctb-in-title' }, el('div', { class: 'console-panel-head' }, el('h2', { id: 'ctb-in-title' }, 'Money in')), giftsBox),
  el('section', { class: 'console-panel ctb', 'aria-labelledby': 'ctb-out-title' }, el('div', { class: 'console-panel-head' }, el('h2', { id: 'ctb-out-title' }, 'Recurring costs')), costsBox));

  const say = (text, bad = false) => {
    status.textContent = text;
    status.classList.toggle('ctb-bad', bad);
  };

  async function run(path, opts, okText) {
    if (busy) return false;
    busy = true;
    panel.classList.add('hz-loading');
    try {
      const next = await api.call(path, opts);
      state = next;
      const cache = next.cache === 'failed' ? ' The page cache did not clear: the page shows it when its copy expires.' : '';
      say(`${next.text || okText || 'Saved.'}${cache}`);
      draw();
      return true;
    } catch (err) {
      say(err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.'), true);
      return false;
    } finally {
      busy = false;
      panel.classList.remove('hz-loading');
    }
  }

  function drawTotals() {
    const t = state.totals;
    totals.replaceChildren();
    if (!t) return;
    const tile = (label, value, cls) => el('div', { class: `ctb-tile${cls ? ` ${cls}` : ''}` }, el('span', { text: label }), el('b', { text: value }));
    totals.append(tile('Money in', money(t.in)), tile('Money out', money(t.out)), tile('Difference', money(t.difference), t.difference < 0 ? 'ctb-neg' : ''),
      tile('Months', String(t.months)), tile('Payments', String(t.gifts)));
  }

  /** What the page opens with (Austin 2026-12-27): the site counts its own monthly supporters; GitHub's are typed here. */
  function drawMonthly() {
    const m = state.monthly;
    monthlyBox.replaceChildren();
    if (!m) return;
    const people = el('input', { type: 'number', required: true, min: '0', max: '10000', step: '1', value: String(m.github.people), 'data-ctb-monthly-people': '' });
    const amount = el('input', { type: 'text', required: true, inputmode: 'decimal', size: '8', value: centsToDollars(m.github.cents), 'data-ctb-monthly-amount': '' });
    const n = m.here.people + m.github.people;
    monthlyBox.append(
      el('p', { class: 'console-hint' }, `The page opens with ${n} monthly ${n === 1 ? 'supporter' : 'supporters'} giving ${money(m.here.cents + m.github.cents)} a month: ${m.here.people} here (${money(m.here.cents)}), counted by itself, and GitHub Sponsors' as typed below.`),
      el('form', { class: 'ctb-form', onsubmit: (e) => {
        e.preventDefault();
        const cents = dollarsToCents(amount.value);
        if (cents === null) return void say('Type the amount in dollars, like 25 or 7.50.', true);
        run('/monthly', { method: 'PUT', body: { people: Number(people.value), cents } });
      } },
      el('label', {}, 'GitHub monthly supporters ', people), el('label', {}, 'Together, a month $ ', amount), el('button', { type: 'submit', class: 'console-small' }, 'Save')));
  }

  function drawImport() {
    importBox.hidden = state.imported;
    importBox.replaceChildren();
    if (state.imported) return;
    const seed = state.seed;
    importBox.append(
      el('p', {}, el('b', { text: 'The page reads the game\'s data.json for now. ' }),
        seed ? `Import its ${seed.costs} costs and ${seed.gifts} payments once, and the ledger is kept here from then on (data.json stays as the fallback).`
          : 'There is no built data.json to import yet: deploy the game first.'),
      seed ? el('button', { type: 'button', class: 'console-primary', 'data-ctb-do-import': '', onclick: () => run('/import', { method: 'POST' }) }, 'Import the ledger') : null);
  }

  function giftForm(g, done) {
    const date = el('input', { type: 'date', required: true, value: g?.date || state.today, min: state.start || null, max: state.today, 'data-ctb-gift-date': '' });
    const source = el('input', { type: 'text', required: true, maxlength: '60', list: 'ctb-sources', value: g?.source || 'GitHub Sponsors (one time)', autocomplete: 'off', 'data-ctb-gift-source': '' });
    const amount = el('input', { type: 'text', required: true, inputmode: 'decimal', size: '8', placeholder: '20', value: g ? centsToDollars(g.cents) : '', 'data-ctb-gift-amount': '' });
    const form = el('form', { class: 'ctb-form', 'data-ctb-gift-form': g ? String(g.id) : 'new' },
      field('Day', date), field('From', source, 'ctb-wide'), field('Amount ($)', amount),
      el('div', { class: 'ctb-buttons' },
        el('button', { type: 'submit', class: 'console-primary' }, g ? 'Save' : 'Add payment'),
        g ? el('button', { type: 'button', onclick: () => { editing = 0; draw(); } }, 'Cancel') : null),
      g ? null : el('p', { class: 'console-hint ctb-warn', 'data-ctb-no-names': '' }, NO_NAMES));
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const made = giftBody({ date: date.value, source: source.value, amount: amount.value });
      if (made.error) { say(made.error, true); return; }
      if (await run(g ? `/gifts/${g.id}` : '/gifts', { method: g ? 'PUT' : 'POST', body: made.body })) done?.();
    });
    return form;
  }

  function drawGifts() {
    giftsBox.replaceChildren();
    sources.replaceChildren(...(state.sources || []).map((s) => el('option', { value: s })));
    if (state.imported) giftsBox.append(giftForm(null, () => {}));
    const gifts = state.gifts || [];
    if (!gifts.length) { giftsBox.append(el('p', { class: 'console-empty', text: 'Nothing has come in yet.' })); return; }
    const body = el('tbody');
    for (const g of gifts) {
      if (editing && editing === g.id) {
        body.append(el('tr', { 'data-ctb-gift': String(g.id) }, el('td', { colspan: '4' }, giftForm(g, () => { editing = 0; draw(); }))));
        continue;
      }
      const acts = state.imported ? el('td', { class: 'console-act' },
        el('button', { type: 'button', class: 'console-small', 'data-ctb-gift-edit': String(g.id), onclick: () => { editing = g.id; draw(); } }, 'Edit'), ' ',
        el('button', { type: 'button', class: 'console-small console-danger', 'data-ctb-gift-delete': String(g.id), onclick: () => {
          if (window.confirm(`Delete the payment of ${money(g.cents)} from ${g.source} on ${dayWords(g.date)}?`)) run(`/gifts/${g.id}`, { method: 'DELETE' });
        } }, 'Delete')) : el('td');
      body.append(el('tr', { 'data-ctb-gift': String(g.id) },
        el('td', { text: dayWords(g.date) }), el('td', { text: g.source }), el('td', { class: 'console-num', text: money(g.cents) }), acts));
    }
    giftsBox.append(el('div', { class: 'ctb-table-wrap' }, el('table', { class: 'console-table ctb-table' },
      el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: 'Day' }), el('th', { scope: 'col', text: 'From' }), el('th', { scope: 'col', class: 'console-num', text: 'Amount' }), el('th', { scope: 'col' }))),
      body)));
  }

  function costAction(c) {
    const kind = costForm?.id === c.id ? costForm.kind : '';
    if (kind === 'price') {
      const from = el('input', { type: 'date', required: true, min: state.earliest, value: nextFirst(state.today), 'data-ctb-price-from': '' });
      const amount = el('input', { type: 'text', required: true, inputmode: 'decimal', size: '8', value: centsToDollars(c.now), 'data-ctb-price-amount': '' });
      const form = el('form', { class: 'ctb-form', 'data-ctb-price-form': String(c.id) },
        field('From', from), field('Price ($)', amount),
        el('div', { class: 'ctb-buttons' }, el('button', { type: 'submit', class: 'console-primary' }, 'Set price'), el('button', { type: 'button', onclick: () => { costForm = null; draw(); } }, 'Cancel')),
        el('p', { class: 'console-hint', text: 'Added to its price history. Charges on or after that day use it; past months stay as they were charged.' }));
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const cents = dollarsToCents(amount.value);
        if (cents === null) { say('A price in dollars, like 100 or 0.', true); return; }
        if (await run(`/costs/${c.id}/price`, { method: 'POST', body: { from: from.value, cents } })) { costForm = null; draw(); }
      });
      return form;
    }
    if (kind === 'end') {
      const on = el('input', { type: 'date', required: true, min: state.earliest, value: nextFirst(state.today), 'data-ctb-end-on': '' });
      const form = el('form', { class: 'ctb-form', 'data-ctb-end-form': String(c.id) },
        field('Ends on', on),
        el('div', { class: 'ctb-buttons' }, el('button', { type: 'submit', class: 'console-danger' }, 'End cost'), el('button', { type: 'button', onclick: () => { costForm = null; draw(); } }, 'Cancel')),
        el('p', { class: 'console-hint', text: 'Not charged on that day or after. Its charges so far stay on the page.' }));
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (await run(`/costs/${c.id}/end`, { method: 'POST', body: { on: on.value } })) { costForm = null; draw(); }
      });
      return form;
    }
    return null;
  }

  function drawCosts() {
    costsBox.replaceChildren();
    const body = el('tbody');
    for (const c of state.costs || []) {
      const ended = !!c.ends;
      const acts = state.imported && !ended ? el('td', { class: 'console-act' },
        el('button', { type: 'button', class: 'console-small', 'data-ctb-cost-price': String(c.id), onclick: () => { costForm = { id: c.id, kind: 'price' }; draw(); } }, 'New price'), ' ',
        el('button', { type: 'button', class: 'console-small', 'data-ctb-cost-end': String(c.id), onclick: () => { costForm = { id: c.id, kind: 'end' }; draw(); } }, 'End')) : el('td');
      body.append(el('tr', { 'data-ctb-cost': c.slug, class: ended ? 'ctb-ended' : null },
        el('td', {}, el('b', { text: c.name }), el('div', { class: 'console-hint', text: historyWords(c.prices) })),
        el('td', { text: costWords(c, state.today) }),
        el('td', { class: 'console-num', text: String(c.times) }),
        el('td', { class: 'console-num', text: money(c.total) }),
        acts));
      const form = costAction(c);
      if (form) body.append(el('tr', { class: 'ctb-formrow' }, el('td', { colspan: '5' }, form)));
    }
    costsBox.append(el('div', { class: 'ctb-table-wrap' }, el('table', { class: 'console-table ctb-table' },
      el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: 'Cost' }), el('th', { scope: 'col', text: 'Now' }), el('th', { scope: 'col', class: 'console-num', text: 'Times' }), el('th', { scope: 'col', class: 'console-num', text: 'All time' }), el('th', { scope: 'col' }))),
      body)));
    if (!state.imported) return;
    const name = el('input', { type: 'text', required: true, maxlength: '120', placeholder: 'Backups (Backblaze B2)', 'data-ctb-cost-name': '' });
    const every = el('select', { 'data-ctb-cost-every': '' }, el('option', { value: 'month' }, 'Every month'), el('option', { value: 'year' }, 'Every year'));
    const from = el('input', { type: 'date', required: true, min: state.earliest, value: nextFirst(state.today), 'data-ctb-cost-from': '' });
    const amount = el('input', { type: 'text', required: true, inputmode: 'decimal', size: '8', placeholder: '6', 'data-ctb-cost-amount': '' });
    const form = el('details', { class: 'ctb-add' }, el('summary', {}, 'Add a cost'),
      el('form', { class: 'ctb-form', 'data-ctb-cost-form': '' },
        field('Name', name, 'ctb-wide'), field('Charged', every), field('From', from), field('Price ($)', amount),
        el('div', { class: 'ctb-buttons' }, el('button', { type: 'submit', class: 'console-primary' }, 'Add cost')),
        el('p', { class: 'console-hint', text: `Charged on the ledger's charge day (monthly on the ${ordinal(Number(String(state.start).slice(8)))}, yearly on ${dayWords(state.start).replace(/ \d{4}$/, '')}) from that day on.` })));
    form.querySelector('form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const cents = dollarsToCents(amount.value);
      if (!name.value.trim()) { say('Name the cost.', true); return; }
      if (cents === null || cents <= 0) { say('A price in dollars, like 6 or 9.99.', true); return; }
      await run('/costs', { method: 'POST', body: { name: name.value.trim(), every: every.value, from: from.value, cents } });
    });
    costsBox.append(form);
  }

  function draw() {
    if (!state) return;
    drawTotals();
    drawMonthly();
    drawImport();
    drawGifts();
    drawCosts();
  }

  async function load() {
    try {
      state = await api.call('');
      say(state.imported ? `Kept in the database. As of ${dayWords(state.today)}.` : 'Not imported yet: the page reads data.json.');
      draw();
    } catch (err) {
      say(err?.status === 401 ? 'Signed out. Reload the page to sign in.' : (err?.message || 'That did not work.'), true);
    }
  }

  const tab = document.querySelector('[data-console-tab="contribute"]');
  let loaded = false;
  const maybe = () => { if (!panel.hidden && !loaded) { loaded = true; load(); } };
  tab?.addEventListener('click', () => setTimeout(maybe, 0));
  new MutationObserver(maybe).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  maybe();
}

/** PURE: the first day of the month after a day (YYYY-MM-DD): where a new price or an end usually starts. */
export function nextFirst(iso) {
  const m = /^(\d{4})-(\d{2})-\d{2}$/.exec(String(iso || ''));
  if (!m) return '';
  const y = +m[1] + (m[2] === '12' ? 1 : 0);
  const mo = m[2] === '12' ? 1 : +m[2] + 1;
  return `${y}-${String(mo).padStart(2, '0')}-01`;
}

/** PURE: 1st, 2nd, 3rd, 11th. */
export function ordinal(n) {
  const tens = n % 100;
  return `${n}${tens >= 11 && tens <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th'}`;
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
