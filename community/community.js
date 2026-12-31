/**
 * The Community pages' script (src/CommunityPages.php draws them whole; they read and post without
 * this). With it:
 * - the reply box grows with what you write and Enter sends it (Shift+Enter for a new line), and the
 *   forms post through groddle/v1/community (src/Community.php) without a reload; on a phone or a tablet
 *   (a touch keyboard has no Shift+Enter) Enter makes a new line and the send button sends (sendKey);
 * - Quote, React (the chat's set as chips), Edit (15 minutes), Delete and Report on each post;
 * - new and changed posts come in while the thread is open (GET community/threads/<id>/updates every
 *   POLL_MS while the tab is visible): appended on the newest page, a "new posts" link on older ones;
 * - a link to another site asks first (the game's own js/chat-links.js, as in its chat), and a Snap linked in
 *   a post shows its picture;
 * - a sign-in panel can sign you in here (groddle/v1/session), then the page reloads; when the site
 *   has a Google client id it carries Continue with Google too, as the game's forms do;
 * - the chat app's header (src/SiteNav.php app layout): for a signed-in player the bell (notifications.js)
 *   starts first and is handed to the app (its phone menu is the site's own, site/theme.js);
 * - moving around /chat/ never reloads (chat-nav.js): a board, a topic or a conversation comes in
 *   place with pushState, so the forms and the topic's poll below are wired again for each view
 *   (wirePage), and the chat app's live socket stays connected.
 * - Support's forms (/chat/support/) get a drop zone for pictures and text files, and a pasted
 *   screenshot is added (support-files.js); the form still posts as it does without this.
 * - a Support report's messages take reactions: React opens the same picker, through the game's own
 *   report route (support-reactions.js).
 * - a group's Manage page (/chat/groups/<id>/) writes through the groddle/v1/groups routes, asking first
 *   before a hand-over or a leave (group-manage.js); its forms still post as they do without this.
 * - a Support report's pictures open in the site's picture pop-up, with Previous and Next between
 *   them (picture-dialog.js, a Snap's page's too); a modifier click still opens the picture itself.
 *
 * The REST nonce is the one the page drew (main[data-nonce]); a stale one is swapped for a fresh one
 * from admin-ajax.php?action=rest-nonce, as players/buddy.js does.
 */

const main = document.querySelector('main[data-community]');
const POLL_MS = 10000;
const NONCE = /^[0-9a-f]{10}$/;
const API = '/wp-json/groddle/v1/';
/** The chat's reactions (the game's js/chat-reactions.js, read from the page: main[data-reactions], data/reactions.json). */
let REACTIONS = [];
try { REACTIONS = JSON.parse(main?.dataset.reactions || '[]').map((r) => [r.key, r.glyph, r.label, r.art]); } catch { REACTIONS = []; }
const SAID = {
  failed: 'That didn\'t work. Try again in a moment.',
  reported: 'Thanks. An administrator will take a look.',
  already: 'You already reported this post.',
  deleteAsk: 'Delete this post? It shows as deleted in the thread.',
  newPosts: (n) => (n === 1 ? '1 new post: see it' : `${n} new posts: see them`),
  enterHint: 'Enter sends, Shift+Enter for a new line.',
  enterHintTouch: 'Enter makes a new line. Tap the send button to post.',
  signIn: 'Sign in here',
  // The game's js/account-forms.js FORM_COPY.google.
  google: {
    or: 'or',
    failed: 'Google sign-in didn\'t work. Try again, or use your email.',
    nameTitle: 'Choose your character name',
    nameBody: (email) => `You're signing in with Google as ${email}. What should other players call you?`,
    submit: 'Make my character',
    back: 'Use my email instead',
  },
};

let nonce = main?.dataset.nonce || '';
/** Whether the chat app's socket is up (chat-app.js sets it): the topic's poll waits while it is. */
export const live = { on: false };
export { main, call, fromHtml, say, grow, GROW_ROWS, sendKey, touchKeys, TOUCH_KEYS, REACTIONS, SAID, openPicker, closePicker };

async function freshNonce() {
  try {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = (await r.text()).trim();
    nonce = r.ok && NONCE.test(t) ? t : '';
  } catch { nonce = ''; }
  return nonce;
}

/** A call to groddle/v1: { ok, status, data }; a stale nonce is refreshed once. */
async function call(path, { method = 'GET', body, retried = false } = {}) {
  let r;
  try {
    r = await fetch(API + path, {
      method,
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { ...(nonce ? { 'X-WP-Nonce': nonce } : {}), ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}) },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    return { ok: false, status: 0, data: { message: SAID.failed } };
  }
  const data = await r.json().catch(() => null);
  if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried && (await freshNonce())) return call(path, { method, body, retried: true });
  const next = r.headers.get('X-WP-Nonce');
  if (next && NONCE.test(next)) nonce = next;
  return { ok: r.ok, status: r.status, data };
}

function fromHtml(html) {
  const t = document.createElement('template');
  t.innerHTML = String(html || '').trim();
  return t.content.firstElementChild;
}

function say(el, text, bad = false) {
  if (!el) return;
  el.textContent = text || '';
  if (bad) el.dataset.tone = 'bad';
  else delete el.dataset.tone;
}

/**
 * The box grows with its words up to GROW_ROWS lines or its CSS max-height (about half the screen),
 * whichever is less, then scrolls, so a long post can be read back before it goes (Friendly's Bugs
 * thread 6). The reply box, a new topic's box and an edit all grow.
 */
const GROW_ROWS = 18;
function grow(field, maxRows = GROW_ROWS) {
  if (!field) return () => {};
  const fit = () => {
    field.style.height = 'auto';
    const cs = getComputedStyle(field);
    const line = parseFloat(cs.lineHeight) || 22;
    const extra = (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0) + (parseFloat(cs.borderTopWidth) || 0) + (parseFloat(cs.borderBottomWidth) || 0);
    const cap = parseFloat(cs.maxHeight);
    const max = Math.min(line * maxRows + extra, Number.isFinite(cap) && cap > 0 ? cap : Infinity);
    field.style.height = `${Math.min(max, field.scrollHeight + (parseFloat(cs.borderTopWidth) || 0) + (parseFloat(cs.borderBottomWidth) || 0))}px`;
    field.style.overflowY = field.scrollHeight + extra > max ? 'auto' : 'hidden';
  };
  field.addEventListener('input', fit);
  fit();
  return fit;
}

/**
 * A touch keyboard (a phone's, a tablet's): the primary pointer is coarse and can't hover. It has no
 * Shift+Enter, so Enter is its only way to a new line (a player: "I can't seem to line break on my phone").
 */
const TOUCH_KEYS = '(hover: none) and (pointer: coarse)';
function touchKeys() {
  try { return Boolean(globalThis.matchMedia?.(TOUCH_KEYS).matches); } catch { return false; }
}

/**
 * Whether a key press sends: Enter (no Shift, Alt, Ctrl or Cmd, not composing), as the game's
 * js/ui/chat-input.js sendKey, on a computer. On a touch keyboard Enter makes a new line and the
 * send button sends.
 */
const sendKey = (e, touch = touchKeys()) => !touch && e.key === 'Enter' && !e.isComposing && e.keyCode !== 229 && !e.shiftKey && !e.altKey && !e.ctrlKey && !e.metaKey;

/** The reply box's hint for this device, before the box's own words (data-reply-hint keeps them in data-base). */
function enterHints(root = document) {
  const words = touchKeys() ? SAID.enterHintTouch : SAID.enterHint;
  for (const hint of root.querySelectorAll('[data-reply-hint]')) {
    if (hint.dataset.base === undefined) hint.dataset.base = hint.textContent;
    hint.textContent = `${words} ${hint.dataset.base}`;
  }
}
// A tablet that gets a keyboard and trackpad (or loses them) changes its hint with it.
try { globalThis.matchMedia?.(TOUCH_KEYS).addEventListener?.('change', () => enterHints()); } catch { /* an old browser keeps its first hint */ }

// —— Links to other sites ask first ——

if (main) {
  import('/js/chat-links.js').then((m) => {
    m.bindChatLinks(main);
    // A Snap linked in a post shows its picture (the game's js/snap-links.js appendPostSnaps), in posts that come in or change too.
    if (!m.appendPostSnaps) return;
    m.appendPostSnaps(main);
    // A click on a Snap's picture opens it over the page, in the game's own viewer (Austin 2026-12-27); its page stays one button away.
    import('/js/features/chat-snaps-feature.js').then((v) => v.chatSnapsFeature.init(null)).catch(() => { /* its page, in a new tab */ });
    new MutationObserver(() => m.appendPostSnaps(main)).observe(main, { childList: true, subtree: true });
  }).catch(() => { /* plain links */ });
}

// —— Sign in here ——

function wireSignIn(root) {
  for (const box of root.querySelectorAll('[data-community-signin]:not([data-signin-wired])')) {
    box.dataset.signinWired = '';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'cbutton cbutton-quiet';
    toggle.textContent = SAID.signIn;
    toggle.setAttribute('aria-expanded', 'false');
    const form = document.createElement('form');
    form.className = 'csignin-form';
    // Password managers (Proton Pass among them) read a sign-in by its method, action and the
    // identifier's autocomplete: it posts to the route the script calls (the script still sends it).
    form.method = 'post';
    form.action = '/wp-json/groddle/v1/session';
    form.hidden = true;
    form.innerHTML = '<div class="csignin-google" data-community-google hidden><div data-community-google-button></div><div class="csignin-or" aria-hidden="true">' + SAID.google.or + '</div></div>'
      + '<label class="clabel" for="csignin-email">Email</label><input class="cinput" id="csignin-email" name="email" type="email" autocomplete="username" required />'
      + '<label class="clabel" for="csignin-pass">Password</label><input class="cinput" id="csignin-pass" name="password" type="password" autocomplete="current-password" required />'
      + '<div class="cform-row"><button class="cbutton" type="submit">Sign in</button><a class="cquoting-off" href="/play/online/">Forgot your password?</a></div><p class="csaid" role="status" aria-live="polite"></p>';
    box.querySelector('.cbutton')?.replaceWith(toggle);
    box.after(form);
    const named = googleNameForm(form);
    form.after(named);
    toggle.addEventListener('click', () => {
      const open = form.hidden && named.hidden;
      form.hidden = !open;
      named.hidden = true;
      toggle.setAttribute('aria-expanded', String(open));
      if (!open) return;
      form.querySelector('input')?.focus();
      googleForms.active = form;
      startGoogle(form);
    });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const note = form.querySelector('.csaid');
      const button = form.querySelector('button[type="submit"]');
      button.disabled = true;
      nonce = '';
      const r = await call('session', { method: 'POST', body: { email: form.email.value, password: form.password.value, remember: true } });
      button.disabled = false;
      if (r.ok && r.data?.signedIn) {
        location.reload();
        return;
      }
      say(note, r.data?.message || SAID.failed, true);
    });
  }
}

// —— Continue with Google (Friendly, /chat/bugs/9) ——
// The game's js/account-forms.js, the same way: the client id from groddle/v1/account/options (null when
// Google sign-in is off: no button, no script), Google's own button (Google Identity Services, the
// credential callback: no redirect, no secret), the credential to groddle/v1/account/google
// (src/GoogleSignIn.php), and a new player's name step through account/google/finish. Google's script
// loads only when a sign-in form is opened.

const GOOGLE_SCRIPT = 'https://accounts.google.com/gsi/client';
/** The open sign-in form (its button's credential comes back to it) and the Google client id, asked once. */
const googleForms = { active: null, clientId: null, gis: null };

/** Google's button options: the game's googleButtonOptions (Continue with Google, outlined, large). */
export function googleButtonOptions(width = 320) {
  return { type: 'standard', theme: 'outline', size: 'large', text: 'continue_with', shape: 'pill', logo_alignment: 'left', width: Math.max(200, Math.min(400, Math.round(width))) };
}

/** What a Google answer means: 'signed-in', 'name' (a new player chooses a name, 202 with a pending token) or 'refused'. */
export function googleAnswer(r) {
  if (r?.status === 202 && typeof r.data?.pending === 'string' && r.data.pending) return 'name';
  return r?.ok && r.data?.signedIn === true ? 'signed-in' : 'refused';
}

function googleClientId() {
  googleForms.clientId ||= call('account/options').then((r) => (r.ok && typeof r.data?.google === 'string' ? r.data.google : ''), () => '');
  return googleForms.clientId;
}

function googleScript() {
  googleForms.gis ||= new Promise((resolve) => {
    const tag = document.createElement('script');
    tag.src = GOOGLE_SCRIPT;
    tag.async = true;
    tag.onload = () => resolve(globalThis.google?.accounts?.id || null);
    tag.onerror = () => { googleForms.gis = null; resolve(null); };
    document.head.append(tag);
  });
  return googleForms.gis;
}

/** Google's button in an opened sign-in form, once, when the site has a client id. */
async function startGoogle(form) {
  const row = form.querySelector('[data-community-google]');
  if (!row || row.dataset.started) return;
  row.dataset.started = '';
  const clientId = await googleClientId();
  if (!clientId) return;
  const gis = await googleScript();
  if (!gis) return;
  if (!googleForms.inited) {
    googleForms.inited = true;
    gis.initialize({ client_id: clientId, callback: (r) => onGoogleCredential(r?.credential), ux_mode: 'popup', auto_select: false, cancel_on_tap_outside: true, context: 'signin' });
  }
  row.hidden = false;
  gis.renderButton(row.querySelector('[data-community-google-button]'), googleButtonOptions(Math.min(400, form.clientWidth || 320)));
}

async function onGoogleCredential(credential) {
  const form = googleForms.active;
  if (!form?.isConnected) return;
  const note = form.querySelector('.csaid');
  say(note, '');
  if (typeof credential !== 'string' || !credential) return say(note, SAID.google.failed, true);
  nonce = '';
  const r = await call('account/google', { method: 'POST', body: { credential, remember: true } });
  const answer = googleAnswer(r);
  if (answer === 'signed-in') return location.reload();
  if (answer === 'refused') return say(note, r.status && r.data?.message ? r.data.message : SAID.google.failed, true);
  const named = form.nextElementSibling;
  if (!named?.matches('[data-community-google-name]')) return say(note, SAID.google.failed, true);
  named.pending = r.data.pending;
  named.querySelector('[data-google-email]').textContent = SAID.google.nameBody(String(r.data.email || ''));
  const field = named.querySelector('input[name="name"]');
  field.value = String(r.data.name || '');
  say(named.querySelector('.csaid'), '');
  form.hidden = true;
  named.hidden = false;
  field.focus();
}

let googleNames = 0;
/** A new player from Google chooses a character name (the site's pending token, held here only), then is signed in. */
function googleNameForm(signin) {
  const id = `csignin-gname-${++googleNames}`;
  const named = document.createElement('form');
  named.className = 'csignin-form';
  named.dataset.communityGoogleName = '';
  named.method = 'post';
  named.action = '/wp-json/groddle/v1/account/google/finish';
  named.hidden = true;
  named.innerHTML = `<strong>${SAID.google.nameTitle}</strong><p class="chint" data-google-email></p>`
    + `<label class="clabel" for="${id}">Character name</label><input class="cinput" id="${id}" name="name" type="text" autocomplete="nickname" maxlength="19" autocapitalize="words" spellcheck="false" required />`
    + `<div class="cform-row"><button class="cbutton" type="submit">${SAID.google.submit}</button><button class="cquoting-off" type="button" data-google-back>${SAID.google.back}</button></div><p class="csaid" role="status" aria-live="polite"></p>`;
  named.querySelector('[data-google-back]').addEventListener('click', () => {
    named.pending = null;
    named.hidden = true;
    signin.hidden = false;
    signin.querySelector('input[name="email"]')?.focus();
  });
  named.addEventListener('submit', async (e) => {
    e.preventDefault();
    const note = named.querySelector('.csaid');
    const button = named.querySelector('button[type="submit"]');
    button.disabled = true;
    nonce = '';
    const r = await call('account/google/finish', { method: 'POST', body: { pending: named.pending || '', name: named.querySelector('input[name="name"]').value, remember: true } });
    button.disabled = false;
    if (r.ok && r.data?.signedIn) {
      location.reload();
      return;
    }
    // google_expired / google_used: start again from Google's button.
    if (r.status === 410) {
      named.pending = null;
      named.hidden = true;
      signin.hidden = false;
      say(signin.querySelector('.csaid'), r.data?.message || SAID.google.failed, true);
      return;
    }
    say(note, r.data?.fields?.name || r.data?.message || SAID.failed, true);
  });
  return named;
}

wireSignIn(document);

// —— The parts of the view in the pane: a new thread's form, a topic's posts, its reply box and poll ——

/** chat-app.js calls this when the server says this topic has a new post. */
export const topicNow = { fn: null, thread: 0 };
/** Stops what the last view started (its poll, its listeners). */
let unwire = () => {};

/** The moves inside /chat/ (chat-nav.js), once it has loaded; until then (and without the app's frame) a link loads as usual. */
const v = new URL(import.meta.url).search;
let nav = null;
const navReady = main?.matches('.cx')
  ? import(`./chat-nav.js${v}`)
    .then((m) => { nav = m.startNav({ main, hooks: { leave: () => unwire(), enter: (root) => { wireSignIn(root); wirePage(); } } }); return nav; })
    .catch((e) => { console.warn('chat nav', e); return null; })
  : Promise.resolve(null);
const go = (url, opts) => (nav ? nav.go(url, opts) : location.assign(url));

// —— Videos in posts: a card plays in a pop-up (video-dialog.js); without it the card opens YouTube ——

if (main) {
  import(`./video-dialog.js${v}`).then((m) => m.bindVideoCards(main)).catch(() => { /* plain links */ });
}

// The boards' search box (src/CommunitySearch.php) finds in place, as a link inside /chat/ opens; without this it is a plain form.
document.addEventListener('submit', (e) => {
  const form = e.target.closest?.('form[data-community-search]');
  if (!form || !nav) return;
  e.preventDefault();
  // Every field that was filled in: the words, and the chat search's player, chat and days (src/ChatSearch.php).
  const asked = new URLSearchParams([...new FormData(form)].map(([k, v]) => [k, String(v).trim()]).filter(([, v]) => v !== ''));
  if (asked.get('q') || asked.get('who')) go(`${form.getAttribute('action')}?${asked}`);
});

/** A form's pictures (board-pictures.js), empty until its script is in. */
function boardPictures(form, note, stops) {
  let pics = null;
  let gone = false;
  if (form?.querySelector('[data-cx-add-pic]')) {
    import(`./board-pictures.js${v}`)
      .then((m) => { if (!gone) pics = m.wireBoardPictures(form, { say, note }); })
      .catch((e) => console.warn('board pictures', e));
  }
  stops.push(() => { gone = true; pics?.stop(); });
  return {
    any: () => Boolean(pics?.any()),
    body: async (body) => (pics?.any() ? { ...body, pictures: await pics.list() } : body),
    clear: () => pics?.clear(),
  };
}

function wirePage() {
  unwire();
  const stops = [];
  const newForm = document.querySelector('form[data-community-new]');
  if (newForm) {
    const board = newForm.dataset.communityNew;
    const note = newForm.querySelector('.csaid');
    // The topic's words grow as the reply box's do (Friendly's Bugs thread 6).
    grow(newForm.querySelector('textarea'));
    const pics = boardPictures(newForm, note, stops);
    newForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const button = newForm.querySelector('button[type="submit"]');
      button.disabled = true;
      const r = await call(`community/boards/${board}/threads`, { method: 'POST', body: await pics.body({ title: newForm.title.value, body: newForm.body.value }) });
      if (r.ok && r.data?.url) {
        // The new topic, in place of the form (as the form's own 303 without JavaScript).
        go(r.data.url, { replace: true });
        return;
      }
      button.disabled = false;
      say(note, r.data?.message || SAID.failed, true);
    });
  }

  // —— Support's forms (src/SupportPages.php): the drop zone for pictures and text files (support-files.js) ——

  const supportForm = document.querySelector('form[data-support-reply], form[data-support-new]');
  if (supportForm) {
    let stopFiles = null;
    let gone = false;
    import(`./support-files.js${v}`)
      .then((m) => { if (!gone) stopFiles = m.wireSupportFiles(supportForm, { area: supportForm.closest('.cx-conv') || supportForm }); })
      .catch((e) => console.warn('support files', e));
    stops.push(() => { gone = true; stopFiles?.(); });
  }

  // —— A Support report's messages: their reactions through the game's report route (support-reactions.js) ——

  const supportReport = document.querySelector('[data-support-report]');
  const supportList = supportReport?.querySelector('.csupport-messages');
  if (supportList) {
    let stopReact = null;
    let gone = false;
    import(`./support-reactions.js${v}`)
      .then((m) => {
        if (gone) return;
        stopReact = m.wireSupportReactions(supportList, { ticket: Number(supportReport.dataset.supportReport), call, REACTIONS, togglePicker, closePicker, showLine, hook: messageReact, failed: SAID.failed });
      })
      .catch((e) => console.warn('support reactions', e));
    stops.push(() => { gone = true; stopReact?.(); });
  }

  // —— A Support report's pictures: the site's picture pop-up (picture-dialog.js, by its content key from the import map) ——

  const supportPictures = supportReport?.querySelector('[data-snap-modal]') ? supportReport : null;
  if (supportPictures) {
    let stopPictures = null;
    let gone = false;
    import('/wp-content/themes/groddle/community/picture-dialog.js')
      .then((m) => { if (!gone) stopPictures = m.wirePictureDialog(supportPictures); })
      .catch((e) => console.warn('support pictures', e));
    stops.push(() => { gone = true; stopPictures?.(); });
  }

  // —— The Idea List's area and sort pickers (src/IdeaListPages.php) as autocompletes. Wired here and not by a script tag in the
  // page: a view swapped in by chat-nav.js runs none, so from another part of /chat/ it stayed the browser's own menu ——

  if (document.querySelector('select[data-idea-area]')) {
    let stopAreas = null;
    let gone = false;
    import(`./area-combo.js${v}`)
      .then((m) => { if (!gone) stopAreas = m.wireAreaCombos(document); })
      .catch((e) => console.warn('idea areas', e));
    stops.push(() => { gone = true; stopAreas?.(); });
  }

  // With pictures and In the game too (and the order, while it is still a plain select) take effect as they are picked,
  // as an area does; an idea's pictures open over the page in the game's own viewer (js/ui/idea-pictures.js). Without
  // this the form has its Search button and a picture is a link.
  const ideaTools = document.querySelector('[data-idea-list] .cidea-tools');
  if (ideaTools) {
    const sort = ideaTools.querySelector('[data-idea-sort]');
    const checks = [...ideaTools.querySelectorAll('[data-idea-pics-only], [data-idea-built]')];
    const onPick = () => ideaTools.requestSubmit();
    // Back to this page: the browser may restore what was picked just before leaving, but the list shows the page's own.
    const back = () => {
      if (sort) sort.value = [...sort.options].find((o) => o.defaultSelected)?.value ?? sort.value;
      for (const c of checks) c.checked = c.defaultChecked;
    };
    back();
    sort?.addEventListener('change', onPick);
    for (const c of checks) c.addEventListener('change', onPick);
    window.addEventListener('pageshow', back);
    stops.push(() => window.removeEventListener('pageshow', back));
  }
  const ideaPictures = document.querySelector('[data-idea-pics]') ? document.querySelector('[data-idea-list]') : null;
  if (ideaPictures) {
    let stopIdeas = null;
    let gone = false;
    import('/js/ui/idea-pictures.js')
      .then((m) => { if (!gone) stopIdeas = m.wireIdeaPictures(ideaPictures); })
      .catch((e) => console.warn('idea pictures', e));
    stops.push(() => { gone = true; stopIdeas?.(); });
  }

  // —— Managing a group (src/GroupPages.php): its forms through the groddle/v1/groups routes (group-manage.js) ——

  if (document.querySelector('[data-group-manage]')) {
    let stopManage = null;
    let gone = false;
    import(`./group-manage.js${v}`)
      .then((m) => { if (!gone) stopManage = m.wireGroupManage({ root: document, call, go, say, failed: SAID.failed }); })
      .catch((e) => console.warn('group manage', e));
    stops.push(() => { gone = true; stopManage?.(); });
  }

  // —— The Mailbox (src/MailPages.php): the rail's count follows the page drawn (a letter opened in place reads it),
  // Receive is sent once, and the Delete a letter with things in it cannot use says why ——

  const mailbox = document.querySelector('.cmail[data-mail-unread]');
  if (mailbox) {
    const n = Math.max(0, Number(mailbox.dataset.mailUnread) || 0);
    const badge = document.querySelector('[data-cx-mail-unread]');
    if (badge) {
      badge.hidden = n === 0;
      badge.textContent = n > 99 ? '99+' : String(n);
      badge.title = `${n} unread`;
    }
    const receive = mailbox.querySelector('form[data-mail-receive]');
    const onReceive = () => { const b = receive.querySelector('button'); if (b) b.disabled = true; };
    receive?.addEventListener('submit', onReceive);
    const off = mailbox.querySelector('.cmail-delete[aria-disabled="true"]');
    const onOff = () => {
      const paper = mailbox.querySelector('.cmail-paper .cmail-acts');
      if (!paper) return;
      let line = mailbox.querySelector('[data-mail-why]');
      if (!line) {
        line = document.createElement('p');
        line.className = 'chint cmail-hint';
        line.dataset.mailWhy = '';
        line.setAttribute('role', 'status');
        paper.after(line);
      }
      line.textContent = off.dataset.whyOff || '';
    };
    off?.addEventListener('click', onOff);
    stops.push(() => { receive?.removeEventListener('submit', onReceive); off?.removeEventListener('click', onOff); });
  }

  // —— A thread ——

  const list = document.querySelector('[data-community-posts]');
  const threadId = Number(main?.dataset.thread) || 0;
  let after = Number(main?.dataset.after) || 0;
  let since = Number(main?.dataset.since) || 0;
  const lastPage = main?.dataset.lastPage === '1';
  const replyForm = document.querySelector('form[data-community-reply]');
  topicNow.thread = list ? threadId : 0;

  // I1343: the pictures in the posts open over the page, one after another (picture-dialog.js), posts that come in too.
  if (list) {
    let stopPics = null;
    let seen = '';
    let gone = false;
    import('/wp-content/themes/groddle/community/picture-dialog.js').then((m) => {
      if (gone) return;
      const wire = () => {
        const now = [...list.querySelectorAll('[data-snap-open]')].map((a) => a.getAttribute('href')).join(' ');
        if (now === seen) return;
        seen = now;
        stopPics?.();
        stopPics = m.wirePictureDialog(list.closest('.cx-conv'));
      };
      wire();
      const watch = new MutationObserver(wire);
      watch.observe(list, { childList: true, subtree: true });
      stops.push(() => watch.disconnect());
    }).catch((e) => console.warn('board pictures', e));
    stops.push(() => { gone = true; stopPics?.(); });
  }

  function placePost(html, { fresh = false } = {}) {
    const li = fromHtml(html);
    if (!li || !list) return null;
    const old = document.getElementById(li.id);
    if (old) {
      // A post being edited keeps its editor until it is saved or cancelled.
      if (old.querySelector('.cedit')) return old;
      old.replaceWith(li);
    } else {
      if (fresh) li.dataset.fresh = '';
      list.append(li);
    }
    return li;
  }

  if (replyForm && list) {
    const field = replyForm.querySelector('textarea');
    const note = replyForm.querySelector('.csaid');
    const quoteField = replyForm.querySelector('[data-quote-field]');
    const quoting = replyForm.querySelector('[data-quoting]');
    enterHints(replyForm);
    const fit = grow(field);
    const pics = boardPictures(replyForm, note, stops);
    let busy = false;
    field.addEventListener('keydown', (e) => {
      if (sendKey(e)) {
        e.preventDefault();
        replyForm.requestSubmit();
      }
    });
    replyForm.querySelector('[data-unquote]')?.addEventListener('click', (e) => {
      e.preventDefault();
      quoteField.value = '';
      quoting.hidden = true;
      field.focus();
    });
    replyForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (busy || !(field.value.trim() || pics.any())) return;
      busy = true;
      const button = replyForm.querySelector('button[type="submit"]');
      button.disabled = true;
      const r = await call(`community/threads/${threadId}/posts`, { method: 'POST', body: await pics.body({ body: field.value, quote: Number(quoteField.value) || 0 }) });
      busy = false;
      button.disabled = false;
      if (!r.ok) {
        say(note, r.data?.message || SAID.failed, true);
        return;
      }
      if (!lastPage) {
        go(r.data.url);
        return;
      }
      const li = placePost(r.data.html, { fresh: true });
      after = Math.max(after, Number(r.data.post?.id) || 0);
      field.value = '';
      pics.clear();
      quoteField.value = '';
      quoting.hidden = true;
      fit();
      say(note, '');
      li?.scrollIntoView({ block: 'nearest' });
    });

    list.addEventListener('click', (e) => {
      const q = e.target.closest('[data-quote]');
      if (!q) return;
      e.preventDefault();
      const li = q.closest('.cpost');
      quoteField.value = q.dataset.quote;
      quoting.querySelector('[data-quoting-text]').textContent = `Quoting ${q.dataset.quoteName}: ${li?.dataset.quoteText || ''}`;
      quoting.hidden = false;
      field.focus();
      replyForm.scrollIntoView({ block: 'nearest' });
    });
  }

  if (list) {
    list.addEventListener('click', (e) => {
      const li = e.target.closest('.cpost');
      if (!li) return;
      const chip = e.target.closest('button[data-react]');
      if (chip) return void react(li, chip.dataset.react, chip.getAttribute('aria-pressed') !== 'true');
      const open = e.target.closest('[data-react-open]');
      if (open) return void togglePicker(li, open);
      if (e.target.closest('[data-edit]')) return void editPost(li);
      if (e.target.closest('[data-delete]')) return void deletePost(li);
      if (e.target.closest('[data-report]')) return void reportPost(li);
    });
  }

  // —— What changed while the thread is open ——

  if (list && threadId) {
    const notice = document.querySelector('[data-community-new-posts]');
    let waiting = 0;
    let polling = false;
    async function poll(forced = false) {
      if (polling || document.hidden || (live.on && forced !== true)) return;
      polling = true;
      const r = await call(`community/threads/${threadId}/updates?after=${after}&since=${since}`);
      polling = false;
      if (!r.ok || !r.data) return;
      since = Number(r.data.now) || since;
      for (const p of r.data.posts || []) {
        if (p.new && !lastPage) {
          waiting += 1;
          after = Math.max(after, p.id);
          continue;
        }
        if (!p.new && !document.getElementById(`post-${p.id}`)) continue;
        placePost(p.html, { fresh: p.new });
        if (p.new) after = Math.max(after, p.id);
      }
      if (waiting && notice) {
        notice.hidden = false;
        notice.innerHTML = '';
        const a = document.createElement('a');
        a.href = `${location.pathname}?page=0#reply`;
        a.textContent = SAID.newPosts(waiting);
        notice.append(a);
      }
      // Too much changed to bring in: the view again, from the server.
      if (r.data.more) go(location.href, { replace: true, focus: false });
    }
    const timer = setInterval(poll, POLL_MS);
    const seen = () => { if (!document.hidden) poll(true); };
    document.addEventListener('visibilitychange', seen);
    stops.push(() => { clearInterval(timer); document.removeEventListener('visibilitychange', seen); });
    // chat-app.js: a new post in this topic, said by the realtime server (board_post).
    topicNow.fn = () => poll(true);
  }

  unwire = () => {
    for (const stop of stops) stop();
    topicNow.fn = null;
    topicNow.thread = 0;
  };
}

// Reactions: the chips toggle yours; React opens the set.
let picker = null;
let pickerFor = null;

function closePicker(back = false) {
  if (!picker || picker.hidden) return;
  picker.hidden = true;
  const opener = pickerFor?.querySelector('[data-react-open]');
  opener?.setAttribute('aria-expanded', 'false');
  if (back) opener?.focus();
  pickerFor = null;
}

/** chat-app.js: a chat line's reactions go over the socket (lineReact.fn), a post's through the site. */
export const lineReact = { fn: null };
/** support-reactions.js: a Support report message's go through the game's report route. */
const messageReact = { fn: null };

async function react(li, key, on) {
  if (li.dataset.message) return void messageReact.fn?.(li, key, on);
  if (!li.dataset.post) return void lineReact.fn?.(li, key, on);
  const id = Number(li.dataset.post);
  const r = await call(`community/posts/${id}/reactions`, { method: 'POST', body: { e: key, on } });
  if (!r.ok) {
    showLine(li, r.data?.message || SAID.failed, true);
    return;
  }
  const box = fromHtml(r.data.html);
  li.querySelector('[data-reactions]')?.replaceWith(box);
}

/** How many of the picker's buttons share the first row (community.css lays them out in a grid). */
function gridColumns(items) {
  const top = items[0]?.offsetTop ?? 0;
  return Math.max(1, items.filter((b) => b.offsetTop === top).length);
}

/**
 * The picker's next button for a key, as the game's js/chat-reactions.js pickerMove: Left and Right
 * step through the set (on to the next row, wrapping), Up and Down move a row in the same column
 * (wrapping to its other end), Home and End go to the first and last; -1 for another key.
 */
function gridStep(at, key, n, cols) {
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

/** React again on the same post (or message) closes the picker; otherwise it opens there. */
function togglePicker(li, opener) {
  if (pickerFor === li && !picker?.hidden) closePicker();
  else openPicker(li, opener);
}

function openPicker(li, opener) {
  if (!picker) {
    picker = document.createElement('div');
    picker.className = 'cpicker';
    picker.setAttribute('role', 'group');
    picker.setAttribute('aria-label', 'Add a reaction');
    for (const [key, glyph, label, art] of REACTIONS) {
      const b = document.createElement('button');
      b.type = 'button';
      b.dataset.pick = key;
      b.title = label;
      b.setAttribute('aria-label', label);
      if (art) {
        const cut = document.createElement('span');
        cut.className = `cchip-art cchip-${key}`;
        cut.setAttribute('aria-hidden', 'true');
        b.append(cut);
      } else b.textContent = glyph;
      picker.append(b);
    }
    picker.hidden = true;
    document.body.append(picker);
    picker.addEventListener('click', (e) => {
      const b = e.target.closest('[data-pick]');
      if (!b || !pickerFor) return;
      const li = pickerFor;
      closePicker(true);
      react(li, b.dataset.pick, b.getAttribute('aria-pressed') !== 'true');
    });
    picker.addEventListener('keydown', (e) => {
      const items = [...picker.querySelectorAll('button')];
      const at = items.indexOf(document.activeElement);
      if (e.key === 'Escape') { e.preventDefault(); closePicker(true); return; }
      const to = gridStep(at, e.key, items.length, gridColumns(items));
      if (to >= 0) { e.preventDefault(); items[to].focus(); }
    });
    document.addEventListener('pointerdown', (e) => {
      if (picker.hidden || picker.contains(e.target) || e.target.closest?.('[data-react-open]')) return;
      closePicker();
    });
  }
  pickerFor = li;
  for (const b of picker.querySelectorAll('[data-pick]')) {
    const mine = li.querySelector(`[data-reactions] [data-react="${b.dataset.pick}"], .cchan-chips [data-react="${b.dataset.pick}"]`)?.getAttribute('aria-pressed') === 'true';
    b.setAttribute('aria-pressed', String(mine));
  }
  picker.hidden = false;
  const r = opener.getBoundingClientRect();
  const w = picker.offsetWidth;
  picker.style.left = `${Math.max(8, Math.min(window.scrollX + r.left, window.scrollX + document.documentElement.clientWidth - w - 8))}px`;
  picker.style.top = `${window.scrollY + r.bottom + 6}px`;
  opener.setAttribute('aria-expanded', 'true');
  picker.querySelector('button')?.focus();
}

/** A line under a post (what an action did), gone after a while. */
function showLine(li, text, bad = false) {
  let p = li.querySelector('.cpost-said');
  if (!p) {
    p = document.createElement('p');
    p.className = 'csaid cpost-said';
    p.setAttribute('role', 'status');
    li.querySelector('.cpost-main')?.append(p);
  }
  say(p, text, bad);
  clearTimeout(p.timer);
  p.timer = setTimeout(() => p.remove(), 8000);
}

function editPost(li) {
  const body = li.querySelector('[data-post-body]');
  if (!body || li.querySelector('.cedit')) return;
  const form = document.createElement('form');
  form.className = 'cedit';
  const field = document.createElement('textarea');
  field.className = 'ctext';
  field.setAttribute('aria-label', 'Your post');
  field.maxLength = 4000;
  // The words as written: each paragraph and line of the drawn post.
  field.value = [...body.querySelectorAll('p')].map((p) => p.innerText.replace(/\r/g, '')).join('\n\n');
  const row = document.createElement('div');
  row.className = 'cedit-row';
  row.innerHTML = '<button class="cbutton" type="submit">Save</button><button class="cbutton cbutton-quiet" type="button" data-cancel>Cancel</button>';
  form.append(field, row);
  body.hidden = true;
  body.after(form);
  grow(field);
  field.focus();
  const cancel = () => { form.remove(); body.hidden = false; li.querySelector('[data-edit]')?.focus(); };
  row.querySelector('[data-cancel]').addEventListener('click', cancel);
  field.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = await call(`community/posts/${li.dataset.post}`, { method: 'PUT', body: { body: field.value } });
    if (!r.ok) {
      showLine(li, r.data?.message || SAID.failed, true);
      return;
    }
    form.remove();
    li.replaceWith(fromHtml(r.data.html));
  });
}

async function deletePost(li) {
  if (!window.confirm(SAID.deleteAsk)) return;
  const r = await call(`community/posts/${li.dataset.post}`, { method: 'DELETE' });
  if (!r.ok) {
    showLine(li, r.data?.message || SAID.failed, true);
    return;
  }
  if (r.data?.thread?.status === 'deleted') {
    go(`/chat/${main.dataset.board}/`, { replace: true });
    return;
  }
  li.replaceWith(fromHtml(r.data.html));
}

function reportPost(li) {
  if (li.querySelector('.cedit')) return;
  const form = document.createElement('form');
  form.className = 'cedit';
  form.innerHTML = '<label class="clabel" for="creport-' + li.dataset.post + '">What is wrong with this post? (optional)</label>'
    + '<input class="cinput" id="creport-' + li.dataset.post + '" name="why" type="text" maxlength="300" autocomplete="off" />'
    + '<div class="cedit-row"><button class="cbutton" type="submit">Send report</button><button class="cbutton cbutton-quiet" type="button" data-cancel>Cancel</button></div>';
  li.querySelector('.cpost-actions')?.after(form);
  form.why.focus();
  const cancel = () => { form.remove(); li.querySelector('[data-report]')?.focus(); };
  form.querySelector('[data-cancel]').addEventListener('click', cancel);
  form.why.addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.preventDefault(); cancel(); } });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const r = await call(`community/posts/${li.dataset.post}/report`, { method: 'POST', body: { why: form.why.value } });
    form.remove();
    if (!r.ok) showLine(li, r.data?.message || SAID.failed, true);
    else showLine(li, r.data?.status === 'already' ? SAID.already : SAID.reported);
  });
}

wirePage();

// —— The chat app for signed-in players (community/chat-app.js): channels, IMs, buddies, threads, Who's around ——

if (main?.matches('.cx[data-signed="1"]')) {
  // The moves first, then the bell (src/Notifications.php), so the app can tell it when something happens.
  navReady.then(() => import(`./notifications.js${v}`))
    .then((n) => n.startNotifications({ call, nav }))
    .catch((e) => { console.warn('notifications', e); return null; })
    .then((notif) => import(`./chat-app.js${v}`).then((m) => m.start({ main, call, say, SAID, openPicker, live, lineReact, topicNow, notif, nav, grow, touchKeys })))
    .catch((e) => console.warn('chat app', e));
}
