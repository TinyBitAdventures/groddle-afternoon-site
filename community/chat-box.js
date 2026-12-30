/**
 * The box /chat/ is written in (I899): a message, a thread's reply and an edit. It grows with its lines to
 * eight and then scrolls. Enter sends, on a phone too, as in the game; Shift+Enter starts a new line, and a
 * touch keyboard, which has none, gets a New line button beside Send. A message keeps eight lines at most, and
 * one empty line between two paragraphs (ChatHistory::cleanLines, the realtime server's chat_lines.go and the game's js/chat-lines.js
 * hold the same rule): a longer paste is put right in the box, so you see what will go.
 */

export const LINES_MAX = 8;
const BREAK = /\r\n|[\n-\r\u0085\u2028\u2029]/;

/** PURE: the message as it is said. */
export function chatLines(text) {
  let out = '';
  let n = 0;
  let gap = false;
  for (const raw of String(text ?? '').split(BREAK)) {
    const line = raw.replace(/\s+/g, ' ').trim();
    if (!line) {
      gap = true;
      continue;
    }
    if (n) out += n >= LINES_MAX ? ' ' : gap ? '\n\n' : '\n';
    out += line;
    n += 1;
    gap = false;
  }
  return out;
}

const count = (text) => String(text ?? '').split(BREAK).filter((l) => l.trim()).length;

/** PURE: whether another line may be started: there are words, and not the last line yet. */
export const roomForLine = (text) => count(text) > 0 && count(text) < LINES_MAX;

const NEW_LINE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 6v5a3 3 0 0 1-3 3H6m4-4-4 4 4 4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

/**
 * Binds the textarea `field` of `form`. `grow` and `touch` are community.js's grow and touchKeys(); the New line
 * button goes before `before`. Returns fit(), to call after setting the words from code.
 */
export function bindChatBox(field, { form, grow, touch = false, before = null }) {
  const size = grow(field, LINES_MAX);
  field.setAttribute('enterkeyhint', 'send');
  let button = null;
  const fit = () => {
    if (button) button.hidden = !roomForLine(field.value);
    size();
  };
  field.addEventListener('input', () => {
    if (count(field.value) <= LINES_MAX) return fit();
    const after = field.value.length - field.selectionStart;
    field.value = chatLines(field.value);
    const at = Math.max(0, field.value.length - after);
    field.setSelectionRange(at, at);
    return fit();
  });
  field.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) return;
    const plain = !e.altKey && !e.ctrlKey && !e.metaKey;
    if (plain && e.shiftKey && roomForLine(field.value)) return; // the browser's own new line
    e.preventDefault();
    if (plain && !e.shiftKey) form.requestSubmit();
  });
  if (touch && before) {
    button = document.createElement('button');
    button.type = 'button';
    button.className = 'cx-send cx-new-line';
    button.title = 'New line';
    button.setAttribute('aria-label', 'New line');
    button.innerHTML = NEW_LINE;
    button.addEventListener('pointerdown', (e) => e.preventDefault()); // the keyboard stays up
    button.addEventListener('mousedown', (e) => e.preventDefault());
    button.addEventListener('click', () => {
      if (!roomForLine(field.value)) return;
      field.focus({ preventScroll: true });
      field.setRangeText('\n', field.selectionStart, field.selectionEnd, 'end');
      field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    before.before(button);
  }
  fit();
  return fit;
}
