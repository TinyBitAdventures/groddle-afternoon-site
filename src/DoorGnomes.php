<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\RestError;

/**
 * I704: a Garden Gnome outside an apartment door, on a treehouse's porch, or by an estate's front door (I1397). In Glitch a gnome stood on any street within 300 px of
 * an entrance to its owner's house (items/npc_garden_gnome.js place conditions 124-134) and said its
 * owner's phrases, chat-filtered, to whoever bumped it (talk_onRun 611-619); an apartment door in a
 * hallway is that entrance here. The gnome stays in its owner's own save (the garden-gnome feature's
 * `placed`, its place "door:<street>:<lot>"), so putting it down or picking it up is one save and the
 * ledger counts it either way.
 *
 * Quarter::block tells everyone in the hallway the first gnome by each claimed door (row): only while
 * its owner holds that door, only within REACH of it, its phrases through the word filter and none
 * at all between two players either of whom blocks the other, or from a banned owner. Nothing here names
 * the owner. The game sets it on the nearest clear spot by that door (js/door-gnome.js).
 *
 * report (Quarter's route POST groddle/v1/quarter/gnome/report {"street","lot","why"?}) is ours: a ticket
 * and a PlayerReports row, as Report on a player makes, with the phrases as its lines, so the
 * administrators see who. The reporter's own copy names only the door, since its owner may hide their name.
 *        201 {"status":"reported","ticket":id} | 200 {"status":"already"} (that door, today)
 *        400 groddle_gnome_report_self, 404 groddle_gnome_missing, 429 groddle_feedback_slow
 */
final readonly class DoorGnomes
{
    /** The homes with a gnome by the door: an apartment's hallway, a treehouse's porch (2026-12-28) and an estate (I1397). A Quarter lot has its yard. */
    public const KINDS = [Quarter::KIND_APARTMENT, Quarter::KIND_TREEHOUSE, Quarter::KIND_MODEL];

    /** npc_garden_gnome.js: distanceFromPlayerXY <= 300. */
    public const REACH = 300;

    /** How far its feet may be from the door's floor (the villas' floors slope a little). */
    public const FLOOR_SLACK = 20;

    public const TEXT = [
        'self' => 'That is your own Garden Gnome.',
        'missing' => 'That Garden Gnome is no longer there.',
        'slow' => 'Thanks! You have sent a few reports just now. Try again in a little while.',
        'failed' => 'That didn\'t send. Try again in a moment.',
    ];

    /** The saved `place` of a gnome by that door. */
    public static function place(string $street, int $lot): string
    {
        return 'door:G' . substr($street, 1) . ':' . $lot;
    }

    /**
     * PURE: the gnome by door `lot` of `street` in its owner's save, or null: { x, y (the street's world px),
     * facingLeft, phrases }. $quiet: it stands there and says nothing.
     *
     * @param mixed $json the street's JSON
     * @return array{x: int, y: int, facingLeft: bool, phrases: list<string>}|null
     */
    public static function row(?object $state, mixed $json, string $street, int $lot, bool $quiet = false): ?array
    {
        $door = self::door($json, $lot);
        $placed = $state?->systems?->features?->{'garden-gnome'}?->placed ?? null;
        if ($door === null || !is_array($placed)) {
            return null;
        }
        $place = self::place($street, $lot);
        foreach ($placed as $g) {
            if (!is_object($g) || ($g->place ?? null) !== $place) {
                continue;
            }
            // Its first gnome is the one there; one put somewhere it can't stand is not shown.
            if (!is_numeric($g->x ?? null) || !is_numeric($g->y ?? null) || abs($g->x - $door['x']) > self::REACH + $door['off'] || abs($g->y - $door['y']) > self::FLOOR_SLACK) {
                return null;
            }
            return [
                'x' => (int) round((float) $g->x),
                'y' => (int) round((float) $g->y),
                'facingLeft' => ($g->facingLeft ?? true) !== false,
                'phrases' => $quiet ? [] : self::phrases($g->phrases ?? null),
            ];
        }
        return null;
    }

    /** PURE: a gnome's phrases as others hear them, as Neighbours::gnomeRows cleans a yard gnome's. @return list<string> */
    public static function phrases(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $p) {
            if (count($out) >= Neighbours::GNOME_PHRASES) {
                break;
            }
            $text = is_string($p) ? WordFilter::text(mb_substr(trim((string) preg_replace('/\s+/', ' ', WordFilter::untag($p))), 0, Neighbours::GNOME_PHRASE_MAX)) : '';
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }

    /** Whether `owner`'s gnome says nothing to `me`: a block either way, or a ban. */
    public static function quiet(Db $db, int $owner, int $me): bool
    {
        return $owner !== $me && (Snaps::blocked($db, $me, $owner) || AdminConsole::banned($db, $owner) !== null);
    }

    /** PURE: a door's middle and floor in the street's world px, only on an apartment floor, a treehouse block or a block of estates; `off`: how far the door may be from there (an estate's is off its house's middle). @return array{x: float, y: float, off: float}|null */
    private static function door(mixed $json, int $lot): ?array
    {
        if (!is_array($json) || !in_array(Quarter::kindOf($json), self::KINDS, true)) {
            return null;
        }
        foreach (is_array($json['quarter']['lots'] ?? null) ? $json['quarter']['lots'] : [] as $d) {
            if (is_array($d) && ($d['lot'] ?? null) === $lot && is_numeric($d['x'] ?? null) && is_numeric($d['ground'] ?? $d['y'] ?? null)) {
                return ['x' => (float) $d['x'] - (float) ($json['bounds']['l'] ?? 0), 'y' => (float) ($d['ground'] ?? $d['y']) - (float) ($json['bounds']['t'] ?? 0),
                    'off' => Quarter::kindOf($json) === Quarter::KIND_MODEL && is_numeric($d['w'] ?? null) ? (float) $d['w'] / 4 : 0.0];
            }
        }
        return null;
    }

    /** PURE: the ticket's first message (its first line is the subject): the door, what the gnome says, and why. @param list<string> $phrases */
    public static function reportMessage(string $door, array $phrases, string $why): string
    {
        $lines = ["Garden Gnome report: {$door}", '', 'It says:'];
        foreach ($phrases as $p) {
            $lines[] = "- {$p}";
        }
        $lines[] = '';
        $lines[] = $why === '' ? 'Why: (no reason given)' : "Why: {$why}";
        return mb_substr(implode("\n", $lines), 0, BugReports::MAX_MESSAGE);
    }

    /** The report route's work (Quarter::gnomeReport, which reads the street's JSON). */
    public static function report(Seams $minn, Request $request, mixed $json, string $street, int $lot): Response
    {
        $user = $minn->user();
        if ($user === null) {
            throw new RestError('groddle_feedback_signed_out', 'Sign in to send us feedback.', 401);
        }
        $db = $minn->db;
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$user->id]) === null) {
            throw new RestError('groddle_gnome_report_none', 'Only multiplayer characters report Garden Gnomes.', 403);
        }
        $owner = (int) $db->value('SELECT user_id FROM ' . $db->table(Quarter::TABLE) . ' WHERE street = ? AND lot = ?', [$street, $lot]);
        $logins = new Logins($db);
        if ($owner > 0 && ($owner === $user->id || $logins->sameLogin($owner, $user->id))) {
            throw new RestError('groddle_gnome_report_self', self::TEXT['self'], 400);
        }
        // Only words this player can hear there: a gnome gone, silent, or its owner blocked either way has none.
        $gnome = $owner > 0 ? self::row(Neighbours::state($db, $owner), $json, $street, $lot, self::quiet($db, $owner, $user->id)) : null;
        if ($gnome === null || $gnome['phrases'] === []) {
            throw new RestError('groddle_gnome_missing', self::TEXT['missing'], 404);
        }
        $now = time();
        $t = $db->table(PlayerReports::TABLE);
        $login = $logins->loginOf($user->id);
        $day = gmdate('Y-m-d H:i:s', $now - 86400);
        $ref = "gnome:{$street}:{$lot}";
        // Counted apart from player reports, and by the door and its words, never by whose gnome it is.
        ['today' => $today, 'already' => $already] = PlayerReports::gnomeReports($db, $login, $ref, $gnome['phrases'], $day);
        if ($already) {
            return Response::json(['status' => 'already']);
        }
        $store = new TicketStore($db);
        if ($today >= PlayerReports::PER_DAY || $store->openedSince($user->id, BugReports::WINDOW, $now) >= BugReports::PER_WINDOW || $store->openedSince($user->id, 86400, $now) >= BugReports::PER_DAY) {
            throw new RestError('groddle_feedback_slow', self::TEXT['slow'], 429);
        }
        $body = $request->json();
        $why = BugReports::clean(is_string($body['why'] ?? null) ? $body['why'] : '', PlayerReports::NOTE_MAX, true);
        $label = is_array($json) && is_string($json['label'] ?? null) ? $json['label'] : $street;
        $ticket = $store->open($user->id, self::reportMessage("{$lot} {$label}", $gnome['phrases'], $why), BugReports::context(['street' => $street, 'streetName' => $label, 'page' => "gnome-report:{$lot}"]), $now);
        if ($ticket <= 0) {
            throw new RestError('groddle_feedback_failed', self::TEXT['failed'], 500);
        }
        $name = (new Characters($db))->namesOf([$owner])[$owner] ?? "#{$owner}";
        $at = gmdate('Y-m-d\TH:i:s\Z', $now);
        $lines = array_map(static fn (string $p): array => ['at' => $at, 'kind' => 'local', 'where' => $street, 'id' => $owner, 'name' => $name, 'text' => $p, 'shown' => $p, 'reported' => true], $gnome['phrases']);
        $db->execute("INSERT INTO {$t} (ticket_id, reporter_id, reporter_login, reported_id, category, source, context_ref, lines_status, chat_lines, created_at) VALUES (?, ?, ?, ?, 'general', 'public', ?, 'ok', ?, ?)", [
            $ticket, $user->id, $login, $owner, $ref, json_encode($lines, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), gmdate('Y-m-d H:i:s', $now),
        ]);
        return Response::json(['status' => 'reported', 'ticket' => $ticket], 201);
    }
}
