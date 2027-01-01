/**
 * The /chat/ app for signed-in players (Austin 2026-11-04: the game's Social drawer as a full-screen chat
 * app). src/CommunityPages.php draws the frame (the rail, the conversation, the thread panel and Who's
 * around) and the first channel's lines; this keeps it live:
 *
 * - The rail: Channels (Global Chat, Live Help, the Trade Channel as the game allows them, with unread
 *   marks), Groups (the chats of the groups you are in, drawn by the page: chan:group-<id>, read and written
 *   as a channel is, through the same routes and socket; Austin 2026-12-02, idea I338), Chats (your IMs,
 *   newest first: groddle/v1/chat/ims), Buddies (groddle/v1/buddies, online and
 *   where from the realtime server), Boards (links; the topics are server-drawn pages in the same frame).
 * - A conversation: a channel's or an IM's lines as the drawer draws them (time lines after a gap, "name
 *   words", links that ask before another site, reactions as chips, the add-reaction button), Earlier
 *   messages at the top (and when you scroll up to it), the rounded input at the bottom.
 * - Reply in thread on any line: the thread slides in on the right with its own box; a line with replies
 *   says "N replies · <last>". IM threads are the two players'.
 * - Who's around (presence.go): everyone online you may see, in the game, on the web or idle, buddies with
 *   their street; Appear offline (groddle/v1/account/presence).
 * - Live: a realtime socket with the site's web ticket (groddle/v1/realtime {"via":"web"}, the server's
 *   web.go) brings channel lines, reactions, thread replies, IMs, presence and new board posts as they
 *   happen. When it can't connect, the open conversation is polled every POLL_MS (Who's around waits for
 *   the socket) and it tries again with a growing wait.
 *
 * - The game's own notices (W316: a new player's welcome, an event, a hall open, who joined a group's chat):
 *   the socket's channel_note, drawn in italics where they came as the game's drawer has them. Live only:
 *   nothing keeps them, so a page opened later has none.
 * - Links: /chat/?c=global#l<id> opens the channel at a line (earlier messages come in until it shows),
 *   #t<id> opens a line's thread (Copy link to this line), #t<id>-<reply> at that reply. The bell's
 *   mentions, thread replies and IMs go to the very line, however far back it is (SEEK_MAX).
 * - The bell (notifications.js): told when the socket brings something that may be a notification,
 *   asked what is being looked at (read at once), and opens a conversation or thread in place.
 * - Deleted lines (Austin 2026-11-07): an administrator's Delete line (chat-menus.js, main[data-chat-admin]),
 *   and a player's own for ten minutes after they said it (Austin 2026-12-24, ownLineAt)
 *   asks groddle/v1/chat/channels/<key>/lines/<lid> (DELETE); the line, or the thread reply, goes at once
 *   for everyone reading (the socket's chat_deleted; a page polling gets the lids in "gone"), and a thread
 *   open on a deleted line closes.
 * - Right-click menus (chat-menus.js) through menuApi(); Mute keeps a channel's or chat's count quiet
 *   on this browser; the players you block are listed last under Buddies, so Unblock stays in reach.
 *
 * - Moving around (chat-nav.js): every view is a real address. A conversation, a thread opened or
 *   closed, and the boards' pages come in place with pushState, the socket staying connected; Back
 *   and Forward bring each back (nav.app.show), and a conversation you come back to keeps its place
 *   (c.scroll) while a new one starts at its newest line.
 *
 * Phones: the rail is one screen and a conversation another (main[data-cx-view]); "‹ Chats" goes back.
 * QA: main[data-cx-live] ("on" | "off"), [data-cx-conv] on the open conversation, window.groddleChat.
 */
// The page's key on this one too: a bare path sits in a browser's cache for a year and goes out of step with the rest.
const { MUTED_KEY, chatsWithMute, convPath, editableKey, groupOf, isQuiet, lineHash, ownDeleteOpen, readMuted, webChannel } = await import(`./chat-pure.js${new URL(import.meta.url).search}`);
const { bindChatBox, chatLines } = await import(`./chat-box.js${new URL(import.meta.url).search}`);

// community.js hands over its helpers (start()): one copy of them and of its state.
let main; let call; let say; let SAID; let openPicker; let live; let lineReact; let topicNow; let notif; let nav; let grow; let touchKeys;

const POLL_MS = 3000;
const WATCH_MS = 30 * 60 * 1000;
const ACTIVE_MS = 30 * 1000;
const TIME_GAP_MS = 5 * 60 * 1000;
const EARLIER_MAX = 400;
/** A notification or a link may go this much further back for its line (a busy day of Global Chat). */
const SEEK_MAX = 3000;
let ME = 0;
const CHANNELS = { global: 'Global Chat', help: 'Live Help', trade: 'Trade Channel' };
const ICON = {
  react: '<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M9 3.2a6 6 0 1 0 5.8 7.4M6.6 11.4c.6 1 1.6 1.6 2.8 1.6s2.2-.6 2.8-1.6M7 8h.01M11.6 8h.01M15.5 2.5v5M13 5h5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>',
  thread: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 4.5h10v6.5H8l-3 2.5V11H3z"/><path d="M15 8h2v6.5h-1.5V17l-3-2.5H10"/></svg>',
  edit: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M13.8 3.6a1.8 1.8 0 0 1 2.6 2.6l-9 9-3.6.9.9-3.6 9.1-8.9z"/><path d="m11.8 5.6 2.6 2.6"/></svg>',
  send: '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3.5 10 16.5 4l-4 12-2.5-5z"/></svg>',
  back: '<svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="m7.5 3-3 3 3 3"/></svg>',
};
const WORDS = {
  offline: 'Offline',
  game: 'In the game',
  web: 'On the web',
  idle: 'Idle',
  you: 'You',
  hidden: 'You appear offline',
  aroundDown: 'Who\'s around shows once the live connection is back. Trying again…',
  aroundNone: 'Nobody else is around right now.',
  noBuddies: 'No buddies yet. Add players from their page or in the game.',
  noIms: 'Your IMs show here.',
  blocked: 'Blocked. Right-click to unblock.',
  reactLive: 'Reactions need the live connection. Try again in a moment.',
  threadOld: 'That thread is not open to you.',
  lineGone: 'That line was deleted.',
  replies: (n) => (n === 1 ? '1 reply' : `${n} replies`),
  earlier: 'Earlier messages',
  noEarlier: 'No earlier messages',
};

const $ = (sel, root = document) => root.querySelector(sel);
function el(tag, attrs = {}, text = '') {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) if (v !== null && v !== undefined && v !== false) n.setAttribute(k, v === true ? '' : String(v));
  if (text) n.textContent = text;
  return n;
}

/** The drawer's colour slot (js/ui/social-drawer.js avatarOf). */
function hueOf(name) {
  const s = String(name || '?').trim() || '?';
  let h = 0;
  for (const ch of s) h = (h * 31 + ch.codePointAt(0)) >>> 0;
  return h % 8;
}
/**
 * Throttled avatar tile loader: limits concurrent /players/<id>/tile fetches so opening /chat/
 * or /chat/idea-list/ with 50+ players never bursts past Kinsta's Nginx phpzone rate limit.
 */
const TILE_MAX_INFLIGHT = 6;
const tileLoaded = new Set();
const tilePending = new Map(); // url -> Set<HTMLElement>
const tileQueue = [];
let tileInFlight = 0;

function mountTile(span, url) {
  if (!span || !span.isConnected) return;
  if (span.querySelector('img')) return;
  const img = el('img', { src: url, alt: '', decoding: 'async' });
  const dot = span.querySelector('.cx-dot');
  span.replaceChildren(img, ...(dot ? [dot] : []));
}

function pumpTiles() {
  while (tileInFlight < TILE_MAX_INFLIGHT && tileQueue.length) {
    const url = tileQueue.shift();
    const targets = tilePending.get(url);
    if (!targets || !targets.size) { tilePending.delete(url); continue; }
    // Drop detached targets (e.g. re-rendered lists) before spending a network slot.
    for (const s of [...targets]) if (!s.isConnected) targets.delete(s);
    if (!targets.size) { tilePending.delete(url); continue; }
    tileInFlight += 1;
    const probe = new Image();
    probe.decoding = 'async';
    const done = (ok) => {
      tileInFlight = Math.max(0, tileInFlight - 1);
      const waiting = tilePending.get(url);
      tilePending.delete(url);
      if (ok) {
        tileLoaded.add(url);
        if (waiting) for (const s of waiting) mountTile(s, url);
      }
      pumpTiles();
    };
    probe.onload = () => done(true);
    probe.onerror = () => done(false);
    probe.src = url;
  }
}

function enqueueTile(span, url) {
  if (tileLoaded.has(url)) { mountTile(span, url); return; }
  let set = tilePending.get(url);
  if (!set) {
    set = new Set();
    tilePending.set(url, set);
    tileQueue.push(url);
  }
  set.add(span);
  pumpTiles();
}

const tileObserver = typeof IntersectionObserver === 'function'
  ? new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (!entry.isIntersecting) continue;
      const span = entry.target;
      tileObserver.unobserve(span);
      const url = span.dataset.tileSrc;
      if (url) {
        delete span.dataset.tileSrc;
        enqueueTile(span, url);
      }
    }
  }, { rootMargin: '120px' })
  : null;

function avatar(name, cls = 'cx-av-lg', { tile = null, status = '' } = {}) {
  const s = String(name || '?').trim() || '?';
  const a = el('span', { class: `cx-av ${cls}`, 'data-hue': hueOf(s), 'aria-hidden': 'true' });
  if (tile && tileLoaded.has(tile)) {
    a.append(el('img', { src: tile, alt: '', decoding: 'async' }));
  } else {
    a.textContent = [...s][0].toUpperCase();
    if (tile) {
      if (tileObserver) {
        a.dataset.tileSrc = tile;
        tileObserver.observe(a);
      } else {
        enqueueTile(a, tile);
      }
    }
  }
  if (status) a.append(el('span', { class: 'cx-dot', 'data-status': status }));
  return a;
}
function clockLabel(ms) {
  return new Date(ms).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}
// Austin 2026-11-12: a day line where the day changes ("Today", "Yesterday", "Wednesday, Nov 11"; the year when not this one).
function dayKey(ms) {
  const d = new Date(ms);
  return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
}
function dayLabel(ms, now = Date.now()) {
  const d = new Date(ms);
  const today = new Date(now);
  const y = new Date(now - 86400000);
  if (dayKey(ms) === dayKey(today.getTime())) return 'Today';
  if (dayKey(ms) === dayKey(y.getTime())) return 'Yesterday';
  const o = { weekday: 'long', month: 'short', day: 'numeric' };
  if (d.getFullYear() !== today.getFullYear()) o.year = 'numeric';
  return d.toLocaleDateString([], o);
}

// Links in what was said (the game's js/chat-links.js: http and https only; another site asks first).
let links = null;
// What the game's list over the box needs (js/ui/chat-picker.js, I1339 and I1340): pictures after ":", players after "@".
let picker = null;
const boxes = [];
import('/js/chat-links.js').then((m) => {
  links = m;
  m.setMyName?.(document.querySelector('[data-me-name]')?.dataset.meName || '');
  const c = open && convs.get(open);
  if (c) redraw(c);
  if (threadOpen && typeof redrawThread === 'function') redrawThread();
}).catch(() => { links = null; });
// I1371: a route shared in chat opens the game with the route's card (the streets are read again there: map-routes-feature urlRouteSetup).
window.addEventListener('groddle:chat-game-link', (e) => {
  const id = String(e.detail?.id || '');
  // W526: an item opens its Encyclopedia page, a place the world map with the street picked (world.js readHash).
  if (e.detail?.kind === 'item' && /^[a-z0-9_]{1,64}$/.test(id)) window.open(`/encyclopedia/items/${id}/`, '_blank', 'noopener');
  if (e.detail?.kind === 'location' && /^\d{1,4}#/.test(id)) window.open(`/world/#place=${id.split('#')[0]}:${encodeURIComponent(e.detail.label || '')}`, '_blank', 'noopener');
  if (e.detail?.kind === 'route' && /^G[A-Z0-9]{8,20}(,G[A-Z0-9]{8,20}){0,7}$/.test(id)) window.open(`/play/online/#route=${id}`, '_blank', 'noopener');
});
import('/js/ui/chat-picker.js').then((m) => { picker = m; for (const b of boxes.splice(0)) bindList(...b); }).catch(() => { picker = null; });
/** The list for one box; `room`: whether players can be called there (not in an IM). A box from before the module is here waits for it. */
function bindList(field, form, room = true) {
  if (!picker) boxes.push([field, form, room]);
  else if (field?.isConnected !== false) picker.bindChatPicker(field, { form, names: () => (room ? callable() : []) });
}
/** Who may be called: the players around, your buddies, then everyone whose words are here. */
function callable() {
  const names = [...[...around.values()].map((p) => p.name), ...buddies.list.map((b) => b.name), ...(picker?.knownNames?.() || [])];
  const me = String(main?.dataset.meName || '').toLowerCase();
  return [...new Set(names.filter((n) => n && String(n).toLowerCase() !== me))];
}
function words(node, text) {
  if (links?.appendLinkedText) links.appendLinkedText(node, String(text || ''), { doc: document });
  else node.append(document.createTextNode(String(text || '')));
}
// A line in one plain style (the rail's preview): bold words without their stars (I1291, the game's js/chat-style.js).
const plainLine = (text) => { const s = links?.withoutBoldMarks?.(text) ?? text; return links?.plainEmojis?.(s) ?? s; };

/** What stands beside a name: the Team mark and a few words of status (the game's js/name-marks.js; I1008, I1346). */
let marks = null;
import('/js/name-marks.js').then((m) => {
  if (!m.teamMark) return;
  marks = m;
  m.onNameMarks(() => {
    const c = open && convs.get(open);
    if (c) redraw(c);
    statusOwn?.draw();
    drawBuddies();
    drawAround();
  });
  if (ME) loadMarks();
}).catch(() => { marks = null; });
/** The team, as the site's answer names it; it comes with the name colours. */
let teamIds = null;
let teamLabels = null;
let statusOwn = null;
async function loadMarks() {
  if (!marks) return;
  if (teamIds) marks.setTeam(teamIds, teamLabels);
  const r = await call('status-words');
  if (!r.ok) return;
  marks.setStatusWords(r.data?.words);
  const list = $('[data-cx-buddies]', main);
  if (statusOwn || !list || main.dataset.canPost !== '1') return;
  statusOwn = marks.statusControl({
    mine: () => ME,
    save: async (text, hours) => {
      const x = await call('account/status-words', { method: 'PUT', body: { text, hours } });
      if (!x.ok) return x.data?.message || marks.STATUS_TEXT.failed;
      marks.setStatusWord(ME, x.data.text, x.data.until);
      return '';
    },
    className: 'cx-status',
  });
  list.before(statusOwn.node);
}
/** A name in the lists, with its mark, and the player's status under it. */
function namedNodes(id, text) {
  const label = el('span', { class: 'cx-label' }, text);
  const [mark, status] = marks ? [marks.teamMark(id), marks.statusNode(id)] : [];
  if (mark) label.append(' ', mark);
  return status ? [label, status] : [label];
}

/**
 * The dots while somebody writes in a group's chat or an IM (the game's js/chat-typing.js), once the server
 * says it passes them on.
 */
let typing = null;
/** I922: what a chat helper has here (the game's js/chat-helpers.js), as the site says; null for anyone else. */
let helpers = null;
let help = null;
let helpAnswer = null;
import('/js/chat-helpers.js').then((m) => { helpers = m; takeHelp(helpAnswer); }).catch(() => { helpers = null; });
function takeHelp(answer) {
  helpAnswer = answer;
  help = helpers?.helpOf(answer) || null;
  for (const b of document.querySelectorAll('[data-cx-slow]')) helpers?.dressSlow(b, help, b.dataset.cxSlow);
}
async function slowPress(b) {
  const key = b.dataset.cxSlow;
  const on = !helpers.slowUntil(help, key);
  b.disabled = true;
  const r = await call(`chat/channels/${key}/slow`, { method: 'POST', body: { on } });
  b.disabled = false;
  if (r.ok) takeHelp({ ...helpAnswer, slow: r.data?.slow });
  flash(r.ok ? (on ? helpers.HELPER_TEXT.slowOn : helpers.HELPER_TEXT.slowOff) : r.data?.message || helpers.HELPER_TEXT.failed, !r.ok);
}

/** I1343: one of your Snaps into your line (the game's js/chat-snap-pick.js, its button beside Send). */
let snapPick = null;
import('/js/chat-snap-pick.js').then((m) => {
  snapPick = m;
  for (const b of document.querySelectorAll('[data-cx-snap]')) readySnap(b);
}).catch(() => { snapPick = null; });
function readySnap(b) {
  if (!snapPick) return;
  b.innerHTML = snapPick.SNAP_PICK_ICON;
  b.title = snapPick.SNAP_PICK_TEXT.button;
  b.setAttribute('aria-label', snapPick.SNAP_PICK_TEXT.button);
  b.hidden = false;
}
const answered = (r) => { if (!r.ok) throw new Error(r.data?.message || ''); return r.data; };
function pickSnap(field) {
  snapPick?.openSnapPick({
    base: location.origin,
    album: async () => answered(await call('snaps')),
    share: async (id) => answered(await call(`snaps/${id}/public`, { method: 'POST', body: { public: true } })),
    pick: (link) => snapPick.putInBox(field, link),
    after: () => snapPick.backToBox(field),
  });
}

import('/js/chat-typing.js').then((m) => {
  if (!m.createTyping) return;
  typing = m.createTyping({
    send(key) {
      const c = convs.get(key);
      const g = groupOf(key);
      if (!c || (c.kind === 'chan' && !g)) return false;
      return send('chat_typing', c.kind === 'im' ? { with: c.id } : { channel: `group:${g}` });
    },
    onChange: (key) => { if (key === open) drawTyping(); },
  });
  typing.live = typingLive;
}).catch(() => { typing = null; });
let typingLive = false;
function drawTyping() {
  const line = $('[data-cx-typing]', pane);
  if (!line) return;
  const text = typing?.text(open) || '';
  line.textContent = text;
  line.hidden = !text;
}

/**
 * Pins and polls (I1345, the game's js/chat-extras.js): a channel's and a group's, from the site
 * (src/ChatExtras.php); the socket tells a change.
 */
let extras = null;
const chatName = (c) => (c?.kind === 'chan' ? String(c.id).replace(/^group-/, 'group:') : '');
const EXTRA_CALLS = {
  load: () => ['extras'],
  pin: (lid, on) => [`pins/${lid}`, { method: on ? 'PUT' : 'DELETE' }],
  poll: (body) => ['polls', { method: 'POST', body }],
  vote: (lid, choices) => [`polls/${lid}/vote`, { method: 'POST', body: { choices } }],
  close: (lid) => [`polls/${lid}/close`, { method: 'POST', body: {} }],
};
import('/js/chat-extras.js').then((m) => {
  if (!m.createExtras) return;
  extras = m.createExtras({
    async ask(what, key, ...rest) {
      const [path, init] = EXTRA_CALLS[what](...rest);
      const r = await call(`chat/channels/${key}/${path}`, init);
      return { ok: r.ok, data: r.data, message: r.data?.message };
    },
    me: () => ME,
    hidden: blocked,
    say: (text) => flash(text),
    drawText: words,
    changed: (chat) => {
      const c = open && convs.get(open);
      if (c && chatName(c) === chat) redraw(c);
    },
  });
  const c = open && convs.get(open);
  if (c?.loaded) redraw(c);
}).catch(() => { extras = null; });

/**
 * Private chats of a few buddies (I1344, the game's js/buddy-chats.js; src/BuddyChats.php): under Chats, each a
 * chat of its own ('chan:group-1000000012'). They come with the groups list; the socket's buddy_chat says that
 * one is new or different.
 */
let fewer = null;
let few = [];
let fewRaw = null;
let fewBuddies = [];
import('/js/buddy-chats.js').then((m) => {
  if (!m.openBuddyChat) return;
  fewer = m;
  const b = $('[data-cx-few-new]', main);
  if (b) b.hidden = false;
  if (fewRaw) takeFew(fewRaw);
}).catch(() => {});
const fewOf = (key) => (groupOf(key) > 1e9 ? groupOf(key) : 0);

function takeFew(raw) {
  if (!Array.isArray(raw)) return;
  fewRaw = raw;
  if (!fewer) return;
  few = fewer.normalizeBuddyChats(raw);
  const list = $('[data-cx-fews]', main);
  if (!list) return;
  for (const [key, row] of [...rows]) {
    if (!fewOf(key) || few.some((c) => c.id === fewOf(key))) continue;
    row.closest('li')?.remove();
    rows.delete(key);
    convs.delete(key);
    if (open === key) openConv('chan:global');
  }
  for (const c of few) {
    const key = `chan:group-${c.id}`;
    const label = fewer.buddyChatLabel(c, ME);
    let row = rows.get(key);
    if (!row) {
      row = el('a', { class: 'cx-row', href: `/chat/?c=group-${c.id}`, 'data-cx-open': key, 'data-cx-group': String(c.id) });
      const txt = el('span', { class: 'cx-txt' });
      const name = el('span', { class: 'cx-name' });
      name.append(el('span', { class: 'cx-label' }), el('small', { class: 'cx-note' }, 'Private'));
      txt.append(name, el('span', { class: 'cx-last', 'data-cx-last': '' }));
      row.append(avatar(label, 'cx-av-lg'), txt, el('span', { class: 'cx-badge', 'data-cx-unread': '', hidden: true }));
      const li = el('li');
      li.append(row);
      list.append(li);
      rows.set(key, row);
    }
    $('.cx-label', row).textContent = label;
    const conv = convs.get(key);
    if (conv && conv.label !== label) {
      conv.label = label;
      const head = open === key && $('.cx-head-name', pane);
      if (head) head.textContent = label;
    }
  }
}

async function fewAsk(what, id, body) {
  const at = `buddy-chats/${id}`;
  const r = await (what === 'new' ? call('buddy-chats', { method: 'POST', body })
    : what === 'add' ? call(`${at}/people`, { method: 'POST', body })
      : what === 'name' ? call(at, { method: 'PUT', body })
        : call(`${at}/people`, { method: 'DELETE' }));
  if (r.ok) {
    keepChats(r.data?.chats);
    takeFew(r.data?.buddyChats);
    // The socket reads the new list, so its lines come.
    const fresh = await watchTokens();
    if (fresh.buddies && fresh.groups) send('web_watch', fresh);
  }
  return { ok: r.ok, message: r.data?.message, id: Number(r.data?.created) || 0 };
}
function fewWindow(id, back) {
  const chat = id ? few.find((c) => c.id === id) : null;
  if (!fewer || (id && !chat)) return;
  fewer.openBuddyChat({ host: document.body, me: ME, chat, buddies: fewBuddies, ask: fewAsk, back, opened: (made) => openConv(`chan:group-${made}`, { focus: true }) });
}

/** The pins over the open chat, and its Poll button where you may ask. */
function drawExtras(c, sec) {
  const chat = chatName(c);
  if (!extras || !chat || !ME) return;
  extras.show(chat);
  const box = $('[data-cx-pins]', sec);
  const rev = String(extras.rev(chat));
  if (box.dataset.rev !== rev) {
    box.dataset.rev = rev;
    const node = extras.pinsNode(chat);
    box.replaceChildren(...(node ? [node] : []));
  }
  const b = $('[data-cx-poll]', sec);
  b.hidden = !(extras.can(chat).poll && main.dataset.canPost === '1');
}
function pollForm(c, sec) {
  const box = $('[data-cx-poll-box]', sec);
  const b = $('[data-cx-poll]', sec);
  const say = $('.cx-say', sec);
  const shut = () => {
    box.replaceChildren();
    say.hidden = false;
    b.setAttribute('aria-expanded', 'false');
  };
  if (box.firstChild) return void shut();
  // A form in the chat's own form would send it: it stands before it.
  const f = extras.pollForm(chatName(c), (sent) => { shut(); if (!sent) b.focus(); });
  box.replaceChildren(f.node);
  say.hidden = true;
  b.setAttribute('aria-expanded', 'true');
  f.focus();
}

/** What is sent: "/spoiler words" is the words covered (I587); '' for nothing to say. */
const outgoing = (text) => links?.spoilerCommand?.(text) ?? text;

// —— State ——

/** key ('chan:global', 'im:9') -> { key, kind, id, label, lines: Map lineId -> line, more, oldest, unread, loaded } */
const convs = new Map();
/** key -> its rail row. */
const rows = new Map();
/** player id -> { id, name, profile, tile, buddy, formerly? } (chat/people). */
const people = new Map();
/** street id -> its name (chat/people streets). */
const streets = new Map();
/** Who's around: id -> the server's entry. */
const around = new Map();
let buddies = { list: [], loaded: false };
/** The players on your own buddy list (buddies.list also holds who added you). */
const held = new Set();
let ims = [];
let open = '';
/** The server's clock less this computer's, ms (each answer's "now"). */
let clockOff = 0;
let thread = null; // { key, parent, lines: [] }
let off = false;
let pane;
let aroundBox;
let threadBox;

function convOf(key) {
  let c = convs.get(key);
  if (!c) {
    const [kind, rawId] = key.split(':');
    const id = kind === 'im' ? Number(rawId) : rawId;
    c = { key, kind, id, label: kind === 'chan' ? CHANNELS[id] || rowLabel(key) || id : nameOf(id), lines: new Map(), notes: [], more: false, oldest: 0, newest: 0, since: 0, unread: 0, loaded: false, scroll: null };
    convs.set(key, c);
  }
  return c;
}
/** A rail row's name (a group's, as the page drew it). */
function rowLabel(key) {
  return main?.querySelector(`[data-cx-open="${CSS.escape(key)}"] .cx-label`)?.textContent || '';
}
function nameOf(id) {
  return people.get(id)?.name || ims.find((x) => x.with.id === id)?.with.name || buddies.list.find((b) => b.id === id)?.name || around.get(id)?.name || 'A player';
}
const lineId = (c, l) => (c.kind === 'chan' ? Number(l.lid) : Number(l.id));
/** Map key in c.lines: channels have monotonic lids; IM line_ids can restart after 14 d in -im-file (matches player-im.js). */
const lineKey = (c, l) => (c.kind === 'chan' ? l.id : `${l.id}:${l.at}`);
/** Find a line in c.lines by numeric id (channels: direct; IMs: newest line with that id). */
function findLine(c, id) {
  if (c.kind === 'chan') return c.lines.get(id) || null;
  let best = null;
  for (const l of c.lines.values()) if (l.id === id && (!best || l.at > best.at)) best = l;
  return best;
}
/** A line's reaction key as the game's drawer has it: l:<lid> for a channel line, im:<with>:<id> for an IM line (l.id is either). */
const reactKey = (c, l) => (c.kind === 'chan' ? `l:${l.id}` : `im:${c.id}:${l.id}`);

/** A line as the conversation keeps it: { id, from, name, text, at, edited, revisions, web, r, th, parent }. */
function normal(c, raw) {
  if (c.kind === 'chan') {
    return {
      id: Number(raw.lid),
      from: Number(raw.id),
      name: String(raw.name || ''),
      text: String(raw.text || ''),
      at: Number(raw.at) || 0,
      edited: Number(raw.edited) || 0,
      revisions: Array.isArray(raw.revisions) ? raw.revisions : null,
      web: raw.web === true,
      r: raw.r || [],
      th: raw.th || null,
    };
  }
  const from = Number(raw.from);
  return { id: Number(raw.id), from, name: from === ME ? (main.dataset.meName || 'You') : nameOf(c.id), text: String(raw.text || ''), at: Number(raw.at) || 0, edited: Number(raw.edited) || 0, revisions: Array.isArray(raw.revisions) ? raw.revisions : null, web: false, r: raw.r || [], th: raw.th || null, parent: Number(raw.parent) || 0 };
}

// —— Drawing a line ——

function chipsNode(c, l) {
  const box = el('span', { class: 'cchan-chips', 'data-reactions-line': '' });
  for (const r of l.r || []) {
    const def = REACT_DEFS.get(r.e);
    if (!def) continue;
    const mine = (r.by || []).some((b) => Number(b.id) === ME);
    const names = (r.by || []).map((b) => (Number(b.id) === ME ? 'You' : b.name));
    const label = `${def.label}: ${names.join(', ')}`;
    const b = el('button', { type: 'button', class: 'cchip cchip-small', 'data-react': r.e, 'aria-pressed': String(mine), title: label, 'aria-label': `${def.glyph || def.label} ${names.length}, ${names.join(', ')}` });
    if (def.art) b.append(el('span', { class: `cchip-art cchip-${r.e}`, 'aria-hidden': 'true' }));
    else b.append(el('span', { class: 'cchip-glyph', 'aria-hidden': 'true' }, def.glyph));
    b.append(el('span', { 'aria-hidden': 'true' }, String(names.length)));
    box.append(b);
  }
  return box;
}
const REACT_DEFS = new Map();

function repliesNode(c, l) {
  if (!l.th || !(l.th.n > 0)) return null;
  const a = el('button', { type: 'button', class: 'cx-replies', 'data-cx-replies': String(l.id) });
  a.innerHTML = ICON.thread;
  a.append(el('span', {}, `${WORDS.replies(l.th.n)} · ${l.th.last?.id === ME ? 'You' : l.th.last?.name || ''}`));
  return a;
}

/**
 * The colour of a name in chat, as the game draws it (its /js/name-colours.js: one of six by player id,
 * or the one the player picked, I1309). Null until the module is here; `on` once the site gave the
 * picks, which is when your own can be changed.
 */
let colours = null;
import('/js/name-colours.js').then((m) => {
  if (!m.playerNameSlot) return;
  colours = { m, on: false };
  repaintNames();
  if (ME) loadColours();
}).catch(() => { colours = null; });

function loadColours() {
  if (!colours?.m.setNamePicks) return;
  call('name-colours').then((r) => {
    if (!r.ok || !colours) return;
    colours.m.setNamePicks(r.data?.picks);
    teamIds = Array.isArray(r.data?.team) ? r.data.team : null;
    teamLabels = r.data?.teamLabels && typeof r.data.teamLabels === 'object' ? r.data.teamLabels : null;
    if (teamIds) marks?.setTeam(teamIds, teamLabels);
    colours.on = main.dataset.canPost === '1';
    const c = open && convs.get(open);
    if (c) redraw(c);
    repaintNames();
  });
}

function nameColour(node, id, name) {
  if (!colours) return;
  // Your own wears your pick, else the page's accent (#2240).
  const slot = id === ME ? colours.m.namePick(ME) : colours.m.playerNameSlot(id, name);
  if (slot === null) delete node.dataset.nameColour;
  else node.dataset.nameColour = String(slot);
}

function repaintNames() {
  for (const li of main?.querySelectorAll('.cchan-line[data-from]') || []) {
    const who = $('.cchan-name', li);
    if (who) nameColour(who, Number(li.dataset.from), li.dataset.name || '');
  }
}

/** Your own pick: `c` 0 to 5, or null for the game's. { ok, message } */
async function pickColour(c) {
  const r = await call('account/name-colour', { method: 'PUT', body: { c } });
  if (r.ok) colours.m.setNamePick(ME, r.data.c);
  return { ok: r.ok, message: r.data?.message || '' };
}

function lineNode(c, l, { inThread = false } = {}) {
  const li = el('li', { class: `cchan-line${l.from === ME ? ' is-mine' : ''}`, 'data-line': String(l.id), 'data-rk': reactKey(c, l), 'data-from': String(l.from), 'data-name': l.name });
  li.append(el('time', { datetime: new Date(l.at).toISOString(), title: new Date(l.at).toLocaleString() }, clockLabel(l.at)));
  const who = el('b', { class: 'cchan-name' });
  nameColour(who, l.from, l.name);
  const p = people.get(l.from);
  // Another player's name opens their menu (chat-menus.js): a link to their page when it is public, else a button.
  // Your own opens the six colours for it (I1309).
  if (l.from === ME && colours?.on) who.append(el('button', { type: 'button', class: 'cchan-who', 'aria-haspopup': 'menu' }, 'You'));
  else if (l.from === ME) who.textContent = 'You';
  else if (p?.profile) who.append(el('a', { href: p.profile }, l.name));
  else who.append(el('button', { type: 'button', class: 'cchan-who', 'aria-haspopup': 'menu' }, l.name));
  li.append(who);
  const team = marks?.teamMark(l.from);
  if (team) li.append(team);
  if (l.web) li.append(marks?.webMark?.(document) || el('span', { class: 'cchan-web', title: 'Said on the website' }, '(web)'));
  // Several lines start under the name, so they stand together (I899).
  li.append(document.createTextNode(' '));
  const t = el('span', { class: String(l.text).includes('\n') ? 'cchan-text has-lines' : 'cchan-text' });
  const card = c.kind === 'chan' ? extras?.lineCard(`l:${l.id}`) : null;
  if (card) t.append(card);
  else words(t, l.text);
  li.append(t);
  if ((c.kind === 'chan' || c.kind === 'im') && l.edited > 0) {
    const ed = el('button', {
      type: 'button',
      class: 'cchan-edited',
      'data-cx-revisions': String(l.id),
      'aria-expanded': 'false',
      title: `Edited ${new Date(l.edited).toLocaleString()}. Click to view edit history.`,
    }, '(edited)');
    li.append(document.createTextNode(' '), ed);
  }
  const acts = el('span', { class: 'cx-acts' });
  const add = el('button', { type: 'button', class: 'cx-act', 'data-react-open': '', 'aria-haspopup': 'true', 'aria-expanded': 'false', 'aria-label': `React to ${l.from === ME ? 'your' : `${l.name}'s`} message`, title: 'React' });
  add.innerHTML = ICON.react;
  acts.append(add);
  if (!inThread && !l.parent) {
    const th = el('button', { type: 'button', class: 'cx-act', 'data-cx-thread-open': String(l.id), 'aria-label': 'Reply in thread', title: 'Reply in thread' });
    th.innerHTML = ICON.thread;
    acts.append(th);
  }
  if ((c.kind === 'chan' || c.kind === 'im') && l.from === ME && !card) {
    const edBtn = el('button', { type: 'button', class: 'cx-act', 'data-cx-edit': String(l.id), 'aria-label': 'Edit your line', title: 'Edit line' });
    edBtn.innerHTML = ICON.edit;
    acts.append(edBtn);
  }
  li.append(acts);
  li.append(chipsNode(c, l));
  const rep = inThread ? null : repliesNode(c, l);
  if (rep) li.append(rep);
  return li;
}

// —— The game's own notices (W316): a new player, an event, what a group's hall did ——

const NOTES_MAX = 100;
let noteN = 0;

/**
 * A notice the socket brought (the server's channel_note, live only: kept in this page and nowhere else).
 * An event's carries its invite code, put after the text as a link into the game (groups-feature.js
 * formatChannelNote).
 */
function addNote(c, m) {
  let text = String(m.text || '').slice(0, 600);
  if (!text) return;
  const code = String(m.event?.code || '');
  if (/^[A-Za-z0-9]{4,12}$/.test(code) && !/#event=/i.test(text)) text += ` ${location.origin}/play/online/#event=${code.toUpperCase()}`;
  c.notes.push({ note: true, id: noteN += 1, at: Number(m.at) || Date.now() + clockOff, text });
  if (c.notes.length > NOTES_MAX) c.notes.shift();
}

/** A conversation's lines with its notices in their places (none from before the earliest line it has). */
function withNotes(c, lines) {
  if (!c.notes.length) return lines;
  const from = c.more && lines.length ? lines[0].at : 0;
  return [...lines, ...c.notes.filter((n) => n.at >= from)].sort((a, b) => a.at - b.at);
}

function noteNode(l, sig) {
  const li = el('li', { class: 'cx-notice', 'data-sig': sig, title: new Date(l.at).toLocaleString() });
  words(li, l.text);
  return li;
}

/**
 * Draws a list of lines with the drawer's time lines (a gap of TIME_GAP_MS or more). A line drawn before
 * and not changed keeps its node (a hover, a focus and a selection in it stay).
 */
function drawLines(list, c, lines, opts = {}) {
  const had = new Map();
  for (const n of list.children) if (n.dataset.sig) had.set(n.dataset.sig, n);
  const out = [];
  let last = 0;
  let lastDay = '';
  const firstNew = opts.inThread || !c.newFrom ? null : lines.find((l) => l.id > c.newFrom && l.from !== ME);
  for (const l of opts.inThread ? lines : withNotes(c, lines)) {
    if (l === firstNew) {
      out.push(had.get('new') || el('li', { class: 'cx-day cx-new', role: 'separator', 'aria-label': places.m.PLACE_TEXT.line, 'data-sig': 'new' }, places.m.PLACE_TEXT.line));
    }
    const day = dayKey(l.at);
    if (day !== lastDay) {
      const label = dayLabel(l.at);
      const sig = `d:${day}:${label}`;
      out.push(had.get(sig) || el('li', { class: 'cx-day', role: 'separator', 'aria-label': label, 'data-sig': sig }, label));
      lastDay = day;
      last = 0;
    }
    if (!last || l.at - last >= TIME_GAP_MS) {
      const sig = `t:${l.id}:${l.at}:${clockLabel(l.at)}`;
      out.push(had.get(sig) || Object.assign(el('li', { class: 'cx-time', 'aria-hidden': 'true', 'data-sig': sig }, clockLabel(l.at))));
    }
    last = l.at;
    if (l.note) {
      const sig = `n:${l.at}:${l.id}`;
      out.push(had.get(sig) || noteNode(l, sig));
      continue;
    }
    const sig = JSON.stringify([l.id, l.at, l.from, l.name, l.text, l.edited || 0, l.web, l.r, l.th, Boolean(opts.inThread), people.get(l.from)?.profile || '', l.from === ME && Boolean(colours?.on), Boolean(marks?.isTeam(l.from)), c.kind === 'chan' && Boolean(extras?.isPoll(`l:${l.id}`))]);
    let node = had.get(sig);
    if (!node) {
      node = lineNode(c, l, opts);
      node.dataset.sig = sig;
    }
    out.push(node);
  }
  // Only what moved is touched.
  let at = 0;
  for (const n of out) {
    if (list.children[at] !== n) list.insertBefore(n, list.children[at] || null);
    at += 1;
  }
  while (list.children.length > out.length) list.lastElementChild.remove();
}

// —— The open conversation ——

function shownLines(c) {
  return [...c.lines.values()].filter((l) => !l.parent && !(l.from !== ME && blocked(l.from))).sort((a, b) => a.at - b.at || a.id - b.id);
}
const blocks = new Set();
/** The players you block, with names, for the Buddies list's Blocked rows (right-click: Unblock). */
let blockedList = [];
const blocked = (id) => blocks.has(Number(id));

function convSection(c) {
  const sec = el('section', { class: 'cx-conv', 'aria-labelledby': 'cx-conv-title', 'data-cx-conv': c.key });
  const head = el('header', { class: 'cx-head' });
  const back = el('a', { class: 'cx-back', href: '/chat/', 'data-cx-back': '' });
  back.innerHTML = ICON.back;
  back.append(el('span', {}, 'Chats'));
  const txt = el('div', { class: 'cx-head-txt' });
  txt.append(el('h2', { class: 'cx-head-name', id: 'cx-conv-title' }, c.label));
  const isBuddy = c.kind === 'im' && buddies.list.some((b) => b.id === c.id);
  const isFew = fewOf(c.key) > 0;
  const group = groupOf(c.key) > 0 && !isFew;
  txt.append(el('small', { class: 'cx-note' }, isFew ? 'Private' : group ? 'Group' : c.kind === 'chan' ? 'Everyone' : isBuddy ? 'Buddy' : 'Player'));
  const acts = el('div', { class: 'cx-head-acts' });
  // I1342: search what was said here (src/ChatSearch.php); private messages are never searched, so an IM has none.
  if (c.kind === 'chan' && !isFew) acts.append(el('a', { class: 'cx-chip', href: `/chat/search/?in=chat&c=${c.id}`, 'data-cx-search': '' }, 'Search'));
  if (aroundBox) acts.append(el('button', { type: 'button', class: 'cx-chip', 'data-cx-around-open': '', 'aria-controls': 'cx-around', 'aria-expanded': String(main.dataset.cxAround !== 'off') }, 'Who\'s around'));
  if (c.kind === 'chan') acts.append(el('button', { type: 'button', class: 'cx-chip', 'data-cx-poll': '', 'aria-expanded': 'false', hidden: true }, 'Poll'));
  if (/^(global|help|trade)$/.test(String(c.id)) && c.kind === 'chan') {
    const slow = el('button', { type: 'button', class: 'cx-chip', 'data-cx-slow': c.id, hidden: true }, 'Slow mode');
    slow.addEventListener('click', () => slowPress(slow));
    helpers?.dressSlow(slow, help, c.id);
    acts.append(slow);
  }
  // groupadmin: a group's chat has Manage beside Who's around (src/GroupPages.php).
  if (isFew) acts.append(el('button', { type: 'button', class: 'cx-chip', 'data-cx-few': String(fewOf(c.key)) }, 'People'));
  if (group) acts.append(el('a', { class: 'cx-chip', href: `/chat/group-${groupOf(c.key)}/`, 'data-cx-board-chip': '' }, 'Board'));
  if (group) acts.append(el('a', { class: 'cx-chip', href: `/chat/groups/${groupOf(c.key)}/`, 'data-cx-manage': '' }, 'Manage'));
  head.append(back, avatar(c.label, 'cx-av-md'), txt, acts);
  if (c.kind === 'chan' && !group && !isFew) $('.cx-av', head).textContent = c.id === 'help' ? '?' : '#';
  const log = el('div', { class: 'cx-log', 'data-cx-log': '' });
  const more = el('button', { type: 'button', class: 'cx-chip cchan-more', 'data-chan-more': '', hidden: !c.more }, WORDS.earlier);
  const list = el('ol', { class: 'cchan-lines', role: 'log', 'aria-live': 'polite', 'data-chan-lines': '' });
  const empty = el('p', { class: 'cchan-empty cmuted', 'data-chan-empty': '' }, c.kind === 'chan' ? 'Nobody has said anything here yet.' : `Say hi to ${c.label}.`);
  log.append(more, list, empty);
  const form = el('form', { class: 'cx-compose cchan-say', 'data-chan-say': '' });
  const row = el('div', { class: 'cx-say' });
  row.append(el('label', { class: 'visually-hidden', for: 'cchan-text' }, c.kind === 'chan' ? `Chat in ${c.label}` : `Message ${c.label}`));
  row.append(el('textarea', { class: 'cinput cx-field', id: 'cchan-text', name: 'text', rows: '1', maxlength: '1000', autocomplete: 'off', placeholder: c.kind === 'chan' ? `Chat in ${c.label}` : `Message ${c.label}` }));
  const send = el('button', { class: 'cx-send', type: 'submit', 'aria-label': 'Send', title: 'Send' });
  send.innerHTML = ICON.send;
  const snap = el('button', { type: 'button', class: 'cx-send cx-snap', 'data-cx-snap': '', 'aria-haspopup': 'dialog', hidden: true });
  readySnap(snap);
  row.append(snap, send);
  form.append(row);
  if (isFew) form.append(el('p', { class: 'chint' }, 'Private: only the people in this chat read it, here and in the game.'));
  else if (group) form.append(el('p', { class: 'chint' }, 'Lines you send here go to the group\'s chat in the game, marked with a small globe. Only its members read it.'));
  else if (c.kind === 'chan') form.append(el('p', { class: 'chint' }, 'Lines you send here go to everyone in the channel in the game, marked with a small globe.'));
  form.append(el('p', { class: 'csaid', role: 'status', 'aria-live': 'polite', 'data-chan-said': '' }));
  form.prepend(el('p', { class: 'cx-typing', 'data-cx-typing': '', hidden: true }));
  sec.append(head, el('div', { class: 'cx-pins', 'data-cx-pins': '' }), log, el('div', { class: 'cx-poll-box', 'data-cx-poll-box': '' }), form);
  return sec;
}

/**
 * I1341: how far you have read in each channel and group, kept on the account (the game's
 * js/chat-places.js, src/ChatPlaces.php), so the counts last and the game agrees. Null with a game build
 * from before it: the counts then last as long as the page.
 */
let places = null;
/** The server's name for a chat of the rail ('chan:group-5' is group:5). */
const placeName = (c) => String(c.id).replace(/^group-/, 'group:');
const placed = (c) => c.kind === 'chan' && Boolean(places?.at.live);

async function loadPlaces() {
  const [m, r] = await Promise.all([import('/js/chat-places.js').catch(() => null), call('chat/places')]);
  if (!m?.createPlaces || !r.ok) return;
  places = { m, at: m.createPlaces({ send: (channel, lid) => send('channel_read', { channel, lid }) }), counts: r.data?.places || {} };
  places.at.take(places.counts);
  if (placesHeard) startPlaces(placesHeard);
}
let placesHeard = null;

/** The server keeps places: count every chat of the rail from its own. */
async function startPlaces(held) {
  placesHeard = held;
  if (!places) return;
  if (!places.counts) {
    // The socket is back: what was said meanwhile counts too.
    const r = await call('chat/places');
    places.counts = (r.ok && r.data?.places) || {};
    places.at.take(places.counts);
  }
  places.at.start(held);
  for (const [name, p] of Object.entries(places.counts)) {
    const key = `chan:${webChannel(name)}`;
    if (!rows.has(key)) continue;
    const c = convOf(key);
    if (onScreen(c)) {
      if (Number(p.n) > 0) newSince(c, Number(p.lid));
    } else if (places.at.of(name) <= Number(p.lid)) c.unread = Number(p.n) || 0;
    markRail(c);
  }
  places.counts = {};
  seen();
}

/** The open conversation is in front of you: not behind the list on a phone, not in a hidden tab. */
function onScreen(c) {
  return open === c.key && !document.hidden && Boolean($('[data-cx-log]', pane)?.clientHeight);
}

/** Lines came since `lid`: the line over the first of them, in view. */
function newSince(c, lid) {
  c.newFrom = lid;
  redraw(c);
  const line = $('.cx-new', pane);
  const log = $('[data-cx-log]', pane);
  if (line && log) log.scrollTop = Math.min(log.scrollTop, Math.max(0, log.scrollTop + line.getBoundingClientRect().top - log.getBoundingClientRect().top - 8));
}

/** What is on screen now is read. */
function seen() {
  const c = open && convs.get(open);
  if (!c || !placed(c) || !c.loaded || !onScreen(c)) return;
  const fresh = c.unread > 0 && !c.newFrom;
  c.unread = 0;
  if (fresh) {
    // New lines waited behind the list or in a hidden tab.
    newSince(c, places.at.of(placeName(c)));
    return;
  }
  places.at.read(placeName(c), c.newest);
  markRail(c);
}

function redraw(c, { toEnd = false } = {}) {
  const sec = pane.querySelector(`[data-cx-conv="${CSS.escape(c.key)}"]`);
  if (!sec) return;
  const log = $('[data-cx-log]', sec);
  const atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
  const lines = shownLines(c);
  drawLines($('[data-chan-lines]', sec), c, lines);
  $('[data-chan-empty]', sec).hidden = lines.length > 0 || c.notes.length > 0;
  $('[data-chan-more]', sec).hidden = !c.more;
  drawExtras(c, sec);
  if (toEnd || atEnd) log.scrollTop = log.scrollHeight;
  readCalls(c);
  if (open === c.key) seen();
}

function keep(c, raws, { older = false } = {}) {
  for (const raw of raws || []) {
    const l = normal(c, raw);
    if (l.from !== ME) links?.noteName?.(l.name);
    if (!(l.id > 0)) continue;
    if (l.parent) continue; // a thread reply is the thread's, never a line of the conversation
    c.lines.set(lineKey(c, l), l);
    if (c.kind === 'chan') {
      c.newest = Math.max(c.newest, l.id);
      c.oldest = c.oldest ? Math.min(c.oldest, l.id) : l.id;
    } else {
      c.newest = Math.max(c.newest, l.at);
      c.oldest = c.oldest ? Math.min(c.oldest, l.at) : l.at;
    }
  }
  const most = c.most || EARLIER_MAX;
  if (!older && c.lines.size > most) {
    for (const l of shownLines(c).slice(0, c.lines.size - most)) c.lines.delete(lineKey(c, l));
    // What was let go can be fetched again.
    c.oldest = Math.min(...[...c.lines.values()].map((l) => (c.kind === 'chan' ? l.id : l.at)));
    c.more = true;
  }
}

async function load(c) {
  const path = c.kind === 'chan' ? `chat/channels/${c.id}?limit=50` : `chat/ims/${c.id}?limit=50`;
  const r = await call(path);
  if (!r.ok) {
    say($('[data-chan-said]', pane), r.data?.message || SAID.failed, true);
    return;
  }
  if (r.data?.blocked) {
    say($('[data-chan-said]', pane), 'You can\'t IM this player.', true);
    return;
  }
  // Again (back to it, the socket back): what came is added, so its place and its earlier lines stay,
  // unless more came than one answer holds (a gap), when it starts again from the newest.
  const was = c.loaded;
  const gap = c.kind === 'chan'
    ? (() => {
        const ids = (r.data.lines || []).map((raw) => lineId(c, raw)).filter((n) => n > 0);
        return was && Boolean(r.data.more) && ids.length > 0 && Math.min(...ids) > Math.max(0, ...c.lines.keys());
      })()
    : (() => {
        const ats = (r.data.lines || []).map((raw) => Number(raw?.at) || 0).filter((n) => n > 0);
        return was && Boolean(r.data.more) && ats.length > 0 && Math.min(...ats) > c.newest;
      })();
  if (!was || gap) {
    c.lines.clear();
    if (gap) c.notes = [];
    c.oldest = 0;
    c.newest = 0;
    c.more = Boolean(r.data.more);
  }
  keep(c, r.data.lines);
  c.since = Number(r.data.now) || Date.now();
  clockOff = c.since - Date.now();
  c.loaded = true;
  if (open === c.key) redraw(c, { toEnd: !was || gap });
  if (open === c.key && !was && c.newFrom && !wanted) newSince(c, c.newFrom);
  if (wanted && wanted.key === c.key) {
    const want = wanted;
    wanted = null;
    seek(c, want);
  }
}

/** What a link asked for when the page opened ({ key, line?, thread?, reply? }), until its conversation loads. */
let wanted = null;

/** Marks a line for a moment, in the middle of its list. */
function hit(li) {
  li.scrollIntoView({ block: 'center' });
  for (const was of main.querySelectorAll('[data-cx-hit]')) if (was.closest('ol') === li.closest('ol')) delete was.dataset.cxHit;
  li.dataset.cxHit = '';
  setTimeout(() => { delete li.dataset.cxHit; }, 4000);
}

/** Brings earlier messages in until a line is here (drawn once, at the end); false when it is gone. */
async function reach(c, id) {
  let asked = false;
  while (!findLine(c, id) && c.more && c.lines.size < SEEK_MAX && !(c.kind === 'chan' && c.oldest > 0 && c.oldest <= id)) {
    const r = await call(earlierPath(c, 100));
    if (!r.ok || !(r.data.lines || []).length) break;
    asked = true;
    keep(c, r.data.lines, { older: true });
    c.more = Boolean(r.data.more);
  }
  if (asked) {
    // The place it went back to is kept as more is said (keep() trims an ordinary channel sooner).
    c.most = Math.max(EARLIER_MAX, c.lines.size + 200);
    if (open === c.key) redraw(c);
  }
  return Boolean(findLine(c, id));
}

/** Goes to a line, or opens its thread (and goes to the reply in it, with the line itself in view behind). */
async function seek(c, want) {
  if (want.thread) openThread(c.key, want.thread, { note: false, reply: want.reply || 0 });
  const id = want.line || (want.reply ? want.thread : 0);
  if (!id) return;
  const here = await reach(c, id);
  if (open !== c.key) return;
  const li = here && pane.querySelector(`[data-cx-conv="${CSS.escape(c.key)}"] [data-line="${id}"]`);
  if (li) hit(li);
  else if (want.line) say($('[data-chan-said]', pane), WORDS.lineGone, true);
}

/** Reads the bell's notification for something now open. */
function readNotif(key) {
  if (notif?.items().some((i) => i.key === key && i.unread)) notif.read(key);
}

/** I1340: the lines that call you, now that they show in the open channel: read in the bell. */
function readCalls(c) {
  if (c.kind !== 'chan' || open !== c.key || document.hidden) return;
  for (const i of notif?.items() || []) if (i.unread && i.key.startsWith(`at:${c.id}:`) && c.lines.has(Number(i.key.split(':')[2]))) notif.read(i.key);
}

/** The line a node shows, and the box its chat is written in. */
function lineOfNode(li) {
  const id = Number(li.dataset.line);
  if (li.closest('[data-cx-thread-lines]')) return thread?.lines.find((l) => l.id === id) || null;
  const c = convs.get(li.closest('[data-cx-conv]')?.dataset.cxConv || thread?.key || open);
  return c ? findLine(c, id) : null;
}
const boxFor = (li) => li.closest('[data-cx-conv]')?.querySelector('#cchan-text') || threadBox?.querySelector('textarea') || null;

/** What the menus need from the app (community/chat-menus.js). */
function menuApi() {
  return {
    main,
    call,
    me: ME,
    canIm: main.dataset.canPost === '1',
    notif,
    flash,
    colours: () => (colours?.on ? colours.m : null),
    wordsOf: (li) => lineOfNode(li)?.text ?? (li.querySelector('.cchan-text')?.textContent || ''),
    isPoll: (li) => Boolean(extras?.isPoll(li.dataset.rk)),
    /** 'on' for a pinned line, 'off' for one that may be, '' when it is not yours to say. */
    pinOf(li) {
      const chat = chatName(convs.get(li.closest('[data-cx-conv]')?.dataset.cxConv));
      return chat && extras?.can(chat).pin ? (extras.isPinned(chat, Number(li.dataset.line)) ? 'on' : 'off') : '';
    },
    pin(li) {
      const chat = chatName(convs.get(li.closest('[data-cx-conv]').dataset.cxConv));
      const lid = Number(li.dataset.line);
      extras.setPin(chat, lid, !extras.isPinned(chat, lid));
    },
    /** There is a box to write in, beside this line. */
    mayQuote: (li) => Boolean(links?.quoteOf && main.dataset.canPost === '1' && boxFor(li)),
    quote(li) {
      const field = boxFor(li);
      const l = lineOfNode(li);
      if (!field || !l) return;
      field.value = links.quoteOf(l.name, l.text) + field.value;
      field.focus();
      field.setSelectionRange(field.value.length, field.value.length);
      field.dispatchEvent(new Event('input', { bubbles: true }));
    },
    pickColour,
    person: (id) => people.get(Number(id)),
    lookUp: async (id) => {
      if (people.get(id)?.checked) return;
      const r = await call(`chat/people?ids=${Number(id)}&streets=`);
      if (!r.ok) return;
      for (const p of r.data.people || []) people.set(p.id, { ...p, checked: true });
      if (!people.has(id)) people.set(id, { id, checked: true });
    },
    isBuddy: (id) => held.has(Number(id)),
    isBlocked: (id) => blocked(id),
    openIm: (id) => openConv(`im:${Number(id)}`, { focus: true }),
    lineOf: (li) => {
      const sec = li.closest('[data-cx-conv]');
      if (sec) return { conv: sec.dataset.cxConv, label: convOf(sec.dataset.cxConv).label, inThread: false, parent: 0 };
      const key = thread?.key || open;
      const isParent = Boolean(li.closest('.cx-thread-parent'));
      return { conv: key, label: convOf(key).label, inThread: true, parent: isParent ? 0 : thread?.parent || 0 };
    },
    openThread: (key, id) => openThread(key, Number(id)),
    react: (li) => openPicker(li, li.querySelector('[data-react-open]') || li),
    reloadBuddies: async () => {
      await loadBuddies();
      if (open) redraw(convOf(open));
      drawIms();
      drawAround();
      if (thread) loadThread(convOf(thread.key), thread.parent);
    },
    railUnread: (key) => convs.get(key)?.unread || 0,
    markRailRead: (key) => {
      const c = convOf(key);
      c.unread = 0;
      if (placed(c)) places.at.read(placeName(c), Math.max(c.newest, c.last || 0));
      markRail(c);
      drawIms();
      if (c.kind === 'im') {
        send('im_read', { with: c.id });
        readNotif(key);
      }
    },
    isMuted: (key) => isQuiet(key, muted, charMuted),
    setMuted,
    admin: main.dataset.chatAdmin === '1',
    editLine: (li) => openLineEdit(li),
    openRevisions: (li) => toggleRevisions(li),
    deleteLine: async (conv, id, parent = 0) => {
      const key = /^chan:(global|help|trade)$/.exec(String(conv))?.[1];
      if (!key) return { ok: false, message: '' };
      const r = await call(`chat/channels/${key}/lines/${Number(id)}`, { method: 'DELETE' });
      if (!r.ok) return { ok: false, message: r.data?.message || '' };
      // The socket says so too (chat_deleted); here at once, for this tab.
      dropLine(conv, Number(id), Number(r.data?.parent) || Number(parent) || 0);
      return { ok: true };
    },
    mayHide: (conv, mine) => (helpers?.mayHide(help, String(conv).replace(/^chan:/, ''), mine) ? helpers.HELPER_TEXT : null),
    hideLine: async (conv, id, parent = 0) => {
      const r = await call(`chat/channels/${String(conv).replace(/^chan:/, '')}/lines/${Number(id)}/hide`, { method: 'POST', body: {} });
      if (!r.ok) return { ok: false, message: r.data?.message || '' };
      dropLine(conv, Number(id), Number(r.data?.parent) || Number(parent) || 0);
      return { ok: true };
    },
    mayDeleteOwn: (conv, id, parent = 0) => editableKey(conv) !== '' && ownDeleteOpen(ownLineAt(conv, Number(id), Number(parent)), Date.now() + clockOff),
    deleteOwnLine: async (conv, id, parent = 0) => {
      const key = editableKey(conv);
      if (!key) return { ok: false, message: '' };
      const r = await call(`chat/channels/${key}/lines/${Number(id)}/own`, { method: 'DELETE' });
      if (!r.ok) return { ok: false, message: r.data?.message || '' };
      dropLine(conv, Number(id), Number(r.data?.parent) || Number(parent) || 0);
      return { ok: true };
    },
  };
}

/** When the reader said a line of a conversation (or, with a parent, a reply in the open thread), the server's ms; 0 when it is not theirs to take back. */
function ownLineAt(key, lid, parent = 0) {
  const l = parent > 0 ? (thread?.key === key ? thread.lines : []).find((x) => x.id === lid) : convs.get(key)?.lines.get(lid);
  // One somebody else has replied to stays (Austin 2026-12-25): the last reply's author is known here, the site looks at them all.
  if (!l || l.from !== ME || (l.th?.n > 0 && Number(l.th.last?.id) !== ME)) return 0;
  return l.at;
}

/**
 * A deleted line: out of its conversation, or (a reply) out of its thread with the
 * parent's count down (sum: the thread as the server counts it now, null for none, undefined to count
 * one fewer). A thread open on a deleted line closes.
 */
function dropLine(key, lid, parent = 0, sum = undefined) {
  const c = convs.get(key);
  if (!c || !(lid > 0)) return;
  if (parent > 0) {
    if (thread && thread.key === key && thread.parent === parent && thread.lines.some((l) => l.id === lid)) {
      thread.lines = thread.lines.filter((l) => l.id !== lid);
      drawThread(c);
    }
    const p = c.lines.get(parent);
    if (p) {
      p.th = sum !== undefined ? sum : p.th && p.th.n > 1 ? { ...p.th, n: p.th.n - 1 } : null;
      if (open === key) redraw(c);
    }
    return;
  }
  const had = c.lines.delete(lid);
  if (had && open === key) redraw(c);
  if (thread && thread.key === key && thread.parent === lid) {
    closeThread({ note: true });
    flash(WORDS.lineGone, false);
  }
}

/** Applies a live edit (from chat_edited, im_edited, or our own POST .../edit) to a conversation or open thread. */
function applyEditedLine(key, lid, { text, edited, revisions = null, parent = 0 } = {}) {
  const c = convs.get(key);
  if (!c || !(lid > 0) || typeof text !== 'string' || !text) return;
  if (parent > 0) {
    if (thread && thread.key === key && thread.parent === parent) {
      const r = thread.lines.find((l) => l.id === lid);
      if (r) {
        r.text = text;
        r.edited = Number(edited) || Date.now();
        if (Array.isArray(revisions)) r.revisions = revisions;
        drawThread(c);
      }
    }
    return;
  }
  const l = findLine(c, lid);
  if (l) {
    l.text = text;
    l.edited = Number(edited) || Date.now();
    if (Array.isArray(revisions)) l.revisions = revisions;
    if (c.kind === 'im') {
      const entry = ims.find((x) => x.with.id === Number(c.id));
      if (entry?.last && entry.last.at === l.at) {
        entry.last.text = text;
        drawIms();
      }
    }
    if (open === key) redraw(c);
  }
  if (thread && thread.key === key && thread.parent === lid) {
    const top = threadBox?.querySelector('.cx-thread-parent');
    const p = findLine(c, lid);
    if (top && p) top.replaceChildren(lineNode(c, p, { inThread: true }));
  }
}

/** Opens an inline edit form inside a channel/group/IM line (or thread reply) for its author. */
function openLineEdit(li) {
  if (!li || li.querySelector('.cx-edit-form')) return;
  const sec = li.closest('[data-cx-conv]');
  const key = sec ? sec.dataset.cxConv : (thread?.key || open);
  const c = convs.get(key);
  if (!c || (c.kind !== 'chan' && c.kind !== 'im')) return;
  const lid = Number(li.dataset.line);
  const isThreadReply = Boolean(!sec && thread && !li.closest('.cx-thread-parent'));
  const line = isThreadReply ? thread.lines.find((x) => x.id === lid) : findLine(c, lid);
  if (!line || line.from !== ME) return;
  const form = el('form', { class: 'cx-edit-form', 'data-cx-edit-form': String(lid) });
  const field = el('textarea', { class: 'cinput cx-edit-field', rows: '1', maxlength: '1000', 'aria-label': 'Edit message' });
  // A link to a place or an item reads "[label]" here, and goes back as its link.
  const linked = links?.gameLinkWords?.(line.text) || { text: line.text, links: [] };
  field.value = linked.text;
  const save = el('button', { type: 'submit', class: 'cx-chip cx-edit-save' }, 'Save');
  const cancel = el('button', { type: 'button', class: 'cx-chip cx-edit-cancel' }, 'Cancel');
  const close = () => {
    form.remove();
    li.classList.remove('is-editing');
  };
  cancel.addEventListener('click', close);
  field.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      close();
    }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const words = chatLines(field.value);
    const next = linked.links.length ? links.expandChatLinks(words, linked.links).text : words;
    if (!next) {
      flash('Write something first.');
      return;
    }
    if (next === line.text) {
      close();
      return;
    }
    save.disabled = true;
    field.disabled = true;
    const url = c.kind === 'im' ? `chat/ims/${c.id}/lines/${lid}/edit` : `chat/channels/${c.id}/lines/${lid}/edit`;
    const body = c.kind === 'im' && line.at > 0 ? { text: next, at: line.at } : { text: next };
    const r = await call(url, { method: 'POST', body });
    if (!r.ok) {
      save.disabled = false;
      field.disabled = false;
      flash(r.data?.message || SAID.failed);
      return;
    }
    close();
    applyEditedLine(c.key, lid, {
      text: r.data?.text || next,
      edited: Number(r.data?.edited) || Date.now(),
      revisions: Array.isArray(r.data?.revisions) ? r.data.revisions : null,
      parent: Number(r.data?.parent) || (isThreadReply ? thread?.parent || 0 : 0),
    });
  });
  form.append(field, save, cancel);
  li.classList.add('is-editing');
  li.append(form);
  bindList(field, form, c.kind === 'chan');
  bindChatBox(field, { form, grow, touch: touchKeys(), before: save });
  field.focus();
  field.setSelectionRange(field.value.length, field.value.length);
}

/** Toggles an inline edit history card under an edited line, viewable by its readers. */
async function toggleRevisions(li) {
  if (!li) return;
  const existing = li.querySelector('.cx-revisions');
  const btn = li.querySelector('[data-cx-revisions]');
  if (existing) {
    existing.remove();
    btn?.setAttribute('aria-expanded', 'false');
    return;
  }
  const sec = li.closest('[data-cx-conv]');
  const key = sec ? sec.dataset.cxConv : (thread?.key || open);
  const c = convs.get(key);
  if (!c || (c.kind !== 'chan' && c.kind !== 'im')) return;
  const lid = Number(li.dataset.line);
  const isThreadReply = Boolean(!sec && thread && !li.closest('.cx-thread-parent'));
  const line = isThreadReply ? thread.lines.find((x) => x.id === lid) : findLine(c, lid);
  const box = el('div', { class: 'cx-revisions', 'data-cx-revisions-box': String(lid) });
  const head = el('div', { class: 'cx-revisions-head' });
  head.append(el('strong', {}, 'Edit history'));
  const x = el('button', { type: 'button', class: 'cx-revisions-close', 'aria-label': 'Close edit history' }, '×');
  x.addEventListener('click', () => {
    box.remove();
    btn?.setAttribute('aria-expanded', 'false');
  });
  head.append(x);
  const body = el('ol', { class: 'cx-revisions-list' });
  body.append(el('li', { class: 'cx-revisions-note' }, 'Loading edit history...'));
  box.append(head, body);
  li.append(box);
  btn?.setAttribute('aria-expanded', 'true');
  const fmt = (ms) => (ms > 0 ? new Date(ms).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '');
  const paint = (revs, currentText, currentAt) => {
    body.replaceChildren();
    if (!revs.length) {
      body.append(el('li', { class: 'cx-revisions-note' }, 'No earlier versions kept.'));
      return;
    }
    revs.forEach((rev, i) => {
      const item = el('li', { class: 'cx-rev-item' });
      item.append(
        el('div', { class: 'cx-rev-meta' }, `${i === 0 ? 'Original' : `Edit ${i}`}${rev.at ? ` · ${fmt(rev.at)}` : ''}`),
        el('div', { class: 'cx-rev-text' }, String(links?.gameLinkWords?.(rev.text).text ?? (rev.text || ''))),
      );
      body.append(item);
    });
    const cur = el('li', { class: 'cx-rev-item is-current' });
    cur.append(
      el('div', { class: 'cx-rev-meta' }, `Current${currentAt ? ` · ${fmt(currentAt)}` : ''}`),
      el('div', { class: 'cx-rev-text' }, String(links?.gameLinkWords?.(currentText).text ?? (currentText || ''))),
    );
    body.append(cur);
  };
  const revUrl = c.kind === 'im'
    ? `chat/ims/${c.id}/lines/${lid}/revisions${line?.at > 0 ? `?at=${line.at}` : ''}`
    : `chat/channels/${c.id}/lines/${lid}/revisions`;
  const r = await call(revUrl);
  if (!box.isConnected) return;
  if (r.ok && Array.isArray(r.data?.revisions) && r.data.revisions.length > 0) {
    paint(r.data.revisions, r.data.current?.text ?? line?.text ?? '', r.data.current?.at ?? line?.edited ?? 0);
  } else if (Array.isArray(line?.revisions) && line.revisions.length > 0) {
    paint(line.revisions, line.text, line.edited);
  } else if (!r.ok) {
    body.replaceChildren(el('li', { class: 'cx-revisions-note' }, r.data?.message || 'Could not load edit history.'));
  } else {
    paint([], line?.text || '', line?.edited || 0);
  }
}

/** The request for the messages before the earliest one here. */
const earlierPath = (c, limit) => (c.kind === 'chan' ? `chat/channels/${c.id}?before=${c.oldest}&limit=${limit}` : `chat/ims/${c.id}?before_at=${c.oldest}&limit=${limit}`);

async function earlier(c) {
  const sec = pane.querySelector(`[data-cx-conv="${CSS.escape(c.key)}"]`);
  const btn = sec && $('[data-chan-more]', sec);
  if (!btn || btn.disabled || !c.more) return;
  btn.disabled = true;
  btn.textContent = 'Loading…';
  const r = await call(earlierPath(c, 50));
  btn.disabled = false;
  btn.textContent = WORDS.earlier;
  if (!r.ok) return;
  const log = $('[data-cx-log]', sec);
  const height = log.scrollHeight;
  keep(c, r.data.lines, { older: true });
  c.more = Boolean(r.data.more) && c.lines.size < (c.most || EARLIER_MAX);
  redraw(c);
  if (!c.more) btn.textContent = WORDS.noEarlier;
  log.scrollTop += log.scrollHeight - height;
}

/** Opens a conversation: its address is pushed (chat-nav.js), and it is drawn in place. focus: its box. */
function openConv(key, { focus = false } = {}) {
  if (nav) nav.go(convPath(key), { focus: focus ? 'input' : 'heading' });
  else showConv(key, { focus });
}

/** Where a conversation's lines were, kept for when you come back to it. */
function keepPlace(key) {
  const log = pane.querySelector(`[data-cx-conv="${CSS.escape(key)}"] [data-cx-log]`);
  if (log) convOf(key).scroll = { top: log.scrollTop, atEnd: log.scrollHeight - log.scrollTop - log.clientHeight < 40 };
}

/** Draws a conversation in the pane (the address is chat-nav.js's). */
function showConv(key, { focus = false } = {}) {
  const c = convOf(key);
  if (c.kind === 'im') c.label = nameOf(c.id);
  if (open) {
    keepPlace(open);
    if (open !== key) convOf(open).newFrom = 0;
  }
  open = key;
  const fresh = placed(c) && c.unread > 0 ? places.at.of(placeName(c)) : 0;
  c.unread = 0;
  pane.replaceChildren(convSection(c));
  main.dataset.cxView = 'main';
  for (const [k, row] of rows) {
    if (k === key) row.setAttribute('aria-current', 'true');
    else row.removeAttribute('aria-current');
  }
  document.title = `${c.label} – Community – Groddle Afternoon`;
  markRail(c);
  wireConv(c);
  if (c.loaded) {
    // Back to it: where it was, or its newest line when that is where you were.
    const place = c.scroll;
    redraw(c, { toEnd: !place || place.atEnd });
    if (place && !place.atEnd) $('[data-cx-log]', pane).scrollTop = place.top;
    if (fresh) newSince(c, fresh);
  } else if (fresh) c.newFrom = fresh;
  load(c);
  if (c.kind === 'im') {
    send('im_read', { with: c.id });
    readNotif(key);
  }
  if (focus) $('#cchan-text', pane)?.focus();
  closeThread();
}

/**
 * chat-nav.js: shows a conversation's address (/chat/, ?c=, ?im=, #t<line>, #t<line>-<reply>, #l<line>), or says it
 * can't (no channels to show) so the page is drawn instead. The same conversation again only opens
 * or closes the thread, or goes to the line.
 */
function showRoute(to, { focus = false } = {}) {
  const first = main.querySelector('[data-cx-open^="chan:"]')?.dataset.cxOpen || '';
  let key = to.view === 'home' ? first : to.key;
  if (to.view === 'chan' && !rows.has(key)) key = first;
  if (!key) return false;
  const want = lineHash(to.hash);
  const view = to.view === 'home' ? 'list' : 'main';
  if (open === key && pane.querySelector(`[data-cx-conv="${CSS.escape(key)}"]`)) {
    if (want.thread) {
      if (want.reply || !thread || thread.key !== key || thread.parent !== want.thread) seek(convOf(key), want);
    } else {
      closeThread();
      if (want.line && !convOf(key).loaded) wanted = { key, ...want };
      else if (want.line) seek(convOf(key), want);
    }
    main.dataset.cxView = view;
    return true;
  }
  wanted = want.line || want.thread ? { key, ...want } : null;
  showConv(key, { focus: focus === 'input' });
  // A phone shows the list for /chat/ (the server's 'list'), a conversation for its own address.
  main.dataset.cxView = view;
  if (to.view === 'home') document.title = 'Community – Groddle Afternoon';
  return true;
}

/** chat-nav.js: a board's page takes the pane; the open conversation keeps its place for later. */
function leaveConv() {
  if (!open) return;
  keepPlace(open);
  open = '';
  closeThread();
  for (const row of rows.values()) row.removeAttribute('aria-current');
}

function wireConv(c) {
  const sec = pane.querySelector(`[data-cx-conv="${CSS.escape(c.key)}"]`);
  if (!sec) return;
  const form = $('[data-chan-say]', sec);
  const field = $('#cchan-text', form);
  bindList(field, form, c.kind === 'chan');
  const fit = bindChatBox(field, { form, grow, touch: touchKeys(), before: $('button[type="submit"]', form) });
  const note = $('[data-chan-said]', sec);
  $('[data-cx-snap]', sec)?.addEventListener('click', () => pickSnap(field));
  $('[data-chan-more]', sec).addEventListener('click', () => earlier(c));
  $('[data-cx-poll]', sec)?.addEventListener('click', () => pollForm(c, sec));
  field.addEventListener('input', () => typing?.typed(c.key, field.value));
  drawTyping();
  const log = $('[data-cx-log]', sec);
  log.addEventListener('scroll', () => { if (log.scrollTop < 40 && c.more) earlier(c); }, { passive: true });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = outgoing(field.value.trim());
    if (!text) return;
    const button = $('button[type="submit"]', form);
    button.disabled = true;
    const r = c.kind === 'chan'
      ? await call(`chat/channels/${c.id}`, { method: 'POST', body: { text } })
      : await call(`chat/ims/${c.id}`, { method: 'POST', body: { text } });
    button.disabled = false;
    if (!r.ok) {
      say(note, r.data?.message || SAID.failed, true);
      return;
    }
    field.value = '';
    fit();
    typing?.sent(c.key);
    say(note, '');
    if (c.kind === 'chan' && r.data?.line) {
      keep(c, [r.data.line]);
      redraw(c, { toEnd: true });
    } else if (!live.on) load(c);
    field.focus();
  });
}

// —— Reactions on lines (over the socket), the picker is community.js's ——

function reactLine(li, key, on) {
  const rk = li.dataset.rk || '';
  let m = /^l:(\d+)$/.exec(rk);
  if (m && send('react', { line: Number(m[1]), e: key, on })) return;
  m = /^im:(\d+):(\d+)$/.exec(rk);
  if (m && send('im_react', { with: Number(m[1]), line: Number(m[2]), e: key, on })) return;
  flash(WORDS.reactLive);
}

/** A line's reactions now (rk as the drawer keys it): kept, and its chips drawn again where it shows. */
function setReactions(rk, r) {
  const shown = (c, l) => reactKey(c, { lid: l.id, id: l.id }) === rk;
  for (const c of convs.values()) for (const l of c.lines.values()) if (shown(c, l)) l.r = r;
  if (thread) for (const l of thread.lines) if (shown(convOf(thread.key), l)) l.r = r;
  for (const li of main.querySelectorAll(`[data-rk="${CSS.escape(rk)}"]`)) {
    li.querySelector('[data-reactions-line]')?.replaceWith(chipsNode(null, { r }));
    delete li.dataset.sig; // drawn again at the next redraw
  }
}

function flash(text, bad = true) {
  const note = pane.querySelector('[data-chan-said]') || threadBox?.querySelector('.csaid') || toast();
  if (note) {
    say(note, text, bad);
    clearTimeout(note.flashTimer);
    note.flashTimer = setTimeout(() => say(note, ''), 4000);
  }
}

/** A line for what an action did where the page has no box of its own (a board's page). */
function toast() {
  let t = main.querySelector('.cx-toast');
  if (!t) {
    t = el('p', { class: 'csaid cx-toast', role: 'status', 'aria-live': 'polite' });
    main.append(t);
  }
  return t;
}

// —— Threads ——

/** Closes the thread panel; note: the address goes back to the conversation's (you closed it). */
function closeThread({ note = false } = {}) {
  if (!threadBox) return;
  if (note && thread && nav) nav.note(convPath(thread.key));
  thread = null;
  threadBox.hidden = true;
  threadBox.replaceChildren();
  delete main.dataset.cxThreaded;
}

/** Opens a line's thread beside the conversation; note: the address says so (#t<line>), for a link and Back. */
async function openThread(key, parentId, { note: noteIt = true, reply = 0 } = {}) {
  if (!threadBox) return;
  if (noteIt && nav && open === key) nav.note(`${convPath(key)}#t${parentId}`);
  const c = convOf(key);
  const parent = findLine(c, parentId);
  thread = { key, parent: parentId, lines: [] };
  main.dataset.cxThreaded = '';
  if (c.kind === 'chan' && !groupOf(key)) readNotif(`th:${c.id}:${parentId}`);
  threadBox.hidden = false;
  const head = el('header', { class: 'cx-side-head' });
  head.append(el('h2', { class: 'cx-side-title', id: 'cx-thread-title' }, 'Thread'), el('small', { class: 'cx-note' }, c.label));
  const x = el('button', { type: 'button', class: 'cx-x', 'aria-label': 'Close the thread', title: 'Close (Esc)' });
  x.innerHTML = ICON.back;
  x.addEventListener('click', () => closeThread({ note: true }));
  head.append(x);
  const log = el('div', { class: 'cx-log', 'data-cx-thread-log': '' });
  const top = el('ol', { class: 'cchan-lines cx-thread-parent' });
  if (parent) top.append(lineNode(c, parent, { inThread: true }));
  const count = el('p', { class: 'cx-thread-count', 'data-cx-thread-count': '' });
  const list = el('ol', { class: 'cchan-lines', role: 'log', 'aria-live': 'polite', 'data-cx-thread-lines': '' });
  log.append(top, count, list);
  const form = el('form', { class: 'cx-compose' });
  const row = el('div', { class: 'cx-say' });
  row.append(el('label', { class: 'visually-hidden', for: 'cx-thread-text' }, 'Reply in thread'));
  const field = el('textarea', { class: 'cinput cx-field', id: 'cx-thread-text', rows: '1', maxlength: '1000', autocomplete: 'off', placeholder: 'Reply in thread' });
  const sendBtn = el('button', { class: 'cx-send', type: 'submit', 'aria-label': 'Send reply', title: 'Send reply' });
  sendBtn.innerHTML = ICON.send;
  row.append(field, sendBtn);
  const note = el('p', { class: 'csaid', role: 'status', 'aria-live': 'polite' });
  form.append(row, note);
  threadBox.replaceChildren(head, log, form);
  threadBox.dataset.cxThreadFor = `${key}#${parentId}`;
  bindList(field, form, c.kind === 'chan');
  const fit = bindChatBox(field, { form, grow, touch: touchKeys(), before: sendBtn });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = outgoing(field.value.trim());
    if (!text) return;
    sendBtn.disabled = true;
    const r = c.kind === 'chan'
      ? await call(`chat/channels/${c.id}/threads/${parentId}`, { method: 'POST', body: { text } })
      : await call(`chat/ims/${c.id}`, { method: 'POST', body: { text, parent: parentId } });
    sendBtn.disabled = false;
    if (!r.ok) {
      say(note, r.data?.message || SAID.failed, true);
      return;
    }
    field.value = '';
    fit();
    say(note, '');
    if (c.kind === 'chan' && r.data?.line) addReply(c, parentId, r.data.line);
    else if (!live.on) loadThread(c, parentId);
  });
  field.focus({ preventScroll: true });
  await loadThread(c, parentId);
  const li = reply && thread?.key === key && thread.parent === parentId && threadBox.querySelector(`[data-cx-thread-lines] [data-line="${reply}"]`);
  if (li) hit(li);
}

async function loadThread(c, parentId) {
  const r = c.kind === 'chan' ? await call(`chat/channels/${c.id}/threads/${parentId}`) : await call(`chat/ims/${c.id}/threads/${parentId}`);
  if (!thread || thread.key !== c.key || thread.parent !== parentId) return;
  if (!r.ok) {
    say($('.csaid', threadBox), r.data?.message || WORDS.threadOld, true);
    return;
  }
  if (c.kind === 'chan' && r.data.parent && !c.lines.has(parentId)) {
    keep(c, [r.data.parent]);
    $('.cx-thread-parent', threadBox).replaceChildren(lineNode(c, c.lines.get(parentId), { inThread: true }));
  }
  thread.lines = (r.data.lines || []).map((raw) => ({ ...normal(c, raw), parent: parentId })).filter((l) => l.from === ME || !blocked(l.from));
  drawThread(c);
}

function drawThread(c) {
  if (!thread) return;
  const log = $('[data-cx-thread-log]', threadBox);
  const atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
  drawLines($('[data-cx-thread-lines]', threadBox), c, thread.lines, { inThread: true });
  $('[data-cx-thread-count]', threadBox).textContent = thread.lines.length ? WORDS.replies(thread.lines.length) : 'No replies yet.';
  if (atEnd) log.scrollTop = log.scrollHeight;
}

/** A reply arrived (or was sent): the open thread takes it; the parent's count moves. */
function addReply(c, parentId, raw, sum = null) {
  const l = { ...normal(c, raw), parent: parentId };
  if (l.from !== ME && blocked(l.from)) return;
  if (thread && thread.key === c.key && thread.parent === parentId && !thread.lines.some((x) => x.id === l.id)) {
    thread.lines.push(l);
    drawThread(c);
  }
  const p = findLine(c, parentId);
  if (p) {
    p.th = sum || { n: (p.th?.n || 0) + 1, last: { id: l.from, name: l.name } };
    if (open === c.key) redraw(c);
  }
}

// —— The rail: Chats (IMs) and Buddies ——

function markRail(c) {
  const row = rows.get(c.key);
  if (!row) return;
  const badge = $('[data-cx-unread]', row);
  const quiet = isQuiet(c.key, muted, charMuted);
  if (badge) {
    badge.hidden = !c.unread || quiet;
    badge.textContent = c.unread > 99 ? '99+' : String(c.unread);
  }
  row.classList.toggle('is-unread', c.unread > 0 && !quiet);
  row.classList.toggle('is-muted', quiet);
}

/** Channels and chats muted on this browser (chat-menus.js Mute): no count for new lines. */
let muted = new Set();
/**
 * The group chats muted for the character in the game ("group:<id>", Groups::chats, kept per character):
 * drawn muted here too. The page drew them (data-cx-muted); groddle/v1/groups brings them again.
 */
let charMuted = new Set();
/** The character's chats list as the site last answered it (null: the game has stored none yet). */
let charChats = null;
function keepChats(chats) {
  charChats = chats && typeof chats === 'object' ? chats : null;
  charMuted = new Set((charChats?.muted || []).filter((m) => /^group:[1-9]\d{0,18}$/.test(m)));
  for (const key of rows.keys()) if (groupOf(key)) markRail(convOf(key));
}
async function setMuted(key, on) {
  if (on) muted.add(key);
  else muted.delete(key);
  try { localStorage.setItem(MUTED_KEY, JSON.stringify([...muted])); } catch { /* private window */ }
  if (groupOf(key)) {
    // A group's chat: muted for the character too (the game reads the same list), when the game keeps one.
    const name = `group:${groupOf(key)}`;
    if (on) charMuted.add(name);
    else charMuted.delete(name);
    const fresh = await call('groups');
    const next = chatsWithMute(fresh.ok ? fresh.data?.chats : charChats, key, on);
    if (next) {
      const r = await call('groups/chats', { method: 'PUT', body: next });
      if (r.ok) keepChats(r.data?.chats);
    }
  }
  if (rows.has(key)) markRail(convOf(key));
  if (key.startsWith('im:')) drawIms();
}

function drawIms() {
  const list = $('[data-cx-ims]', main);
  if (!list) return;
  const items = [];
  for (const x of ims) {
    if (blocked(x.with.id)) continue;
    const key = `im:${x.with.id}`;
    const c = convOf(key);
    const quiet = muted.has(key);
    const a = el('a', { class: `cx-row${c.unread && !quiet ? ' is-unread' : ''}${quiet ? ' is-muted' : ''}`, href: `/chat/?im=${x.with.id}`, 'data-cx-open': key });
    if (open === key) a.setAttribute('aria-current', 'true');
    const txt = el('span', { class: 'cx-txt' });
    const name = el('span', { class: 'cx-name' });
    name.append(el('span', { class: 'cx-label' }, x.with.name));
    if (x.with.buddy) name.append(el('small', { class: 'cx-note' }, 'Buddy'));
    const last = x.last ? `${x.last.from === ME ? 'You: ' : ''}${plainLine(x.last.text)}` : '';
    txt.append(name, el('span', { class: 'cx-last' }, last));
    a.append(avatar(x.with.name), txt);
    const badge = el('span', { class: 'cx-badge', 'data-cx-unread': '', hidden: !c.unread || quiet }, String(c.unread));
    a.append(badge);
    rows.set(key, a);
    const li = el('li');
    li.append(a);
    items.push(li);
  }
  if (!items.length) items.push(el('li', { class: 'cx-empty' }, WORDS.noIms));
  list.replaceChildren(...items);
  // The open IM's name, now that it is known.
  const c = open.startsWith('im:') ? convs.get(open) : null;
  const head = c && pane.querySelector(`[data-cx-conv="${CSS.escape(open)}"] .cx-head-name`);
  if (c && head && head.textContent !== nameOf(c.id)) {
    c.label = nameOf(c.id);
    head.textContent = c.label;
    document.title = `${c.label} – Community – Groddle Afternoon`;
    const av = head.closest('.cx-head').querySelector('.cx-av');
    if (av) {
      av.textContent = [...c.label][0].toUpperCase();
      av.dataset.hue = String(hueOf(c.label));
    }
    const field = pane.querySelector('#cchan-text');
    if (field) field.placeholder = `Message ${c.label}`;
  }
}

async function loadIms() {
  const r = await call('chat/ims');
  if (!r.ok) return;
  ims = r.data.convs || [];
  for (const x of ims) people.set(x.with.id, { ...(people.get(x.with.id) || {}), id: x.with.id, name: x.with.name });
  drawIms();
}

function statusWords(p, { buddy = false } = {}) {
  if (!p) return WORDS.offline;
  const base = WORDS[p.status] || WORDS.game;
  const street = p.street && streets.get(p.street)?.street;
  if (buddy && p.status !== 'web') return street ? `Online: ${street}` : p.status === 'idle' ? WORDS.idle : 'Online';
  return street ? `${base} · ${street}` : base;
}

function drawBuddies() {
  const list = $('[data-cx-buddies]', main);
  if (!list) return;
  const items = [];
  const all = [...buddies.list].filter((b) => !blocked(b.id));
  all.sort((a, b) => Number(around.has(b.id)) - Number(around.has(a.id)) || a.name.localeCompare(b.name));
  for (const b of all) {
    const p = around.get(b.id);
    const li = el('li', { 'data-online': String(Boolean(p)), 'data-cx-buddy': String(b.id), 'data-name': b.name });
    const info = people.get(b.id);
    li.append(avatar(b.name, 'cx-av-lg', { tile: info?.tile || null, status: p ? p.status : '' }));
    const who = info?.profile ? el('a', { class: 'cx-who', href: info.profile }) : el('span', { class: 'cx-who' });
    who.append(...namedNodes(b.id, b.name), el('small', {}, statusWords(p, { buddy: true })), ...formerlyNote(info));
    li.append(who);
    const im = el('button', { type: 'button', class: 'cx-chip', 'aria-label': `IM ${b.name}` }, 'IM');
    im.addEventListener('click', () => openConv(`im:${b.id}`, { focus: true }));
    li.append(im);
    if (p && p.status !== 'web') li.append(el('a', { class: 'cx-chip', href: '/play/online/', 'aria-label': `Visit ${b.name} in the game` }, 'Visit'));
    items.push(li);
  }
  if (!items.length) items.push(el('li', { class: 'cx-empty' }, buddies.loaded ? WORDS.noBuddies : 'Loading your buddies…'));
  // The players you block, last and quiet, so their menu (Unblock) is still within reach.
  for (const b of [...blockedList].sort((x, y) => x.name.localeCompare(y.name))) {
    const li = el('li', { 'data-online': 'false', 'data-cx-buddy': String(b.id), 'data-name': b.name, 'data-blocked': '' });
    li.append(avatar(b.name, 'cx-av-lg'));
    const who = el('span', { class: 'cx-who' });
    who.append(el('span', { class: 'cx-label' }, b.name), el('small', {}, WORDS.blocked));
    li.append(who);
    items.push(li);
  }
  list.replaceChildren(...items);
}

async function loadBuddies() {
  const r = await call('buddies?seen=0');
  if (!r.ok) return null;
  const seen = new Map();
  for (const b of [...(r.data.buddies || []), ...(r.data.reverse || [])]) if (!seen.has(b.id)) seen.set(b.id, { id: b.id, name: b.name });
  buddies = { list: [...seen.values()], loaded: true };
  fewBuddies = r.data.buddies || [];
  held.clear();
  for (const b of r.data.buddies || []) held.add(Number(b.id));
  blocks.clear();
  blockedList = [];
  for (const b of r.data.ignoring || []) {
    blocks.add(Number(b.id));
    blockedList.push({ id: Number(b.id), name: String(b.name || '') });
  }
  drawBuddies();
  return r.data.watch?.token || null;
}

// —— Who's around ——

function drawAround() {
  const list = $('[data-cx-people]', main);
  if (!list) return;
  const count = $('[data-cx-around-count]', main);
  if (!live.on) {
    list.replaceChildren(el('li', { class: 'cx-empty' }, WORDS.aroundDown));
    if (count) count.textContent = '';
    return;
  }
  const all = [...around.values()];
  all.sort((a, b) => Number(Boolean(b.me)) - Number(Boolean(a.me)) || Number(Boolean(b.buddy)) - Number(Boolean(a.buddy)) || a.name.localeCompare(b.name));
  const items = [];
  for (const p of all) {
    const info = people.get(p.id);
    const li = el('li', { 'data-cx-person': String(p.id), 'data-status': p.status, 'data-name': p.name, ...(p.me ? { 'data-me': '' } : {}) });
    li.append(avatar(p.name, 'cx-av-lg', { tile: info?.tile || null, status: p.me && off ? '' : p.status }));
    const who = !p.me && info?.profile ? el('a', { class: 'cx-who', href: info.profile }) : el('span', { class: 'cx-who' });
    who.append(...namedNodes(p.id, p.me ? `${p.name} (${WORDS.you})` : p.name), el('small', {}, p.me && off ? WORDS.hidden : statusWords(p)), ...formerlyNote(info));
    li.append(who);
    if (!p.me && p.buddy) {
      const im = el('button', { type: 'button', class: 'cx-chip', 'aria-label': `IM ${p.name}` }, 'IM');
      im.addEventListener('click', () => openConv(`im:${p.id}`, { focus: true }));
      li.append(im);
    }
    items.push(li);
  }
  if (all.filter((p) => !p.me).length === 0) items.push(el('li', { class: 'cx-empty' }, WORDS.aroundNone));
  list.replaceChildren(...items);
  if (count) count.textContent = String(all.filter((p) => !p.me).length);
  main.dataset.cxAroundN = String(all.filter((p) => !p.me).length);
}

let peopleWait = null;
function needPeople() {
  clearTimeout(peopleWait);
  peopleWait = setTimeout(async () => {
    const ids = [...new Set([...around.keys(), ...buddies.list.map((b) => b.id)])].filter((id) => !people.get(id)?.checked).slice(0, 100);
    const sts = [...new Set([...around.values()].map((p) => p.street).filter((s) => s && !streets.has(s)))].slice(0, 50);
    if (!ids.length && !sts.length) return;
    const r = await call(`chat/people?ids=${ids.join(',')}&streets=${sts.join(',')}`);
    if (!r.ok) return;
    for (const p of r.data.people || []) people.set(p.id, { ...p, checked: true });
    for (const id of ids) if (!people.has(id)) people.set(id, { id, checked: true });
    for (const [t, w] of Object.entries(r.data.streets || {})) streets.set(t, w);
    drawAround();
    drawBuddies();
  }, 150);
}

/** G1213: "formerly <old name>" for 30 days after a player's own rename (chat/people formerly), so friends still know them. */
function formerlyNote(info) {
  return info?.formerly ? [el('small', { class: 'cx-formerly' }, `formerly ${info.formerly}`)] : [];
}

function aroundToggle(on) {
  const wide = matchMedia('(min-width: 1181px)').matches;
  const next = on ?? (main.dataset.cxAround === 'off' || (!wide && main.dataset.cxAround !== 'on'));
  main.dataset.cxAround = next ? 'on' : 'off';
  if (wide) try { localStorage.setItem('groddle-chat-around', main.dataset.cxAround); } catch { /* private window */ }
  for (const b of document.querySelectorAll('[data-cx-around-open]')) b.setAttribute('aria-expanded', String(next));
}

/** Both Appear offline boxes: Who's around's, and the list's own on a narrow window (#1761). */
function drawOffline({ busy = false } = {}) {
  for (const box of main.querySelectorAll('[data-cx-offline]')) {
    if (!busy) box.checked = off;
    box.disabled = busy;
  }
}

async function setOffline(next) {
  drawOffline({ busy: true });
  const r = await call('account/presence', { method: 'PUT', body: { off: next } });
  if (r.ok) off = Boolean(r.data.off);
  drawOffline();
  if (r.ok) drawAround();
}

// —— Live: the socket, else polling ——

let ws = null;
let wait = 2000;
let watchTimer = null;
let pollTimer = null;

function send(t, payload = {}) {
  if (!ws || ws.readyState !== 1 || !live.on) return false;
  ws.send(JSON.stringify({ t, ...payload }));
  return true;
}

function setLive(on) {
  live.on = on;
  main.dataset.cxLive = on ? 'on' : 'off';
  if (on) {
    clearInterval(pollTimer);
    pollTimer = null;
  } else if (!pollTimer) pollTimer = setInterval(poll, POLL_MS);
  drawAround();
}

async function poll() {
  if (document.hidden || live.on || !open) return;
  const c = convOf(open);
  if (!c.loaded) return;
  if (c.kind === 'chan') {
    const r = await call(`chat/channels/${c.id}?after=${c.newest}&since=${c.since}`);
    if (!r.ok || live.on) return;
    // Deleted first: a reply's parent comes back in changed with its count as it is now.
    for (const g of r.data.gone || []) dropLine(c.key, Number(g.lid), Number(g.parent) || 0);
    keep(c, [...(r.data.changed || []), ...(r.data.lines || [])]);
    c.since = Number(r.data.now) || c.since;
    if (Number(r.data.now) > 0) clockOff = Number(r.data.now) - Date.now();
    redraw(c);
  } else {
    const r = await call(`chat/ims/${c.id}?limit=50`);
    if (!r.ok || live.on) return;
    keep(c, r.data.lines);
    redraw(c);
  }
  if (thread) loadThread(convOf(thread.key), thread.parent);
}

async function watchTokens() {
  const [b, g] = await Promise.all([loadBuddies(), call('groups')]);
  if (g.ok) {
    keepChats(g.data?.chats);
    takeFew(g.data?.buddyChats);
    takeHelp(g.data?.chatHelp);
  }
  return { buddies: b, groups: g.ok ? g.data?.watch?.token || null : null };
}

async function connect() {
  const t = await call('realtime', { method: 'POST', body: { via: 'web' } });
  const tokens = await watchTokens();
  if (!t.ok || !tokens.buddies || !tokens.groups) return retry();
  const url = t.data.url || `${location.protocol === 'https:' ? 'wss:' : 'ws:'}//${location.host}${t.data.path || '/ws'}`;
  let sock;
  try {
    sock = new WebSocket(url);
  } catch {
    return retry();
  }
  ws = sock;
  sock.addEventListener('open', () => sock.send(JSON.stringify({ t: 'auth', ticket: t.data.ticket })));
  sock.addEventListener('message', (e) => {
    let m;
    try { m = JSON.parse(e.data); } catch { return; }
    if (m.t === 'hello') {
      off = Boolean(m.off);
      drawOffline();
      sock.send(JSON.stringify({ t: 'web_watch', buddies: tokens.buddies, groups: tokens.groups }));
      return;
    }
    if (m.t === 'web_status') {
      typingLive = m.typing === true;
      extras?.stale();
      if (typing) typing.live = typingLive;
      wait = 2000;
      setLive(true);
      clearInterval(watchTimer);
      watchTimer = setInterval(async () => {
        const fresh = await watchTokens();
        if (fresh.buddies && fresh.groups) send('web_watch', fresh);
      }, WATCH_MS);
      // What was said while we were away.
      if (open) load(convOf(open));
      return;
    }
    onMessage(m);
  });
  sock.addEventListener('close', () => {
    if (ws !== sock) return;
    ws = null;
    typingLive = false;
    if (typing) typing.live = false;
    if (places) {
      places.at.stop();
      places.counts = null;
    }
    clearInterval(watchTimer);
    setLive(false);
    retry();
  });
}

function retry() {
  setLive(false);
  setTimeout(connect, wait);
  wait = Math.min(30000, wait * 2);
}

/** QA: how many of each kind the socket brought. */
const heard = {};
function onMessage(m) {
  heard[m.t] = (heard[m.t] || 0) + 1;
  // Something that may be a notification (src/Notifications.php): the bell asks again in a moment.
  if (m.t === 'thread_said' || m.t === 'board_post' || m.t === 'buddy_added' || (m.t === 'im' && Number(m.line?.from) !== ME)) notif?.soon();
  switch (m.t) {
    case 'channel_places':
      startPlaces(m.places || {});
      return;
    case 'channel_read': {
      // Read in another window of yours, or in the game.
      const c = convs.get(`chan:${webChannel(m.channel)}`);
      if (!c || !places?.at.heard(String(m.channel), m.lid) || onScreen(c)) return;
      c.unread = shownLines(c).filter((l) => l.id > Number(m.lid) && l.from !== ME).length;
      markRail(c);
      return;
    }
    case 'channel_said': {
      const key = `chan:${webChannel(m.channel)}`;
      if (!rows.has(key) && !convs.has(key)) return;
      // I1340: someone called you by name: the bell asks again (src/Notifications.php, kind call).
      if (Number(m.id) !== ME && !blocked(m.id) && links?.callsMe?.(m.text) && (open !== key || document.hidden)) notif?.soon();
      const c = convOf(key);
      c.last = Math.max(c.last || 0, Number(m.lid) || 0);
      // I1341: said while this page was hidden: the line over the new ones starts at the first.
      if (open === key && placed(c) && Number(m.id) !== ME && !onScreen(c) && !c.unread) c.newFrom = places.at.of(placeName(c));
      if (!c.loaded && open !== key) {
        if (Number(m.id) !== ME) c.unread += 1;
        markRail(c);
        lastOn(key, m);
        return;
      }
      keep(c, [m]);
      if (Number(m.id) === ME && open === key) c.newFrom = 0;
      if (open === key) redraw(c);
      if (open === key ? placed(c) && !onScreen(c) && Number(m.id) !== ME : Number(m.id) !== ME) {
        c.unread += 1;
        markRail(c);
      }
      typing?.said(key, Number(m.id));
      lastOn(key, m);
      return;
    }
    case 'channel_note': {
      // Quiet, as in the game's drawer: no unread count, and the rail's last line stays a player's.
      const key = `chan:${webChannel(m.channel)}`;
      if (!rows.has(key) && !convs.has(key)) return;
      const c = convOf(key);
      addNote(c, m);
      if (open === key && c.loaded) redraw(c);
      return;
    }
    case 'thread_said': {
      const ch = webChannel(m.channel);
      if (!ch || (!rows.has(`chan:${ch}`) && !convs.has(`chan:${ch}`))) return;
      const c = convOf(`chan:${ch}`);
      addReply(c, Number(m.parent), m.line, { n: Number(m.n) || 1, last: m.last });
      // A reply under your own line, while that thread is not open: the bell has it at once.
      const parent = c.lines.get(Number(m.parent));
      const by = Number(m.line?.id);
      // The bell keeps channel threads (src/Notifications.php): a group's thread is counted on its row only.
      if (!groupOf(c.key) && parent?.from === ME && by !== ME && !blocked(by) && !(thread && thread.key === c.key && thread.parent === Number(m.parent))) {
        notif?.hint({ key: `th:${m.channel}:${Number(m.parent)}`, kind: 'thread', at: Number(m.line?.at) || Date.now(), from: { id: by, name: String(m.line?.name || '') }, text: `${m.line?.name || 'Someone'} replied to your line in ${c.label}`, snippet: plainLine(parent.text), url: `/chat/?c=${m.channel}#t${Number(m.parent)}-${Number(m.line?.lid) || 0}`.replace(/-0$/, ''), open: { conv: c.key, thread: Number(m.parent), reply: Number(m.line?.lid) || 0 } });
      }
      return;
    }
    case 'group_out': {
      // I960: out of a group: its chat goes from the list.
      const key = `chan:group-${Number(m.group) || 0}`;
      rows.get(key)?.closest('li')?.remove();
      rows.delete(key);
      convs.delete(key);
      if (open === key) openConv('chan:global');
      if (m.name) flash(`You are no longer in ${m.name}.`);
      return;
    }
    case 'buddy_chat':
      watchTokens().then((fresh) => { if (fresh.buddies && fresh.groups) send('web_watch', fresh); });
      return;
    case 'chat_pins':
      extras?.heardPins(String(m.channel || ''), m.pins);
      return;
    case 'chat_poll':
      if (!blocked(Number(m.poll?.id))) extras?.heardPoll(String(m.channel || ''), m.poll);
      return;
    case 'chat_deleted': {
      extras?.gone(String(m.channel || ''), Number(m.lid));
      const sum = m.n === undefined ? undefined : Number(m.n) > 0 ? { n: Number(m.n), last: m.last } : null;
      dropLine(`chan:${webChannel(m.channel)}`, Number(m.lid), Number(m.parent) || 0, sum);
      return;
    }
    case 'chat_edited': {
      applyEditedLine(`chan:${webChannel(m.channel)}`, Number(m.lid), {
        text: String(m.text || ''),
        edited: Number(m.edited) || Date.now(),
        revisions: Array.isArray(m.revisions) ? m.revisions : null,
        parent: Number(m.parent) || 0,
      });
      return;
    }
    case 'chat_purged': {
      // A moderator's purge (groddle-afternoon-server moderation.go): every line the player said since then goes, everywhere.
      const who = Number(m.player);
      const since = Number(m.since) || 0;
      if (!(who > 0)) return;
      for (const c of convs.values()) {
        let gone = false;
        for (const [id, l] of c.lines) if (l.from === who && l.at >= since) { c.lines.delete(id); gone = true; }
        if (gone && open === c.key) redraw(c);
      }
      if (thread) {
        const kept = thread.lines.filter((l) => !(Number(l.from) === who && Number(l.at) >= since));
        if (kept.length !== thread.lines.length) { thread.lines = kept; const c = convs.get(thread.key); if (c) drawThread(c); }
      }
      return;
    }
    case 'reacted':
      setReactions(`l:${Number(m.line)}`, m.r || []);
      return;
    case 'im_reacted':
      setReactions(`im:${Number(m.with)}:${Number(m.line)}`, m.r || []);
      return;
    case 'im_edited': {
      const w = Number(m.with?.id || m.with);
      if (!(w > 0) || blocked(w)) return;
      applyEditedLine(`im:${w}`, Number(m.line), {
        text: String(m.text || ''),
        edited: Number(m.edited) || Date.now(),
        revisions: Array.isArray(m.revisions) ? m.revisions : null,
        parent: Number(m.parent) || 0,
      });
      return;
    }
    case 'im': {
      const w = Number(m.with?.id);
      if (!(w > 0) || blocked(w)) return;
      people.set(w, { ...(people.get(w) || {}), id: w, name: m.with.name || nameOf(w) });
      const c = convOf(`im:${w}`);
      c.label = m.with.name || c.label;
      const line = m.line || {};
      if (Number(line.parent) > 0) {
        addReply(c, Number(line.parent), line);
        return;
      }
      keep(c, [line]);
      typing?.said(c.key, Number(line.from));
      const mine = Number(line.from) === ME;
      const at = ims.findIndex((x) => x.with.id === w);
      const entry = { with: { id: w, name: c.label, buddy: buddies.list.some((b) => b.id === w) }, last: { from: Number(line.from), text: String(line.text || ''), at: Number(line.at) || Date.now() } };
      if (at >= 0) ims.splice(at, 1);
      ims.unshift(entry);
      if (open === c.key) {
        redraw(c);
        if (!mine) send('im_read', { with: w });
      } else if (!mine) c.unread += 1;
      // An IM while you weren't looking (another conversation open, or the tab hidden): the bell has it at once.
      if (!mine && (open !== c.key || document.hidden)) {
        const name = c.label;
        notif?.hint({ key: c.key, kind: 'im', at: Number(line.at) || Date.now(), from: { id: w, name }, textFor: (n) => (n > 1 ? `${name} sent you ${n} IMs` : `${name} sent you an IM`), snippet: plainLine(String(line.text || '')), url: `/chat/?im=${w}`, open: { conv: c.key, ...(Number(line.parent) > 0 ? { thread: Number(line.parent), reply: Number(line.id) || 0 } : { line: Number(line.id) || 0 }) } });
      }
      drawIms();
      return;
    }
    case 'presence':
      around.clear();
      for (const p of m.players || []) around.set(Number(p.id), p);
      off = Boolean(m.you?.off);
      needPeople();
      drawAround();
      drawBuddies();
      return;
    case 'presence_up':
      if (m.player) around.set(Number(m.player.id), m.player);
      needPeople();
      drawAround();
      drawBuddies();
      return;
    case 'presence_gone':
      around.delete(Number(m.id));
      drawAround();
      drawBuddies();
      return;
    case 'chat_typing': {
      const id = Number(m.id);
      if (!(id > 0) || id === ME || blocked(id)) return;
      typing?.heard(Number(m.with) > 0 ? `im:${Number(m.with)}` : `chan:${webChannel(m.channel)}`, id, String(m.name || ''));
      return;
    }
    case 'status_words':
      marks?.setStatusWord(Number(m.id), String(m.text || ''), Number(m.until) || 0);
      return;
    case 'name_colour':
      colours?.m.setNamePick?.(Number(m.id), m.c ?? null);
      repaintNames();
      return;
    case 'presence_you': {
      off = Boolean(m.off);
      drawOffline();
      drawAround();
      return;
    }
    case 'board_post':
      if (topicNow.thread && Number(m.thread) === topicNow.thread) topicNow.fn?.();
      else if (main.dataset.board === m.board || pane.querySelector(`[data-cx-board="${CSS.escape(String(m.board))}"]`)) boardNews(m);
      return;
    case 'booted':
      location.reload();
      return;
    default:
  }
}

function lastOn(key, m) {
  const row = rows.get(key);
  const last = row && $('[data-cx-last]', row);
  if (last) last.textContent = `${Number(m.id) === ME ? 'You' : m.name}: ${plainLine(m.text)}`;
}

/** A new topic or reply on the board being read: say so at the top of its list. */
function boardNews() {
  let note = pane.querySelector('[data-cx-board-news]');
  if (!note) {
    note = el('p', { class: 'cnew', 'data-cx-board-news': '' });
    const a = el('a', { href: location.pathname }, 'New posts: show them');
    note.append(a);
    pane.querySelector('.cx-list-log')?.prepend(note);
  }
}

// —— Wiring ——

export function start(helpers) {
  ({ main, call, say, SAID, openPicker, live, lineReact, topicNow, notif, nav, grow, touchKeys } = helpers);
  ME = Number(main.dataset.me) || 0;
  try { muted = readMuted(localStorage.getItem(MUTED_KEY)); } catch { muted = new Set(); }
  pane = $('[data-cx-pane]', main);
  aroundBox = $('[data-cx-around]', main);
  threadBox = $('[data-cx-thread]', main);
  lineReact.fn = reactLine;
  try {
    for (const r of JSON.parse(main.dataset.reactions || '[]')) REACT_DEFS.set(r.key, { glyph: r.glyph, label: r.label, art: r.art });
  } catch { /* none */ }
  // The channels and group chats the page drew in the rail (a group muted in the game: data-cx-muted).
  for (const a of main.querySelectorAll('[data-cx-open^="chan:"]')) {
    rows.set(a.dataset.cxOpen, a);
    if (a.hasAttribute('data-cx-muted') && groupOf(a.dataset.cxOpen)) charMuted.add(`group:${groupOf(a.dataset.cxOpen)}`);
  }
  main.addEventListener('click', (e) => {
    const f = e.target.closest('[data-cx-few-new], [data-cx-few]');
    if (f) return void fewWindow(Number(f.dataset.cxFew) || 0, f);
    // A rail row: in place (Cmd, Ctrl, Shift, Alt and the middle button keep the link's new tab).
    const row = e.target.closest('[data-cx-open]');
    if (row && !e.defaultPrevented && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey && e.button === 0) {
      e.preventDefault();
      openConv(row.dataset.cxOpen, { focus: false });
      return;
    }
    const th = e.target.closest('[data-cx-thread-open], [data-cx-replies]');
    if (th) {
      e.preventDefault();
      const key = th.closest('[data-cx-conv]')?.dataset.cxConv || open;
      openThread(key, Number(th.dataset.cxThreadOpen || th.dataset.cxReplies));
      return;
    }
    const chip = e.target.closest('.cchan-line button[data-react]');
    if (chip) {
      reactLine(chip.closest('[data-rk]'), chip.dataset.react, chip.getAttribute('aria-pressed') !== 'true');
      return;
    }
    const add = e.target.closest('.cchan-line [data-react-open]');
    if (add) {
      openPicker(add.closest('[data-rk]'), add);
      return;
    }
    const edBtn = e.target.closest('.cchan-line [data-cx-edit]');
    if (edBtn) {
      openLineEdit(edBtn.closest('.cchan-line'));
      return;
    }
    const revBtn = e.target.closest('.cchan-line [data-cx-revisions]');
    if (revBtn) {
      toggleRevisions(revBtn.closest('.cchan-line'));
      return;
    }
    if (e.target.closest('[data-cx-around-open]')) aroundToggle();
    if (e.target.closest('[data-cx-around-close]')) aroundToggle(false);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (thread) closeThread({ note: true });
    else if (main.dataset.cxAround === 'on' && !matchMedia('(min-width: 1181px)').matches) aroundToggle(false);
  });
  for (const box of main.querySelectorAll('[data-cx-offline]')) box.addEventListener('change', (e) => setOffline(e.target.checked));
  try {
    const saved = localStorage.getItem('groddle-chat-around');
    if (matchMedia('(min-width: 1181px)').matches) main.dataset.cxAround = saved === 'off' ? 'off' : 'on';
    else main.dataset.cxAround = 'off';
  } catch { main.dataset.cxAround = matchMedia('(min-width: 1181px)').matches ? 'on' : 'off'; }
  // Input keeps you from showing idle.
  let activeAt = 0;
  const active = () => {
    const now = Date.now();
    if (now - activeAt < ACTIVE_MS) return;
    if (send('active')) activeAt = now;
  };
  for (const k of ['keydown', 'pointerdown', 'wheel']) document.addEventListener(k, active, { passive: true });
  // Back and Forward, and every move inside /chat/, come through chat-nav.js.
  if (nav) {
    nav.app.show = showRoute;
    nav.app.leave = leaveConv;
  }

  loadIms();
  if (colours) loadColours();
  call('account/presence').then((r) => {
    if (!r.ok) return;
    off = Boolean(r.data.off);
    drawOffline();
  });
  setLive(false);
  connect();
  if (main.dataset.cxActive === 'chan') {
    const q = new URLSearchParams(location.search);
    const first = main.querySelector('[data-cx-open^="chan:"]')?.dataset.cxOpen || '';
    const key = q.get('im') ? `im:${Number(q.get('im'))}` : q.get('c') && rows.has(`chan:${q.get('c')}`) ? `chan:${q.get('c')}` : first;
    if (key) {
      // A link to a line (#l<id>, Copy link to this line) or to its thread (#t<id>).
      wanted = { key, ...lineHash(location.hash) };
      showConv(key);
      // A phone opens on the list unless a conversation was asked for.
      if (!q.get('im') && !q.get('c')) main.dataset.cxView = 'list';
    }
  }
  // The bell (community/notifications.js): what is being looked at is read, and a click opens in place.
  if (notif) {
    notif.app.looking = () => [
      ...(open.startsWith('im:') ? [open] : []),
      ...(thread && thread.key.startsWith('chan:') && !groupOf(thread.key) ? [`th:${thread.key.slice(5)}:${thread.parent}`] : []),
    ];
    notif.app.open = ({ conv, thread: lid, reply, line }) => {
      if (!/^(?:chan:(?:global|help|trade)|im:\d+)$/.test(conv) || (conv.startsWith('chan:') && !rows.has(conv))) return false;
      const hash = lid ? `#t${Number(lid)}${reply ? `-${Number(reply)}` : ''}` : line ? `#l${Number(line)}` : '';
      const url = `${convPath(conv)}${hash}`;
      if (nav) nav.go(url);
      else showRoute({ view: conv.startsWith('im:') ? 'im' : 'chan', key: conv, hash });
      return true;
    };
  }
  // Right-click menus (community/chat-menus.js, the game's context-menu component).
  import(`./chat-menus.js${new URL(import.meta.url).search}`).then((m) => m.startMenus(menuApi())).catch((e) => console.warn('chat menus', e));
  loadPlaces();
  document.addEventListener('visibilitychange', () => (document.hidden ? places?.at.flush() : seen()));
  addEventListener('pagehide', () => places?.at.flush());
  // On a phone, coming from the list to the conversation puts its lines on screen.
  new MutationObserver(seen).observe(main, { attributes: true, attributeFilter: ['data-cx-view'] });
  globalThis.groddleChat = {
    get live() { return live.on; },
    get open() { return open; },
    get thread() { return thread ? `${thread.key}#${thread.parent}` : ''; },
    around: () => [...around.values()].map((p) => ({ ...p })),
    heard: () => ({ ...heard }),
    convs: () => [...convs.values()].map((c) => ({ key: c.key, lines: c.lines.size, unread: c.unread })),
    show: (key) => openConv(key),
    openThread: (key, id) => openThread(key, Number(id)),
    send,
  };
}
