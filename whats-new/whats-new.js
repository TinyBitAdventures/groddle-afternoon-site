// The What's New page (/whats-new/, src/WhatsNewPage.php): every change by day or by version, from the game's own lists
// (play/changes.json; without it the releases' few lines stand in). One day, week, version or stretch is picked at a time;
// the search and the filters narrow the calendar's counts and the list together. #2026-12-10 and #v0.100.0 open there.
// Links to the old history page land here (WhatsNewPage::old): its #day=2026-12-10 and #d-2026-12-10 open the day too.
(async () => {
  const main = document.querySelector('.wnp');
  if (!main) return;
  const $ = (s) => main.querySelector(s);
  const load = async (url) => { try { const r = url && await fetch(url); return r?.ok ? await r.json() : null; } catch { return null; } };
  const showAll = $('[data-all]'), few = $('[data-hi]');
  if (showAll && few.children.length > 4) {
    const words = showAll.textContent;
    showAll.hidden = false;
    showAll.addEventListener('click', () => { showAll.textContent = few.toggleAttribute('data-few') ? words : 'Fewer highlights'; });
  }
  const [told, all, pictures] = await Promise.all(['releases', 'changes', 'highlights'].map((k) => load(main.dataset[k])));

  const AREA = [['homes', 'Homes and gardens'], ['world', 'Streets and the Map'], ['nature', 'Animals and nature'], ['items', 'Items and making'], ['quests', 'Quests and skills'], ['looks', 'Clothes and looks'], ['people', 'Friends and chat'], ['screen', 'Screen and controls'], ['site', 'The website']];
  const KIND = [['new', 'New'], ['better', 'Better'], ['fixed', 'Fixed']];
  const areaName = Object.fromEntries(AREA), kindName = Object.fromEntries(KIND), rank = { new: 0, better: 1, fixed: 2 };
  const isDay = (d) => /^\d{4}-\d\d-\d\d$/.test(d), bare = (v) => String(v).replace(/^v/, '');
  const newer = (a, b) => { const x = bare(a).split('.'), y = bare(b).split('.'); for (let i = 0; i < 3; i++) if (+x[i] !== +y[i]) return +x[i] - +y[i]; return 0; };

  const VS = (told?.releases || []).filter((r) => /^v\d+\.\d+\.\d+$/.test(r.version) && isDay(r.date) && Array.isArray(r.lines)).map((r) => ({ v: r.version, d: r.date, lines: r.lines }));
  if (!VS.length) { $('[data-plain]').classList.add('show'); return; }
  const byV = Object.fromEntries(VS.map((x) => [x.v, x]));
  let CH = (all?.releases || []).flatMap((r) => (byV[r.version] ? (r.changes || []).map(([a, k, t]) => ({ v: r.version, d: r.date, a, k, t })) : [])).filter((x) => areaName[x.a] && kindName[x.k] && x.t);
  const full = CH.length > 0;
  if (!full) CH = VS.flatMap((r) => r.lines.map((t) => ({ v: r.v, d: r.d, a: '', k: '', t })));
  const HI = (pictures?.highlights || []).filter((h) => byV[h.version] && h.file).map((h) => ({ ...h, day: byV[h.version].d }));
  const card = new Map([...main.querySelectorAll('[data-hi] [data-e]')].map((a) => [a.dataset.e, a]));

  const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  // Days are plain calendar days, never moved by a time zone.
  const utc = (d) => new Date(`${d}T12:00:00Z`), add = (d, n) => { const x = utc(d); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };
  const say = (d, o) => utc(d).toLocaleDateString('en-US', { timeZone: 'UTC', ...o });
  const longDay = (d) => say(d, { weekday: 'long', month: 'long', day: 'numeric' }), shortDay = (d) => say(d, { month: 'long', day: 'numeric' });
  const weekOf = (d) => add(d, -utc(d).getUTCDay());
  const many = (n) => `${n.toLocaleString('en-US')} ${n === 1 ? 'change' : 'changes'}`;
  const tally = (list, by) => { const c = {}; for (const x of list) c[x[by]] = (c[x[by]] || 0) + 1; return c; };
  const cuts = (c) => { const v = Object.values(c).sort((a, b) => a - b); return v.length ? [.25, .5, .75].map((q) => v[Math.floor(q * (v.length - 1))]) : [0, 0, 0]; };
  const step = (n, q) => (!n ? 0 : 1 + q.filter((x) => n > x).length);
  const LAST = VS[0].d, FIRST = VS.at(-1).d, MONTHS = [...new Set(VS.map((x) => x.d.slice(0, 7)))].sort();

  // The last version whose notes this browser read in the game (its js/whats-new.js writes it),
  // then the newest: being here is reading, so the menu's dot and the game's line go (site/theme.js).
  let read = '';
  try { read = JSON.parse(localStorage.getItem('groddle-whats-new-read') || 'null')?.version || ''; } catch { /* no storage: no button */ }
  if (!/^v\d+\.\d+\.\d+$/.test(read) || newer(VS[0].v, read) <= 0) read = '';
  try { localStorage.setItem('groddle-whats-new-read', JSON.stringify({ version: VS[0].v, at: Date.now() })); } catch { /* no storage */ }

  let q = '', area = '', kind = '', sel = { from: LAST, to: LAST }, extra = 0, touched = false, mode = 'day', ver = VS[0].v, stops = [];
  const calm = matchMedia('(prefers-reduced-motion: reduce)'), cal = $('#cal'), what = $('#what'), feed = $('#feed');
  const fits = (x, but) => (but === 'area' || !area || x.a === area) && (!kind || x.k === kind) && (!q || x.t.toLowerCase().includes(q));
  const inside = (x) => !sel || (x.d >= sel.from && x.d <= sel.to && (!sel.after || newer(x.v, sel.after) > 0));
  const hit = (t) => { const i = q ? t.toLowerCase().indexOf(q) : -1; return i < 0 ? esc(t) : `${esc(t.slice(0, i))}<mark>${esc(t.slice(i, i + q.length))}</mark>${esc(t.slice(i + q.length))}`; };
  const hiCard = (e) => { const src = card.get(e.id)?.querySelector('img').getAttribute('src') || `/play/whats-new/${e.file}`; return `<a href="#${e.version}" data-e="${esc(e.id)}"><img src="${esc(src)}" alt="" width="1080" height="720" loading="lazy"><b>${esc(e.name)}</b><small>${shortDay(e.day)}</small></a>`; };
  const verLinks = (d) => VS.filter((x) => x.d === d).map((x) => `<button type="button" class="ver-link" data-v="${x.v}" title="Read this version">${x.v}</button>`).join(' ');
  /** A day's changes under their areas: new things first, then better, then fixed. */
  const groups = (list) => (full
    ? AREA.map(([a, name]) => { const l = list.filter((x) => x.a === a).sort((x, y) => rank[x.k] - rank[y.k]); return l.length ? `<section class="grp"><h4>${name}</h4><ul>${l.map((x) => `<li><i class="k-${x.k}">${kindName[x.k]}</i><span>${hit(x.t)}</span></li>`).join('')}</ul></section>` : ''; }).join('')
    : `<ul class="short">${list.map((x) => `<li>${hit(x.t)}</li>`).join('')}</ul>`);

  /** One month: seven days across, and a bar for the week at the end of each row. */
  const monthHtml = (ym, c, cut) => {
    const first = `${ym}-01`, end = add(`${add(first, 31).slice(0, 7)}-01`, -1);
    const max = Math.max(1, ...Object.values(Object.entries(c).reduce((o, [d, n]) => { const w = weekOf(d); o[w] = (o[w] || 0) + n; return o; }, {})));
    let rows = '', total = 0;
    for (let row = weekOf(first); row <= end; row = add(row, 7)) {
      let wk = 0;
      for (let i = 0; i < 7; i++) {
        const d = add(row, i), n = c[d] || 0, here = d.slice(0, 7) === ym, on = sel && d >= sel.from && d <= sel.to;
        wk += n;
        if (here) total += n;
        rows += !here ? '<span></span>' : d < FIRST || d > LAST ? `<span class="day off">${+d.slice(8)}</span>`
          : `<button type="button" class="day s${step(n, cut)}${on ? ' on' : ''}" data-d="${d}" tabindex="-1" aria-pressed="${Boolean(on)}" aria-label="${longDay(d)}, ${many(n)}" data-tip="${say(d, { weekday: 'short', month: 'short', day: 'numeric' })}: ${many(n)}">${+d.slice(8)}</button>`;
      }
      const wOn = sel && sel.from <= row && sel.to >= add(row, 6);
      rows += wk ? `<button type="button" class="week${wOn ? ' on' : ''}" data-w="${row}" aria-label="Week of ${shortDay(row)}, ${many(wk)}" data-tip="Whole week: ${many(wk)}"><i style="width:${Math.max(3, Math.round(wk / max * 38))}px"></i><b>${wk}</b></button>` : '<span></span>';
    }
    return `<div class="month" data-m="${ym}"><p><b>${say(first, { month: 'long' })}</b><span>${many(total)}</span></p><div class="grid bars"><em>S</em><em>M</em><em>T</em><em>W</em><em>T</em><em>F</em><em>S</em><em>Week</em>${rows}</div></div>`;
  };

  const areaCounts = (list) => { for (const b of $('#areas').children) { const k = b.dataset.k, n = k ? list.filter((x) => x.a === k).length : list.length; b.innerHTML = `${k ? areaName[k] : 'Everything'} <small>${n.toLocaleString('en-US')}</small>`; } };
  const toList = () => what.scrollIntoView({ block: 'start', behavior: calm.matches ? 'auto' : 'smooth' });
  const inArea = () => (area ? ` in ${areaName[area].toLowerCase()}` : '');
  const NONE = '<p class="none">No changes match. Try another word, or show Everything.</p>';

  function drawVer(list) {
    const c = tally(list, 'v'), cut = cuts(c), any = area || kind || q;
    stops = any ? VS.filter((x) => c[x.v]) : VS;
    if (stops.length && !stops.some((x) => x.v === ver)) ver = stops[0].v;
    const at = stops.findIndex((x) => x.v === ver), x = byV[ver], n = c[ver] || 0;
    const left = cal.scrollLeft, tops = Object.fromEntries([...cal.querySelectorAll('.vers')].map((y) => [y.parentElement.dataset.m, y.scrollTop])), had = document.activeElement?.closest?.('#cal [data-v]');
    cal.innerHTML = MONTHS.map((m) => { const l = VS.filter((y) => y.d.startsWith(m)); return `<div class="month" data-m="${m}"><p><b>${say(`${m}-01`, { month: 'long' })}</b><span>${l.length} ${l.length === 1 ? 'version' : 'versions'}</span></p><div class="vers">${l.map((y) => `<button type="button" class="s${step(c[y.v] || 0, cut)}${y.v === ver ? ' on' : ''}" data-v="${y.v}" tabindex="${y.v === ver ? 0 : -1}" aria-pressed="${y.v === ver}" aria-label="${y.v}, ${shortDay(y.d)}, ${many(c[y.v] || 0)}" data-tip="${y.v}, ${shortDay(y.d)}: ${many(c[y.v] || 0)}">${bare(y.v)}</button>`).join('')}</div></div>`; }).join('');
    cal.scrollLeft = left;
    for (const y of cal.querySelectorAll('.vers')) {
      y.scrollTop = tops[y.parentElement.dataset.m] || 0;
      const on = y.querySelector('.on');
      if (on && (on.offsetTop < y.scrollTop || on.offsetTop + on.offsetHeight > y.scrollTop + y.clientHeight)) y.scrollTop = on.offsetTop - y.clientHeight / 2 + on.offsetHeight / 2;
    }
    if (had) cal.querySelector(`[data-v="${ver}"]`)?.focus({ preventScroll: true });
    what.innerHTML = at < 0 ? 'Nothing here' : `${ver}<span>${n ? `${many(n)}${inArea()} on ` : ''}<button type="button" class="ver-link" data-day="${x.d}">${longDay(x.d)}</button></span>`;
    areaCounts(CH.filter((y) => fits(y, 'area') && y.v === ver));
    $('#prev').hidden = $('#next').hidden = false; $('#prev').disabled = at < 0 || at >= stops.length - 1; $('#next').disabled = at < 1; $('#every').hidden = $('#more').hidden = true;
    // A small version's few lines are its whole list, so they are not said twice.
    const short = !any && full && (!n || n > x.lines.length + 3) ? `<ul class="short">${x.lines.map((t) => `<li>${esc(t)}</li>`).join('')}</ul>` : '';
    feed.innerHTML = at < 0 ? NONE : `<article class="one-day solo"><div>${short}<div class="grps">${groups(list.filter((y) => y.v === ver))}</div></div></article>`;
  }

  function draw(jump) {
    const list = CH.filter((x) => fits(x));
    for (const [id, v] of [['#kinds', kind], ['#areas', area]]) for (const b of $(id).children) b.setAttribute('aria-pressed', String(b.dataset.k === v));
    for (const b of $('#mode').children) b.setAttribute('aria-pressed', String(b.dataset.mode === mode));
    $('#how').textContent = mode === 'ver' ? 'Pick a version. Newest first.' : 'Pick a day, or the bar beside a week for all of it.';
    cal.setAttribute('aria-label', mode === 'ver' ? 'Changes by version' : 'Changes by day');
    if (mode === 'ver') drawVer(list); else drawDays(list);
    if (jump) toList();
  }

  function drawDays(list) {
    const c = tally(list, 'd'), cut = cuts(c), keep = document.activeElement?.closest?.('#cal [data-d], #cal [data-w]'), left = cal.scrollLeft;
    const again = keep && (keep.dataset.d ? `[data-d="${keep.dataset.d}"]` : `[data-w="${keep.dataset.w}"]`);
    cal.innerHTML = MONTHS.map((m) => monthHtml(m, c, cut)).join(''); cal.scrollLeft = left;
    (cal.querySelector(`[data-d="${keep?.dataset.d || (sel && sel.to <= LAST ? sel.to : LAST)}"]`) || cal.querySelector('[data-d]'))?.setAttribute('tabindex', '0');
    if (again) cal.querySelector(again)?.focus({ preventScroll: true });
    areaCounts(CH.filter((x) => fits(x, 'area') && inside(x)));
    const mine = list.filter(inside), days = Object.keys(tally(mine, 'd')).sort().reverse(), one = sel && sel.from === sel.to && !sel.after;
    const before = sel ? Object.keys(c).filter((d) => d < sel.from).sort().reverse() : [];
    let show = [...days, ...before.slice(0, extra)];
    const cut2 = !sel && show.length > 8 + extra * 8;
    if (cut2) show = show.slice(0, 8 + extra * 8);
    what.innerHTML = `${!sel ? (q ? `Everything about “${esc(q)}”` : 'Every day') : one ? longDay(sel.from) : sel.after ? 'Since your last visit' : `${shortDay(sel.from < FIRST ? FIRST : sel.from)} to ${shortDay(sel.to > LAST ? LAST : sel.to)}`}<span>${mine.length ? many(mine.length) : 'Nothing here'}${inArea()}${!one && days.length > 1 ? ` over ${days.length} days` : ''}${one && verLinks(sel.from) ? ` in ${verLinks(sel.from)}` : ''}</span>`;
    $('#prev').hidden = $('#next').hidden = !one;
    if (one) { $('#prev').disabled = sel.from <= FIRST; $('#next').disabled = sel.from >= LAST; }
    $('#every').hidden = !sel;
    const small = list.filter((x) => sel ? inside(x) || x.d < sel.from : true);
    feed.innerHTML = show.map((d) => {
      const l = small.filter((x) => x.d === d), h = q || kind || !touched ? [] : HI.filter((e) => e.day === d && (!area || e.area === area) && (!sel?.after || newer(e.version, sel.after) > 0));
      return `<article class="one-day${one && !extra ? ' solo' : ''}"><header><h3>${longDay(d)}</h3><p>${many(l.length)}</p></header><div>${h.length ? `<div class="hi">${h.map(hiCard).join('')}</div>` : ''}<div class="grps">${groups(l)}</div></div></article>`;
    }).join('') || NONE;
    const next = before[extra];
    $('#more').hidden = !(cut2 || next);
    $('#more button').textContent = cut2 ? 'Show earlier days' : next ? `Show ${shortDay(next)} too (${many(c[next])})` : '';
  }

  /** The picked day's or version's month, into view when the months scroll. */
  const toMonth = () => { const m = cal.querySelector(`[data-m="${(mode === 'ver' ? byV[ver].d : !sel || sel.to > LAST ? LAST : sel.to).slice(0, 7)}"]`); if (!m) return; const l = m.offsetLeft, r = l + m.offsetWidth; if (l < cal.scrollLeft || r > cal.scrollLeft + cal.clientWidth) cal.scrollLeft = l - (cal.clientWidth - m.offsetWidth) / 2; };
  const mark = (id) => history.replaceState(null, '', `#${id}`);
  const pickDay = (d) => { mode = 'day'; touched = true; mark(d); sel = { from: d, to: d }; extra = 0; draw(); toMonth(); };
  const pickVer = (v) => { mode = 'ver'; ver = v; touched = true; mark(v); draw(); toMonth(); };
  const go = (n) => (mode === 'ver' ? pickVer(stops[stops.findIndex((x) => x.v === ver) + n].v) : pickDay(add(sel.from, -n)));
  const fromHash = (jump) => {
    const given = decodeURIComponent(location.hash.slice(1)), id = given.match(/(?:^d-|(?:^|&)day=)(\d{4}-\d\d-\d\d)$/)?.[1] || given;
    if (id === 'before' || (isDay(id) && id < FIRST)) { draw(); toMonth(); document.getElementById('before')?.scrollIntoView({ block: 'center' }); return true; }
    if (byV[id]) pickVer(id); else if (isDay(id) && id >= FIRST && id <= LAST) pickDay(id); else return false;
    if (jump) toList();
    return true;
  };

  const chips = (el, list, set) => {
    el.innerHTML = list.map(([k, n]) => `<button type="button" class="btn" data-k="${k}">${n}</button>`).join('');
    el.addEventListener('click', (e) => { const b = e.target.closest('[data-k]'); if (b) { set(b.dataset.k); draw(); } });
  };
  chips($('#kinds'), [['', 'All'], ...KIND], (k) => { kind = k; });
  chips($('#areas'), [['', 'Everything'], ...AREA], (k) => { area = k; });
  $('#kinds').hidden = $('#areas').hidden = !full;
  $('#since').hidden = !read;
  $('#q').addEventListener('input', (e) => { const was = q; q = e.target.value.trim().toLowerCase(); if (q && !was) sel = null; if (!q && !sel) sel = { from: LAST, to: LAST }; extra = 0; draw(); });
  cal.addEventListener('click', (e) => { const d = e.target.closest('[data-d]'), w = e.target.closest('[data-w]'); if (d) pickDay(d.dataset.d); if (w) { touched = true; sel = { from: w.dataset.w, to: add(w.dataset.w, 6) }; extra = 0; draw(); } });
  $('#prev').addEventListener('click', () => go(1));
  $('#next').addEventListener('click', () => go(-1));
  $('#mode').addEventListener('click', (e) => { const m = e.target.closest('[data-mode]')?.dataset.mode; if (!m || m === mode) return; if (m === 'ver') pickVer((sel && sel.from === sel.to && VS.find((x) => x.d === sel.from)?.v) || ver); else pickDay(byV[ver].d); });
  $('#every').addEventListener('click', () => { sel = null; extra = 0; draw(); });
  $('#since').addEventListener('click', () => { mode = 'day'; touched = true; const later = VS.filter((x) => newer(x.v, read) > 0); sel = { from: later.at(-1).d, to: LAST, after: read }; extra = 0; draw(true); toMonth(); });
  $('#more button').addEventListener('click', () => { extra++; draw(); });
  main.addEventListener('click', (e) => { const v = e.target.closest('[data-v]'), d = e.target.closest('[data-day]'); if (v) pickVer(v.dataset.v); if (d) pickDay(d.dataset.day); });

  // Arrow keys walk the calendar's days and the versions; one tooltip for both.
  const tip = document.createElement('div');
  tip.className = 'cal-tip'; tip.hidden = true; main.append(tip);
  const showTip = (e) => {
    const b = e.target.closest?.('[data-tip]');
    tip.hidden = !(b && cal.contains(b));
    if (tip.hidden) return;
    const r = b.getBoundingClientRect();
    tip.textContent = b.dataset.tip;
    tip.style.left = `${Math.min(innerWidth - tip.offsetWidth - 6, Math.max(6, r.x + r.width / 2 - tip.offsetWidth / 2))}px`;
    tip.style.top = `${r.y - tip.offsetHeight - 7}px`;
  };
  document.addEventListener('pointerover', showTip);
  cal.addEventListener('focusin', showTip);
  cal.addEventListener('focusout', () => { tip.hidden = true; });
  addEventListener('scroll', () => { tip.hidden = true; }, { passive: true, capture: true });
  cal.addEventListener('keydown', (e) => {
    const b = e.target.closest('[data-d], [data-v]'), days = b?.dataset.d, n = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: days ? -7 : -5, ArrowDown: days ? 7 : 5 }[e.key];
    if (!n || !b) return;
    const list = [...cal.querySelectorAll(days ? '[data-d]' : `[data-m="${b.closest('.month').dataset.m}"] [data-v]`)];
    const to = days ? cal.querySelector(`[data-d="${add(days, n)}"]`) : list[list.indexOf(b) + n];
    if (!to) return;
    e.preventDefault();
    for (const x of cal.querySelectorAll('[tabindex="0"]')) x.tabIndex = -1;
    to.tabIndex = 0;
    to.focus();
  });

  // A highlight opens in a window with its words and where to find it; without its words, its link goes to its version.
  // ‹ and ›, or the arrow keys, go through the cards it was opened among.
  const box = $('dialog'), known = (a) => HI.find((y) => y.id === a?.dataset.e);
  let set = [], nth = 0;
  const showOne = (n) => {
    const a = set[n], x = known(a);
    if (!x) return;
    const held = document.activeElement?.dataset.turn;
    nth = n;
    const src = a.querySelector('img').getAttribute('src');
    box.innerHTML = `${x.clip ? `<video class="pic" src="/play/whats-new/${esc(x.clip)}" poster="${esc(src)}" aria-label="${esc(x.alt)}" muted loop playsinline controls${calm.matches ? '' : ' autoplay'}></video>` : `<img class="pic" src="${esc(src)}" alt="${esc(x.alt)}" width="1080" height="720">`}<h2>${esc(x.name)}</h2><p>${esc(x.text)}</p>${x.find ? `<p><b>Find it:</b> ${esc(x.find)}</p>` : ''}${x.more ? `<p><a class="lnk" href="${esc(x.more[1])}">${esc(x.more[0])}</a></p>` : ''}<div class="row">${set.length > 1 ? `<span class="turn"><button type="button" data-turn="-1" aria-label="The highlight before"${n ? '' : ' disabled'}>‹</button><b>${n + 1} of ${set.length}</b><button type="button" data-turn="1" aria-label="The next highlight"${n < set.length - 1 ? '' : ' disabled'}>›</button></span>` : '<span></span>'}<button type="button" class="btn" data-shut>Close</button></div>`;
    box.setAttribute('aria-label', x.name);
    if (!box.open) box.showModal();
    box.scrollTop = 0;
    (box.querySelector(`[data-turn="${held}"]:not(:disabled)`) || box.querySelector('[data-shut]')).focus({ preventScroll: true });
  };
  main.addEventListener('click', (e) => {
    const a = e.target.closest('[data-e]');
    if (!known(a) || e.metaKey || e.ctrlKey || e.shiftKey) return;
    e.preventDefault();
    set = [...a.closest('.hi, [data-hi]').querySelectorAll('[data-e]')].filter(known);
    showOne(set.indexOf(a));
  });
  box.addEventListener('click', (e) => { const t = e.target.closest('[data-turn]'); if (t) showOne(nth + +t.dataset.turn); else if (e.target === box || e.target.closest('[data-shut]')) box.close(); });
  addEventListener('keydown', (e) => {
    const by = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
    // A clip's own controls use the arrows to wind it.
    if (!by || !box.open || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.target.closest?.('video')) return;
    e.preventDefault();
    showOne(nth + by);
  });
  box.addEventListener('close', () => { box.innerHTML = ''; });

  $('[data-live]').hidden = false;
  if (!fromHash(true)) { draw(); toMonth(); }
  addEventListener('hashchange', () => fromHash(true));
  // A new width (a turned phone, a late font) puts the picked month back in view; a phone's address bar changes only the height.
  let wide = 0;
  new ResizeObserver(() => { if (cal.clientWidth !== wide) { wide = cal.clientWidth; toMonth(); } }).observe(cal);
})();
