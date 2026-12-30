// The numbers page (/numbers/, src/NumbersPage.php): the month card, by hand. One day is picked (the range input holds it);
// the headline, the tiles, the butterfly and the second card's rows all show the month up to that day. A tile puts its own
// count on the chart. The second card has a strip of bars for each thing, every strip to its own scale, on one line of days.
(() => {
  const card = document.querySelector('[data-nums]');
  if (!card) return;
  const data = JSON.parse(document.querySelector('[data-nums-data]').textContent);
  const DAY = 864e5, start = Date.parse(`${data.from}T00:00:00Z`), last = data.counts.players.length - 1;
  const $ = (q) => card.querySelector(q);
  const svg = $('svg'), plot = $('.nums-plot'), fly = $('.nums-fly'), tip = $('.nums-tip'), range = $('input[type=range]'), out = $('output'), play = $('.nums-play');
  const tiles = [...card.querySelectorAll('.nums-tile')], tabs = [...card.querySelectorAll('.nums-tab')];
  const calm = matchMedia('(prefers-reduced-motion: reduce)');
  const word = (i, o) => new Date(start + i * DAY).toLocaleDateString('en-US', { timeZone: 'UTC', ...o });
  const short = (i) => word(i, { month: 'short', day: 'numeric' }), long = (i) => word(i, { month: 'long' });
  const full = (n) => n.toLocaleString('en-US');

  // Each count as running totals, so any stretch of days is one subtraction.
  const run = {};
  for (const [k, v] of Object.entries(data.counts)) { let n = 0; run[k] = v.map((x) => (n += x)); }
  const row = (key) => (key === 'hours' ? 'seconds' : key);
  const upTo = (key, i) => (i < 0 ? 0 : run[row(key)][i]);
  const from = (key) => { const s = data.since[row(key)]; return s ? (Date.parse(`${s}T00:00:00Z`) - start) / DAY : 0; };
  const total = (key, a, b) => {
    if (b < from(key)) return null;
    const n = upTo(key, b) - (key === 'players' ? 0 : upTo(key, a - 1));
    return key === 'hours' ? Math.floor(n / 3600) : n;
  };
  const oneDay = (key, i) => (i < from(key) ? null : key === 'hours' ? Math.round(data.counts.seconds[i] / 3600) : data.counts[row(key)][i]);
  // NumbersPage::shown has the same rule.
  const shown = (key, n) => {
    if (n === null) return 'Not counted yet';
    const step = key === 'hours' && n >= 1000 ? 100 : key === 'quoins' && n >= 10000 ? 1000 : 1;
    return full(Math.floor(n / step) * step) + (step > 1 ? '+' : '');
  };

  const months = [];
  for (let i = 0; i <= last; i++) {
    const key = new Date(start + i * DAY).toISOString().slice(0, 7);
    if (months.at(-1)?.key !== key) {
      const d = new Date(start + i * DAY);
      months.push({ key, a: i, days: new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate() });
    }
    months.at(-1).b = i;
  }
  const span = months.at(-1).a + months.at(-1).days;
  const words = Object.fromEntries(tiles.map((t) => [t.dataset.key, t.dataset.many])), one = Object.fromEntries(tiles.map((t) => [t.dataset.key, t.dataset.one]));
  const say = (key, n) => (n === null ? 'Not counted yet' : `${full(n)} ${n === 1 ? one[key] : words[key]}`);
  const grow = document.querySelector('[data-nums-grow]'), rows = [...grow.querySelectorAll('.nums-row')], foot = grow.querySelector('.nums-axis');
  const NEWS = '/whats-new/';

  let month = card.dataset.month, key = 'players', day = last, box = null, timer = 0, strip = null;
  const stretch = () => (month === 'all' ? { a: 0, b: last } : months.find((m) => m.key === month));

  const el = (name, attrs, text) => { const e = document.createElementNS('http://www.w3.org/2000/svg', name); for (const k in attrs) e.setAttribute(k, attrs[k]); if (text !== undefined) e.textContent = text; return e; };
  const nice = (v) => { const p = 10 ** Math.floor(Math.log10(Math.max(v, 1))); return [1, 2, 2.5, 5, 10].map((m) => m * p).find((s) => v / s <= 4 && s >= 1) ?? p * 10; };

  function bars(m, vals, x, height, base, slot) {
    const wide = Math.max(1, Math.min(24, slot - (slot > 6 ? 2 : 1))), r = Math.min(4, wide / 2), all = [];
    for (let i = m.a; i <= m.b; i++) {
      if (!vals[i]) continue;
      const tall = Math.max(2, height(vals[i])), k = Math.min(r, tall), l = x(i) - wide / 2;
      all.push(el('path', { d: `M${l},${base} v${-(tall - k)} q0,${-k} ${k},${-k} h${wide - 2 * k} q${k},0 ${k},${k} v${tall - k} Z`, class: 'bar', 'data-i': i }));
    }
    return all;
  }
  const names = (l, r, slot, base, big) => months.flatMap((m) => {
    const { a, b } = stretch(), from = l + m.a * slot;
    return [el('line', { x1: from, x2: from, y1: base, y2: base + 7, class: 'axis' }), el('text', { x: from + (m.days * slot) / 2, y: base + 24, class: `name${m.a >= a && m.b <= b ? ' on' : ''}` }, slot * m.days < big ? word(m.a, { month: 'short' }) : long(m.a))];
  }).concat(el('line', { x1: r, x2: r, y1: base, y2: base + 7, class: 'axis' }), el('line', { x1: l, x2: r, y1: base, y2: base, class: 'axis' }));

  // The second card's strips.
  function drawRows() {
    const w = foot.querySelector('svg').clientWidth, slot = w / span, { a, b } = stretch(), x = (i) => (i + 0.5) * slot, H = 40;
    if (!w) return;
    strip = { x, slot };
    for (const row of rows) {
      const s = row.querySelector('svg'), vals = data.counts[row.dataset.row], top = Math.max(1, ...vals);
      s.setAttribute('viewBox', `0 0 ${w} ${H}`);
      s.replaceChildren(el('line', { x1: 0, x2: w, y1: H - 1, y2: H - 1, class: 'grid' }), el('line', { class: 'now', y1: 0, y2: H }), ...months.map((m) => { const g = el('g', { class: m.a >= a && m.b <= b ? 'on' : 'off' }); g.append(...bars(m, vals, x, (v) => (v / top) * (H - 4), H - 1, slot)); return g; }));
    }
    const s = foot.querySelector('svg');
    s.setAttribute('viewBox', `0 0 ${w} 30`);
    s.replaceChildren(...names(0, w, slot, 1, 86));
  }
  // One day read across every strip: the day picked, or the one under the mouse.
  function readRows(i) {
    if (!strip) return;
    grow.querySelector('[data-nums-day]').textContent = short(i);
    for (const row of rows) {
      const n = oneDay(row.dataset.row, i);
      row.querySelector('output').textContent = n === null ? '' : full(n);
      const l = row.querySelector('.now'); l.setAttribute('x1', strip.x(i)); l.setAttribute('x2', strip.x(i));
      for (const e of row.querySelectorAll('.bar')) e.classList.toggle('picked', +e.dataset.i === i);
    }
    const iso = new Date(start + i * DAY).toISOString().slice(0, 10), v = data.versions[iso] || [], link = grow.querySelector('[data-nums-link]');
    grow.querySelector('[data-nums-news]').textContent = v.length ? `${short(i)}: ${v.length > 3 ? `${v[0]} to ${v.at(-1)}` : v.join(', ')} released.` : `${short(i)}: no release.`;
    // What's New lists a change under the day it was released, so only a release's day has its own link.
    link.textContent = v.length ? `What’s new on ${short(i)}` : 'What’s New';
    link.href = v.length ? `${NEWS}#${iso}` : NEWS;
  }

  function draw() {
    drawRows();
    const w = plot.clientWidth, h = plot.clientHeight, line = key === 'players';
    if (!w) return;
    const L = 4, R = 14, T = 58, B = 34;
    const vals = data.counts.players.map((_, i) => (line ? upTo('players', i) : oneDay(key, i) ?? 0));
    const top = Math.max(1, ...vals), step = nice(top), base = h - B;
    const slot = (w - L - R) / span, x = (i) => L + (i + 0.5) * slot, y = (v) => base - (v / top) * (base - T);
    box = { x, y, slot, L, base, vals, w };
    svg.setAttribute('viewBox', `0 0 ${w} ${h}`);
    const parts = [];
    for (let v = step; v <= top; v += step) parts.push(el('line', { x1: L, x2: w - R, y1: y(v), y2: y(v), class: 'grid' }), el('text', { x: L, y: y(v) - 5, class: 'tick' }, full(v)));
    const { a, b } = stretch();
    for (const m of months) {
      const on = m.a >= a && m.b <= b;
      const g = el('g', { class: on ? 'on' : 'off' });
      if (line) {
        const p = []; for (let i = Math.max(0, m.a - 1); i <= m.b; i++) p.push(`${x(i).toFixed(1)},${y(vals[i]).toFixed(1)}`);
        g.append(el('path', { d: `M${p[0].split(',')[0]},${base} L${p.join(' L')} L${x(m.b).toFixed(1)},${base} Z`, class: 'wash' }), el('polyline', { points: p.join(' '), class: 'curve' }));
      } else {
        g.append(...bars(m, vals, x, (v) => base - y(v), base, slot));
      }
      parts.push(g);
    }
    parts.push(...names(L, w - R, slot, base, 86));
    if (line) for (const m of months) if (m.b !== day) parts.push(el('circle', { cx: x(m.b), cy: y(vals[m.b]), r: 5, class: 'dot' }));
    parts.push(el('line', { class: 'hair', y1: T - 20, y2: base, visibility: 'hidden' }), el('line', { class: 'now', y1: 0, y2: base }), el('circle', { class: 'dot here', r: 6 }), el('text', { class: 'big' }));
    svg.replaceChildren(...parts);
    point();
  }

  // Everything that follows the day picked.
  function point() {
    const { a, b } = stretch(), n = total('players', 0, day), before = upTo('players', a - 1);
    const place = month === 'all' ? '' : ` in ${long(a)}`;
    $('[data-nums-title]').textContent = before > 0 ? `From ${full(before)} to ${full(n)} players${place}` : `From nobody to ${full(n)} players${place}`;
    const whole = month !== 'all' && day === a + months.find((m) => m.key === month).days - 1;
    for (const e of document.querySelectorAll('[data-nums-range]')) e.textContent = month === 'all' ? `Since the start, up to ${short(day)}` : `In ${long(a)}${whole ? '' : `, up to ${short(day)}`}`;
    for (const r of rows) r.querySelector('b').textContent = shown(r.dataset.row, total(r.dataset.row, a, day));
    readRows(day);
    for (const t of tiles) {
      const v = total(t.dataset.key, a, day), big = t.querySelector('b');
      big.textContent = shown(t.dataset.key, v);
      big.toggleAttribute('data-none', v === null);
      const f = t.dataset.key === 'towers' ? total('floors', a, day) : 0;
      t.querySelector('span').textContent = (v === 1 ? t.dataset.one : t.dataset.many) + (f ? `, ${full(f)} ${f === 1 ? 'floor' : 'floors'}` : '');
    }
    range.min = a; range.max = b; range.value = day;
    const about = key === 'players' ? say(key, upTo(key, day)) : say(key, oneDay(key, day));
    range.setAttribute('aria-valuetext', `${word(day, { month: 'long', day: 'numeric' })}: ${about}`);
    out.textContent = short(day);
    if (!box) return;
    const cx = box.x(day), cy = box.y(box.vals[day]), line = key === 'players';
    const set = (q, at) => { const e = svg.querySelector(q); for (const k in at) e.setAttribute(k, at[k]); return e; };
    set('.now', { x1: cx, x2: cx, y1: cy, visibility: line ? 'visible' : 'hidden' });
    set('.here', { cx, cy, visibility: line ? 'visible' : 'hidden' });
    // The butterfly stands on the point, inside the card; the number is on its left, or past it near the left edge.
    const wing = fly.offsetWidth, fx = Math.min(cx - 6, box.w + 12 - wing), left = cx < 90;
    fly.style.transform = `translate(${fx}px, ${cy - wing * 0.88}px)`;
    set('.big', { x: left ? cx + wing + 2 : Math.min(cx - 12, fx - 4), y: Math.max(cy - 10, 26), 'text-anchor': left ? 'start' : 'end' }).textContent = !line && oneDay(key, day) === null ? '' : full(box.vals[day]);
    for (const e of svg.querySelectorAll('.bar')) e.classList.toggle('picked', +e.dataset.i === day);
  }

  function pickMonth(m, end = true) {
    month = m;
    if (end) day = stretch().b;
    for (const t of tabs) t.dataset.month === m ? t.setAttribute('aria-current', 'true') : t.removeAttribute('aria-current');
    history.replaceState(null, '', `?month=${m}`);
  }
  // A day in another month goes to that month.
  function pickDay(i) {
    day = Math.max(0, Math.min(last, i));
    const s = stretch();
    if (day < s.a || day > s.b) { pickMonth(months.find((m) => day >= m.a && day <= m.b).key, false); draw(); } else if (key === 'players') draw(); else point();
  }
  function pickTile(k) {
    key = k;
    for (const t of tiles) t.setAttribute('aria-pressed', String(t.dataset.key === k));
    const w = words[k];
    $('.nums-chart [data-nums-label]').textContent = k === 'players' ? 'Players so far' : `${w[0].toUpperCase()}${w.slice(1)}, each day`;
    draw();
  }

  function stop() { cancelAnimationFrame(timer); timer = 0; play.textContent = 'Play'; card.classList.remove('playing'); }
  play.addEventListener('click', () => {
    if (timer) return stop();
    const { a, b } = stretch(), at = day >= b ? a : day, each = (b - a > 40 ? 9000 : 6000) / (b - a || 1);
    play.textContent = 'Pause';
    card.classList.add('playing');
    let t0 = 0, shownDay = -1;
    const tick = (t) => {
      t0 ||= t;
      const i = Math.min(b, at + Math.floor((t - t0) / each));
      if (i !== shownDay) { shownDay = i; pickDay(i); }
      if (i >= b) stop(); else timer = requestAnimationFrame(tick);
    };
    timer = requestAnimationFrame(tick);
  });

  range.addEventListener('input', () => { stop(); pickDay(+range.value); });
  for (const t of tiles) t.addEventListener('click', () => pickTile(t.dataset.key));
  for (const t of tabs) t.addEventListener('click', (e) => { if (e.metaKey || e.ctrlKey || e.shiftKey) return; e.preventDefault(); stop(); pickMonth(t.dataset.month); draw(); });

  const under = (e) => Math.max(0, Math.min(last, Math.floor((e.clientX - plot.getBoundingClientRect().left - box.L) / box.slot)));
  const hush = () => { tip.hidden = true; svg.querySelector('.hair')?.setAttribute('visibility', 'hidden'); };
  let held = false;
  // Pressing or dragging on the strips picks the day too; the mouse alone only reads it.
  const column = (e) => { const s = foot.getBoundingClientRect(), i = Math.floor((e.clientX - s.left) / strip.slot); return i < 0 || e.clientX > s.right || !e.target.closest('.nums-set, .nums-axis') ? null : Math.min(last, i); };
  let pulling = false;
  grow.addEventListener('pointerdown', (e) => { const i = e.button || !e.target.closest('svg') ? null : column(e); if (i === null) return; pulling = true; stop(); pickDay(i); });
  grow.addEventListener('pointermove', (e) => { const i = column(e); if (pulling) { if (i !== null && i !== day) pickDay(i); } else if (e.pointerType === 'mouse' && !timer) readRows(i ?? day); });
  for (const n of ['pointerup', 'pointercancel']) addEventListener(n, () => { pulling = false; });
  grow.addEventListener('pointerleave', () => { if (!pulling && !timer) readRows(day); });
  plot.addEventListener('pointerdown', (e) => { if (e.button) return; held = true; plot.setPointerCapture(e.pointerId); stop(); hush(); pickDay(under(e)); });
  plot.addEventListener('pointermove', (e) => {
    const i = under(e);
    if (held) { if (i !== day) pickDay(i); return; }
    if (e.pointerType !== 'mouse' || timer) return;
    const b = document.createElement('b'), more = document.createElement('span');
    b.textContent = word(i, { month: 'long', day: 'numeric' });
    more.textContent = key === 'players' ? `${say(key, upTo(key, i))}, ${full(data.counts.players[i])} new` : say(key, oneDay(key, i));
    tip.replaceChildren(b, more);
    tip.hidden = false;
    const x = box.x(i), wide = tip.offsetWidth, hair = svg.querySelector('.hair');
    hair.setAttribute('visibility', 'visible'); hair.setAttribute('x1', x); hair.setAttribute('x2', x);
    tip.style.left = `${x + 14 + wide > box.w ? x - 14 - wide : x + 14}px`;
    tip.style.top = `${Math.max(0, Math.min(box.base - 60, box.y(box.vals[i]) + 14))}px`;
  });
  for (const n of ['pointerup', 'pointercancel']) plot.addEventListener(n, () => { held = false; });
  plot.addEventListener('pointerleave', hush);

  day = stretch().b;
  card.classList.add('live');
  $('.nums-chart').hidden = false;
  grow.classList.add('live');
  foot.hidden = false;
  if (calm.matches) card.classList.add('calm');
  pickTile('players');
  const seen = new ResizeObserver(draw);
  seen.observe(plot);
  seen.observe(foot);
})();
