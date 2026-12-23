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
use Minn\RestError;

/**
 * POST groddle/v1/admin/maps/import: an administrator puts a whole map into a player's name
 * (community maps A+; the routes' shapes are in PlayerMaps' header). The game's
 * tools/maps/export-draft.mjs makes the pack from a builder draft and tools/maps/import-map.mjs
 * sends it: the live PHP takes at most 8 MB a body, so a map's art goes ahead one piece a request
 * (POST admin/maps/import/art, kept for the owner in no map yet), then the map, whose zone names
 * those pieces (a small map may carry its art inline in art[]). Every request stays under
 * PlayerMaps::MAX_ART_BODY.
 *
 *   POST admin/maps/import/art {owner, name, file2, file3?, tool?, prompt?, inputs?, role?}
 *   POST admin/maps/import     {owner, title, zone, art?: [{name, file2, ...}], share?, into?, note?, firstNote?, as?}
 *
 * With into (a map of the owner's), the pack becomes that map's next version (MapVersions) rather than
 * a new map: its first version is its draft as it stands when it had none, the draft becomes the pack,
 * called `as` ("2.1") or the next whole number, and pieces the map holds already are used again. import/art takes into too, for those pieces.
 *
 * The map is held to everything a player's own map is: the title rule (PlayerMaps::titleRefused),
 * every street through the community allowlist (PlayerMaps::allow, as a street.add each, with the
 * pack's art as the owner's own) and BuilderOps, every library asset row through the allowlist as
 * an asset.set, the zone through BuilderOps::check with PLAYER_LIMITS (in BuilderStore::create), the
 * art through BuilderIntake exactly as a player's upload (PlayerMaps::intakeArt: the owner's
 * character name as its maker, CC0-1.0, origin player) and the map's artPieces and artMB, and the
 * owner's maxDrafts. Nothing is kept unless all of it passes: the draft and its art are written in
 * one transaction. The id, rev, hub and owner are the server's; the pack's zone gives only its
 * streets and assets, never edits (a map has no ways in) and never basedOn.
 *
 * An administrator's session or a builder key with both drafts:write and assets:write
 * (BuilderAuth; so groddle_builder_enabled must be on), and groddle_maps_enabled, as every map
 * route. One line in the administrators' log names the map, its owner and its art.
 */
final readonly class AdminMapImport
{
    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Post, '/groddle/v1/admin/maps/import/art', policy: new Policy(Access::Public))]
    public function piece(Request $request): Response
    {
        $who = $this->gate($request);
        $db = $this->minn->db;
        $assets = new BuilderAssets($db);
        $assets->sweepPending();
        $body = json_decode($request->body, true, 16);
        if (!is_array($body) || array_is_list($body)) {
            throw self::bad('body', 'Send {owner, name, file2, ...} as a JSON object.');
        }
        $owner = $this->owner($body['owner'] ?? null);
        $name = PlayerMaps::artName($owner, $body['name'] ?? null);
        if ($name === null || $name !== ($body['name'] ?? null)) {
            throw self::bad('name', "The name is the owner's own (gz_u{$owner}_<lowercase words>).");
        }
        $pending = $assets->pending($owner, $name);
        $held = $pending === null ? $assets->find($name) : null;
        // A piece the map this pack goes into already has: the same picture again is fine, another is not.
        if ($held !== null && is_string($body['into'] ?? null) && $held['draft'] === $body['into'] && $held['owner'] === $owner && $held['origin'] === BuilderAssets::PLAYER) {
            $again = PlayerMaps::intakeArt($body, $owner, PlayerMaps::nameOf($this->minn, $owner), StaticRoot::fromSite($this->minn)->dir);
            if ($again !== null && $again['ok'] && ($again['asset']['sha256'] ?? null) === ($held['asset']['sha256'] ?? '')) {
                return Response::json(['name' => $name, 'sha256' => $held['asset']['sha256'], 'kept' => false, 'pending' => false, 'reused' => true, 'report' => $again['report']])->withHeader('Cache-Control', 'no-store');
            }
        }
        if ($held !== null) {
            throw new RestError('builder_asset_name_taken', "{$name} is already another picture. Pick a new name.", 409, ['name' => $name]);
        }
        $limits = BuilderOps::PLAYER_LIMITS;
        if ($pending === null && $assets->pendingUsage($owner)['pieces'] >= $limits['artPieces']) {
            throw PlayerMaps::quotaRefusal($assets->pendingUsage($owner));
        }
        $done = PlayerMaps::intakeArt($body, $owner, PlayerMaps::nameOf($this->minn, $owner), StaticRoot::fromSite($this->minn)->dir);
        if ($done === null || !$done['ok']) {
            $report = $done['report'] ?? [];
            throw new RestError('builder_asset_refused', PlayerMaps::firstRefusal($report), 422, ['report' => $report]);
        }
        $sha = (string) $done['asset']['sha256'];
        if ($pending !== null && ($pending['asset']['sha256'] ?? null) === $sha) {
            return Response::json(['name' => $name, 'sha256' => $sha, 'kept' => false, 'pending' => true, 'report' => $done['report']])->withHeader('Cache-Control', 'no-store');
        }
        $db->transaction(function () use ($assets, $owner, $name, $pending, $done, $who): void {
            if ($pending !== null) {
                $assets->dropPending($owner, $name);
            }
            $assets->keepPlayer(BuilderAssets::PENDING, $owner, $done, $who->author);
        });
        return Response::json(['name' => $name, 'sha256' => $sha, 'kept' => true, 'pending' => true, 'report' => $done['report']], 201)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, '/groddle/v1/admin/maps/import', policy: new Policy(Access::Public))]
    public function import(Request $request): Response
    {
        $who = $this->gate($request);
        $db = $this->minn->db;
        (new BuilderAssets($db))->sweepPending();
        $body = json_decode($request->body, false, 512);
        if (!$body instanceof \stdClass) {
            throw self::bad('body', 'Send {owner, title, zone} as a JSON object.');
        }
        $owner = $this->owner($body->owner ?? null);
        if (PlayerMaps::titleRefused($body->title ?? null) !== null) {
            throw new RestError('maps_bad_title', PlayerMaps::OP_REFUSED['title'], 400);
        }
        $title = trim((string) $body->title);
        $zone = $body->zone ?? null;
        if (!$zone instanceof \stdClass || !is_array($zone->streets ?? null) || !array_is_list($zone->streets)) {
            throw self::bad('zone', 'zone is a groddle-zone/1 document with a list of streets.');
        }
        if (is_array($zone->edits ?? null) && $zone->edits !== []) {
            throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['edit'], 403, ['op' => 'edits', 'reason' => 'edit']);
        }
        $art = $body->art ?? [];
        if (!is_array($art) || !array_is_list($art)) {
            throw self::bad('art', 'art is a list of {name, file2, ...}.');
        }
        $limits = BuilderOps::PLAYER_LIMITS;
        $store = new BuilderStore($db);
        $into = $body->into ?? null;
        $notes = [];
        if ($into !== null) {
            $map = is_string($into) ? $store->find($into) : null;
            if ($map === null || $map['owner'] !== $owner || $map['state'] === 'archived') {
                throw new RestError('maps_not_found', 'That player has no map with that id.', 404);
            }
            foreach (['note', 'firstNote'] as $k) {
                $notes[$k] = MapVersions::note($body->{$k} ?? null) ?? throw new RestError('maps_version_note', MapVersions::WORDS['note'], 400, ['field' => $k]);
            }
            $notes['as'] = MapVersions::name($body->as ?? null) ?? throw new RestError('maps_version_name', MapVersions::WORDS['name'], 400);
        } elseif ($store->live($owner) >= PlayerMaps::MAX_DRAFTS) {
            throw new RestError('maps_quota', 'That player has ' . PlayerMaps::MAX_DRAFTS . ' maps already.', 429, ['maxDrafts' => PlayerMaps::MAX_DRAFTS]);
        }

        // The art's names first: the owner's, each once, and none already taken; then the pieces
        // sent ahead (import/art) that the zone names.
        $assets = new BuilderAssets($db);
        $names = [];
        foreach ($art as $i => $item) {
            $name = $item instanceof \stdClass ? PlayerMaps::artName($owner, $item->name ?? null) : null;
            if ($name === null || isset($names[$name]) || $name !== ($item->name ?? null)) {
                throw self::bad("art/{$i}/name", "Each art name is the owner's own (gz_u{$owner}_<lowercase words>), once.");
            }
            if ($assets->find($name) !== null) {
                throw new RestError('builder_asset_name_taken', "{$name} is already another picture. Pick a new name.", 409, ['name' => $name]);
            }
            $names[$name] = true;
        }
        $packAssets = ($zone->assets ?? null) instanceof \stdClass ? get_object_vars($zone->assets) : [];
        $wanted = array_values(array_filter(array_map('strval', array_keys($packAssets)), static fn (string $n): bool => str_starts_with($n, 'gz_') && !isset($names[$n])));
        $ahead = $assets->pendingRows($owner, $wanted);
        foreach ($ahead as $name => $_) {
            $names[$name] = true;
        }
        // Pieces the map holds already, named again by this version: their kept rows, whatever the pack says.
        $again = $into === null ? [] : $assets->mapRows($into, $owner, array_values(array_filter($wanted, static fn (string $n): bool => !isset($names[$n]))));
        foreach ($again as $name => $_) {
            $names[$name] = true;
        }
        if (count($names) > $limits['artPieces']) {
            throw PlayerMaps::quotaRefusal(['pieces' => count($names), 'bytes' => 0]);
        }

        // The zone through the community allowlist, as the map maker's own ops would be.
        $hub = (object) ['id' => PlayerMaps::HUB_ID, 'name' => $title];
        $built = (object) ['format' => 'groddle-zone/1', 'id' => 'import', 'title' => $title, 'rev' => 1, 'hub' => $hub, 'streets' => [], 'edits' => [], 'assets' => new \stdClass()];
        foreach ($packAssets as $name => $row) {
            $name = (string) $name;
            if (str_starts_with($name, 'gz_')) {
                if (!isset($names[$name])) {
                    throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['new_art'], 403, ['op' => "assets/{$name}", 'reason' => 'new_art']);
                }
                continue;
            }
            $op = (object) ['op' => 'asset.set', 'name' => $name, 'asset' => $row];
            self::apply($built, $op, $names, "assets/{$name}");
        }
        // Signposts may lead to any of the pack's streets, whichever comes first: allow() sees them all.
        $probe = (object) ['streets' => array_values(array_filter($zone->streets, static fn (mixed $r): bool => $r instanceof \stdClass))];
        foreach ($zone->streets as $i => $row) {
            $key = $row instanceof \stdClass ? ($row->key ?? null) : null;
            $op = (object) ['op' => 'street.add', 'street' => $key, 'draftStreet' => $row];
            self::apply($built, $op, $names, "streets/{$i}", $probe);
        }
        // The map's region map (hub.map), as the map maker's own op.
        $region = ($zone->hub ?? null) instanceof \stdClass ? ($zone->hub->map ?? null) : null;
        if ($region instanceof \stdClass) {
            self::apply($built, (object) ['op' => 'hubmap.set', 'map' => $region], $names, 'hub/map');
        }

        // The clothes it lends, each as the map maker's own op.
        foreach (is_array($zone->wardrobe ?? null) ? $zone->wardrobe : [] as $i => $o) {
            $outfit = $o instanceof \stdClass ? (object) ['name' => $o->name ?? null, 'svg' => $o->svg ?? null] : null;
            self::apply($built, (object) ['op' => 'wardrobe.set', 'id' => $o->id ?? null, 'outfit' => $outfit], $names, "wardrobe/{$i}");
        }

        // Its own items, badges, stations, recipes, quests and shops, and its journal's name (MapReal), the same way.
        foreach (MapReal::KINDS as $kind => $key) {
            foreach (is_array($zone->{$key} ?? null) ? $zone->{$key} : [] as $i => $v) {
                self::apply($built, (object) ['op' => "{$kind}.set", $kind => $v], $names, "{$key}/{$i}");
            }
        }
        if (($zone->proposal ?? null) !== null) {
            self::apply($built, (object) ['op' => 'zone.set', 'set' => (object) ['proposal' => $zone->proposal]], $names, 'proposal');
        }
        if (($zone->journal ?? null) !== null) {
            self::apply($built, (object) ['op' => 'journal.set', 'journal' => $zone->journal], $names, 'journal');
        }

        // The art through intake, all of it before anything is kept.
        $root = StaticRoot::fromSite($this->minn)->dir;
        $author = PlayerMaps::nameOf($this->minn, $owner);
        $done = [];
        $bytes = 0;
        foreach ($ahead + $again as $name => $p) {
            $bytes += $p['bytes'];
            $built->assets->{$name} = json_decode((string) json_encode($p['asset']));
        }
        foreach ($art as $i => $item) {
            $in = json_decode((string) json_encode($item), true);
            $d = PlayerMaps::intakeArt(is_array($in) ? $in : [], $owner, $author, $root);
            if ($d === null || !$d['ok']) {
                $report = $d['report'] ?? [];
                throw new RestError('builder_asset_refused', ($item->name ?? 'art') . ': ' . PlayerMaps::firstRefusal($report), 422, ['art' => $i, 'report' => $report]);
            }
            $bytes += strlen((string) $d['file2']) + strlen((string) ($d['file3'] ?? ''));
            $done[] = $d;
            $built->assets->{(string) $d['report']['name']} = json_decode((string) json_encode($d['asset']));
        }
        if ($bytes > $limits['artMB'] * 1048576) {
            throw PlayerMaps::quotaRefusal(['pieces' => count($names), 'bytes' => $bytes]);
        }
        // Every gz_ sprite a street draws is one of the pack's art (allow() held them to the names; this to the files).
        foreach ($built->streets as $row) {
            foreach (is_array($row->street->layers ?? null) ? $row->street->layers : [] as $layer) {
                foreach (is_array($layer->decos ?? null) ? $layer->decos : [] as $d) {
                    $sprite = $d->sprite ?? null;
                    if (is_string($sprite) && str_starts_with($sprite, 'gz_') && !property_exists($built->assets, $sprite)) {
                        throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['new_art'], 403, ['op' => 'sprite ' . $sprite, 'reason' => 'new_art']);
                    }
                }
            }
            foreach (is_array($row->street->creatures ?? null) ? $row->street->creatures : [] as $c) {
                foreach (BuilderOps::creatureSprites($c) as $sprite) {
                    if (is_string($sprite) && str_starts_with($sprite, 'gz_') && !property_exists($built->assets, $sprite)) {
                        throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['new_art'], 403, ['op' => 'sprite ' . $sprite, 'reason' => 'new_art']);
                    }
                }
            }
            foreach ([...(is_array($row->street->gadgets ?? null) ? $row->street->gadgets : []), ...(is_array($row->street->emitters ?? null) ? $row->street->emitters : [])] as $g) {
                $sprite = $g->sprite ?? null;
                if (is_string($sprite) && str_starts_with($sprite, 'gz_') && !property_exists($built->assets, $sprite)) {
                    throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['new_art'], 403, ['op' => 'sprite ' . $sprite, 'reason' => 'new_art']);
                }
            }
        }
        foreach (MapReal::sprites($built) as $sprite) {
            if (is_string($sprite) && str_starts_with($sprite, 'gz_') && !property_exists($built->assets, $sprite)) {
                throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED['new_art'], 403, ['op' => 'sprite ' . $sprite, 'reason' => 'new_art']);
            }
        }

        $share = ($body->share ?? false) === true;
        $made = $db->transaction(function () use ($store, $assets, $owner, $title, $hub, $built, $done, $ahead, $who, $share, $into, $notes): array {
            if ($into !== null) {
                return self::version($this->minn->db, $into, $notes, $owner, $built, $done, $ahead, $who);
            }
            for ($try = 0; ; $try++) {
                $id = 'm' . $owner . '-' . bin2hex(random_bytes(3));
                try {
                    $store->create($id, $title, $hub, $who->author, $who->admin, null, $owner, $built->streets, $built->assets, null, is_array($built->wardrobe ?? null) ? $built->wardrobe : [], MapReal::of($built) + (isset($built->proposal) ? ['proposal' => $built->proposal] : []));
                    break;
                } catch (RestError $e) {
                    if ($e->errorCode !== 'builder_exists' || $try >= 3) {
                        throw $e;
                    }
                }
            }
            $kept = [];
            $assets->attach($owner, array_map('strval', array_keys($ahead)), $id);
            foreach ($ahead as $name => $p) {
                $kept[] = ['name' => (string) $name, 'sha256' => (string) ($p['asset']['sha256'] ?? ''), 'kept' => $p['bytes']];
            }
            foreach ($done as $d) {
                [$asset] = $assets->keepPlayer($id, $owner, $d, $who->author);
                $kept[] = ['name' => (string) $d['report']['name'], 'sha256' => (string) $asset['sha256'], 'kept' => (int) ($d['report']['kept']['bytes'] ?? 0)];
            }
            $at = $share ? $store->share($id, true) : null;
            return ['id' => $id, 'art' => $kept, 'shared' => $at !== null];
        });
        $what = $into === null ? 'imported map ' . $title : 'kept v' . $made['versions'][0]['name'] . ' of map ' . $title;
        AdminConsole::recordAction($db, $who->admin, $owner, 'builder', ['draft' => $made['id'], 'title' => $title, 'text' => $what . ' for player ' . $owner . ' (' . count($names) . ' pieces of art' . ($made['shared'] ? ', shared' : '') . ')'] + ($who->isKey() ? ['key' => $who->keyId] : []), 'stored');
        return Response::json([
            'id' => $made['id'],
            'rev' => $made['rev'] ?? 1,
            'title' => $title,
            'owner' => ['id' => $owner, 'name' => $author],
            'shared' => $made['shared'],
            'art' => $made['art'],
        ] + array_intersect_key($made, ['version' => 1, 'versions' => 1, 'made' => 1]), 201)->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The pack as a map's next version, inside the import's transaction: v1 kept first when the map had
     * none, the art attached, the draft replaced (a new rev), the version kept.
     *
     * @param array{note: string, firstNote: string, as: string} $notes
     * @param list<array<string, mixed>> $done @param array<string, array{asset: array<string, mixed>, bytes: int}> $ahead
     * @return array<string, mixed>
     */
    private static function version(Db $db, string $id, array $notes, int $owner, \stdClass $built, array $done, array $ahead, BuilderActor $who): array
    {
        $store = new BuilderStore($db);
        $assets = new BuilderAssets($db);
        $versions = new MapVersions($db);
        $row = $store->find($id, true);
        if ($row === null || $row['owner'] !== $owner || $row['state'] === 'archived') {
            throw new RestError('maps_not_found', 'That player has no map with that id.', 404);
        }
        $made = [];
        if (!$versions->any($id) && ($row['zone']->streets ?? []) !== []) {
            $made[] = $versions->keep($id, $notes['firstNote'], $who->author);
        }
        $kept = [];
        $assets->attach($owner, array_map('strval', array_keys($ahead)), $id);
        foreach ($ahead as $name => $p) {
            $kept[] = ['name' => (string) $name, 'sha256' => (string) ($p['asset']['sha256'] ?? ''), 'kept' => $p['bytes']];
        }
        foreach ($done as $d) {
            [$asset] = $assets->keepPlayer($id, $owner, $d, $who->author);
            $kept[] = ['name' => (string) $d['report']['name'], 'sha256' => (string) $asset['sha256'], 'kept' => (int) ($d['report']['kept']['bytes'] ?? 0)];
        }
        $rev = $store->write($id, $row['rev'], static function (\stdClass $_) use ($built, $id): array {
            $zone = clone $built;
            $zone->id = $id;
            return [$zone, 'imported as a version', 1];
        }, $who->author, $who->admin, $notes['note'])['rev'];
        $made[] = $versions->keep($id, $notes['note'], $who->author, null, null, $notes['as']);
        $list = $versions->of($id);
        return ['id' => $id, 'rev' => $rev, 'art' => $kept, 'shared' => $row['shared'], 'made' => $made, 'version' => MapVersions::main($list), 'versions' => $list];
    }

    /** Who may import: an administrator's session, or a key with drafts:write and assets:write; the map maker on; the body under MAX_ART_BODY. */
    private function gate(Request $request): BuilderActor
    {
        $who = (new BuilderAuth($this->minn))->gate($request, 'drafts:write', 'write');
        if (!$who->can('assets:write')) {
            throw new RestError('builder_key_scope', 'This key lacks the assets:write scope.', 403, ['scope' => 'assets:write']);
        }
        if (!PlayerMaps::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        if (strlen($request->body) > PlayerMaps::MAX_ART_BODY) {
            throw PlayerMaps::bodyRefusal();
        }
        return $who;
    }

    /** The owner a request names: a player with a character, or 404 maps_import_owner. */
    private function owner(mixed $raw): int
    {
        $owner = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int) $raw : 0);
        $db = $this->minn->db;
        if ($owner <= 0 || $db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$owner]) === null) {
            throw new RestError('maps_import_owner', 'The owner must be a player with a character.', 404);
        }
        return $owner;
    }

    /** One op of the pack through the allowlist and BuilderOps, or the refusal naming where it was. @param array<string, bool> $own */
    private static function apply(\stdClass $zone, \stdClass $op, array $own, string $where, ?\stdClass $probe = null): void
    {
        $why = PlayerMaps::allow($probe ?? $zone, $op, $own);
        if ($why !== null) {
            throw new RestError('maps_op_not_allowed', PlayerMaps::OP_REFUSED[$why], 403, ['op' => $where, 'reason' => $why]);
        }
        try {
            BuilderOps::apply($zone, $op);
        } catch (BuilderOpError $e) {
            throw new RestError('builder_invalid', $where . ': ' . $e->getMessage(), 422, ['op' => $where, 'reason' => $e->errorCode]);
        }
    }

    private static function bad(string $field, string $message): RestError
    {
        return new RestError('maps_import_bad', $message, 400, ['field' => $field]);
    }
}
