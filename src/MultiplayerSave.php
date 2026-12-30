<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Json;
use Minn\RestError;

/**
 * groddle/v1/save: the signed-in player's one multiplayer character, the
 * whole save in one row (table groddle_mp_saves). The game reads it once
 * before it boots and writes it back whole. Each write names the version it
 * was made from, and a write from an older copy (another tab, another
 * device) is refused with 409 and the version the server holds, so a stale
 * copy never overwrites a newer one. REST rules: the sign-in cookie with
 * its nonce, or nobody.
 *
 * Which window plays (ticket 21, 2026-11-01): each game page names itself
 * (writer, a random id per page load) and numbers its writes (seq). The
 * page's boot read claims the save for it (?writer=), so the window that
 * loaded last is the one that saves, as the realtime server lets the newest
 * connection play (hub.go close 4001). A write from the claiming page always
 * goes in when it is newer than the page's last one, whatever version it
 * names: the page's own earlier write whose answer was lost (Safari "Load
 * failed"), or its keepalive write beside one in flight, can no longer stop
 * it saving. An older write of the same page is answered "superseded" and
 * changes nothing. A write from a page the save was claimed away from is
 * refused (409 groddle_save_elsewhere), and one over a version someone else
 * wrote (an old client, an administrator's teleport) is refused as before
 * (409 groddle_save_conflict); either answer names the version, when it was
 * saved and the other copy's savedAt, so the game can show the player the
 * choice. The player's "keep this window's game" is a takeover write: it
 * claims the save back, after the settled trades this copy has not applied
 * since it was last saved are applied to it (Ledger::reapply), so nothing
 * a trade, gift, sale or pickup moved is kept twice. When that changed the
 * copy, the answer says "reload": true (G1329, report #670): what came in is
 * in the stored save only, and the page's next write of its own copy would
 * silently take it out again (a Still put back on its owner's floor, a gift,
 * a put-back), so the page reloads the stored save and writes nothing more
 * (js/save-store.js). ?peek=1 reads without claiming or catching up (the
 * phone companion).
 *
 * Builds (G737): a save names the game build that wrote it (SaveShape build). A write from a
 * different build older than the stored one (a tab left open across a release) is refused with
 * 409 groddle_save_outdated, takeover or not: only a newer build's save can carry fields an older
 * one would drop. The page then stops saving and asks for a reload.
 *
 * The ledger (Ledger, G335) holds the character's currants and tradeable
 * things: a write is checked against it inside the same transaction, and
 * what the write cannot account for is taken out of the stored save and
 * named in the answer ("ledger": {"corrected": {"items": {...},
 * "currants": n}, "text": "…"}), for the game to take out of the page too.
 * A read first applies any settled trade the stored save has not (a new
 * version then), so a reload never misses a trade or keeps what it gave;
 * the first read also moves the save's old house and Tower floor drops to
 * the shared floor (HouseFloors, G1224).
 *
 * The level (column level, minn.json 0.5.65): every write of a save's data
 * also writes the level its player state names (levelOf), so the Players
 * page, buddy lists and credits read one small indexed number instead of
 * parsing each save (about half a megabyte) in SQL. Saves stored before the
 * column get theirs from fillLevels, on the first page view that needs them.
 */
final readonly class MultiplayerSave
{
    public const TABLE = 'groddle_mp_saves';
    /** #1792: rolling per-user save snapshots (periodic + pre-change) so no character can be lost. */
    public const BACKUP_TABLE = 'groddle_mp_save_backups';
    public const BACKUP_KEEP = 5;
    public const BACKUP_INTERVAL_S = 21600;
    /** Max compressed gzip PUT body (bytes) and max decompressed JSON size (zip-bomb cap). */
    public const GZIP_MAX_COMPRESSED = 5_000_000;
    public const GZIP_MAX_EXPANDED = 20_000_000;

    /** Minimum Testers' Lab tier required for each untradeable Lab keepsake (js/tester-lab.js TESTER_LAB_KEEPSAKE_META). */
    public const LAB_KEEPSAKE_TIERS = [
        'artifact_roll_of_blueprints' => 1,
        'artifact_goggles' => 2,
        'gameserver' => 3,
        'depression_button' => 4,
    ];

    /** A page's name for itself (js/save-store.js): letters and digits. */
    private const WRITER = '/^[A-Za-z0-9]{8,32}$/';

    /** H10: credited kind tracking each writer's last server-confirmed Unix timestamp (not in DAILY_KINDS). */
    public const WRITER_KIND = 'writer';
    public const WRITER_KEEP = 16;

    /** H3: official Dametime calendar constants (js/game-day.js). */
    private const GAME_EPOCH_S = 1238562000;
    private const GAME_DAY_S = 14400;
    private const GAME_YEAR_S = 4435200;
    private const MONTH_LENGTHS = [29, 3, 53, 17, 73, 19, 13, 37, 5, 47, 11, 1];

    /**
     * The level to store beside a save, from the entries written (0 when the player state names
     * none; Profiles::levelIn). Every UPDATE or INSERT of a save's data writes it in the same statement.
     */
    public static function levelOf(array $entries, ?array $state = null): int
    {
        if ($state === null) {
            $state = is_string($entries['playerState'] ?? null) ? Json::decode($entries['playerState'], or: null) : null;
        }
        return Profiles::levelIn($state) ?? 0;
    }

    /**
     * Fills the level of every save stored before the column (level NULL), once, with no manual
     * step: the first page view that lists by level after the update does it (about a second for
     * 140 saves), and every later one finds none with one indexed lookup. A save written meanwhile
     * already has its level and is left alone. Returns how many were filled.
     */
    public static function fillLevels(Db $db): int
    {
        $table = $db->table(self::TABLE);
        if ($db->value("SELECT user_id FROM {$table} WHERE level IS NULL LIMIT 1") === null) {
            return 0;
        }
        $filled = 0;
        foreach ($db->rows("SELECT user_id FROM {$table} WHERE level IS NULL") as $r) {
            $data = $db->value("SELECT data FROM {$table} WHERE user_id = ? AND level IS NULL", [(int) $r['user_id']]);
            if (!is_string($data)) {
                continue;
            }
            $save = Json::decode($data, or: null);
            $entries = is_array($save) && is_array($save['entries'] ?? null) ? $save['entries'] : [];
            $filled += $db->execute("UPDATE {$table} SET level = ? WHERE user_id = ? AND level IS NULL", [self::levelOf($entries), (int) $r['user_id']]);
        }
        return $filled;
    }

    public function __construct(private Seams $minn)
    {
    }

    /** Whether an entries map contains a non-empty playerState JSON string. */
    public static function hasPlayerState(array $entries): bool
    {
        return is_string($entries['playerState'] ?? null) && trim($entries['playerState']) !== '';
    }

    /** Whether a stored save row is an incomplete level-0 new-player stub missing playerState. */
    public static function isEmptyStubRow(array $row, array $entries): bool
    {
        return (int) ($row['level'] ?? 0) === 0 && !self::hasPlayerState($entries);
    }

    /**
     * #2012 (Austin 2026-12-28 Option A): true on the one write where a character's newxp.status
     * transitions from an in-tutorial state into 'done' or 'skipped' (never fires for veterans who
     * pre-dated newxp or for saves that already hold 'done'/'skipped').
     */
    public static function isTutorialGraduation(?array $prevRow, ?array $incomingState, ?array $prevState = null): bool
    {
        if (!is_array($incomingState)) {
            return false;
        }
        $nextStatus = (string) ($incomingState['systems']['features']['newxp']['status'] ?? '');
        if ($nextStatus !== 'done' && $nextStatus !== 'skipped') {
            return false;
        }
        if ($prevRow === null) {
            return false;
        }
        if ($prevState === null) {
            $prevSave = SaveShape::decode((string) ($prevRow['data'] ?? ''));
            $prevRaw = $prevSave !== null && is_string($prevSave->entries->playerState ?? null) ? $prevSave->entries->playerState : '';
            if ($prevRaw === '') {
                return false;
            }
            $decoded = json_decode($prevRaw, true);
            if (!is_array($decoded)) {
                return false;
            }
            $prevState = $decoded;
        }
        $prevStatus = (string) ($prevState['systems']['features']['newxp']['status'] ?? '');
        return $prevStatus === 'active' || $prevStatus === 'paused';
    }

    /**
     * The player's save and its version; version 0 and no data before the first write.
     * ?writer=<page id> claims it for that page; ?peek=1 neither claims nor catches up.
     */
    #[Route(Method::Get, '/groddle/v1/save', policy: new Policy(Access::SignedIn))]
    public function read(Request $request): Response
    {
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $user = $this->minn->reader->userId;
        self::refuseSuspended($db, (int) $user, $request);
        if ($request->query('peek') === '1') {
            $row = $db->row("SELECT data, version, level, updated_at FROM {$table} WHERE user_id = ?", [$user]);
            if ($row === null) {
                return Response::json(['version' => 0, 'updatedAt' => null, 'serverNow' => self::serverNowMs(), 'data' => null]);
            }
            $peekSave = SaveShape::decode((string) $row['data']);
            $peekEntries = $peekSave !== null ? array_filter((array) $peekSave->entries, 'is_string') : [];
            if ($peekSave !== null && self::isEmptyStubRow($row, $peekEntries)) {
                return Response::json(['version' => 0, 'updatedAt' => null, 'serverNow' => self::serverNowMs(), 'data' => null]);
            }
            return Response::json(['version' => (int) $row['version'], 'updatedAt' => SaveShape::time((string) $row['updated_at']), 'serverNow' => self::serverNowMs(), 'data' => $peekSave]);
        }
        $writer = self::writerOf($request->query('writer'));
        $ua = (string) ($request->header('user-agent') ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $readDiag = null;
        try {
            $row = Ledger::atomically($db, function () use ($db, $table, $user, $writer, &$readDiag): ?array {
                $row = $db->row("SELECT data, version, level, updated_at FROM {$table} WHERE user_id = ? FOR UPDATE", [$user]);
                $nowTs = time();
                if ($row === null) {
                    if ($writer !== '') {
                        self::recordWriter($db, (int) $user, $writer, $nowTs);
                    }
                    return null;
                }
                $save = SaveShape::decode((string) $row['data']);
                if ($save === null) {
                    // #1792: never claim writer or return HTTP 200 with data:null when a stored save fails to decode.
                    $readDiag = [
                        'kind' => 'corrupt_read',
                        'http_status' => 500,
                        'code' => 'groddle_save_corrupt',
                        'message' => 'Stored save row failed SaveShape::decode()',
                        'save_bytes' => strlen((string) $row['data']),
                        'version' => (int) ($row['version'] ?? 0),
                    ];
                    throw new RestError('groddle_save_corrupt', 'The stored save could not be read.', 500);
                }
                $entries = array_filter((array) $save->entries, 'is_string');
                if (self::isEmptyStubRow($row, $entries)) {
                    // Self-heal incomplete level-0 stub rows written before playerState existed so new players are never locked out.
                    $db->execute("DELETE FROM {$table} WHERE user_id = ? AND version = ? AND level = 0", [$user, (int) $row['version']]);
                    if ($writer !== '') {
                        self::recordWriter($db, (int) $user, $writer, $nowTs);
                    }
                    return null;
                }
                $ledger = Ledger::fromSeams($this->minn);
                $caught = $ledger->catchUp($user, $entries, $nowTs);
                // G1224: on the first load, the save's old house and Tower floor drops go to the shared floor (HouseFloors).
                $floors = $save === null ? ['changed' => false] : HouseFloors::onLoad($db, $ledger, (int) $user, $caught['entries'], $nowTs);
                if ($floors['changed']) {
                    $caught = ['entries' => $floors['entries'], 'changed' => true];
                }
                if ($caught['changed'] && $save !== null) {
                    $now = gmdate('Y-m-d H:i:s', $nowTs);
                    $json = SaveShape::encode(SaveShape::with($save, $caught['entries']));
                    // The caught-up copy is nobody's page: only the reader that claims it may write over it unasked.
                    $db->execute("UPDATE {$table} SET data = ?, level = ?, version = version + 1, updated_at = ?, writer = ?, seq = 0 WHERE user_id = ?", [$json, self::levelOf($caught['entries']), $now, $writer, $user]);
                    if ($writer !== '') {
                        self::recordWriter($db, (int) $user, $writer, $nowTs);
                    }
                    return ['data' => $json, 'version' => (int) $row['version'] + 1, 'updated_at' => $now];
                }
                if ($writer !== '') {
                    // The newest window plays: the page that loads the save now is the one that writes it.
                    $db->execute("UPDATE {$table} SET writer = ?, seq = 0 WHERE user_id = ?", [$writer, $user]);
                    $rowTs = strtotime((string) $row['updated_at'] . ' UTC');
                    self::recordWriter($db, (int) $user, $writer, is_int($rowTs) && $rowTs > 0 ? $rowTs : $nowTs);
                }
                return $row;
            });
        } catch (\Throwable $err) {
            SaveErrors::record($db, ($readDiag ?? [
                'kind' => 'read_error',
                'http_status' => $err instanceof RestError ? $err->status : 500,
                'code' => $err instanceof RestError ? $err->errorCode : get_class($err),
                'message' => $err->getMessage(),
            ]) + ['user_id' => (int) $user, 'source' => 'server', 'browser' => $ua]);
            throw $err;
        }
        if ($row === null) {
            return Response::json(['version' => 0, 'updatedAt' => null, 'serverNow' => self::serverNowMs(), 'data' => null]);
        }
        return Response::json(['version' => (int) $row['version'], 'updatedAt' => SaveShape::time((string) $row['updated_at']), 'serverNow' => self::serverNowMs(), 'data' => SaveShape::decode((string) $row['data'])]);
    }

    /**
     * What a write does, from the stored row (null: no row yet) and what the write names:
     * write (the version it names, or the claiming page's newer write), superseded (an
     * older write of the claiming page: nothing changes), elsewhere (another page claimed
     * the save since this one loaded), conflict (someone else wrote over the version it
     * names), takeover (the player keeps this window's game on a real conflict).
     */
    public static function decide(?int $held, string $storedWriter, int $storedSeq, int $version, string $writer, int $seq, bool $takeover): string
    {
        if ($held === null) {
            return $version === 0 || ($takeover && $writer !== '') ? 'write' : 'conflict';
        }
        // #1792: a fresh/uninitialized client (version 0) may NEVER overwrite an existing save,
        // even if its GET /save?writer= already claimed writer or it sends takeover.
        if ($held > 0 && $version === 0) {
            return 'conflict';
        }
        if ($writer !== '' && $writer === $storedWriter) {
            return $seq > $storedSeq ? 'write' : 'superseded';
        }
        if ($storedWriter === '' && $held === $version) {
            return 'write';
        }
        if ($writer !== '' && $takeover) {
            return 'takeover';
        }
        if ($writer !== '' && $storedWriter !== '') {
            return 'elsewhere';
        }
        return $held === $version ? 'write' : 'conflict';
    }

    /**
     * Decode PUT /groddle/v1/save body, transparently inflating gzipped uploads
     * (X-Groddle-Encoding: gzip or Content-Encoding: gzip) with a strict decompressed cap.
     *
     * @return array<string, mixed>
     */
    public static function decodeBody(Request $request): array
    {
        $enc = strtolower(trim((string) ($request->header('x-groddle-encoding') ?? $request->header('content-encoding') ?? '')));
        if ($enc !== 'gzip') {
            return $request->json();
        }
        $raw = $request->body;
        if ($raw === '' || strlen($raw) > self::GZIP_MAX_COMPRESSED) {
            throw new RestError('groddle_save_gzip', 'Compressed save payload is empty or too large.', 400);
        }
        $inflated = @gzdecode($raw, self::GZIP_MAX_EXPANDED);
        if (!is_string($inflated) || $inflated === '') {
            throw new RestError('groddle_save_gzip', 'Could not read compressed save.', 400);
        }
        $decoded = Json::decode($inflated, or: null);
        if (!is_array($decoded)) {
            throw new RestError('groddle_save_gzip', 'Compressed save was not valid JSON.', 400);
        }
        return $decoded;
    }

    /** Writes the whole save over the version it was made from; 409 when the server holds another (see decide). */
    #[Route(Method::Put, '/groddle/v1/save', policy: new Policy(Access::SignedIn))]
    public function write(Request $request): Response
    {
        Logins::guard($request, (int) $this->minn->reader->userId); // 409 character_changed from a page of another character
        self::refuseSuspended($this->minn->db, (int) $this->minn->reader->userId, $request);
        (new Logins($this->minn->db))->refuseRetired((int) $this->minn->reader->userId);
        $body = self::decodeBody($request);
        $version = $body['version'] ?? null;
        if (!is_int($version) || $version < 0) {
            throw new RestError('groddle_save_version', 'A save names the version it was made from.', 400);
        }
        $writer = self::writerOf($body['writer'] ?? null);
        $seq = $writer !== '' && is_int($body['seq'] ?? null) && $body['seq'] > 0 ? (int) $body['seq'] : 0;
        $takeover = $writer !== '' && ($body['takeover'] ?? false) === true;
        $save = SaveShape::check($body['data'] ?? null, SaveShape::MULTIPLAYER);
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $user = $this->minn->reader->userId;
        $nowTs = time();
        $now = gmdate('Y-m-d H:i:s', $nowTs);
        $ua = (string) ($request->header('user-agent') ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $incomingBuild = SaveErrors::cleanBuild($save['build'] ?? '');
        $incomingBytes = strlen((string) ($save['entries']['playerState'] ?? ''));
        $writeDiag = null;
        try {
            $out = Ledger::atomically($db, function () use ($db, $table, $user, $version, $writer, $seq, $takeover, $save, $now, $nowTs, $incomingBytes, &$writeDiag): array {
                // The save row first (its lock orders this write after any other), then the ledger.
                $row = $db->row("SELECT version, writer, seq, updated_at, data, level FROM {$table} WHERE user_id = ? FOR UPDATE", [$user]);
                $held = $row === null ? null : (int) $row['version'];
                // G737: a page of an older build never writes over a save a newer build stored (it would drop the newer fields).
                $storedBuild = $row !== null ? SaveShape::buildOf((string) $row['data']) : null;
                if ($row !== null && SaveShape::olderBuild($storedBuild, $save['build'] ?? null)) {
                    $writeDiag = [
                        'kind' => 'write_outdated',
                        'http_status' => 409,
                        'code' => 'groddle_save_outdated',
                        'message' => 'Refused write from older game build',
                        'version' => (int) $held,
                        'detail' => ['storedBuild' => SaveErrors::cleanBuild($storedBuild), 'incomingVersion' => $version],
                    ];
                    throw self::refusal('outdated', $row);
                }
                $did = self::decide($held, (string) ($row['writer'] ?? ''), (int) ($row['seq'] ?? 0), $version, $writer, $seq, $takeover);
                if ($did === 'superseded') {
                    return ['superseded' => true, 'version' => (int) $held, 'updated_at' => (string) $row['updated_at']];
                }
                if ($did === 'elsewhere' || $did === 'conflict') {
                    $isV0Block = $held !== null && $held > 0 && $version === 0;
                    $writeDiag = [
                        'kind' => $isV0Block ? 'version0_blocked' : ($did === 'elsewhere' ? 'write_elsewhere' : 'write_conflict'),
                        'http_status' => 409,
                        'code' => $did === 'elsewhere' ? 'groddle_save_elsewhere' : 'groddle_save_conflict',
                        'message' => $isV0Block ? 'Blocked version=0 write over existing save' : "Write refused ({$did})",
                        'version' => (int) ($held ?? 0),
                        'detail' => ['incomingVersion' => $version, 'storedLevel' => (int) ($row['level'] ?? 0), 'takeover' => $takeover, 'seq' => $seq],
                    ];
                    throw self::refusal($did, $row);
                }
                $ledger = Ledger::fromSeams($this->minn);
                // Decode incoming and stored playerState ONCE inside the FOR UPDATE transaction (shared by
                // HomeRooms::carry, regressionReason, isTutorialGraduation, levelOf, and Ledger::write).
                $rawState = is_string($save['entries']['playerState'] ?? null) && $save['entries']['playerState'] !== '' ? $save['entries']['playerState'] : null;
                $decoded = $rawState !== null ? json_decode($rawState, true) : null;
                $stateArr = is_array($decoded) ? $decoded : null;
                $storedState = null;
                if ($row !== null && ($row['data'] ?? '') !== '') {
                    $storedSave = SaveShape::decode((string) $row['data']);
                    $storedPsRaw = is_string($storedSave?->entries?->playerState ?? null) ? (string) $storedSave->entries->playerState : '';
                    if ($storedPsRaw !== '') {
                        $decodedStored = json_decode($storedPsRaw, true);
                        if (is_array($decodedStored)) {
                            $storedState = $decodedStored;
                        }
                    }
                }
                // #1746: the rooms a tab from before them does not send (HomeRooms), before anything counts the save.
                $save['entries'] = HomeRooms::carry($save['entries'], (string) ($row['data'] ?? ''), $stateArr, $storedState);
                $entries = $save['entries'];
                if (($entries['playerState'] ?? null) !== $rawState) {
                    $rawState = is_string($entries['playerState'] ?? null) && $entries['playerState'] !== '' ? $entries['playerState'] : null;
                    $decoded = $rawState !== null ? json_decode($rawState, true) : null;
                    $stateArr = is_array($decoded) ? $decoded : null;
                }
                if ($held === null && !self::hasPlayerState($entries)) {
                    // Never insert an initial version=1 row without playerState (e.g. early location-only flush during new-player boot).
                    if ($writer !== '') {
                        self::recordWriter($db, (int) $user, $writer, $nowTs);
                    }
                    return ['skipped' => 'no_player_state', 'version' => 0, 'updated_at' => null];
                }
                if ($did === 'takeover') {
                    // H10: server-tracked writer timestamp only (never trust client-supplied `since`).
                    $serverSince = self::writerSince($db, (int) $user, $writer);
                    if ($serverSince === null) {
                        $writeDiag = [
                            'kind' => 'write_elsewhere',
                            'http_status' => 409,
                            'code' => 'groddle_save_elsewhere',
                            'message' => 'Takeover refused (unknown writer timestamp)',
                            'version' => (int) ($held ?? 0),
                            'detail' => ['incomingVersion' => $version, 'takeover' => true],
                        ];
                        throw self::refusal('elsewhere', $row);
                    }
                    $entries = $ledger->reapply($user, $entries, Ledger::takeoverSince($serverSince, $row === null ? null : (string) $row['updated_at']), $nowTs);
                }
                // G1329: what reapply added is in the stored copy only; the page must load it before it writes again.
                $reload = $did === 'takeover' && $entries !== $save['entries'];
                if ($reload && ($entries['playerState'] ?? null) !== $rawState) {
                    $rawState = is_string($entries['playerState'] ?? null) && $entries['playerState'] !== '' ? $entries['playerState'] : null;
                    $decoded = $rawState !== null ? json_decode($rawState, true) : null;
                    $stateArr = is_array($decoded) ? $decoded : null;
                }
                // #1792: refuse wipe/reset saves BEFORE Ledger::write() so neither save nor ledger can be zeroed.
                $regReason = $row !== null ? self::regressionReason((string) $row['data'], $entries, $stateArr, $storedState) : null;
                if ($regReason !== null) {
                    $writeDiag = [
                        'kind' => 'regression_blocked',
                        'http_status' => 409,
                        'code' => 'groddle_save_regression',
                        'message' => "Blocked regressive save ({$regReason})",
                        'version' => (int) ($held ?? 0),
                        'detail' => [
                            'reason' => $regReason,
                            'storedLevel' => (int) ($row['level'] ?? 0),
                            'incomingLevel' => self::levelOf($entries, $stateArr),
                            'storedBytes' => strlen((string) ($row['data'] ?? '')),
                            'incomingBytes' => $incomingBytes,
                        ],
                    ];
                    throw self::refusal('regression', $row);
                }
                $checked = $ledger->write($user, $entries, $nowTs, $stateArr);
                $checkedRaw = is_string($checked['entries']['playerState'] ?? null) && $checked['entries']['playerState'] !== '' ? $checked['entries']['playerState'] : null;
                if ($checkedRaw !== $rawState) {
                    $decoded = $checkedRaw !== null ? json_decode($checkedRaw, true) : null;
                    $stateArr = is_array($decoded) ? $decoded : null;
                }
                $storedEntries = $row !== null ? self::storedGameDayEntries((string) $row['data']) : null;
                $finalEntries = self::hasTesterLabState($checked['entries'], $stateArr)
                    ? self::sanitizeTesterLab($checked['entries'], TesterLab::tierOf($db, (int) $user))
                    : $checked['entries'];
                $finalRaw = is_string($finalEntries['playerState'] ?? null) && $finalEntries['playerState'] !== '' ? $finalEntries['playerState'] : null;
                if ($finalRaw !== $checkedRaw) {
                    $decoded = $finalRaw !== null ? json_decode($finalRaw, true) : null;
                    $stateArr = is_array($decoded) ? $decoded : null;
                }
                $finalEntries = self::enforceMonotonicGameDay($finalEntries, $storedEntries, $nowTs, $stateArr);
                $finalEntries = ApartmentFixtures::cleanSave($finalEntries);
                $json = SaveShape::encode(['entries' => $finalEntries] + $save);
                $level = self::levelOf($finalEntries, $stateArr);
                // #2012 (Austin 2026-12-28 Option A): detect first-time tutorial graduation so Global Chat
                // can welcome the new player once, server-authoritatively and persistently across restarts.
                $graduated = self::isTutorialGraduation($row, $stateArr, $storedState);
                if ($graduated) {
                    $credited = $db->table(Ledger::CREDITED);
                    $graduated = $db->execute("INSERT IGNORE INTO {$credited} (user_id, kind, ref, n, at) VALUES (?, 'global_welcome', 'welcome', 1, ?)", [(int) $user, $now]) > 0;
                }
                if ($row !== null) {
                    self::maybeSnapshot($db, (int) $user, $row, $level, strlen($json), $nowTs);
                }
                $written = $held === null
                    ? $db->execute("INSERT IGNORE INTO {$table} (user_id, data, level, version, updated_at, writer, seq) VALUES (?, ?, ?, 1, ?, ?, ?)", [$user, $json, $level, $now, $writer, $seq])
                    : $db->execute("UPDATE {$table} SET data = ?, level = ?, version = version + 1, updated_at = ?, writer = ?, seq = ? WHERE user_id = ? AND version = ?", [$json, $level, $now, $writer, $seq, $user, $held]);
                if ($written === 0) {
                    $writeDiag = [
                        'kind' => 'write_conflict',
                        'http_status' => 409,
                        'code' => 'groddle_save_conflict',
                        'message' => 'Concurrent version race on UPDATE',
                        'version' => (int) ($held ?? 0),
                    ];
                    throw self::refusal('conflict', $db->row("SELECT version, writer, seq, updated_at, data FROM {$table} WHERE user_id = ?", [$user]));
                }
                if ($writer !== '') {
                    self::recordWriter($db, (int) $user, $writer, $nowTs);
                }
                return ['json' => $json, 'checked' => $checked, 'version' => ($held ?? 0) + 1, 'took' => $did === 'takeover', 'reload' => $reload, 'graduated' => $graduated];
            });
        } catch (\Throwable $err) {
            SaveErrors::record($db, ($writeDiag ?? [
                'kind' => 'write_error',
                'http_status' => $err instanceof RestError ? $err->status : 500,
                'code' => $err instanceof RestError ? $err->errorCode : get_class($err),
                'message' => $err->getMessage(),
                'version' => $version,
            ]) + [
                'user_id' => (int) $user,
                'source' => 'server',
                'save_bytes' => $incomingBytes,
                'build' => $incomingBuild,
                'browser' => $ua,
            ]);
            throw $err;
        }
        if (isset($out['skipped'])) {
            return Response::json(['version' => 0, 'updatedAt' => null, 'serverNow' => self::serverNowMs(), 'skipped' => $out['skipped']]);
        }
        if (isset($out['superseded'])) {
            return Response::json(['version' => $out['version'], 'updatedAt' => SaveShape::time($out['updated_at']), 'serverNow' => self::serverNowMs(), 'superseded' => true]);
        }
        $checked = $out['checked'];
        $answer = ['version' => $out['version'], 'updatedAt' => SaveShape::time($now), 'serverNow' => self::serverNowMs(), 'size' => strlen($out['json'])];
        if ($out['took']) {
            $answer['took'] = true;
        }
        if ($out['reload']) {
            $answer['reload'] = true;
        }
        if (!LedgerMath::nothing($checked['clamped'])) {
            $answer['ledger'] = ['corrected' => ['items' => (object) $checked['clamped']['items'], 'currants' => $checked['clamped']['currants']], 'text' => $checked['text']];
        }
        if (!empty($out['graduated'])) {
            try {
                $name = (new Characters($db))->namesOf([(int) $user])[(int) $user] ?? '';
                if ($name !== '') {
                    (new RealtimeCall($this->minn))->post('global_welcome', ['player' => (int) $user, 'name' => $name]);
                }
            } catch (\Throwable) {
                // Best-effort welcome notice; never fail a save write.
            }
        }
        return Response::json($answer);
    }

    /** A page's name for itself, or '' (an older game, or none given). */
    private static function writerOf(mixed $value): string
    {
        return is_string($value) && preg_match(self::WRITER, $value) === 1 ? $value : '';
    }

    /** The 409 for a refused write: the version held, when it was saved and the stored copy's own savedAt. */
    private static function refusal(string $why, ?array $row): RestError
    {
        $savedAt = 0;
        if ($row !== null) {
            $stored = SaveShape::decode((string) ($row['data'] ?? ''));
            $state = is_string($stored?->entries?->playerState ?? null) ? json_decode((string) $stored->entries->playerState, true) : null;
            $savedAt = is_array($state) && is_numeric($state['savedAt'] ?? null) ? (int) $state['savedAt'] : 0;
        }
        $data = ['version' => (int) ($row['version'] ?? 0), 'updatedAt' => $row === null ? null : SaveShape::time((string) $row['updated_at']), 'savedAt' => $savedAt, 'serverNow' => self::serverNowMs()];
        return match ($why) {
            'elsewhere' => new RestError('groddle_save_elsewhere', 'This character was opened in another window or device after this copy was loaded.', 409, $data),
            'outdated' => new RestError('groddle_save_outdated', 'A newer version of the game saved this character. Reload to carry on.', 409, $data),
            'regression' => new RestError('groddle_save_regression', 'Refused to overwrite your character with an earlier or reset save. Reload to restore your character.', 409, $data),
            default => new RestError('groddle_save_conflict', 'This character was saved somewhere else after this copy was loaded.', 409, $data),
        };
    }

    /**
     * #1792: PURE regression/wipe detector comparing an existing stored save against an incoming
     * multiplayer write. Returns a short reason string when the write looks like an accidental
     * fresh-tutorial reset or level/XP wipe, or null when safe to write.
     *
     * @param array<string, string> $incomingEntries
     */
    public static function regressionReason(?string $storedRaw, array $incomingEntries, ?array $incomingState = null, ?array $storedState = null): ?string
    {
        if ($storedState === null) {
            if ($storedRaw === null || $storedRaw === '') {
                return null;
            }
            $storedSave = SaveShape::decode($storedRaw);
            $storedPsRaw = is_string($storedSave?->entries?->playerState ?? null) ? (string) $storedSave->entries->playerState : '';
            if ($storedPsRaw === '') {
                return null;
            }
            $decodedStored = json_decode($storedPsRaw, true);
            if (!is_array($decodedStored)) {
                return null;
            }
            $storedState = $decodedStored;
        }
        $incomingPsRaw = is_string($incomingEntries['playerState'] ?? null) ? trim($incomingEntries['playerState']) : '';
        if ($incomingPsRaw === '') {
            return 'missing_player_state';
        }
        if ($incomingState === null) {
            $d = json_decode($incomingPsRaw, true);
            $incomingState = is_array($d) ? $d : null;
        }
        if (!is_array($incomingState)) {
            return 'invalid_player_state';
        }
        $storedLevel = Profiles::levelIn($storedState) ?? 0;
        $incomingLevel = Profiles::levelIn($incomingState) ?? 0;
        $storedXp = is_numeric($storedState['player']['xp'] ?? null) ? (float) $storedState['player']['xp'] : 0.0;
        $incomingXp = is_numeric($incomingState['player']['xp'] ?? null) ? (float) $incomingState['player']['xp'] : 0.0;
        if ($storedLevel >= 2 && $incomingLevel < $storedLevel && ($incomingXp < $storedXp || ($storedLevel - $incomingLevel) >= 2)) {
            return 'level_drop';
        }
        if ($storedXp >= 100 && $incomingXp <= 0) {
            return 'xp_wiped';
        }
        $storedNewxp = (string) ($storedState['systems']['features']['newxp']['status'] ?? '');
        if (($storedNewxp === 'done' || $storedNewxp === 'skipped') && $incomingLevel <= 1) {
            $locRaw = is_string($incomingEntries['location'] ?? null) ? $incomingEntries['location'] : '';
            $loc = $locRaw !== '' ? json_decode($locRaw, true) : null;
            if (is_array($loc) && ($loc['tsid'] ?? '') === 'NEWXP_CLOUDS') {
                return 'tutorial_reset';
            }
        }
        return null;
    }

    /**
     * #1792: stores a rolling pre-write snapshot of the previous stored save in groddle_mp_save_backups
     * every BACKUP_INTERVAL_S seconds, or whenever level changes or save size shrinks sharply (>40%).
     * Keeps at most BACKUP_KEEP snapshots per user_id; best-effort so a missing table never blocks saves.
     */
    private static function maybeSnapshot(Db $db, int $user, array $prevRow, int $newLevel, int $newBytes, int $nowTs): void
    {
        $prevData = (string) ($prevRow['data'] ?? '');
        if ($prevData === '') {
            return;
        }
        $prevBytes = strlen($prevData);
        $prevVer = (int) ($prevRow['version'] ?? 0);
        if ($prevVer <= 0) {
            return;
        }
        $prevLevel = is_numeric($prevRow['level'] ?? null) ? (int) $prevRow['level'] : 0;
        $reason = null;
        if ($prevLevel > 0 && $newLevel !== $prevLevel) {
            $reason = 'level';
        } elseif ($prevBytes > 20480 && $newBytes < (int) ($prevBytes * 0.6)) {
            $reason = 'shrink';
        }
        try {
            $bt = $db->table(self::BACKUP_TABLE);
            if ($reason === null) {
                $last = $db->value("SELECT saved_at FROM {$bt} WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$user]);
                $lastTs = is_string($last) ? strtotime($last . ' UTC') : false;
                if ($lastTs === false || ($nowTs - $lastTs) >= self::BACKUP_INTERVAL_S) {
                    $reason = 'periodic';
                }
            }
            if ($reason === null) {
                return;
            }
            $db->execute(
                "INSERT INTO {$bt} (user_id, version, level, reason, data, saved_at) VALUES (?, ?, ?, ?, ?, ?)",
                [$user, $prevVer, $prevLevel, $reason, $prevData, gmdate('Y-m-d H:i:s', $nowTs)]
            );
            $ids = $db->rows("SELECT id FROM {$bt} WHERE user_id = ? ORDER BY id DESC", [$user]);
            if (count($ids) > self::BACKUP_KEEP) {
                $drop = array_map(static fn (array $r): int => (int) $r['id'], array_slice($ids, self::BACKUP_KEEP));
                $placeholders = implode(', ', array_fill(0, count($drop), '?'));
                $db->execute("DELETE FROM {$bt} WHERE user_id = ? AND id IN ({$placeholders})", [$user, ...$drop]);
            }
        } catch (\Throwable) {
            // Best-effort: never block a live save if the backup table has not been migrated yet.
        }
    }

    /**
     * Extracts only lastNewDayKey and lastNewDayTs from a stored save JSON blob without decoding the
     * entire ~600 KB payload on every write, falling back to SaveShape::decode if escaped values appear.
     *
     * @return array<string, string>|null
     */
    private static function storedGameDayEntries(string $rawData): ?array
    {
        if (!str_contains($rawData, 'lastNewDay')) {
            return [];
        }
        if (preg_match('/(?:[{,])\s*"lastNewDay(?:Key|Ts)"\s*:\s*"[^"]*\\\\/', $rawData) === 1) {
            $storedSave = SaveShape::decode($rawData);
            return $storedSave !== null && is_object($storedSave->entries ?? null)
                ? array_filter((array) $storedSave->entries, 'is_string')
                : null;
        }
        $out = [];
        if (preg_match_all('/(?:[{,])\s*"(lastNewDayKey|lastNewDayTs)"\s*:\s*"([^"\\\\]*)"/', $rawData, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $out[$hit[1]] = $hit[2];
            }
        }
        return $out;
    }

    /** Whether the save's playerState carries a tester-lab feature slice or any Testers' Lab keepsake in inventory. */
    public static function hasTesterLabState(array $entries, ?array $state = null): bool
    {
        if ($state === null) {
            if (!is_string($entries['playerState'] ?? null) || $entries['playerState'] === '') {
                return false;
            }
            $decoded = json_decode($entries['playerState'], true, 128);
            if (!is_array($decoded)) {
                return false;
            }
            $state = $decoded;
        }
        $features = is_array($state['systems'] ?? null) && is_array($state['systems']['features'] ?? null)
            ? $state['systems']['features']
            : null;
        if ($features !== null && array_key_exists('tester-lab', $features)) {
            return true;
        }
        $inv = $state['inventory'] ?? null;
        if (is_array($inv)) {
            foreach (self::LAB_KEEPSAKE_TIERS as $keepsake => $_) {
                if (array_key_exists($keepsake, $inv)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * PURE: sanitizes playerState.systems.features['tester-lab'] and playerState.inventory
     * against the character's server-authenticated Testers' Lab tier (0..5): clamps unlockedTier,
     * clears unearned flags (stylesUnlocked below Tier 1, wallJumpLab and architectPlaque below
     * Tier 5), and strips keepsakes whose required tier exceeds $tier while leaving every earned
     * keepsake of honest Tier 1-5 testers intact.
     *
     * @param array<string, string> $entries
     * @return array<string, string>
     */
    public static function sanitizeTesterLab(array $entries, int $tier): array
    {
        if (!is_string($entries['playerState'] ?? null) || $entries['playerState'] === '') {
            return $entries;
        }
        $state = json_decode($entries['playerState'], false, 128);
        if (!$state instanceof \stdClass) {
            return $entries;
        }
        $tier = max(0, min(5, $tier));
        $changed = false;

        $features = ($state->systems ?? null) instanceof \stdClass ? ($state->systems->features ?? null) : null;
        if ($features instanceof \stdClass && property_exists($features, 'tester-lab')) {
            $lab = $features->{'tester-lab'};
            if ($lab instanceof \stdClass) {
                if (property_exists($lab, 'unlockedTier')) {
                    $raw = is_numeric($lab->unlockedTier) ? max(0, (int) floor((float) $lab->unlockedTier)) : 0;
                    $clamped = min($raw, $tier);
                    if ($lab->unlockedTier !== $clamped) {
                        $lab->unlockedTier = $clamped;
                        $changed = true;
                    }
                }
                if ($tier < 1 && ($lab->stylesUnlocked ?? false) !== false) {
                    $lab->stylesUnlocked = false;
                    $changed = true;
                }
                if ($tier < 5 && ($lab->wallJumpLab ?? false) !== false) {
                    $lab->wallJumpLab = false;
                    $changed = true;
                }
                if ($tier < 5 && property_exists($lab, 'architectPlaque') && $lab->architectPlaque !== false) {
                    unset($lab->architectPlaque);
                    $changed = true;
                }
                if (property_exists($lab, 'keepsakes') && is_array($lab->keepsakes)) {
                    $kept = [];
                    foreach ($lab->keepsakes as $k) {
                        if (is_string($k) && isset(self::LAB_KEEPSAKE_TIERS[$k]) && $tier >= self::LAB_KEEPSAKE_TIERS[$k] && !in_array($k, $kept, true)) {
                            $kept[] = $k;
                        }
                    }
                    if ($kept !== $lab->keepsakes) {
                        $lab->keepsakes = $kept;
                        $changed = true;
                    }
                }
            } else {
                unset($features->{'tester-lab'});
                $changed = true;
            }
        }

        $inv = $state->inventory ?? null;
        if ($inv instanceof \stdClass) {
            foreach (self::LAB_KEEPSAKE_TIERS as $keepsake => $needTier) {
                if ($tier < $needTier && property_exists($inv, $keepsake)) {
                    unset($inv->{$keepsake});
                    $changed = true;
                }
            }
        }

        if (!$changed) {
            return $entries;
        }
        $entries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $entries;
    }

    /** H3: current server wall clock in milliseconds. */
    private static function serverNowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /** H10: records a page writer's last server-confirmed Unix timestamp (pruning beyond WRITER_KEEP). */
    public static function recordWriter(Db $db, int $user, string $writer, int $at): void
    {
        if ($writer === '' || $at <= 0) {
            return;
        }
        $t = $db->table(Ledger::CREDITED);
        $db->execute(
            "INSERT INTO {$t} (user_id, kind, ref, n, at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = VALUES(n), at = VALUES(at)",
            [$user, self::WRITER_KIND, $writer, $at, gmdate('Y-m-d H:i:s', $at)]
        );
        $rows = $db->rows(
            "SELECT ref FROM {$t} WHERE user_id = ? AND kind = ? ORDER BY n DESC, ref ASC",
            [$user, self::WRITER_KIND]
        );
        if (count($rows) > self::WRITER_KEEP) {
            $drop = array_map(static fn (array $r): string => (string) $r['ref'], array_slice($rows, self::WRITER_KEEP));
            $placeholders = implode(', ', array_fill(0, count($drop), '?'));
            $db->execute(
                "DELETE FROM {$t} WHERE user_id = ? AND kind = ? AND ref IN ({$placeholders})",
                [$user, self::WRITER_KIND, ...$drop]
            );
        }
    }

    /** H10: looks up a writer's last server-confirmed Unix timestamp, or null when unknown/forged. */
    public static function writerSince(Db $db, int $user, string $writer): ?int
    {
        if ($writer === '') {
            return null;
        }
        $v = $db->value(
            'SELECT n FROM ' . $db->table(Ledger::CREDITED) . ' WHERE user_id = ? AND kind = ? AND ref = ?',
            [$user, self::WRITER_KIND, $writer]
        );
        return $v === null ? null : (int) $v;
    }

    /** H3: official Dametime key ("Y-MM-DD") for a Unix timestamp in seconds. */
    public static function gameDayKey(int $nowSec): string
    {
        $elapsed = $nowSec - self::GAME_EPOCH_S;
        $year = (int) floor($elapsed / self::GAME_YEAR_S);
        $withinYear = $elapsed - $year * self::GAME_YEAR_S;
        $dayOfYear = (int) floor($withinYear / self::GAME_DAY_S);
        $cumulative = 0;
        $monthNumber = 12;
        $monthDay = 1;
        foreach (self::MONTH_LENGTHS as $i => $len) {
            $cumulative += $len;
            if ($cumulative > $dayOfYear) {
                $monthNumber = $i + 1;
                $monthDay = $dayOfYear + 1 - ($cumulative - $len);
                break;
            }
        }
        return sprintf('%d-%02d-%02d', $year, $monthNumber, $monthDay);
    }

    /**
     * H3: parses a "Y-MM-DD" Dametime key into [year, month, day], or null when malformed.
     *
     * @return array{0: int, 1: int, 2: int}|null
     */
    private static function parseGameDayKey(?string $key): ?array
    {
        if (!is_string($key) || preg_match('/^(-?\d+)-(\d{1,2})-(\d{1,2})$/', trim($key), $m) !== 1) {
            return null;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        if ($month < 1 || $month > 12 || $day < 1 || $day > self::MONTH_LENGTHS[$month - 1]) {
            return null;
        }
        return [$year, $month, $day];
    }

    /**
     * @param array{0: int, 1: int, 2: int} $a
     * @param array{0: int, 1: int, 2: int} $b
     */
    private static function compareGameDayTuple(array $a, array $b): int
    {
        return ($a[0] <=> $b[0]) ?: (($a[1] <=> $b[1]) ?: ($a[2] <=> $b[2]));
    }

    /** H3: highest legitimate Glitchmas season year as of $nowSec (America/Los_Angeles). */
    public static function currentGlitchmasYear(int $nowSec): int
    {
        $dt = (new \DateTimeImmutable('@' . $nowSec))->setTimezone(new \DateTimeZone('America/Los_Angeles'));
        $y = (int) $dt->format('Y');
        $m = (int) $dt->format('n');
        return $m === 12 ? $y : $y - 1;
    }

    /**
     * H3 (PURE): enforces a monotonic high-water mark and server-time ceiling on lastNewDayKey /
     * lastNewDayTs, and strips any future-year keys from playerState.systems.features.seasons.yetiMail.
     *
     * @param array<string, string> $incomingEntries
     * @param array<string, string>|null $storedEntries
     * @return array<string, string>
     */
    public static function enforceMonotonicGameDay(array $incomingEntries, ?array $storedEntries, int $nowSec, ?array $incomingState = null): array
    {
        $serverKey = self::gameDayKey($nowSec);
        $serverParsed = self::parseGameDayKey($serverKey);
        $serverTsMs = $nowSec * 1000;

        $extract = static function (?array $entries): array {
            if ($entries === null) {
                return [null, null];
            }
            $rawKey = is_string($entries['lastNewDayKey'] ?? null) ? trim($entries['lastNewDayKey']) : '';
            $parsed = self::parseGameDayKey($rawKey);
            if ($parsed !== null) {
                return [sprintf('%d-%02d-%02d', $parsed[0], $parsed[1], $parsed[2]), $parsed];
            }
            $rawTs = $entries['lastNewDayTs'] ?? null;
            if (is_string($rawTs) && is_numeric(trim($rawTs))) {
                $ms = (float) trim($rawTs);
                if (is_finite($ms) && $ms > 0) {
                    $derived = self::gameDayKey((int) floor($ms / 1000));
                    return [$derived, self::parseGameDayKey($derived)];
                }
            }
            return [null, null];
        };

        [$storedKey, $storedParsed] = $extract($storedEntries);
        [, $incomingParsed] = $extract($incomingEntries);

        if ($storedParsed !== null) {
            if ($incomingParsed === null || self::compareGameDayTuple($incomingParsed, $storedParsed) < 0) {
                $incomingEntries['lastNewDayKey'] = $storedKey;
                $incomingParsed = $storedParsed;
                if (is_string($storedEntries['lastNewDayTs'] ?? null) && $storedEntries['lastNewDayTs'] !== '') {
                    $incomingEntries['lastNewDayTs'] = $storedEntries['lastNewDayTs'];
                }
            }
        }

        if ($incomingParsed !== null && $serverParsed !== null && self::compareGameDayTuple($incomingParsed, $serverParsed) > 0) {
            $incomingEntries['lastNewDayKey'] = $serverKey;
            $incomingEntries['lastNewDayTs'] = (string) $serverTsMs;
        } elseif (is_string($incomingEntries['lastNewDayTs'] ?? null) && is_numeric(trim($incomingEntries['lastNewDayTs']))) {
            $inTs = (float) trim($incomingEntries['lastNewDayTs']);
            if ($inTs > ($nowSec + 60) * 1000) {
                $incomingEntries['lastNewDayTs'] = (string) $serverTsMs;
            }
        }

        if (is_string($incomingEntries['playerState'] ?? null) && $incomingEntries['playerState'] !== '') {
            $needsStrip = $incomingState === null;
            if (!$needsStrip) {
                $seasonsArr = is_array($incomingState['systems'] ?? null) && is_array($incomingState['systems']['features'] ?? null)
                    ? ($incomingState['systems']['features']['seasons'] ?? null)
                    : null;
                $yetiMail = is_array($seasonsArr) && is_array($seasonsArr['yetiMail'] ?? null) ? $seasonsArr['yetiMail'] : null;
                if ($yetiMail !== null) {
                    $maxYear = self::currentGlitchmasYear($nowSec);
                    foreach ($yetiMail as $k) {
                        if (!is_string($k) || (preg_match('/^(?:[a-z_]+:)?(\d{4,})$/', $k, $m) === 1 && (int) $m[1] > $maxYear)) {
                            $needsStrip = true;
                            break;
                        }
                    }
                }
            }
            $state = $needsStrip ? json_decode($incomingEntries['playerState'], false, 128) : null;
            if ($state instanceof \stdClass) {
                $seasons = ($state->systems ?? null) instanceof \stdClass && ($state->systems->features ?? null) instanceof \stdClass
                    ? ($state->systems->features->seasons ?? null)
                    : null;
                if ($seasons instanceof \stdClass && is_array($seasons->yetiMail ?? null)) {
                    $maxYear = self::currentGlitchmasYear($nowSec);
                    $kept = [];
                    $changed = false;
                    foreach ($seasons->yetiMail as $k) {
                        if (!is_string($k)) {
                            $changed = true;
                            continue;
                        }
                        if (preg_match('/^(?:[a-z_]+:)?(\d{4,})$/', $k, $m) === 1 && (int) $m[1] > $maxYear) {
                            $changed = true;
                            continue;
                        }
                        $kept[] = $k;
                    }
                    if ($changed) {
                        $seasons->yetiMail = $kept;
                        $incomingEntries['playerState'] = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }
                }
            }
        }

        return $incomingEntries;
    }

    /** A suspended account (AdminConsole bans) neither loads nor writes its multiplayer save. */
    private static function refuseSuspended(\Minn\Db $db, int $user, ?Request $request = null): void
    {
        if (AdminConsole::banned($db, $user, $request) !== null) {
            throw new RestError('groddle_suspended', AdminConsole::SUSPENDED, 403);
        }
    }
}
