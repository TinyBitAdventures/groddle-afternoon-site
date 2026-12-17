/**
 * The console's Moderation tab (src/Moderation.php, ModReports.php, ModTokens.php; Austin 2026-11-09:
 * "Put Grok Bot in charge of keeping the game safe"): what the game's signals flagged, what the
 * moderators did (Grok Bot's lines marked, with Undo where there is one), the restrictions that stand
 * (Lift), and Grok Bot's token (made and revoked here, shown once).
 *
 * Its own module beside console.js: it fills the Moderation tab's panel and keeps its own REST nonce.
 * Everything goes through groddle/v1/mod/* with the session, as Grok Bot's token does with its bearer
 * secret. No IM's words ever show here (Austin 2026-11-09: IM reports were scrapped; the privacy
 * policy promises only an IM's two players read it): IM spam shows as flags (counts, no words) and
 * is handled with an IM pause, a ban or a purge.
 */

/** The outcomes a flag resolves with (Moderation::OUTCOMES), in words. */
export const OUTCOME_WORDS = Object.freeze({
  no_action: 'No action needed',
  warned: 'Warned',
  silenced: 'Silenced',
  im_restricted: 'IMs paused',
  purged: 'Purged',
  line_deleted: 'Line deleted',
  banned: 'Banned',
  escalated: 'Escalated to Austin',
  duplicate: 'Duplicate',
});

/** What an action line says, in words. */
export const ACTION_WORDS = Object.freeze({
  silence: 'Silenced', im_restrict: 'Restricted IMs', lift: 'Lifted', ban: 'Banned', unban: 'Unbanned', hold: 'Placed Safety Hold', unhold: 'Released Safety Hold', delete_line: 'Deleted a line',
  purge: 'Purged', notice: 'Sent a notice', resolve: 'Resolved a flag', review: 'Reviewed', undo: 'Undid', token_create: 'Made a token', token_revoke: 'Revoked a token',
});

/** PURE: an action line's words. */
export function actionWords(a) {
  const d = a.detail || {};
  const bits = [ACTION_WORDS[a.action] || a.action];
  if (a.player) bits.push(a.player.name);
  if (d.scope) bits.push(`(${String(d.scope).replace(',', ' and ')})`);
  if (d.hours === 0 && (a.action === 'silence' || a.action === 'im_restrict')) bits.push('with no end');
  else if (d.hours) bits.push(`for ${d.hours} h`);
  if (a.action === 'purge') bits.push(d.hours ? `(last ${d.hours} h)` : '(everything)');
  if (a.action === 'resolve' && d.outcome) bits.push(`#${d.report}: ${OUTCOME_WORDS[d.outcome] || d.outcome}`);
  if (a.action === 'review' && d.status) bits.push(`(${d.status}${d.snoozeDays ? `, snoozed ${d.snoozeDays}d` : ''})`);
  if (a.action === 'undo' && d.undid) bits.push(`(${ACTION_WORDS[d.undid] || d.undid})`);
  if (d.refused) bits.push(`refused: ${d.refused}`);
  return bits.join(' ');
}

function el(tag, attrs = {}, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'text') n.textContent = String(v);
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else n.setAttribute(k, v === true ? '' : String(v));
  }
  for (const k of kids) if (k != null) n.append(k);
  return n;
}

function createApi() {
  let nonce = '';
  async function fresh() {
    const r = await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin', cache: 'no-store' });
    const t = (await r.text()).trim();
    nonce = r.ok && /^[0-9a-f]{10}$/.test(t) ? t : '';
  }
  async function call(path, { method = 'GET', body } = {}, retried = false) {
    if (!nonce) await fresh();
    const r = await fetch(`/wp-json/groddle/v1/mod/${path}`, {
      method, credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': nonce, ...(body ? { 'Content-Type': 'application/json' } : {}) },
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await r.json().catch(() => null);
    if (r.status === 403 && data?.code === 'rest_cookie_invalid_nonce' && !retried) {
      nonce = '';
      return call(path, { method, body }, true);
    }
    if (!r.ok) throw Object.assign(new Error(data?.message || 'That did not work.'), { status: r.status, code: data?.code });
    return data;
  }
  return { call };
}

function boot() {
  const panel = document.querySelector('[data-console-tabpanel="moderation"]');
  if (!panel || panel.querySelector('[data-mod-flags]')) return;
  const api = createApi();
  const when = (iso) => (iso ? new Date(iso).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
  const status = el('p', { class: 'console-sub', role: 'status', 'aria-live': 'polite', 'data-mod-status': '' });
  const say = (t) => { status.textContent = t; };

  // —— Flags (the queue) ——
  const flagList = el('ul', { class: 'console-list console-draftlist', 'data-mod-flags': '', 'aria-label': 'Flags' });
  const flagEmpty = el('p', { class: 'console-empty', hidden: true }, 'No flags. The game raises one when a player sends IMs to many players, piles up refused IMs or lines, or is blocked by several players in a day.');
  const showAll = el('input', { type: 'checkbox', 'data-mod-all': '' });
  const flagsSection = el('section', { class: 'console-panel', 'aria-labelledby': 'console-mod-flags-title' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-mod-flags-title' }, 'Flags ', el('span', { class: 'console-count console-count-unread', 'data-mod-open': '' })),
      el('p', { class: 'console-hint' }, 'What the game counted, never what anyone wrote: no IM\'s words reach moderation.'),
      el('label', { class: 'console-check' }, showAll, ' Show resolved too')),
    status, flagList, flagEmpty);

  // —— Actions ——
  const actionList = el('ul', { class: 'console-list console-draftlist', 'data-mod-actions': '', 'aria-label': 'Moderators\' log' });
  const actionEmpty = el('p', { class: 'console-empty', hidden: true }, 'No moderation yet.');
  const onlyGrok = el('input', { type: 'checkbox', 'data-mod-only-grok': '' });
  const actionsSection = el('section', { class: 'console-panel', 'aria-labelledby': 'console-mod-actions-title' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-mod-actions-title' }, 'Moderators\' log'),
      el('p', { class: 'console-hint' }, 'Every call Grok Bot\'s token makes and every action taken here. Silences, IM pauses and bans can be undone; a purge or a deleted line is final.'),
      el('label', { class: 'console-check' }, onlyGrok, ' Grok Bot only')),
    actionList, actionEmpty);

  // —— Standing restrictions ——
  const restrictionList = el('ul', { class: 'console-list console-draftlist', 'data-mod-restrictions': '', 'aria-label': 'Restrictions' });
  const restrictionEmpty = el('p', { class: 'console-empty', hidden: true }, 'Nobody is silenced or has IMs paused.');
  const restrictionsSection = el('section', { class: 'console-panel', 'aria-labelledby': 'console-mod-restrictions-title' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'console-mod-restrictions-title' }, 'Silenced and IM-paused')),
    restrictionList, restrictionEmpty);

  // —— Tokens ——
  const tokenList = el('ul', { class: 'console-list console-keylist', 'data-mod-tokens': '', 'aria-label': 'Moderator tokens' });
  const tokenEmpty = el('p', { class: 'console-empty', hidden: true }, 'No moderator token yet.');
  const tokenLabel = el('input', { id: 'console-mod-token-label', type: 'text', maxlength: '60', required: true, autocomplete: 'off', value: 'Grok Bot' });
  const capRead = el('input', { type: 'checkbox', value: 'read', checked: true });
  const capMod = el('input', { type: 'checkbox', value: 'moderate', checked: true });
  const tokenForm = el('form', { class: 'console-reply console-newkey', 'data-mod-token-form': '' },
    el('label', { for: 'console-mod-token-label' }, 'Label'), tokenLabel,
    el('fieldset', { class: 'console-key-scopes' }, el('legend', {}, 'What it may do'),
      el('label', { class: 'console-check console-key-scope' }, capRead, ' Read the feed'),
      el('label', { class: 'console-check console-key-scope' }, capMod, ' Moderate')),
    el('div', { class: 'console-reply-foot' }, el('span', { class: 'console-sub' }, 'A token reaches groddle/v1/mod/* only: never the console, Minn Admin or another admin route, and it never acts on an administrator.'), el('button', { type: 'submit', class: 'console-primary' }, 'Make token')));
  const secretBox = el('textarea', { class: 'console-key-secret', readonly: true, rows: '2', 'aria-label': 'The new moderator token', 'data-mod-token-secret': '' });
  const shown = el('div', { class: 'console-key-shown', hidden: true, role: 'region', 'aria-label': 'The new token' },
    el('p', {}, el('b', {}, 'Shown once. '), 'Give it to Grok Bot as its bearer token (Authorization: Bearer …). The site keeps only its hash.'), secretBox);
  const tokensSection = el('section', { class: 'console-panel console-keys', 'aria-labelledby': 'console-mod-tokens-title' },
    el('div', { class: 'console-panel-head' }, el('h2', { id: 'console-mod-tokens-title' }, 'Moderator tokens'),
      el('p', { class: 'console-hint' }, 'Grok Bot\'s credential. Revoking stops it at once.')),
    tokenList, tokenEmpty, shown, tokenForm);

  // —— Player Behavior Audit Dashboard (PlayerAudit) ——
  let auditDays = 14;
  let auditFilter = 'unreviewed';
  let auditQuery = '';
  let inspectedId = 0;

  const auditDaysSel = el('select', { 'aria-label': 'Audit window', 'data-mod-audit-days': '' },
    el('option', { value: '7' }, 'Last 7 days'),
    el('option', { value: '14', selected: true }, 'Last 14 days'),
    el('option', { value: '30' }, 'Last 30 days'));
  const auditFilterSel = el('select', { 'aria-label': 'Audit filter', 'data-mod-audit-filter': '' },
    el('option', { value: 'unreviewed', selected: true }, 'Unreviewed signals'),
    el('option', { value: 'flagged' }, 'Medium & High (20+)'),
    el('option', { value: 'watch' }, 'Watchlist'),
    el('option', { value: 'all' }, 'All active with signals'));
  const auditSearch = el('input', { type: 'search', class: 'console-input', placeholder: 'Lookup player name or ID...', 'aria-label': 'Search player for audit', 'data-mod-audit-search': '' });
  const auditRefresh = el('button', { type: 'button', class: 'console-small', onclick: () => loadAudit() }, 'Refresh');
  const auditStatsBar = el('div', { class: 'mod-audit-totals', 'data-mod-audit-totals': '' });
  const auditList = el('ul', { class: 'console-list console-draftlist mod-audit-list', 'data-mod-audit-list': '', 'aria-label': 'Players sorted by risk score' });
  const auditEmpty = el('p', { class: 'console-empty', hidden: true }, 'No players match this audit filter. Try switching to "All active with signals" or search any player by name.');
  const auditDetailBox = el('div', { class: 'mod-audit-detail', hidden: true, 'data-mod-audit-detail': '' });

  const auditControls = el('div', { class: 'mod-audit-controls' }, auditDaysSel, auditFilterSel, auditSearch, auditRefresh);
  const auditSection = el('section', { class: 'console-panel mod-audit-panel', 'aria-labelledby': 'console-mod-audit-title' },
    el('div', { class: 'console-panel-head' },
      el('h2', { id: 'console-mod-audit-title' }, 'Player Behavior Audit'),
      el('p', { class: 'console-hint' }, 'Sorted by behavioral risk signals (playtime vs messaging, private IM share, door knocking, external house keys, blocks, reports, network peers). Zero IM words are ever read.')),
    auditControls, auditStatsBar, auditDetailBox, auditList, auditEmpty);

  panel.append(auditSection, flagsSection, actionsSection, restrictionsSection, tokensSection);

  const tierChipClass = (tier) => (tier === 'high' ? 'mod-tier-high' : tier === 'medium' ? 'mod-tier-med' : tier === 'low' ? 'mod-tier-low' : 'mod-tier-clean');

  function auditRow(row) {
    const p = row.player;
    const st = row.stats;
    const scoreChip = el('span', { class: `console-chip ${tierChipClass(row.tier)}`, text: `Score ${row.score} (${row.tier})` });
    const badges = [
      scoreChip,
      el('b', { text: ` ${p.name}` }),
      el('span', { class: 'console-sub', text: ` #${p.id} · Lv ${p.level}${p.accountDays != null ? ` · ${p.accountDays}d old` : ''}${p.region ? ` · ${p.region}` : ''}` }),
    ];
    if (row.ban) badges.push(el('span', { class: 'console-chip mod-tier-high', text: row.ban.until ? `Temp banned until ${when(row.ban.until)}` : 'Banned' }));
    if (row.review?.status === 'watch') badges.push(el('span', { class: 'console-chip console-chip-working', text: 'Watchlist' }));
    else if (row.review?.status === 'trusted') badges.push(el('span', { class: 'console-chip mod-tier-clean', text: 'Trusted' }));
    else if (row.snoozed) badges.push(el('span', { class: 'console-chip console-chip-closed', text: 'Reviewed' }));

    const metrics = el('div', { class: 'mod-audit-metrics' },
      el('span', { class: 'mod-metric', text: `Play: ${st.playHours}h` }),
      el('span', { class: 'mod-metric', text: `IMs: ${st.imSent} (${st.imShare}% private, ${st.imPartners} ppl)` }),
      el('span', { class: 'mod-metric', text: `Public: ${st.publicTotal}` }),
      el('span', { class: `mod-metric${st.knocksPush > 0 || st.knocksTotal >= 6 ? ' is-warn' : ''}`, text: `Knocks: ${st.knocksTotal}${st.knocksPush > 0 ? ` (${st.knocksPush} pushed)` : ''}` }),
      el('span', { class: `mod-metric${st.externalStrangerKeys > 0 ? ' is-warn' : ''}`, text: `Keys: ${st.keysGiven} given / ${st.keysHeld} held${st.externalKeys > 0 ? ` (${st.externalKeys} ext)` : ''}` }),
      st.blocksReceived > 0 ? el('span', { class: 'mod-metric is-warn', text: `Blocked by: ${st.blocksReceived}` }) : null,
      st.playerReports > 0 ? el('span', { class: 'mod-metric is-warn', text: `Reports: ${st.playerReports}` }) : null,
    );

    const sigs = row.signals.length
      ? el('div', { class: 'mod-audit-sigs' }, ...row.signals.map((s) => el('span', { class: 'mod-sig-tag', title: s.summary, text: `${s.label} (+${s.points})` })))
      : el('span', { class: 'console-sub', text: 'No risk signals in this window.' });

    const acts = el('div', { class: 'console-draft-acts' },
      el('button', { type: 'button', class: 'console-small', 'data-mod-inspect': String(p.id), onclick: () => inspectPlayer(p.id) }, inspectedId === p.id ? 'Viewing Audit' : 'Inspect'));

    return el('li', { class: `console-draft mod-audit-row${inspectedId === p.id ? ' is-selected' : ''}`, 'data-mod-audit-player': String(p.id) },
      el('div', { class: 'console-draft-top' }, ...badges),
      metrics,
      sigs,
      row.review?.note ? el('span', { class: 'console-sub', text: `Mod note (${row.review.by}): ${row.review.note}` }) : null,
      acts);
  }

  function renderDetail(d) {
    const p = d.player;
    const kTot = d.knocks?.totals || {};
    const pubTotal = (d.publicChat?.byRoom || []).reduce((sum, r) => sum + r.count, 0) + (d.publicChat?.boardPosts || 0);
    const imSent = (d.imPartners || []).reduce((sum, r) => sum + r.sentByPlayer, 0);
    const imRecv = (d.imPartners || []).reduce((sum, r) => sum + r.sentByOther, 0);
    const totalMsgs = imSent + pubTotal;
    const imPct = totalMsgs > 0 ? Math.round((imSent / totalMsgs) * 100) : 0;

    const closeBtn = el('button', { type: 'button', class: 'console-small', onclick: () => { inspectedId = 0; auditDetailBox.hidden = true; loadAudit(); } }, 'Close');
    const chatLink = el('a', { class: 'console-small', href: `/console/chat/?player=${p.id}`, target: '_blank', rel: 'noopener' }, 'Open Public Chat Log');

    const head = el('div', { class: 'mod-detail-head' },
      el('div', {},
        el('h3', {}, `${p.name} `, el('span', { class: `console-chip ${tierChipClass(d.tier)}`, text: `Score ${d.score} (${d.tier})` }),
          d.safetyHold ? el('span', { class: 'console-chip console-chip-urgent', title: d.safetyHold.reason, text: 'SAFETY HOLD (Preserved)' }) : null,
          d.ban ? el('span', { class: 'console-chip mod-tier-high', text: d.ban.until ? `Temp banned until ${when(d.ban.until)}` : 'Permanently banned' }) : null),
        el('p', { class: 'console-sub', text: `ID #${p.id} · Level ${p.level} · ${p.accountDays} days old · ${p.playHours} h played · ${p.saveVersion} saves${p.region ? ` · Region ${p.region}` : ''}${p.lastActive ? ` · Last active ${when(p.lastActive)}` : ''}` })),
      el('div', { class: 'console-draft-acts' }, chatLink, closeBtn));

    // 1. Signal breakdown
    const sigSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, `Triggered Signals (last ${d.days} days)`),
      d.signals.length
        ? el('ul', { class: 'mod-detail-list' }, ...d.signals.map((s) => el('li', {}, el('b', { text: `${s.label} (+${s.points}): ` }), s.summary)))
        : el('p', { class: 'console-sub', text: 'No behavioral risk signals triggered.' }));

    // 2. Playtime vs Communication & IM vs Public split
    const roomsStr = (d.publicChat?.byRoom || []).map((r) => `${r.room}: ${r.count}`).join(', ') || 'none';
    const splitSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, 'Play vs. Social & Private vs. Public Split'),
      el('div', { class: 'mod-split-bar', title: `Private IMs ${imPct}% vs Public ${100 - imPct}%` },
        el('div', { class: 'mod-split-im', style: `width:${imPct}%` }),
        el('div', { class: 'mod-split-pub', style: `width:${100 - imPct}%` })),
      el('p', { class: 'console-sub', text: `Playtime: ${p.playHours} h (Lv ${p.level}) · Private IMs sent: ${imSent}, received: ${imRecv} (${imPct}% of outgoing msgs, ${(d.imPartners || []).length} partners) · Public chat/groups/boards: ${pubTotal} (${roomsStr}; board posts: ${d.publicChat?.boardPosts || 0})` }));

    // 3. Door knocking breakdown
    const knockRows = d.knocks?.byOwner || [];
    const knockSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, `Door Knocks (${kTot.total || 0} total)`),
      el('p', { class: 'console-sub', text: `Sent: ${kTot.sent || 0} · Allowed: ${kTot.allow || 0} · Denied: ${kTot.deny || 0} · Timed out: ${kTot.timeout || 0} · Cooldown hits: ${kTot.cooldown || 0} · Locked: ${kTot.locked || 0} · Blocked: ${kTot.blocked || 0} · Away/Offline: ${(kTot.away || 0) + (kTot.offline || 0)}` }),
      knockRows.length
        ? el('ul', { class: 'mod-detail-list' }, ...knockRows.map((k) => el('li', {},
          el('b', { text: k.owner.name }), ` (${k.place || 'door'}${k.sameHousehold ? ', same household' : ''}): ${k.total} events (sent ${k.sent}, let in ${k.allow}, denied ${k.deny}, timeout ${k.timeout}, cooldown ${k.cooldown}, locked ${k.locked}, blocked ${k.blocked})`)))
        : el('p', { class: 'console-sub', text: 'No door knocks recorded in this window yet.' }));

    // 4. House & Apartment Keys
    const keyItem = (k, dir) => el('li', {},
      `${dir} `, el('b', { text: k.player.name }), ` (${k.place}) · `,
      el('span', { class: `console-chip ${k.sameHousehold ? 'mod-tier-clean' : (k.isBuddy ? 'mod-tier-low' : 'mod-tier-high')}`, text: k.sameHousehold ? 'Same household' : (k.isBuddy ? 'External buddy' : 'External stranger') }),
      el('span', { class: 'console-sub', text: ` · ${when(k.grantedAt)}${k.region ? ` · ${k.region}` : ''}` }));
    const keysGiven = d.keys?.given || [];
    const keysHeld = d.keys?.held || [];
    const keysSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, `House & Apartment Keys (${keysGiven.length} given, ${keysHeld.length} held)`),
      keysGiven.length || keysHeld.length
        ? el('ul', { class: 'mod-detail-list' },
          ...keysGiven.map((k) => keyItem(k, 'Gave key to')),
          ...keysHeld.map((k) => keyItem(k, 'Holds key from')))
        : el('p', { class: 'console-sub', text: 'No active house or apartment keys.' }));

    // 5. IM Partners (metadata only, zero text)
    const imPartners = d.imPartners || [];
    const imSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, `IM Partners (${imPartners.length}, counts only, no text read)`),
      imPartners.length
        ? el('ul', { class: 'mod-detail-list' }, ...imPartners.map((ip) => el('li', {},
          el('b', { text: ip.with.name }),
          ` · sent ${ip.sentByPlayer}, received ${ip.sentByOther} · `,
          ip.sameHousehold ? 'same household' : (ip.isBuddy ? 'buddy' : 'non-buddy'),
          ip.sentByPlayer >= 5 && ip.sentByOther <= 1 ? el('span', { class: 'console-chip mod-tier-med', text: ' one-sided' }) : null)))
        : el('p', { class: 'console-sub', text: 'No IM activity in this window.' }));

    // 6. Network / Household Cluster + Blocks + Gifts
    const peers = d.network?.peers || [];
    const loginChars = (p.login?.characters || []).map((c) => `${c.name}${c.retired ? ' (retired)' : ''}`).join(', ');
    const netSection = el('div', { class: 'mod-detail-block' },
      el('h4', {}, `Account, Household & Friction`),
      loginChars ? el('p', { class: 'console-sub', text: `Same login characters: ${loginChars}` }) : null,
      peers.length
        ? el('ul', { class: 'mod-detail-list' }, ...peers.map((np) => el('li', {},
          'Same /24 subnet: ', el('b', { text: np.player.name }),
          np.sameLogin ? ' (same login)' : ' (different login)',
          np.banned ? el('span', { class: 'console-chip mod-tier-high', text: ' BANNED' }) : null,
          el('span', { class: 'console-sub', text: ` · ${np.region || 'region n/a'} · last seen ${when(np.lastSeen)}` }))))
        : el('p', { class: 'console-sub', text: d.network?.subnetCount ? 'No other logins seen on their subnet hash.' : 'Subnet hash will populate on next sign-in.' }),
      el('p', { class: 'console-sub', text: `Blocked by (${(d.blocks?.blockedBy || []).length}): ${(d.blocks?.blockedBy || []).map((b) => b.player.name).join(', ') || 'none'} · Blocking (${(d.blocks?.blocking || []).length}): ${(d.blocks?.blocking || []).map((b) => b.player.name).join(', ') || 'none'}` }),
      (d.gifts || []).length
        ? el('p', { class: 'console-sub', text: `Top gift/parcel partners: ${d.gifts.slice(0, 6).map((g) => `${g.with.name} (${g.sent} out / ${g.recv} in${g.sameHousehold ? ', household' : ''})`).join('; ')}` })
        : null);

    // 7. Moderator Review & Enforcement Bar
    const revStatus = el('select', { 'aria-label': 'Review status' },
      el('option', { value: 'reviewed', selected: (d.review?.status || 'reviewed') === 'reviewed' }, 'Reviewed (snooze)'),
      el('option', { value: 'watch', selected: d.review?.status === 'watch' }, 'Keep on Watchlist'),
      el('option', { value: 'trusted', selected: d.review?.status === 'trusted' }, 'Trusted / Known Safe'));
    const revSnooze = el('select', { 'aria-label': 'Snooze duration' },
      el('option', { value: '14', selected: true }, 'Snooze 14 days'),
      el('option', { value: '30' }, 'Snooze 30 days'),
      el('option', { value: '90' }, 'Snooze 90 days'),
      el('option', { value: '0' }, 'No snooze'));
    const revNote = el('input', { type: 'text', class: 'console-input', maxlength: '500', value: d.review?.note || '', placeholder: 'Private moderator note (e.g. family account, spoke with parent)...' });
    const revForm = el('form', { class: 'mod-review-form' },
      revStatus, revSnooze, revNote,
      el('button', { type: 'submit', class: 'console-primary' }, 'Save review'));
    revForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      await act(`audit/${p.id}/review`, { status: revStatus.value, snoozeDays: Number(revSnooze.value) || 0, note: revNote.value.trim() }, () => { inspectPlayer(p.id); loadAudit(); });
    });

    const banDur = el('select', { 'aria-label': 'Ban duration' },
      el('option', { value: '24' }, 'Temp ban 24 h'),
      el('option', { value: '72' }, 'Temp ban 3 days'),
      el('option', { value: '168' }, 'Temp ban 7 days'),
      el('option', { value: '720' }, 'Temp ban 30 days'),
      el('option', { value: '0' }, 'Permanent ban'));
    const enforceBar = el('div', { class: 'console-draft-acts mod-enforce-bar' },
      el('button', { type: 'button', class: 'console-small', onclick: () => { const text = ask(`In-game notice to ${p.name}:`, ''); if (text) act('notice', { player: p.id, text }); } }, 'Send notice'),
      el('button', { type: 'button', class: 'console-small', onclick: () => { const reason = ask('Reason for buddies-only IMs (7 days):', 'Boundary safety review'); if (reason) act('im_restrict', { player: p.id, scope: 'buddies', hours: 168, reason }, () => inspectPlayer(p.id)); } }, 'IMs buddies-only 7d'),
      el('button', { type: 'button', class: 'console-small', onclick: () => { const reason = ask('Reason to pause all IMs (24h):', 'Moderation review'); if (reason) act('im_restrict', { player: p.id, scope: 'all', hours: 24, reason }, () => inspectPlayer(p.id)); } }, 'Pause IMs 24h'),
      el('button', { type: 'button', class: 'console-small', onclick: () => { const reason = ask('Reason to silence chat (24h):', 'Moderation review'); if (reason) act('silence', { player: p.id, scope: 'all', hours: 24, reason }, () => inspectPlayer(p.id)); } }, 'Silence 24h'),
      banDur,
      el('button', { type: 'button', class: 'console-small', onclick: () => {
        const hrs = Number(banDur.value) || 0;
        const label = hrs > 0 ? `temp-ban ${p.name} for ${hrs} hours` : `permanently ban ${p.name}`;
        const reason = ask(`Reason to ${label}:`, 'Safety / moderation review');
        if (reason && globalThis.confirm?.(`Are you sure you want to ${label}? They are signed out immediately.`)) {
          act('ban', { player: p.id, hours: hrs, reason }, () => { inspectPlayer(p.id); loadAudit(); });
        }
      } }, 'Apply ban'),
      d.ban ? el('button', { type: 'button', class: 'console-small', onclick: () => { const reason = ask(`Reason to unban ${p.name}:`, 'Ban lifted'); if (reason) act('unban', { player: p.id, reason }, () => { inspectPlayer(p.id); loadAudit(); }); } }, 'Unban') : null,
      d.safetyHold
        ? el('button', { type: 'button', class: 'console-small', onclick: () => { const reason = ask(`Reason to release Safety Hold on ${p.name}:`, 'Hold review complete'); if (reason && globalThis.confirm?.(`Release Safety Hold on ${p.name}? Their account stays banned unless you also unban them.`)) act('unhold', { player: p.id, reason }, () => { inspectPlayer(p.id); loadAudit(); }); } }, 'Release Safety Hold')
        : el('button', { type: 'button', class: 'console-small console-danger', onclick: () => { const reason = ask(`Reason to place Safety Hold on ${p.name} (freezes login and preserves all chat/IM records):`, 'Child safety / legal preservation'); if (reason && globalThis.confirm?.(`Place Safety Hold on ${p.name}? This freezes their account immediately and locks their chat/IM records against purging or auto-pruning.`)) act('hold', { player: p.id, reason }, () => { inspectPlayer(p.id); loadAudit(); }); } }, 'Safety Hold (Freeze & Preserve)'),
      el('button', { type: 'button', class: 'console-small', disabled: Boolean(d.safetyHold), title: d.safetyHold ? 'Blocked while Safety Hold is active' : null, onclick: () => { const reason = ask(`Reason to purge last 24h of ${p.name}'s messages (FINAL):`, 'Abuse purge'); if (reason && globalThis.confirm?.(`Purge everything ${p.name} said in the last 24 hours? This cannot be undone.`)) act('purge', { player: p.id, hours: 24, reason }); } }, 'Purge 24h'),
    );

    const actionBlock = el('div', { class: 'mod-detail-block' },
      el('h4', {}, 'Moderator Decision & Review'),
      revForm,
      p.admin ? el('p', { class: 'console-sub', text: 'Administrator accounts cannot be restricted or banned here.' }) : enforceBar);

    auditDetailBox.replaceChildren(head, sigSection, splitSection, knockSection, keysSection, imSection, netSection, actionBlock);
    auditDetailBox.hidden = false;
  }

  async function inspectPlayer(uid) {
    inspectedId = uid;
    auditDetailBox.hidden = false;
    auditDetailBox.replaceChildren(el('p', { class: 'console-sub', text: `Loading behavioral audit for #${uid}...` }));
    try {
      const data = await api.call(`audit/${uid}?days=${auditDays}`);
      renderDetail(data);
    } catch (err) {
      auditDetailBox.replaceChildren(el('p', { class: 'console-sub', text: err.message }));
    }
  }

  async function loadAudit() {
    try {
      const params = new URLSearchParams({ days: String(auditDays), filter: auditFilter });
      if (auditQuery) params.set('q', auditQuery);
      const data = await api.call(`audit?${params.toString()}`);
      const t = data.totals || {};
      auditStatsBar.replaceChildren(
        el('span', { class: 'console-chip console-chip-closed', text: `Scanned: ${t.scanned || 0}` }),
        el('span', { class: 'console-chip mod-tier-high', text: `High risk: ${t.high || 0}` }),
        el('span', { class: 'console-chip mod-tier-med', text: `Medium: ${t.medium || 0}` }),
        el('span', { class: 'console-chip console-chip-working', text: `Watchlist: ${t.watch || 0}` }),
      );
      auditList.replaceChildren(...(data.players || []).map(auditRow));
      auditEmpty.hidden = (data.players || []).length > 0;
    } catch (err) { say(err.message); }
  }

  auditDaysSel.addEventListener('change', () => { auditDays = Number(auditDaysSel.value) || 14; loadAudit(); if (inspectedId) inspectPlayer(inspectedId); });
  auditFilterSel.addEventListener('change', () => { auditFilter = auditFilterSel.value; loadAudit(); });
  let searchTimer = 0;
  auditSearch.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => { auditQuery = auditSearch.value.trim(); loadAudit(); }, 220);
  });

  // —— Acting ——
  async function act(path, body, done) {
    try {
      const r = await api.call(path, { method: 'POST', body });
      say(r.text || 'Done.');
      done?.(r);
      load();
    } catch (err) { say(err.message); }
  }
  const ask = (q, dflt) => globalThis.prompt?.(q, dflt);

  function flagActions(r) {
    const p = r.player;
    const reason = () => ask('Why? (shown in the moderators\' log)', `Flag: ${r.signal}`);
    const btn = (label, fn, attrs = {}) => el('button', { type: 'button', class: 'console-small', ...attrs, onclick: fn }, label);
    const bar = el('div', { class: 'console-draft-acts' });
    if (r.status === 'open') {
      const pick = el('select', { 'aria-label': 'Outcome', 'data-mod-outcome': String(r.id) }, ...Object.entries(OUTCOME_WORDS).map(([v, w]) => el('option', { value: v }, w)));
      bar.append(pick, btn('Resolve', () => act(`reports/${r.id}/resolve`, { outcome: pick.value, note: ask('A note for the log (optional)', '') || '' }), { 'data-mod-resolve': String(r.id) }));
    }
    bar.append(
      btn('Silence 24 h', () => { const why = reason(); if (why) act('silence', { player: p.id, scope: 'all', hours: 24, reason: why }); }),
      btn('Pause IMs 24 h', () => { const why = reason(); if (why) act('im_restrict', { player: p.id, scope: 'all', hours: 24, reason: why }); }),
      btn('Purge 24 h', () => { const why = reason(); if (why && globalThis.confirm?.(`Remove everything ${p.name} said in the last 24 hours, from the site and every open window? A purge is final.`)) act('purge', { player: p.id, hours: 24, reason: why }); }),
      btn('Ban', () => { const why = reason(); if (why && globalThis.confirm?.(`Ban ${p.name}? They are signed out at once.`)) act('ban', { player: p.id, reason: why }); }),
    );
    return bar;
  }

  function flagRow(r) {
    const who = el('div', { class: 'console-draft-top' },
      el('b', { text: r.player.name }),
      el('span', { class: 'console-sub', text: ` ${when(r.createdAt)}${r.player.newAccount ? ' · new account' : ''}${r.player.accountDays != null ? ` · ${r.player.accountDays} days old` : ''}` }),
      el('span', { class: `console-chip console-chip-${r.status === 'open' ? 'open' : 'closed'}`, text: r.status === 'open' ? 'Open' : (OUTCOME_WORDS[r.outcome?.outcome] || 'Resolved') }));
    const li = el('li', { class: 'console-draft', 'data-mod-flag': String(r.id) }, who,
      el('span', { class: 'console-sub', text: `${r.about} · ${r.n} in ${Math.round(r.windowSeconds / 60)} min${r.times > 1 ? ` · raised ${r.times} times` : ''}` }));
    if (r.outcome) li.append(el('span', { class: 'console-sub', text: `${OUTCOME_WORDS[r.outcome.outcome] || r.outcome.outcome} by ${r.outcome.by}, ${when(r.outcome.at)}${r.outcome.note ? `: ${r.outcome.note}` : ''}` }));
    li.append(flagActions(r));
    return li;
  }

  function actionRow(a) {
    const li = el('li', { class: 'console-draft', 'data-mod-action': String(a.id) },
      el('div', { class: 'console-draft-top' },
        a.by.grok ? el('span', { class: 'console-chip console-chip-working', text: a.by.name }) : el('b', { text: a.by.name }),
        el('span', { text: ` ${actionWords(a)}` }),
        el('span', { class: 'console-sub', text: ` ${when(a.at)} · ${a.result}` })));
    if (a.reason) li.append(el('span', { class: 'console-sub', text: a.reason }));
    if (a.undone) li.append(el('span', { class: 'console-sub', text: `Undone by ${a.undone.by}, ${when(a.undone.at)}` }));
    if (a.undoable) {
      li.append(el('div', { class: 'console-draft-acts' }, el('button', { type: 'button', class: 'console-small', 'data-mod-undo': String(a.id), onclick: () => act(`actions/${a.id}/undo`, { reason: ask('Why undo it?', 'Undone from the console') || 'Undone from the console' }) }, 'Undo')));
    }
    return li;
  }

  function restrictionRow(r) {
    return el('li', { class: 'console-draft', 'data-mod-restriction': String(r.id) },
      el('div', { class: 'console-draft-top' }, el('b', { text: r.player.name }),
        el('span', { text: r.kind === 'silence' ? ` silenced (${r.scope.replace(',', ' and ')})` : (r.scope === 'all' ? ' IMs paused' : ' IMs to buddies only') }),
        el('span', { class: 'console-sub', text: r.until ? ` until ${when(r.until)}` : ' with no end' })),
      r.reason ? el('span', { class: 'console-sub', text: r.reason }) : null,
      el('div', { class: 'console-draft-acts' }, el('button', { type: 'button', class: 'console-small', onclick: () => act('lift', { player: r.player.id, kind: r.kind, reason: ask('Why lift it?', 'Lifted from the console') || 'Lifted from the console' }) }, 'Lift')));
  }

  function tokenRow(t) {
    // A token ends by itself 90 days after it was made (ModTokens::EXPIRE_DAYS).
    const chip = t.revokedAt ? 'revoked' : (t.expired ? 'expired' : 'active');
    const state = t.revokedAt ? `revoked ${when(t.revokedAt)}` : (t.expired ? `expired ${when(t.expiresAt)}` : (t.expiresAt ? `active, expires ${when(t.expiresAt)}` : 'active'));
    return el('li', { class: 'console-draft', 'data-mod-token': t.id },
      el('div', { class: 'console-draft-top' }, el('b', { text: t.label }), el('span', { class: 'console-sub', text: ` ${t.id}` }), el('span', { class: `console-chip console-chip-${chip === 'active' ? 'open' : 'closed'}`, text: chip })),
      el('span', { class: 'console-sub', text: `${t.caps.join(', ')}. ${state}; ${t.lastUsedAt ? `last used ${when(t.lastUsedAt)}` : 'never used'}.` }),
      t.revokedAt || t.expired ? null : el('div', { class: 'console-draft-acts' }, el('button', { type: 'button', class: 'console-small', 'data-mod-revoke': t.id, onclick: () => revoke(t) }, 'Revoke')));
  }

  async function load() {
    loadAudit();
    try {
      const [feed, log, tokens] = await Promise.all([
        api.call(`feed${showAll.checked ? '?status=all' : ''}`),
        api.call(`actions${onlyGrok.checked ? '?actor=token' : ''}`),
        api.call('tokens'),
      ]);
      flagList.replaceChildren(...feed.flags.map(flagRow));
      flagEmpty.hidden = feed.flags.length > 0;
      const open = feed.flags.filter((r) => r.status === 'open').length;
      panel.querySelector('[data-mod-open]').textContent = open ? String(open) : '';
      actionList.replaceChildren(...log.actions.map(actionRow));
      actionEmpty.hidden = log.actions.length > 0;
      restrictionList.replaceChildren(...feed.restrictions.map(restrictionRow));
      restrictionEmpty.hidden = feed.restrictions.length > 0;
      tokenList.replaceChildren(...tokens.tokens.map(tokenRow));
      tokenEmpty.hidden = tokens.tokens.length > 0;
    } catch (err) { say(err.message); }
  }
  async function revoke(t) {
    if (!globalThis.confirm?.(`Revoke “${t.label}”? It stops at once.`)) return;
    try {
      await api.call(`tokens/${t.id}`, { method: 'DELETE' });
      say(`Revoked “${t.label}”.`);
      load();
    } catch (err) { say(err.message); }
  }
  tokenForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const caps = [capRead, capMod].filter((c) => c.checked).map((c) => c.value);
    try {
      const made = await api.call('tokens', { method: 'POST', body: { label: tokenLabel.value.trim(), caps } });
      secretBox.value = made.token;
      shown.hidden = false;
      secretBox.focus();
      secretBox.select();
      say(`Made “${made.label}”. Copy it now: it is not shown again.`);
      load();
    } catch (err) { say(err.message); }
  });
  showAll.addEventListener('change', load);
  onlyGrok.addEventListener('change', load);

  const tab = document.querySelector('[data-console-tab="moderation"]');
  let loaded = false;
  const maybe = () => { if (!panel.hidden && !loaded) { loaded = true; load(); } };
  // Its address (/console/moderation/) is console.js's: showTab writes it, and opening it shows this panel.
  tab?.addEventListener('click', () => setTimeout(maybe, 0));
  new MutationObserver(maybe).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
  maybe();
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
}
