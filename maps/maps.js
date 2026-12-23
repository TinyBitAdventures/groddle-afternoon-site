/**
 * The vote buttons on Community maps (/maps/, src/MapsPages.php voteControl): up only, one a
 * player, after playing a map (src/MapVotes.php). The page works without this
 * script (the form posts to MapsPages::vote and comes back to the card); with it the button calls
 * groddle/v1/maps/{id}/vote (POST to vote, DELETE to take it back) and changes in place: the count,
 * "Vote" or "You voted", and aria-pressed. A map with versions has a button for each (data-map-v) under the
 * card's own, which votes for the version Play opens and counts players over all of them: a press on any of them
 * sets the others it changes.
 *
 * The REST nonce is the one the page drew into the form; a stale one is swapped for a fresh one
 * from admin-ajax.php?action=rest-nonce, as players/buddy.js does.
 */
(() => {
  const NONCE = /^[0-9a-f]{10}$/;
  const FAILED = 'That didn\'t work. Try again in a moment.';

  const all = [];

  /** What one press changed, on every button of that map: its version's own count, and the card's total. */
  function settle(data, { id, card }) {
    const voted = Boolean(data.mine?.voted);
    const main = card?.querySelector('.map-version-main')?.dataset.mapVersionMain || '';
    for (const b of all) {
      if (b.id !== id) continue;
      if (b.v) { if (b.v === data.version) b.show(Number(data.versionVotes) || 0, voted); } else b.show(Number(data.votes) || 0, main && data.version !== main ? null : voted);
    }
    // The total with no button (the version Play opens is not played yet).
    const total = card?.querySelector('.map-meta [data-map-votes] .map-vote-n');
    if (total) total.textContent = Number(data.votes || 0).toLocaleString('en-US');
  }

  function take(form) {
    const id = form.dataset.mapId || '';
    const button = form.querySelector('button');
    const doField = form.querySelector('input[name="do"]');
    const nonceField = form.querySelector('input[name="_wpnonce"]');
    const count = form.querySelector('.map-vote-n');
    const word = form.querySelector('.map-vote-word');
    const sr = form.querySelector('.map-vote-sr');
    const note = form.querySelector('.map-vote-note');
    if (!id || !button || !doField || !nonceField || !count || !word) return;
    const v = form.dataset.mapV || '';
    let nonce = nonceField.value;
    let busy = false;

    const show = (votes, now) => {
      const voted = now ?? button.getAttribute('aria-pressed') === 'true';
      doField.value = voted ? 'back' : 'up';
      button.setAttribute('aria-pressed', voted ? 'true' : 'false');
      button.title = voted ? form.dataset.titleVoted : form.dataset.titleVote;
      word.textContent = voted ? form.dataset.labelVoted : form.dataset.labelVote;
      count.textContent = Number(votes).toLocaleString('en-US');
      if (sr) sr.textContent = `, ${votes === 1 ? '1 up-vote' : `${Number(votes).toLocaleString('en-US')} up-votes`}${v ? ` for v${v}` : ''}`;
    };
    all.push({ id, v, show, card: form.closest('.map-card') });
    const say = (text) => {
      if (!note) return;
      note.textContent = text;
      note.classList.toggle('maps-sr', !text);
    };

    async function fresh() {
      const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = (await r.text()).trim();
      nonce = r.ok && NONCE.test(t) ? t : '';
      return nonce;
    }

    async function call(up, retried = false) {
      const r = await fetch(`/wp-json/groddle/v1/maps/${encodeURIComponent(id)}/vote${v ? `?v=${encodeURIComponent(v)}` : ''}`, {
        method: up ? 'POST' : 'DELETE',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'X-WP-Nonce': nonce },
      });
      const data = await r.json().catch(() => null);
      if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried && (await fresh())) return call(up, true);
      const next = r.headers.get('X-WP-Nonce');
      if (next && NONCE.test(next)) nonce = next;
      return { ok: r.ok, data, message: data?.message || '' };
    }

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (busy) return;
      busy = true;
      button.disabled = true;
      say('');
      try {
        const r = await call(doField.value !== 'back');
        if (r.ok && r.data) settle(r.data, { id, card: form.closest('.map-card') });
        else say(r.message || FAILED);
      } catch {
        say(FAILED);
      } finally {
        busy = false;
        button.disabled = false;
      }
    });
  }

  for (const form of document.querySelectorAll('[data-map-vote]')) take(form);
})();
