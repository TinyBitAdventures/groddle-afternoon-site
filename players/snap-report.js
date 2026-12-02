/**
 * Report on a public Snap's page (/players/<name>/snaps/<id>/, src/PlayerPages.php
 * snapReportControl; ours, Austin 2026-12-02): "Report this snap" opens a box for why, and Send
 * posts it to groddle/v1/snaps/<owner>/<id>/report (src/SnapModeration.php), a ticket for the
 * administrators with the Snap's picture and caption, never an IM. The box only shows with this
 * script (a report needs it).
 *
 * The REST nonce is the one the page drew; a stale one is swapped for a fresh one from
 * admin-ajax.php?action=rest-nonce, as players/buddy.js does. Send waits a second after the box
 * opens (the game's report windows do the same, report #643), so a report takes a deliberate press.
 */
(() => {
  const NONCE = /^[0-9a-f]{10}$/;
  const ARM_MS = 1000;
  const SAID = {
    reported: 'Thanks. The administrators will look at this snap.',
    already: 'You have already reported this snap.',
    failed: 'That didn\'t send. Try again in a moment.',
  };

  function take(box) {
    const owner = Number(box.dataset.snapOwner) || 0;
    const id = Number(box.dataset.snapId) || 0;
    const open = box.querySelector('[data-snap-report-open]');
    const form = box.querySelector('[data-snap-report-form]');
    const cancel = box.querySelector('[data-snap-report-cancel]');
    const send = form?.querySelector('button[type="submit"]');
    const why = form?.querySelector('textarea');
    const note = box.querySelector('.snap-report-note');
    if (!owner || !id || !open || !form || !cancel || !send || !why || !note) return;
    let nonce = box.dataset.nonce || '';
    let armed = false;
    let timer = 0;
    box.hidden = false;

    const say = (text, bad = false) => {
      note.textContent = text;
      if (bad) note.dataset.tone = 'bad';
      else delete note.dataset.tone;
    };
    const show = (on) => {
      form.hidden = !on;
      open.hidden = on;
      clearTimeout(timer);
      armed = false;
      send.disabled = true;
      if (on) {
        timer = setTimeout(() => { armed = true; send.disabled = false; }, ARM_MS);
        why.focus();
      } else {
        open.focus();
      }
    };

    async function fresh() {
      const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = (await r.text()).trim();
      nonce = r.ok && NONCE.test(t) ? t : '';
      return nonce;
    }

    async function call(retried = false) {
      const r = await fetch(`/wp-json/groddle/v1/snaps/${owner}/${id}/report`, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
        body: JSON.stringify({ why: why.value.slice(0, 500) }),
      });
      const data = await r.json().catch(() => null);
      if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried && (await fresh())) return call(true);
      if (!r.ok) throw new Error(typeof data?.message === 'string' && data.message ? data.message : SAID.failed);
      return data;
    }

    open.addEventListener('click', () => { say(''); show(true); });
    cancel.addEventListener('click', () => show(false));
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!armed) return;
      send.disabled = true;
      say('');
      try {
        const data = await call();
        form.hidden = true;
        open.hidden = true;
        say(data?.status === 'already' ? SAID.already : SAID.reported);
      } catch (err) {
        send.disabled = false;
        say(err?.message || SAID.failed, true);
      }
    });
  }

  for (const box of document.querySelectorAll('[data-snap-report]')) take(box);
})();
