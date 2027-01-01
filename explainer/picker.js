/**
 * The Explainer's status picker (shared by explainer.js and ideas.js): a button in the site's look
 * that opens a dropdown panel with a type-to-filter box over a listbox. Arrow keys move, Enter picks,
 * Escape closes and returns focus. `words` gives each value a line under its name, `names` a display
 * name (default: the value capitalised). The returned node carries set(value).
 */

let openPicker = null;

const el = (tag, cls, text) => {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text != null) n.textContent = text;
  return n;
};

document.addEventListener('pointerdown', (e) => {
  if (openPicker && !e.target.closest?.('.exp-combo.is-open')) openPicker();
});

export function statusPicker({ label, value, options, onChange, words = {}, names = {} }) {
  const id = `exp-pick-${Math.random().toString(36).slice(2, 8)}`;
  const wrap = el('div', 'exp-combo');
  const btn = el('button', 'exp-combo-btn');
  btn.type = 'button';
  btn.setAttribute('aria-haspopup', 'listbox');
  btn.setAttribute('aria-expanded', 'false');
  btn.setAttribute('aria-controls', `${id}-panel`);
  const dot = el('span', 'exp-combo-dot');
  const text = el('span', 'exp-combo-text');
  btn.append(dot, text);

  const panel = el('div', 'exp-combo-panel');
  panel.id = `${id}-panel`;
  panel.hidden = true;
  panel.tabIndex = -1; // A press inside keeps the focus inside, so the panel stays open until the tap is done.
  const input = el('input', 'exp-combo-input');
  input.type = 'search';
  input.autocomplete = 'off';
  input.spellcheck = false;
  input.placeholder = 'Type to filter...';
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-expanded', 'true');
  input.setAttribute('aria-controls', `${id}-list`);
  input.setAttribute('aria-label', `${label}: filter`);
  const list = el('ul', 'exp-combo-list');
  list.id = `${id}-list`;
  list.setAttribute('role', 'listbox');
  list.setAttribute('aria-label', label);
  const none = el('p', 'exp-combo-none', 'No match');
  none.hidden = true;
  panel.append(input, list, none);
  wrap.append(btn, panel);

  let current = value;
  let shown = [];
  let at = -1;
  const name = (v) => names[v] || v.charAt(0).toUpperCase() + v.slice(1);

  const set = (v) => {
    current = v;
    wrap.dataset.status = v;
    text.textContent = name(v);
    btn.setAttribute('aria-label', `${label}: ${name(v)}`);
  };
  const mark = () => {
    [...list.children].forEach((li, i) => li.classList.toggle('is-active', i === at));
    input.setAttribute('aria-activedescendant', at >= 0 ? `${id}-${at}` : '');
    list.children[at]?.scrollIntoView({ block: 'nearest' });
  };
  const fill = () => {
    const q = input.value.trim().toLowerCase();
    // Names that start with what was typed, then names that hold it, then the descriptions.
    const said = (o) => (words[o] || '').toLowerCase();
    shown = !q ? [...options] : [...new Set([
      ...options.filter((o) => o.startsWith(q)),
      ...options.filter((o) => o.includes(q)),
      ...options.filter((o) => said(o).includes(q)),
        ...options.filter((o) => name(o).toLowerCase().includes(q)),
    ])];
    list.replaceChildren(...shown.map((o, i) => {
      const li = el('li', 'exp-combo-opt');
      li.id = `${id}-${i}`;
      li.dataset.status = o;
      li.setAttribute('role', 'option');
      li.setAttribute('aria-selected', String(o === current));
      const text = el('span', 'exp-combo-opt-words');
      text.append(el('span', 'exp-combo-opt-name', name(o)), el('span', 'exp-combo-opt-sub', words[o] || ''));
      li.append(el('span', 'exp-combo-dot'), text, el('span', 'exp-combo-check'));
      // On the finished tap, never on first touch: closing early let the tap land on the card underneath, and a
      // finger could not scroll the list.
      li.addEventListener('click', () => choose(i));
      li.addEventListener('pointermove', () => { if (at !== i) { at = i; mark(); } });
      return li;
    }));
    none.hidden = shown.length > 0;
    at = shown.length ? Math.max(0, shown.indexOf(current)) : -1;
    mark();
  };
  const close = (focusBtn = false) => {
    if (panel.hidden) return;
    panel.hidden = true;
    wrap.classList.remove('is-open', 'is-up');
    btn.setAttribute('aria-expanded', 'false');
    if (openPicker === close) openPicker = null;
    if (focusBtn) btn.focus();
  };
  const open = (typed = '') => {
    if (openPicker && openPicker !== close) openPicker();
    openPicker = close;
    input.value = typed;
    panel.hidden = false;
    wrap.classList.add('is-open');
    btn.setAttribute('aria-expanded', 'true');
    fill();
    // Open upward when the panel would run past the bottom of the view.
    const r = btn.getBoundingClientRect();
    const need = panel.offsetHeight + 12;
    wrap.classList.toggle('is-up', r.bottom + need > window.innerHeight && r.top > need);
    // A finger picks from the list: no keyboard over it until the filter box is tapped.
    if (!typed && globalThis.matchMedia?.('(pointer: coarse)').matches) panel.focus({ preventScroll: true });
    else input.focus();
  };
  const choose = (i) => {
    const v = shown[i];
    if (!v) return;
    close(true);
    if (v === current) return;
    set(v);
    onChange(v);
  };

  btn.addEventListener('click', () => (panel.hidden ? open() : close()));
  btn.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); open(); }
    else if (e.key.length === 1 && /\S/.test(e.key) && !e.metaKey && !e.ctrlKey && !e.altKey) { e.preventDefault(); open(e.key); }
  });
  list.addEventListener('mousedown', (e) => e.preventDefault());
  input.addEventListener('input', fill);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (shown.length) { at = (at + (e.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length; mark(); }
    } else if (e.key === 'Enter') { e.preventDefault(); choose(at); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
    else if (e.key === 'Tab') close();
  });
  wrap.addEventListener('focusout', (e) => { if (!wrap.contains(e.relatedTarget)) close(); });

  set(value);
  wrap.set = set;
  return wrap;
}

