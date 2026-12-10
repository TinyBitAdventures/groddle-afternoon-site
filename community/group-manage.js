/**
 * Managing a group on the website (src/GroupPages.php draws /chat/groups/<id>/ whole; it works without
 * this). With it the page's forms go through the groddle/v1/groups REST routes (src/Groups.php) instead of
 * a form post, and come back to the page in place (chat-nav.js) with what changed said:
 * - About the group: PUT groups/<id> {name, description};
 * - Make officer / Make member: PUT groups/<id>/members/<uid> {role};
 * - Make administrator and Leave group ask first with the page's own words (data-gm-confirm, the same
 *   question the server draws for ?ask=), then PUT {role: "admin"} or DELETE groups/<id>/members;
 * - the server's question (?ask=, drawn when the page was reached that way) is the asking: its form goes
 *   through the routes without asking again.
 * A refusal is said on the page in the route's own words.
 */

/** @param {{ root: Element, call: Function, go: Function, say: Function, failed: string, ask?: (text: string) => boolean }} opts */
export function wireGroupManage({ root, call, go, say, failed, ask = (text) => window.confirm(text) }) {
  const section = root.querySelector('[data-group-manage]');
  if (!section) return () => {};
  const gid = Number(section.dataset.groupManage) || 0;
  const base = `/chat/groups/${gid}/`;
  const log = section.querySelector('.cgroup-log') || section;
  let line = null;
  let busy = false;
  const tell = (text) => {
    if (!line) {
      line = document.createElement('p');
      line.className = 'csaid cgroup-said';
      line.setAttribute('role', 'status');
      line.setAttribute('aria-live', 'polite');
      log.prepend(line);
    }
    say(line, text, true);
    line.scrollIntoView?.({ block: 'nearest' });
  };

  /** One write: the route, then the page again with ?said= (or /chat/ after leaving). */
  async function run(path, method, body, then, button) {
    if (busy) return;
    busy = true;
    if (button) button.disabled = true;
    const r = await call(path, { method, body });
    busy = false;
    if (button) button.disabled = false;
    if (!r.ok) {
      tell(r.data?.message || failed);
      return;
    }
    go(then, { replace: true });
  }

  const handlers = [];
  const on = (el, type, fn) => {
    el.addEventListener(type, fn);
    handlers.push(() => el.removeEventListener(type, fn));
  };

  const edit = section.querySelector('form[data-gm-edit]');
  if (edit) {
    on(edit, 'submit', (e) => {
      e.preventDefault();
      run(`groups/${gid}`, 'PUT', { name: edit.elements.name.value, description: edit.elements.description.value }, `${base}?said=saved`, edit.querySelector('button[type="submit"]'));
    });
  }
  for (const form of section.querySelectorAll('form[data-gm-role]')) {
    on(form, 'submit', (e) => {
      e.preventDefault();
      const uid = Number(form.dataset.gmRole) || 0;
      const role = form.elements.role.value;
      run(`groups/${gid}/members/${uid}`, 'PUT', { role }, `${base}?said=${role}-${uid}`, form.querySelector('button'));
    });
  }
  const handOver = (uid, button) => run(`groups/${gid}/members/${uid}`, 'PUT', { role: 'admin' }, `${base}?said=admin-${uid}`, button);
  const leave = (button) => run(`groups/${gid}/members`, 'DELETE', undefined, '/chat/', button);
  for (const link of section.querySelectorAll('a[data-gm-ask]')) {
    on(link, 'click', (e) => {
      if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      e.stopPropagation();
      if (!ask(link.dataset.gmConfirm || '')) return;
      if (link.dataset.gmAsk === 'leave') leave(link);
      else handOver(Number(link.dataset.gmUid) || 0, link);
    });
  }
  const confirmed = section.querySelector('form[data-gm-confirmed]');
  if (confirmed) {
    on(confirmed, 'submit', (e) => {
      e.preventDefault();
      const button = confirmed.querySelector('button[type="submit"]');
      if (confirmed.elements.role) handOver(Number(confirmed.action.match(/\/members\/(\d+)\/$/)?.[1]) || 0, button);
      else leave(button);
    });
  }
  return () => { for (const off of handlers) off(); };
}
