/**
 * Videos in Community posts (Austin 2026-12-21). CommunityText::videoHtml draws a YouTube link that is
 * alone on its line as a card: a picture that links to the video. A plain left click (or Enter) on it
 * plays the video in a pop-up over the page, with Watch on YouTube beside it; a modifier or middle
 * click, a browser without dialogs, or a page without this script opens YouTube as the link says.
 *
 * YouTube's player loads only once the pop-up opens (youtube-nocookie.com, its privacy-enhanced
 * address) and goes when it closes, so the sound stops. The player refuses a page that sends no
 * referrer (its error 153): the frame sends the site's origin and no more.
 */

const ID = /^[A-Za-z0-9_-]{11}$/;

/** The player's address for a card's data, or '' when it is no video. */
export function playerUrl(id, start = 0) {
  if (!ID.test(String(id || ''))) return '';
  const from = Math.max(0, Math.floor(Number(start) || 0));
  return `https://www.youtube-nocookie.com/embed/${id}?autoplay=1&rel=0&playsinline=1${from ? `&start=${from}` : ''}`;
}

function el(tag, attrs = {}, ...kids) {
  const node = document.createElement(tag);
  for (const [k, value] of Object.entries(attrs)) node.setAttribute(k, value);
  node.append(...kids);
  return node;
}

/** Opens the pop-up for one card's link. Returns the dialog, or null when the link should just be followed. */
export function openVideo(card) {
  const url = playerUrl(card.dataset.video, card.dataset.videoStart);
  const dialog = document.createElement('dialog');
  if (!url || typeof dialog.showModal !== 'function') return null;
  const title = card.dataset.videoTitle || 'YouTube video';
  dialog.className = 'cvideo-dialog';
  dialog.setAttribute('aria-labelledby', 'cvideo-dialog-title');
  const close = el('button', { type: 'button', class: 'cbutton cbutton-quiet' }, 'Close');
  const out = el('a', { class: 'cbutton', href: card.href, target: '_blank', rel: 'noopener noreferrer' }, 'Watch on YouTube');
  const frame = el('iframe', {
    src: url,
    title,
    allow: 'autoplay; encrypted-media; fullscreen; picture-in-picture',
    allowfullscreen: '',
    referrerpolicy: 'strict-origin-when-cross-origin',
  });
  dialog.append(
    el('div', { class: 'cvideo-bar' }, el('h2', { id: 'cvideo-dialog-title' }, title), close),
    el('div', { class: 'cvideo-frame' }, frame),
    el('div', { class: 'cvideo-foot' }, out),
  );
  // Only a click that starts and ends on the backdrop closes it, so a drag out of the pop-up doesn't.
  let downOnBackdrop = false;
  dialog.addEventListener('pointerdown', (e) => { downOnBackdrop = e.target === dialog; });
  dialog.addEventListener('click', (e) => { if (e.target === dialog && downOnBackdrop) dialog.close(); });
  close.addEventListener('click', () => dialog.close());
  // On YouTube now: the copy here stops.
  out.addEventListener('click', () => setTimeout(() => dialog.close(), 0));
  dialog.addEventListener('close', () => {
    dialog.remove();
    card.focus?.({ preventScroll: true });
  });
  document.body.append(dialog);
  dialog.showModal();
  close.focus();
  return dialog;
}

/** Cards under `root` play in the pop-up, those added later too (a new reply, another thread). */
export function bindVideoCards(root) {
  root.addEventListener('click', (e) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const card = e.target.closest?.('a[data-video]');
    if (card && root.contains(card) && openVideo(card)) e.preventDefault();
  });
  // A video that is gone, or a blocked picture, leaves the dark card and its play button.
  const gone = (img) => { if (img.closest?.('.cvideo-play')) img.dataset.gone = ''; };
  root.addEventListener('error', (e) => { if (e.target?.tagName === 'IMG') gone(e.target); }, true);
  for (const img of root.querySelectorAll('.cvideo-play img')) if (img.complete && !img.naturalWidth && img.currentSrc) gone(img);
}
