<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * Who wrote a note, from the site's own records (notes2, Austin 2026-12-02: "the site confirms the
 * note's writer from its history, never trusting the giving client"). In Glitch a note was one item
 * whose last_editor went wherever it went (GameServerJS items/note.js onInputBoxResponse 228-260), so
 * a note Ada wrote read "Ada" in anyone's hands. Here a note's words travel as a copy's (R63), and the
 * player handing it on names its writer; the site takes that word only when the writer's very words
 * reached that player unchanged through a hand it recorded itself (reached), as a board pin and a
 * ground drop already did (LedgerBoard::writer, GroundNotes::settledTag). Every recorded hand counts:
 *
 *   a pickup off the ground      groddle_drops        taker_id, the stored tag's writer (GroundNotes)
 *   a take off a board           groddle_board_notes  taker_id, author_id
 *   a gift                       groddle_gifts        to_id, note_author (from_id on a gift from before it)
 *   a trade                      groddle_trades       the other side's goods, each note's stored writer
 *   a letter                     groddle_player_mail  deliver_to, collected, the stored tag's writer
 *   an auction                   groddle_auctions     deliver_to, collected, the stored tag's writer
 *   a Butler parcel              groddle_butler_parcels  owner_id, taken, the stored tag's writer
 *
 * Each of those keeps the writer it found itself, so a note handed on and on keeps its first writer
 * (Ada to Bo to Cy reads "Ada" in Cy's pack), and a name a client makes up never sticks: it falls
 * back to the one handing the note on, as Glitch's last_editor named whoever last wrote on it.
 *
 * A realtime trade (LedgerService, the server's trade.go) sends each note as its giver's claim
 * {title, body, author, remake?}; settleGoods finds the writer before the trade is recorded (marked
 * "found", so a claim a site from before stored as it came is never read as the site's word), and
 * goodsOut hands the words back with the writer's name for both games (trade_done).
 */
final class NoteTrail
{
    /** How many of a player's recent rows of one kind are read for a note's words. */
    public const LOOK_BACK = 200;

    /**
     * Whether $writer's very words ($title, $body) reached $holder unchanged through a gift, a trade, a
     * letter, an auction or a Butler parcel (the ground and the boards: LedgerBoard::reachedBy).
     */
    public static function handedOn(Db $db, int $holder, int $writer, string $title, string $body): bool
    {
        if ($holder <= 0 || $writer <= 0) {
            return false;
        }
        $gift = $db->value('SELECT 1 FROM ' . $db->table(LedgerGift::TABLE) . ' WHERE to_id = ? AND note_title = ? AND note_body = ? AND (note_author = ? OR (note_author IS NULL AND from_id = ?)) LIMIT 1', [$holder, $title, $body, $writer, $writer]);
        if ($gift !== null) {
            return true;
        }
        $t = $db->table(Ledger::TRADES);
        $like = '%"c":"' . CopyTags::NOTE . '"%';
        $max = self::LOOK_BACK;
        $rows = $db->rows("SELECT a_id, b_id, a_gave, b_gave FROM {$t} WHERE status = 'settled' AND ((a_id = ? AND b_gave LIKE ?) OR (b_id = ? AND a_gave LIKE ?)) ORDER BY created_at DESC LIMIT {$max}", [$holder, $like, $holder, $like]);
        foreach ($rows as $r) {
            $got = (int) $r['a_id'] === $holder ? $r['b_gave'] : $r['a_gave'];
            $goods = json_decode((string) $got, true);
            foreach (is_array($goods['items'] ?? null) ? $goods['items'] : [] as $it) {
                // Only words this site settled ("found"): a row a site from before kept holds the giver's claim.
                if (is_array($it) && ($it['c'] ?? null) === CopyTags::NOTE && (($it['t']['found'] ?? false) === true) && self::same($it['t'], $writer, $title, $body)) {
                    return true;
                }
            }
        }
        foreach ([
            'SELECT tag FROM ' . $db->table(LedgerMail::TABLE) . " WHERE deliver_to = ? AND class_tsid = ? AND collected_at IS NOT NULL ORDER BY collected_at DESC LIMIT {$max}",
            'SELECT tag FROM ' . $db->table(LedgerAuction::TABLE) . " WHERE deliver_to = ? AND class_tsid = ? AND collected_at IS NOT NULL ORDER BY collected_at DESC LIMIT {$max}",
            'SELECT tag FROM ' . $db->table(ButlerParcels::TABLE) . " WHERE owner_id = ? AND class_tsid = ? AND taken_at IS NOT NULL ORDER BY taken_at DESC LIMIT {$max}",
        ] as $sql) {
            foreach ($db->rows($sql, [$holder, CopyTags::NOTE]) as $r) {
                if (self::same($r['tag'] ?? null, $writer, $title, $body)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * I202: whether $writer's very words were left in the open, on the site's own record: a note of theirs
     * on the ground (groddle_drops, lying or since taken) or on a board (groddle_board_notes). A copy is
     * made from a note anyone there could read, so this is how a copy keeps its first writer without the
     * copier's game being believed: words the writer never left anywhere are nobody's but the copier's.
     * With $copier, only a copy that copier made of those words counts (a copy handed on keeps its copier).
     */
    public static function published(Db $db, int $writer, string $title, string $body, int $copier = 0): bool
    {
        if ($writer <= 0 || ($title === '' && $body === '')) {
            return false;
        }
        $drops = $db->table(LedgerDrop::TABLE);
        $max = self::LOOK_BACK;
        $ok = static fn (array $rows): bool => array_reduce($rows, static fn (bool $hit, array $r): bool => $hit
            || (self::same($r['tag'] ?? null, $writer, $title, $body) && ($copier === 0 || GroundNotes::copierOf($r['tag'] ?? null) === $copier)), false);
        // Most often the one who left it is its writer (or, for a copy handed on, its copier): by that index first.
        if ($ok($db->rows("SELECT tag FROM {$drops} WHERE dropper_id = ? AND class_tsid = ? ORDER BY created_at DESC LIMIT {$max}", [$copier > 0 ? $copier : $writer, GroundNotes::CLASS_ID]))) {
            return true;
        }
        if ($copier === 0 && $db->value('SELECT 1 FROM ' . $db->table(LedgerBoard::TABLE) . ' WHERE author_id = ? AND remake = 0 AND title = ? AND body = ? LIMIT 1', [$writer, $title, $body]) !== null) {
            return true;
        }
        // A note somebody else picked up and left again names its writer in its tag.
        return $ok($db->rows("SELECT tag FROM {$drops} WHERE class_tsid = ? AND tag LIKE ? ORDER BY created_at DESC LIMIT {$max}", [GroundNotes::CLASS_ID, '%"author":' . $writer . '%']));
    }

    /** PURE: whether a stored note tag (JSON or decoded) is $writer's, with these very words. */
    public static function same(mixed $tag, int $writer, string $title, string $body): bool
    {
        $t = is_string($tag) ? json_decode($tag, true) : $tag;
        return is_array($t) && GroundNotes::authorOf($t) === $writer && ($t['title'] ?? null) === $title && ($t['body'] ?? null) === $body;
    }

    // —— A realtime trade (LedgerService) ——

    /**
     * Each side's goods with every note's words as the site keeps them: cleaned again, the writer found
     * for its giver ($ids[i]) from the site's records (GroundNotes::settledTag), as stored JSON decoded.
     * A note with no words keeps none.
     *
     * @param array{0: int, 1: int} $ids
     * @param array{0: array, 1: array} $gave
     * @return array{0: array, 1: array}
     */
    public static function settleGoods(Db $db, array $ids, array $gave): array
    {
        foreach ([0, 1] as $i) {
            if (!is_array($gave[$i]['items'] ?? null)) {
                continue;
            }
            foreach ($gave[$i]['items'] as $k => $it) {
                if (!is_array($it) || ($it['c'] ?? null) !== CopyTags::NOTE || !array_key_exists('t', $it)) {
                    continue;
                }
                $claim = ($it['n'] ?? 0) === 1 ? GroundNotes::claim($it['t']) : null;
                if ($claim === null || ($claim['title'] === '' && $claim['body'] === '')) {
                    unset($gave[$i]['items'][$k]['t']);
                    continue;
                }
                $gave[$i]['items'][$k]['t'] = json_decode(GroundNotes::settledTag($db, $ids[$i], $claim), true) + ['found' => true];
            }
        }
        return $gave;
    }

    /**
     * Stored goods as they go back to the realtime server: each note's words with its writer's name
     * (GroundNotes::out), as a note on the ground. $gave is each side's goods (decoded JSON or a string).
     *
     * @return list<array>
     */
    public static function goodsOut(Db $db, array $gave): array
    {
        $sides = [];
        $ids = [];
        foreach ($gave as $g) {
            $g = is_string($g) ? json_decode($g, true) : $g;
            $g = is_array($g) ? $g : ['items' => [], 'currants' => 0];
            foreach (is_array($g['items'] ?? null) ? $g['items'] : [] as $it) {
                if (is_array($it) && ($it['c'] ?? null) === CopyTags::NOTE && ($a = GroundNotes::authorOf($it['t'] ?? null)) > 0) {
                    $ids[] = $a;
                }
            }
            $sides[] = $g;
        }
        $names = $ids === [] ? [] : (new Characters($db))->namesOf(array_values(array_unique($ids)));
        foreach ($sides as $i => $g) {
            foreach (is_array($g['items'] ?? null) ? $g['items'] : [] as $k => $it) {
                if (is_array($it) && ($it['c'] ?? null) === CopyTags::NOTE && isset($it['t'])) {
                    $out = GroundNotes::out($it['t'], $names);
                    if ($out === null) {
                        unset($sides[$i]['items'][$k]['t']);
                    } else {
                        $sides[$i]['items'][$k]['t'] = $out;
                    }
                }
            }
            if (is_array($sides[$i]['items'] ?? null)) {
                $sides[$i]['items'] = array_values($sides[$i]['items']);
            }
        }
        return $sides;
    }
}
