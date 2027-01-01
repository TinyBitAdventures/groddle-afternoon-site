<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * A group's longer About text (I1425, Austin 2026-12-31): its rules, its routes, its links, as Glitch's groups kept
 * them in a description several screens long. It is on the group's page (GroupPages for its members, GroupVisit for
 * somebody outside) and nowhere else: every list, the game and the hall's sign keep the short description.
 *
 *   POST /chat/groups/{id}/about/    its administrator's words (empty takes it down); staff may take it down
 *   POST /chat/groups/{id}/report/   a report of the group's words, a post's own way (GroupReports::send)
 *
 * The words are a board post's: cleaned, word filtered, no longer than one, its links by the boards' rule, and drawn by
 * its formatter (CommunityText::body, bodyRefusal, bodyHtml). Who may read the group may read them (GroupVisit::see).
 * Table groddle_group_about, a row a group; gone with the group (Groups::leave).
 */
final readonly class GroupAbout
{
    public const TABLE = 'groddle_group_about';
    /** Changes a player may make in an hour. */
    public const CHANGES = 20;

    public const COPY = [
        'edit' => 'Edit',
        'write' => 'Write more about the group',
        'empty' => 'Rules, routes, meeting times, links: room for what does not fit in the description.',
        'label' => 'About the group',
        'hint' => 'Formatted as a board post is: **bold**, *italic*, lists with -, > quotes, links. Everybody who can see the group sees it.',
        'report' => 'Report',
        'ask' => "Report this group's name and words to the team?",
        'why' => 'Why (you can leave this empty)',
        'send' => 'Send report',
        'down' => 'Take down',
        'wasSaved' => 'Saved.',
        'wasCleared' => 'The About text is gone.',
        'wasReported' => 'Reported. Thank you: the team will read it.',
        'wasAlready' => 'You reported these words already. The team will read it.',
        'notYours' => "Only the group's administrator can change this.",
        'slow' => 'That is a lot of changes at once. Try again in a while.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/about/', policy: new Policy(Access::Public))]
    public function save(Request $request, string $id): Response
    {
        $gid = (int) $id;
        $form = $request->json();
        return (new GroupPages($this->minn))->write($request, $gid, function () use ($form, $gid): string {
            $db = $this->minn->db;
            $me = $this->minn->reader->userId;
            $text = ($form['do'] ?? '') === 'clear' ? '' : CommunityText::body($form['about'] ?? null);
            $mine = (Groups::memberOf($db, $gid, $me)['role'] ?? '') === 'admin';
            if (!$mine && !($text === '' && (new Community($this->minn))->viewer()['admin'])) {
                throw new RestError('groddle_group_not_admin', self::COPY['notYours'], 403);
            }
            if (($form['do'] ?? '') !== 'clear' && !is_string($form['about'] ?? null)) {
                throw new RestError('groddle_community_body', CommunityText::said('groddle_community_body'), 400);
            }
            if (trim($text) === '') {
                self::forget($db, $gid);
                return 'cleared';
            }
            $refusal = CommunityText::bodyRefusal($text);
            if ($refusal !== null) {
                throw new RestError($refusal, CommunityText::said($refusal), 400);
            }
            if ((new Throttle($db, 'groddle-afternoon.group-about', self::CHANGES, 3600))->hit((string) $me) > self::CHANGES) {
                throw new RestError('groddle_group_slow', self::COPY['slow'], 429);
            }
            $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (group_id, body, updated_by, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE body = VALUES(body), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)', [$gid, $text, $me, gmdate('Y-m-d H:i:s')]);
            return 'saved';
        });
    }

    #[Route(Method::Post, '/chat/groups/{id:\d+}/report/', policy: new Policy(Access::Public))]
    public function report(Request $request, string $id): Response
    {
        return (new GroupPages($this->minn))->write($request, (int) $id, fn (): string => (new GroupReports($this->minn))->send($request, (int) $id)['status']);
    }

    /** The group's About text as it was written, '' for none. */
    public static function of(Db $db, int $gid): string
    {
        return (string) ($db->value('SELECT body FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]) ?? '');
    }

    public static function forget(Db $db, int $gid): void
    {
        $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE group_id = ?', [$gid]);
    }

    /**
     * The section "About the group" on its page. $admin: the reader is the group's administrator, who edits it there
     * (?ask=about) and has nothing to report; anybody else may report the group (?ask=report).
     *
     * @param array<string, mixed> $group GroupVisit::see's
     * @param array<string, mixed> $viewer Community::viewer
     */
    public static function html(Db $db, array $group, array $viewer, bool $admin, mixed $ask, string $typed = ''): string
    {
        $gid = (int) $group['id'];
        $base = GroupsPage::BASE . $gid . '/';
        $text = self::of($db, $gid);
        $nonce = '<input type="hidden" name="_wpnonce" value="' . Html::attr((string) $viewer['nonce']) . '" />';
        $chip = $admin ? ($ask === 'about' || $text === '' ? '' : self::chip($base, 'about', 'edit')) : ($ask === 'report' || !$viewer['player'] ? '' : self::chip($base, 'report', 'report'));
        $out = '<section class="cgroup-sec" aria-labelledby="cgroup-about"><div class="cgroup-head"><h3 class="cgroup-title" id="cgroup-about">' . Html::esc(GroupPages::COPY['about']) . '</h3>' . $chip . '</div>';
        $never = '<a class="cbutton cbutton-quiet" href="' . $base . '">' . Html::esc(GroupPages::COPY['neverMind']) . '</a>';
        if (!$admin && $ask === 'report' && $viewer['player']) {
            $out .= '<form class="cpanel cgroup-ask cform" method="post" action="' . $base . 'report/">' . $nonce . '<p>' . Html::esc(self::COPY['ask']) . '</p>'
                . '<label class="cgroup-label" for="cgroup-why">' . Html::esc(self::COPY['why']) . '</label><textarea class="ctext cinput" id="cgroup-why" name="why" rows="2" maxlength="' . GroupReports::WHY_MAX . '"></textarea>'
                . '<p class="cgroup-row"><button class="cbutton" type="submit">' . self::COPY['send'] . '</button> ' . $never . '</p></form>';
        }
        if ($admin && $ask === 'about') {
            return $out . '<form class="cform cgroup-edit" method="post" action="' . $base . 'about/">' . $nonce
                . '<textarea class="ctext cinput" name="about" rows="12" maxlength="' . CommunityText::BODY_MAX . '" aria-label="' . self::COPY['label'] . '" aria-describedby="cgroup-about-hint">' . "\n" . Html::esc($typed !== '' ? $typed : $text) . '</textarea>'
                . '<p class="cgroup-hint" id="cgroup-about-hint">' . Html::esc(self::COPY['hint']) . '</p>'
                . '<p class="cgroup-row"><button class="cbutton cgroup-yes" type="submit">' . Html::esc(GroupPages::COPY['save']) . '</button> ' . $never . '</p></form></section>';
        }
        if ($text !== '') {
            $down = $viewer['admin'] && !$admin ? '<form class="cgroup-row" method="post" action="' . $base . 'about/">' . $nonce . '<input type="hidden" name="do" value="clear" /><button class="cx-chip cgroup-danger" type="submit">' . self::COPY['down'] . '</button></form>' : '';
            return $out . '<div class="cpanel cpost-body cgroup-text">' . CommunityText::bodyHtml($text, $viewer['homeHosts']) . '</div>' . $down . '</section>';
        }
        if ($admin) {
            return $out . '<p class="cgroup-hint">' . Html::esc(self::COPY['empty']) . '</p><p class="cgroup-row">' . self::chip($base, 'about', 'write') . '</p></section>';
        }
        return $out . ($group['description'] === '' ? '<p class="cgroup-hint">' . GroupVisit::COPY['noAbout'] . '</p>' : '<p class="cgroup-words">' . Html::esc($group['description']) . '</p>') . '</section>';
    }

    private static function chip(string $base, string $ask, string $words): string
    {
        return '<a class="cx-chip" href="' . $base . '?ask=' . $ask . '">' . Html::esc(self::COPY[$words]) . '</a>';
    }
}
