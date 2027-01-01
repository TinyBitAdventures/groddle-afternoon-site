<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\RestError;

/**
 * Managing a group on the website (groupadmin, Austin 2026-12-10: "Managing a group should be simpler...
 * make it easier for folks to do that themselves. Maybe management from the website side?"), as Glitch's
 * website group pages did (group.js:494-499 admin_edit, which they called). Drawn whole on the server in
 * the Community app's frame and rail (CommunityPages::appPage), so it reads and works without JavaScript:
 *
 *   /chat/groups/<id>/             the group's members with their roles, for its members (a signed-in player
 *                                  outside it: GroupVisit's page of a public or by request group, or of one
 *                                  they are invited to, I1424; any other private group is the site's 404, as
 *                                  one that does not exist); its administrator
 *                                  also renames it, changes its description and who can join (I461), names
 *                                  and unnames officers
 *                                  and hands the role over; anyone leaves
 *   ?ask=admin-<uid>, ?ask=leave   the question before a hand-over or a leave, naming the person: the
 *                                  form that does it is drawn only here, so neither happens unasked
 *   ?ask=public                    the question before a private group goes public (I461), the same way
 *   POST <id>/edit/                name, description (Groups::edit)
 *   POST <id>/requests/<uid>/      answer yes|no to somebody asking to join a group by request (I804: Groups::accept, turnDown)
 *   POST <id>/mode/                mode public|request|private (Groups::edit); public with confirm=yes, else back to
 *                                  the question. A plain form: community/group-manage.js leaves it alone
 *   POST <id>/members/<uid>/       role officer|member (Groups::setMember); admin with confirm=yes is the
 *                                  hand-over (without it, back to the question)
 *   POST <id>/leave/               confirm=yes (Groups::leave), then /chat/
 *   POST <id>/join/                do=join|ask|accept|decline, from outside (I1424: Groups::join, askToJoin, decline)
 *
 * Every write goes through the groddle/v1/groups routes' own methods (Groups), so the rules, the refusals
 * and their words are the game's; a form carries the page's REST nonce (CommunityPages::nonceRefusal), as
 * the boards' and Support's do, and comes back with ?said=. community/group-manage.js takes the forms over
 * through those REST routes (no reload), asking with the same words before a hand-over or a leave.
 *
 * The group's chat (/chat/?c=group-<id>) has Manage beside Who's around (CommunityPages, chat-app.js).
 * Not here, on purpose (they change what players can do to each other; Austin decides): removing a member,
 * bans, disbanding a group.
 */
final readonly class GroupPages
{
    /** The address under /chat/ (never a board's slug: CommunityText::BOARDS). */
    public const SLUG = 'groups';
    /** The rail's mark: the group's row is current, but no chat opens over the page (chat-app opens one only for 'chan'). */
    public const ACTIVE = 'group';
    public const BASE = '/chat/groups/';

    public const COPY = [
        'signedOut' => 'Sign in to see groups and manage yours.',
        'lead' => 'Your group: who is in it, and for its administrator, its name, description and officers.',
        'saved' => 'Saved.',
        'officer' => '%s is an officer now.',
        'member' => '%s is a member now.',
        'handedOver' => "%s is the group's administrator now.",
        'about' => 'About the group',
        'names' => 'Name and description',
        'descriptionHint' => 'The short line in every list of groups and in the game.',
        'name' => 'Name',
        'description' => 'Description',
        'save' => 'Save',
        'members' => 'Members',
        'makeOfficer' => 'Make officer',
        'makeMember' => 'Make member',
        'makeAdmin' => 'Make administrator',
        'remove' => 'Remove',
        'removed' => '%s is not in the group any more.',
        'keepOut' => 'Keep them out: they can\'t join, ask to join or be invited until you let them back.',
        'keptOut' => 'Kept out',
        'keptOutLine' => 'They can\'t join, ask to join or be invited.',
        'letBack' => 'Let back',
        'isBack' => '%s can join the group again.',
        'leave' => 'Leave group',
        'leaveLine' => 'You can join a public group again any time; a private one needs a new invitation.',
        'chat' => 'Chat',
        'board' => 'Board',
        'yes' => 'Yes',
        'neverMind' => 'Never mind',
        // I461 (ours), the game's words (js/group-privacy.js).
        'who' => 'Who can join',
        'isPublic' => 'Public: anyone can join.',
        'isPrivate' => 'Private: by invitation.',
        'goPublic' => 'Make public',
        'isRequest' => 'By request: people ask to join.',
        'goRequest' => 'Make it by request',
        'nowRequest' => 'The group is by request now.',
        'request' => 'By request',
        'asking' => 'Asking to join',
        'accept' => 'Accept',
        'decline' => 'Decline',
        'accepted' => '%s is in the group now.',
        'turnedDown' => 'You declined %s.',
        'goPrivate' => 'Make private',
        'nowPublic' => 'The group is public now.',
        'nowPrivate' => 'The group is private now.',
        'public' => 'Public',
        'private' => 'Private',
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/chat/groups/{id:\d+}', policy: new Policy(Access::Public))]
    public function bare(Request $request, string $id): Response
    {
        return Response::redirect(self::BASE . $id . '/' . ($request->query === [] ? '' : '?' . http_build_query($request->query)), 301);
    }

    #[Route(Method::Get, '/chat/groups/{id:\d+}/', policy: new Policy(Access::Public))]
    public function manage(Request $request, string $id): Response
    {
        return $this->view($request, (int) $id, '', 200);
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/edit/', policy: new Policy(Access::Public))]
    public function edit(Request $request, string $id): Response
    {
        return $this->write($request, (int) $id, function (Groups $groups) use ($request, $id): string {
            $groups->edit($request, $id);
            return 'saved';
        });
    }

    /** Who can join (I461): private or by request at once, public only after the question. */
    #[Route(Method::Post, '/chat/groups/{id:\d+}/mode/', policy: new Policy(Access::Public))]
    public function mode(Request $request, string $id): Response
    {
        $form = $request->json();
        $mode = in_array($form['mode'] ?? '', ['public', 'request'], true) ? (string) $form['mode'] : 'private';
        if ($mode === 'public' && ($form['confirm'] ?? '') !== 'yes') {
            return Response::redirect(self::BASE . (int) $id . '/?ask=public', 303);
        }
        return $this->write($request, (int) $id, function (Groups $groups) use ($request, $id, $mode): string {
            try {
                $groups->edit($request, $id);
            } catch (RestError $e) {
                // Already so (pressed twice, or changed in the game a moment ago): the page says how it is.
                if ($e->errorCode !== 'groddle_group_unchanged') {
                    throw $e;
                }
            }
            return $mode;
        });
    }

    /** Yes or no to somebody asking to join (I804). */
    #[Route(Method::Post, '/chat/groups/{id:\d+}/requests/{uid:\d+}/', policy: new Policy(Access::Public))]
    public function answer(Request $request, string $id, string $uid): Response
    {
        $yes = ($request->json()['answer'] ?? '') === 'yes';
        return $this->write($request, (int) $id, function (Groups $groups) use ($request, $id, $uid, $yes): string {
            $yes ? $groups->accept($request, $id, $uid) : $groups->turnDown($request, $id, $uid);
            return ($yes ? 'accepted-' : 'turnedDown-') . (int) $uid;
        });
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/members/{uid:\d+}/', policy: new Policy(Access::Public))]
    public function member(Request $request, string $id, string $uid): Response
    {
        $form = $request->json();
        $role = is_string($form['role'] ?? null) ? $form['role'] : '';
        if ($role === 'admin' && ($form['confirm'] ?? '') !== 'yes') {
            // Never handed over unasked: back to the question.
            return Response::redirect(self::BASE . (int) $id . '/?ask=admin-' . (int) $uid, 303);
        }
        return $this->write($request, (int) $id, function (Groups $groups) use ($request, $id, $uid, $role): string {
            $groups->setMember($request, $id, $uid);
            return ($role === 'admin' ? 'admin-' : ($role === 'officer' ? 'officer-' : 'member-')) . (int) $uid;
        });
    }

    /** Removes a member, asked first (I960). */
    #[Route(Method::Post, '/chat/groups/{id:\d+}/members/{uid:\d+}/remove/', policy: new Policy(Access::Public))]
    public function remove(Request $request, string $id, string $uid): Response
    {
        if (($request->json()['confirm'] ?? '') !== 'yes') {
            return Response::redirect(self::BASE . (int) $id . '/?ask=remove-' . (int) $uid, 303);
        }
        return $this->write($request, (int) $id, function () use ($request, $id, $uid): string {
            (new GroupRemovals($this->minn))->remove($request, $id, $uid);
            return 'removed-' . (int) $uid;
        });
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/removed/{uid:\d+}/', policy: new Policy(Access::Public))]
    public function letBack(Request $request, string $id, string $uid): Response
    {
        return $this->write($request, (int) $id, function () use ($request, $id, $uid): string {
            (new GroupRemovals($this->minn))->letBack($request, $id, $uid);
            return 'isBack-' . (int) $uid;
        });
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/leave/', policy: new Policy(Access::Public))]
    public function leave(Request $request, string $id): Response
    {
        if (($request->json()['confirm'] ?? '') !== 'yes') {
            return Response::redirect(self::BASE . (int) $id . '/?ask=leave', 303);
        }
        $gid = (int) $id;
        try {
            $this->writer($request);
            $this->known($gid);
            (new Groups($this->minn))->leave($request, (string) $gid);
        } catch (RestError $e) {
            return $this->refused($request, $gid, $e);
        }
        return Response::redirect('/chat/', 303);
    }

    /** From outside the group (I1424): join it, ask to, or answer an invitation. Accept and Decline only for one that is there. */
    #[Route(Method::Post, '/chat/groups/{id:\d+}/join/', policy: new Policy(Access::Public))]
    public function join(Request $request, string $id): Response
    {
        $gid = (int) $id;
        $me = $this->minn->reader->userId;
        $do = $request->json()['do'] ?? '';
        $do = in_array($do, GroupVisit::ACTIONS, true) ? (string) $do : '';
        $answer = $this->write($request, $gid, function (Groups $groups) use ($request, $id, $gid, $me, $do): string {
            $group = GroupVisit::see($this->minn->db, $gid, $me) ?? throw new RouteMiss();
            if ($do === '' || $group['place'] === 'member') {
                return '';
            }
            if (in_array($do, ['accept', 'decline'], true) && $group['place'] !== 'invited') {
                throw new RestError('groddle_group_not_invited', GroupVisit::COPY['notInvited'], 409);
            }
            if ($do === 'decline') {
                $groups->decline($request, $id);
                return 'declined';
            }
            if (!(new Community($this->minn))->viewer()['player']) {
                throw new RestError('groddle_community_not_player', GroupVisit::COPY['notPlayer'], 403);
            }
            $do === 'ask' ? $groups->askToJoin($request, $id) : $groups->join($request, $id);
            return $do === 'ask' ? 'asked' : 'joined';
        });
        // A private group is missing to them again once they have said no.
        return $do === 'decline' && $answer->status === 303 && GroupVisit::see($this->minn->db, $gid, $me) === null ? Response::redirect(self::BASE . '?said=declined', 303) : $answer;
    }

    /** A form's write: the nonce, then $run (a Groups route method), then back to the page with what it says. */
    public function write(Request $request, int $gid, \Closure $run): Response
    {
        try {
            $this->writer($request);
            $this->known($gid);
            $said = $run(new Groups($this->minn));
        } catch (RestError $e) {
            return $this->refused($request, $gid, $e);
        }
        return Response::redirect(self::BASE . $gid . '/' . ($said === '' ? '' : '?said=' . rawurlencode($said)), 303);
    }

    /** A group the reader may not know of is the site's 404 before anything is tried on it. */
    private function known(int $gid): void
    {
        if (GroupVisit::see($this->minn->db, $gid, $this->minn->reader->userId) === null) {
            throw new RouteMiss();
        }
    }

    private function refused(Request $request, int $gid, RestError $e): Response
    {
        // A group that is not there, or not one of the reader's, is missing (the site's 404), never a refusal.
        if ($e->status === 404 && in_array($e->errorCode, ['groddle_group_missing', 'rest_no_route'], true)) {
            throw new RouteMiss();
        }
        $words = in_array($e->errorCode, ['groddle_community_signed_out', 'groddle_community_nonce'], true) ? CommunityText::said($e->errorCode) : $e->getMessage();
        return $this->view($request, $gid, $words, $e->status);
    }

    /** The signed-in reader behind a form, its nonce checked (CommunityPages::nonceRefusal), else a RestError. */
    public function writer(Request $request): void
    {
        $viewer = (new Community($this->minn))->viewer();
        $refusal = (new CommunityPages($this->minn))->nonceRefusal($request->json(), $viewer);
        if ($refusal !== null) {
            throw new RestError($refusal, CommunityText::said($refusal), $viewer['id'] > 0 ? 403 : 401);
        }
        if (AdminConsole::banned($this->minn->db, (int) $viewer['id']) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
    }

    /** The page: the group, its members, and what the reader may do there. */
    private function view(Request $request, int $gid, string $error, int $status): Response
    {
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        if ($viewer['id'] <= 0) {
            $main = '<section class="cx-conv cgroup cgroup-out" aria-labelledby="cx-conv-title">'
                . CommunityPages::head('Your group', 'Group', 'cx-conv-title', '', true)
                . '<div class="cx-log"><div class="cpanel"><p>' . Html::esc(self::COPY['signedOut']) . '</p>' . CommunityPages::signInLinks() . '</div></div></section>';
            return $this->page('Group', $community, $viewer, $main, $status, '');
        }
        $db = $this->minn->db;
        $me = (int) $viewer['id'];
        $group = GroupVisit::see($db, $gid, $me) ?? throw new RouteMiss();
        $mine = $group['place'] === 'member' ? Groups::memberOf($db, $gid, $me) : null;
        if ($mine === null) {
            return $this->visit($request, $community, $viewer, $group, $error, $status);
        }
        $name = (string) $group['name'];
        $people = Groups::membersOf($db, $gid);
        $names = (new Characters($db))->namesOf(array_map(static fn (array $m): int => $m['id'], $people));
        $admin = $mine['role'] === 'admin';
        $officers = HallFeatures::on();
        $hall = $db->value('SELECT 1 FROM ' . $db->table(LedgerHall::TABLE) . " WHERE group_id = ? AND status IN ('claimed', 'built') AND orphan_at IS NULL LIMIT 1", [$gid]) !== null;
        $base = self::BASE . $gid . '/';
        $nameOf = static fn (int $id): string => $names[$id] ?? (new Characters($db))->namesOf([$id])[$id] ?? Groups::UNNAMED_PLAYER;

        $log = self::said($request, $nameOf);
        if ($error !== '') {
            $log .= '<p class="csaid cgroup-said" role="status" data-tone="bad">' . Html::esc($error) . '</p>';
        }
        $log .= $this->ask($request, $gid, $me, $admin, $officers, $people, $nameOf, $name, $hall, $viewer, (string) $group['mode']);
        // I804: who is asking to join, first, for the people who may answer.
        $asking = $mine['role'] === 'member' ? [] : (Groups::requestsIn($db, [$gid])[$gid] ?? []);
        if ($asking !== []) {
            $rows = '';
            foreach ($asking as $r) {
                $form = static fn (string $answer): string => '<form class="cgroup-act" method="post" action="' . Html::attr($base . 'requests/' . $r['id'] . '/') . '">' . self::nonceField($viewer)
                    . '<input type="hidden" name="answer" value="' . $answer . '" /><button class="cx-chip" type="submit">' . Html::esc(self::COPY[$answer === 'yes' ? 'accept' : 'decline']) . '</button></form>';
                $rows .= '<li class="cgroup-person" data-gm-asking-player="' . $r['id'] . '">' . CommunityPages::avatar($r['name'], 'cx-av-lg') . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc($r['name']) . '</span></span></span>'
                    . '<span class="cgroup-acts">' . $form('yes') . $form('no') . '</span></li>';
            }
            $log .= '<section class="cgroup-sec" aria-labelledby="cgroup-asking"><h3 class="cgroup-title" id="cgroup-asking">' . Html::esc(self::COPY['asking']) . ' <span class="cx-note">' . count($asking) . '</span></h3><ul class="cx-list cgroup-people">' . $rows . '</ul></section>';
        }
        $log .= $this->about($request, $group, $viewer, $admin, $status);
        if ($admin) {
            $log .= '<section class="cgroup-sec" aria-labelledby="cgroup-names"><h3 class="cgroup-title" id="cgroup-names">' . Html::esc(self::COPY['names']) . '</h3>'
                . '<form class="cform cgroup-edit" method="post" action="' . Html::attr($base . 'edit/') . '" data-gm-edit="">' . self::nonceField($viewer)
                . '<label class="cgroup-label" for="cgroup-name">' . Html::esc(self::COPY['name']) . '</label>'
                . '<input class="cinput" id="cgroup-name" name="name" type="text" required minlength="3" maxlength="32" autocomplete="off" value="' . Html::attr($name) . '" />'
                . '<label class="cgroup-label" for="cgroup-description">' . Html::esc(self::COPY['description']) . '</label>'
                . '<textarea class="ctext cinput" id="cgroup-description" name="description" rows="3" maxlength="' . Groups::DESCRIPTION_MAX . '" aria-describedby="cgroup-description-hint">' . Html::esc((string) $group['description']) . '</textarea>'
                . '<p class="cgroup-hint" id="cgroup-description-hint">' . Html::esc(self::COPY['descriptionHint']) . '</p>'
                . '<p class="cgroup-row"><button class="cbutton" type="submit">' . Html::esc(self::COPY['save']) . '</button></p></form></section>';
            $now = in_array($group['mode'], Groups::MODES, true) ? (string) $group['mode'] : 'public';
            $log .= '<section class="cgroup-sec" aria-labelledby="cgroup-who" data-group-mode="' . $now . '"><h3 class="cgroup-title" id="cgroup-who">' . Html::esc(self::COPY['who']) . '</h3>'
                . '<p class="cgroup-hint"><strong>' . Html::esc(self::COPY['is' . ucfirst($now)]) . '</strong></p>';
            foreach (Groups::MODES as $to) {
                if ($to === $now) {
                    continue;
                }
                $if = ['public' => 'If you make it public: ', 'request' => 'If you make it by request: ', 'private' => 'If you make it private: '][$to];
                $log .= '<p class="cgroup-hint">' . Html::esc($if . lcfirst(Groups::privacyLine($to, count($people), $hall))) . '</p>'
                    . ($to === 'public'
                        ? '<p class="cgroup-row"><a class="cx-chip" href="' . Html::attr($base . '?ask=public') . '">' . Html::esc(self::COPY['goPublic']) . '</a></p>'
                        : '<form class="cgroup-row" method="post" action="' . Html::attr($base . 'mode/') . '">' . self::nonceField($viewer) . '<input type="hidden" name="mode" value="' . $to . '" /><button class="cx-chip" type="submit">' . Html::esc(self::COPY['go' . ucfirst($to)]) . '</button></form>');
            }
            $log .= '</section>';
        }
        $rows = '';
        foreach ($people as $m) {
            if (!isset($names[$m['id']])) {
                continue;
            }
            $acts = '';
            if ($admin && $m['id'] !== $me && $m['role'] !== 'admin') {
                if ($officers) {
                    $to = $m['role'] === 'officer' ? 'member' : 'officer';
                    $acts .= '<form class="cgroup-act" method="post" action="' . Html::attr($base . 'members/' . $m['id'] . '/') . '" data-gm-role="' . $m['id'] . '">' . self::nonceField($viewer)
                        . '<input type="hidden" name="role" value="' . $to . '" /><button class="cx-chip" type="submit">' . Html::esc(self::COPY[$to === 'officer' ? 'makeOfficer' : 'makeMember']) . '</button></form>';
                }
                $acts .= '<a class="cx-chip" href="' . Html::attr($base . '?ask=admin-' . $m['id']) . '" data-gm-ask="admin" data-gm-uid="' . $m['id'] . '" data-gm-confirm="' . Html::attr(Groups::handOverAsk($names[$m['id']], $officers)) . '">' . Html::esc(self::COPY['makeAdmin']) . '</a>'
                    . '<a class="cx-chip cgroup-danger" href="' . Html::attr($base . '?ask=remove-' . $m['id']) . '">' . Html::esc(self::COPY['remove']) . '</a>';
            }
            $rows .= '<li class="cgroup-person" data-gm-person="' . $m['id'] . '">' . CommunityPages::avatar($names[$m['id']], 'cx-av-lg')
                . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc($names[$m['id']]) . ($m['id'] === $me ? ' <small class="cx-note">(you)</small>' : '') . '</span>'
                . '<span class="ctag cgroup-role" data-role="' . $m['role'] . '">' . Html::esc(Groups::ROLE_TEXT[$m['role']] ?? 'Member') . '</span></span></span>'
                . ($acts !== '' ? '<span class="cgroup-acts">' . $acts . '</span>' : '') . '</li>';
        }
        $log .= '<section class="cgroup-sec" aria-labelledby="cgroup-members"><h3 class="cgroup-title" id="cgroup-members">' . Html::esc(self::COPY['members']) . ' <span class="cx-note">' . count($people) . '</span></h3>'
            . ($admin && $officers ? '<p class="cgroup-hint" data-gm-officer-line="">' . Html::esc(Groups::OFFICER_LINE) . '</p>' : '')
            . '<ul class="cx-list cgroup-people">' . $rows . '</ul></section>';
        $kept = $admin ? GroupRemovals::of($db, $gid)['keptOut'] : [];
        if ($kept !== []) {
            $rows = '';
            foreach ($kept as $m) {
                $rows .= '<li class="cgroup-person">' . CommunityPages::avatar($m['name'], 'cx-av-lg') . '<span class="cx-txt"><span class="cx-name"><span class="cx-label">' . Html::esc($m['name']) . '</span></span></span>'
                    . '<span class="cgroup-acts"><form class="cgroup-act" method="post" action="' . Html::attr($base . 'removed/' . $m['id'] . '/') . '">' . self::nonceField($viewer) . '<button class="cx-chip" type="submit">' . Html::esc(self::COPY['letBack']) . '</button></form></span></li>';
            }
            $log .= '<section class="cgroup-sec" aria-labelledby="cgroup-kept"><h3 class="cgroup-title" id="cgroup-kept">' . Html::esc(self::COPY['keptOut']) . ' <span class="cx-note">' . count($kept) . '</span></h3>'
                . '<p class="cgroup-hint">' . Html::esc(self::COPY['keptOutLine']) . '</p><ul class="cx-list cgroup-people">' . $rows . '</ul></section>';
        }
        $log .= '<section class="cgroup-sec cgroup-leave" aria-labelledby="cgroup-leave"><h3 class="cgroup-title" id="cgroup-leave">' . Html::esc(self::COPY['leave']) . '</h3>'
            . '<p class="cgroup-hint">' . Html::esc(self::COPY['leaveLine']) . '</p>'
            . '<p class="cgroup-row"><a class="cx-chip cgroup-danger" href="' . Html::attr($base . '?ask=leave') . '" data-gm-ask="leave" data-gm-confirm="' . Html::attr(self::leaveAsk($name, count($people), $mine['role'] === 'admin' ? Groups::heirOf($db, $gid, $me) : null, $nameOf, $hall)) . '">' . Html::esc(self::COPY['leave']) . '</a></p></section>';

        $note = 'Group · ' . self::COPY[in_array($group['mode'], Groups::MODES, true) ? $group['mode'] : 'public'] . ' · ' . CommunityText::count(count($people), 'member', 'members');
        $chat = '<a class="cx-chip" href="/chat/?c=group-' . $gid . '">' . Html::esc(self::COPY['chat']) . '</a><a class="cx-chip" href="' . GroupBoards::url($gid) . '">' . Html::esc(self::COPY['board']) . '</a>';
        $main = '<section class="cx-conv cgroup" aria-labelledby="cx-conv-title" data-group-manage="' . $gid . '" data-gm-officers="' . ($officers ? '1' : '0') . '">'
            . CommunityPages::head($name, $note, 'cx-conv-title', $chat, true, $admin || GroupAbout::of($db, $gid) !== '' ? (string) $group['description'] : '', '/chat/?c=group-' . $gid, '', GroupVisit::face($db, $gid, $name))
            . '<div class="cx-log cgroup-log">' . $log . '</div></section>';
        return $this->page($name . ' – Group', $community, $viewer, $main, $status, 'group-' . $gid);
    }

    /** The page for somebody outside the group (GroupVisit). @param array<string, mixed> $viewer @param array<string, mixed> $group */
    private function visit(Request $request, Community $community, array $viewer, array $group, string $error, int $status): Response
    {
        $action = Html::attr(self::BASE . $group['id'] . '/join/');
        $form = static fn (string $do, string $label, bool $first): string => '<form class="cgroup-act" method="post" action="' . $action . '">' . self::nonceField($viewer)
            . '<input type="hidden" name="do" value="' . $do . '" /><button class="cbutton' . ($first ? ' cgroup-yes' : '') . '" type="submit">' . Html::esc($label) . '</button></form>';
        $said = $error !== '' ? '<p class="csaid cgroup-said" role="status" data-tone="bad">' . Html::esc($error) . '</p>'
            : ($request->query('said') === 'declined' && $group['place'] !== 'invited' ? '<p class="csupport-said cgroup-said" role="status">' . Html::esc(GroupVisit::COPY['declined']) . '</p>' : '');
        $main = GroupVisit::html($this->minn->db, $community, $group, $viewer, $form, $said === '' && in_array($request->query('said'), ['cleared', 'reported', 'already'], true) ? self::said($request, static fn (): string => '') : $said, $this->about($request, $group, $viewer, false, $status));
        return (new CommunityPages($this->minn))->appPage($community, $viewer, GroupsPage::ACTIVE, $main, $group['name'] . ' – Group', self::COPY['lead'], $status);
    }

    /** The group's words (GroupAbout::html); a refused change keeps what was typed. @param array<string, mixed> $group @param array<string, mixed> $viewer */
    private function about(Request $request, array $group, array $viewer, bool $admin, int $status): string
    {
        $typed = $status >= 400 ? ($request->json()['about'] ?? '') : '';
        $typed = is_string($typed) ? mb_scrub($typed) : '';
        return GroupAbout::html($this->minn->db, $group, $viewer, $admin, $typed !== '' ? 'about' : $request->query('ask'), $typed);
    }

    /**
     * The question before a hand-over, a leave or going public (?ask=), with the form that does it and Never mind; '' when
     * nothing is asked, or what is asked is not the reader's to do.
     *
     * @param list<array{id: int, role: string}> $people
     * @param array<string, mixed> $viewer
     */
    private function ask(Request $request, int $gid, int $me, bool $admin, bool $officers, array $people, \Closure $nameOf, string $group, bool $hall, array $viewer, string $mode): string
    {
        $asked = $request->query('ask');
        $base = self::BASE . $gid . '/';
        $js = ' data-gm-confirmed=""';
        if ($asked === 'leave') {
            $heir = $admin ? Groups::heirOf($this->minn->db, $gid, $me) : null;
            $text = self::leaveAsk($group, count($people), $heir, $nameOf, $hall);
            $action = $base . 'leave/';
            $hidden = '';
            $yes = self::COPY['leave'];
        } elseif ($asked === 'public' && $admin && $mode !== 'public') {
            $text = Groups::publicAsk($group);
            $action = $base . 'mode/';
            $hidden = '<input type="hidden" name="mode" value="public" />';
            $yes = Groups::PUBLIC_YES;
            // Sent as a plain form: group-manage.js takes a data-gm-confirmed form for a hand-over or a leave.
            $js = '';
        } elseif (is_string($asked) && preg_match('/^admin-([1-9]\d{0,18})$/', $asked, $m) === 1 && $admin && (int) $m[1] !== $me
            && array_filter($people, static fn (array $p): bool => $p['id'] === (int) $m[1]) !== []) {
            $text = Groups::handOverAsk($nameOf((int) $m[1]), $officers);
            $action = $base . 'members/' . (int) $m[1] . '/';
            $hidden = '<input type="hidden" name="role" value="admin" />';
            $yes = self::COPY['makeAdmin'];
        } elseif (is_string($asked) && preg_match('/^remove-([1-9]\d{0,18})$/', $asked, $m) === 1 && $admin && (int) $m[1] !== $me
            && array_filter($people, static fn (array $p): bool => $p['id'] === (int) $m[1] && $p['role'] !== 'admin') !== []) {
            $text = GroupRemovals::ask($nameOf((int) $m[1]), $group, $hall);
            $action = $base . 'members/' . (int) $m[1] . '/remove/';
            $hidden = '<label class="cgroup-keep"><input type="checkbox" name="keepOut" value="yes" /> <span>' . Html::esc(self::COPY['keepOut']) . '</span></label>';
            $yes = self::COPY['remove'];
            $js = '';
        } else {
            return '';
        }
        return '<div class="cpanel cgroup-ask" role="alertdialog" aria-labelledby="cgroup-ask-text" data-gm-asking=""><p id="cgroup-ask-text">' . Html::esc($text) . '</p>'
            . '<form class="cgroup-row" method="post" action="' . Html::attr($action) . '"' . $js . '>' . self::nonceField($viewer) . $hidden
            . '<input type="hidden" name="confirm" value="yes" /><button class="cbutton" type="submit">' . Html::esc($yes) . '</button> '
            . '<a class="cbutton cbutton-quiet" href="' . Html::attr($base) . '">' . Html::esc(self::COPY['neverMind']) . '</a></form></div>';
    }

    /** The leave question, the game's GROUP_TEXT.leaveConfirm / leaveLastConfirm words (the hall named without its street). */
    public static function leaveAsk(string $group, int $members, ?int $heir, \Closure $nameOf, bool $hall): string
    {
        if ($members <= 1) {
            return "Leave {$group}? You are its last member, so the group ends." . ($hall ? ' Its Group Hall will say it has no members for 7 days, then its lot is free for a new claim. Anything left in the hall comes to you by mail then.' : '');
        }
        return implode(' ', array_filter([
            "Leave {$group}?",
            $heir !== null ? $nameOf($heir) . ' becomes its administrator.' : '',
            $hall ? "You won't be able to go into its hall any more, and anything in your hall shop boxes comes back to you by mail." : '',
        ]));
    }

    /** The line after a form came back (?said=). */
    private static function said(Request $request, \Closure $nameOf): string
    {
        $said = $request->query('said');
        $text = match (true) {
            $said === 'saved' => self::COPY['saved'],
            $said === 'joined' => GroupVisit::COPY['joined'],
            $said === 'made' => GroupVisit::COPY['made'],
            in_array($said, ['cleared', 'reported', 'already'], true) => GroupAbout::COPY['was' . ucfirst($said)],
            $said === 'public' => self::COPY['nowPublic'],
            $said === 'private' => self::COPY['nowPrivate'],
            $said === 'request' => self::COPY['nowRequest'],
            is_string($said) && preg_match('/^(accepted|turnedDown|removed|isBack)-([1-9]\d{0,18})$/', $said, $m) === 1 => sprintf(self::COPY[$m[1]], $nameOf((int) $m[2])),
            is_string($said) && preg_match('/^(officer|member|admin)-([1-9]\d{0,18})$/', $said, $m) === 1 => sprintf(self::COPY[$m[1] === 'admin' ? 'handedOver' : $m[1]], $nameOf((int) $m[2])),
            default => '',
        };
        return $text === '' ? '' : '<p class="csupport-said cgroup-said" role="status">' . Html::esc($text) . '</p>';
    }

    /** @param array<string, mixed> $viewer */
    private static function nonceField(array $viewer): string
    {
        return '<input type="hidden" name="_wpnonce" value="' . Html::attr((string) $viewer['nonce']) . '" />';
    }

    /** The whole page in the Community app's frame and rail (CommunityPages::appPage), never indexed. @param array<string, mixed> $viewer */
    private function page(string $title, Community $community, array $viewer, string $main, int $status, string $channel): Response
    {
        return (new CommunityPages($this->minn))->appPage($community, $viewer, self::ACTIVE, $main, $title, self::COPY['lead'], $status, $channel);
    }
}
