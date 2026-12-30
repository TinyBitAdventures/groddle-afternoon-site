/**
 * Your own pictures with a post on the boards (I1343, src/BoardPictures.php): the picture button beside the box
 * (or a picture pasted or dropped there) shows what you chose under your words, each with a Remove, and the form
 * sends them with the post. A big one is made smaller here first (support-files.js preparePicture); the site
 * checks and draws every one again.
 */
const { preparePicture } = await import(`./support-files.js${new URL(import.meta.url).search}`);

export const SAID = Object.freeze({
  chosen: 'Pictures to post',
  remove: (n) => `Remove picture ${n}`,
  removed: 'Picture removed.',
  added: (n) => (n === 1 ? 'Picture added.' : `${n} pictures added.`),
  max: (n) => `A post holds up to ${n} pictures.`,
  unread: 'That file isn\'t a picture this site can read. Use a JPEG, PNG or WebP.',
  small: 'That picture is too small.',
});

const base64 = (file) => new Promise((ok, no) => {
  const r = new FileReader();
  r.onload = () => ok(String(r.result).replace(/^[^,]*,/, ''));
  r.onerror = () => no(r.error);
  r.readAsDataURL(file);
});

/** Wires one form. Returns { any(), list() -> base64 strings, clear(), stop() }; without a button, one with nothing. */
export function wireBoardPictures(form, { say, note }) {
  const button = form?.querySelector('[data-cx-add-pic]');
  if (!button) return { any: () => false, list: async () => [], clear() {}, stop() {} };
  const max = Number(button.dataset.cxAddPic) || 4;
  const why = button.dataset.why || '';
  const field = form.querySelector('textarea');
  let files = [];
  const input = document.createElement('input');
  Object.assign(input, { type: 'file', accept: 'image/jpeg,image/png,image/webp', multiple: true, hidden: true });
  const strip = document.createElement('ul');
  strip.className = 'cx-pics';
  strip.setAttribute('aria-label', SAID.chosen);
  strip.hidden = true;
  form.querySelector('.cx-say').after(strip);
  form.append(input);
  button.hidden = false;

  function draw() {
    for (const img of strip.querySelectorAll('img')) URL.revokeObjectURL(img.src);
    strip.replaceChildren(...files.map((file, i) => {
      const li = document.createElement('li');
      const img = document.createElement('img');
      img.src = URL.createObjectURL(file);
      img.alt = file.name;
      const x = document.createElement('button');
      x.type = 'button';
      x.textContent = '\u00d7';
      x.setAttribute('aria-label', SAID.remove(i + 1));
      x.title = SAID.remove(i + 1);
      x.addEventListener('click', () => {
        files = files.filter((_, n) => n !== i);
        draw();
        say(note, SAID.removed);
        (strip.querySelectorAll('button')[Math.min(i, files.length - 1)] || button).focus();
      });
      li.append(img, x);
      return li;
    }));
    strip.hidden = files.length === 0;
    if (field) field.required = files.length === 0 || form.hasAttribute('data-community-new');
  }

  async function add(chosen) {
    if (why) return void say(note, why, true);
    let words = '';
    let n = 0;
    for (const file of chosen) {
      if (files.length >= max) { words = SAID.max(max); break; }
      const ready = /^image\/(jpeg|png|webp)$/.test(file.type) ? await preparePicture(file) : { unread: true };
      if (ready.unread) words = SAID.unread;
      else if (ready.tooSmall) words = SAID.small;
      else if (files.length < max) { files.push(ready); n += 1; }
    }
    draw();
    say(note, words || (n ? SAID.added(n) : ''), Boolean(words));
  }

  const press = () => (why ? say(note, why, true) : input.click());
  const pick = () => { const all = [...input.files]; input.value = ''; void add(all); field?.focus(); };
  const paste = (e) => {
    const pics = [...(e.clipboardData?.files || [])].filter((f) => f.type.startsWith('image/'));
    if (!pics.length) return;
    e.preventDefault();
    void add(pics);
  };
  const over = (e) => { if ([...(e.dataTransfer?.types || [])].includes('Files')) e.preventDefault(); };
  const drop = (e) => {
    if (!e.dataTransfer?.files?.length) return;
    e.preventDefault();
    void add([...e.dataTransfer.files]);
  };
  button.addEventListener('click', press);
  input.addEventListener('change', pick);
  form.addEventListener('paste', paste);
  form.addEventListener('dragover', over);
  form.addEventListener('drop', drop);
  return {
    any: () => files.length > 0,
    list: () => Promise.all(files.map(base64)),
    clear: () => { files = []; draw(); },
    stop: () => { files = []; draw(); },
  };
}
