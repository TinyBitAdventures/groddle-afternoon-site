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

/**
 * The console's Races tab (Austin 2026-12-31: "a page for you to see them"; console/races.js): how many races,
 * rounds of the Game of Crowns and cubimal races were played, by day and by course, and how they ended. Counts
 * only: no player, no name, no street and no chat. Read only, administrators only. Days are UTC.
 *
 *   GET admin/races?days=n         {"days","today","record":bool,"since":day|null,"rows":[Row]}
 *                                  Row {"day","kind","course","title","won","off","nobody","asked","far"}: the realtime
 *                                  server's own record (groddle-afternoon-server race_log.go, the signed call
 *                                  race_log), which began on `since`. record false: the server did not answer, or is
 *                                  one from before the record.
 *   GET admin/races/older?days=n&before=day   {"days","tickets":[{"day","course","title","used"}],"paid":[{"day","back","won"}]}
 *                                  the days before the record, from credits: groddle_ledger_log keeps every Race Ticket
 *                                  an online challenge spent (kind use) and what races sent back (kind credit, why
 *                                  race): a ticket returned because no race began, or the winner's currants. That is
 *                                  all the site ever knew, so those days have no "called off", and a Race Ticket's
 *                                  course (it rolls one) is not known.
 */
final readonly class AdminRaces
{
    public const DAYS_MAX = 90;
    public const DAYS_DEFAULT = 30;

    /** What a course reads as (the game's js/races.js titles; it_game and cubimal are race_log.go's own ids). */
    public const TITLES = [
        'amazing_race' => 'The Amazing Race',
        'canyon_run' => 'Canyon Run',
        'crystal_climb' => 'Crystal Climb',
        'grab_em_good' => "Grab 'Em Good",
        'hogtie_piggy' => 'The Great Hog Haul',
        'lava_leap' => 'Lava Leap',
        'space_race' => 'Space Race',
        'star_sprint' => 'Star Sprint',
        'time_warp' => 'Time Warp',
        'it_game' => 'Game of Crowns',
        'cubimal' => 'Cubimal races',
        '' => 'A Race Ticket (any course)',
    ];

    private const TICKET = 'race_ticket';
    private const COUNTS = ['won', 'off', 'nobody', 'asked', 'far'];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/admin/races', policy: new Policy(Access::Cap, 'manage_options'))]
    public function index(Request $request): Response
    {
        $days = self::days($request->query('days'));
        $answer = (new RealtimeCall($this->minn))->post('race_log', ['days' => $days]);
        return Response::json(self::report($answer, $days, time()))->withHeader('Cache-Control', 'private, no-store');
    }

    #[Route(Method::Get, '/groddle/v1/admin/races/older', policy: new Policy(Access::Cap, 'manage_options'))]
    public function older(Request $request): Response
    {
        $days = self::days($request->query('days'));
        $now = time();
        $before = (string) ($request->query('before') ?? '');
        $to = self::day($before) ? $before : gmdate('Y-m-d', $now + 86400);
        $range = [self::from($days, $now) . ' 00:00:00', $to . ' 00:00:00'];
        $db = $this->minn->db;
        $log = $db->table(Ledger::LOG);
        $uses = $db->rows("SELECT at, detail FROM {$log} WHERE at >= ? AND at < ? AND kind = 'use' AND detail LIKE '%\"c\":\"" . self::TICKET . "%'", $range);
        $credits = $db->rows("SELECT at, detail FROM {$log} WHERE at >= ? AND at < ? AND kind = 'credit' AND detail LIKE '%\"race\":%'", $range);
        return Response::json(['days' => $days] + self::fromCredits($uses, $credits))->withHeader('Cache-Control', 'private, no-store');
    }

    /** The range asked for: whole days from 1 to DAYS_MAX, else the default. */
    public static function days(mixed $days): int
    {
        $n = is_string($days) && ctype_digit($days) && strlen($days) < 5 ? (int) $days : self::DAYS_DEFAULT;
        return $n >= 1 && $n <= self::DAYS_MAX ? $n : self::DAYS_DEFAULT;
    }

    /** The first day of a range that ends today. */
    public static function from(int $days, int $now): string
    {
        return gmdate('Y-m-d', $now - ($days - 1) * 86400);
    }

    private static function day(mixed $day): bool
    {
        return is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) === 1;
    }

    /** What the console is told of the server's answer (null: none came). */
    public static function report(?array $answer, int $days, int $now): array
    {
        $ok = is_array($answer) && ($answer['status'] ?? '') === 'ok' && self::day($answer['since'] ?? null) && is_array($answer['rows'] ?? null);
        $rows = [];
        foreach ($ok ? $answer['rows'] : [] as $r) {
            if (!is_array($r) || !self::day($r['day'] ?? null) || !in_array($r['kind'] ?? '', ['race', 'crowns', 'cubimal'], true)) {
                continue;
            }
            $course = (string) ($r['course'] ?? '');
            $row = ['day' => $r['day'], 'kind' => $r['kind'], 'course' => $course, 'title' => self::TITLES[$course] ?? $course];
            foreach (self::COUNTS as $k) {
                $row[$k] = max(0, (int) ($r[$k] ?? 0));
            }
            $rows[] = $row;
        }
        return ['days' => $days, 'today' => gmdate('Y-m-d', $now), 'record' => $ok, 'since' => $ok ? $answer['since'] : null, 'rows' => $rows];
    }

    /**
     * The ledger's rows as counts a day.
     *
     * @param list<array{at: string, detail: string}> $uses
     * @param list<array{at: string, detail: string}> $credits
     * @return array{tickets: list<array{day: string, course: string, title: string, used: int}>, paid: list<array{day: string, back: int, won: int}>}
     */
    public static function fromCredits(array $uses, array $credits): array
    {
        $used = [];
        foreach ($uses as $r) {
            $class = json_decode((string) $r['detail'], true)['c'] ?? null;
            if (!is_string($class) || !str_starts_with($class, self::TICKET)) {
                continue;
            }
            $course = $class === self::TICKET ? '' : substr($class, strlen(self::TICKET) + 1);
            if (!isset(self::TITLES[$course])) {
                continue; // a dispenser, or a ticket that opens no race
            }
            $day = substr((string) $r['at'], 0, 10);
            $used[$day][$course] = ($used[$day][$course] ?? 0) + 1;
        }
        $paid = [];
        foreach ($credits as $r) {
            $d = json_decode((string) $r['detail'], true);
            $n = (int) ($d['server']['race'] ?? 0);
            if ($n < 1) {
                continue;
            }
            // A row carries what came in the same minute together: the tickets in it are the ones sent back, the rest were wins.
            $back = 0;
            foreach (is_array($d['got']['items'] ?? null) ? $d['got']['items'] : [] as $class => $count) {
                $back += str_starts_with((string) $class, self::TICKET) ? max(0, (int) $count) : 0;
            }
            $back = min($n, $back);
            $day = substr((string) $r['at'], 0, 10);
            $paid[$day] ??= ['day' => $day, 'back' => 0, 'won' => 0];
            $paid[$day]['back'] += $back;
            $paid[$day]['won'] += $n - $back;
        }
        krsort($used);
        krsort($paid);
        $tickets = [];
        foreach ($used as $day => $courses) {
            ksort($courses);
            foreach ($courses as $course => $n) {
                $tickets[] = ['day' => (string) $day, 'course' => (string) $course, 'title' => self::TITLES[$course], 'used' => $n];
            }
        }
        return ['tickets' => $tickets, 'paid' => array_values($paid)];
    }
}
