<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * Lab points for maps other players voted for (I557; ours). A map its maker shares, that VOTES other
 * players have voted for, is worth POINTS on top of the maker's report points, for at most MAPS_MAX maps.
 *
 * - Worked out from the votes themselves whenever Lab points are read (TesterLab::labPoints), and never
 *   stored: a map counts once however often it is read, a page can't send points, and a map that is put
 *   away or loses its votes stops counting.
 * - Lab points only. Report points (ReportCredits: the Contribute page's board, the honor roll,
 *   testerPoints in /me) are never touched, and maps count only for a login whose report points have
 *   opened the Lab already (TesterLab::withMaps), so a map alone never opens it.
 * - Other players' votes only: MapVotes keeps one a login, and the maker's own never counts, nor one
 *   from a login an administrator linked to theirs as the same person's (TesterLab::ALT_OF_META).
 * - Clothes share the votes table under "c-<id>", which is no map's id, so they never count.
 */
final readonly class MapLabPoints
{
    /** Votes from other players before a map counts. */
    public const VOTES = 10;
    /** What a map that counts is worth, once. */
    public const POINTS = 10;
    /** The most maps that count for one player. */
    public const MAPS_MAX = 2;

    /** The Lab points a player's maps are worth: 0 to MAPS_MAX * POINTS. */
    public static function of(Db $db, int $user): int
    {
        return array_sum(array_column(self::maps($db, $user), 'points'));
    }

    /**
     * Every map the player shares (any of their characters'), most votes first, then the one shared
     * first; the first MAPS_MAX of them with VOTES votes carry the points.
     *
     * @return list<array{id: string, title: string, votes: int, points: int}>
     */
    public static function maps(Db $db, int $user): array
    {
        [$logins, $characters] = self::person($db, $user);
        if ($characters === []) {
            return [];
        }
        $out = [];
        $counted = 0;
        $rows = $db->rows(
            'SELECT d.id, d.title, COUNT(v.login_id) AS n FROM ' . $db->table(BuilderStore::DRAFTS) . ' d'
            . ' LEFT JOIN ' . $db->table(MapVotes::VOTES) . ' v ON v.map_id = d.id AND v.login_id NOT IN (?)'
            . " WHERE d.owner_id IN (?) AND d.shared_at IS NOT NULL AND d.state <> 'archived' AND NOT " . AdminConsole::bannedSql($db, 'd.owner_id')
            . ' GROUP BY d.id, d.title, d.shared_at ORDER BY n DESC, d.shared_at, d.id',
            [$logins, $characters]
        );
        foreach ($rows as $r) {
            $votes = (int) $r['n'];
            $counts = $votes >= self::VOTES && $counted < self::MAPS_MAX;
            $counted += $counts ? 1 : 0;
            $out[] = ['id' => (string) $r['id'], 'title' => (string) $r['title'], 'votes' => $votes, 'points' => $counts ? self::POINTS : 0];
        }
        return $out;
    }

    /**
     * The person behind a character: their logins (the character's, and any linked with it as the same
     * person's for the Lab) and every character on them.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function person(Db $db, int $user): array
    {
        if ($user <= 0) {
            return [[], []];
        }
        $on = new Logins($db);
        $main = $on->loginOf(TesterLab::altOf($db, $user) ?: $user);
        $ids = array_map('strval', $on->siblings($main));
        $logins = [$main => true, $on->loginOf($user) => true];
        $alts = $db->rows('SELECT user_id FROM ' . $db->table('usermeta') . ' WHERE meta_key = ? AND meta_value IN (?)', [TesterLab::ALT_OF_META, $ids]);
        foreach ($on->loginsOf(array_map(static fn (array $r): int => (int) $r['user_id'], $alts)) as $login) {
            $logins[$login] = true;
        }
        $characters = [];
        foreach (array_keys($logins) as $login) {
            array_push($characters, ...$on->siblings($login));
        }
        return [array_keys($logins), array_values(array_unique($characters))];
    }
}
