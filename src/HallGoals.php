<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Group hall goals, stage 2B (lane hallgoals, 2026-12-08; ours, inventions hall-giants-request and
 * hall-mystery-seed): the weekly Giant's Request a group's hall gets and the mystery seed it tends.
 * The realtime server owns both and keeps them (groddle-afternoon-server hall_goals.go); the site
 * shows them to the group's members and counts fulfilled requests on the hall's charter:
 *
 *   GET groddle/v1/groups/{id}/goals   members only: the server's hall_goals answer
 *        200 {"on":true,"group","job","week":{n,start,end},"active","fulfilled","req":{id,giant,target,total,done,by:[{id,name,n}]}|null,
 *             "seed":{stage,kind?,planted,stageAt,growAt,helpers,tends,by}|null,"garden","canPlant","plantedWeek"}
 *        200 {"on":false} while the goals are off or the server does not answer
 *
 * Two more places use it: LedgerSpend takes a request's things (why hall_request), and LedgerCredits
 * mails the rewards' items and a harvest's shares (why hall_goal, mailText).
 *
 * On by default since v0.100.0 (Austin 2026-12-08: the Group Halls land in this release) while the
 * hall work is on (HallFeatures); the option groddle_hall_goals set to 0 turns it off
 * (`wp option update groddle_hall_goals 0`); the realtime server keeps its own switch
 * (GRODDLE_HALL_GOALS=0 turns it off there).
 */
final readonly class HallGoals
{
    public const OPTION = 'groddle_hall_goals';

    /** How long the group page waits for the realtime server (seconds). */
    public const TIMEOUT = 1.5;

    /** The letters (ours, plain words; fallbacks when a group name is unknown). */
    public const MAIL_REQUEST = "Your group's hall fulfilled this week's Giant's Request. Thank you for helping! Here is a little something for the hall.";
    public const MAIL_SEED = "Your group harvested its mystery seed. Here is your share of what it grew. Thank you for tending it!";
    /** Their subjects in the mailbox (LedgerMail::subject, #1308). */
    public const MAIL_REQUEST_SUBJECT = "Giant's Request reward";
    public const MAIL_SEED_SUBJECT = 'Your mystery seed harvest';

    public function __construct(private Seams $minn)
    {
    }

    /** Whether the hall goals are on here. */
    public static function on(Seams $minn): bool
    {
        return HallFeatures::on() && !in_array(strtolower(trim((string) ($minn->site->option(self::OPTION) ?? ''))), ['0', 'no', 'false', 'off'], true);
    }

    #[Route(Method::Get, '/groddle/v1/groups/{id:\d+}/goals', policy: new Policy(Access::SignedIn))]
    public function goals(Request $request, string $id): Response
    {
        HallFeatures::guard();
        $group = (int) $id;
        $db = $this->minn->db;
        if ($db->value('SELECT 1 FROM ' . $db->table(Groups::MEMBERS) . ' WHERE group_id = ? AND user_id = ?', [$group, $this->minn->reader->userId]) === null) {
            throw new RestError('groddle_group_not_member', 'Only members of the group can see its hall goals.', 403);
        }
        if (!self::on($this->minn)) {
            return Response::json(['on' => false, 'group' => $group]);
        }
        return Response::json(self::shown((new RealtimeCall($this->minn))->post('hall_goals', ['group' => $group], self::TIMEOUT), $group));
    }

    /**
     * PURE: the server's hall_goals answer as the group page reads it: only the known fields, names
     * as plain text. {"on":false} for no answer, the goals off, or a group with no hall.
     *
     * @return array<string, mixed>
     */
    public static function shown(?array $answer, int $group): array
    {
        if (($answer['status'] ?? '') !== 'ok') {
            return ['on' => false, 'group' => $group, 'hall' => ($answer['status'] ?? '') === 'none' ? false : null];
        }
        $int = static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
        $people = static function (mixed $list) use ($int): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $p) {
                if (is_array($p) && $int($p['id'] ?? 0) > 0) {
                    $out[] = ['id' => $int($p['id']), 'name' => mb_substr(strip_tags((string) ($p['name'] ?? '')), 0, 40), 'n' => $int($p['n'] ?? 0)];
                }
            }
            return $out;
        };
        $req = is_array($answer['req'] ?? null) ? $answer['req'] : null;
        $seed = is_array($answer['seed'] ?? null) ? $answer['seed'] : null;
        $week = is_array($answer['week'] ?? null) ? $answer['week'] : [];
        $out = [
            'on' => true,
            'group' => $group,
            'job' => preg_match('/^\d{1,6}$/', (string) ($answer['job'] ?? '')) === 1 ? (string) $answer['job'] : '',
            'week' => ['n' => $int($week['n'] ?? 0), 'start' => $int($week['start'] ?? 0), 'end' => $int($week['end'] ?? 0)],
            'active' => $int($answer['active'] ?? 0),
            'fulfilled' => $int($answer['fulfilled'] ?? 0),
            'req' => $req === null ? null : [
                'id' => preg_match('/^[a-z_]{1,40}$/', (string) ($req['id'] ?? '')) === 1 ? (string) $req['id'] : '',
                'giant' => preg_match('/^[a-z]{1,12}$/', (string) ($req['giant'] ?? '')) === 1 ? (string) $req['giant'] : '',
                'target' => $int($req['target'] ?? 0),
                'total' => $int($req['total'] ?? 0),
                'done' => $int($req['done'] ?? 0),
                'by' => $people($req['by'] ?? []),
            ],
            'seed' => null,
            'garden' => ($answer['garden'] ?? false) === true,
            'canPlant' => ($answer['canPlant'] ?? false) === true,
            'plantedWeek' => ($answer['plantedWeek'] ?? false) === true,
        ];
        if ($seed !== null) {
            $tends = [];
            foreach (['water', 'fertilize', 'sing'] as $verb) {
                $tends[$verb] = array_values(array_map($int, is_array($seed['tends'][$verb] ?? null) ? $seed['tends'][$verb] : []));
            }
            $out['seed'] = [
                'stage' => max(0, min(4, $int($seed['stage'] ?? 0))),
                'planted' => $int($seed['planted'] ?? 0),
                'stageAt' => $int($seed['stageAt'] ?? 0),
                'growAt' => $int($seed['growAt'] ?? 0),
                'helpers' => max(1, $int($seed['helpers'] ?? 2)),
                'tends' => $tends,
                'by' => $people($seed['by'] ?? []),
            ] + (preg_match('/^trant_[a-z]{1,12}$/', (string) ($seed['kind'] ?? '')) === 1 ? ['kind' => (string) $seed['kind']] : []);
        }
        return $out;
    }

    /** The charter's count of fulfilled requests (HallLibrary charterOf), or null while the goals are off or unknown. */
    public static function fulfilled(Seams $minn, int $group): ?int
    {
        if (!self::on($minn)) {
            return null;
        }
        $shown = self::shown((new RealtimeCall($minn))->post('hall_goals', ['group' => $group], self::TIMEOUT), $group);
        return $shown['on'] ? (int) $shown['fulfilled'] : null;
    }

    /** PURE: the group id carried by a hall_goal credit id (cr-hgr-<group>-... or cr-hgs-<group>-...), or 0. */
    public static function eventGroup(string $eventId): int
    {
        return preg_match('/^cr-hg[rs]-(\d+)-/', $eventId, $m) === 1 ? (int) $m[1] : 0;
    }

    /** PURE: the letter a hall_goal credit's items come with: a request's reward (cr-hgr-…) or a harvest's share (cr-hgs-…). */
    public static function mailText(string $eventId, string $group = ''): string
    {
        $name = trim($group);
        if (str_starts_with($eventId, 'cr-hgs-')) {
            return $name === '' ? self::MAIL_SEED : "{$name} harvested its mystery seed. Here is your share of what it grew. Thank you for tending it!";
        }
        return $name === '' ? self::MAIL_REQUEST : "The Group Hall for {$name} fulfilled this week's Giant's Request. Thank you for helping! Here is a little something for the hall.";
    }

    /** PURE: the mailbox subject for a hall_goal letter (old unnamed or #1308 named), or null. */
    public static function subject(string $text): ?string
    {
        if ($text === self::MAIL_REQUEST || (str_starts_with($text, 'The Group Hall for ') && str_ends_with($text, " fulfilled this week's Giant's Request. Thank you for helping! Here is a little something for the hall."))) {
            return self::MAIL_REQUEST_SUBJECT;
        }
        if ($text === self::MAIL_SEED || str_ends_with($text, ' harvested its mystery seed. Here is your share of what it grew. Thank you for tending it!')) {
            return self::MAIL_SEED_SUBJECT;
        }
        return null;
    }
}
