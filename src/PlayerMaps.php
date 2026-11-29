<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Community maps, phase A (research/coverage/community-maps-plan-2026-11-29.md sections 2 and 4)
 * and A+ (players' own art and sharing with testers, scratchpad maps-art-share.md): the private map
 * maker. A player makes their own maps with the level builder's editor (MapsPages, /maps/make/),
 * brings their own art into them, plays them in solo and may share one with the other testers;
 * nothing is public yet. The drafts are the level builder's (BuilderStore, BuilderOps), each with
 * its owner, under groddle/v1/maps/, the session's (the cookie with its REST nonce), never a
 * builder key:
 *
 *   GET  maps/me                          {"enabled","allowed","reason","drafts":[Draft],"maxDrafts","limits","hubId"}
 *   GET  maps/drafts                      {"drafts":[Draft],"maxDrafts"}  the caller's own, not archived
 *   POST maps/drafts {title, fork?}       201 the zone (rev 1), its id made here: m<user id>-<6 hex>;
 *                                         fork: a shipped street's tsid, copied in (MapFork) and named
 *                                         in basedOn (422 maps_fork_too_big past the limits); 429
 *                                         maps_quota past maxDrafts. A template street is the
 *                                         editor's to add (street.add, js/builder/templates.js
 *                                         newStreetOps); a `template` field here is not read
 *   GET  maps/drafts/{id}                 the zone; ETag "<rev>"; If-None-Match "<rev>" answers 304
 *   POST maps/drafts/{id}/ops {ops,note}  If-Match → {"rev","changed"}, as admin/builder's ops: 428
 *                                         builder_rev_required, 409 builder_rev_conflict {rev}, 413,
 *                                         422 builder_invalid {op, reason}; and 403 maps_op_not_allowed {op, reason}
 *   POST maps/drafts/{id}/archive         {"id","state":"archived"}; archiving unshares
 *   GET  maps/drafts/{id}/play            AdminBuilder::bundle's shape, edits always empty, art the
 *                                         map's own uploads it names: name => {sha256, url} (url is
 *                                         /maps-art/<id>/<sha256>, below; art a moderator removed is
 *                                         left out, so the game draws its missing-art fallback);
 *                                         draft also has basedOn, shared, mine (the caller owns it)
 *                                         and author {id, name}. The owner's map, or any allowed
 *                                         player's look at a shared map whose owner the gate still
 *                                         allows (play only: never the zone, ops or revisions)
 *                                         (js/builder/draft-play.js ?mapdraft=)
 *
 *   Players' own art (an upload runs BuilderIntake exactly as admin/builder/assets does; owner only):
 *   POST maps/drafts/{id}/art {name, file2, file3?, cc0: true, tool?, prompt?, inputs?, role?}
 *                                         201 {report, asset, op, kept: true, name, usage}: kept. name
 *                                         is the stored name gz_u<user id>_<name> (send the bare name,
 *                                         lowercase words joined by _; the prefix is added here, or
 *                                         may already be the caller's own); asset is the zone's
 *                                         assets{} row: origin "player", licence "CC0-1.0", author
 *                                         the player's character name, tool/prompt when sent, and
 *                                         intake's sha256, w, h, registration, inputs, intake; op is
 *                                         the asset.set that puts it in the map (sent through ops
 *                                         with If-Match, like any edit). 200 the same when that name
 *                                         already holds that picture in this map.
 *                                         400 maps_art_cc0: cc0 is not true (the form's tick, "I made
 *                                         this art, or it is already CC0, and I dedicate it to the
 *                                         public domain (CC0)."); 400 maps_art_bad_name; 422
 *                                         builder_asset_refused {report} (the intake's report says
 *                                         which check and why); 409 builder_asset_name_taken {name};
 *                                         409 maps_art_removed (a moderator removed that picture);
 *                                         413 maps_art_quota {usage, artPieces, artMB} past the map's
 *                                         PLAYER_LIMITS artPieces (40) or artMB (16 MiB of kept
 *                                         files, 2x and 3x); 413 builder_too_large (a file past
 *                                         BuilderIntake::MAX_BYTES); 429 maps_rate {retryAfter}
 *                                         past ART_PER_MINUTE uploads a minute
 *   GET  maps/drafts/{id}/art             {"art":[{name, label, sha256, w, h, bytes, url, placed,
 *                                         createdAt}], "usage":{pieces, bytes}, "artPieces", "artMB"}:
 *                                         the map's uploads (label: the name without the prefix;
 *                                         placed: the zone names it); usage is what counts
 *
 *   Sharing with testers (owner only, for share and unshare):
 *   POST maps/drafts/{id}/share           {"id","shared":true,"sharedAt"}
 *   POST maps/drafts/{id}/unshare         {"id","shared":false,"sharedAt":null}
 *   GET  maps/shared                      {"maps":[{id, title, author:{id, name}, basedOn:{tsid, name}|null,
 *                                         streets:[{key, tsid, label}], updatedAt}]}: every shared
 *                                         map, the caller's own too, whose owner the gate allows,
 *                                         newest first (MAX_SHARED)
 *
 *   Draft: BuilderStore::list's row {id,title,rev,state,streets,hub,owner,basedOn,shared,updatedBy,updatedAt,createdAt}
 *
 * The art itself is a page route, so an image request with the session cookie can load it:
 *
 *   GET  /maps-art/{id}/{sha256}[?size=3] the kept WebP (2x, or the 3x), only for art of origin
 *                                         player that the map {id} names (or, for its owner, art
 *                                         uploaded into it not yet placed), only to someone the play
 *                                         route would answer, while groddle_maps_enabled is on; with
 *                                         /builder-art/'s closed headers (BuilderArt::headers: image/webp,
 *                                         nosniff, CSP default-src 'none'; sandbox, private, no-store).
 *                                         Anything else is the site's 404 (MapsArt)
 *
 * And the administrators' (AdminMapImport, AdminBuilderAssets: an administrator's session or a
 * builder key, BuilderAuth, so groddle_builder_enabled must be on):
 *
 *   POST admin/maps/import {owner, title, zone, art:[{name, file2, file3?, tool?, prompt?, inputs?, role?}], share?}
 *                                         one call puts a whole map in a player's name: owner is the
 *                                         user id (a player with a character); title as a map's
 *                                         (titleRefused); zone a groddle-zone/1 document of which
 *                                         only streets and assets are read (its id, rev, title and hub
 *                                         are the server's: m<owner>-<6 hex>, rev 1, hub 899 named
 *                                         after the title; edits must be empty and basedOn is none);
 *                                         art names are already the owner's (gz_u<owner>_...) and every
 *                                         gz_ asset row and sprite in the zone must be one of them.
 *                                         Each street goes through allow() and BuilderOps (the
 *                                         community allowlist), the zone through check() with
 *                                         PLAYER_LIMITS, the art through BuilderIntake (author the
 *                                         owner's character name, licence CC0-1.0, origin player) and
 *                                         artPieces/artMB, and the owner's maxDrafts; all or nothing.
 *                                         share: true shares it with testers at once.
 *                                         201 {id, rev, title, owner:{id, name}, shared, art:[{name, sha256, kept}]}
 *                                         400 maps_import_bad {field}; 404 maps_import_owner;
 *                                         403 maps_op_not_allowed {op, reason, street?}; 422
 *                                         builder_invalid {findings}; 422 builder_asset_refused
 *                                         {art: index, report}; 409 builder_asset_name_taken {name};
 *                                         413 maps_art_quota; 429 maps_quota. A key needs drafts:write
 *                                         and assets:write (403 builder_key_scope)
 *   GET  admin/builder/assets?origin=player   every player upload with its owner {id, name}, draft and
 *                                         removed (AdminBuilderAssets)
 *   DELETE admin/builder/assets/{name}    a player upload removed: its files are emptied and it is
 *                                         marked removed (the name and the picture stay taken, so it
 *                                         cannot come back under either), the map keeps its asset row
 *                                         and draws the missing-art fallback. {name, draft, owner, removed: true}
 *
 * The gate, first in every route: the site option groddle_maps_enabled off answers 404
 * maps_disabled to everyone (a release ships it dark, like groddle_builder_enabled); signed out 401;
 * then, phase A, only the players named in groddle_maps_testers (user ids) and with a character,
 * not suspended: anyone else 403 maps_not_allowed (maps/me answers them with allowed false). A
 * draft that is not the caller's, or is archived, is 404 maps_not_found (a shared one is the
 * caller's to play only). The owner is always the session's user, never anything the request says.
 *
 * A player's map is held to BuilderOps::PLAYER_LIMITS (4 streets, 6,000 by 3,000, 512 KB, 200 ops
 * a batch, 20 writes a minute: 429 maps_rate with Retry-After, 40 pieces and 16 MiB of own art) and
 * to the op allowlist (allow()): art is Tiny Speck's library (origin tinyspeck-cc0) or art its owner
 * uploaded into this map (origin player, gz_u<owner>_ names), nothing else; no ways in on shipped
 * streets (edit.*), no hub or hub map (hub.set, hubmap.set; every map is in hub HUB_ID, named after
 * the map, which this keeps when the title changes), and signposts lead only to the map's own
 * streets. Titles: 1 to 48 characters, nothing the word filter catches, no "glitch", no em dash.
 */
final readonly class PlayerMaps
{
    public const ENABLED = 'groddle_maps_enabled';
    public const TESTERS = 'groddle_maps_testers';
    /** The players' maps' hub (the schema's ids are 1-4 digits; Tiny Speck's run 1-143, the builder's new hubs 900-999). */
    public const HUB_ID = '899';
    public const MAX_DRAFTS = 5;
    public const TITLE_MAX = 48;
    public const OP_REFUSED = [
        'hub' => 'A map keeps its own hub: hubs and hub maps are not changed in the map maker.',
        'edit' => 'A map cannot add ways in on the world\'s streets.',
        'new_art' => 'Maps use Tiny Speck\'s art library only.',
        'connect_out' => 'A signpost in a map leads only to the map\'s own streets.',
        'title' => 'Give the map a title of up to 48 characters, with no rude words.',
    ];
    private const BASE = '/groddle/v1/maps';

    public function __construct(private Seams $minn)
    {
    }

    /** Whether the map maker is on for this site (groddle_maps_enabled). */
    public static function enabled(Seams $minn): bool
    {
        return in_array(strtolower(trim((string) ($minn->site->option(self::ENABLED) ?? ''))), ['1', 'yes', 'true', 'on'], true);
    }

    /** The testers' user ids (groddle_maps_testers: ids split by anything not a digit, or a JSON list). @return list<int> */
    public static function testers(Seams $minn): array
    {
        $raw = $minn->site->option(self::TESTERS);
        $parts = is_array($raw) ? $raw : preg_split('/[^0-9]+/', (string) ($raw ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach (is_array($parts) ? $parts : [] as $p) {
            $id = (int) $p;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Who may make maps here: 'disabled', 'signed_out', 'not_allowed' (phase A: not a tester),
     * 'not_player' (no character), 'suspended', or 'allowed'; and the user's id.
     *
     * @return array{0: string, 1: int}
     */
    public static function access(Seams $minn): array
    {
        if (!self::enabled($minn)) {
            return ['disabled', 0];
        }
        $user = $minn->user();
        if ($user === null) {
            return ['signed_out', 0];
        }
        $id = $user->id;
        if (!in_array($id, self::testers($minn), true)) {
            return ['not_allowed', $id];
        }
        $db = $minn->db;
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]) === null && !Capabilities::fromDb($db)->can($id, 'manage_options')) {
            return ['not_player', $id];
        }
        if (AdminConsole::banned($db, $id) !== null) {
            return ['suspended', $id];
        }
        return ['allowed', $id];
    }

    /** A title's refusal reason, or null when it may be a map's title. */
    public static function titleRefused(mixed $title): ?string
    {
        if (!is_string($title)) {
            return 'title';
        }
        $t = trim($title);
        if ($t === '' || mb_strlen($t) > self::TITLE_MAX || stripos($t, 'glitch') !== false || str_contains($t, "\u{2014}") || WordFilter::has($t)) {
            return 'title';
        }
        return null;
    }

    #[Route(Method::Get, self::BASE . '/me', policy: new Policy(Access::Public))]
    public function me(Request $request): Response
    {
        [$status, $user] = self::access($this->minn);
        $this->refuseOff($status);
        $allowed = $status === 'allowed';
        return self::fresh(Response::json([
            'enabled' => true,
            'allowed' => $allowed,
            'reason' => $allowed ? null : $status,
            'drafts' => $allowed ? $this->store()->owned($user) : [],
            'maxDrafts' => self::MAX_DRAFTS,
            'limits' => BuilderOps::PLAYER_LIMITS,
            'hubId' => self::HUB_ID,
        ]));
    }

    #[Route(Method::Get, self::BASE . '/drafts', policy: new Policy(Access::Public))]
    public function drafts(Request $request): Response
    {
        $user = $this->gate();
        return self::fresh(Response::json(['drafts' => $this->store()->owned($user), 'maxDrafts' => self::MAX_DRAFTS]));
    }

    #[Route(Method::Post, self::BASE . '/drafts', policy: new Policy(Access::Public))]
    public function create(Request $request): Response
    {
        $user = $this->gate();
        $body = BuilderOps::decode($request->body);
        $title = is_object($body) ? ($body->title ?? null) : null;
        if (self::titleRefused($title) !== null) {
            throw new RestError('maps_bad_title', self::OP_REFUSED['title'], 400);
        }
        $title = trim((string) $title);
        $fork = is_object($body) ? ($body->fork ?? null) : null;
        if ($fork !== null && (!is_string($fork) || $fork === '')) {
            throw new RestError('maps_bad_fork', 'Name the street to start from by its tsid.', 400);
        }
        $store = $this->store();
        if ($store->live($user) >= self::MAX_DRAFTS) {
            throw new RestError('maps_quota', 'You have ' . self::MAX_DRAFTS . ' maps already. Archive one to start another.', 429, ['maxDrafts' => self::MAX_DRAFTS]);
        }
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        $hub = (object) ['id' => self::HUB_ID, 'name' => $title];
        for ($try = 0; ; $try++) {
            $id = 'm' . $user . '-' . bin2hex(random_bytes(3));
            $streets = [];
            $assets = null;
            $basedOn = null;
            if (is_string($fork)) {
                $made = MapFork::fork(StaticRoot::fromSite($this->minn)->dir, $fork, $id, $title, self::HUB_ID);
                if ($made === null) {
                    throw new RestError('maps_bad_fork', 'There is no street like that to start from.', 404);
                }
                $streets = [$made['draftStreet']];
                $assets = $made['assets'];
                $basedOn = $made['basedOn'];
            }
            try {
                $zone = $store->create($id, $title, $hub, (string) $user, $user, null, $user, $streets, $assets, $basedOn);
            } catch (RestError $e) {
                if ($e->errorCode === 'builder_exists' && $try < 3) {
                    continue;
                }
                if ($e->errorCode === 'builder_invalid' && $basedOn !== null) {
                    throw new RestError('maps_fork_too_big', 'That street is too big to start a map from: ' . $e->getMessage(), 422, $e->extra);
                }
                throw $e;
            }
            return Response::json($zone, 201)->withHeader('ETag', '"1"')->withHeader('Cache-Control', 'no-store');
        }
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}', policy: new Policy(Access::Public))]
    public function draft(Request $request, string $id): Response
    {
        $row = $this->own($this->gate(), $id);
        $etag = '"' . $row['rev'] . '"';
        if (trim((string) $request->header('if-none-match')) === $etag) {
            return (new Response(304, ['ETag' => $etag, 'Cache-Control' => 'no-store']))->withoutBody();
        }
        return Response::json($row['zone'])->withHeader('ETag', $etag)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/ops', policy: new Policy(Access::Public))]
    public function ops(Request $request, string $id): Response
    {
        $user = $this->gate();
        $this->own($user, $id);
        $ifMatch = AdminBuilder::ifMatch($request);
        $limits = BuilderOps::PLAYER_LIMITS;
        if (strlen($request->body) > $limits['zoneBytes'] + 65536) {
            throw new RestError('builder_too_large', 'A map is at most ' . intdiv($limits['zoneBytes'], 1024) . ' KB.', 413);
        }
        $body = BuilderOps::decode($request->body);
        $ops = is_object($body) ? ($body->ops ?? null) : null;
        if (!is_array($ops) || !array_is_list($ops) || $ops === []) {
            throw new RestError('builder_bad_op', 'Send {"ops": [...]} with at least one op.', 400);
        }
        if (count($ops) > $limits['opsPerBatch']) {
            throw new RestError('builder_too_large', 'At most ' . $limits['opsPerBatch'] . ' ops in a batch.', 413);
        }
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        $note = is_object($body) && is_string($body->note ?? null) ? mb_substr(trim($body->note), 0, 200) : '';
        $done = $this->store()->write($id, $ifMatch, static function (\stdClass $zone) use ($ops): array {
            $changed = [];
            foreach ($ops as $i => $op) {
                $why = self::allow($zone, $op);
                if ($why !== null) {
                    throw new RestError('maps_op_not_allowed', self::OP_REFUSED[$why], 403, ['op' => $i, 'reason' => $why]);
                }
                try {
                    $r = BuilderOps::apply($zone, $op);
                } catch (BuilderOpError $e) {
                    throw new RestError('builder_invalid', $e->getMessage(), 422, ['op' => $i, 'reason' => $e->errorCode]);
                }
                foreach ($r['changed'] as $c) {
                    if (!in_array($c, $changed, true)) {
                        $changed[] = $c;
                    }
                }
            }
            // The hub is the map's, named after it (allow() never lets hub.set through).
            if (($zone->hub ?? null) instanceof \stdClass && is_string($zone->title ?? null)) {
                $zone->hub->name = $zone->title;
            }
            return [$zone, BuilderOps::summary($ops), count($ops), ['changed' => $changed]];
        }, (string) $user, $user, $note);
        return Response::json(['rev' => $done['rev'], 'changed' => $done['extra']['changed'] ?? []])->withHeader('ETag', '"' . $done['rev'] . '"');
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/archive', policy: new Policy(Access::Public))]
    public function archive(Request $request, string $id): Response
    {
        $user = $this->gate();
        $this->own($user, $id);
        $this->store()->archive($id, $user);
        return Response::json(['id' => $id, 'state' => 'archived'])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}/play', policy: new Policy(Access::Public))]
    public function play(Request $request, string $id): Response
    {
        $row = $this->own($this->gate(), $id);
        return self::fresh(Response::json(self::bundle($row['zone'], $row['basedOn'])));
    }

    /**
     * The owner's play bundle: AdminBuilder::bundle's shape with no new art and no edits (a map
     * never has either), and the street it was based on.
     *
     * @param array{tsid: string, name: string, street: string}|null $basedOn
     * @return array<string, mixed>
     */
    public static function bundle(\stdClass $zone, ?array $basedOn): array
    {
        $b = AdminBuilder::bundle($zone);
        $b['draft']['basedOn'] = $basedOn === null ? null : ['tsid' => $basedOn['tsid'], 'name' => $basedOn['name']];
        $b['edits'] = [];
        $b['art'] = new \stdClass();
        return $b;
    }

    /**
     * Why an op may not run on a player's map (an OP_REFUSED key), or null. Checked against the
     * zone as the batch has made it so far, before the op runs; BuilderOps then judges its shape.
     */
    public static function allow(\stdClass $zone, mixed $op): ?string
    {
        if (!$op instanceof \stdClass || !is_string($op->op ?? null)) {
            return null;
        }
        $set = ($op->set ?? null) instanceof \stdClass ? $op->set : new \stdClass();
        switch ($op->op) {
            case 'hub.set':
            case 'hubmap.set':
                return 'hub';
            case 'edit.add':
            case 'edit.remove':
                return 'edit';
            case 'asset.set':
                $name = is_string($op->name ?? null) ? $op->name : '';
                $asset = $op->asset ?? null;
                if (str_starts_with($name, 'gz_') || ($asset !== null && (!$asset instanceof \stdClass || ($asset->origin ?? null) !== 'tinyspeck-cc0'))) {
                    return 'new_art';
                }
                return null;
            case 'zone.set':
                return property_exists($set, 'title') && self::titleRefused($set->title) !== null ? 'title' : null;
            case 'deco.add':
                return self::newArt(($op->deco ?? null) instanceof \stdClass ? ($op->deco->sprite ?? null) : null) ? 'new_art' : null;
            case 'deco.set':
                return self::newArt($set->sprite ?? null) ? 'new_art' : null;
            case 'street.set':
                return property_exists($set, 'hubId') && $set->hubId !== self::HUB_ID ? 'hub' : null;
            case 'street.add':
                $row = $op->draftStreet ?? null;
                $s = $row instanceof \stdClass ? ($row->street ?? null) : null;
                if (!$s instanceof \stdClass) {
                    return null;
                }
                if (($s->hubId ?? null) !== self::HUB_ID) {
                    return 'hub';
                }
                foreach (is_array($s->layers ?? null) ? $s->layers : [] as $layer) {
                    foreach ($layer instanceof \stdClass && is_array($layer->decos ?? null) ? $layer->decos : [] as $d) {
                        if ($d instanceof \stdClass && self::newArt($d->sprite ?? null)) {
                            return 'new_art';
                        }
                    }
                }
                $inZone = self::tsids($zone);
                if (is_string($s->tsid ?? null)) {
                    $inZone[] = $s->tsid;
                }
                foreach (is_array($s->signposts ?? null) ? $s->signposts : [] as $post) {
                    if (!self::connectsIn($post instanceof \stdClass ? ($post->connects ?? null) : null, $inZone)) {
                        return 'connect_out';
                    }
                }
                return null;
            case 'signpost.add':
                $post = $op->signpost ?? null;
                return $post instanceof \stdClass && !self::connectsIn($post->connects ?? null, self::tsids($zone)) ? 'connect_out' : null;
            case 'connect.add':
                return self::connectsIn([$op->connect ?? null], self::tsids($zone)) ? null : 'connect_out';
            case 'connect.set':
                return property_exists($set, 'tsid') && !self::connectsIn([(object) ['tsid' => $set->tsid]], self::tsids($zone)) ? 'connect_out' : null;
            default:
                return null;
        }
    }

    private static function newArt(mixed $sprite): bool
    {
        return is_string($sprite) && str_starts_with($sprite, 'gz_');
    }

    /** @return list<string> */
    private static function tsids(\stdClass $zone): array
    {
        $out = [];
        foreach (is_array($zone->streets ?? null) ? $zone->streets : [] as $row) {
            $t = $row instanceof \stdClass && ($row->street ?? null) instanceof \stdClass ? ($row->street->tsid ?? null) : null;
            if (is_string($t)) {
                $out[] = $t;
            }
        }
        return $out;
    }

    /** Whether every connect in a list (a missing list is none) leads to one of $tsids. @param list<string> $tsids */
    private static function connectsIn(mixed $connects, array $tsids): bool
    {
        if ($connects === null) {
            return true;
        }
        if (!is_array($connects)) {
            return false;
        }
        foreach ($connects as $c) {
            if ($c instanceof \stdClass && !in_array($c->tsid ?? null, $tsids, true)) {
                return false;
            }
        }
        return true;
    }

    /** The caller, once the gate lets them through (see the class comment). */
    private function gate(): int
    {
        [$status, $user] = self::access($this->minn);
        $this->refuseOff($status);
        return match ($status) {
            'allowed' => $user,
            'suspended' => throw new RestError('maps_suspended', AdminConsole::SUSPENDED, 403),
            default => throw new RestError('maps_not_allowed', 'The map maker is with a few testers for now.', 403),
        };
    }

    private function refuseOff(string $status): void
    {
        if ($status === 'disabled') {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        if ($status === 'signed_out') {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
    }

    /** The caller's own draft, not archived; anything else is 404. @return array{id: string, title: string, rev: int, state: string, owner: int, basedOn: ?array, zone: \stdClass} */
    private function own(int $user, string $id): array
    {
        $row = $this->store()->find($id);
        if ($row === null || $row['owner'] !== $user || $row['state'] === 'archived') {
            throw new RestError('maps_not_found', 'You have no map with that id.', 404);
        }
        return $row;
    }

    /** A 429 when the caller has made PLAYER_LIMITS writesPerMinute writes in the last minute, else null. */
    private function rateWait(int $user, ?int $now = null): ?Response
    {
        $now ??= time();
        $db = $this->minn->db;
        $r = $db->row('SELECT COUNT(*) AS n, MIN(r.at) AS first FROM ' . $db->table(BuilderStore::REVISIONS) . ' r JOIN ' . $db->table(BuilderStore::DRAFTS) . ' d ON d.id = r.draft_id WHERE d.owner_id = ? AND r.at >= ?', [$user, gmdate('Y-m-d H:i:s', $now - 60)]);
        if ((int) ($r['n'] ?? 0) < BuilderOps::PLAYER_LIMITS['writesPerMinute']) {
            return null;
        }
        $wait = max(1, 61 - ($now - (int) strtotime(((string) ($r['first'] ?? '')) . ' UTC')));
        return BuilderAuth::refusal(new RestError('maps_rate', 'That is a lot of saving at once. Try again in a moment.', 429, ['retryAfter' => $wait]));
    }

    private static function fresh(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'no-store');
    }

    private function store(): BuilderStore
    {
        return new BuilderStore($this->minn->db);
    }
}
