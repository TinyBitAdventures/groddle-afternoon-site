/**
 * The Explainer decision studio (/explainer, src/AdminExplainerPage.php).
 * Visual option picker, autosaved per-call and per-round notes, and full
 * historical audit trail backed by groddle/v1/admin/explainer/*.
 */

const root = document.querySelector('[data-explainer]');
if (root) init(root);

function init(shell) {
  const els = {
    search: shell.querySelector('[data-exp-search]'),
    filters: shell.querySelector('[data-exp-filters]'),
    roundList: shell.querySelector('[data-exp-round-list]'),
    railEmpty: shell.querySelector('[data-exp-rail-empty]'),
    content: shell.querySelector('[data-exp-content]'),
    railOpen: shell.querySelector('[data-exp-rail-open]'),
    railClose: shell.querySelector('[data-exp-rail-close]'),
    saveMobile: shell.querySelector('[data-exp-save-mobile]'),
  };

  let nonce = '';
  async function freshNonce() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = r.ok ? (await r.text()).trim() : '';
    nonce = /^[0-9a-f]{10}$/.test(t) ? t : '';
    return nonce;
  }

  async function api(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await freshNonce();
    const res = await fetch(`/wp-json/groddle/v1/admin/explainer${path}`, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'X-WP-Nonce': nonce,
        ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
      },
      ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
    });
    const data = await res.json().catch(() => null);
    if (res.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      await freshNonce();
      return api(path, { method, body }, true);
    }
    if (!res.ok) {
      throw new Error(data?.message || `Request failed (${res.status})`);
    }
    return data;
  }

  const state = {
    filter: 'all',
    search: '',
    rounds: [],
    activeRound: null,
    initialSlug: shell.dataset.initialSlug || '',
    globalHistory: [],
    noteTimers: new Map(),
    roundNoteTimer: null,
  };

  const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  };

  /** What each status means, shown under its name in the status picker. */
  const STATUS_WORDS = {
    open: 'Waiting on a pick',
    decided: 'Picked, not built yet',
    built: 'Done on main',
    skipped: 'Not doing it',
    archived: 'Kept for the record',
  };
  let openPicker = null;

  /**
   * The status picker: a button in the site's look that opens the header's dropdown panel, with a
   * type-to-filter box (the console's street picker) over a listbox. Arrow keys move, Enter picks,
   * Escape closes and returns focus. Replaces the native select, whose menu was the system's.
   * The returned node carries set(value) so a save can show the stored status.
   */
  function statusPicker({ label, value, options, onChange }) {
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
    const name = (v) => v.charAt(0).toUpperCase() + v.slice(1);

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
      const words = (o) => (STATUS_WORDS[o] || '').toLowerCase();
      shown = !q ? [...options] : [...new Set([
        ...options.filter((o) => o.startsWith(q)),
        ...options.filter((o) => o.includes(q)),
        ...options.filter((o) => words(o).includes(q)),
      ])];
      list.replaceChildren(...shown.map((o, i) => {
        const li = el('li', 'exp-combo-opt');
        li.id = `${id}-${i}`;
        li.dataset.status = o;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', String(o === current));
        const words = el('span', 'exp-combo-opt-words');
        words.append(el('span', 'exp-combo-opt-name', name(o)), el('span', 'exp-combo-opt-sub', STATUS_WORDS[o] || ''));
        li.append(el('span', 'exp-combo-dot'), words, el('span', 'exp-combo-check'));
        li.addEventListener('pointerdown', (e) => { e.preventDefault(); choose(i); });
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
      input.focus();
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

  document.addEventListener('pointerdown', (e) => {
    if (openPicker && !e.target.closest?.('.exp-combo.is-open')) openPicker();
  });

  function fmtTime(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  }

  function nowClock() {
    return new Date().toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit', second: '2-digit' });
  }

  function setGlobalSave(kind, text) {
    const pills = [shell.querySelector('[data-exp-save-pill]'), els.saveMobile].filter(Boolean);
    for (const pill of pills) {
      pill.textContent = text;
      pill.classList.remove('is-saving', 'is-saved', 'is-error');
      if (kind) pill.classList.add(`is-${kind}`);
    }
  }

  function setCardSave(cardEl, kind, text) {
    const badge = cardEl?.querySelector('[data-exp-card-save]');
    if (!badge) return;
    badge.textContent = text;
    badge.classList.remove('is-saving', 'is-saved', 'is-error');
    if (kind) badge.classList.add(`is-${kind}`);
  }

  function setUrlForRound(slug) {
    const target = slug ? `/explainer/${encodeURIComponent(slug)}` : '/explainer';
    if (window.location.pathname !== target) {
      window.history.replaceState(null, '', target);
    }
  }

  function renderRefChip(ref) {
    const ticket = /^#(\d+)$/.exec(ref);
    if (ticket) {
      const a = el('a', 'exp-chip', ref);
      a.href = `/console/reports/${ticket[1]}/`;
      a.target = '_blank';
      a.rel = 'noopener';
      a.title = `Open report ${ref} in Console`;
      return a;
    }
    const chip = el('span', 'exp-chip', ref);
    chip.title = ref;
    return chip;
  }

  function actionSummary(h) {
    switch (h.action) {
      case 'created_round': return 'Created round';
      case 'accept_recommended': return `Accepted recommended (${h.nextChosen})`;
      case 'picked':
        if (!h.nextChosen) return `Cleared pick (was ${h.prevChosen || 'none'})`;
        return h.prevChosen ? `Changed pick ${h.prevChosen} -> ${h.nextChosen}` : `Picked ${h.nextChosen}`;
      case 'status': return `Status ${h.prevChosen || 'open'} -> ${h.nextChosen}`;
      case 'round_status': return `Round status ${h.prevChosen || 'open'} -> ${h.nextChosen}`;
      case 'note': return 'Updated notes';
      case 'round_note': return 'Updated round notes';
      default: return h.action;
    }
  }

  function renderRail() {
    els.roundList.replaceChildren();
    const list = state.rounds;
    els.railEmpty.hidden = list.length > 0;
    for (const r of list) {
      const li = el('li');
      const btn = el('button', 'exp-round-item');
      btn.type = 'button';
      if (state.filter !== 'history' && state.activeRound?.id === r.id) btn.classList.add('is-selected');

      const top = el('div', 'exp-round-item-top');
      top.append(
        el('span', 'exp-round-item-title', r.title),
        el('span', `exp-status exp-status-${r.status}`, r.status),
      );
      const counts = r.counts || { total: 0, picked: 0, built: 0 };
      const progress = counts.built === counts.total && counts.total > 0
        ? `${counts.built}/${counts.total} built`
        : `${counts.picked}/${counts.total} picked`;
      const meta = el('div', 'exp-round-item-meta');
      meta.append(el('span', '', progress), el('span', '', fmtTime(r.updatedAt || r.createdAt)));

      btn.append(top, meta);
      btn.addEventListener('click', () => {
        shell.classList.remove('is-rail-open');
        if (state.filter === 'history') setFilter('all', false);
        loadRound(r.id);
      });
      li.append(btn);
      els.roundList.append(li);
    }
  }

  function updateRoundProgressUI() {
    const round = state.activeRound;
    if (!round) return;
    const total = round.calls.length;
    const resolved = round.calls.filter((c) => c.chosen !== '' || c.status === 'built' || c.status === 'skipped').length;
    const openUndecided = round.calls.filter((c) => c.chosen === '' && c.recommended !== '' && c.status === 'open').length;

    const fill = shell.querySelector('[data-exp-progress-fill]');
    const text = shell.querySelector('[data-exp-progress-text]');
    const acceptBtn = shell.querySelector('[data-exp-accept-all]');
    const statusSel = shell.querySelector('[data-exp-round-status]');
    if (fill) fill.style.width = `${total ? Math.round((resolved / total) * 100) : 0}%`;
    if (text) text.textContent = `${resolved} of ${total} decided`;
    if (acceptBtn) {
      acceptBtn.disabled = openUndecided === 0;
      acceptBtn.textContent = openUndecided > 0 ? `Accept ${openUndecided} recommended` : 'All decided';
    }
    if (statusSel?.set) statusSel.set(round.status);

    const inList = state.rounds.find((x) => x.id === round.id);
    if (inList) {
      inList.status = round.status;
      inList.counts = {
        total,
        picked: round.calls.filter((c) => c.chosen !== '').length,
        open: round.calls.filter((c) => c.status === 'open').length,
        decided: round.calls.filter((c) => c.status === 'decided').length,
        built: round.calls.filter((c) => c.status === 'built').length,
        skipped: round.calls.filter((c) => c.status === 'skipped').length,
      };
      renderRail();
    }
  }

  function buildCopySummary(round) {
    const lines = [`# ${round.title}`];
    if (round.notes?.trim()) lines.push(`Round notes: ${round.notes.trim()}`);
    lines.push('');
    round.calls.forEach((c, idx) => {
      const pick = c.chosen ? `Option ${c.chosen}` : 'Undecided';
      const opt = c.options.find((o) => o.key === c.chosen);
      const optTitle = opt?.title ? ` (${opt.title})` : '';
      const refs = c.refs?.length ? ` [${c.refs.join(', ')}]` : '';
      lines.push(`${idx + 1}. ${c.title}${refs}: ${pick}${optTitle}`);
      if (c.notes?.trim()) lines.push(`   Notes: ${c.notes.trim()}`);
    });
    return lines.join('\n');
  }

  async function saveCallPatch(call, patch, cardEl) {
    setGlobalSave('saving', 'Saving...');
    setCardSave(cardEl, 'saving', 'Saving...');
    try {
      const out = await api(`/calls/${call.id}`, { method: 'PUT', body: patch });
      Object.assign(call, out.call);
      if (out.roundStatus && state.activeRound) state.activeRound.status = out.roundStatus;
      setGlobalSave('saved', `Saved ${nowClock()}`);
      setCardSave(cardEl, 'saved', 'Saved');
      syncCardDOM(cardEl, call);
      updateRoundProgressUI();
    } catch (err) {
      setGlobalSave('error', 'Save failed');
      setCardSave(cardEl, 'error', err.message || 'Save failed');
      // Show what is stored again (the status picker had already moved).
      syncCardDOM(cardEl, call);
    }
  }

  function syncCardDOM(cardEl, call) {
    cardEl.classList.remove('is-open', 'is-decided', 'is-built', 'is-skipped');
    cardEl.classList.add(`is-${call.status}`);

    const statusSel = cardEl.querySelector('[data-exp-call-status]');
    if (statusSel?.set) statusSel.set(call.status);

    for (const btn of cardEl.querySelectorAll('[data-exp-opt]')) {
      const key = btn.dataset.expOpt;
      const picked = call.chosen === key;
      btn.classList.toggle('is-chosen', picked);
      btn.setAttribute('aria-pressed', String(picked));
      const badges = btn.querySelector('.exp-opt-badges');
      if (badges) {
        const existing = badges.querySelector('.exp-opt-picked');
        if (picked && !existing) badges.append(el('span', 'exp-opt-picked', 'Selected'));
        if (!picked && existing) existing.remove();
      }
    }

    for (const alt of cardEl.querySelectorAll('[data-exp-alt]')) {
      const key = alt.dataset.expAlt;
      const picked = call.chosen === key;
      alt.classList.toggle('is-chosen', picked);
      alt.setAttribute('aria-pressed', String(picked));
    }

    const clearBtn = cardEl.querySelector('[data-exp-clear-pick]');
    if (clearBtn) clearBtn.hidden = call.chosen === '';

    const histBtn = cardEl.querySelector('[data-exp-hist-btn]');
    if (histBtn) histBtn.textContent = `History (${call.historyCount || 0})`;

    const stamp = cardEl.querySelector('[data-exp-decided-stamp]');
    if (stamp) {
      stamp.textContent = call.decidedAt ? `Recorded ${fmtTime(call.decidedAt)}` : 'Not decided yet';
    }
  }

  function renderCallCard(call, index) {
    const card = el('article', `exp-card is-${call.status}`);
    card.dataset.expCall = String(call.id);

    const head = el('div', 'exp-card-head');
    const titleGroup = el('div', 'exp-card-title-group');
    const titleRow = el('div', 'exp-card-title-row');
    titleRow.append(el('span', 'exp-card-num', String(index + 1)), el('h3', 'exp-card-title', call.title));
    titleGroup.append(titleRow);

    const chips = el('div', 'exp-card-chips');
    for (const ref of call.refs || []) chips.append(renderRefChip(ref));
    if (call.tag) chips.append(renderRefChip(call.tag));
    if (call.size) chips.append(renderRefChip(`Size: ${call.size}`));
    if (chips.childElementCount) titleGroup.append(chips);

    const headRight = el('div', 'exp-card-head-right');
    const statusSel = statusPicker({ label: `Status for ${call.title}`, value: call.status, options: ['open', 'decided', 'built', 'skipped'], onChange: (next) => {
      saveCallPatch(call, { status: next }, card);
    } });
    statusSel.dataset.expCallStatus = '';
    headRight.append(statusSel);
    head.append(titleGroup, headRight);
    card.append(head);

    if (call.happening || call.found) {
      const ctx = el('div', 'exp-context');
      if (call.happening) {
        const b = el('div', 'exp-context-block');
        b.append(el('h4', '', "What's happening"), el('p', '', call.happening));
        ctx.append(b);
      }
      if (call.found) {
        const b = el('div', 'exp-context-block');
        b.append(el('h4', '', 'What we found'), el('p', '', call.found));
        ctx.append(b);
      }
      card.append(ctx);
    }

    const optsWrap = el('div', 'exp-options');
    for (const opt of call.options || []) {
      const isRec = opt.recommended || call.recommended === opt.key;
      const isChosen = call.chosen === opt.key;
      const btn = el('button', 'exp-opt');
      btn.type = 'button';
      btn.dataset.expOpt = opt.key;
      btn.setAttribute('aria-pressed', String(isChosen));
      if (isRec) btn.classList.add('is-recommended');
      if (isChosen) btn.classList.add('is-chosen');

      const top = el('div', 'exp-opt-top');
      const keyWrap = el('div', 'exp-opt-key-wrap');
      keyWrap.append(el('span', 'exp-opt-key', opt.key));
      if (opt.title) keyWrap.append(el('span', 'exp-opt-title', opt.title));
      const badges = el('div', 'exp-opt-badges');
      if (isRec) badges.append(el('span', 'exp-opt-rec', 'Recommended'));
      if (isChosen) badges.append(el('span', 'exp-opt-picked', 'Selected'));
      top.append(keyWrap, badges);
      btn.append(top);
      if (opt.body) btn.append(el('div', 'exp-opt-body', opt.body));

      btn.addEventListener('click', () => {
        saveCallPatch(call, { chosen: opt.key }, card);
      });
      optsWrap.append(btn);
    }
    card.append(optsWrap);

    const altRow = el('div', 'exp-alt-picks');
    for (const [key, label] of [['custom', 'Custom / See notes'], ['defer', 'Defer for later']]) {
      const b = el('button', 'exp-alt-btn', label);
      b.type = 'button';
      b.dataset.expAlt = key;
      b.setAttribute('aria-pressed', String(call.chosen === key));
      if (call.chosen === key) b.classList.add('is-chosen');
      b.addEventListener('click', () => saveCallPatch(call, { chosen: key }, card));
      altRow.append(b);
    }
    const clearBtn = el('button', 'exp-alt-btn', 'Clear pick');
    clearBtn.type = 'button';
    clearBtn.dataset.expClearPick = '';
    clearBtn.hidden = call.chosen === '';
    clearBtn.addEventListener('click', () => saveCallPatch(call, { chosen: '' }, card));
    altRow.append(clearBtn);
    card.append(altRow);

    const notesBlock = el('div', 'exp-notes-block');
    const notesHead = el('div', 'exp-notes-head');
    const noteId = `exp-note-${call.id}`;
    const label = el('label', '', 'Your notes & direction');
    label.htmlFor = noteId;
    const miniSave = el('span', 'exp-mini-save', '');
    miniSave.dataset.expCardSave = '';
    notesHead.append(label, miniSave);

    const ta = el('textarea', 'exp-textarea');
    ta.id = noteId;
    ta.placeholder = 'Add tweaks, exceptions, or extra instructions (autosaves)...';
    ta.value = call.notes || '';
    const scheduleNoteSave = (immediate = false) => {
      const prevTimer = state.noteTimers.get(call.id);
      if (prevTimer) clearTimeout(prevTimer);
      if (ta.value === (call.notes || '')) return;
      const run = () => {
        state.noteTimers.delete(call.id);
        if (ta.value !== (call.notes || '')) {
          saveCallPatch(call, { notes: ta.value }, card);
        }
      };
      if (immediate) run();
      else {
        setCardSave(card, 'saving', 'Typing...');
        state.noteTimers.set(call.id, setTimeout(run, 450));
      }
    };
    ta.addEventListener('input', () => scheduleNoteSave(false));
    ta.addEventListener('blur', () => scheduleNoteSave(true));
    notesBlock.append(notesHead, ta);
    card.append(notesBlock);

    const foot = el('div', 'exp-card-foot');
    const stamp = el('span', '', call.decidedAt ? `Recorded ${fmtTime(call.decidedAt)}` : 'Not decided yet');
    stamp.dataset.expDecidedStamp = '';
    const histBtn = el('button', 'exp-btn exp-btn-subtle', `History (${call.historyCount || 0})`);
    histBtn.type = 'button';
    histBtn.dataset.expHistBtn = '';
    const histPanel = el('div', 'exp-hist-panel');
    histPanel.hidden = true;

    histBtn.addEventListener('click', async () => {
      if (!histPanel.hidden) {
        histPanel.hidden = true;
        return;
      }
      histPanel.hidden = false;
      histPanel.replaceChildren(el('p', 'exp-rail-empty', 'Loading history...'));
      try {
        const data = await api(`/calls/${call.id}/history`);
        const rows = data.history || [];
        if (!rows.length) {
          histPanel.replaceChildren(el('p', 'exp-rail-empty', 'No changes recorded yet.'));
          return;
        }
        const ul = el('ul', 'exp-hist-list');
        for (const h of rows) {
          const li = el('li', 'exp-hist-row');
          const meta = el('div', 'exp-hist-meta');
          meta.append(
            el('strong', '', actionSummary(h)),
            el('span', '', `by ${h.actorName || 'admin'}`),
            el('span', '', fmtTime(h.at)),
          );
          li.append(meta);
          if (h.notes) li.append(el('p', 'exp-hist-note', h.notes));
          ul.append(li);
        }
        histPanel.replaceChildren(ul);
      } catch (err) {
        histPanel.replaceChildren(el('p', 'exp-rail-empty', err.message));
      }
    });

    foot.append(stamp, histBtn);
    card.append(foot, histPanel);
    return card;
  }

  function renderRoundView(round) {
    els.content.replaceChildren();
    if (!round) {
      els.content.append(el('div', 'exp-empty-state', 'Select a round from the list to review its calls.'));
      return;
    }

    const head = el('header', 'exp-round-head');
    const headInner = el('div', 'exp-round-head-inner');
    const headTop = el('div', 'exp-round-head-top');
    const titleBox = el('div');
    titleBox.append(el('h2', 'exp-round-title', round.title));
    if (round.summary) titleBox.append(el('p', 'exp-round-summary', round.summary));

    const controls = el('div', 'exp-round-controls');
    const savePill = el('span', 'exp-save-pill is-saved', 'Autosave on');
    savePill.dataset.expSavePill = '';

    const statusSel = statusPicker({ label: 'Round status', value: round.status, options: ['open', 'decided', 'built', 'archived'], onChange: async (next) => {
      setGlobalSave('saving', 'Saving...');
      try {
        const data = await api(`/rounds/${round.id}`, { method: 'PUT', body: { status: next } });
        state.activeRound = data.round;
        setGlobalSave('saved', `Saved ${nowClock()}`);
        updateRoundProgressUI();
      } catch {
        setGlobalSave('error', 'Save failed');
        statusSel.set(state.activeRound?.status || round.status);
      }
    } });
    statusSel.dataset.expRoundStatus = '';

    const acceptBtn = el('button', 'exp-btn exp-btn-primary', 'Accept recommended');
    acceptBtn.type = 'button';
    acceptBtn.dataset.expAcceptAll = '';
    acceptBtn.addEventListener('click', async () => {
      setGlobalSave('saving', 'Saving...');
      try {
        const data = await api(`/rounds/${round.id}/accept-recommended`, { method: 'POST' });
        state.activeRound = data.round;
        renderRoundView(state.activeRound);
        setGlobalSave('saved', `Saved ${nowClock()}`);
      } catch {
        setGlobalSave('error', 'Save failed');
      }
    });

    const copyBtn = el('button', 'exp-btn', 'Copy picks');
    copyBtn.type = 'button';
    copyBtn.addEventListener('click', async () => {
      const text = buildCopySummary(state.activeRound);
      try {
        await navigator.clipboard.writeText(text);
        copyBtn.textContent = 'Copied';
        setTimeout(() => { copyBtn.textContent = 'Copy picks'; }, 1800);
      } catch {
        copyBtn.textContent = 'Copy failed';
      }
    });

    controls.append(savePill, statusSel, acceptBtn, copyBtn);
    headTop.append(titleBox, controls);

    const progressRow = el('div', 'exp-progress-row');
    const track = el('div', 'exp-progress-track');
    const fill = el('div', 'exp-progress-fill');
    fill.dataset.expProgressFill = '';
    track.append(fill);
    const pText = el('span', 'exp-progress-text');
    pText.dataset.expProgressText = '';
    progressRow.append(track, pText);

    headInner.append(headTop, progressRow);
    head.append(headInner);
    els.content.append(head);

    const inner = el('div', 'exp-inner');

    // Round-level notes
    const rNotes = el('section', 'exp-round-notes');
    const rNotesHead = el('div', 'exp-round-notes-head');
    const rLabel = el('label', '', 'Round notes (overall direction)');
    rLabel.htmlFor = `exp-round-note-${round.id}`;
    const rSave = el('span', 'exp-mini-save', '');
    rNotesHead.append(rLabel, rSave);
    const rTa = el('textarea', 'exp-textarea');
    rTa.id = `exp-round-note-${round.id}`;
    rTa.placeholder = 'General notes for this batch of calls (autosaves)...';
    rTa.value = round.notes || '';
    const saveRoundNote = (immediate = false) => {
      if (state.roundNoteTimer) clearTimeout(state.roundNoteTimer);
      if (rTa.value === (round.notes || '')) return;
      const run = async () => {
        state.roundNoteTimer = null;
        if (rTa.value === (round.notes || '')) return;
        setGlobalSave('saving', 'Saving...');
        rSave.textContent = 'Saving...';
        rSave.className = 'exp-mini-save is-saving';
        try {
          const data = await api(`/rounds/${round.id}`, { method: 'PUT', body: { notes: rTa.value } });
          round.notes = data.round.notes;
          setGlobalSave('saved', `Saved ${nowClock()}`);
          rSave.textContent = 'Saved';
          rSave.className = 'exp-mini-save is-saved';
        } catch {
          setGlobalSave('error', 'Save failed');
          rSave.textContent = 'Save failed';
          rSave.className = 'exp-mini-save is-error';
        }
      };
      if (immediate) run();
      else {
        rSave.textContent = 'Typing...';
        rSave.className = 'exp-mini-save is-saving';
        state.roundNoteTimer = setTimeout(run, 450);
      }
    };
    rTa.addEventListener('input', () => saveRoundNote(false));
    rTa.addEventListener('blur', () => saveRoundNote(true));
    rNotes.append(rNotesHead, rTa);
    inner.append(rNotes);

    // Call cards
    const cards = el('div', 'exp-calls');
    round.calls.forEach((call, idx) => cards.append(renderCallCard(call, idx)));
    inner.append(cards);
    els.content.append(inner);
    updateRoundProgressUI();
  }

  async function renderHistoryView() {
    els.content.replaceChildren(el('div', 'exp-loading', 'Loading decision history...'));
    try {
      const q = state.search ? `&q=${encodeURIComponent(state.search)}` : '';
      const data = await api(`/history?limit=150${q}`);
      const rows = data.history || [];
      els.content.replaceChildren();
      const inner = el('div', 'exp-inner exp-global-hist');
      inner.append(el('h2', 'exp-round-title', 'Decision history'));
      if (!rows.length) {
        inner.append(el('div', 'exp-empty-state', 'No historical decisions recorded yet.'));
        els.content.append(inner);
        return;
      }
      for (const h of rows) {
        const card = el('article', 'exp-global-hist-card');
        const top = el('div', 'exp-global-hist-top');
        const link = el('button', 'exp-global-hist-link', h.callTitle ? `${h.roundTitle} · ${h.callTitle}` : h.roundTitle);
        link.type = 'button';
        link.addEventListener('click', () => {
          setFilter('all', false);
          loadRound(h.roundId);
        });
        top.append(link, el('span', 'exp-hist-meta', fmtTime(h.at)));
        const meta = el('div', 'exp-hist-meta');
        meta.append(el('strong', '', actionSummary(h)), el('span', '', `by ${h.actorName || 'admin'}`));
        card.append(top, meta);
        if (h.notes) card.append(el('p', 'exp-hist-note', h.notes));
        inner.append(card);
      }
      els.content.append(inner);
    } catch (err) {
      els.content.replaceChildren(el('div', 'exp-empty-state', err.message));
    }
  }

  async function loadRound(idOrSlug) {
    els.content.replaceChildren(el('div', 'exp-loading', 'Loading round...'));
    try {
      const path = typeof idOrSlug === 'number' || /^\d+$/.test(String(idOrSlug))
        ? `/rounds/${idOrSlug}`
        : `/rounds/slug/${encodeURIComponent(idOrSlug)}`;
      const data = await api(path);
      state.activeRound = data.round;
      setUrlForRound(state.activeRound.slug);
      renderRail();
      renderRoundView(state.activeRound);
    } catch (err) {
      els.content.replaceChildren(el('div', 'exp-empty-state', err.message));
    }
  }

  async function loadRounds({ selectInitial = false } = {}) {
    const statusParam = state.filter === 'history' ? 'all' : state.filter;
    const params = new URLSearchParams();
    if (statusParam && statusParam !== 'all') params.set('status', statusParam);
    if (state.search.trim()) params.set('q', state.search.trim());
    const qs = params.toString() ? `?${params.toString()}` : '';
    const data = await api(`/rounds${qs}`);
    state.rounds = data.rounds || [];
    renderRail();
    if (state.filter === 'history') {
      await renderHistoryView();
      return;
    }
    if (selectInitial && state.initialSlug) {
      const slug = state.initialSlug;
      state.initialSlug = '';
      await loadRound(slug);
      return;
    }
    if (!state.activeRound || !state.rounds.some((r) => r.id === state.activeRound.id)) {
      if (state.rounds.length) await loadRound(state.rounds[0].id);
      else renderRoundView(null);
    }
  }

  function setFilter(next, reload = true) {
    state.filter = next;
    for (const btn of els.filters.querySelectorAll('[data-exp-filter]')) {
      const on = btn.dataset.expFilter === next;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-selected', String(on));
    }
    if (reload) loadRounds();
  }

  els.filters.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-exp-filter]');
    if (!btn) return;
    setFilter(btn.dataset.expFilter);
  });

  let searchTimer = null;
  els.search.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      state.search = els.search.value;
      loadRounds();
    }, 220);
  });

  els.railOpen?.addEventListener('click', () => shell.classList.add('is-rail-open'));
  els.railClose?.addEventListener('click', () => shell.classList.remove('is-rail-open'));

  loadRounds({ selectInitial: true }).catch((err) => {
    els.content.replaceChildren(el('div', 'exp-empty-state', err.message));
  });
}
