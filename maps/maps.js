/**
 * The vote buttons on Community maps (/maps/, src/MapsPages.php voteControl): up only, one a
 * player, after playing a map, never on your own (src/MapVotes.php). The page works without this
 * script (the form posts to MapsPages::vote and comes back to the card); with it the button calls
 * groddle/v1/maps/{id}/vote (POST to vote, DELETE to take it back) and changes in place: the count,
 * "Vote" or "You voted", and aria-pressed.
 *
 * The REST nonce is the one the page drew into the form; a stale one is swapped for a fresh one
 * from admin-ajax.php?action=rest-nonce, as players/buddy.js does.
 */
(() => {
  const NONCE = /^[0-9a-f]{10}$/;
  const FAILED = 'That didn\'t work. Try again in a moment.';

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
    let nonce = nonceField.value;
    let busy = false;

    const show = (votes, voted) => {
      doField.value = voted ? 'back' : 'up';
      button.setAttribute('aria-pressed', voted ? 'true' : 'false');
      button.title = voted ? form.dataset.titleVoted : form.dataset.titleVote;
      word.textContent = voted ? form.dataset.labelVoted : form.dataset.labelVote;
      count.textContent = Number(votes).toLocaleString('en-US');
      if (sr) sr.textContent = `, ${votes === 1 ? '1 up-vote' : `${Number(votes).toLocaleString('en-US')} up-votes`}`;
    };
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
      const r = await fetch(`/wp-json/groddle/v1/maps/${encodeURIComponent(id)}/vote`, {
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
        if (r.ok && r.data) show(Number(r.data.votes) || 0, Boolean(r.data.mine?.voted));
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
