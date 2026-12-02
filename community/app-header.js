/**
 * The chat app's header on a page that is not the chat app (src/AdminBuilderPage.php shell: the map maker at
 * /maps/make/ and the level builder at /console/builder/; Austin 2026-11-29). Only the bell, never the chat
 * app: it opens community/notifications.js's panel, asking groddle/v1/notifications with the session's REST
 * nonce. notifications.js loads at the key on this file's script (data-community-v, CommunityPages::ASSET_KEY),
 * so it pairs with the community.css the page loads. The phone menu is the site's own (site/theme.js), as on
 * every page with the header.
 */

const FAILED = 'That didn\'t work. Try again in a moment.';

/** groddle/v1 calls in community.js's shape: { ok, status, data }, never a throw (what notifications.js speaks). */
export function createCall(fetcher = (...a) => fetch(...a)) {
  let nonce = '';
  async function fresh() {
    try {
      const r = await fetcher('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
      const t = (await r.text()).trim();
      nonce = r.ok && /^[0-9a-f]{10}$/.test(t) ? t : '';
    } catch {
      nonce = '';
    }
    return nonce;
  }
  return async function call(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await fresh();
    try {
      const r = await fetcher(`/wp-json/groddle/v1/${path}`, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
        body: body ? JSON.stringify(body) : undefined,
      });
      const data = await r.json().catch(() => null);
      if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
        await fresh();
        return call(path, { method, body }, true);
      }
      return r.ok ? { ok: true, status: r.status, data } : { ok: false, status: r.status, data: { message: data?.message || FAILED, code: data?.code || '' } };
    } catch (e) {
      return { ok: false, status: 0, data: { message: e?.message || FAILED, code: '' } };
    }
  };
}

/** The header's bell (drawn only for a signed-in reader, SiteNav::bell). */
export function wireAppHeader({ call = createCall() } = {}) {
  const appNav = document.querySelector('.site-nav-app');
  if (!appNav) return;
  const v = document.querySelector('script[data-community-v]')?.dataset.communityV;
  if (!appNav.querySelector('[data-notif]') || !v) return;
  import(`/wp-content/themes/groddle/community/notifications.js?v=${encodeURIComponent(v)}`)
    .then((m) => m.startNotifications({ call }))
    .catch((e) => console.warn('notifications', e));
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', () => wireAppHeader());
  else wireAppHeader();
}
