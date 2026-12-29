/**
 * "Edit bio" on the player's own page (/players/<name>/, src/PlayerPages.php bioControl; #1975): the
 * game's Menu > Account editor, on the page. The page draws it only for the character signed in; this
 * shows it, opens the form in place and saves through groddle/v1/profile (src/Profiles.php), whose
 * answer is the text as everyone reads it (trimmed, bad words a grawlix). It is put on the page as text.
 *
 * The REST nonce is the one the page drew; a stale one is swapped for a fresh one from
 * admin-ajax.php?action=rest-nonce, as players/buddy.js does. A fresh nonce belongs to whoever is
 * signed in by then, so the call names the character of this page and the site refuses any other.
 */
(() => {
  const NONCE = /^[0-9a-f]{10}$/;
  const SAID = {
    saved: 'Saved.',
    over: (max) => `That is over ${max} characters.`,
    signedOut: 'You are signed out. Sign in from another tab, then press Save again.',
    failed: 'That didn\'t save. Try again in a moment.',
  };

  /** The text as the site keeps it and its length there (the game's js/profiles.js cleanAbout, aboutLength; Profiles::about). */
  const clean = (text) => String(text ?? '')
    .replace(/\r\n?/g, '\n')
    .replace(/[\p{C}]/gu, (c) => (c === '\n' ? c : ''))
    .replace(/\n{3,}/g, '\n\n')
    .trim();
  const lengthOf = (text) => [...clean(text)].length;

  /** The description on the page: text and line breaks, or the line for none. */
  function draw(p, about, empty) {
    p.classList.toggle('profile-empty', about === '');
    p.replaceChildren(...(about || empty).split('\n').flatMap((line, i) => (i ? [document.createElement('br'), line] : [line])));
  }

  function take(box) {
    const bio = document.querySelector('.profile-bio');
    const form = box.querySelector('[data-bio-form]');
    const area = form?.querySelector('textarea');
    // I806: "In Glitch I was ...", saved with it.
    const was = form?.querySelector('[name="was"]');
    const line = document.querySelector('[data-profile-was]');
    const open = box.querySelector('[data-bio-open]');
    const save = box.querySelector('[data-bio-save]');
    const cancel = box.querySelector('[data-bio-cancel]');
    const count = box.querySelector('[data-bio-count]');
    const note = box.querySelector('[data-bio-note]');
    const id = Number(box.dataset.bioEdit) || 0;
    if (!bio || !area || !open || !save || !cancel || !count || !note || !id) return;
    const max = Number(box.dataset.bioMax) || 500;
    let nonce = box.dataset.bioNonce || '';
    let kept = area.defaultValue;
    let keptWas = was?.defaultValue || '';
    let busy = false;

    const say = (text, bad = false) => {
      if (note.textContent !== text) note.textContent = text;
      if (bad) note.dataset.tone = 'bad';
      else delete note.dataset.tone;
    };
    const recount = () => {
      const n = lengthOf(area.value);
      const over = n > max;
      count.textContent = `${n} / ${max}`;
      count.toggleAttribute('data-over', over);
      area.setAttribute('aria-invalid', String(over));
      save.disabled = busy || over;
      return over;
    };
    /** The form or the description, and the keyboard's place in it. */
    const show = (editing) => {
      form.hidden = !editing;
      open.hidden = editing;
      bio.hidden = editing;
      (editing ? area : open).focus();
    };

    async function fresh() {
      const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = (await r.text()).trim();
      nonce = r.ok && NONCE.test(t) ? t : '';
      return nonce;
    }
    async function send(about, retried = false) {
      const r = await fetch('/wp-json/groddle/v1/profile', {
        method: 'PUT',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
        body: JSON.stringify({ id, about, ...(was ? { was: was.value } : {}) }),
      });
      const data = await r.json().catch(() => null);
      if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce') {
        if (!retried && (await fresh())) return send(about, true);
        throw new Error(SAID.signedOut);
      }
      if (r.status === 401) throw new Error(SAID.signedOut);
      if (!r.ok || typeof data?.about !== 'string') throw new Error(data?.message || SAID.failed);
      const next = r.headers.get('X-WP-Nonce');
      if (next && NONCE.test(next)) nonce = next;
      keptWas = typeof data.was === 'string' ? data.was : keptWas;
      return data.about;
    }

    open.addEventListener('click', () => {
      area.value = kept;
      if (was) was.value = keptWas;
      say('');
      recount();
      show(true);
    });
    cancel.addEventListener('click', () => {
      if (busy) return;
      say('');
      show(false);
    });
    area.addEventListener('input', () => {
      if (recount()) say(SAID.over(max), true);
      else say('');
    });
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (busy || recount()) return;
      busy = true;
      save.disabled = true;
      area.readOnly = true;
      save.textContent = 'Saving…';
      let failed = '';
      try {
        kept = await send(area.value);
        draw(bio, kept, box.dataset.bioEmpty || '');
        const said = line?.querySelector('[data-was-line]');
        if (said) {
          said.textContent = said.dataset.wasLine.replace('%s', () => keptWas);
          line.hidden = !keptWas;
        }
      } catch (err) {
        // A dropped connection is a TypeError in the browser's own words.
        failed = err instanceof TypeError ? SAID.failed : err?.message || SAID.failed;
      }
      busy = false;
      area.readOnly = false;
      save.textContent = 'Save';
      recount();
      if (failed) area.focus();
      else show(false);
      say(failed || SAID.saved, failed !== '');
    });

    box.hidden = false;
  }

  for (const box of document.querySelectorAll('[data-bio-edit]')) take(box);
})();
