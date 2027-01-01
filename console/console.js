/**
 * The administrators' console (/console/, src/AdminConsolePage.php). Every
 * figure comes from groddle/v1/admin/* (src/AdminConsole.php, manage_options
 * only) with the session's REST nonce; the page itself holds nothing.
 *
 * - Online now: polled every POLL_MS while the tab is visible (the realtime
 *   server's own list, through the site), with how long each has been on.
 * - Find a player: characters by name, online or not.
 * - Each player has a menu: click or right-click the row (it opens at the
 *   pointer), its menu button, or Enter, Shift+F10 or the Menu key on the
 *   focused row. A click on a link or control in the row, a double click, or
 *   the click that ends selecting text leaves it shut (rowClickOpens). Arrow
 *   keys move in the menu, Enter or Space picks, Escape closes and gives focus
 *   back. Every menu here is showMenu's (a report's too).
 * - Give (the player menu): search the give catalog (findItems), or Browse by category (Austin
 *   2026-11-24; itemGroups): each category with its count, each item with where the game gives it
 *   (admin/catalog from data/item-sources.json, groddle-afternoon tools/build-item-sources.mjs: sold,
 *   made, harvested, found or given, between players) or Admin only (not in the game yet) with why,
 *   Show all or only those (by category), and a price band. Price is GSJS base_cost, never called
 *   rarity: Glitch had no rarity scale, only a rare tag on a few limited editions (shown as Rare).
 * - An administrator's menu (online) also has Go to the Interrogation room (admin/interrogation):
 *   their game goes to the moderators' room no door leads into (game js/interrogation-room.js),
 *   and the room's door takes them back where they were.
 * - Rook attacks: every street with a Rook over it now (admin/rooks, the realtime server's own
 *   list, polled with Online now), with its phase, health and wing beats and who is there, and
 *   End attack (a confirm step first; admin/rook_end): the Rook flies off as after its third wing
 *   beat, nobody gets iMG, what it rooked stays rooked (Austin 2026-11-03).
 * - Message everyone: one message to every player online now (admin/broadcast),
 *   with how many will see it and a confirm step; one a minute.
 * - Bans with Unban, and the activity log of every administrator's action.
 * - Reports (the second tab; src/AdminTickets.php): players' bug reports as
 *   threads, unread first, with a status filter; the header counts every report the filter
 *   holds (reportsCount), a page of 200 at a time with Show older for the next; a thread shows what the game
 *   knew, the picture of the game when the report carries one (a click opens it
 *   full size in a popup, Cmd-click in a tab; pictureSrc), the messages (a player's reply may carry a
 *   picture of its own, G791, opened the same way), a reply box (the player is emailed, or with Don't
 *   email ticked it is a note they only see in the game; the box stays
 *   ticked from report to report, for closing many related ones), Mark working
 *   on it (and Not working on it: ticket 49, a status the player sees as its
 *   own chip; no email) and Close or Reopen. A first message the player
 *   changed before anyone read it says edited. Polled every TICKETS_POLL_MS
 *   while the tab is visible. #reports opens the tab, #report=<id> a report.
 *   A reply written for the next release (src/TicketDrafts.php, Austin 2026-12-27) fills the box: what is
 *   changed there is saved as it is typed (DRAFT_SAVE_MS) and goes out with the release as it stands, unless
 *   Hold back is ticked; Send now sends it at once, Discard draft takes it away, and Save for the release makes
 *   one of a reply of your own. Ready to send lists them all with their words; the other reports one answers
 *   say so. Its Don't email is the draft's own.
 *   Search (Austin 2026-11-24): the box searches the subject, every message's words, the player's
 *   name and the report number (#123 or 123) on the site (admin/tickets q, paged like the list; the
 *   status filter still applies), REPORT_SEARCH_MS after the last key; the line under it counts the
 *   matches (searchStatus), the rows mark what matched (highlightParts) and show the message that
 *   holds it; #reports?q=<words> opens a search (reportsHash). Each report has a menu (reportMenuFor)
 *   in the list (its menu button, right-click at the pointer, Shift+F10 or the Menu key on the row)
 *   and on the open report (its ⋯ button, or right-click or Shift+F10 on its head): Open, Reply (the
 *   reply box: the email goes only from Send reply, with Don't email as it stands), Working on it,
 *   Close or Reopen (the same routes as the buttons; no email), Score credit (the Credit box), the
 *   player's own menu, Copy link (#report=<id>) and Mark read while unread (opening it is what marks
 *   it read; the site has no route to mark one unread).
 *   Each message has the chat's reactions (Austin 2026-11-18): its chips (who reacted in the tip,
 *   yours pressed; a click puts yours on or takes it off) and React, the set in a row (reactionSet,
 *   from main[data-reactions]: the site's data/reactions.json, the game's js/chat-reactions.js
 *   REACTIONS). POST admin/tickets/<id>/messages/<message>/reactions: no email, no status change,
 *   not a reply.
 * - Chat log (a tab of its own; src/AdminConsole.php chatlog, the realtime server's log): what
 *   players said on streets, in channels and in parties, newest first, refused lines marked
 *   (too fast, or silenced in a channel). Search by player (a name, or #id), words, kind, and
 *   days (the viewer's own days: chatlogParams), or refused lines only; Older pages back. Times
 *   show in the viewer's time zone. A player's menu has Chat history, which opens the tab
 *   filtered to them; a name in the log opens that player's menu. #chat opens it, #chat=<id>
 *   filtered to one player. A channel line an administrator deleted for everyone (Delete line on
 *   /chat/) stays as it was said, marked Deleted, with who and when (chatDeleted).
 * - Credits (src/AdminReportCredits.php): the points each report earned for the Contribute page's
 *   testers board, the board as it stands and the closed and answered reports not scored yet (a click
 *   opens the report). A report's thread has a Credit box: its score (kind, points, reason, refs, who
 *   scored it and when) and a form to set or change it (PUT admin/tickets/<id>/credit; picking a kind
 *   puts in its points). #credits opens the tab. An administrator's own reports (player.admin: the
 *   team by capability, src/Team.php) are listed and can be scored, marked Admin; they never count
 *   on either board (Austin 2026-11-24).
 * - Boards (src/AdminBoards.php, Austin 2026-11-04): the notes players pinned on the shared Notice
 *   Boards (src/LedgerBoard.php), reported ones first: where, the words, who wrote and who pinned it,
 *   how many reported it (a player's Report makes a ticket in Reports too). Show On the boards,
 *   Reported or All. Remove (a confirm step first; admin/board_remove) takes it off the board for
 *   everyone there; nothing goes back to anyone. #boards opens the tab.
 *   A report of a note listed at the Auction House (src/LedgerAuction.php report) has its listing under
 *   the report in Reports (auctionReport, src/AdminAuctions.php): the words, writer, seller and price,
 *   how it stands, and Take down (a confirm step first; admin/auction_takedown, calls1203): the listing
 *   ends, the note goes back to its seller by mail as a cancelled auction does, its reports are closed.
 *   Under it, Snaps (src/SnapModeration.php, Austin 2026-12-02): Reported, Public or Hidden, each
 *   with its picture, owner, place and reports; Hide (a confirm step first; admin/snap_hide) takes a
 *   Snap off profiles, Snap Frames and Cameras for everyone, its owner sees it marked hidden; Show
 *   again puts it back. A Snap report's thread in Reports has the same Hide under its note.
 * - Community (src/AdminCommunity.php, Austin 2026-11-04): posts on the Community boards (/chat/,
 *   src/Community.php), Reported, Newest or Removed: the thread (a link to the post), the words, the
 *   writer, how many reported it. Remove and Restore (a confirm step first; removing a thread's first
 *   post takes the thread off its board), Pin and Lock on the thread, Stop posting on the writer (1, 3,
 *   7 or 30 days or until lifted, with a reason), and who is stopped with Lift. #community opens it.
 * - Builder (the last tab, only when the site option groddle_builder_enabled is on;
 *   src/AdminBuilder.php): the level builder's drafts with their streets, each opening the
 *   builder page (/console/builder/#draft=<id>), Archive, and a new draft (title, and an id
 *   made from it until you type your own). Loaded when the tab opens, then every
 *   DRAFTS_POLL_MS while it is shown. #builder opens it.
 *
 * Everything a player or an administrator wrote is set as text, never HTML.
 * Pure helpers are exported for tests (spike tests/g407-admin-console.test.js).
 */

export const POLL_MS = 5000;
export const LOG_POLL_MS = 15000;
export const TEXT_MAX = 500;
export const REASON_MAX = 200;
export const GIVE_STACKS = 10;
export const GIVE_EACH = 999;
export const GIVE_CURRANTS = 100000;
export const TICKETS_POLL_MS = 15000;
/** An administrator's reply (src/TicketStore.php MAX_ADMIN_MESSAGE). */
export const TICKET_MAX = 10000;
export const DRAFTS_POLL_MS = 15000;

/** A draft id from a title: lowercase words joined by hyphens, starting with a letter, 3 to 48 long (src/BuilderStore.php ID). */
export function draftIdFrom(title) {
  let id = String(title || '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
    .replace(/[^a-z0-9]+/g, '-').replace(/^[^a-z]+/, '').replace(/-+$/, '').slice(0, 48).replace(/-+$/, '');
  if (id.length > 0 && id.length < 3) id = `${id}-zone`.slice(0, 48);
  return id;
}

/** Whether an id is a draft id the site takes. */
export function draftIdOk(id) {
  return /^[a-z][a-z0-9-]{2,47}$/.test(String(id || ''));
}

/** The builder page's address for a draft (and one of its streets). */
export function builderHref(draft, street = '') {
  const id = encodeURIComponent(String(draft || ''));
  return `/console/builder/#draft=${id}${street ? `&street=${encodeURIComponent(street)}` : ''}`;
}

/** One draft's line under its title: rev, streets, when. */
export function draftWords(d, when = (iso) => iso) {
  const n = Array.isArray(d?.streets) ? d.streets.length : 0;
  const streets = n === 0 ? 'no streets yet' : n === 1 ? '1 street' : `${n} streets`;
  return `rev ${d?.rev ?? 0} · ${streets} · saved ${when(d?.updatedAt || '')}`;
}

/** The reply box's button and hint, emailing or not (Don't email ticked). */
export function replyFormWords(noEmail) {
  return noEmail
    ? { send: 'Add note', placeholder: 'Plain text. The player sees it in the game. No email goes.' }
    : { send: 'Send reply', placeholder: 'Plain text. The player sees it in the game and gets an email.' };
}

/** A report's picture address from the site (src/TicketPictures.php), or a message's (G791: /<ticket>/<message>, then /<n>), or '' for anything else. */
export function pictureSrc(picture) {
  const url = typeof picture?.url === 'string' ? picture.url : '';
  return /^\/report-pictures\/\d{1,12}(?:\/\d{1,12}(?:\/[1-9]\d{0,2})?)?$/.test(url) ? url : '';
}

/** A message's pictures from the site: its list (several since 2026-11-15, up to 30 since 2026-12-07), else G791's one picture. */
export function messagePictures(m) {
  const list = Array.isArray(m?.pictures) ? m.pictures : m?.picture ? [m.picture] : [];
  return list.filter((p) => pictureSrc(p));
}

/**
 * A message's text files from the website (Support, 2026-11-27; src/TicketFiles.php): {url, name, bytes}, only
 * the ones at a file address. Each is a download, served as plain text to the player and administrators.
 */
export function messageFiles(m) {
  const list = Array.isArray(m?.files) ? m.files : [];
  return list.filter((f) => typeof f?.url === 'string' && /^\/report-files\/\d{1,12}\/\d{1,12}\/[1-9]$/.test(f.url))
    .map((f) => ({ url: f.url, name: typeof f.name === 'string' && f.name ? f.name : 'file.txt', bytes: Math.max(0, Number(f.bytes) || 0) }));
}

/** A file's size as the list shows it: 12 KB, 1 KB for anything under one. */
export function fileSize(bytes) {
  return `${Math.max(1, Math.round((Number(bytes) || 0) / 1024))} KB`;
}

/** A ticket's status in words (src/TicketStore.php STATUSES). */
/** The kinds of change a report can lead to, with their points (src/ReportCredits.php KINDS, KIND_WORDS, CAP). */
export const CREDIT_KINDS = Object.freeze({ safety_fix: 5, bug_fixed: 3, improvement_shipped: 2, partial_or_clue: 1, none: 0 });
export const CREDIT_WORDS = Object.freeze({ safety_fix: 'Safety fix', bug_fixed: 'Bug fixed', improvement_shipped: 'Improvement shipped', partial_or_clue: 'Partial fix or clue', none: 'No change' });
/** The same, short enough for the scoring buttons. */
export const CREDIT_SHORT = Object.freeze({ safety_fix: 'Safety fix', bug_fixed: 'Bug fixed', improvement_shipped: 'Improvement', partial_or_clue: 'Clue', none: 'No change' });
export const CREDIT_CAP = 8;
/** #1551: what a credited report that tested a Testers' Lab feature earns on top (src/ReportCredits.php LAB_BONUS). */
export const CREDIT_LAB_BONUS = 4;

/** Refs typed in one box: split on commas, trimmed, blanks and repeats dropped. */
export function refsFrom(text) {
  const out = [];
  for (const r of String(text || '').split(',')) {
    const t = r.trim().replace(/\s+/g, ' ');
    if (t && !out.includes(t)) out.push(t);
  }
  return out;
}

/** A credit's worth (#1551): its points, plus CREDIT_LAB_BONUS for each Lab tested item (labs, or one) once it earned any (the site's ReportCredits::worth). */
export function creditWorth(c) {
  const points = Number(c?.points) || 0;
  const labs = Number.isInteger(c?.labs) ? c.labs : c?.labTested === true ? 1 : 0;
  return points > 0 ? points + CREDIT_LAB_BONUS * labs : 0;
}

/** PURE: a report's items added up (Austin 2026-12-30: each thing in a report is scored on its own): { points, scored, waiting, line }. */
export function creditTally(items = []) {
  const scored = items.filter((i) => i.kind);
  const points = scored.reduce((n, i) => n + creditWorth(i), 0);
  const waiting = items.length - scored.length;
  const line = !items.length ? 'Not scored yet'
    : waiting ? `${scored.length} of ${items.length} items scored`
      : items.length === 1 ? CREDIT_WORDS[items[0].kind] || items[0].kind : `${items.length} items scored`;
  return { points, scored: scored.length, waiting, line };
}

/**
 * PURE: the mark on a report's row in the list (admin/tickets credit): { text, note, kind, label } or null.
 * kind: scored | lab | zero | todo (answered or closed, and nobody has scored it).
 */
export function creditMark(t) {
  const c = t?.credit;
  if (!c || !c.scored) return ['answered', 'closed'].includes(t?.status) || c ? { text: 'Score', note: '', kind: 'todo', label: 'Not scored yet' } : null;
  const note = c.scored < c.items ? `${c.scored} of ${c.items}` : '';
  const label = `${c.points === 1 ? '1 point' : `${c.points} points`}${note ? `, ${note} items scored` : ''}`;
  return { text: String(c.points), note, kind: !c.points ? 'zero' : c.lab && c.items === 1 ? 'lab' : 'scored', label };
}

/** PURE: what an item's form sends. No kind: written down, not scored yet. An old score's own points stay with its kind (was). */
export function creditItemBody({ kind = '', reason = '', refs = '', labTested = false, shown = true, was = null } = {}) {
  const body = { reason: String(reason).trim(), refs: refsFrom(refs), lab_tested: Boolean(labTested), shown: Boolean(shown) };
  if (kind) Object.assign(body, { kind, points: was && was.kind === kind ? was.points : CREDIT_KINDS[kind] ?? 0 });
  return body;
}

/** A credit in one line: "4 points, Bug fixed, by the agent"; Lab tested (#1551): "7 points (3 + 4 Lab tested), Bug fixed". */
export function creditWords(c) {
  if (!c) return 'Not scored yet';
  const worth = creditWorth(c);
  const pts = worth === 1 ? '1 point' : `${worth} points`;
  const lab = worth !== (Number(c.points) || 0) ? ` (${c.points} + ${worth - (Number(c.points) || 0)} Lab tested)` : '';
  return `${pts}${lab}, ${CREDIT_WORDS[c.kind] || c.kind}${c.by === 'agent' ? ', by the agent' : ''}`;
}

export const TICKET_STATUS = Object.freeze({ open: 'Open', answered: 'Answered', working: 'Working on it', closed: 'Closed' });

/** The longest address that becomes a link (the game's js/chat-links.js LINK_MAX). */
export const LINK_MAX = 400;
// An http(s) address at the start or after a character that is not part of a word, an address or a scheme.
const LINK_CANDIDATE = /(^|[^A-Za-z0-9_@.\-/:%+])(https?:\/\/[A-Za-z0-9\-._~:/?#[\]@!$&'()*+,;=%]+)/gi;
const LINK_TRAILING = new Set(['.', ',', '!', '?', ';', ':', "'", '"', '*']);

/** PURE: an address without the punctuation after it ("site.com)." in "(see site.com)." is "site.com"). */
export function linkTrim(raw) {
  let s = String(raw || '');
  const count = (ch) => s.split(ch).length - 1;
  for (;;) {
    const c = s.at(-1);
    if (c === undefined) break;
    if (LINK_TRAILING.has(c)) s = s.slice(0, -1);
    else if (c === ')' && count(')') > count('(')) s = s.slice(0, -1);
    else if (c === ']' && count(']') > count('[')) s = s.slice(0, -1);
    else break;
  }
  return s;
}

/**
 * PURE: a message cut into words and links, in order: [{ text }] and [{ text, href, host }]
 * (Austin 2026-11-25, report #669: a reply's game link could not be clicked in the console). Only
 * http and https addresses with a host and no user name or password are links; anything else stays words.
 */
export function messageLinks(text) {
  const s = String(text ?? '');
  const out = [];
  const words = (w) => {
    if (!w) return;
    const last = out.at(-1);
    if (last && !last.href) last.text += w;
    else out.push({ text: w });
  };
  let at = 0;
  LINK_CANDIDATE.lastIndex = 0;
  for (let m = LINK_CANDIDATE.exec(s); m; m = LINK_CANDIDATE.exec(s)) {
    const start = m.index + m[1].length;
    const raw = linkTrim(m[2]);
    let u = null;
    if (raw && raw.length <= LINK_MAX) {
      try { u = new URL(raw); } catch { u = null; }
    }
    if (!u || !/^https?:$/.test(u.protocol) || u.username || u.password || !u.hostname) {
      LINK_CANDIDATE.lastIndex = start + 1;
      continue;
    }
    words(s.slice(at, start));
    out.push({ text: raw, href: u.href, host: u.host.toLowerCase() });
    at = start + raw.length;
    LINK_CANDIDATE.lastIndex = at;
  }
  words(s.slice(at));
  return out;
}

/** A message's words as a paragraph, its addresses as links opened in a new tab (text nodes and textContent only). */
export function linkedBody(text, cls = 'console-msg-body') {
  const p = el('p', { class: cls });
  for (const seg of messageLinks(text)) {
    p.append(seg.href
      ? el('a', { href: seg.href, target: '_blank', rel: 'noopener noreferrer nofollow ugc', class: 'console-msg-link', title: `Opens ${seg.host}`, text: seg.text })
      : document.createTextNode(seg.text));
  }
  return p;
}

/**
 * An edited message's earlier texts (Austin 2026-11-02), oldest first, folded under the message:
 * each with when it was written and when the next edit replaced it. Null when it was never edited.
 */
export function messageHistory(m, when) {
  const revs = Array.isArray(m?.revisions) ? m.revisions : [];
  if (!revs.length) return null;
  const n = revs.length;
  return el('details', { class: 'console-msg-history' },
    el('summary', { text: `Edited ${n === 1 ? 'once' : `${n} times`}: earlier ${n === 1 ? 'version' : 'versions'}` }),
    el('ol', {}, ...revs.map((r, i) => el('li', {},
      el('p', { class: 'console-msg-who' }, el('time', { datetime: r.at, text: `Version ${i + 1} · written ${when(r.at)}, replaced ${when(r.replaced)}` })),
      linkedBody(r.body)))));
}

/**
 * The chat's reactions as the page carries them (main[data-reactions]: src/AdminConsolePage.php from
 * CommunityText::reactions(), data/reactions.json, the game's js/chat-reactions.js REACTIONS):
 * [{ key, glyph, label, art }] in order; [] for anything unreadable.
 */
export function reactionSet(json) {
  let raw = [];
  try { raw = JSON.parse(String(json || '[]')); } catch { return []; }
  if (!Array.isArray(raw)) return [];
  return raw.filter((r) => r && typeof r.key === 'string' && /^[a-z]{1,12}$/.test(r.key)).map((r) => ({ key: r.key, glyph: String(r.glyph || ''), label: String(r.label || r.key), art: String(r.art || '') }));
}

/**
 * The reaction picker's next button for a key, in its grid of `cols` a row (community.css .cpicker),
 * as the game's js/chat-reactions.js pickerMove and community.js gridStep: Left and Right step through
 * the set (on to the next row, wrapping), Up and Down move a row in the same column (wrapping to its
 * other end), Home and End go to the first and last; -1 for another key.
 */
export function pickerStep(at, key, n, cols) {
  const i = Math.max(0, Math.min(n - 1, at));
  const c = Math.max(1, Math.min(n, cols));
  if (key === 'ArrowRight') return (i + 1) % n;
  if (key === 'ArrowLeft') return (i - 1 + n) % n;
  if (key === 'ArrowDown') return i + c < n ? i + c : i % c;
  if (key === 'ArrowUp') return i - c >= 0 ? i - c : (i % c) + c * Math.floor((n - 1 - (i % c)) / c);
  if (key === 'Home') return 0;
  if (key === 'End') return n - 1;
  return -1;
}

/** How many names a reaction's tip lists before "and N others" (the chat's NAMES_SHOWN). */
export const REACTION_NAMES = 8;

/**
 * Who reacted, in the chat's words (js/chat-reactions.js chipTip): "Thumbs up: You and Ada", you
 * first, then the rest in the order they reacted; "Thumbs up" alone with nobody.
 */
export function reactionTip(def, by, max = REACTION_NAMES) {
  const list = Array.isArray(by) ? by : [];
  const names = [];
  if (list.some((b) => b?.you)) names.push('You');
  for (const b of list) if (!b?.you) names.push(String(b?.name || 'Someone'));
  const label = def?.label || '';
  if (!names.length) return label;
  let who;
  if (names.length > max) who = `${names.slice(0, max - 1).join(', ')} and ${names.length - (max - 1)} others`;
  else if (names.length === 1) who = names[0];
  else who = `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
  return `${label}: ${who}`;
}

/** A message's byline time: when it was written, and edited when the player changed it (ticket 49). */
export function messageWhen(m, when) {
  const at = when(m?.at);
  return m?.edited ? `${at} · edited` : at;
}

/** What the game knew, in the order and words the old Bug report posts used (src/BugReports.php CONTEXT). */
/** The words under a report's first picture: the game's own capture, or a picture the player added on the website. */
export const PICTURE_HINT = Object.freeze({
  game: 'The game when they reported it. Click it to see it full size.',
  web: 'The picture they added on the website. Click it to see it full size.',
  snap: 'The snap they reported, as it was when they reported it. Click it to see it full size.',
  gameAlt: 'The game when the player reported it',
  webAlt: 'The picture the player added',
  snapAlt: 'The snap the player reported',
});
export const CONTEXT_LABELS = Object.freeze([['from', 'Sent from'], ['streetName', 'Street'], ['street', 'Street id'], ['x', 'x'], ['y', 'y'], ['build', 'Build'], ['page', 'Page'], ['agent', 'Browser'], ['screen', 'Screen'], ['gpu', 'Graphics'], ['panels', 'Open windows'], ['adblock', 'Ad blocker'], ['marks', 'Extension marks'], ['extensions', 'Extensions (player)']]);

/** A report's context as [label, value] rows, errors last, empty ones left out. */
export function contextRows(ctx) {
  const c = ctx && typeof ctx === 'object' ? ctx : {};
  const rows = CONTEXT_LABELS.filter(([k]) => typeof c[k] === 'string' && c[k] !== '').map(([k, label]) => [label, c[k]]);
  (Array.isArray(c.errors) ? c.errors : []).forEach((e, i) => { if (typeof e === 'string' && e) rows.push([`Error ${i + 1}`, e]); });
  return rows;
}

/**
 * #1000 follow-up (2026-12-06): the one line a message's own context shows closed (src/TicketStore.php keeps one
 * per message): the graphics line (renderer, limits, restores), the screen and the build; "Website" and the browser
 * for one written there. '' when it carries none of them.
 */
export function messageDeviceLine(ctx) {
  const c = ctx && typeof ctx === 'object' ? ctx : {};
  const s = (k) => (typeof c[k] === 'string' ? c[k].trim() : '');
  if (s('from') === 'website') return ['Website', s('agent')].filter(Boolean).join(' · ');
  return [s('gpu'), s('screen'), s('build')].filter(Boolean).join(' · ') || s('agent');
}

/**
 * G872: a player's report of another player (src/PlayerReports.php): the line over the public chat
 * the reporter could see (street, channel and party lines; never IMs), or why none came.
 */
export function playerReportNote(rep) {
  const r = rep && typeof rep === 'object' ? rep : {};
  const name = r.reported?.name || 'the player';
  const mins = Number(r.windowMinutes) || 30;
  const n = Array.isArray(r.lines) ? r.lines.length : 0;
  const cat = r.categoryLabel && r.category && r.category !== 'general' ? `Reason: ${r.categoryLabel}. ` : '';
  // A report of a Snap (src/SnapModeration.php): no chat goes with it; the Snap's picture is the report's.
  if (r.linesStatus === 'snap') return `A report of one of ${name}'s snaps. No chat goes with it; the snap's picture is the report's picture.`;
  if (r.linesStatus === 'im') {
    if (n === 0) return `${cat}Reported from IM conversation with ${name}; no stored IM messages were found.`;
    return `${cat}${n === 1 ? '1 IM message' : `${n} IM messages`} from the reported conversation with ${name} (including any edit history). ${name}'s lines are marked.`;
  }
  if (r.linesStatus === 'group') {
    if (n === 0) return `${cat}Reported from group chat; no recent group chat lines were found.`;
    return `${cat}${n === 1 ? '1 group chat line' : `${n} group chat lines`} from the reported group chat (including any edit history). ${name}'s lines are marked.`;
  }
  if (r.linesStatus === 'off') return `${cat}The realtime server keeps no chat log, so no chat came with it.`;
  if (r.linesStatus === 'down') return `${cat}The realtime server did not answer, so no chat came with it.`;
  if (n === 0) return `${cat}No public chat the reporter could see in the ${mins} minutes before.`;
  return `${cat}${n === 1 ? '1 public chat line' : `${n} public chat lines`} the reporter could see in the ${mins} minutes before (street, channel and party chat; never IMs). ${name}'s lines are marked.`;
}

export const COPY = Object.freeze({
  serverUp: (n) => (n === 1 ? 'Realtime server up · 1 online' : `Realtime server up · ${n} online`),
  serverDown: 'Realtime server not answering',
  failed: 'That did not work. Try again in a moment.',
  signedOut: 'You are signed out. Reload to sign in again.',
  betweenStreets: 'Between streets',
  noStreet: 'Not saved yet',
  self: 'You',
  broadcastCount: (n) => (n === 0 ? 'Nobody is online to see it.' : n === 1 ? '1 player online will see it.' : `${n} players online will see it.`),
  broadcastConfirm: (n) => (n === 1 ? 'Send to 1 player?' : `Send to ${n} players?`),
  rookEndConfirm: (label) => `End the Rook attack on ${label}?`,
  rookEndNote: 'The Rook flies off as when it leaves after its third wing beat. Everyone there sees it go. Nobody gets iMG or a badge for it, and what it rooked stays rooked until revived.',
  // #891: a note on the ground (its place says "(on the ground)") is removed from there.
  boardRemoveConfirm: (label, ground = false) => (ground ? `Remove this note from ${label}?` : `Remove this note from the board in ${label}?`),
  groundRemoveNote: 'It comes off the ground for everyone there. Nobody gets the note back, and the player who dropped it is not told.',
  boardRemoveNote: 'It comes off the board for everyone there. Nobody gets the note back, and the player who pinned it is not told.',
  slipTakeOffConfirm: (seller) => `Take ${seller}'s slip off the box?`,
  slipTakeOffNote: 'Only the words go. What the box sells and its price stay, and the reports of this slip are closed. The seller is not told, and can write another.',
  auctionTakeDownConfirm: (seller) => `Take down ${seller}'s listing?`,
  auctionTakeDownNote: (seller, item = '') => `The listing ends now and nobody can buy it. ${item ? `The item goes back to ${seller} by mail without the slip` : `The note goes back to ${seller} by mail with its words and writer`}, as a cancelled auction does, and its reports are closed. ${seller}'s letter says it was taken down after a report, never who reported it.`,
  communityNone: { reported: 'No post has been reported.', recent: 'Nobody has posted on the boards yet.', removed: 'No post has been removed.' },
  communityRemoveConfirm: (first) => (first ? 'Remove this thread from its board?' : 'Remove this post?'),
  communityRemoveNote: (first) => (first ? 'Its first post is removed and the whole thread leaves its board for everyone. Restore brings it back.' : 'Its words are hidden for everyone; the thread says a moderator removed it. Restore brings it back.'),
  communityStopTitle: (name) => `Stop ${name} posting on the boards`,
  communityStopNote: 'They can still read the boards and play. A suspended account can\'t post either.',
  adminReport: 'An administrator\'s report: it can be scored, and never counts on the testers boards.',
  boardNone: { pinned: 'No notes are pinned on the boards.', reported: 'No note on a board has been reported.', all: 'No player has pinned a note yet.' },
  snapNone: { reported: 'No snap has been reported.', public: 'No public snaps.', hidden: 'No snap is hidden.' },
  snapHideConfirm: (name) => `Hide this snap of ${name}'s?`,
  snapHideNote: (name) => `It comes off ${name}'s profile, every Snap Frame and other players' Cameras at once. ${name} still sees it, marked hidden by moderators. You can show it again later.`,
  snapShowConfirm: (name) => `Show this snap of ${name}'s again?`,
  snapShowNote: 'It shows again wherever public snaps show, if its owner keeps it public.',
});

/** A board note's status in words (src/LedgerBoard.php). */
export const BOARD_STATUS = Object.freeze({ pinned: 'On the board', taken: 'Taken', removed: 'Removed' });

/** Who wrote a board note, and who pinned it (or, #891, dropped it on the ground) when that is someone else. */
export function boardWho(n) {
  if (n?.remake) return 'The remake\'s own notice';
  if (n?.ground && !n?.author) return n?.poster ? `Nobody (blank), dropped by ${n.poster.name}` : 'Nobody (blank)';
  const by = n?.author?.name || n?.poster?.name || 'Someone';
  return n?.poster && n?.author && n.poster.id !== n.author.id ? `${by}, ${n?.ground ? 'dropped' : 'pinned'} by ${n.poster.name}` : by;
}

/** A board note's status in words; a note on the ground (#891) lies there rather than hangs. */
export function boardStatus(n) {
  if (n?.ground && n?.status === 'pinned') return 'On the ground';
  if (n?.ground && n?.status === 'taken') return 'Picked up';
  return BOARD_STATUS[n?.status] || n?.status || '';
}

/**
 * calls1203 (Austin 2026-12-02, card takedown): a reported Auction House listing (the thread's
 * auctionReport, src/AdminAuctions.php) as it stands, in words.
 */
export function auctionReportStatus(a) {
  if (!a) return '';
  if (a.status === 'removed') {
    const at = a.removed?.at ? ` on ${new Date(a.removed.at).toLocaleString()}` : '';
    return `Taken down by ${a.removed?.by?.name || 'an administrator'}${at}. The ${a.item ? 'item' : 'note'} went back to ${a.seller?.name || 'its seller'} by mail.`;
  }
  return ({ active: 'Still listed', sold: 'Sold', cancelled: 'Cancelled by its seller', expired: 'Ended without a buyer' })[a.status] || a.status || '';
}

/** What a reported listing says: a note's title and words, or what is sold, and its seller's slip (I718) under either. */
export function auctionReportWords(a) {
  const words = a?.item ? a.item : `${a?.title || '(no title)'}\n\n${a?.body || '(blank)'}`;
  return a?.slip ? `${words}\n\nThe seller's slip: ${a.slip}` : words;
}

/** Whether Take down is offered: only on a listing still up. */
export function auctionTakeDownable(a) {
  return a?.status === 'active';
}

/**
 * The Reports header's number: every ticket for the filter (the route's total),
 * or the rows loaded from a site that gives none; '' when there are none.
 */
export function reportsCount({ total = null, list = [] } = {}) {
  const n = Number.isFinite(total) ? total : list.length;
  return n > 0 ? String(n) : '';
}

/** The longest search the Reports box sends (src/TicketStore.php SEARCH_MAX). */
export const REPORT_Q_MAX = 100;
/** How long the Reports box waits after the last key before it searches. */
export const REPORT_SEARCH_MS = 300;

/** A search as admin/tickets takes it (TicketStore::searchQuery): one line, spaces run together, trimmed, at most REPORT_Q_MAX. */
export function reportQuery(q) {
  return String(q ?? '').replace(/[\u0000-\u001f\u007f]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, REPORT_Q_MAX);
}

/** admin/tickets's query: the status, the credit filter ('none' not scored, 'scored'), the search when there is one, the offset past the first page. */
export function ticketsParams({ status = 'all', q = '', offset = 0, credit = '' } = {}) {
  const parts = [`status=${encodeURIComponent(status || 'all')}`];
  const query = reportQuery(q);
  if (query) parts.push(`q=${encodeURIComponent(query)}`);
  if (credit === 'none' || credit === 'scored') parts.push(`credit=${credit}`);
  if (offset > 0) parts.push(`offset=${Math.floor(offset)}`);
  return parts.join('&');
}

/** The Reports tab's address with its search: #reports, or #reports?q=<words>. */
export function reportsHash(q) {
  const query = reportQuery(q);
  return query ? `#reports?q=${encodeURIComponent(query)}` : '#reports';
}

/** The search in a Reports address: '' for #reports, the words for #reports?q=<words>, null for any other address. */
export function reportsHashQuery(hash) {
  const m = /^#reports(?:\?q=(.*))?$/.exec(String(hash || ''));
  if (!m) return null;
  try { return reportQuery(decodeURIComponent((m[1] || '').replace(/\+/g, ' '))); } catch { return ''; }
}

/**
 * The tabs with an address of their own (Austin 2026-11-25: "/console/#boards is changed to /console/boards"), each
 * tab's word in it (src/AdminConsolePage.php TABS, which serves them). Players is /console/ itself; Builder is
 * /console/drafts/, since the level builder's page owns /console/builder/.
 */
export const TAB_PATHS = Object.freeze({ reports: 'reports', stuck: 'stuck', chat: 'chat', credits: 'credits', boards: 'boards', community: 'community', moderation: 'moderation', server: 'server', analytics: 'analytics', races: 'races', giants: 'giants', ledger: 'ledger', contribute: 'contribute', builder: 'drafts' });

/**
 * PURE: a route's address: /console/, /console/<tab>/, /console/reports/<id>/ (one report), /console/chat/<player>/
 * (one player's chat), /console/reports/?q=<words> (a search). Anything unknown is /console/.
 */
export function consolePath({ tab = 'players', id = 0, q = '' } = {}) {
  const word = TAB_PATHS[tab];
  if (!word) return '/console/';
  const n = Math.floor(Number(id)) || 0;
  const path = `/console/${word}/`;
  if (n > 0 && (tab === 'reports' || tab === 'chat')) return `${path}${n}/`;
  const query = tab === 'reports' ? reportQuery(q) : '';
  return query ? `${path}?q=${encodeURIComponent(query)}` : path;
}

/** PURE: what an old #hash link opened ({ tab, id, q }), or null: #boards, #builder, #report=<id>, #reports?q=, #chat=<id>. */
export function legacyRoute(hash) {
  const h = String(hash || '');
  let m;
  if ((m = /^#report=(\d{1,12})$/.exec(h))) return { tab: 'reports', id: Number(m[1]), q: '' };
  if ((m = /^#chat=(\d{1,12})$/.exec(h))) return { tab: 'chat', id: Number(m[1]), q: '' };
  const search = reportsHashQuery(h);
  if (search !== null) return { tab: 'reports', id: 0, q: search };
  const word = h.slice(1);
  return Object.hasOwn(TAB_PATHS, word) ? { tab: word, id: 0, q: '' } : null;
}

/** PURE: what an address opens, { tab, id, q }: an old #hash link first, else the path and its ?q=. */
export function consoleRoute(pathname = '/console/', search = '', hash = '') {
  const legacy = legacyRoute(hash);
  if (legacy) return legacy;
  const none = { tab: 'players', id: 0, q: '' };
  const m = /^\/console\/(?:([a-z]+)\/(?:(\d{1,12})\/)?)?$/.exec(String(pathname || ''));
  if (!m || !m[1]) return none;
  const tab = Object.keys(TAB_PATHS).find((k) => TAB_PATHS[k] === m[1]);
  if (!tab) return none;
  const id = m[2] && (tab === 'reports' || tab === 'chat') ? Number(m[2]) : 0;
  if (m[2] && !id) return none;
  let q = '';
  if (tab === 'reports' && !id) {
    const raw = /(?:^\?|&)q=([^&]*)/.exec(String(search || ''))?.[1] || '';
    try { q = reportQuery(decodeURIComponent(raw.replace(/\+/g, ' '))); } catch { q = ''; }
  }
  return { tab, id, q };
}

/** Text cut where the search is in it, letter case aside: [[text, hit]], for <mark>; [[text, false]] with no search. */
export function highlightParts(text, q) {
  const s = String(text ?? '');
  const query = reportQuery(q);
  if (!query || !s) return [[s, false]];
  const re = new RegExp(`(${query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'giu');
  return s.split(re).map((part, i) => [part, i % 2 === 1]).filter(([part]) => part !== '');
}

/** The message words a search row shows under it: the site's match, unless the subject already shows the hit. */
export function matchLine(t, q) {
  if (!t?.match || !reportQuery(q)) return '';
  return highlightParts(t.subject || '', q).some(([, hit]) => hit) ? '' : String(t.match);
}

/** The line under the Reports search: how many reports match, and the status filter on top. '' with no search. */
export function searchStatus({ q = '', total = null, shown = 0, status = 'all' } = {}) {
  const query = reportQuery(q);
  if (!query) return '';
  const n = Number.isFinite(total) ? total : shown;
  const words = n === 0 ? `No report matches “${query}”.` : n === 1 ? `1 report matches “${query}”.` : `${n} reports match “${query}”.`;
  return TICKET_STATUS[status] ? `${words} ${TICKET_STATUS[status]} only.` : words;
}

/**
 * PURE: what the reply box says about the draft in it (src/TicketDrafts.php; Austin 2026-12-27): { title, note, send }.
 * It goes out with its release as it stands, unless it is held back; Send now sends it at once.
 */
export function draftWordsFor(d, { id = 0 } = {}) {
  if (!d) return { title: 'Reply', note: '', send: '' };
  const also = (d.closes || []).filter((n) => n !== id);
  const closes = [...(d.closes || []).includes(id) ? ['closes this report'] : [], ...also.length ? [`${(d.closes || []).includes(id) ? '' : 'closes '}${also.map((n) => `#${n}`).join(', ')}`] : []];
  return {
    title: d.hold ? 'Draft, held back' : d.release ? `Goes out with ${d.release}` : 'Goes out with the next release',
    note: [d.wroteSince ? 'They have written since this was drafted, so the release will leave it out until you change it.' : '', d.hold ? 'The release leaves it out.' : '', closes.length ? `Sending it ${closes.join(' and ')}.` : ''].filter(Boolean).join(' '),
    send: d.email === false ? 'Send now, no email' : 'Send now',
  };
}

/** PURE: a report's draft chip in the list: { text, kind } or null. */
export function draftChip(t) {
  if (t?.draft) return t.draft.wroteSince ? { text: 'Draft: they wrote since', kind: 'since' } : t.draft.hold ? { text: 'Held back', kind: 'hold' } : { text: 'Ready to send', kind: 'ready' };
  return t?.coveredBy ? { text: `Answered by #${t.coveredBy}`, kind: 'covered' } : null;
}

/** How long after a keystroke a draft is saved. */
export const DRAFT_SAVE_MS = 700;

/**
 * What a report's menu offers, in the list and on the open report (Austin 2026-11-24):
 * [{ id, label, enabled, reason }]. open: it is the report shown (no Open). Working on it and Close
 * as the open report's own buttons offer them; Mark read only while it is unread (the site has no way
 * to mark one unread). Nothing here emails: Reply opens the reply box, with its Don't email.
 */
export function reportMenuFor(t, { open = false } = {}) {
  const status = t?.status;
  const items = [];
  if (!open) items.push({ id: 'open', label: 'Open' });
  items.push({ id: 'reply', label: 'Reply…' });
  if (status === 'working') items.push({ id: 'unworking', label: 'Not working on it' });
  else items.push({ id: 'working', label: 'Mark working on it', enabled: status !== 'closed', reason: status === 'closed' ? 'Reopen it first.' : '' });
  items.push(status === 'closed' ? { id: 'reopen', label: 'Reopen' } : { id: 'close', label: 'Close' });
  items.push({ id: 'credit', label: 'Score credit…' });
  items.push({ id: 'player', label: `${t?.player?.name || 'The player'}: player menu…` });
  items.push({ id: 'copy', label: 'Copy link' });
  if (t?.unread) items.push({ id: 'read', label: 'Mark read' });
  return items.map((i) => ({ enabled: true, reason: '', ...i }));
}

/**
 * PURE: Previous (by -1) or Next (by 1) from the open report in the list as shown (ids in order, the filter and
 * search applied): { id } to open, { load: true } when Next is past the last row and an older page waits (Show
 * older's), null when there is nowhere to go or the open report is not in the list.
 */
export function reportStep(ids, open, by, more = false) {
  const at = ids.indexOf(open);
  if (at < 0) return null;
  const to = at + by;
  if (to < 0) return null;
  if (to >= ids.length) return more && by > 0 ? { load: true } : null;
  return { id: ids[to] };
}

/** PURE: where the open report is in the list ("3 of 20", of every report the filter and search match), '' when not in it. */
export function reportPosition(ids, open, total = null) {
  const at = ids.indexOf(open);
  return at < 0 ? '' : `${at + 1} of ${Number.isFinite(total) ? total : ids.length}`;
}

/** A report's link in the console (/console/reports/<id>/). */
export function reportLink(id, origin = '') {
  return `${origin}${consolePath({ tab: 'reports', id: Number(id) || 0 })}`;
}

/** The Give pop-up's words for a class no player can get in the game (data/item-sources.json ok 0). */
export const ADMIN_ONLY = 'Admin only (not in the game yet)';

/** The kinds of source in words (tools/build-item-sources.mjs KINDS), when the catalog sends none. */
export const ITEM_SOURCES = Object.freeze({ sold: 'Sold by a vendor', made: 'Made', harvest: 'Harvested', other: 'Found or given', multiplayer: 'Between players' });

/** Price bands for the Browse view: base price (GSJS base_cost), never rarity (Glitch had no rarity scale). */
export const PRICE_BANDS = Object.freeze([['', 'Any price'], ['0-9', 'Price under 10'], ['10-99', 'Price 10 to 99'], ['100-999', 'Price 100 to 999'], ['1000-', 'Price 1,000 or more'], ['none', 'No price']]);

/** A base price's band (PRICE_BANDS). */
export function priceBand(price) {
  const n = Number(price) || 0;
  if (n <= 0) return 'none';
  if (n < 10) return '0-9';
  if (n < 100) return '10-99';
  if (n < 1000) return '100-999';
  return '1000-';
}

/** Whether a give class has no source in the game today (only an administrator can hand it out). */
export function adminOnly(it) {
  return it?.ok === false;
}

/** Where a class comes from, in words: its kinds of source, or ADMIN_ONLY and why; '' when the site does not know. */
export function itemWhere(it, kinds = ITEM_SOURCES) {
  if (typeof it?.ok !== 'boolean') return '';
  if (!it.ok) return it.why ? `${ADMIN_ONLY}. ${it.why}.` : ADMIN_ONLY;
  return (Array.isArray(it.src) ? it.src : []).map((k) => kinds[k] || ITEM_SOURCES[k] || k).join(', ');
}

/**
 * The give catalog by category for the Browse view: [{ cat, items, total, adminOnly }], categories by
 * name (Other last), items by name. show 'admin': only the classes no player can get; band: one PRICE_BANDS band.
 */
export function itemGroups(items, { show = 'all', band = '' } = {}) {
  const groups = new Map();
  for (const it of Array.isArray(items) ? items : []) {
    if (show === 'admin' && !adminOnly(it)) continue;
    if (band && priceBand(it.price) !== band) continue;
    const cat = it.cat || 'Other';
    if (!groups.has(cat)) groups.set(cat, []);
    groups.get(cat).push(it);
  }
  return [...groups.entries()]
    .map(([cat, list]) => ({ cat, items: list.sort((a, b) => a.name.localeCompare(b.name) || a.c.localeCompare(b.c)), total: list.length, adminOnly: list.filter(adminOnly).length }))
    .sort((a, b) => Number(a.cat === 'Other') - Number(b.cat === 'Other') || a.cat.localeCompare(b.cat));
}

/** A category's line: "202 items, 2 admin only". */
export function groupWords(g) {
  const n = g?.total ?? 0;
  const items = n === 1 ? '1 item' : `${n} items`;
  return g?.adminOnly ? `${items}, ${g.adminOnly} admin only` : items;
}

/** The line over the Browse view: how many classes it shows. */
export function browseWords(groups, show = 'all') {
  const n = groups.reduce((sum, g) => sum + g.total, 0);
  const cats = groups.length === 1 ? '1 category' : `${groups.length} categories`;
  if (show === 'admin') return n === 0 ? 'Every item here can be got in the game.' : `${n === 1 ? '1 item' : `${n} items`} no player can get in the game yet, in ${cats}. Only an administrator can give ${n === 1 ? 'it' : 'them'}.`;
  return n === 0 ? 'No items at that price.' : `${n === 1 ? '1 item' : `${n} items`} in ${cats}.`;
}

/** "Reported by 2", or ''. */
export function boardReports(n) {
  const k = Math.max(0, Number(n?.reports) || 0);
  return k === 0 ? '' : k === 1 ? 'Reported once' : `Reported by ${k}`;
}

/** Whether Remove is offered: only while it is on its board. */
export function boardRemovable(n) {
  return n?.status === 'pinned';
}

/** A Snap's state in words (src/SnapModeration.php rows; gone: its owner deleted it). */
export function snapStatus(s) {
  if (s?.gone) return 'Deleted by its owner';
  if (s?.hidden) return 'Hidden by moderators';
  return s?.public ? 'Public' : 'Private';
}

/** The Hide button's verb for a Snap: hide one still shown, show again one hidden; none once deleted. */
export function snapAction(s) {
  if (!s || s.gone) return null;
  return s.hidden ? { hidden: false, label: 'Show again' } : { hidden: true, label: 'Hide' };
}

/** A Community post's status in words (src/Community.php). */
export const COMMUNITY_STATUS = Object.freeze({ shown: 'Showing', deleted: 'Deleted by its writer', removed: 'Removed' });

/** The lengths a stop from posting can be (src/AdminCommunity.php STOP_DAYS), in words. */
export const COMMUNITY_STOP_DAYS = Object.freeze([[1, '1 day'], [3, '3 days'], [7, '7 days'], [30, '30 days'], [0, 'Until lifted']]);

/** "until Nov 9" or "until lifted" for a stop's end (unix seconds; 0 until lifted). */
export function stopUntil(until) {
  return until ? `until ${new Date(until * 1000).toLocaleDateString([], { month: 'short', day: 'numeric' })}` : 'until lifted';
}

/** A Rook attack's phase in words (groddle-afternoon-server rook.go phases). */
export const ROOK_PHASE = Object.freeze({
  herald: 'Coming: the herald is warning the street',
  build_up: 'Over the street',
  angry: 'Angry',
  stunned: 'Stunned',
  dead: 'Defeated, leaving',
  departed: 'Flying off',
});

/** One attack's Rook column: phase, health, stun when it has some, wing beats. */
export function rookWords(a) {
  const phase = a?.phase === 'angry' && a?.angry === 'angry3' ? 'Angry: about to strike' : ROOK_PHASE[a?.phase] || String(a?.phase || '');
  const parts = [phase, `health ${a?.health ?? 0} / ${a?.maxHealth ?? 0}`];
  if ((a?.stun ?? 0) > 0) parts.push(`stun ${a.stun} / ${a.maxStun ?? 0}`);
  const n = a?.wingBeats ?? 0;
  parts.push(n === 1 ? '1 wing beat of 3' : `${n} wing beats of 3`);
  return parts.join(' · ');
}

/** Whether End attack is offered: not while it is already leaving. */
export function rookEndable(a) {
  return Boolean(a) && a.phase !== 'dead' && a.phase !== 'departed';
}

/** "Ada, Bo and Cy", or "Nobody". */
export function rookPlayers(a) {
  const names = (Array.isArray(a?.players) ? a.players : []).map((p) => p.name);
  if (!names.length) return 'Nobody';
  return names.length === 1 ? names[0] : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

/** "45 s", "12 min", "3 h 05 min", "2 d 4 h". */
export function onlineFor(seconds) {
  const s = Math.max(0, Math.floor(Number(seconds) || 0));
  if (s < 60) return `${s} s`;
  const m = Math.floor(s / 60);
  if (m < 60) return `${m} min`;
  const h = Math.floor(m / 60);
  if (h < 24) return `${h} h ${String(m % 60).padStart(2, '0')} min`;
  return `${Math.floor(h / 24)} d ${h % 24} h`;
}

/**
 * Whether a click on a player row opens its menu: the primary button, one
 * click (a double click is selecting a word), not on a link or a control in
 * the row (they do their own thing; the menu button opens it by itself), and
 * not the click that ends selecting text.
 */
export function rowClickOpens({ button = 0, detail = 1, inControl = false, selected = '' } = {}) {
  return button === 0 && detail <= 1 && !inControl && String(selected).trim() === '';
}

/** What the menu offers a player: [{ id, label, enabled, reason }]. */
export function menuFor(player, { me = 0, online = false } = {}) {
  const self = player.id === me;
  const items = [
    { id: 'message', label: 'Send a message…', enabled: true },
    { id: 'chatlog', label: 'Chat history', enabled: true },
    { id: 'teleport', label: 'Teleport…', enabled: !self, reason: self ? 'Use /tp in your own game.' : '' },
    { id: 'give', label: 'Give…', enabled: true },
    { id: 'refill', label: 'Refill mood and energy', enabled: online, reason: online ? '' : 'Only for a connected game.' },
    { id: 'boot', label: 'Sign out…', enabled: online && !self, reason: self ? 'Not yourself.' : online ? '' : 'Not online.' },
  ];
  // The Interrogation room (G352, Austin 2026-11-08: a moderators' room opened from the console):
  // only an administrator's row offers it, yourself included, and only while their game is connected.
  if (player.admin) items.push({ id: 'interrogation', label: 'Go to the Interrogation room', enabled: online, reason: online ? '' : 'Only for a connected game.' });
  // The Staff plaque (the site's StaffPlaque): only an administrator's row (staffPlaque true or false; null for a player).
  if (typeof player.staffPlaque === 'boolean') items.push({ id: 'staff', label: staffPlaqueLabel(player, self), enabled: true });
  // The staff pet cat (the site's PetCat): only an administrator's row (petCat true or false; null for a player).
  if (typeof player.petCat === 'boolean') items.push({ id: 'petcat', label: petCatLabel(player, self), enabled: true });
  if (player.petCat === true) items.push({ id: 'petcatskin', label: petCatSkinLabel(player, self), enabled: true });
  if (player.banned) items.push({ id: 'unban', label: 'Unban', enabled: true });
  else items.push({ id: 'ban', label: 'Ban…', enabled: !self && !player.admin, reason: self ? 'Not yourself.' : player.admin ? 'Administrators cannot be banned.' : '' });
  return items.map((i) => ({ reason: '', ...i }));
}

/**
 * The Staff plaque's menu words (Austin 2026-12-04: an administrator's house says Staff on the plaque beside its
 * door, his choice; on until turned off): what pressing it does, for your own row or another administrator's.
 */
export function staffPlaqueLabel(player, self = false) {
  const whose = self ? 'my house' : `${player.name}'s house`;
  return player.staffPlaque ? `Take Staff off ${whose}` : `Show Staff on ${whose}`;
}

/**
 * The staff pet cat's menu words (Austin 2026-12-06: "I want a pet cat on my home street ... just as a staff
 * feature"): a Heli Kitty on an administrator's home street, one each, named in the game by its owner.
 */
export function petCatLabel(player, self = false) {
  const whose = self ? 'my' : `${player.name}'s`;
  return player.petCat ? `Take away ${whose} pet cat` : `Give ${self ? 'me' : player.name} a pet cat`;
}

export function petCatSkinLabel(player, self = false) {
  const whose = self ? 'my' : `${player.name}'s`;
  return player.petCatSkin === 'tigger'
    ? `Give ${whose} pet cat the classic coat`
    : `Give ${whose} pet cat the Tigger coat`;
}

/**
 * The account entries after menuFor's (Austin 2026-11-12, alternate characters): every character of the
 * player's login (admin/players/{id}, administrators only; players never see who shares a login) and Rename.
 */
export function accountMenuFor() {
  return [
    { id: 'characters', label: 'Characters on this login', enabled: true, reason: '' },
    { id: 'rename', label: 'Rename…', enabled: true, reason: '' },
  ];
}

/** One line of the Characters on this login list. */
export function characterLine(c) {
  const tags = [c.first ? 'first' : '', c.retired ? 'retired' : '', c.banned ? 'banned' : ''].filter(Boolean);
  return `${c.name}, level ${c.level ?? 1}${tags.length ? ` (${tags.join(', ')})` : ''}`;
}

/** Search over the street index: whole-word starts first, then anywhere; tsid exact too. */
export function findStreets(streets, query, limit = 12) {
  const q = String(query || '').toLowerCase().replace(/[’'"`]/g, '').replace(/\s+/g, ' ').trim();
  if (!q) return [];
  const norm = (s) => String(s || '').toLowerCase().replace(/[’'"`]/g, '');
  const scored = [];
  for (const s of streets) {
    const label = norm(s.label);
    let score = -1;
    if (s.tsid.toLowerCase() === q) score = 0;
    else if (label === q) score = 1;
    else if (label.startsWith(q)) score = 2;
    else if (` ${label}`.includes(` ${q}`)) score = 3;
    else if (label.includes(q) || norm(s.hub).startsWith(q)) score = 4;
    if (score >= 0) scored.push([score, s]);
  }
  scored.sort((a, b) => a[0] - b[0] || a[1].label.localeCompare(b[1].label) || a[1].tsid.localeCompare(b[1].tsid));
  return scored.slice(0, limit).map(([, s]) => s);
}

/** Search over the give catalog by name or class. */
export function findItems(items, query, limit = 12) {
  const q = String(query || '').toLowerCase().trim();
  if (!q) return [];
  const out = [];
  for (const it of items) {
    const n = it.name.toLowerCase();
    const score = it.c === q ? 0 : n === q ? 1 : n.startsWith(q) ? 2 : ` ${n}`.includes(` ${q}`) ? 3 : n.includes(q) || it.c.includes(q.replace(/\s+/g, '_')) ? 4 : -1;
    if (score >= 0) out.push([score, it]);
  }
  out.sort((a, b) => a[0] - b[0] || a[1].name.localeCompare(b[1].name));
  return out.slice(0, limit).map(([, it]) => it);
}

/** One activity line in words. */
export function logWords(line) {
  const who = line.player?.name || `#${line.player?.id}`;
  const d = line.detail || {};
  const how = { live: '', queued: ' (offline: waiting for their next connect)', offline: ' (they were not online)', saved: ' (offline: their next load)', stored: '', down: ' (realtime server down)', self: '' }[line.delivery] ?? ` (${line.delivery})`;
  switch (line.kind) {
    case 'message': return `messaged ${who}: “${d.text || ''}”${how}`;
    case 'teleport': return `moved ${who} to ${d.to?.label || d.to?.tsid || 'a street'}${how}`;
    case 'boot': return `signed ${who} out${d.reason ? `: ${d.reason}` : ''}${how}`;
    case 'ban': return `banned ${who}${d.reason ? `: ${d.reason}` : ''}${how}`;
    case 'unban': return `unbanned ${who}`;
    case 'rename': return `renamed ${d.from || who} to ${d.to || who}`;
    case 'staff': return d.show === false ? `took Staff off ${who}'s house` : `put Staff on ${who}'s house`;
    case 'hoodie': return d.wear === false ? `took off ${who}'s Patch Hoodie` : `put on ${who}'s Patch Hoodie`;
    case 'petcat':
      if (d.keep === false) return `took away ${who}'s pet cat`;
      if (d.skin === 'tigger') return `gave ${who}'s pet cat the Tigger coat`;
      if (d.skin === '') return `gave ${who}'s pet cat the classic coat`;
      return `gave ${who} a pet cat`;
    case 'give': return `gave ${who} ${d.text || 'something'}${how}`;
    case 'refill': return `refilled ${who}'s mood and energy${how}`;
    // An administrator who sent themselves went there (the room only takes administrators, so this is the usual line).
    case 'interrogate': return line.by?.id != null && line.by.id === line.player?.id ? `went to the Interrogation room${how}` : `took ${who} to the Interrogation room${how}`;
    case 'reply': return `replied to ${who}'s report “${d.subject || ''}”${{ mailed: ' (emailed)', note: ' (a note, not emailed)', unread: ' (not emailed: an earlier reply is still unread)', busy: ' (not emailed: hourly email limit)', failed: ' (the email did not send)' }[line.delivery] ?? ''}`;
    case 'close': return `closed ${who}'s report “${d.subject || ''}”`;
    case 'reopen': return `reopened ${who}'s report “${d.subject || ''}”`;
    case 'working': return d.on === false ? `stopped marking ${who}'s report “${d.subject || ''}” working on it` : `marked ${who}'s report “${d.subject || ''}” working on it`;
    case 'birthday': return `started ${d.name || 'a'}'s birthday party, ${d.minutes || 10} min (${d.captured ?? 0} went in)`;
    case 'birthday_end': return 'ended the birthday party';
    case 'broadcast': return `messaged everyone online (${d.count ?? 0}): “${d.text || ''}”${d.failed ? ` (${d.failed} did not get it)` : ''}`;
    case 'builder': {
      const title = d.title || d.draft || 'a draft';
      const by = d.key ? ` with key ${d.key}` : '';
      if (d.text === 'key made') return `made the builder key “${d.label || d.key}”`;
      if (d.text === 'key revoked') return `revoked the builder key “${d.label || d.key}”`;
      if (d.text === 'key deleted') return `deleted the builder key “${d.label || d.key}”`;
      if (d.text === 'archived') return `archived the draft “${title}”`;
      if (d.text === 'purged') return `deleted the archived draft “${title}” for good`;
      if (d.text === 'created') return `started the draft “${title}”`;
      if (String(d.text || '').startsWith('ready')) return `marked the draft “${title}” ready to publish${by}`;
      if (String(d.text || '').startsWith('new art ')) return `took in ${d.text.slice(8)} for “${title}”${by}`;
      const revs = d.from && d.from !== d.rev ? `revs ${d.from} to ${d.rev}` : `rev ${d.rev ?? '?'}`;
      return `edited the draft “${title}” (${revs}, ${d.ops ?? 0} ${d.ops === 1 ? 'change' : 'changes'})${by}`;
    }
    case 'rook_end': {
      const street = d.street?.label || d.street?.tsid || 'a street';
      if (line.delivery === 'none') return `tried to end a Rook attack on ${street}, but there was none`;
      if (line.delivery === 'ending') return `tried to end the Rook attack on ${street}, but it was already leaving`;
      if (line.delivery === 'down') return `tried to end the Rook attack on ${street}${how}`;
      return `ended the Rook attack on ${street}${typeof d.players === 'number' ? ` (${d.players === 1 ? '1 player' : `${d.players} players`} there)` : ''}`;
    }
    // The Night sky panel (console/sky.js, src/AdminSky.php): a meteor shower or a lone shooting star for everyone online.
    case 'meteor': return meteorLogWords(d, line.delivery);
    // The Fireworks card and /fireworks command (console/fireworks.js, src/AdminFireworks.php).
    case 'fireworks': return fireworksLogWords(d, line.delivery);
    // I928: the Speak as a Giant tab (console/giants.js, src/AdminGiantSays.php).
    case 'giant_says': return giantSaysLogWords(d, line.delivery);
    // G1375: the Glitchmas Tree card (console/glitchmas-tree.js, src/AdminGlitchmasTree.php).
    case 'xmas_tree': return xmasTreeLogWords(d, line.delivery);
    // Lane apttower: the Apartment towers card (console/apt-towers.js, src/AdminAptTowers.php).
    case 'apt_tower': return aptTowerLogWords(d, line.delivery);
    // Lane upkeep: the Daily cleanups card (console/upkeep.js, src/AdminUpkeep.php).
    case 'upkeep': return upkeepLogWords(d, line.delivery);
    // The Greeters panel (console/greeters.js, src/AdminGreeters.php).
    case 'greeter': return greeterLogWords(who, d, line.delivery);
    // I922: the chat helpers and what they do (src/ChatHelpers.php).
    case 'chat_helper': return d.on ? `made ${who} a chat helper` : `took ${who} off the chat helpers`;
    case 'chat_hide': return `hid a line of ${who}'s in ${d.where || 'a channel'} until the team has looked`;
    case 'chat_look': return d.op === 'show' ? `looked at a hidden line of ${who}'s and put it back` : `looked at a hidden line of ${who}'s and deleted it`;
    case 'chat_slow': return d.on ? `slowed ${d.where || 'a channel'} for an hour` : `ended slow mode in ${d.where || 'a channel'}`;
    // calls1203: a reported Auction House listing taken down (src/AdminAuctions.php).
    case 'auction_down': return `took down ${d.seller || who}'s Auction House listing of ${d.item ? `${d.item}${d.slip ? ` with the slip “${d.slip}”` : ''}` : d.title ? `the note “${d.title}”` : 'a note'}${d.by ? ` by ${d.by}` : ''}${typeof d.cost === 'number' ? ` (${d.cost} currants)` : ''}`;
    // I845: a reported slip taken off a shop box (src/BoxSlips.php).
    case 'slip_off': return `took ${d.seller || who}'s slip${d.slip ? ` “${d.slip}”` : ''} off their shop box${d.item ? ` of ${d.item}` : ''}`;
    case 'board_remove': {
      const street = d.street?.label || d.street?.tsid || 'a board';
      const title = d.title ? `“${d.title}”` : 'a note';
      return `removed ${title}${d.by ? ` by ${d.by}` : ''} from the board in ${street}${line.delivery === 'down' ? ' (realtime server down: players there see it until it is taken or the server restarts)' : ''}`;
    }
    // Snaps (src/SnapModeration.php): Hide and Show again.
    case 'snap_hide': return `hid ${d.by || who}'s snap${d.caption ? ` “${d.caption}”` : ''}${d.street?.label ? ` taken on ${d.street.label}` : ''}`;
    case 'snap_unhide': return `showed ${d.by || who}'s snap${d.caption ? ` “${d.caption}”` : ''} again`;
    // G568: 30 days after a deletion the words are cleared (ChatHistory::clearDeletedText, cleared true).
    case 'chat_delete': return `deleted ${who}'s ${d.reply ? 'thread reply' : 'line'} in ${d.where || 'a channel'}${d.cleared ? ' (its words were cleared after 30 days)' : `: “${d.text || ''}”`}${line.delivery === 'down' ? ' (realtime server not answering: the game may show it until the server restarts)' : ''}`;
    case 'comm_remove': return `removed ${who}'s ${d.first ? 'thread' : 'post in'} “${d.title || ''}” on the Community boards`;
    case 'comm_restore': return `restored ${who}'s ${d.first ? 'thread' : 'post in'} “${d.title || ''}” on the Community boards`;
    case 'comm_pin': return `pinned “${d.title || ''}” on the Community boards`;
    case 'comm_unpin': return `unpinned “${d.title || ''}” on the Community boards`;
    case 'comm_lock': return `locked “${d.title || ''}” on the Community boards`;
    case 'comm_unlock': return `unlocked “${d.title || ''}” on the Community boards`;
    case 'comm_stop': return `stopped ${who} posting on the Community boards ${d.days ? `for ${d.days === 1 ? '1 day' : `${d.days} days`}` : 'until lifted'}${d.reason ? `: ${d.reason}` : ''}`;
    case 'comm_unstop': return `let ${who} post on the Community boards again`;
    case 'credit': if (d.removed) return `took back a score on ${who}'s report “${d.subject || ''}”: ${creditWords({ points: d.points, kind: d.kind })}`;
      return `scored ${who}'s report “${d.subject || ''}”: ${creditWords({ points: d.points, kind: d.kind, by: d.by })}`;
    // #1551: the one-time Lab tested backfill (src/TesterLab.php LAB_TESTED_ROUTE).
    case 'lab_tested': return `marked ${d.marked ?? 0} scored ${d.marked === 1 ? 'report' : 'reports'} Lab tested (+${CREDIT_LAB_BONUS} each)`;
    case 'migrate': return `brought in ${d.made ?? 0} old bug ${d.made === 1 ? 'report' : 'reports'} as tickets`;
    // The Contribute tab (console/contribute.js, src/AdminContribute.php): the Contribute page's money ledger.
    case 'contribute': return contributeLogWords(d);
    default: return `${line.kind} ${who}${how}`;
  }
}

/** PURE: a Contribute tab change in the activity log (kind contribute; detail op and what it wrote, amounts in cents). */
export function contributeLogWords(d = {}) {
  const usd = (c) => {
    const n = Number(c) || 0;
    return `$${n % 100 ? (n / 100).toFixed(2) : n / 100}`;
  };
  const from = d.source || 'somewhere';
  switch (d.op) {
    case 'import': return `imported the Contribute ledger into the database (${d.costs ?? 0} costs, ${d.gifts ?? 0} gifts)`;
    case 'monthly': return `set GitHub Sponsors' monthly supporters to ${d.people ?? 0} (${usd(d.cents)} a month) on the Contribute page`;
    case 'gift_add': return `added a gift of ${usd(d.cents)} from ${from} on ${d.date || '?'} to the Contribute ledger`;
    case 'gift_edit': return `changed the Contribute ledger's gift of ${d.was?.date || '?'} to ${usd(d.cents)} from ${from} on ${d.date || '?'}`;
    case 'gift_delete': return `deleted the gift of ${usd(d.cents)} from ${from} on ${d.date || '?'} from the Contribute ledger`;
    case 'cost_add': return `added the cost ${d.name || '?'} to the Contribute ledger: ${usd(d.cents)} every ${d.every || 'month'} from ${d.from || '?'}`;
    case 'cost_price': return `set ${d.name || 'a cost'} to ${usd(d.cents)} from ${d.from || '?'} in the Contribute ledger`;
    case 'cost_end': return `ended ${d.name || 'a cost'} on ${d.on || '?'} in the Contribute ledger`;
    case 'stripe_keys': return `saved Stripe test keys (${Object.values(d.keys || {}).join(', ') || 'none'})`;
    case 'stripe_remove': return d.only === 'webhook' ? 'removed the Stripe webhook signing secret' : 'removed the Stripe keys';
    case 'stripe_settings': {
      const bits = [];
      if (typeof d.enabled === 'boolean') bits.push(`support ${d.enabled ? 'on' : 'off'}`);
      if (typeof d.ledgerGifts === 'boolean') bits.push(`payments as ledger gifts ${d.ledgerGifts ? 'on' : 'off'}`);
      return `changed the Stripe settings${bits.length ? ` (${bits.join(', ')})` : ''}`;
    }
    default: return 'changed the Contribute ledger';
  }
}

/** PURE: a Night sky press in the activity log (kind meteor; detail op, lead, kind, players; delivery live | busy | none | down). */
export function meteorLogWords(d = {}, delivery = 'live') {
  const what = d.op === 'star' ? 'a lone shooting star' : d.op === 'stop' ? 'the sky show' : d.lead ? 'a meteor shower in 2 minutes, with the hint' : 'a meteor shower';
  if (delivery === 'down') return `tried to start ${what} (realtime server not answering)`;
  if (delivery === 'busy') return `tried to start ${what}, but the sky was busy`;
  if (d.op === 'stop') return delivery === 'none' ? 'tried to stop the sky show, but nothing was on' : `stopped the sky show${typeof d.players === 'number' ? ` (${d.players === 1 ? '1 player' : `${d.players} players`} online)` : ''}`;
  return `started ${what}${typeof d.players === 'number' ? ` (${d.players === 1 ? '1 player' : `${d.players} players`} online)` : ''}`;
}

/** PURE: a Fireworks trigger in the activity log (kind fireworks; detail scope, street, players; delivery live | busy | down). */
export function fireworksLogWords(d = {}, delivery = 'live') {
  const where = d.scope === 'street' ? `on ${d.street?.label || d.street?.tsid || 'a street'}` : 'for everyone online';
  if (delivery === 'down') return `tried to fire fireworks ${where} (realtime server not answering)`;
  if (delivery === 'busy') return `tried to fire fireworks ${where}, but fireworks had just gone off`;
  const who = typeof d.players === 'number' ? ` (${d.players === 1 ? '1 player' : `${d.players} players`}${d.scope === 'street' ? ' there' : ' online'})` : '';
  return `fired fireworks ${where}${who}`;
}

/** PURE: words sent as a Giant in the activity log (kind giant_says; detail giant, text, players; delivery live | wait | none | down). */
export function giantSaysLogWords(d = {}, delivery = 'live') {
  const name = d.giant === 'ti' ? 'Tii' : d.giant ? d.giant[0].toUpperCase() + d.giant.slice(1) : 'a Giant';
  const said = `“${d.text || ''}”`;
  const why = { wait: 'a Giant had spoken a short while ago', none: 'nobody was online', down: 'realtime server not answering' }[delivery];
  if (why) return `tried to speak as ${name}, but ${why}: ${said}`;
  return `spoke as ${name} to ${d.players === 1 ? '1 player' : `${d.players ?? 0} players`} online: ${said}`;
}

/** PURE: a Glitchmas Tree card press in the activity log (kind xmas_tree; detail op scale | spawn | reset, scale, job; delivery live | started | held | closed | none | down). */
export function xmasTreeLogWords(d = {}, delivery = 'live') {
  const what = d.op === 'scale' ? `sized the Glitchmas Tree ${d.scale}x` : d.op === 'spawn' ? 'set the Glitchmas Tree out' : 'started the Glitchmas Tree again';
  if (delivery === 'live') return `${what}${d.job ? ` (${d.job})` : ''}`;
  const why = { started: 'someone had already put something in', held: 'it is held back on the server', closed: 'it is not Glitchmas', none: 'no tree stands', down: 'realtime server not answering' }[delivery] || delivery;
  return `tried: ${what.replace(/^(sized|set|started)/, (w) => ({ sized: 'size', set: 'set', started: 'start' })[w])} (${why})`;
}

/** PURE: an Apartment towers card press in the activity log (kind apt_tower; detail op start, tower, state, phase; delivery live | started | down). */
export function aptTowerLogWords(d = {}, delivery = 'live') {
  const name = { gregarious: 'Gregarious Towers', sabudana: 'Sabudana Drama Towers' }[d.tower] || 'an apartment tower';
  if (delivery === 'live') return `started restoring ${name}`;
  if (delivery === 'started') return `tried to start restoring ${name}, but it was already started`;
  return `tried to start restoring ${name} (realtime server not answering)`;
}

/** PURE: a Daily cleanups card press in the activity log (kind upkeep; detail op start|pause|resume, job, force, running, label; delivery live | blocked | unrest | bad | none | down). */
export function upkeepLogWords(d = {}, delivery = 'live') {
  if (d.op === 'pause') return delivery === 'live' ? 'paused automatic daily cleanups' : 'tried to pause daily cleanups (realtime server not answering)';
  if (d.op === 'resume') return delivery === 'live' ? 'resumed automatic daily cleanups' : 'tried to resume daily cleanups (realtime server not answering)';
  const who = d.label ? `Clean Up ${d.label}` : d.job || d.running || 'a daily cleanup';
  const verb = d.force ? 'force-started' : 'started';
  if (delivery === 'live') return `${verb} ${who}`;
  const why = { blocked: 'another featured project is unfinished', unrest: 'the tower is not restored yet', bad: 'unknown cleanup', none: 'projects are disabled', down: 'realtime server not answering' }[delivery] || delivery;
  return `tried to ${d.force ? 'force-start' : 'start'} ${who} (${why})`;
}

/** PURE: a Greeters panel press in the activity log (kind greeter; detail op graduate | revoke | clear; delivery live | offline | down). */
export function greeterLogWords(who, d = {}, delivery = 'live') {
  const what = d.op === 'graduate' ? `graduated ${who} as a full greeter` : d.op === 'revoke' ? `took ${who}'s Greeter Badge away for 30 days` : `cleared ${who}'s greeter bar`;
  return `${what}${delivery === 'down' ? ' (realtime server not answering: it catches up when their game next asks)' : ''}`;
}

/** The chat log's kinds in words (the server's local, channel, party). */
export const CHAT_KIND = Object.freeze({ local: 'Street', channel: 'Channel', party: 'Party' });

/** Milliseconds at the start of a local day "YYYY-MM-DD", plus days; null for anything else. */
export function localDayStart(day, plus = 0) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(day || ''));
  if (!m) return null;
  const t = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + plus).getTime();
  return Number.isFinite(t) ? t : null;
}

/**
 * The chat log search as admin/chatlog's query: player (a name, or #id), q, kind, refused, the cursor,
 * and From and To as the viewer's local days (since: the start of From; until: the start of the day after To).
 */
export function chatlogParams({ player = '', q = '', kind = '', from = '', to = '', refused = false, before = '' } = {}) {
  const p = new URLSearchParams();
  const trimmed = (s) => String(s || '').trim();
  if (trimmed(player)) p.set('player', trimmed(player));
  if (trimmed(q)) p.set('q', trimmed(q));
  if (CHAT_KIND[kind]) p.set('kind', kind);
  const since = localDayStart(from);
  const until = localDayStart(to, 1);
  if (since !== null) p.set('since', String(since));
  if (until !== null) p.set('until', String(until));
  if (refused) p.set('refused', '1');
  if (before) p.set('before', before);
  return p.toString();
}

/** Why a line did not reach anyone, in words ('' when it did). */
export function chatWhy(line) {
  if (line?.delivered) return '';
  const why = { slow_down: 'Refused: too fast', silenced: 'Refused: silenced in this channel' }[line?.why] || 'Refused';
  const n = Number(line?.skipped) || 0;
  return n > 0 ? `${why} (${n} more refused before it, not written)` : why;
}

/** The word filter's chip on a line it changed (the remake's own addition): its title is what players saw; null when it did not. */
export function chatFiltered(line) {
  if (!line?.filtered) return null;
  return { text: 'Filtered', title: `Players saw: ${line.shown || ''}` };
}

/** The chip on a line deleted for everyone, by an administrator or (own) by its author: its title says who and when; null when it was not. */
export function chatDeleted(line) {
  const d = line?.deleted;
  if (!d) return null;
  const when = chatWhen(d.at);
  if (d.own) return { text: 'Deleted by its author', title: `${d.by?.name || 'The player'} deleted their own line for everyone${when ? `, ${when}` : ''}` };
  return { text: 'Deleted', title: `Deleted for everyone by ${d.by?.name || 'an administrator'}${when ? `, ${when}` : ''}` };
}

/** A chat line's time in the viewer's time zone: "Oct 31, 2:03:05 PM" in their own format. */
export function chatWhen(iso) {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' });
}

/** The line under the chat log's search: how many, refusals, lines the server could not write, how long it keeps them. */
export function chatStatus({ server = 'up', shown = 0, more = false, dropped = 0, days = 0 } = {}) {
  if (server === 'off') return 'The realtime server keeps no chat log right now.';
  if (server === 'down') return COPY.serverDown;
  const parts = [shown === 0 ? 'No lines.' : `${shown} ${shown === 1 ? 'line' : 'lines'}, newest first${more ? ', more with Older' : ''}.`];
  if (days > 0) parts.push(`Kept ${days} days.`);
  if (dropped > 0) parts.push(`${dropped} ${dropped === 1 ? 'line was' : 'lines were'} too many to write at once and are not in the log.`);
  return parts.join(' ');
}

// == The page ==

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
    return nonce;
  }
  async function call(path, { method = 'GET', body, keepalive = false } = {}, retried = false) {
    if (!nonce) await fresh();
    const r = await fetch(`/wp-json/groddle/v1/${path}`, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
      keepalive,
    });
    const data = await r.json().catch(() => null);
    if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      await fresh();
      return call(path, { method, body, keepalive }, true);
    }
    if (!r.ok) throw Object.assign(new Error(data?.message || COPY.failed), { status: r.status, code: data?.code || '', data: data?.data || null });
    return data;
  }
  return { call };
}

function boot() {
  const root = document.querySelector('[data-console]');
  if (!root) return;
  const api = createApi();
  const state = { online: [], onlineIds: new Set(), found: [], bans: [], rooks: [], streets: null, items: null, itemKinds: ITEM_SOURCES, me: 0, logBefore: 0 };
  const $ = (sel) => root.querySelector(sel);
  const note = $('[data-console-note]');
  const server = $('[data-console-server]');
  let noteTimer = 0;

  function say(text, tone = 'ok') {
    note.hidden = false;
    note.dataset.tone = tone;
    note.textContent = text;
    clearTimeout(noteTimer);
    noteTimer = setTimeout(() => { note.hidden = true; }, 9000);
  }
  function failed(err) {
    say(err?.status === 401 ? COPY.signedOut : err?.message || COPY.failed, 'bad');
  }

  // == Players ==
  function playerCell(p) {
    const tags = [];
    if (p.id === state.me) tags.push(el('span', { class: 'console-tag', text: COPY.self }));
    if (p.admin) tags.push(el('span', { class: 'console-tag', text: 'Admin' }));
    if (p.banned) tags.push(el('span', { class: 'console-tag console-tag-bad', text: 'Banned' }));
    return el('td', { class: 'console-who' }, el('b', { text: p.name }), el('span', { class: 'console-sub', text: ` Level ${p.level}` }), ...tags);
  }
  function menuButton(p) {
    return el('button', { type: 'button', class: 'console-menu-btn', 'aria-haspopup': 'menu', 'aria-label': `Actions for ${p.name}`, onclick: (e) => openMenu(p, e.currentTarget, null) }, '⋯');
  }
  function row(p, cells) {
    const tr = el('tr', { tabindex: '0', 'data-player': p.id, 'aria-label': p.name }, playerCell(p), ...cells, el('td', { class: 'console-act' }, menuButton(p)));
    tr.addEventListener('contextmenu', (e) => { e.preventDefault(); openMenu(p, tr, { x: e.clientX, y: e.clientY }); });
    // A plain click opens the same menu at the pointer (Austin 2026-10-30).
    tr.addEventListener('click', (e) => {
      const sel = globalThis.getSelection?.();
      const selected = sel && !sel.isCollapsed ? sel.toString() : '';
      const inControl = Boolean(e.target?.closest?.('a, button, input, select, textarea, label, summary, [contenteditable]'));
      if (!rowClickOpens({ button: e.button, detail: e.detail, inControl, selected })) return;
      openMenu(p, tr, { x: e.clientX, y: e.clientY });
    });
    tr.addEventListener('keydown', (e) => {
      if (e.target !== tr) return;
      if ((e.shiftKey && e.key === 'F10') || e.key === 'ContextMenu' || e.key === 'Enter') { e.preventDefault(); openMenu(p, tr, null); }
    });
    return tr;
  }
  function renderOnline() {
    const body = $('[data-console-online] tbody');
    const focused = document.activeElement?.closest?.('[data-console-online] tr')?.dataset.player;
    body.replaceChildren(...state.online.map((p) => row(p, [
      el('td', { text: p.street?.label || COPY.betweenStreets, title: p.street?.tsid || '' }),
      el('td', { class: 'console-num', text: onlineFor(Date.now() / 1000 - p.since) }),
    ])));
    if (focused) body.querySelector(`tr[data-player="${focused}"]`)?.focus();
    $('[data-console-online-empty]').hidden = state.online.length > 0;
    $('[data-console-count]').textContent = state.online.length ? String(state.online.length) : '';
  }
  function renderFound() {
    const table = $('[data-console-found]');
    table.hidden = state.found.length === 0;
    table.querySelector('tbody').replaceChildren(...state.found.map((p) => row(p, [
      el('td', { text: state.onlineIds.has(p.id) ? 'Online now' : p.street?.label || COPY.noStreet }),
      el('td', { class: 'console-num', text: p.savedAt ? new Date(p.savedAt).toLocaleString() : '' }),
    ])));
  }
  // == Rook attacks ==
  function renderRooks() {
    const table = $('[data-console-rooks]');
    table.hidden = state.rooks.length === 0;
    table.querySelector('tbody').replaceChildren(...state.rooks.map((a) => el('tr', { 'data-rook-street': a.street.tsid },
      el('td', { class: 'console-who' }, el('b', { text: a.street.label }), el('span', { class: 'console-sub', text: ` ${a.street.tsid}` })),
      el('td', { text: rookWords(a) }),
      el('td', { text: rookPlayers(a) }),
      el('td', { class: 'console-act' }, rookEndable(a)
        ? el('button', { type: 'button', class: 'console-small console-danger', text: 'End attack', 'aria-label': `End the Rook attack on ${a.street.label}`, onclick: () => endRook(a) })
        : el('span', { class: 'console-sub', text: 'Leaving' })))));
    $('[data-console-rooks-empty]').hidden = state.rooks.length > 0;
    $('[data-console-rooks-count]').textContent = state.rooks.length ? String(state.rooks.length) : '';
  }
  async function pollRooks() {
    try {
      const r = await api.call('admin/rooks');
      state.rooks = r.server === 'up' ? r.attacks || [] : [];
      $('[data-console-rooks-empty]').textContent = r.server === 'up' ? 'No Rook is over a street right now.' : COPY.serverDown;
    } catch {
      state.rooks = [];
    }
    renderRooks();
  }
  function endRook(a) {
    // Outward-facing: a confirm step, so nothing goes by accident.
    dialog(COPY.rookEndConfirm(a.street.label), [el('p', { class: 'console-quote', text: `${rookWords(a)}. There: ${rookPlayers(a)}.` }), el('p', { class: 'console-sub', text: COPY.rookEndNote })], 'End attack', async () => {
      const r = await api.call('admin/rook_end', { method: 'POST', body: { street: a.street.tsid } });
      say(r.text || 'Done.', r.delivery === 'live' ? 'ok' : 'bad');
      pollRooks();
      loadLog();
    }, { danger: true });
  }

  async function pollOnline(sync = false) {
    try {
      const r = await api.call(`admin/online${sync ? '?sync=1' : ''}`);
      state.online = r.players || [];
      state.onlineIds = new Set(state.online.map((p) => p.id));
      server.textContent = r.server === 'up' ? COPY.serverUp(state.online.length) : COPY.serverDown;
      server.dataset.state = r.server;
      renderOnline();
      renderFound();
      renderBroadcast();
      pollRooks();
    } catch (err) {
      server.textContent = err?.status === 401 ? COPY.signedOut : COPY.serverDown;
      server.dataset.state = 'down';
    }
  }
  $('[data-console-search]').addEventListener('submit', async (e) => {
    e.preventDefault();
    const q = e.currentTarget.q.value.trim();
    if (!q) return;
    try {
      state.found = (await api.call(`admin/players?q=${encodeURIComponent(q)}`)).players || [];
      $('[data-console-found-empty]').hidden = state.found.length > 0;
      renderFound();
    } catch (err) { failed(err); }
  });

  // == Message everyone ==
  const cast = $('[data-console-broadcast]');
  const castCount = $('[data-console-broadcast-count]');
  const castSend = $('[data-console-broadcast-send]');
  const castLen = $('[data-console-broadcast-len]');
  function renderBroadcast() {
    const n = state.online.length;
    castCount.textContent = COPY.broadcastCount(n);
    castSend.disabled = n === 0;
  }
  cast.text.addEventListener('input', () => { castLen.textContent = `${cast.text.value.length} / ${TEXT_MAX}`; });
  cast.addEventListener('submit', (e) => {
    e.preventDefault();
    const text = cast.text.value.trim();
    if (!text) { cast.text.focus(); return; }
    const n = state.online.length;
    if (n === 0) return;
    // Outward-facing: a confirm step, so nothing goes by accident.
    dialog(COPY.broadcastConfirm(n), [el('p', { class: 'console-quote', text }), el('p', { class: 'console-sub', text: 'Each player online sees it in their game as "Message from an administrator". Nobody offline gets it.' })], 'Send', async () => {
      const r = await api.call('admin/broadcast', { method: 'POST', body: { text } });
      cast.text.value = '';
      castLen.textContent = '';
      say(r.text || 'Sent.', r.failed ? 'bad' : 'ok');
      loadLog();
    });
  });

  // == Event: the birthday party (AdminBirthday.php, the realtime server's birthday.go) ==
  // The server owns the clock, the capture, the no-way-back rule and the return; this only starts,
  // shows and ends it. Every name is set as text (el's text / textContent), never as markup.
  const bday = $('[data-console-birthday]');
  const bdayState = $('[data-console-birthday-state]');
  const bdayEnd = $('[data-console-birthday-end]');
  const bdayStart = $('[data-console-birthday-start]');
  const bdayGifts = $('[data-console-birthday-gifts]');
  const bdayGuests = $('[data-console-birthday-guests]');
  const bdayPlayers = $('[data-console-birthday-players]');
  let bdayLeftAt = 0;
  let bdayEvent = null;
  const mmss = (ms) => {
    const s = Math.max(0, Math.round(ms / 1000));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
  };
  function bdayTick() {
    if (!bdayEvent) return;
    bdayState.textContent = `${bdayEvent.name}'s party: ${mmss(bdayLeftAt - Date.now())} left.`;
  }
  async function loadBirthday() {
    try {
      const r = await api.call('admin/birthday');
      const ev = r.event || null;
      bdayEvent = ev;
      if (Array.isArray(r.gifts)) bdayGifts.textContent = `Gifts on the table: ${(ev?.gifts || r.gifts).map((g) => `${g.n > 1 ? `${g.n} ` : ''}${String(g.c).replace(/_/g, ' ')}`).join(', ')}.`;
      bdayEnd.hidden = !ev;
      bdayStart.hidden = Boolean(ev);
      bdayStart.disabled = r.delivery === 'down';
      for (const f of [bday.name, bday.message, bday.minutes]) f.disabled = Boolean(ev);
      const guests = Array.isArray(r.guests) ? r.guests.map(String) : [];
      bdayGuests.hidden = !ev;
      bdayGuests.textContent = ev ? `Inside (${guests.length}): ${guests.length ? guests.join(', ') : 'nobody yet'}${r.left ? `. Left early: ${r.left}.` : '.'}` : '';
      if (ev) {
        bdayLeftAt = Date.now() + (Number(ev.left_ms) || 0);
        bdayTick();
      } else {
        bdayState.textContent = r.delivery === 'down' ? 'The realtime server is not answering.' : 'No event is running.';
      }
    } catch (err) { bdayState.textContent = ''; }
  }
  // The name list: players online first, then a search as you type (admin/players?q=).
  let bdaySearch = 0;
  function bdayNames(list) {
    const seen = new Set();
    const opts = [];
    for (const p of list) {
      const n = String(p?.name || '');
      if (!n || seen.has(n)) continue;
      seen.add(n);
      const o = document.createElement('option');
      o.value = n;
      opts.push(o);
      if (opts.length >= 30) break;
    }
    bdayPlayers.replaceChildren(...opts);
  }
  bday.name.addEventListener('focus', () => bdayNames(state.online));
  bday.name.addEventListener('input', () => {
    const q = bday.name.value.trim();
    const mine = ++bdaySearch;
    if (q.length < 2) { bdayNames(state.online); return; }
    setTimeout(async () => {
      if (mine !== bdaySearch) return;
      try {
        const found = (await api.call(`admin/players?q=${encodeURIComponent(q)}`)).players || [];
        if (mine === bdaySearch) bdayNames([...state.online.filter((p) => String(p.name).toLowerCase().includes(q.toLowerCase())), ...found]);
      } catch (err) { /* the list is a help only */ }
    }, 250);
  });
  bday.addEventListener('submit', (e) => {
    e.preventDefault();
    const name = bday.name.value.trim();
    const message = bday.message.value.trim();
    const minutes = Number(bday.minutes.value) || 10;
    if (!name) { bday.name.focus(); return; }
    const n = state.online.length;
    // Outward-facing: everyone online is moved, so confirm first.
    dialog(`Start ${name}'s birthday party?`, [
      el('p', { class: 'console-quote', text: `Happy Birthday, ${name}!` }),
      ...(message ? [el('p', { class: 'console-quote', text: message })] : []),
      el('p', { class: 'console-sub', text: `${n === 1 ? '1 player' : `${n} players`} online now go straight into the party room (not those in the tutorial), and so does anyone who signs in in the next ${minutes} minutes.` }),
    ], 'Start', async () => {
      const r = await api.call('admin/birthday', { method: 'POST', body: { name, message, minutes } });
      say(r.text || 'Started.', 'ok');
      loadBirthday();
      loadLog();
    });
  });
  bdayEnd.addEventListener('click', () => {
    dialog('End the birthday party now?', [el('p', { class: 'console-sub', text: 'Everyone in the room goes back where they came from.' })], 'End now', async () => {
      const r = await api.call('admin/birthday/end', { method: 'POST', body: {} });
      say(r.text || 'Ended.', 'ok');
      loadBirthday();
      loadLog();
    }, { danger: true });
  });
  loadBirthday();
  setInterval(loadBirthday, 15000);
  setInterval(bdayTick, 1000);

  // == Bans and the log ==
  async function loadBans() {
    try {
      state.bans = (await api.call('admin/bans')).bans || [];
    } catch (err) { return failed(err); }
    $('[data-console-bans]').replaceChildren(...state.bans.map((b) => el('li', { class: 'console-ban' },
      el('div', {}, el('b', { text: b.player.name }), el('span', { class: 'console-sub', text: ` by ${b.by.name}, ${new Date(b.at).toLocaleString()}` }),
        b.reason ? el('p', { class: 'console-reason', text: b.reason }) : null),
      el('button', { type: 'button', class: 'console-small', text: 'Unban', 'aria-label': `Unban ${b.player.name}`, onclick: () => act('unban', { id: b.player.id, name: b.player.name }, {}) }))));
    $('[data-console-bans-empty]').hidden = state.bans.length > 0;
    $('[data-console-bans-count]').textContent = state.bans.length ? String(state.bans.length) : '';
  }
  async function loadLog(older = false) {
    let r;
    try { r = await api.call(`admin/log${older && state.logBefore ? `?before=${state.logBefore}` : ''}`); } catch (err) { return failed(err); }
    const list = $('[data-console-log]');
    const items = (r.lines || []).map((l) => el('li', { 'data-kind': l.kind },
      el('time', { datetime: l.at, text: new Date(l.at).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) }),
      el('span', { class: `console-kind console-kind-${l.kind}`, text: l.kind }),
      el('span', {}, el('b', { text: l.by.name }), ` ${logWords(l)}`)));
    if (older) list.append(...items);
    else list.replaceChildren(...items);
    if (r.lines?.length) state.logBefore = r.lines[r.lines.length - 1].id;
    $('[data-console-log-empty]').hidden = list.children.length > 0;
    $('[data-console-log-more]').hidden = !r.more;
  }
  $('[data-console-log-more]').addEventListener('click', () => loadLog(true));

  // == The menu ==
  let menu = null;
  function closeMenu(focusBack = true) {
    if (!menu) return;
    const { node, opener } = menu;
    menu = null;
    node.remove();
    if (focusBack) opener?.focus?.();
  }
  /**
   * One menu for every row that has one (a player, a report): entries from menuFor or reportMenuFor,
   * at the pointer (at) or under the opener; arrow keys, Home and End move, Escape, Tab or Shift+F10
   * close it and give focus back.
   */
  function showMenu({ label, head, entries, opener, at, onPick }) {
    closeMenu(false);
    const node = el('div', { class: 'console-menu', role: 'menu', 'aria-label': label },
      el('p', { class: 'console-menu-head', text: head, 'aria-hidden': 'true' }));
    const buttons = entries.map((m) => el('button', { type: 'button', role: 'menuitem', 'aria-disabled': m.enabled ? null : 'true', title: m.reason || null, 'data-menu-item': m.id,
      onclick: () => { if (!m.enabled) return; closeMenu(false); onPick(m.id); } },
    el('span', { text: m.label }), m.enabled ? null : el('span', { class: 'console-sub', text: m.reason })));
    node.append(...buttons);
    document.body.append(node);
    const r = opener.getBoundingClientRect();
    const x = at ? at.x : r.right - 8;
    const y = at ? at.y : r.bottom + 4;
    const w = node.offsetWidth;
    const h = node.offsetHeight;
    node.style.left = `${Math.max(8, Math.min(x, innerWidth - w - 8)) + scrollX}px`;
    node.style.top = `${Math.max(8, Math.min(y, innerHeight - h - 8)) + scrollY}px`;
    menu = { node, opener };
    let i = Math.max(0, entries.findIndex((m) => m.enabled));
    buttons[i].focus();
    node.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' || (e.shiftKey && e.key === 'F10') || e.key === 'Tab') { e.preventDefault(); closeMenu(); return; }
      const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
      if (step) { e.preventDefault(); i = (i + step + buttons.length) % buttons.length; buttons[i].focus(); }
      if (e.key === 'Home') { e.preventDefault(); i = 0; buttons[0].focus(); }
      if (e.key === 'End') { e.preventDefault(); i = buttons.length - 1; buttons[i].focus(); }
    });
  }
  function openMenu(p, opener, at) {
    const online = state.onlineIds.has(p.id);
    const fresh = state.online.find((o) => o.id === p.id) || state.found.find((o) => o.id === p.id) || p;
    const who = { ...p, ...fresh };
    showMenu({ label: `Actions for ${p.name}`, head: p.name, entries: [...menuFor(who, { me: state.me, online }), ...accountMenuFor()], opener, at, onPick: (id) => pick(id, who, opener) });
  }
  document.addEventListener('pointerdown', (e) => { if (menu && !menu.node.contains(e.target)) closeMenu(false); });
  addEventListener('scroll', () => closeMenu(false), { passive: true });
  // The panels scroll in the pane, not the page (the chat app's frame, AdminConsolePage): a menu closes with it too.
  root.querySelector('.console-body')?.addEventListener('scroll', () => closeMenu(false), { passive: true });

  // == Dialogs ==
  function dialog(title, body, submitLabel, onSubmit, { danger = false } = {}) {
    const form = el('form', { method: 'dialog', class: 'console-form' });
    const status = el('p', { class: 'console-form-status', role: 'alert' });
    const submit = el('button', { type: 'submit', class: danger ? 'console-primary console-danger' : 'console-primary', text: submitLabel });
    const cancel = el('button', { type: 'button', text: 'Cancel' });
    form.append(el('h2', { text: title }), ...body, status, el('div', { class: 'console-form-buttons' }, cancel, submit));
    const dlg = el('dialog', { class: 'console-dialog', 'aria-label': title }, form);
    document.body.append(dlg);
    const opener = document.activeElement;
    const done = () => { dlg.close(); dlg.remove(); if (opener?.isConnected) opener.focus(); };
    cancel.addEventListener('click', done);
    dlg.addEventListener('cancel', (e) => { e.preventDefault(); done(); });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      submit.disabled = true;
      status.textContent = '';
      try {
        if ((await onSubmit()) !== false) done();
      } catch (err) {
        status.textContent = err?.message || COPY.failed;
      } finally {
        submit.disabled = false;
      }
    });
    dlg.showModal();
    form.querySelector('textarea, input, select')?.focus();
    return dlg;
  }

  async function act(kind, p, body) {
    const r = await api.call(`admin/${kind}`, { method: 'POST', body: { player: p.id, ...body } });
    say(r.text || 'Done.', r.delivery === 'down' ? 'bad' : 'ok');
    pollOnline();
    loadLog();
    if (kind === 'ban' || kind === 'unban') {
      loadBans();
      for (const list of [state.online, state.found]) for (const o of list) if (o.id === p.id) o.banned = kind === 'ban';
      renderFound();
    }
    return r;
  }

  function counter(input, max) {
    const out = el('span', { class: 'console-sub console-counter', 'aria-live': 'polite' });
    const upd = () => { out.textContent = `${input.value.length} / ${max}`; };
    input.addEventListener('input', upd);
    upd();
    return out;
  }

  async function streets() {
    state.streets ??= (await api.call('admin/streets')).streets || [];
    return state.streets;
  }
  async function items() {
    if (!state.items) {
      const r = await api.call('admin/catalog');
      state.items = r.items || [];
      state.itemKinds = { ...ITEM_SOURCES, ...(r.kinds || {}) };
    }
    return state.items;
  }

  /** A search box with a listbox of results (arrow keys, Enter picks). */
  function picker({ label, placeholder, search, describe, onPick }) {
    const id = `pick-${Math.random().toString(36).slice(2, 8)}`;
    const input = el('input', { id, type: 'search', autocomplete: 'off', spellcheck: 'false', placeholder, role: 'combobox', 'aria-expanded': 'false', 'aria-controls': `${id}-list`, 'aria-autocomplete': 'list' });
    const list = el('ul', { id: `${id}-list`, role: 'listbox', class: 'console-picks', hidden: true });
    let found = [];
    let at = -1;
    const mark = () => {
      [...list.children].forEach((li, i) => li.setAttribute('aria-selected', String(i === at)));
      input.setAttribute('aria-activedescendant', at >= 0 ? `${id}-${at}` : '');
      list.children[at]?.scrollIntoView({ block: 'nearest' });
    };
    const choose = (i) => { if (found[i]) { onPick(found[i]); list.hidden = true; input.setAttribute('aria-expanded', 'false'); } };
    input.addEventListener('input', async () => {
      found = await search(input.value);
      at = found.length ? 0 : -1;
      list.replaceChildren(...found.map((f, i) => el('li', { id: `${id}-${i}`, role: 'option', onpointerdown: (e) => { e.preventDefault(); choose(i); } }, ...describe(f))));
      list.hidden = found.length === 0;
      input.setAttribute('aria-expanded', String(!list.hidden));
      mark();
    });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); if (found.length) { at = (at + (e.key === 'ArrowDown' ? 1 : -1) + found.length) % found.length; mark(); } }
      if (e.key === 'Enter' && !list.hidden && at >= 0) { e.preventDefault(); choose(at); }
    });
    return { input, node: el('div', { class: 'console-picker' }, el('label', { for: id, text: label }), input, list) };
  }

  /** Characters on this login: every character of the player's login, its age, and which one this is. */
  async function showLogin(p) {
    const r = await api.call(`admin/players/${p.id}`);
    const login = r.login || { characters: [] };
    const items = login.characters.map((c) => el('li', { 'data-character': c.id }, el(c.id === p.id ? 'b' : 'span', { text: characterLine(c) })));
    const age = login.accountDays == null ? '' : ` The login is ${login.accountDays} day${login.accountDays === 1 ? '' : 's'} old.`;
    dialog(`Characters on ${p.name}'s login`, [
      el('ul', { class: 'console-characters' }, ...items),
      el('p', { class: 'console-sub', text: `${login.characters.length} of 3.${age} A ban covers every one of them. Players never see this list.` }),
    ], 'Close', async () => {});
  }

  /**
   * The Give pop-up's Browse view (Austin 2026-11-24): the give catalog by category with counts, each
   * item with where the game gives it (data/item-sources.json through admin/catalog) or Admin only (not
   * in the game yet), Show (all, or only those no player can get) and a price band. A category's items
   * are drawn when it opens. onAdd puts an item in the give.
   */
  function giveBrowser(onAdd) {
    const show = el('select', { 'aria-label': 'Show', 'data-give-show': '' }, el('option', { value: 'all', text: 'All items' }), el('option', { value: 'admin', text: 'Admin only, by category', title: `${ADMIN_ONLY}, by category` }));
    const band = el('select', { 'aria-label': 'Price', 'data-give-band': '' }, ...PRICE_BANDS.map(([v, label]) => el('option', { value: v, text: label })));
    const words = el('p', { class: 'console-sub', 'aria-live': 'polite' });
    const box = el('div', { class: 'console-browse-groups' });
    const node = el('div', { class: 'console-browse', hidden: true, 'data-give-browse': '' }, el('div', { class: 'console-browse-filters' }, show, band), words, box);
    const toggle = el('button', { type: 'button', class: 'console-small console-browse-toggle', 'aria-expanded': 'false', text: 'Browse by category' });
    const row = (it) => el('li', { 'data-item': it.c, 'data-admin-only': adminOnly(it) ? '' : null },
      el('div', { class: 'console-browse-item' },
        el('b', { text: it.name }), el('span', { class: 'console-sub', text: ` ${it.c}` }),
        it.rare ? el('span', { class: 'console-tag', text: 'Rare', title: 'Glitch tagged it rare (a numbered limited edition)' }) : null,
        adminOnly(it) ? el('span', { class: 'console-tag console-tag-bad', text: 'Admin only' }) : null,
        // The tag says Admin only: the line says why (itemWhere's words otherwise).
        el('span', { class: 'console-sub console-browse-where', text: [adminOnly(it) ? it.why || '' : itemWhere(it, state.itemKinds), it.price ? `Price ${Number(it.price).toLocaleString()}` : ''].filter(Boolean).join(' · ') })),
      el('button', { type: 'button', class: 'console-small', text: 'Add', 'aria-label': `Add ${it.name}`, onclick: () => onAdd(it) }));
    const fill = async () => {
      const groups = itemGroups(await items(), { show: show.value, band: band.value });
      words.textContent = browseWords(groups, show.value);
      box.replaceChildren(...groups.map((g) => {
        const d = el('details', { class: 'console-browse-cat', 'data-category': g.cat }, el('summary', {}, el('b', { text: g.cat }), el('span', { class: 'console-sub', text: ` ${groupWords(g)}` })));
        const open = () => { if (d.dataset.filled) return; d.dataset.filled = '1'; d.append(el('ul', { class: 'console-browse-items', 'aria-label': g.cat }, ...g.items.map(row))); };
        d.addEventListener('toggle', () => { if (d.open) open(); });
        if (show.value === 'admin') { d.open = true; open(); }
        return d;
      }));
    };
    show.addEventListener('change', () => fill().catch(failed));
    band.addEventListener('change', () => fill().catch(failed));
    toggle.addEventListener('click', () => {
      node.hidden = !node.hidden;
      toggle.setAttribute('aria-expanded', String(!node.hidden));
      if (!node.hidden && !box.children.length) fill().catch(failed);
    });
    return { node, toggle };
  }

  function pick(kind, p, opener) {
    if (kind === 'message') {
      const text = el('textarea', { name: 'text', rows: '5', maxlength: String(TEXT_MAX), required: true, placeholder: 'Plain text. It shows in their game as "Message from an administrator".' });
      dialog(`Message ${p.name}`, [el('label', { text: 'Message' }, text), counter(text, TEXT_MAX)], 'Send', async () => { await act('message', p, { text: text.value }); });
    } else if (kind === 'teleport') {
      let chosen = null;
      const shown = el('p', { class: 'console-chosen', text: 'No street chosen yet.' });
      const pk = picker({ label: 'Street', placeholder: 'Street name or tsid', search: async (q) => findStreets(await streets(), q), describe: (s) => [el('b', { text: s.label }), el('span', { class: 'console-sub', text: ` ${s.hub ? `${s.hub} · ` : ''}${s.tsid}` })], onPick: (s) => { chosen = s; shown.textContent = `${s.label} (${s.tsid})`; pk.input.value = s.label; } });
      dialog(`Teleport ${p.name}`, [pk.node, shown], 'Teleport', async () => {
        if (!chosen) throw new Error('Choose a street first.');
        const r = await api.call('admin/teleport', { method: 'POST', body: { player: p.name, tsid: chosen.tsid } });
        say(r.text || 'Done.');
        pollOnline();
        loadLog();
      });
    } else if (kind === 'give') {
      const stacks = new Map();
      const list = el('ul', { class: 'console-stacks' });
      const draw = () => list.replaceChildren(...[...stacks.values()].map((s) => {
        const n = el('input', { type: 'number', min: '1', max: String(GIVE_EACH), step: '1', value: String(s.n), 'aria-label': `How many ${s.item.plural}`, class: 'console-qty' });
        n.addEventListener('input', () => { s.n = Math.max(1, Math.min(GIVE_EACH, Math.floor(Number(n.value) || 1))); });
        return el('li', {}, n, el('span', { text: ` ${s.item.name}` }), el('button', { type: 'button', class: 'console-small', text: 'Remove', 'aria-label': `Remove ${s.item.name}`, onclick: () => { stacks.delete(s.item.c); draw(); } }));
      }));
      const add = (it) => { if (!stacks.has(it.c) && stacks.size < GIVE_STACKS) stacks.set(it.c, { item: it, n: 1 }); draw(); };
      const pk = picker({ label: 'Add an item', placeholder: 'Item name', search: async (q) => findItems(await items(), q), describe: (it) => [el('b', { text: it.name }), el('span', { class: 'console-sub', text: ` ${it.c}` }), adminOnly(it) ? el('span', { class: 'console-tag console-tag-bad', text: 'Admin only', title: itemWhere(it, state.itemKinds) }) : null], onPick: (it) => { add(it); pk.input.value = ''; } });
      const browse = giveBrowser(add);
      const cur = el('input', { type: 'number', min: '0', max: String(GIVE_CURRANTS), step: '1', value: '0', name: 'currants' });
      dialog(`Give ${p.name}`, [pk.node, browse.toggle, browse.node, list, el('label', { text: 'Currants' }, cur), el('p', { class: 'console-sub', text: `Up to ${GIVE_STACKS} kinds, ${GIVE_EACH} of each. Only things the ledger carries. It goes through the ledger, so their save keeps it.` })], 'Give', async () => {
        const currants = Math.max(0, Math.floor(Number(cur.value) || 0));
        await act('give', p, { items: [...stacks.values()].map((s) => ({ c: s.item.c, n: s.n })), currants });
      });
    } else if (kind === 'refill') {
      act('refill', p, {}).catch(failed);
    } else if (kind === 'interrogation') {
      act('interrogation', p, {}).catch(failed);
    } else if (kind === 'boot') {
      const reason = el('input', { type: 'text', name: 'reason', maxlength: String(REASON_MAX), placeholder: 'They see: An administrator signed you out: <reason>' });
      dialog(`Sign ${p.name} out`, [el('label', { text: 'Reason' }, reason), el('p', { class: 'console-sub', text: 'Their game stops reconnecting until they reload.' })], 'Sign out', async () => { await act('boot', p, { reason: reason.value }); }, { danger: true });
    } else if (kind === 'ban') {
      const reason = el('input', { type: 'text', name: 'reason', maxlength: String(REASON_MAX), required: true });
      dialog(`Ban ${p.name}`, [el('label', { text: 'Reason' }, reason), el('p', { class: 'console-sub', text: 'They are signed out now and cannot play multiplayer until unbanned. Their game and /play/online/ say the account is suspended.' })], 'Ban', async () => { await act('ban', p, { reason: reason.value }); }, { danger: true });
    } else if (kind === 'unban') {
      act('unban', p, {}).catch(failed);
    } else if (kind === 'chatlog') {
      openChat(p);
    } else if (kind === 'staff') {
      api.call(`admin/players/${p.id}/staff-plaque`, { method: 'POST', body: { show: !p.staffPlaque } }).then((r) => {
        say(r.text || 'Done.');
        for (const list of [state.online, state.found]) for (const o of list) if (o.id === p.id) o.staffPlaque = r.staffPlaque;
        p.staffPlaque = r.staffPlaque;
        renderOnline();
        renderFound();
        loadLog();
      }).catch(failed);
    } else if (kind === 'petcat') {
      api.call(`admin/players/${p.id}/pet-cat`, { method: 'POST', body: { keep: !p.petCat } }).then((r) => {
        say(r.text || 'Done.');
        const skin = r.petCat ? (r.petCatSkin || '') : null;
        for (const list of [state.online, state.found]) for (const o of list) if (o.id === p.id) { o.petCat = r.petCat; o.petCatSkin = skin; }
        p.petCat = r.petCat;
        p.petCatSkin = skin;
        renderOnline();
        renderFound();
        loadLog();
      }).catch(failed);
    } else if (kind === 'petcatskin') {
      const nextSkin = p.petCatSkin === 'tigger' ? '' : 'tigger';
      api.call(`admin/players/${p.id}/pet-cat`, { method: 'POST', body: { keep: true, skin: nextSkin } }).then((r) => {
        say(r.text || 'Done.');
        const skin = r.petCat ? (r.petCatSkin || '') : null;
        for (const list of [state.online, state.found]) for (const o of list) if (o.id === p.id) { o.petCat = r.petCat; o.petCatSkin = skin; }
        p.petCat = r.petCat;
        p.petCatSkin = skin;
        renderOnline();
        renderFound();
        loadLog();
      }).catch(failed);
    } else if (kind === 'characters') {
      showLogin(p).catch(failed);
    } else if (kind === 'rename') {
      const name = el('input', { type: 'text', name: 'name', maxlength: '19', required: true, value: p.name, autocomplete: 'off', spellcheck: 'false' });
      dialog(`Rename ${p.name}`, [el('label', { text: 'New name' }, name), el('p', { class: 'console-sub', text: 'The sign-up rules apply. Their old /players/ page sends visitors to the new one; chat, posts and Hi signs keep the old name.' })], 'Rename', async () => {
        const r = await api.call(`admin/players/${p.id}/rename`, { method: 'POST', body: { name: name.value } });
        say(r.text || 'Renamed.');
        for (const list of [state.online, state.found]) for (const o of list) if (o.id === p.id) o.name = r.player.name;
        renderOnline();
        renderFound();
        loadLog();
      });
    }
    void opener;
  }

  // == Chat log ==
  const chat = { query: null, next: '', shown: 0, loaded: false };
  const chatForm = $('[data-console-chat-form]');
  function chatRow(l) {
    const who = { id: l.player.id, name: l.player.name };
    const name = el('button', { type: 'button', class: 'console-link', 'aria-haspopup': 'menu', title: l.spokeAs && l.spokeAs !== l.player.name ? `Said as ${l.spokeAs}` : null, text: l.player.name, onclick: (e) => openMenu(who, e.currentTarget, null) });
    const said = el('td', { class: 'console-said' }, el('span', { text: l.text }));
    const filtered = chatFiltered(l);
    if (filtered) said.append(el('span', { class: 'console-tag console-tag-filtered', ...filtered }));
    const why = chatWhy(l);
    if (why) said.append(el('span', { class: 'console-tag console-tag-bad', text: why }));
    const deleted = chatDeleted(l);
    if (deleted) said.append(el('span', { class: 'console-tag console-tag-deleted', ...deleted }), el('span', { class: 'console-sub', text: ` ${deleted.title}` }));
    if (l.to?.length) said.append(el('span', { class: 'console-sub', text: ` To ${l.to.map((t) => t.name).join(', ')}` }));
    return el('tr', { 'data-delivered': l.delivered ? null : 'false', 'data-deleted': l.deleted ? '' : null },
      el('td', { class: 'console-num' }, el('time', { datetime: l.at, text: chatWhen(l.at) })),
      el('td', {}, el('span', { class: `console-kind console-kind-chat-${l.kind}`, text: CHAT_KIND[l.kind] || l.kind }), el('span', { text: ` ${l.where?.label || ''}` })),
      el('td', { class: 'console-who' }, name, el('span', { class: 'console-sub', text: ` #${l.player.id}` })),
      said);
  }
  async function loadChat(older = false) {
    if (!older) chat.query = chatlogParams({ player: chatForm.player.value, q: chatForm.q.value, kind: chatForm.kind.value, from: chatForm.from.value, to: chatForm.to.value, refused: chatForm.refused.checked });
    const q = older && chat.next ? `${chat.query}${chat.query ? '&' : ''}before=${encodeURIComponent(chat.next)}` : chat.query;
    let r;
    try { r = await api.call(`admin/chatlog${q ? `?${q}` : ''}`); } catch (err) { return failed(err); }
    chat.loaded = true;
    const body = $('[data-console-chat] tbody');
    const rows = (r.lines || []).map(chatRow);
    if (older) body.append(...rows);
    else body.replaceChildren(...rows);
    chat.shown = body.children.length;
    chat.next = r.next || '';
    $('[data-console-chat]').hidden = chat.shown === 0;
    $('[data-console-chat-empty]').hidden = chat.shown > 0 || r.server !== 'up';
    $('[data-console-chat-more]').hidden = !chat.next;
    $('[data-console-chat-status]').textContent = chatStatus({ server: r.server, shown: chat.shown, more: Boolean(chat.next), dropped: r.dropped, days: r.days });
  }
  function openChat(player) {
    chatForm.reset();
    chatForm.player.value = `#${player.id}`;
    chat.loaded = true; // showTab would load the unfiltered log first
    showTab('chat');
    go({ tab: 'chat', id: player.id }, { push: false });
    loadChat();
    chatForm.player.focus();
  }
  chatForm.addEventListener('submit', (e) => { e.preventDefault(); loadChat(); });
  $('[data-console-chat-clear]').addEventListener('click', () => { chatForm.reset(); loadChat(); });
  $('[data-console-chat-more]').addEventListener('click', () => loadChat(true));

  // == Boards ==
  const boards = { show: 'pinned', list: [] };
  function renderBoards() {
    const table = $('[data-console-boards]');
    if (!table) return;
    table.hidden = boards.list.length === 0;
    table.querySelector('tbody').replaceChildren(...boards.list.map((n) => el('tr', { 'data-board-note': n.id, 'data-board-status': n.status, ...(n.reports > 0 ? { 'data-board-reported': '' } : {}) },
      el('td', { class: 'console-who' }, el('b', { text: n.street.label }), el('span', { class: 'console-sub', text: ` ${new Date(n.at).toLocaleString()}` })),
      el('td', { class: 'console-board-note' }, el('b', { text: n.title || '(no title)' }), el('p', { class: 'console-board-body', text: n.body || '(blank)' })),
      el('td', { text: boardWho(n) }),
      el('td', {}, el('span', { text: boardStatus(n) }), boardReports(n) ? el('span', { class: 'console-tag console-tag-bad', text: boardReports(n) }) : null),
      el('td', { class: 'console-act' }, boardRemovable(n)
        ? el('button', { type: 'button', class: 'console-small console-danger', text: 'Remove', 'aria-label': `Remove the note “${n.title || 'untitled'}” from the board in ${n.street.label}`, onclick: () => removeBoardNote(n) })
        : null))));
    const empty = $('[data-console-boards-empty]');
    empty.hidden = boards.list.length > 0;
    empty.textContent = COPY.boardNone[boards.show] || COPY.boardNone.pinned;
  }
  async function loadBoards() {
    let r;
    try { r = await api.call(`admin/board_notes?show=${boards.show}`); } catch (err) { return failed(err); }
    boards.list = r.notes || [];
    $('[data-console-boards-count]').textContent = r.counts?.pinned ? String(r.counts.pinned) : '';
    const rep = r.counts?.reported || 0;
    $('[data-console-boards-reported]').textContent = rep ? String(rep) : '';
    $('[data-console-tab="boards"]').setAttribute('aria-label', rep ? `Boards, ${rep} reported` : 'Boards');
    renderBoards();
  }
  function removeBoardNote(n) {
    // Outward-facing: a confirm step, so nothing goes by accident.
    dialog(COPY.boardRemoveConfirm(n.street.label, n.ground === true), [el('p', { class: 'console-quote', text: `${n.title || '(no title)'}\n\n${n.body || '(blank)'}` }), el('p', { class: 'console-sub', text: `${boardWho(n)}. ${n.ground ? COPY.groundRemoveNote : COPY.boardRemoveNote}` })], 'Remove', async () => {
      const r = await api.call('admin/board_remove', { method: 'POST', body: { id: n.id } });
      say(r.text || 'Removed.', r.delivery === 'down' ? 'bad' : 'ok');
      loadBoards();
      loadLog();
    }, { danger: true });
  }
  $('[data-console-board-filter]')?.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-show]');
    if (!b) return;
    boards.show = b.dataset.show;
    for (const o of e.currentTarget.querySelectorAll('button[data-show]')) o.setAttribute('aria-pressed', String(o === b));
    loadBoards();
  });

  // == Snaps (src/SnapModeration.php) ==
  const snaps = { show: 'reported', list: [] };
  function renderSnaps() {
    const list = $('[data-console-snaps]');
    if (!list) return;
    list.hidden = snaps.list.length === 0;
    list.replaceChildren(...snaps.list.map((s) => {
      const act = snapAction(s);
      return el('li', { class: 'console-snap', 'data-console-snap': String(s.id), 'data-snap-hidden': s.hidden ? '1' : null, ...(s.reports > 0 ? { 'data-snap-reported': '' } : {}) },
        el('a', { class: 'console-snap-picture', href: s.picture, target: '_blank', rel: 'noopener', 'aria-label': `Open ${s.owner.name}'s snap full size` },
          el('img', { src: s.small, alt: s.caption || `A snap by ${s.owner.name}`, loading: 'lazy', width: s.width || null, height: s.height || null })),
        el('div', { class: 'console-snap-words' },
          el('b', { text: s.caption || '(no caption)' }),
          el('span', { class: 'console-sub', text: [s.owner.name, s.street?.label, s.at ? new Date(s.at).toLocaleString() : ''].filter(Boolean).join(' · ') }),
          el('span', {}, el('span', { text: snapStatus(s) }), boardReports(s) ? el('span', { class: 'console-tag console-tag-bad', text: boardReports(s) }) : null),
          s.page ? el('a', { class: 'console-sub', href: s.page, target: '_blank', rel: 'noopener', text: 'Its page' }) : null),
        act ? el('button', { type: 'button', class: act.hidden ? 'console-small console-danger' : 'console-small', text: act.label, 'aria-label': `${act.label}: ${s.owner.name}'s snap “${s.caption || 'no caption'}”`, onclick: () => setSnapHidden(s, act.hidden, loadSnaps) }) : null);
    }));
    const empty = $('[data-console-snaps-empty]');
    empty.hidden = snaps.list.length > 0;
    empty.textContent = COPY.snapNone[snaps.show] || COPY.snapNone.reported;
  }
  async function loadSnaps() {
    let r;
    try { r = await api.call(`admin/snaps?show=${snaps.show}`); } catch (err) { return failed(err); }
    snaps.list = r.snaps || [];
    $('[data-console-snaps-count]').textContent = r.counts?.reported ? String(r.counts.reported) : '';
    renderSnaps();
  }
  /** Hide a Snap (or show it again): outward-facing, so a confirm step first. */
  function setSnapHidden(s, hidden, after) {
    const name = s.owner?.name || 'the player';
    const quote = el('p', { class: 'console-quote', text: s.caption || '(no caption)' });
    const pic = s.small ? el('img', { class: 'console-snap-confirm', src: s.small, alt: '' }) : null;
    dialog(hidden ? COPY.snapHideConfirm(name) : COPY.snapShowConfirm(name), [pic, quote, el('p', { class: 'console-sub', text: hidden ? COPY.snapHideNote(name) : COPY.snapShowNote })].filter(Boolean), hidden ? 'Hide' : 'Show again', async () => {
      const r = await api.call('admin/snap_hide', { method: 'POST', body: { id: s.id, hidden } });
      say(r.text || 'Done.', 'ok');
      after?.();
      loadLog();
    }, { danger: hidden });
  }
  $('[data-console-snap-filter]')?.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-show]');
    if (!b) return;
    snaps.show = b.dataset.show;
    for (const o of e.currentTarget.querySelectorAll('button[data-show]')) o.setAttribute('aria-pressed', String(o === b));
    loadSnaps();
  });

  // == Community ==
  const community = { show: 'reported', list: [] };
  function renderCommunity() {
    const table = $('[data-console-community]');
    if (!table) return;
    table.hidden = community.list.length === 0;
    table.querySelector('tbody').replaceChildren(...community.list.map((p) => el('tr', { 'data-community-post': p.id, 'data-community-status': p.status, ...(p.reports > 0 && p.status === 'shown' ? { 'data-board-reported': '' } : {}) },
      el('td', { class: 'console-who' }, el('a', { href: `${p.thread.url}#post-${p.id}`, target: '_blank', rel: 'noopener', text: p.thread.title }),
        el('span', { class: 'console-sub', text: ` ${p.thread.board}, ${new Date(p.at * 1000).toLocaleString()}` }),
        p.thread.pinned ? el('span', { class: 'console-tag', text: 'Pinned' }) : null, p.thread.locked ? el('span', { class: 'console-tag', text: 'Locked' }) : null),
      el('td', {}, p.first ? el('b', { text: 'First post' }) : null, el('p', { class: 'console-board-body', text: p.body || (p.pictures?.length ? '' : '(blank)') }),
        ...(p.pictures || []).map((x, i) => el('a', { href: x.url, target: '_blank', rel: 'noopener' }, el('img', { class: 'console-snap-confirm', src: x.url, alt: `Picture ${i + 1} from ${p.author.name}`, loading: 'lazy' })))),
      el('td', { text: p.author.name }),
      el('td', {}, el('span', { text: COMMUNITY_STATUS[p.status] || p.status }), p.reports ? el('span', { class: 'console-tag console-tag-bad', text: p.reports === 1 ? 'Reported once' : `Reported by ${p.reports}` }) : null),
      el('td', { class: 'console-act' },
        p.status === 'shown' ? el('button', { type: 'button', class: 'console-small console-danger', text: 'Remove', 'aria-label': `Remove ${p.author.name}'s post in “${p.thread.title}”`, onclick: () => moderatePost(p, true) }) : null,
        p.status === 'removed' ? el('button', { type: 'button', class: 'console-small', text: 'Restore', 'aria-label': `Restore ${p.author.name}'s post in “${p.thread.title}”`, onclick: () => moderatePost(p, false) }) : null,
        el('button', { type: 'button', class: 'console-small', text: p.thread.pinned ? 'Unpin' : 'Pin', 'aria-label': `${p.thread.pinned ? 'Unpin' : 'Pin'} “${p.thread.title}”`, onclick: () => threadSet(p.thread, { pinned: !p.thread.pinned }) }),
        el('button', { type: 'button', class: 'console-small', text: p.thread.locked ? 'Unlock' : 'Lock', 'aria-label': `${p.thread.locked ? 'Unlock' : 'Lock'} “${p.thread.title}”`, onclick: () => threadSet(p.thread, { locked: !p.thread.locked }) }),
        el('button', { type: 'button', class: 'console-small', text: 'Stop posting', 'aria-label': `Stop ${p.author.name} posting on the boards`, onclick: () => stopPosting(p.author) })))));
    const empty = $('[data-console-community-empty]');
    empty.hidden = community.list.length > 0;
    empty.textContent = COPY.communityNone[community.show] || COPY.communityNone.reported;
  }
  function renderStops(stops) {
    $('[data-console-community-stops]').replaceChildren(...stops.map((b) => el('li', { class: 'console-ban' },
      el('div', {}, el('b', { text: b.player.name }), el('span', { class: 'console-sub', text: ` ${stopUntil(b.until)}, by ${b.by.name || 'an administrator'}` }),
        b.reason ? el('p', { class: 'console-reason', text: b.reason }) : null),
      el('button', { type: 'button', class: 'console-small', text: 'Lift', 'aria-label': `Let ${b.player.name} post again`, onclick: async () => {
        try {
          const r = await api.call('admin/community_unstop', { method: 'POST', body: { player: b.player.id } });
          say(r.text || 'Done.');
          renderStops(r.stopped || []);
          loadLog();
        } catch (err) { failed(err); }
      } }))));
    $('[data-console-community-stops-empty]').hidden = stops.length > 0;
  }
  async function loadCommunity() {
    let r;
    try { r = await api.call(`admin/community_posts?show=${community.show}`); } catch (err) { return failed(err); }
    community.list = r.posts || [];
    const rep = r.counts?.reported || 0;
    $('[data-console-community-reported]').textContent = rep ? String(rep) : '';
    $('[data-console-tab="community"]').setAttribute('aria-label', rep ? `Community, ${rep} reported` : 'Community');
    renderCommunity();
    renderStops(r.stopped || []);
  }
  function moderatePost(p, remove) {
    const run = async () => {
      const r = await api.call(remove ? 'admin/community_remove' : 'admin/community_restore', { method: 'POST', body: { post: p.id } });
      say(r.text || 'Done.');
      loadCommunity();
      loadLog();
    };
    if (!remove) return run().catch(failed);
    dialog(COPY.communityRemoveConfirm(p.first), [el('p', { class: 'console-quote', text: `${p.thread.title}\n\n${p.body || '(blank)'}` }), el('p', { class: 'console-sub', text: `${p.author.name}. ${COPY.communityRemoveNote(p.first)}` })], 'Remove', run, { danger: true });
  }
  async function threadSet(t, change) {
    try {
      const r = await api.call('admin/community_thread', { method: 'POST', body: { thread: t.id, ...change } });
      say(r.text || 'Done.');
      loadCommunity();
      loadLog();
    } catch (err) { failed(err); }
  }
  function stopPosting(who) {
    const days = el('select', { name: 'days' }, ...COMMUNITY_STOP_DAYS.map(([d, label]) => el('option', { value: String(d), ...(d === 3 ? { selected: true } : {}), text: label })));
    const reason = el('input', { type: 'text', name: 'reason', maxlength: '200', placeholder: 'The log keeps it' });
    dialog(COPY.communityStopTitle(who.name), [el('label', { text: 'How long' }, days), el('label', { text: 'Reason' }, reason), el('p', { class: 'console-sub', text: COPY.communityStopNote })], 'Stop posting', async () => {
      const r = await api.call('admin/community_stop', { method: 'POST', body: { player: who.id, days: Number(days.value), reason: reason.value } });
      say(r.text || 'Done.');
      renderStops(r.stopped || []);
      loadLog();
    }, { danger: true });
  }
  $('[data-console-community-filter]')?.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-show]');
    if (!b) return;
    community.show = b.dataset.show;
    for (const o of e.currentTarget.querySelectorAll('button[data-show]')) o.setAttribute('aria-pressed', String(o === b));
    loadCommunity();
  });

  // == Tabs ==
  const tablist = $('[data-console-tabs]');
  const tabs = [...tablist.querySelectorAll('[role="tab"]')];
  let tab = 'players';
  function showTab(id, focus = false) {
    tab = id;
    for (const t of tabs) {
      const on = t.dataset.consoleTab === id;
      t.setAttribute('aria-selected', String(on));
      t.tabIndex = on ? 0 : -1;
      if (on && focus) t.focus();
    }
    for (const p of root.querySelectorAll('[data-console-tabpanel]')) p.hidden = p.dataset.consoleTabpanel !== id;
    if (id === 'reports') loadTickets();
    if (id === 'builder') loadDrafts();
    if (id === 'credits') loadCredits();
    if (id === 'community') loadCommunity();
    if (id === 'boards') { loadBoards(); loadSnaps(); }
    if (id === 'chat' && !chat.loaded) loadChat();
    // Every tab has its address (the Moderation, Server, Analytics and Ledger modules load from their panel showing).
    go(id === 'reports' ? { tab: id, id: tickets.view === 'report' ? tickets.open : 0, q: tickets.q } : { tab: id });
    keepTabInView(tabs.find((t) => t.dataset.consoleTab === id));
  }
  /** On a phone the tabs are one row that scrolls sideways: the chosen one is scrolled into it (never the page). */
  function keepTabInView(t) {
    if (!t || tablist.scrollWidth <= tablist.clientWidth) return;
    const box = tablist.getBoundingClientRect();
    const r = t.getBoundingClientRect();
    if (r.left < box.left) tablist.scrollLeft -= box.left - r.left + 12;
    else if (r.right > box.right) tablist.scrollLeft += r.right - box.right + 12;
  }
  /** The address for a route: a new history entry, or the same one changed (a search as it is typed). */
  let routing = false;
  function go(route, { push = true, state = null } = {}) {
    if (routing) return;
    const url = consolePath(route);
    if (url === location.pathname + location.search && !location.hash) return;
    history[push ? 'pushState' : 'replaceState'](state, '', url);
  }
  tablist.addEventListener('click', (e) => { const t = e.target.closest('[role="tab"]'); if (t) showTab(t.dataset.consoleTab); });
  tablist.addEventListener('keydown', (e) => {
    const at = tabs.indexOf(e.target.closest('[role="tab"]'));
    if (at < 0) return;
    // The tabs are the rail's rows (aria-orientation vertical; a row on a phone): either arrow pair moves.
    const to = { ArrowDown: at + 1, ArrowUp: at - 1, ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: tabs.length - 1 }[e.key];
    if (to === undefined) return;
    e.preventDefault();
    showTab(tabs[(to + tabs.length) % tabs.length].dataset.consoleTab, true);
  });

  // == Builder ==
  const drafts = { list: [], idTouched: false };
  const draftForm = $('[data-console-newdraft]');
  function renderDrafts() {
    const list = $('[data-console-drafts]');
    if (!list) return;
    list.replaceChildren(...drafts.list.map((d) => el('li', { class: 'console-draft', 'data-draft': d.id },
      el('div', { class: 'console-draft-top' },
        el('a', { href: builderHref(d.id), class: 'console-draft-title' }, el('b', { text: d.title || d.id })),
        el('span', { class: 'console-sub', text: ` ${d.id}` })),
      el('span', { class: 'console-sub', text: draftWords(d, when) }),
      d.streets?.length ? el('ul', { class: 'console-draft-streets', 'aria-label': `Streets in ${d.title || d.id}` },
        ...d.streets.map((s) => el('li', {}, el('a', { href: builderHref(d.id, s.key), text: s.label || s.key })))) : null,
      el('div', { class: 'console-draft-acts' },
        el('a', { href: builderHref(d.id), class: 'console-small console-link-btn', text: 'Open' }),
        el('button', { type: 'button', class: 'console-small', onclick: () => archiveDraft(d) , text: 'Archive' })))));
    $('[data-console-drafts-empty]').hidden = drafts.list.length > 0;
    $('[data-console-drafts-count]').textContent = drafts.list.length ? String(drafts.list.length) : '';
  }
  async function loadDrafts() {
    if (!$('[data-console-drafts]')) return;
    let r;
    try { r = await api.call('admin/builder/drafts'); } catch (err) { return failed(err); }
    drafts.list = r.drafts || [];
    renderDrafts();
  }
  async function archiveDraft(d) {
    if (!globalThis.confirm?.(`Archive “${d.title || d.id}”? It leaves this list; nothing is deleted.`)) return;
    try {
      await api.call(`admin/builder/drafts/${encodeURIComponent(d.id)}`, { method: 'DELETE' });
      say(`Archived “${d.title || d.id}”.`);
      loadDrafts();
      loadLog();
    } catch (err) { failed(err); }
  }
  if (draftForm) {
    draftForm.title.addEventListener('input', () => { if (!drafts.idTouched) draftForm.id.value = draftIdFrom(draftForm.title.value); });
    draftForm.id.addEventListener('input', () => { drafts.idTouched = draftForm.id.value !== ''; });
    draftForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const title = draftForm.title.value.trim();
      const id = draftForm.id.value.trim();
      if (!draftIdOk(id)) { say('An id is 3 to 48 lowercase letters, digits and hyphens, starting with a letter.', 'bad'); draftForm.id.focus(); return; }
      try {
        await api.call('admin/builder/drafts', { method: 'POST', body: { id, title } });
        location.href = builderHref(id);
      } catch (err) { failed(err); }
    });
  }

  // == Reports ==
  // total: every ticket for the filter (the header's number); more: an older page waits (Show older).
  // q: the search (admin/tickets q, Austin 2026-11-24), '' for none; it stays in the hash (#reports?q=...).
  // view: 'list' or 'report' (the address names a report); where the list and the report stack (a phone, a
  // narrow window) they are two views, one at a time (Austin 2026-12-05: reading reports on a phone).
  const tickets = { list: [], counts: {}, status: 'all', credit: '', q: '', open: 0, thread: null, total: null, more: false, view: 'list' };
  function chip(status) {
    return el('span', { class: `console-chip console-chip-${status}`, text: TICKET_STATUS[status] || status });
  }
  function when(iso) {
    return iso ? new Date(iso).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
  }
  const STAR = 'M6 .8l1.6 3.4 3.7.5-2.7 2.6.7 3.7L6 9.2 2.7 11l.7-3.7L.7 4.7l3.7-.5z';
  /** A report's points on its row (creditMark): a gold star and the number, violet when its one item tested a Lab feature. */
  function creditPill(t) {
    const m = creditMark(t);
    if (!m) return null;
    const pill = el('span', { class: `console-pts is-${m.kind}`, title: m.label });
    if (m.kind === 'scored' || m.kind === 'lab') {
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('viewBox', '0 0 12 12');
      svg.setAttribute('aria-hidden', 'true');
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', STAR);
      svg.append(path);
      pill.append(svg);
    }
    pill.append(el('span', { 'aria-hidden': 'true', text: m.text }), m.note ? el('small', { 'aria-hidden': 'true', text: m.note }) : '', el('span', { class: 'console-sr', text: `${m.label}. ` }));
    return pill;
  }
  /** Text with the search marked (highlightParts): strings and <mark>s for el(). */
  function marked(text, q = tickets.q) {
    return highlightParts(text, q).map(([part, hit]) => (hit ? el('mark', { text: part }) : part));
  }
  function renderTickets() {
    const list = $('[data-console-tickets]');
    // A refresh (the poll, Back to the list) keeps the keyboard on the row it was on.
    const focused = list.contains(document.activeElement) ? document.activeElement.closest('[data-ticket]')?.dataset.ticket : '';
    list.replaceChildren(...tickets.list.map((t) => {
      const btn = el('button', { type: 'button', class: 'console-ticket', 'data-ticket': t.id, 'aria-current': t.id === tickets.open ? 'true' : null, onclick: () => openTicket(t.id),
        oncontextmenu: (e) => { e.preventDefault(); openReportMenu(t, btn, { x: e.clientX, y: e.clientY }); },
        onkeydown: (e) => { if ((e.shiftKey && e.key === 'F10') || e.key === 'ContextMenu') { e.preventDefault(); openReportMenu(t, btn, null); } } },
        el('span', { class: 'console-ticket-top' },
          t.unread ? el('span', { class: 'console-dot', title: 'Unread', 'aria-label': 'Unread' }) : null,
          el('b', {}, ...marked(t.subject || '(no words)'))),
        // The chips start the line under the title, so the title has the row's width (up to two lines).
        el('span', { class: 'console-sub console-ticket-meta' },
          chip(t.status),
          creditPill(t),
          draftChip(t) ? el('span', { class: `console-chip console-chip-draft-${draftChip(t).kind}`, text: draftChip(t).text }) : null,
          t.playerReport?.urgent ? el('span', { class: 'console-chip console-chip-urgent', text: 'URGENT SAFETY' }) : null,
          t.playerReport ? el('span', { class: 'console-chip console-chip-player', text: t.playerReport.source === 'im' ? 'IM report' : t.playerReport.source === 'group' ? 'Group report' : 'Player report' }) : null,
          `#${t.id} · `, ...marked(t.player.name), t.player.admin ? el('span', { class: 'console-tag', text: 'Admin' }) : null, ` · ${t.lastAuthor === 'admin' ? 'you replied' : 'they wrote'} ${when(t.lastMessageAt)}`),
        tickets.status === 'drafts' && t.draft ? el('span', { class: 'console-sub console-ticket-draft', text: t.draft.line }) : null,
        matchLine(t, tickets.q) ? el('span', { class: 'console-sub console-ticket-match' }, ...marked(matchLine(t, tickets.q))) : null);
      const more = el('button', { type: 'button', class: 'console-menu-btn console-ticket-menu', 'aria-haspopup': 'menu', 'aria-label': `Actions for report #${t.id}`, onclick: (e) => openReportMenu(t, e.currentTarget, null) }, '⋯');
      return el('li', { 'data-unread': t.unread ? '1' : null }, btn, more);
    }));
    if (focused) list.querySelector(`[data-ticket="${focused}"]`)?.focus({ preventScroll: true });
    $('[data-console-tickets-empty]').hidden = tickets.list.length > 0;
    $('[data-console-tickets-empty]').textContent = tickets.q ? 'No report matches that search.' : tickets.status === 'drafts' ? 'No reply is waiting for a release.' : 'No reports here.';
    const found = $('[data-console-ticket-search-status]');
    found.textContent = searchStatus({ q: tickets.q, total: tickets.total, shown: tickets.list.length, status: tickets.status });
    found.hidden = !found.textContent;
    const c = tickets.counts;
    $('[data-console-tickets-count]').textContent = reportsCount(tickets);
    $('[data-console-tickets-more]').hidden = !tickets.more;
    for (const k of ['drafts', 'open', 'working', 'answered', 'closed', 'unscored']) $(`[data-console-status-count="${k}"]`).textContent = c[k] ? String(c[k]) : '';
    $('[data-console-reports-unread]').textContent = c.unread ? String(c.unread) : '';
    $('[data-console-tab="reports"]').setAttribute('aria-label', c.unread ? `Reports, ${c.unread} unread` : 'Reports');
    renderSteps();
  }
  // older (Show older): the next page, offset = the rows loaded, added to the end. A refresh (the poll,
  // an action, the tab) asks again from the top for as many rows as are shown, so older pages stay put.
  let ticketsAsked = 0;
  async function loadTickets(older = false) {
    const ask = ++ticketsAsked;
    const status = tickets.status;
    const q = tickets.q;
    const credit = tickets.credit;
    const keep = older ? 0 : tickets.list.length;
    const rows = older ? tickets.list.slice() : [];
    let r;
    try {
      do {
        r = await api.call(`admin/tickets?${ticketsParams({ status, q, credit, offset: rows.length })}`);
        // A filter switch, a new search or a newer load since this one asked: its rows belong to another list.
        if (ask !== ticketsAsked || status !== tickets.status || q !== tickets.q || credit !== tickets.credit) return;
        const seen = new Set(rows.map((t) => t.id));
        const page = (r.tickets || []).filter((t) => !seen.has(t.id));
        rows.push(...page);
        if (!page.length || !Number.isFinite(r.total)) break;
      } while (r.more && rows.length < keep);
    } catch (err) { return failed(err); }
    tickets.list = rows;
    tickets.more = Boolean(r.more);
    tickets.total = Number.isFinite(r.total) ? r.total : null;
    tickets.counts = r.counts || {};
    const legacy = Number(r.legacy) || 0;
    $('[data-console-legacy]').hidden = legacy === 0;
    $('[data-console-legacy-text]').textContent = legacy === 1 ? '1 bug report from before tickets is not a ticket yet.' : `${legacy} bug reports from before tickets are not tickets yet.`;
    renderTickets();
  }
  $('[data-console-ticket-filter]').addEventListener('click', (e) => {
    const b = e.target.closest('button[data-status]');
    if (!b) return;
    tickets.status = b.dataset.status;
    for (const o of e.currentTarget.querySelectorAll('button')) o.setAttribute('aria-pressed', String(o === b));
    Object.assign(tickets, { list: [], more: false, total: null });
    loadTickets();
  });
  $('[data-console-credit-filter]').addEventListener('click', (e) => {
    const b = e.target.closest('button[data-credit]');
    if (!b) return;
    tickets.credit = b.dataset.credit;
    for (const o of e.currentTarget.querySelectorAll('button')) o.setAttribute('aria-pressed', String(o === b));
    Object.assign(tickets, { list: [], more: false, total: null });
    loadTickets();
  });
  // The search (Austin 2026-11-24): as you type, REPORT_SEARCH_MS after the last key; Enter at once.
  const ticketSearch = $('[data-console-ticket-search]');
  let searchTimer = 0;
  function setSearch(q, { hash = true, fill = false, load = true } = {}) {
    clearTimeout(searchTimer);
    const query = reportQuery(q);
    if (fill) ticketSearch.q.value = query;
    if (query === tickets.q) return;
    tickets.q = query;
    Object.assign(tickets, { list: [], more: false, total: null });
    if (hash) go({ tab: 'reports', q: query }, { push: false });
    if (load) loadTickets();
  }
  ticketSearch.q.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => setSearch(ticketSearch.q.value), REPORT_SEARCH_MS);
  });
  ticketSearch.addEventListener('submit', (e) => { e.preventDefault(); setSearch(ticketSearch.q.value); });

  $('[data-console-tickets-more]').addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    const had = tickets.list.length;
    btn.disabled = true;
    try { await loadTickets(true); } finally { btn.disabled = false; }
    // The keyboard goes on to the first row the page added (the button may have gone).
    if (tickets.list.length > had) $('[data-console-tickets]').children[had]?.querySelector('button')?.focus();
  });
  $('[data-console-migrate]').addEventListener('click', async (e) => {
    e.currentTarget.disabled = true;
    try {
      const r = await api.call('admin/tickets/migrate', { method: 'POST' });
      say(r.text || 'Done.');
      loadTickets();
      loadLog();
    } catch (err) { failed(err); } finally { e.currentTarget.disabled = false; }
  });
  function renderThread(r, focus = false) {
    // Another report: What the game knew starts folded again.
    if (r.ticket.id !== tickets.thread?.ticket?.id) $('[data-console-context]').open = false;
    tickets.thread = r;
    tickets.open = r.ticket.id;
    const t = r.ticket;
    $('[data-console-thread-empty]').hidden = true;
    $('[data-console-thread-body]').hidden = false;
    threadBar.hidden = false;
    delete threadBar.dataset.loading;
    $('[data-console-thread-subject]').textContent = t.subject || '(no words)';
    $('[data-console-thread-meta]').textContent = `#${t.id} from ${t.player.name}, ${when(t.createdAt)}`;
    const st = $('[data-console-thread-status]');
    st.className = `console-chip console-chip-${t.status}`;
    st.textContent = TICKET_STATUS[t.status] || t.status;
    $('[data-console-thread-close]').hidden = t.status === 'closed';
    $('[data-console-thread-reopen]').hidden = t.status !== 'closed';
    $('[data-console-thread-working]').hidden = t.status === 'closed' || t.status === 'working';
    $('[data-console-thread-unworking]').hidden = t.status !== 'working';
    const rows = contextRows(r.context);
    $('[data-console-context]').hidden = rows.length === 0;
    $('[data-console-context-list]').replaceChildren(...rows.flatMap(([k, v]) => [el('dt', { text: k }), el('dd', { text: v })]));
    renderReplyBox(r);
    renderPlayerReport(r.playerReport);
    renderAuctionReport(r.auctionReport);
    renderSlipReport(r.slipReport);
    const src = pictureSrc(r.picture);
    const fig = $('[data-console-picture]');
    const img = $('[data-console-picture-img]');
    fig.hidden = !src;
    fig.removeAttribute('data-failed');
    if (src) {
      $('[data-console-picture-link]').href = src;
      if (img.getAttribute('src') !== src) img.src = src;
      img.width = Number(r.picture.width) || 0;
      img.height = Number(r.picture.height) || 0;
    } else img.removeAttribute('src');
    // A report sent from the website (Support) carries the player's own picture, not the game at that moment.
    const fromWeb = r.context?.from === 'website';
    // A Snap report (src/SnapModeration.php) carries the Snap itself.
    const ofSnap = Boolean(r.playerReport?.snap);
    $('.console-picture-hint').textContent = ofSnap ? PICTURE_HINT.snap : fromWeb ? PICTURE_HINT.web : PICTURE_HINT.game;
    img.alt = ofSnap ? PICTURE_HINT.snapAlt : fromWeb ? PICTURE_HINT.webAlt : PICTURE_HINT.gameAlt;
    $('[data-console-messages]').replaceChildren(...(r.messages || []).map((m) => el('li', { class: `console-msg console-msg-${m.author}` },
      el('p', { class: 'console-msg-who' }, el('b', { text: m.author === 'admin' ? 'Administrator' : t.player.name }), el('time', { datetime: m.at, text: ` ${messageWhen(m, when)}`, title: m.edited ? `Edited ${when(m.edited)}` : null })),
      linkedBody(m.body),
      replyPictures(m),
      replyFiles(m),
      messageContext(m),
      messageHistory(m, when),
      reactionRow(t.id, m))));
    const msgs = $('[data-console-messages]');
    msgs.scrollTop = msgs.scrollHeight;
    // Read now: its row loses the dot.
    const row = tickets.list.find((x) => x.id === t.id);
    if (row && row.unread) { row.unread = false; tickets.counts.unread = Math.max(0, (tickets.counts.unread || 1) - 1); }
    if (row) Object.assign(row, { status: t.status, lastAuthor: t.lastAuthor, lastMessageAt: t.lastMessageAt });
    renderTickets();
    if (focus) $('[data-console-thread-subject]').focus();
  }
  /** G872: a player report's reported player and the public chat lines that came with it (their own lines marked). */
  function renderPlayerReport(rep) {
    const box = $('[data-console-player-report]');
    box.hidden = !rep;
    if (!rep) return;
    const kindLabel = rep.snap ? 'Snap report' : rep.source === 'im' ? 'IM safety report' : rep.source === 'group' ? 'Group chat report' : 'Player report';
    $('[data-console-player-report-title]').textContent = `${rep.urgent ? '[URGENT SAFETY] ' : ''}${kindLabel}: ${rep.reported?.name || ''}`;
    $('[data-console-player-report-note]').textContent = playerReportNote(rep);
    renderReportSnap(rep);
    const clock = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '');
    $('[data-console-player-report-lines]').replaceChildren(...(rep.lines || []).map((l) => el('li', { class: 'console-report-line', 'data-theirs': l.reported ? '1' : null, 'data-deleted': l.deleted ? '1' : null },
      el('time', { datetime: l.at, text: clock(l.at) }),
      el('span', { class: 'console-report-place', text: l.place }),
      el('b', { text: l.name }),
      el('span', { class: 'console-report-text', text: l.text }),
      l.shown ? el('span', { class: 'console-sub', text: ` (shown as “${l.shown}”)` }) : null,
      l.deleted ? el('span', { class: 'console-sub', text: ' (deleted since)' }) : null,
      Array.isArray(l.revisions) && l.revisions.length ? el('span', { class: 'console-sub', text: ` [earlier: ${l.revisions.map((rv) => `“${rv.text}”`).join(' → ')}]` }) : null)));
  }
  /** calls1203: a reported Auction House listing as it is now, with Take down right there (src/AdminAuctions.php). */
  function renderAuctionReport(a) {
    const box = $('[data-console-auction-report]');
    if (!box) return;
    box.hidden = !a;
    if (!a) return box.replaceChildren();
    box.replaceChildren(
      el('h3', { text: `Auction House listing: ${a.seller?.name || ''}, ${a.cost} currants` }),
      el('p', { class: 'console-quote', text: auctionReportWords(a) }),
      el('p', { class: 'console-sub', text: `${a.item ? `The slip is written by ${a.seller?.name || 'its seller'}` : `Written by ${a.remake ? 'the remake' : a.author?.name || 'nobody (blank)'}`}. ${auctionReportStatus(a)}` }),
      auctionTakeDownable(a) ? el('button', { type: 'button', class: 'console-small console-danger', 'data-console-auction-takedown': a.id, text: 'Take down', 'aria-label': `Take down ${a.seller?.name || 'the seller'}'s listing of “${a.item || a.title || 'untitled'}”`, onclick: () => takeDownAuction(a) }) : null);
  }
  /** I845: a reported slip on a shop box, the words there now, with Take off right there (src/BoxSlips.php). */
  function renderSlipReport(s) {
    const box = $('[data-console-slip-report]');
    if (!box) return;
    box.hidden = !s;
    if (!s) return box.replaceChildren();
    const who = s.seller?.name || '';
    box.replaceChildren(
      el('h3', { text: s.slip ? `The slip on the box now: ${who}, ${s.item}` : 'There is no slip on that box now' }),
      s.slip ? el('p', { class: 'console-quote', text: s.slip }) : el('p', { class: 'console-sub', text: 'It sold out, or its seller took the slip off. The report above has the words.' }),
      s.slip ? el('button', { type: 'button', class: 'console-small console-danger', 'data-console-slip-remove': '', text: 'Take off', 'aria-label': `Take ${who}'s slip off the box`, onclick: () => takeOffSlip(s) }) : null);
  }
  function takeOffSlip(s) {
    dialog(COPY.slipTakeOffConfirm(s.seller?.name || 'the seller'), [el('p', { class: 'console-quote', text: s.slip }), el('p', { class: 'console-sub', text: COPY.slipTakeOffNote })], 'Take off', async () => {
      const r = await api.call('admin/slip_remove', { method: 'POST', body: { ticket: tickets.open, slip: s.slip } });
      say(r.text || 'Taken off.', 'ok');
      openTicket(tickets.open, false);
      loadLog();
    }, { danger: true });
  }
  /** Take down a reported listing: outward-facing, so a confirm step first. */
  function takeDownAuction(a) {
    const seller = a.seller?.name || 'the seller';
    dialog(COPY.auctionTakeDownConfirm(seller), [el('p', { class: 'console-quote', text: auctionReportWords(a) }), el('p', { class: 'console-sub', text: COPY.auctionTakeDownNote(seller, a.item) })], 'Take down', async () => {
      const r = await api.call('admin/auction_takedown', { method: 'POST', body: { id: a.id } });
      say(r.text || 'Taken down.', 'ok');
      openTicket(tickets.open, false);
      loadLog();
    }, { danger: true });
  }
  /** A Snap report's Snap as it is now, with Hide (or Show again) right there (src/SnapModeration.php). */
  function renderReportSnap(rep) {
    const box = $('[data-console-player-report-snap]');
    if (!box) return;
    const snap = rep?.snap;
    box.hidden = !snap;
    if (!snap) return box.replaceChildren();
    const act = snapAction(snap);
    const owner = rep.reported?.name || 'the player';
    box.replaceChildren(
      el('span', { text: `Snap ${snap.id}: ${snapStatus(snap)}. ` }),
      snap.page ? el('a', { href: snap.page, target: '_blank', rel: 'noopener', text: 'Its page' }) : null,
      act ? el('button', { type: 'button', class: act.hidden ? 'console-small console-danger' : 'console-small', 'data-console-snap-act': String(snap.id), text: act.label, onclick: () => setSnapHidden({ ...snap, owner: { id: rep.reported?.id, name: owner } }, act.hidden, () => openTicket(tickets.open, false)) }) : null);
  }
  /** The pictures a player's message carries (G791; up to 30, wrapping in rows), under its words; a click opens one in the popup, Cmd-click in a tab. */
  function replyPictures(m) {
    const list = messagePictures(m);
    if (!list.length) return null;
    return el('div', { class: 'console-msg-pictures' }, ...list.map((p, i) => {
      const src = pictureSrc(p);
      const width = Number(p.width) || null;
      const height = Number(p.height) || null;
      const a = el('a', { class: 'console-msg-picture', href: src, target: '_blank', rel: 'noopener', 'aria-label': `Open picture ${i + 1} of ${list.length} with this message full size`, 'data-console-msg-picture': '' },
        el('img', { src, alt: `Picture ${i + 1} the player sent with this message`, width, height, loading: 'lazy' }));
      a.addEventListener('click', (e) => {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        openPicture(src, width, height);
      });
      return a;
    }));
  }
  /**
   * What the game knew when this message was written (#1000 follow-up): its device line, opening to every row.
   * None for an administrator's message or one from before 2026-12-06 that is not the report's first.
   */
  function messageContext(m) {
    const rows = contextRows(m?.context);
    if (!rows.length) return null;
    return el('details', { class: 'console-context console-msg-context', 'data-console-msg-context': '' },
      el('summary', { text: messageDeviceLine(m.context) || 'What the game knew' }),
      el('dl', {}, ...rows.flatMap(([k, v]) => [el('dt', { text: k }), el('dd', { text: v })])));
  }
  /** The text files a player added on the website (Support), as downloads under the words. */
  function replyFiles(m) {
    const list = messageFiles(m);
    if (!list.length) return null;
    return el('ul', { class: 'console-msg-files' }, ...list.map((f) => el('li', {},
      el('a', { href: f.url, download: f.name, 'data-console-msg-file': '' }, f.name),
      el('span', { class: 'console-sub', text: ` ${fileSize(f.bytes)}` }))));
  }
  // == Reactions on a message (Austin 2026-11-18): the chat's set, the boards' chips and reactPicker ==
  const reactions = reactionSet(root.dataset.reactions);
  const reactionDef = (key) => reactions.find((r) => r.key === key) || null;
  function reactionGlyph(def) {
    return def.art ? el('span', { class: `cchip-art cchip-${def.key}`, 'aria-hidden': 'true' }) : el('span', { class: 'cchip-glyph', 'aria-hidden': 'true', text: def.glyph });
  }
  /** A message's chips (yours pressed, who in the tip) and React, which opens the set. */
  function reactionRow(ticketId, m) {
    if (!reactions.length || !(Number(m?.id) > 0)) return null;
    const box = el('div', { class: 'console-msg-reactions', 'data-console-reactions': m.id, 'data-ticket': ticketId });
    fillReactions(box, m.reactions);
    return box;
  }
  function fillReactions(box, list) {
    const chips = [];
    for (const r of Array.isArray(list) ? list : []) {
      const def = reactionDef(r?.e);
      if (!def || !Array.isArray(r.by) || !r.by.length) continue;
      const tip = reactionTip(def, r.by);
      chips.push(el('button', { type: 'button', class: 'cchip', 'data-react': def.key, 'aria-pressed': r.mine ? 'true' : 'false', title: tip, 'aria-label': `${def.glyph || def.label} ${r.by.length}, ${tip}` }, reactionGlyph(def), el('span', { text: String(r.by.length) })));
    }
    const add = el('button', { type: 'button', class: 'console-react-add', 'data-console-react-open': '', 'aria-haspopup': 'true', 'aria-expanded': 'false', 'aria-label': 'React to this message', title: 'React' }, el('span', { class: 'console-react-add-face', 'aria-hidden': 'true', text: '☺' }), el('span', { 'aria-hidden': 'true', text: '+' }));
    box.replaceChildren(...chips, add);
    box.toggleAttribute('data-empty', chips.length === 0);
  }
  async function react(box, key, on) {
    const ticket = Number(box.dataset.ticket);
    const message = Number(box.dataset.consoleReactions);
    try {
      const r = await api.call(`admin/tickets/${ticket}/messages/${message}/reactions`, { method: 'POST', body: { e: key, on } });
      if (!box.isConnected) return;
      fillReactions(box, r.reactions);
      const m = tickets.thread?.messages?.find((x) => x.id === message);
      if (m) m.reactions = r.reactions;
    } catch (err) { failed(err); }
  }
  let reactPicker = null;
  let pickerFor = null;
  function closePicker(back = false) {
    if (!reactPicker || reactPicker.hidden) return;
    reactPicker.hidden = true;
    const opener = pickerFor?.querySelector('[data-console-react-open]');
    opener?.setAttribute('aria-expanded', 'false');
    if (back && opener?.isConnected) opener.focus();
    pickerFor = null;
  }
  function openPicker(box, opener) {
    if (!reactPicker) {
      reactPicker = el('div', { class: 'cpicker console-react-picker', role: 'group', 'aria-label': 'Add a reaction', 'data-console-picker': '' });
      for (const def of reactions) reactPicker.append(el('button', { type: 'button', 'data-pick': def.key, title: def.label, 'aria-label': def.label }, def.art ? reactionGlyph(def) : document.createTextNode(def.glyph)));
      reactPicker.hidden = true;
      document.body.append(reactPicker);
      reactPicker.addEventListener('click', (e) => {
        const b = e.target.closest('[data-pick]');
        if (!b || !pickerFor) return;
        const at = pickerFor;
        closePicker(true);
        react(at, b.dataset.pick, b.getAttribute('aria-pressed') !== 'true');
      });
      reactPicker.addEventListener('keydown', (e) => {
        const items = [...reactPicker.querySelectorAll('button')];
        const at = items.indexOf(document.activeElement);
        if (e.key === 'Escape') { e.preventDefault(); closePicker(true); return; }
        // The boards' grid (community.css .cpicker): Up and Down move a row, as the game's picker.
        const top = items[0]?.offsetTop ?? 0;
        const to = pickerStep(at, e.key, items.length, items.filter((b) => b.offsetTop === top).length);
        if (to >= 0) { e.preventDefault(); items[to].focus(); }
      });
      document.addEventListener('pointerdown', (e) => {
        if (reactPicker.hidden || reactPicker.contains(e.target) || e.target.closest?.('[data-console-react-open]')) return;
        closePicker();
      });
    }
    pickerFor = box;
    for (const b of reactPicker.querySelectorAll('[data-pick]')) b.setAttribute('aria-pressed', String(box.querySelector(`[data-react="${b.dataset.pick}"]`)?.getAttribute('aria-pressed') === 'true'));
    reactPicker.hidden = false;
    const r = opener.getBoundingClientRect();
    const w = reactPicker.offsetWidth;
    reactPicker.style.left = `${Math.max(8, Math.min(window.scrollX + r.left, window.scrollX + document.documentElement.clientWidth - w - 8))}px`;
    reactPicker.style.top = `${window.scrollY + r.bottom + 6}px`;
    opener.setAttribute('aria-expanded', 'true');
    reactPicker.querySelector('button')?.focus();
  }
  $('[data-console-messages]').addEventListener('click', (e) => {
    const box = e.target.closest('[data-console-reactions]');
    if (!box) return;
    const chip = e.target.closest('button[data-react]');
    if (chip) return void react(box, chip.dataset.react, chip.getAttribute('aria-pressed') !== 'true');
    const open = e.target.closest('[data-console-react-open]');
    if (open) return void (pickerFor === box && !reactPicker?.hidden ? closePicker() : openPicker(box, open));
  });
  async function openTicket(id, focus = true, { push = true } = {}) {
    // From the list's view, the entry says so: Back (the bar's or the browser's) goes back to it.
    go({ tab: 'reports', id }, { push, state: push ? (tickets.view === 'list' ? { list: true } : null) : history.state });
    if (id !== tickets.open && stacked()) {
      // One view at a time: the old report never shows while this one loads.
      $('[data-console-thread-body]').hidden = true;
      const empty = $('[data-console-thread-empty]');
      empty.hidden = false;
      empty.textContent = `Opening report #${id}…`;
      threadBar.hidden = false;
      threadBar.dataset.loading = '';
    }
    const turned = tickets.view !== 'report';
    showView('report');
    try {
      renderThread(await api.call(`admin/tickets/${id}`), focus);
      // The report came in after the view turned: its top again, now that it has its height.
      if (turned && stacked() && tickets.view === 'report') threadToTop(true);
    } catch (err) {
      if (!$('[data-console-thread-empty]').hidden) $('[data-console-thread-empty]').textContent = err?.message || COPY.failed;
      return failed(err);
    }
    loadCredit(id);
  }

  // == The list and the report as two views (Austin 2026-12-05: "Reading the reports on my phone is cumbersome") ==
  // Where they stack (900 px and under, console.css) the list and the open report take turns: a row opens its
  // report at the top, and Back (the bar's, or the browser's) shows the list again where it was, with its filter
  // and search. Wider, both stay side by side and only the address changes. Previous and Next step through the
  // list as filtered and searched, Show older's pages included, replacing the address so Back is still the list.
  const reportsPanel = $('[data-console-tabpanel="reports"]');
  const threadBar = $('[data-console-thread-bar]');
  const threadBox = $('[data-console-thread]');
  const stackedQuery = globalThis.matchMedia?.('(max-width: 900px)');
  const stacked = () => Boolean(stackedQuery?.matches);
  const listAt = { page: 0, pane: 0 };
  const consoleBody = () => root.querySelector('.console-body');
  function showView(view) {
    if (tickets.view === view) return;
    if (view === 'report') Object.assign(listAt, { page: scrollY, pane: consoleBody()?.scrollTop || 0 });
    tickets.view = view;
    reportsPanel.dataset.consoleView = view;
    if (!stacked()) return;
    if (view === 'report') return threadToTop(true);
    scrollTo(0, listAt.page);
    if (consoleBody()) consoleBody().scrollTop = listAt.pane;
    // The keyboard goes back to the report's row (the scroll stays where the list was).
    $(`[data-console-tickets] [data-ticket="${tickets.open}"]`)?.focus({ preventScroll: true });
  }
  /** The report's top in view: always where the views take turns, else only when it has scrolled away above. */
  function threadToTop(always = false) {
    const top = threadBox.getBoundingClientRect().top;
    const limit = Math.max(0, consoleBody()?.getBoundingClientRect().top || 0);
    if (always || top < limit - 1) threadBox.scrollIntoView({ block: 'start' });
  }
  function backToList() {
    if (history.state?.list) return void history.back();
    go({ tab: 'reports', q: tickets.q }, { push: false });
    showView('list');
  }
  /** Where the open report is in the list: Previous, Next and "3 of 20". */
  const listIds = () => tickets.list.map((x) => x.id);
  function renderSteps() {
    $('[data-console-thread-prev]').disabled = !reportStep(listIds(), tickets.open, -1, tickets.more);
    $('[data-console-thread-next]').disabled = !reportStep(listIds(), tickets.open, 1, tickets.more);
    $('[data-console-thread-pos]').textContent = reportPosition(listIds(), tickets.open, tickets.total);
  }
  let stepping = false;
  async function step(by) {
    if (stepping) return;
    stepping = true;
    try {
      let to = reportStep(listIds(), tickets.open, by, tickets.more);
      if (to?.load) { await loadTickets(true); to = reportStep(listIds(), tickets.open, by); }
      if (!to?.id) return;
      await openTicket(to.id, false, { push: false });
      threadToTop(stacked());
    } finally { stepping = false; renderSteps(); }
  }
  $('[data-console-thread-back]').addEventListener('click', backToList);
  $('[data-console-thread-prev]').addEventListener('click', () => step(-1));
  $('[data-console-thread-next]').addEventListener('click', () => step(1));

  // == A report's menu (Austin 2026-11-24): the list's rows and the open report, through showMenu ==
  function openReportMenu(t, opener, at) {
    showMenu({ label: `Actions for report #${t.id}`, head: `#${t.id} ${t.subject || '(no words)'}`, entries: reportMenuFor(t, { open: tickets.open === t.id }), opener, at, onPick: (id) => reportPick(id, t, opener, at) });
  }
  /** Working on it, Close, Reopen from a menu: the open report's own routes, no email. */
  async function reportStatus(t, path, body) {
    const r = await api.call(`admin/tickets/${t.id}/${path}`, { method: 'POST', ...(body ? { body } : {}) });
    if (tickets.open === t.id) renderThread(r);
    say(`#${t.id}: ${r.text || 'Done.'}`);
    loadTickets();
    loadLog();
  }
  /** Opens a report when it is not the one shown, then runs then(). */
  async function withOpen(t, then) {
    if (tickets.open !== t.id) await openTicket(t.id, false);
    if (tickets.open === t.id) then();
  }
  function reportPick(kind, t, opener, at) {
    const go = (p) => p.catch(failed);
    if (kind === 'open') go(openTicket(t.id));
    // Reply opens the reply box, with Don't email as it stands: the email goes only from Send reply.
    else if (kind === 'reply') go(withOpen(t, () => { reply.scrollIntoView({ block: 'nearest' }); reply.message.focus(); }));
    else if (kind === 'working' || kind === 'unworking') go(reportStatus(t, 'working', { working: kind === 'working' }));
    else if (kind === 'close' || kind === 'reopen') go(reportStatus(t, kind));
    else if (kind === 'credit') {
      go(withOpen(t, () => {
        creditBox.scrollIntoView({ block: 'nearest' });
        startScoring();
      }));
    } else if (kind === 'player') openMenu({ id: t.player.id, name: t.player.name, admin: Boolean(t.player.admin) }, opener?.isConnected ? opener : $('[data-console-tickets]'), at);
    else if (kind === 'copy') {
      const link = reportLink(t.id, location.origin);
      const copied = globalThis.navigator?.clipboard?.writeText?.(link);
      if (copied) copied.then(() => say(`Copied the link to #${t.id}.`), () => say(link));
      else say(link);
    } else if (kind === 'read') {
      // Opening a report is what marks it read (GET admin/tickets/<id>); the one shown stays.
      go(api.call(`admin/tickets/${t.id}`).then(() => {
        const row = tickets.list.find((x) => x.id === t.id);
        if (row?.unread) { row.unread = false; tickets.counts.unread = Math.max(0, (tickets.counts.unread || 1) - 1); }
        renderTickets();
      }));
    }
  }
  {
    const head = $('[data-console-thread-body] .console-thread-head');
    const more = $('[data-console-thread-menu]');
    const shown = () => tickets.thread?.ticket || null;
    more.addEventListener('click', () => { if (shown()) openReportMenu(shown(), more, null); });
    head.addEventListener('contextmenu', (e) => {
      if (!shown() || e.target.closest('a, input, textarea')) return;
      e.preventDefault();
      openReportMenu(shown(), more, { x: e.clientX, y: e.clientY });
    });
    head.addEventListener('keydown', (e) => {
      if (!shown() || !((e.shiftKey && e.key === 'F10') || e.key === 'ContextMenu')) return;
      e.preventDefault();
      openReportMenu(shown(), more, null);
    });
  }

  // == A report's credit (src/AdminReportCredits.php) ==
  // Under the report's title (Austin 2026-12-30: "add the credit scoring more directly on the reporting
  // screen"): its points, then the things in it, each scored on its own. One is open for a change at a time.
  const creditBox = $('[data-console-credit]');
  // answer: the GET's; edit: the item being changed (its id, 'new', or null); busy: a save is on its way.
  const credit = { id: 0, answer: null, edit: null, busy: false };
  const creditTile = (text, cls = '') => el('span', { class: `console-credit-n${cls}`, 'aria-hidden': 'true', text });

  /** The form for one item: its kind (a press each), a line, the version, Lab tested, whether the player reads the line. */
  function creditItemForm(item) {
    const isNew = !item;
    const first = isNew && !credit.answer.items.length;
    // #1551: a first score pre-ticks Lab tested from the report's context (labSuggested, a hint the player
    // could have written), so Austin sees the tick and confirms or clears it by saving; an item keeps its own.
    const lab = el('input', { type: 'checkbox', name: 'lab_tested', checked: isNew ? first && credit.answer.labSuggested === true : item.labTested === true });
    const shown = el('input', { type: 'checkbox', name: 'shown', checked: isNew || !item.kind || item.shown === true });
    const reason = el('input', { type: 'text', name: 'reason', maxlength: 200, required: true, autocomplete: 'off', 'aria-label': 'What it led to', placeholder: 'One plain line: what it led to', value: item?.reason || '' });
    const refs = el('input', { type: 'text', name: 'refs', maxlength: 800, autocomplete: 'off', spellcheck: 'false', 'aria-label': 'Version', placeholder: 'v0.131.0', value: (item?.refs || []).join(', ') });
    let kind = item?.kind || '';
    const save = el('button', { type: 'submit', class: 'console-primary', 'data-console-credit-save': '' });
    const pointsOf = (k) => (item?.kind === k ? item.points : CREDIT_KINDS[k]);
    const kinds = Object.keys(CREDIT_KINDS).reverse().map((k) => el('button', { type: 'button', 'data-kind': k, 'aria-pressed': 'false', onclick: () => { kind = kind === k ? '' : k; draw(); } },
      el('span', { text: CREDIT_SHORT[k] }), el('b', { text: String(pointsOf(k)) })));
    const draw = () => {
      for (const b of kinds) b.setAttribute('aria-pressed', String(b.dataset.kind === kind));
      const worth = kind ? creditWorth({ points: pointsOf(kind), labTested: lab.checked }) : 0;
      save.textContent = !kind ? 'Save for later' : worth ? `Save +${worth}` : 'Save, no points';
    };
    lab.addEventListener('change', draw);
    draw();
    const form = el('form', { class: 'console-credit-form', 'data-console-credit-form': '', onsubmit: (e) => {
      e.preventDefault();
      if (!reason.value.trim()) { reason.focus(); return; }
      sendCredit(isNew ? 'POST' : 'PUT', isNew ? '' : `/${item.id}`, creditItemBody({ kind, reason: reason.value, refs: refs.value, labTested: lab.checked, shown: shown.checked, was: item }));
    }, onkeydown: (e) => { if (e.key === 'Escape' && !first) { e.preventDefault(); e.stopPropagation(); editCredit(null); } } },
    el('div', { class: 'console-credit-kinds', role: 'group', 'aria-label': 'What it led to' }, ...kinds),
    el('div', { class: 'console-credit-line' }, reason, refs),
    el('div', { class: 'console-credit-checks' },
      el('label', { class: 'console-check' }, lab, ` Tested a Lab feature, +${CREDIT_LAB_BONUS}`),
      el('label', { class: 'console-check' }, shown, ' The player reads this line')),
    el('div', { class: 'console-credit-foot' },
      isNew ? null : el('button', { type: 'button', class: 'console-small', 'data-console-credit-remove': '', onclick: () => sendCredit('DELETE', `/${item.id}`) }, 'Remove'),
      first ? null : el('button', { type: 'button', class: 'console-small', onclick: () => editCredit(null) }, 'Cancel'),
      save));
    return form;
  }
  function creditRow(item) {
    if (credit.edit === item.id) return el('li', { class: 'is-edit' }, creditItemForm(item));
    const worth = creditWorth(item);
    const words = CREDIT_WORDS[item.kind] || item.kind;
    const about = [item.reason, ...item.refs, item.labTested && worth ? 'Lab tested' : '', item.by === 'agent' ? 'by the agent' : ''].filter(Boolean).join(' · ');
    return el('li', { 'data-item': item.id },
      creditTile(item.kind ? (worth ? `+${worth}` : '0') : '?', item.kind && worth ? (item.labTested ? ' is-lab' : '') : ' is-none'),
      el('span', { class: 'console-credit-what' }, el('b', { text: item.kind ? words : 'Not scored yet' }), item.kind ? el('span', { class: 'console-sr', text: `, ${worth === 1 ? '1 point' : `${worth} points`}. ` }) : null, el('span', { class: 'console-sub', text: about, title: item.at ? when(item.at) : null })),
      el('button', { type: 'button', class: 'console-credit-edit', 'aria-label': `${item.kind ? 'Change' : 'Score'}: ${item.reason}`, onclick: () => editCredit(item.id) }, item.kind ? 'Change' : 'Score'));
  }
  function renderCredit() {
    const r = credit.answer;
    creditBox.hidden = !r;
    if (!r) { creditBox.replaceChildren(); return; }
    const tally = creditTally(r.items);
    const lab = r.items.some((i) => i.labTested && i.points > 0);
    const n = r.total || { points: 0, reports: 0 };
    const who = r.ticket.player.name;
    const total = n.points ? `${who} has ${n.points === 1 ? '1 point' : `${n.points} points`} from ${n.reports === 1 ? '1 report' : `${n.reports} reports`}.` : `${who} has no points yet.`;
    creditBox.replaceChildren(
      el('div', { class: 'console-credit-top' },
        creditTile(tally.scored ? (tally.points ? `+${tally.points}` : '0') : '?', ` is-big${tally.points ? (lab && r.items.length === 1 ? ' is-lab' : '') : ' is-none'}`),
        el('span', { class: 'console-credit-what' }, el('b', { 'data-console-credit-summary': '', text: tally.line }), el('span', { class: 'console-sub', text: total }))),
      r.items.length ? el('ul', { class: 'console-credit-items' }, ...r.items.map(creditRow)) : '',
      credit.edit === 'new' ? el('div', { class: 'is-edit' }, creditItemForm(null))
        : el('button', { type: 'button', class: 'console-credit-add', 'data-console-credit-add': '', onclick: () => editCredit('new') }, r.items.length ? 'Add an item' : 'Score it'));
  }
  /** Opens an item's form (or 'new'), or closes it; the keyboard goes in with it and comes back out to the same place. */
  function editCredit(id) {
    const from = credit.edit;
    credit.edit = id;
    renderCredit();
    const to = id !== null ? creditBox.querySelector('.console-credit-form [aria-pressed="true"], .console-credit-form [data-kind]')
      : creditBox.querySelector(`[data-item="${from}"] .console-credit-edit`) || creditBox.querySelector('[data-console-credit-add]');
    to?.focus({ preventScroll: true });
  }
  /** Score, from a report's menu: the first item waiting, else a new one. */
  function startScoring() {
    if (!credit.answer) return;
    editCredit(credit.answer.items.find((i) => !i.kind)?.id ?? 'new');
  }
  function takeCredit(r) {
    credit.answer = r;
    // A finished report nobody has scored opens ready to score.
    credit.edit = !r.items.length && ['answered', 'closed'].includes(r.ticket.status) ? 'new' : null;
    renderCredit();
  }
  async function sendCredit(method, item, body) {
    if (credit.busy || !credit.id) return;
    const id = credit.id;
    credit.busy = true;
    creditBox.setAttribute('aria-busy', 'true');
    try {
      const r = await api.call(`admin/tickets/${id}/credit/items${item}`, { method, ...(body ? { body } : {}) });
      if (credit.id === id) { takeCredit(r); creditBox.querySelector('[data-console-credit-add], .console-credit-form [data-kind]')?.focus({ preventScroll: true }); }
      say(r.text || 'Scored.');
      loadTickets();
      loadLog();
      if (tab === 'credits') loadCredits(); else loadCreditCounts();
    } catch (err) { failed(err); } finally { credit.busy = false; creditBox.removeAttribute('aria-busy'); }
  }
  async function loadCredit(id) {
    if (credit.id !== id) { Object.assign(credit, { id, answer: null, edit: null }); renderCredit(); }
    try {
      const r = await api.call(`admin/tickets/${id}/credit`);
      if (credit.id === id) takeCredit(r);
    } catch (err) { failed(err); }
  }

  // == Credits tab ==
  const credits = { loaded: false };
  function creditsUnscored(n) {
    $('[data-console-credits-unscored]').textContent = n ? String(n) : '';
    $('[data-console-tab="credits"]').setAttribute('aria-label', n ? `Credits, ${n} not scored yet` : 'Credits');
  }
  function openReport(id) {
    showTab('reports');
    openTicket(id);
  }
  async function loadCreditCounts() {
    try { creditsUnscored((await api.call('admin/credits')).unscored?.length || 0); } catch { /* the tab says what went wrong */ }
  }
  async function loadCredits() {
    let r;
    try { r = await api.call('admin/credits'); } catch (err) { return failed(err); }
    credits.loaded = true;
    const list = r.credits || [];
    const table = $('[data-console-credits]');
    table.hidden = list.length === 0;
    $('[data-console-credits-empty]').hidden = list.length > 0;
    $('[data-console-credits-count]').textContent = list.length ? String(list.length) : '';
    table.tBodies[0].replaceChildren(...list.map((c) => {
      const tr = el('tr', { tabindex: '0', 'data-ticket': c.ticket, onclick: () => openReport(c.ticket), onkeydown: (e) => { if (e.key === 'Enter') openReport(c.ticket); } },
        el('td', {}, el('b', { text: `#${c.ticket} ` }), document.createTextNode(c.subject || '(no words)')),
        el('td', {}, c.player?.name || '', c.player?.admin ? el('span', { class: 'console-tag', text: 'Admin', title: COPY.adminReport }) : null),
        el('td', { class: 'console-num', text: String(creditWorth(c)), title: creditWorth(c) !== c.points ? `${c.points} + ${creditWorth(c) - c.points} Lab tested` : null }),
        // Each thing in the report on its own line (Austin 2026-12-30).
        el('td', {}, ...(c.items?.length ? c.items : [c]).map((i) => el('div', {}, el('span', { class: 'console-chip', text: i.kind ? CREDIT_WORDS[i.kind] || i.kind : 'Not scored yet' }), document.createTextNode(` ${i.reason}`), i.by === 'agent' ? el('span', { class: 'console-sub', text: ' (agent)' }) : null))));
      return tr;
    }));
    const board = r.board || [];
    $('[data-console-board]').replaceChildren(...board.map((b, i) => el('li', { class: 'console-boardrow' },
      el('span', { class: 'console-num console-sub', text: `${i + 1}.` }),
      el('b', { text: b.player?.name || '' }),
      el('span', { class: 'console-sub', text: `${b.points} ${b.points === 1 ? 'point' : 'points'}, ${b.reports} ${b.reports === 1 ? 'report' : 'reports'}` }))));
    $('[data-console-board-empty]').hidden = board.length > 0;
    const unscored = r.unscored || [];
    // The team's own reports (player.admin) are listed and can be scored, marked Admin: they never reach a board.
    $('[data-console-unscored]').replaceChildren(...unscored.map((t) => el('li', { 'data-admin': t.player?.admin ? '' : null },
      el('button', { type: 'button', class: 'console-ticket', onclick: () => openReport(t.id) },
        el('span', { class: 'console-ticket-top' }, el('b', { text: `#${t.id} ${t.subject || '(no words)'}` }), el('span', { class: `console-chip console-chip-${t.status}`, text: TICKET_STATUS[t.status] || t.status })),
        el('span', { class: 'console-sub' }, `${t.player?.name || ''}`, t.player?.admin ? el('span', { class: 'console-tag', text: 'Admin', title: COPY.adminReport }) : null, ` · ${when(t.createdAt)}`)))));
    $('[data-console-unscored-empty]').hidden = unscored.length > 0;
    $('[data-console-unscored-count]').textContent = unscored.length ? String(unscored.length) : '';
    creditsUnscored(unscored.length);
  }
  const reply = $('[data-console-reply]');
  const replyCount = $('[data-console-reply-count]');
  reply.message.addEventListener('input', () => countReply());
  const replySend = $('[data-console-reply-send]');
  const noEmail = $('[data-console-reply-noemail]');
  const replyWords = () => {
    const w = replyFormWords(noEmail.checked);
    replySend.textContent = box.draft ? draftWordsFor({ ...box.draft, email: !noEmail.checked }).send : w.send;
    reply.message.placeholder = w.placeholder;
  };
  // == The reply that goes out with the release (src/TicketDrafts.php; Austin 2026-12-27) ==
  // The box holds the report's draft when it has one, and what is typed there is saved as it is typed: the release
  // sends it as it stands. What is typed on a report with no draft waits for it here while another is read.
  const holdBox = $('[data-console-draft-hold]');
  const draftState = $('[data-console-draft-state]');
  const draftNote = $('[data-console-draft-note]');
  const box = { id: 0, draft: null, dirty: false, timer: 0, saving: null, typed: new Map(), revs: new Map(), read: new Map(), quiet: false };
  const countReply = () => { replyCount.textContent = reply.message.value ? `${reply.message.value.length} / ${TICKET_MAX}` : ''; };
  function showDraft(state = '') {
    const d = box.draft;
    const w = draftWordsFor(d, { id: box.id });
    $('[data-console-reply-title]').textContent = w.title;
    draftNote.textContent = w.note;
    draftNote.hidden = !w.note;
    draftState.textContent = state || (d?.editedAt ? `You changed it ${when(d.editedAt)}` : d ? `Written ${when(d.updatedAt)}` : '');
    reply.toggleAttribute('data-draft', Boolean(d));
    reply.toggleAttribute('data-held', Boolean(d?.hold));
    holdBox.hidden = !d;
    reply.hold.checked = Boolean(d?.hold);
    $('[data-console-draft-drop]').hidden = !d;
    $('[data-console-draft-save]').hidden = Boolean(d);
    replyWords();
  }
  function renderReplyBox(r) {
    const id = r.ticket.id;
    const other = id !== box.id;
    if (!box.draft) box.quiet = noEmail.checked; // Don't email stays ticked from report to report; a draft has its own
    if (other && box.id) {
      if (box.draft) saveDraft(); // what was typed there goes with that report
      else if (reply.message.value.trim()) box.typed.set(box.id, reply.message.value);
      else box.typed.delete(box.id);
    }
    const had = Boolean(box.draft);
    clearTimeout(box.timer);
    box.id = id;
    box.draft = r.draft || null;
    if (box.draft) { if (!box.dirty || other) { box.revs.set(id, box.draft.rev); box.read.set(id, box.draft.message); } } else box.revs.delete(id);
    // Another report, or the draft was written, sent or discarded: its own words. The same one keeps what is typed.
    if (other || (!box.dirty && box.draft) || (had && !box.draft)) {
      reply.message.value = box.draft ? box.draft.message : box.typed.get(id) || '';
      noEmail.checked = box.draft ? !box.draft.email : box.quiet;
      box.dirty = false;
    }
    countReply();
    showDraft();
    const cover = $('[data-console-covered]');
    cover.hidden = !r.coveredBy;
    cover.replaceChildren(...(r.coveredBy ? ['The reply waiting on ', el('button', { type: 'button', class: 'console-linkish', text: `#${r.coveredBy}`, onclick: () => openTicket(r.coveredBy) }), ' answers this report too, and closes it.'] : []));
  }
  /** Saves the box to its report's draft (or makes one), one save at a time, the last words last. */
  async function saveDraft({ make = false } = {}) {
    clearTimeout(box.timer);
    const id = box.id;
    if (!id || (!box.draft && !make) || (box.draft && !box.dirty)) return true;
    const message = reply.message.value.trim();
    if (!message) { showDraft('Empty: the last words are kept'); return false; }
    const body = { message, email: !noEmail.checked, hold: reply.hold.checked };
    box.dirty = false;
    if (box.saving) await box.saving;
    const run = (async () => {
      const here = () => box.id === id;
      const rev = box.revs.get(id);
      try {
        if (here()) draftState.textContent = 'Saving…';
        const put = (at) => api.call(`admin/tickets/${id}/draft`, { method: 'PUT', body: { ...body, ...(at ? { rev: at } : {}) }, keepalive: message.length < 9000 });
        // Changed meanwhile, but not its words (what it closes, its release): nothing to ask about.
        const r = await put(rev).catch((err) => { const now = err?.data?.draft; if (now && now.message === box.read.get(id)) return put(now.rev); throw err; });
        box.revs.set(id, r.draft.rev);
        box.read.set(id, r.draft.message);
        if (here()) { box.draft = r.draft; showDraft(box.dirty ? 'Saving…' : 'Saved'); }
        return true;
      } catch (err) {
        if (!here()) { failed(err); return false; }
        box.dirty = true;
        const now = err?.data?.draft;
        if (now) { box.draft = now; box.revs.set(id, now.rev); box.read.set(id, now.message); } // read now: the next save is over it
        showDraft(now ? 'Not saved: it was rewritten meanwhile. Your words are still here; change them to keep them.' : 'Not saved');
        failed(err);
        return false;
      }
    })();
    box.saving = run;
    const ok = await run;
    if (box.saving === run) box.saving = null;
    return ok;
  }
  function draftChanged() {
    if (!box.draft) return;
    box.dirty = true;
    draftState.textContent = 'Saving…';
    clearTimeout(box.timer);
    box.timer = setTimeout(saveDraft, DRAFT_SAVE_MS);
  }
  reply.message.addEventListener('input', draftChanged);
  reply.hold.addEventListener('change', async () => { draftChanged(); await saveDraft(); loadTickets(); });
  noEmail.addEventListener('change', () => { replyWords(); draftChanged(); });
  globalThis.addEventListener('pagehide', () => { if (box.draft && box.dirty) saveDraft(); });
  $('[data-console-draft-save]').addEventListener('click', async () => {
    if (!reply.message.value.trim()) return void reply.message.focus();
    if (await saveDraft({ make: true })) { say('Saved. It goes out with the next release.'); box.typed.delete(box.id); loadTickets(); }
  });
  $('[data-console-draft-drop]').addEventListener('click', async (e) => {
    const btn = e.currentTarget;
    if (!box.draft || !globalThis.confirm('Discard this draft? Nothing is sent.')) return;
    btn.disabled = true;
    clearTimeout(box.timer);
    try {
      const r = await api.call(`admin/tickets/${box.id}/draft`, { method: 'DELETE' });
      box.dirty = false;
      renderThread(r);
      say(r.text || 'Discarded.');
      loadTickets();
    } catch (err) { failed(err); } finally { btn.disabled = false; }
  });
  replyWords();
  reply.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = reply.message.value.trim();
    if (!text || !tickets.open) return;
    const send = replySend;
    send.disabled = true;
    try {
      // A draft is sent by the site, as saved, with the reports it closes.
      if (box.draft && !await saveDraft()) return;
      if (box.saving && !await box.saving) return;
      const r = await api.call(...(box.draft ? [`admin/tickets/${tickets.open}/draft/send`, { method: 'POST', body: {} }] : [`admin/tickets/${tickets.open}/reply`, { method: 'POST', body: { message: text, email: !noEmail.checked } }]));
      reply.message.value = '';
      box.typed.delete(box.id);
      box.dirty = false;
      countReply();
      renderThread(r);
      say(r.text || 'Replied.', r.delivery === 'failed' ? 'bad' : 'ok');
      loadTickets();
      loadLog();
    } catch (err) { failed(err); } finally { send.disabled = false; }
  });
  reply.message.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); reply.requestSubmit(); } });
  for (const [sel, kind] of [['[data-console-thread-close]', 'close'], ['[data-console-thread-reopen]', 'reopen']]) {
    $(sel).addEventListener('click', async () => {
      if (!tickets.open) return;
      try {
        const r = await api.call(`admin/tickets/${tickets.open}/${kind}`, { method: 'POST' });
        renderThread(r);
        say(r.text || 'Done.');
        loadTickets();
        loadLog();
        $(kind === 'close' ? '[data-console-thread-reopen]' : '[data-console-thread-close]').focus();
      } catch (err) { failed(err); }
    });
  }
  // Working on it, and off again (ticket 49): a status, no email.
  for (const [sel, on] of [['[data-console-thread-working]', true], ['[data-console-thread-unworking]', false]]) {
    $(sel).addEventListener('click', async () => {
      if (!tickets.open) return;
      try {
        const r = await api.call(`admin/tickets/${tickets.open}/working`, { method: 'POST', body: { working: on } });
        renderThread(r);
        say(r.text || 'Done.');
        loadTickets();
        loadLog();
        $(on ? '[data-console-thread-unworking]' : '[data-console-thread-working]').focus();
      } catch (err) { failed(err); }
    });
  }
  /**
   * Opens what the address names (consoleRoute): on load, on Back and Forward, and from an old #hash link, which
   * then becomes its address (/console/#boards is /console/boards/, #report=39 is /console/reports/39/).
   */
  function fromAddress() {
    const r = consoleRoute(location.pathname, location.search, location.hash);
    const known = r.tab === 'players' || Boolean($(`[data-console-tab="${r.tab}"]`));
    const route = known ? r : { tab: 'players', id: 0, q: '' };
    routing = true;
    try {
      if (route.tab === 'reports' && route.id) { showTab('reports'); openTicket(route.id, false); }
      else if (route.tab === 'reports') { setSearch(route.q, { hash: false, fill: true, load: false }); showTab('reports'); showView('list'); }
      else if (route.tab === 'chat' && route.id) openChat({ id: route.id });
      else showTab(route.tab);
    } finally { routing = false; }
    const url = consolePath(route);
    if (location.hash || url !== location.pathname + location.search) history.replaceState(null, '', url);
  }
  addEventListener('popstate', fromAddress);
  addEventListener('hashchange', fromAddress);

  // == The picture, full size, in a popup over the console ==
  // A plain click opens it here; Cmd, Ctrl, Shift or a middle click still open the link in a tab.
  {
    const link = $('[data-console-picture-link]');
    const img = $('[data-console-picture-img]');
    img.addEventListener('error', () => { if (img.getAttribute('src')) $('[data-console-picture]').setAttribute('data-failed', ''); });
    img.addEventListener('load', () => $('[data-console-picture]').removeAttribute('data-failed'));
    link.addEventListener('click', (e) => {
      if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      const src = pictureSrc({ url: link.getAttribute('href') });
      if (!src) return;
      e.preventDefault();
      openPicture(src, img.width, img.height);
    });
  }
  function openPicture(src, width, height) {
    const big = el('img', { src, alt: /\/\d+\/\d+$/.test(src) ? 'The picture the player sent with a reply' : 'The game when the player reported it', width: width || null, height: height || null });
    const close = el('button', { type: 'button', class: 'console-lightbox-close', 'aria-label': 'Close', text: '\u00d7' });
    const tab = el('a', { href: src, target: '_blank', rel: 'noopener', text: 'Open in a new tab' });
    const dlg = el('dialog', { class: 'console-lightbox', 'aria-label': 'The picture of the game' },
      el('figure', {}, big, el('figcaption', {}, tab)), close);
    document.body.append(dlg);
    const opener = document.activeElement;
    let gone = false;
    const done = () => { if (gone) return; gone = true; if (dlg.open) dlg.close(); dlg.remove(); if (opener?.isConnected) opener.focus(); };
    close.addEventListener('click', done);
    dlg.addEventListener('close', done);
    // A click on the picture or the dark around it closes it; the tab link still works.
    dlg.addEventListener('click', (e) => { if (e.target !== tab) done(); });
    dlg.showModal();
    close.focus();
  }

  // == Start ==
  (async () => {
    try {
      const me = await api.call('me');
      state.me = Number(me?.player?.id) || 0;
    } catch { /* the lists say what went wrong */ }
    fromAddress();
    await pollOnline(true);
    loadBans();
    loadLog();
    if (tab !== 'reports') loadTickets();
    if (tab !== 'credits') loadCreditCounts();
    let timer = setInterval(() => pollOnline(), POLL_MS);
    let logTimer = setInterval(() => loadLog(), LOG_POLL_MS);
    let ticketTimer = setInterval(() => loadTickets(), TICKETS_POLL_MS);
    const draftsTick = () => { if (tab === 'builder') loadDrafts(); };
    let draftTimer = setInterval(draftsTick, DRAFTS_POLL_MS);
    document.addEventListener('visibilitychange', () => {
      clearInterval(timer);
      clearInterval(logTimer);
      clearInterval(ticketTimer);
      clearInterval(draftTimer);
      if (document.hidden) return;
      pollOnline();
      loadTickets();
      draftsTick();
      timer = setInterval(() => pollOnline(), POLL_MS);
      logTimer = setInterval(() => loadLog(), LOG_POLL_MS);
      ticketTimer = setInterval(() => loadTickets(), TICKETS_POLL_MS);
      draftTimer = setInterval(draftsTick, DRAFTS_POLL_MS);
    });
  })();
}

/**
 * The chat app's header (SiteNav::nav with the app layout, as /chat/ draws it): the bell opens
 * community/notifications.js's panel, asking groddle/v1/notifications through the console's own nonce
 * (createApi); the phone menu is the site's own (site/theme.js). The header is no part of the console's hooks, so this runs on its own.
 */
export function wireAppHeader(api = createApi()) {
  const appNav = document.querySelector('.site-nav-app');
  if (!appNav) return;
  const v = document.querySelector('[data-console]')?.dataset.communityV;
  if (!appNav.querySelector('[data-notif]') || !v) return;
  // notifications.js speaks community.js's call(): { ok, status, data } and never throws.
  const call = async (path, opts = {}) => {
    try {
      return { ok: true, status: 200, data: await api.call(path, opts) };
    } catch (e) {
      return { ok: false, status: e?.status || 0, data: { message: e?.message || COPY.failed, code: e?.code || '' } };
    }
  };
  import(`/wp-content/themes/groddle/community/notifications.js?v=${encodeURIComponent(v)}`)
    .then((m) => m.startNotifications({ call }))
    .catch((e) => console.warn('notifications', e));
}

if (typeof document !== 'undefined') {
  const start = () => { boot(); wireAppHeader(); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
}
