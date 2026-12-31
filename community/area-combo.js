/**
 * The Idea List's area and sort pickers as autocompletes (Austin 2026-12-22, 2026-12-30): a field in the page's own
 * look that filters the choices as you type. The form's <select> stays as what is sent, so the page works without this
 * file. Up/Down move, Enter or a click picks and shows the list that way at once, Escape puts the field back.
 */

const fold = (s) => String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();

/** The options to show for `typed`: names it starts, then names with a word it starts, then names it is in. PURE. */
export function areaMatches(options, typed) {
  const q = fold(typed);
  if (!q) return [...options];
  const rank = (o) => {
    const name = fold(o.label);
    const at = name.indexOf(q);
    return at === 0 ? 0 : at < 0 ? -1 : /\s/.test(name[at - 1]) ? 1 : 2;
  };
  return options.map((o) => [rank(o), o]).filter(([r]) => r >= 0).sort((a, b) => a[0] - b[0]).map(([, o]) => o);
}

const el = (tag, attrs = {}) => {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
  return n;
};

export function areaCombo(select) {
  const options = [...select.options].map((o) => ({ value: o.value, label: o.textContent }));
  const now = () => options.find((o) => o.value === select.value) || options[0];
  const label = select.getAttribute('aria-label') || 'Area';
  const sorts = select.hasAttribute('data-idea-sort');
  const id = sorts ? 'cidea-sort' : 'cidea-area';
  const wrap = el('div', { class: sorts ? 'cidea-combo is-sort' : 'cidea-combo' });
  const input = el('input', {
    type: 'text', class: 'cidea-combo-field', role: 'combobox', 'aria-label': label, 'aria-autocomplete': 'list', 'aria-expanded': 'false',
    'aria-controls': `${id}s`, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', [sorts ? 'data-sort-combo' : 'data-area-combo']: '',
    // Four choices to tap: a phone's keyboard would only cover them.
    ...(sorts ? { inputmode: 'none' } : {}),
  });
  const panel = el('div', { class: 'cidea-combo-panel' });
  const list = el('ul', { id: `${id}s`, class: 'cidea-combo-list', role: 'listbox', 'aria-label': label });
  const none = el('p', { class: 'cidea-combo-none', role: 'status' });
  none.textContent = sorts ? 'No order by that name.' : 'No area by that name.';
  panel.hidden = true;
  none.hidden = true;
  panel.append(list, none);
  wrap.append(input, panel);
  let shown = [];
  let at = -1;

  const mark = () => {
    [...list.children].forEach((li, i) => li.classList.toggle('is-active', i === at));
    if (at >= 0) input.setAttribute('aria-activedescendant', `${id}-${at}`);
    else input.removeAttribute('aria-activedescendant');
    list.children[at]?.scrollIntoView({ block: 'nearest' });
  };
  const fill = (typed) => {
    shown = areaMatches(options, typed);
    list.replaceChildren(...shown.map((o, i) => {
      const li = el('li', { id: `${id}-${i}`, class: 'cidea-combo-opt', role: 'option', 'aria-selected': String(o.value === select.value) });
      li.textContent = o.label;
      li.addEventListener('click', () => pick(o));
      li.addEventListener('pointermove', () => { if (at !== i) { at = i; mark(); } });
      return li;
    }));
    none.hidden = shown.length > 0;
    at = typed ? (shown.length ? 0 : -1) : shown.findIndex((o) => o.value === select.value);
    mark();
  };
  const open = (typed = '') => {
    if (panel.hidden) {
      panel.hidden = false;
      wrap.classList.add('is-open');
      input.setAttribute('aria-expanded', 'true');
    }
    fill(typed);
  };
  const close = () => {
    panel.hidden = true;
    wrap.classList.remove('is-open');
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
    input.value = now().label;
  };
  const pick = (o) => {
    const changed = o.value !== select.value;
    select.value = o.value;
    close();
    if (changed) select.form?.requestSubmit();
  };

  input.addEventListener('focus', () => input.select());
  input.addEventListener('click', () => { if (panel.hidden) open(); });
  input.addEventListener('input', () => open(input.value));
  input.addEventListener('blur', close);
  // The field keeps the focus while a row is pressed or the list is scrolled.
  panel.addEventListener('mousedown', (e) => e.preventDefault());
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (panel.hidden) { open(); return; }
      if (shown.length) { at = (at + (e.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length; mark(); }
    } else if (e.key === 'Enter' && !panel.hidden) {
      e.preventDefault();
      if (shown[at]) pick(shown[at]);
    } else if (e.key === 'Escape' && !panel.hidden) {
      e.preventDefault();
      close();
      input.select();
    }
  });
  select.hidden = true;
  select.after(wrap);
  // Back to this page: the browser may restore what was picked just before leaving, but the list shows the page's own.
  // It may do that before this runs or after, so both now and at pageshow.
  const own = [...select.options].find((o) => o.defaultSelected)?.value ?? '';
  const back = () => { select.value = own; close(); };
  back();
  window.addEventListener('pageshow', back);
  return () => window.removeEventListener('pageshow', back);
}

/** Every area and sort picker in `root` that isn't one yet; returns what undoes their listeners (community.js, once a view). */
export function wireAreaCombos(root) {
  const stops = [...root.querySelectorAll('select:is([data-idea-area], [data-idea-sort]):not([hidden])')].map(areaCombo);
  return () => stops.forEach((stop) => stop());
}
