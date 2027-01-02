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
use Minn\Json;
use Minn\RestError;

/**
 * groddle/v1/snaps: a multiplayer character's Snaps (register G332). In
 * Glitch a player with the Snapshottery card pressed Enter in Camera Mode
 * and the client posted the picture to the web API's snaps.upload with a
 * caption, the street and the spot (glitch-client debug/API.as 348-381,
 * GlitchrSnapshotView.as 281-310); the Camera item's take_picture then
 * showed a random Snap by another player and offered to go there (GSJS
 * items/camera.js 93-119, glitch-client SnapTravelView.as, APICall.as
 * 593-596 snaps.randomForCamera?exclude_tsid=<this street>).
 *
 * The same here: POST saves one of your Snaps, GET lists yours (the
 * original's snaps/manage), DELETE removes one, GET snaps/random gives the
 * Camera another player's public Snap on a public street other than yours
 * (none from a player you block or who blocks you). The caller is always
 * the signed-in user, never read from the request.
 *
 * Public or private (G1240, Austin 2026-11-24): every Snap starts private,
 * its owner's alone; POST snaps/<id>/public makes one public or private
 * again. A public Snap shows on its owner's profile (PlayerPages: the Snaps
 * section and tab, and a page of its own at /players/<slug>/snaps/<id>/,
 * the link the game copies, as Glitch's saved dialog gave the photo's page
 * and a short URL: GlitchrSavedDialog.as 160-225) and may come up on
 * another player's Camera. Private means private: the Camera never shows it.
 *
 * The Snaps page (idea I471, Austin 2026-12-24): a Snap its owner made public under the words that name
 * the page also shows at /snaps/ (SnapsPage), to signed-in players. `page_at` keeps when.
 *
 * The picture is untrusted: SnapImage reads its type from the bytes, walks
 * its structure, keeps it within size limits and has GD write a new JPEG
 * (and a SMALL_W copy for the cards); only those are kept, as files under
 * wp-content/uploads/groddle-snaps/ with random names. The row keeps the
 * file's name, never a path the client sent. The name never leaves the
 * site: every picture is served by PlayerPages through
 * /players/<owner id>/snaps/<id>/picture (small, download), which checks
 * who may see it (viewable). Snaps saved before G1240 were linked by their
 * file's address, so sealOld gives each of those files a new random name
 * once: an old address that was ever seen stops loading. The folder has an
 * empty index.html so the web server lists nothing.
 *
 * Who may snap is the source's: the Snapshottery card (players/player.js
 * 2148-2173 getCameraAbilities), which needs level 5
 * (inc_data_imagination.js 6990-7010), both read from the character's save.
 * Ours: one Snap every SNAP_GAP seconds, DAY_MAX a day, KEEP_MAX kept.
 *
 * Hidden by moderators (ours, Austin 2026-12-02, before the Snap Frame ships): an administrator can
 * hide a Snap from the console (SnapModeration, the `hidden` column). A hidden Snap shows nowhere
 * but to its owner, who sees it marked hidden: never on a profile, its page, another player's
 * Camera or a Snap Frame (the frame stays empty; its owner is told why). Players report one with
 * SnapModeration's report route.
 *
 * Crop and the Darkroom (idea I342, Austin 2026-12-11; the game's js/snap-darkroom.js, ours): a Snap
 * saved from now on carries its recipe (`edit` on save: the crop as shares of the picture as taken, the
 * filter and its strength) and, when the kept picture differs from the picture as taken, that picture
 * too (`original`, kept as a file of its own, KEEP_ORIGINALS). POST snaps/<id>/edit (the Darkroom)
 * changes one of your Snaps: a new caption (the word filter), and/or a new picture with its recipe.
 * The first picture change of a Snap that kept no separate original keeps its untouched picture as the
 * original. A Snap from before (no recipe) has no original: its picture is simply replaced (the game
 * crops it smaller or filters it on top). A recipe's filter must come from a filter pack the character
 * owns (FILTER_PACKS), and the Darkroom needs DARKROOM_UPGRADE. A Snap moderators hid can't be edited
 * at all (403), so it is never edited back into view; an edit never changes `public` or `hidden`.
 * An edited Snap's picture addresses carry a version (?v=, url()), so the game draws the new picture.
 * The picture as taken is served only to its owner (PlayerPages 'original').
 */
final readonly class Snaps
{
    public const TABLE = 'groddle_snaps';

    /** The folder under wp-content/uploads the pictures live in. */
    public const FOLDER = 'groddle-snaps';

    /** The upgrade a Snap needs (getCameraAbilities: "Get the Snapshottery upgrade first."). */
    public const UPGRADE = 'snapshotting';

    /** The Snapshottery card's own condition (inc_data_imagination.js 6998-7004). */
    public const LEVEL = 5;

    /** The caption's cap in characters (GlitchrSnapshotView.as 153 input_submit.maxChars). */
    public const CAPTION_MAX = 500;

    /** #1496: shown in place of a Snap's street and region when its owner chose "Hide location". */
    public const HIDDEN_LOCATION = 'Somewhere in Ur';

    /** Ours: Snaps kept per character; a full album refuses the next until one is deleted. */
    public const KEEP_MAX = 120;

    /** Ours: Snaps saved in any 24 hours. */
    public const DAY_MAX = 40;

    /** Ours: seconds between two Snaps. */
    public const SNAP_GAP = 10;

    /**
     * I342, a call for Austin (default: kept, and not counted): whether a Snap keeps the picture as taken
     * beside its edited one (one more file for a cropped or filtered Snap), so the Darkroom filters and
     * crops it afresh. Originals are not Snaps: they never count against KEEP_MAX, DAY_MAX or anything else.
     */
    public const KEEP_ORIGINALS = true;

    /** I342, a call for Austin (default: no new upgrade): the upgrade the Darkroom needs (the game's DARKROOM_UPGRADE). */
    public const DARKROOM_UPGRADE = self::UPGRADE;

    /** I342: seconds between two Darkroom changes of one Snap. */
    public const EDIT_GAP = 2;

    /**
     * I342: each filter and the filter pack card that gives it (the game's js/snap-filters.js
     * FILTER_PACKS, main.js 6872-6893), so a recipe names only a filter its character owns.
     */
    public const FILTER_PACKS = [
        'boost_filter' => 'snapshottery_basic_filter_pack',
        'bw_fitler' => 'snapshottery_basic_filter_pack',
        'historic_filter' => 'snapshottery_basic_filter_pack',
        'memphis_filter' => 'snapshottery_basic_filter_pack',
        'piggy_filter' => 'snapshottery_filter_pack_1',
        'beryl_filter' => 'snapshottery_filter_pack_1',
        'fire_fly_filter' => 'snapshottery_filter_pack_1',
        'holga_filter' => 'snapshottery_filter_pack_2',
        'vintage_filter' => 'snapshottery_filter_pack_2',
        'ancient_filter' => 'snapshottery_filter_pack_2',
        'dither_filter' => 'snapshottery_filter_pack_3',
        'shift_filter' => 'snapshottery_filter_pack_3',
        'outline_filter' => 'snapshottery_filter_pack_3',
    ];

    /** A street a Snap can lead to: an ordinary street's tsid (assets/streets/index.json), never a private place (an "_" in it). */
    private const STREET = '/^[GL][A-Z0-9]{8,20}$/';

    /**
     * Private/retired streets that Snaps may never store or offer to Snap Travel:
     * The Testers' Lab and its two arcade cottages (I441), Host an Event rooms, and the #1501 Old Groddle Vault (15 Hub 28 streets + Old Main Street).
     */
    private const BLOCKED_STREETS = [
        'GIFTESTERSLAB01',
        'GLI10NU4CT71617',
        'GLI11DPLDT71MD4',
        'GIEVENTHALL0001',
        'GIEVENTSTAFF001',
        'GLI12K8HL87171B',
        'GLI14JA80B71JPF',
        'GLI11SO07871QPM',
        'GLI2V8CKHRD1JKQ',
        'GLI14321RA71QC7',
        'GLI1018LOKA18M6',
        'GLI11VQR8871IPQ',
        'GLI12LNGM871KU0',
        'GLI11B92BD71UJA',
        'GLI14LBT3B71VLS',
        'GLI145VJTA71TU6',
        'GLI104NPBDC1DC2',
        'GLI144CHSA71ALA',
        'GLI14KAI2B71CB8',
        'GLI11TJJ7871GF3',
        'GM4103L52ID23',
    ];

    /**
     * A kept file's name: random hex, .jpg (nothing else is ever written or
     * deleted). 32 hex digits since G1240 (never sent to a client); 24 for a
     * file saved before, whose address the game was given (sealOld renames it).
     */
    private const FILE = '/^[0-9a-f]{24}(?:[0-9a-f]{8})?\.jpg$/';

    /** A file saved before G1240, whose address went to the game. */
    private const OLD_FILE = '/^[0-9a-f]{24}\.jpg$/';

    /** A kept file's small copy (G1240). */
    private const SMALL = '/^[0-9a-f]{24}(?:[0-9a-f]{8})?-s\.jpg$/';

    /** The option set once sealOld finds no old file left. */
    public const SEALED_OPTION = 'groddle_snaps_sealed';

    /** Old files sealOld renames in one request. */
    private const SEAL_BATCH = 100;

    public function __construct(private Seams $minn)
    {
    }

    /** Your Snaps, newest first. */
    #[Route(Method::Get, '/groddle/v1/snaps', policy: new Policy(Access::SignedIn))]
    public function mine(Request $request): Response
    {
        $me = $this->character()['id'];
        self::sealOld($this->minn->db, $this->minn->site);
        return Response::json($this->album($me));
    }

    /**
     * Saves a Snap: {image, caption, street, x, y, whole?, meteor?, place?} (whole: a whole-home Snap, G1284;
     * meteor: a shooting star was in the sky as it was taken, the game's js/meteor-shower.js, ours:
     * its page shows a "Shooting star" tag; place: 'birthday' (taken in the birthday party's room,
     * lane bdayfun: named from the event it is running), 'tester_lab' ("The Testers' Lab"), or
     * 'host_event' / 'GIEVENTHALL0001' / 'GIEVENTSTAFF001' (Host an Event venues), never from the game's words).
     */
    #[Route(Method::Post, '/groddle/v1/snaps', policy: new Policy(Access::SignedIn))]
    public function save(Request $request): Response
    {
        $character = $this->character();
        $me = $character['id'];
        $body = $request->json();
        $caption = self::caption($body['caption'] ?? '');
        $street = self::street($body['street'] ?? '');
        $x = self::coordinate($body['x'] ?? 0);
        $y = self::coordinate($body['y'] ?? 0);
        $meteor = self::meteor($body['meteor'] ?? false);
        $hideLocation = self::hideLocationFlag($body) ?? false;
        $place = $street === '' ? self::place($this->minn, $body['place'] ?? null) : '';
        $owned = $this->mayStart($me);
        $this->withinLimits($me);
        // G1284: a whole-home Snap (every floor stacked) is taller; only a literal true asks for its limits.
        $image = SnapImage::accept($body['image'] ?? null, ($body['whole'] ?? false) === true);
        $whole = ($body['whole'] ?? false) === true;
        // I342: its recipe ('{}' when nothing was changed: still a Snap the Darkroom redoes from its picture),
        // and the picture as taken when the kept one is cropped or filtered.
        $recipe = array_key_exists('edit', $body) ? self::recipe($body['edit'], $owned) : null;
        $original = null;
        if (self::KEEP_ORIGINALS && $recipe !== null && ($recipe['c'] !== null || $recipe['f'] !== '') && isset($body['original'])) {
            $original = SnapImage::accept($body['original'], $whole);
        }

        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RestError('groddle_snap_unavailable', 'Snaps cannot be saved on this site right now.', 503);
        }
        if (!is_file("{$dir}/index.html")) {
            @file_put_contents("{$dir}/index.html", '');
        }
        $file = self::newName();
        if (!self::write($dir, $file, $image['bytes'])) {
            throw new RestError('groddle_snap_unavailable', 'Snaps cannot be saved on this site right now.', 503);
        }
        // The cards' copy; without it the cards show the picture itself.
        if (is_string($image['small'] ?? null) && $image['small'] !== '') {
            self::write($dir, self::smallName($file), $image['small']);
        }
        $originalFile = '';
        if ($original !== null) {
            $originalFile = self::newName();
            if (!self::write($dir, $originalFile, $original['bytes'])) {
                $originalFile = '';
            }
        }

        $db = $this->minn->db;
        // Private: `public` is left to its default, 0 (Austin 2026-11-24).
        $db->execute(
            'INSERT INTO ' . $db->table(self::TABLE) . ' (user_id, file, street, x, y, caption, width, height, bytes, created_at, meteor, place, original, recipe, hide_location) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$me, $file, $street, $x, $y, $caption, $image['width'], $image['height'], strlen($image['bytes']), gmdate('Y-m-d H:i:s'), $meteor ? 1 : 0, $place, $originalFile, $recipe === null ? '' : self::recipeJson($recipe), $hideLocation ? 1 : 0]
        );
        $id = $db->insertId();
        return Response::json($this->withSnap($me, $id), 201);
    }

    /**
     * Makes one of your Snaps public ({"public": true}: on your profile, a
     * page of its own, other players' Cameras) or private again (false: off
     * all of them at once; its pictures answer only you).
     *
     * I471: {"public": true, "page": true} also puts it on the website's Snaps page (SnapsPage). The game
     * sends `page` only from a button whose words say so, and that press is what `page_at` keeps: a Snap
     * made public before, or by an older game, has none and stays off the page. Private takes it off.
     */
    #[Route(Method::Post, '/groddle/v1/snaps/{id:\d+}/public', policy: new Policy(Access::SignedIn))]
    public function share(Request $request, string $id): Response
    {
        $me = $this->character()['id'];
        $on = $request->json()['public'] ?? null;
        if (!is_bool($on)) {
            throw new RestError('groddle_snap_public', 'Say whether the snap is public (true or false).', 400);
        }
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        if ($db->value("SELECT 1 FROM {$table} WHERE id = ? AND user_id = ?", [(int) $id, $me]) === null) {
            throw new RestError('groddle_snap_missing', 'That is not one of your snaps.', 404);
        }
        $set = 'public = ?';
        $values = [$on ? 1 : 0];
        if (self::keepsPage($db)) {
            if (!$on) {
                $set .= ', page_at = NULL';
            } elseif (($request->json()['page'] ?? null) === true) {
                // Asked again, it keeps the time it went on, so asking twice does not move it to the top.
                $set .= ', page_at = COALESCE(page_at, ?)';
                $values[] = gmdate('Y-m-d H:i:s');
            }
        }
        $db->execute("UPDATE {$table} SET {$set} WHERE id = ? AND user_id = ?", [...$values, (int) $id, $me]);
        return Response::json($this->withSnap($me, (int) $id));
    }

    /** The album with one Snap of it picked out as `snap` (null when it is gone). */
    private function withSnap(int $me, int $id): array
    {
        $album = $this->album($me);
        $snap = null;
        foreach ($album['snaps'] as $row) {
            if ($row['id'] === $id) {
                $snap = $row;
            }
        }
        return ['snap' => $snap] + $album;
    }

    /** Deletes one of your Snaps, its file too. */
    #[Route(Method::Delete, '/groddle/v1/snaps/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function remove(Request $request, string $id): Response
    {
        $me = $this->character()['id'];
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $row = $db->row("SELECT file, original FROM {$table} WHERE id = ? AND user_id = ?", [(int) $id, $me]);
        if (!is_array($row) || !is_string($row['file'] ?? null)) {
            throw new RestError('groddle_snap_missing', 'That is not one of your snaps.', 404);
        }
        $file = (string) $row['file'];
        $db->execute("DELETE FROM {$table} WHERE id = ? AND user_id = ?", [(int) $id, $me]);
        self::unlinkFile($file);
        self::unlinkFile(self::smallName($file));
        // I342: and the picture as taken.
        self::unlinkFile((string) ($row['original'] ?? ''));
        return Response::json(['deleted' => (int) $id] + $this->album($me));
    }

    /**
     * The Darkroom (I342): changes one of your Snaps. {caption?} a new caption (the word filter, as on
     * save); {image, edit, whole?} a new picture with its recipe (edit: { c: [x, y, w, h] shares or null,
     * f: a filter you own or '', a: 0..1 }). Never a Snap moderators hid (403: it stays hidden, and is never
     * edited back into view); `public` and `hidden` are never changed here. Answers the album with the Snap.
     */
    #[Route(Method::Post, '/groddle/v1/snaps/{id:\d+}/edit', policy: new Policy(Access::SignedIn))]
    public function edit(Request $request, string $id): Response
    {
        $me = $this->character()['id'];
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $row = self::find($db, $me, (int) $id);
        if ($row === null) {
            throw new RestError('groddle_snap_missing', 'That is not one of your snaps.', 404);
        }
        if (self::isHidden($row)) {
            throw new RestError('groddle_snap_hidden', "Moderators hid this snap, so it can't be edited.", 403);
        }
        $owned = $this->mayStart($me, self::DARKROOM_UPGRADE);
        $body = $request->json();
        $edited = is_string($row['edited_at'] ?? null) ? (int) strtotime($row['edited_at'] . ' UTC') : 0;
        if ($edited && time() - $edited < self::EDIT_GAP) {
            throw new RestError('groddle_snap_wait', 'That change was just saved. Try again in a moment.', 429);
        }
        $sets = [];
        $params = [];
        if (array_key_exists('caption', $body)) {
            $sets[] = 'caption = ?';
            $params[] = self::caption($body['caption']);
        }
        $hideLocation = self::hideLocationFlag($body);
        if ($hideLocation !== null) {
            $sets[] = 'hide_location = ?';
            $params[] = $hideLocation ? 1 : 0;
        }
        if (array_key_exists('image', $body)) {
            $recipe = self::recipe($body['edit'] ?? null, $owned);
            $image = SnapImage::accept($body['image'], ($body['whole'] ?? false) === true);
            $dir = self::dir();
            $file = self::newName();
            if (!is_dir($dir) || !self::write($dir, $file, $image['bytes'])) {
                throw new RestError('groddle_snap_unavailable', 'Snaps cannot be saved on this site right now.', 503);
            }
            if (is_string($image['small'] ?? null) && $image['small'] !== '') {
                self::write($dir, self::smallName($file), $image['small']);
            }
            $old = (string) $row['file'];
            $original = (string) ($row['original'] ?? '');
            // A Snap of the Darkroom's time (it has a recipe) whose picture was never changed: that picture is
            // the picture as taken, kept now as its original. An older Snap (no recipe) keeps none.
            $keepOld = self::KEEP_ORIGINALS && $original === '' && (string) ($row['recipe'] ?? '') !== '';
            if ($keepOld) {
                $original = $old;
            } else {
                self::unlinkFile($old);
            }
            self::unlinkFile(self::smallName($old));
            array_push($sets, 'file = ?', 'width = ?', 'height = ?', 'bytes = ?', 'original = ?');
            array_push($params, $file, $image['width'], $image['height'], strlen($image['bytes']), $original);
            if ((string) ($row['recipe'] ?? '') !== '') {
                $sets[] = 'recipe = ?';
                $params[] = self::recipeJson($recipe);
            }
        }
        if ($sets === []) {
            throw new RestError('groddle_snap_edit', 'Send a caption or a picture to change.', 400);
        }
        $sets[] = 'edited_at = ?';
        $params[] = gmdate('Y-m-d H:i:s');
        // `hidden = 0` again here: a Snap hidden between the read and this write is left as it is.
        $db->execute("UPDATE {$table} SET " . implode(', ', $sets) . ' WHERE id = ? AND user_id = ? AND hidden = 0', [...$params, (int) $id, $me]);
        return Response::json($this->withSnap($me, (int) $id));
    }

    /**
     * A recipe as kept (I342): { c: [x, y, w, h] shares of the picture as taken (4 places) or null for the
     * whole, f: a filter's tsid or '' (none), a: its strength 0..1 }. Its filter must come from a filter
     * pack in `owned` (the character's imagination upgrades); anything malformed is refused.
     *
     * @param list<string> $owned
     * @return array{c: ?list<float>, f: string, a: float}
     */
    public static function recipe(mixed $value, array $owned): array
    {
        if ($value === null) {
            return ['c' => null, 'f' => '', 'a' => 1.0];
        }
        if (!is_array($value)) {
            throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
        }
        $c = null;
        if (isset($value['c'])) {
            $box = $value['c'];
            if (!is_array($box) || count($box) !== 4 || !array_is_list($box)) {
                throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
            }
            $c = [];
            foreach ($box as $v) {
                if (!is_int($v) && !(is_float($v) && is_finite($v))) {
                    throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
                }
                $c[] = round(max(0.0, min(1.0, (float) $v)), 4);
            }
            if ($c[2] <= 0 || $c[3] <= 0 || $c[0] + $c[2] > 1.0001 || $c[1] + $c[3] > 1.0001) {
                throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
            }
            if ($c === [0.0, 0.0, 1.0, 1.0]) {
                $c = null;
            }
        }
        $f = $value['f'] ?? '';
        if (!is_string($f)) {
            throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
        }
        if ($f !== '') {
            $pack = self::FILTER_PACKS[$f] ?? null;
            if ($pack === null) {
                throw new RestError('groddle_snap_recipe', 'That is not a snap edit.', 400);
            }
            if (!in_array($pack, $owned, true)) {
                throw new RestError('groddle_snap_filter', 'That filter comes from a filter pack you have not got.', 403);
            }
        }
        $a = $value['a'] ?? 1;
        $a = (is_int($a) || (is_float($a) && is_finite($a))) ? round(max(0.0, min(1.0, (float) $a)), 2) : 1.0;
        return ['c' => $c, 'f' => $f, 'a' => $f === '' ? 1.0 : $a];
    }

    /** A recipe as its column keeps it (JSON, short). */
    private static function recipeJson(array $recipe): string
    {
        return (string) json_encode(['c' => $recipe['c'], 'f' => $recipe['f'], 'a' => $recipe['a']], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
    }

    /**
     * #2362: Streets excluded from Camera random travel (living players cannot teleport into Naraka, Hub 40,
     * plus private/vault BLOCKED_STREETS). Returns both G- and L-prefixed TSIDs so SQL NOT IN catches either.
     *
     * @param array<string,array<string,mixed>> $streetIndex
     * @return list<string>
     */
    public static function randomExcludedStreets(array $streetIndex = []): array
    {
        $out = [];
        $add = static function (string $tsid) use (&$out): void {
            if ($tsid === '') {
                return;
            }
            $out[$tsid] = true;
            if ($tsid[0] === 'G') {
                $out['L' . substr($tsid, 1)] = true;
            } elseif ($tsid[0] === 'L') {
                $out['G' . substr($tsid, 1)] = true;
            }
        };
        foreach (self::BLOCKED_STREETS as $tsid) {
            $add($tsid);
        }
        // Fallback Naraka Hub 40 list if streetIndex is unavailable, augmented by any Hub 40 street in the index.
        foreach ([
            'GA5PPFP86NF2FOS', 'GA5PV4T79OE2AOA', 'GA5REO5I9OE2KLS', 'GA524M0OMOE2OGT',
            'GA5Q57C99OE2GNU', 'GA5S44RM9OE2416', 'GA5RPAFK9OE28GN', 'GA5FPUNAI7P2NVF',
        ] as $tsid) {
            $add($tsid);
        }
        foreach ($streetIndex as $tsid => $row) {
            if ((string) ($row['hubId'] ?? '') === '40') {
                $add((string) $tsid);
            }
        }
        return array_keys($out);
    }

    /**
     * The Camera's random Snap (snaps.randomForCamera): another character's
     * public one (private means private, G1240), on a street that is not
     * `exclude`, from nobody you block or who blocks you; {snap: null} when
     * there is none.
     */
    #[Route(Method::Get, '/groddle/v1/snaps/random', policy: new Policy(Access::SignedIn))]
    public function random(Request $request): Response
    {
        $me = $this->character()['id'];
        self::sealOld($this->minn->db, $this->minn->site);
        $exclude = (string) $request->query('exclude', '');
        $exclude = preg_match(self::STREET, $exclude) === 1 ? $exclude : '';
        $db = $this->minn->db;
        $snaps = $db->table(self::TABLE);
        $players = $db->table(Characters::TABLE);
        $ignores = $db->table(Buddies::IGNORES);
        $skip = self::randomExcludedStreets((new LedgerBoard($this->minn))->streetIndex());
        $where = "s.public = 1 AND s.hidden = 0 AND s.hide_location = 0 AND s.user_id <> ? AND s.street <> '' AND s.street <> ?"
            . " AND NOT EXISTS (SELECT 1 FROM {$ignores} i WHERE (i.user_id = ? AND i.ignored_id = s.user_id) OR (i.user_id = s.user_id AND i.ignored_id = ?))"
            // Never a suspended player's Snap (a ban on any character of the login).
            . ' AND NOT ' . AdminConsole::bannedSql($db, 's.user_id');
        $params = [$me, $exclude, $me, $me];
        if ($skip !== []) {
            $where .= ' AND s.street NOT IN (' . implode(',', array_fill(0, count($skip), '?')) . ')';
            array_push($params, ...$skip);
        }
        $count = (int) $db->value("SELECT COUNT(*) FROM {$snaps} s JOIN {$players} p ON p.user_id = s.user_id WHERE {$where}", $params);
        if ($count < 1) {
            return Response::json(['snap' => null]);
        }
        $offset = random_int(0, $count - 1);
        $row = $db->row(
            "SELECT s.id, s.user_id, s.file, s.street, s.x, s.y, s.caption, s.width, s.height, s.created_at, s.public, s.meteor, s.place, s.edited_at, s.hide_location, p.name FROM {$snaps} s JOIN {$players} p ON p.user_id = s.user_id WHERE {$where} ORDER BY s.id LIMIT 1 OFFSET {$offset}",
            $params
        );
        if (!is_array($row)) {
            return Response::json(['snap' => null]);
        }
        $snap = self::shape($row, Profiles::slugs($db)[(int) $row['user_id']] ?? null);
        $snap['owner'] = ['id' => (int) $row['user_id'], 'name' => (string) $row['name']];
        return Response::json(['snap' => $snap]);
    }

    /**
     * The game's Snaps window, Buddies (idea I961): the Snaps your buddies put on the website's Snaps page,
     * newest first, by the page's own rules (SnapsPage::forGame). ?before= is the last answer's `next`.
     */
    #[Route(Method::Get, '/groddle/v1/snaps/buddies', policy: new Policy(Access::SignedIn))]
    public function buddies(Request $request): Response
    {
        $me = $this->character()['id'];
        self::sealOld($this->minn->db, $this->minn->site);
        return Response::json(SnapsPage::forGame($this->minn->db, $me, $request->query('before')));
    }

    /** All your Snaps in one zip (I964): how often a player gets the list, so one that broke off can be tried again. */
    public const ZIP_LIMIT = 3;

    public const ZIP_WINDOW = 86400;

    /**
     * Every one of the caller's Snaps, private ones too, for the one zip their Snaps tab makes (I964,
     * players/snaps-all.js): each one's picture and the name it gets there. The zip is made in the browser from the
     * pictures' own route (PlayerPages::snapPicture, which answers its owner), so nothing large is built here.
     */
    #[Route(Method::Post, '/groddle/v1/snaps/all', policy: new Policy(Access::SignedIn))]
    public function all(Request $request): Response
    {
        $me = $this->character()['id'];
        $db = $this->minn->db;
        self::sealOld($db, $this->minn->site);
        $rows = $db->rows('SELECT id, user_id, file, street, place, created_at, edited_at, hide_location FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? ORDER BY id ASC LIMIT ' . self::KEEP_MAX, [$me]);
        if ($rows !== [] && (new Throttle($db, 'groddle-afternoon.snaps-zip', self::ZIP_LIMIT, self::ZIP_WINDOW))->hit('u' . $me) > self::ZIP_LIMIT) {
            throw new RestError('groddle_snaps_zip_limit', 'You have downloaded all your snaps a few times today. Try again tomorrow, or download them one at a time.', 429);
        }
        $names = self::zipNames($rows, (new LedgerBoard($this->minn))->streetIndex());
        return Response::json(['files' => array_map(static fn (array $row, string $name): array => ['name' => $name, 'url' => self::url($me, (int) $row['id'], 'picture', self::version($row))], $rows, $names)])->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The files' names in that zip: the date, then the street ("2026-11-24 Hechey Track.jpg"), each once.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $index
     * @return list<string>
     */
    public static function zipNames(array $rows, array $index): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $where = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 \'(),-]+/', ' ', self::where($row, $index)['street'])));
            $name = substr((string) $row['created_at'], 0, 10) . ' ' . ($where === '' ? 'Snap' : $where);
            $n = $seen[$name] = ($seen[$name] ?? 0) + 1;
            $out[] = $name . ($n > 1 ? " ({$n})" : '') . '.jpg';
        }
        return $out;
    }

    /**
     * Another player's shared Snap as the game reads it (I961): its pictures, caption and place, with no spot
     * on the street and no time.
     *
     * @param array<string, mixed> $row
     */
    public static function shared(array $row): array
    {
        $snap = self::shape($row + ['x' => 0, 'y' => 0]);
        return array_intersect_key($snap, array_flip(['id', 'url', 'small', 'street', 'place', 'hideLocation', 'caption', 'width', 'height']));
    }

    /**
     * A Snap Frame's picture (#897, Austin's call; the game's js/snap-frame.js, ours: Glitch's frame
     * only ever showed a test photo, items/furniture_snap_frame.js getExtraConfig 382-407). `owner` is
     * the house's owner (0: the caller's own house), `id` the Snap its frame keeps. Public Snaps only:
     * {snap: {id, url, small, caption}} while the Snap is the owner's and public and the caller may see
     * it (framable), else {snap: null}, so a Snap made private or deleted after it was framed shows an
     * empty frame, to its owner too. A Snap hidden by moderators is null too, and its owner gets
     * {snap: null, hidden: true} (the frame says why).
     */
    #[Route(Method::Get, '/groddle/v1/snaps/framed/{owner:\d+}/{id:\d+}', policy: new Policy(Access::SignedIn))]
    public function framed(Request $request, string $owner, string $id): Response
    {
        $me = $this->character()['id'];
        $who = (int) $owner > 0 ? (int) $owner : $me;
        $db = $this->minn->db;
        $row = self::find($db, $who, (int) $id);
        if ($row !== null && $me === (int) $row['user_id'] && self::isHidden($row)) {
            // Hidden by moderators: an empty frame for everyone; its owner is told why.
            return Response::json(['snap' => null, 'hidden' => true]);
        }
        if ($row === null || !self::framable($db, $me, $row)) {
            return Response::json(['snap' => null]);
        }
        $snap = self::shape($row, Profiles::slugs($db)[$who] ?? null);
        return Response::json(['snap' => ['id' => $snap['id'], 'url' => $snap['url'], 'small' => $snap['small'], 'caption' => $snap['caption']]]);
    }

    /**
     * Whether a Snap may show in a Snap Frame for `reader` (#897): it is public, and the reader is its
     * owner or may see it as any public Snap (viewable: a listed owner, no block either way). A
     * private Snap is never framed, for its owner either.
     *
     * @param array<string, mixed> $row
     */
    public static function framable(\Minn\Db $db, int $reader, array $row): bool
    {
        if ((int) ($row['public'] ?? 0) !== 1 || self::isHidden($row)) {
            return false;
        }
        return ($reader > 0 && $reader === (int) $row['user_id']) || self::viewable($db, $reader, $row);
    }

    /** Your album: the Snaps, newest first, the limits, and your profile's address (null without one). */
    private function album(int $me): array
    {
        $db = $this->minn->db;
        $page = self::keepsPage($db) ? ', page_at' : '';
        $rows = $db->rows("SELECT id, user_id, file, street, x, y, caption, width, height, created_at, public, meteor, place, hidden, original, recipe, edited_at, hide_location{$page} FROM " . $db->table(self::TABLE) . ' WHERE user_id = ? ORDER BY id DESC', [$me]);
        $slug = Profiles::slugs($db)[$me] ?? null;
        return [
            // I342: the owner's album also says where the Darkroom starts (darkroom()).
            'snaps' => array_map(static fn (array $row): array => self::shape($row, $slug) + self::darkroom($row), $rows),
            'max' => self::KEEP_MAX,
            'captionMax' => self::CAPTION_MAX,
            'profile' => $slug === null ? null : "/players/{$slug}/",
        ];
    }

    /**
     * One Snap as the game reads it: its pictures' addresses (never the
     * file's), whether it is public, and its page when it is (the link the
     * game copies). `slug` is the owner's profile path.
     */
    private static function shape(array $row, ?string $slug = null): array
    {
        $owner = (int) $row['user_id'];
        $id = (int) $row['id'];
        $public = (int) ($row['public'] ?? 0) === 1;
        $hideLocation = self::isLocationHidden($row);
        // I342: an edited Snap's pictures carry their version, so nothing keeps showing the old picture.
        $v = self::version($row);
        return [
            'id' => $id,
            'url' => self::url($owner, $id, 'picture', $v),
            'small' => is_file(self::dir() . '/' . self::smallName((string) $row['file'])) ? self::url($owner, $id, 'small', $v) : self::url($owner, $id, 'picture', $v),
            'download' => self::url($owner, $id, 'download'),
            // #1496: when hide_location is set, never expose street, coordinates, or private place name.
            'street' => $hideLocation ? '' : (string) $row['street'],
            'x' => $hideLocation ? 0 : (int) $row['x'],
            'y' => $hideLocation ? 0 : (int) $row['y'],
            'caption' => (string) $row['caption'],
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'at' => SaveShape::time((string) $row['created_at']),
            'public' => $public,
            'page' => $public && !self::isHidden($row) && $slug !== null ? self::page($slug, $id) : null,
            'meteor' => (int) ($row['meteor'] ?? 0) === 1,
            // A private place the site named (place()): "Flask's birthday party"; '' for a street or anywhere else.
            'place' => $hideLocation ? self::HIDDEN_LOCATION : (string) ($row['place'] ?? ''),
            'hideLocation' => $hideLocation,
            // Hidden by moderators (SnapModeration): only its owner reads this album.
            'hidden' => self::isHidden($row),
            // I471: whether it is on the website's Snaps page; left out while the site keeps no such mark.
            ...(array_key_exists('page_at', $row) ? ['snapsPage' => $public && $row['page_at'] !== null] : []),
        ];
    }

    /**
     * I471: whether the table has `page_at` yet. The engine adds it when it settles the tables, before a
     * route runs; until then sharing works as it did and nothing goes on the Snaps page.
     */
    public static function keepsPage(\Minn\Db $db): bool
    {
        try {
            $db->rows('SELECT page_at FROM ' . $db->table(self::TABLE) . ' LIMIT 0');
            return true;
        } catch (\mysqli_sql_exception) {
            return false;
        }
    }

    /**
     * Whether a Snap caught a shooting star (the game's word as it took it; ours): only a literal true.
     * Nothing rides on it but the tag on its page, so the game's word is taken as it is.
     */
    public static function meteor(mixed $v): bool
    {
        return $v === true;
    }

    /**
     * The place a Snap off the streets records: 'birthday' (lane bdayfun, named by the site from the
     * party the console is running, AdminBirthday::placeName), 'tester_lab' ("The Testers' Lab"), or
     * 'host_event' / 'GIEVENTHALL0001' ("Party Hall") / 'GIEVENTSTAFF001' ("Staff Room"),
     * so no player's words land here; anything else is ''. It never leads anywhere (street stays '').
     */
    public static function place(Seams $minn, mixed $v): string
    {
        if ($v === 'birthday') {
            return AdminBirthday::placeName($minn);
        }
        if ($v === 'tester_lab') {
            return "The Testers' Lab";
        }
        if ($v === 'host_event' || $v === 'GIEVENTHALL0001') {
            return 'Party Hall';
        }
        if ($v === 'GIEVENTSTAFF001') {
            return 'Staff Room';
        }
        return '';
    }

    /**
     * #1496: whether a Snap hides its location (shows "Somewhere in Ur" instead of its street/region).
     *
     * @param array<string, mixed> $row
     */
    public static function isLocationHidden(array $row): bool
    {
        return (int) ($row['hide_location'] ?? 0) === 1;
    }

    /**
     * #1496: reads an optional hideLocation / hide_location boolean from a request body.
     *
     * @param array<string, mixed> $body
     */
    public static function hideLocationFlag(array $body): ?bool
    {
        foreach (['hideLocation', 'hide_location'] as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            if (!is_bool($body[$key])) {
                throw new RestError('groddle_snap_hide_location', 'Say whether to hide the snap location (true or false).', 400);
            }
            return $body[$key];
        }
        return null;
    }

    /**
     * Where a Snap was, as its card, page and file name say it: its street and region from the game's
     * street index, else the private place the site named (a birthday party), with no region.
     * #1496: when hide_location is set, always returns "Somewhere in Ur" with no region.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $index
     * @return array{street: string, hub: string}
     */
    public static function where(array $row, array $index): array
    {
        if (self::isLocationHidden($row)) {
            return ['street' => self::HIDDEN_LOCATION, 'hub' => ''];
        }
        $at = BuddiesOnline::where((string) ($row['street'] ?? ''), $index);
        $place = trim((string) ($row['place'] ?? ''));
        return $at['street'] === '' && $place !== '' ? ['street' => $place, 'hub' => ''] : $at;
    }

    /**
     * Where a Snap's picture is served (PlayerPages::snapPicture): 'picture', 'small', 'download' or
     * 'original' (I342: its owner's only). `v`: the picture's version (version()), '' for none.
     */
    public static function url(int $owner, int $id, string $kind = 'picture', string $v = ''): string
    {
        return "/players/{$owner}/snaps/{$id}/{$kind}" . ($v === '' ? '' : "?v={$v}");
    }

    /**
     * I342: an edited Snap's picture version: 8 hex digits of a hash of its kept file's name (never the
     * name itself, which never leaves the site), '' for a Snap never edited (its addresses stay as they were).
     *
     * @param array<string, mixed> $row
     */
    public static function version(array $row): string
    {
        return ($row['edited_at'] ?? null) === null || (string) ($row['edited_at'] ?? '') === '' ? '' : substr(hash('sha256', 'v' . (string) $row['file']), 0, 8);
    }

    /**
     * I342: where the Darkroom starts on one of your Snaps (the owner's album only): `original` the picture
     * as taken (its own file, or the picture itself while a Snap of the Darkroom's time is unchanged), null
     * for an older Snap; `recipe` how the kept picture was made from it (null for an older Snap).
     *
     * @param array<string, mixed> $row
     * @return array{original: ?string, recipe: ?array}
     */
    public static function darkroom(array $row): array
    {
        $recipe = (string) ($row['recipe'] ?? '');
        if ($recipe === '') {
            return ['original' => null, 'recipe' => null];
        }
        $owner = (int) $row['user_id'];
        $id = (int) $row['id'];
        $kept = (string) ($row['original'] ?? '');
        $original = $kept !== '' && is_file(self::dir() . '/' . $kept) ? self::url($owner, $id, 'original', substr(hash('sha256', 'o' . $kept), 0, 8)) : self::url($owner, $id, 'picture', self::version($row));
        $decoded = json_decode($recipe, true);
        return ['original' => $original, 'recipe' => is_array($decoded) ? $decoded : ['c' => null, 'f' => '', 'a' => 1.0]];
    }

    /** A public Snap's page on its owner's profile. */
    public static function page(string $slug, int $id): string
    {
        return "/players/{$slug}/snaps/{$id}/";
    }

    /** The folder on disk. */
    public static function dir(): string
    {
        $root = defined('ABSPATH') ? rtrim((string) ABSPATH, '/') : '';
        return "{$root}/wp-content/uploads/" . self::FOLDER;
    }

    /** Removes a kept file by its name (only names Snaps writes). */
    public static function unlinkFile(string $file): void
    {
        if (preg_match(self::FILE, $file) === 1 || preg_match(self::SMALL, $file) === 1) {
            @unlink(self::dir() . '/' . $file);
        }
    }

    /** The small copy's name beside a kept file ('' for a name Snaps did not write). */
    public static function smallName(string $file): string
    {
        return preg_match(self::FILE, $file) === 1 ? substr($file, 0, -4) . '-s.jpg' : '';
    }

    /** A new kept file's name: 32 random hex digits. */
    private static function newName(): string
    {
        return bin2hex(random_bytes(16)) . '.jpg';
    }

    /** Writes a kept file whole (a .part first, then renamed in). */
    private static function write(string $dir, string $file, string $bytes): bool
    {
        $tmp = "{$dir}/.{$file}.part";
        if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes) || !@rename($tmp, "{$dir}/{$file}")) {
            @unlink($tmp);
            return false;
        }
        @chmod("{$dir}/{$file}", 0644);
        return true;
    }

    /**
     * Gives every file saved before G1240 (a 24-digit name, whose address the
     * game was sent: the owner's album, and any player's Camera) a new random
     * name, SEAL_BATCH at a time, so an address once seen stops loading; the
     * row follows. Once none is left the option says so and this costs one
     * option read. Two requests at once: only one rename of a file succeeds,
     * and the row moves only with it.
     */
    public static function sealOld(\Minn\Db $db, \Minn\Content\Site $site): int
    {
        if ($site->option(self::SEALED_OPTION) === '1') {
            return 0;
        }
        $table = $db->table(self::TABLE);
        $rows = $db->rows("SELECT id, file FROM {$table} WHERE CHAR_LENGTH(file) = 28 ORDER BY id LIMIT " . self::SEAL_BATCH);
        $sealed = 0;
        foreach ($rows as $row) {
            $old = (string) $row['file'];
            if (preg_match(self::OLD_FILE, $old) !== 1) {
                continue;
            }
            $new = self::newName();
            $from = self::dir() . "/{$old}";
            // A missing file has nothing to hide: the row moves on so the pass ends.
            if (is_file($from) && !@rename($from, self::dir() . "/{$new}")) {
                continue;
            }
            $sealed += $db->execute("UPDATE {$table} SET file = ? WHERE id = ? AND file = ?", [$new, (int) $row['id'], $old]);
        }
        if (count($rows) < self::SEAL_BATCH) {
            $left = (int) $db->value("SELECT COUNT(*) FROM {$table} WHERE CHAR_LENGTH(file) = 28");
            if ($left === 0) {
                $site->setOption(self::SEALED_OPTION, '1', 'yes');
            }
        }
        return $sealed;
    }

    /**
     * A Snap's row with its owner, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find(\Minn\Db $db, int $owner, int $id): ?array
    {
        return $db->row('SELECT id, user_id, file, street, x, y, caption, width, height, created_at, public, meteor, place, hidden, hidden_at, original, recipe, edited_at, hide_location FROM ' . $db->table(self::TABLE) . ' WHERE id = ? AND user_id = ?', [$id, $owner]);
    }

    /**
     * Whether `reader` may see a Snap: its owner always; anyone else only a
     * public one whose owner has a public profile (a character at
     * Profiles::LISTED_LEVEL, not retired, not suspended), with no block
     * between them either way (the Camera's rule), and never one moderators hid. Everything else answers
     * as if there were no such Snap.
     *
     * @param array<string, mixed> $row
     */
    public static function viewable(\Minn\Db $db, int $reader, array $row): bool
    {
        $owner = (int) $row['user_id'];
        if ($reader > 0 && $reader === $owner) {
            return true;
        }
        return (int) ($row['public'] ?? 0) === 1 && !self::isHidden($row) && self::shown($db, $owner) && !self::blocked($db, $reader, $owner);
    }

    /** Whether moderators hid a Snap (its row's `hidden`): it then shows to its owner alone. */
    public static function isHidden(array $row): bool
    {
        return (int) ($row['hidden'] ?? 0) === 1;
    }

    /** Whether a character's public Snaps may show: a listed profile, not retired, not suspended. */
    public static function shown(\Minn\Db $db, int $owner): bool
    {
        return isset(Profiles::slugs($db)[$owner])
            && Profiles::fromSave($db, $owner)['level'] >= Profiles::LISTED_LEVEL
            && AdminConsole::banned($db, $owner) === null;
    }

    /** Whether either of two players blocks the other (Buddies' ignores); never for a signed-out reader. */
    public static function blocked(\Minn\Db $db, int $reader, int $owner): bool
    {
        if ($reader <= 0 || $reader === $owner) {
            return false;
        }
        return $db->value('SELECT 1 FROM ' . $db->table(Buddies::IGNORES) . ' WHERE (user_id = ? AND ignored_id = ?) OR (user_id = ? AND ignored_id = ?) LIMIT 1', [$reader, $owner, $owner, $reader]) !== null;
    }

    /**
     * A character's public Snaps, newest first, as rows (PlayerPages: the
     * profile's Snaps section and tab); none for a reader blocked either way.
     *
     * @return list<array<string, mixed>>
     */
    public static function publicOf(\Minn\Db $db, int $owner, int $reader): array
    {
        if (self::blocked($db, $reader, $owner)) {
            return [];
        }
        return $db->rows('SELECT id, user_id, file, street, x, y, caption, width, height, created_at, public, meteor, place, hidden, edited_at, hide_location FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ? AND public = 1 AND hidden = 0 ORDER BY id DESC', [$owner]);
    }

    /**
     * The kept bytes of a Snap's picture ('small': the cards' copy, else the
     * picture itself), or null when the file is gone.
     *
     * @param array<string, mixed> $row
     */
    public static function bytes(array $row, string $kind): ?string
    {
        $file = (string) $row['file'];
        if ($kind === 'original') {
            // I342: the picture as taken, its own file (or, unchanged since, the picture itself).
            $kept = (string) ($row['original'] ?? '');
            $file = $kept !== '' ? $kept : $file;
            $kind = 'picture';
        }
        if (preg_match(self::FILE, $file) !== 1) {
            return null;
        }
        $dir = self::dir();
        $small = self::smallName($file);
        $path = $kind === 'small' && is_file("{$dir}/{$small}") ? "{$dir}/{$small}" : "{$dir}/{$file}";
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /**
     * A downloaded Snap's file name: the street and the date it was taken
     * ("Snap of Hechey Track 2026-11-24.jpg"), plain letters only.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $index the game's street index (tsid => row)
     */
    public static function fileName(array $row, array $index): string
    {
        $where = self::where($row, $index)['street'];
        $where = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 \'().,-]+/', ' ', $where)));
        $at = strtotime(((string) $row['created_at']) . ' UTC');
        $date = $at ? gmdate('Y-m-d', $at) : '';
        return trim('Snap' . ($where === '' ? '' : " of {$where}") . ($date === '' ? '' : " {$date}")) . '.jpg';
    }

    /**
     * The caller's character: id and name. Snaps are a multiplayer
     * character's; the site's own people have none.
     *
     * @return array{id: int, name: string}
     */
    private function character(): array
    {
        $id = $this->minn->reader->userId;
        $db = $this->minn->db;
        $name = $db->value('SELECT name FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($name) || $name === '') {
            throw new RestError('groddle_snap_none', 'Only multiplayer characters take snaps.', 403);
        }
        return ['id' => $id, 'name' => $name];
    }

    /**
     * The source's conditions, read from the save: the Snapshottery card (and level 5, which the card needs);
     * I342: `upgrade` the Darkroom's (DARKROOM_UPGRADE). Returns the character's imagination upgrades (the
     * filter packs a recipe may use).
     *
     * @return list<string>
     */
    private function mayStart(int $me, string $upgrade = self::UPGRADE): array
    {
        $db = $this->minn->db;
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$me]);
        $save = is_string($stored) && $stored !== '' ? Json::decode($stored, or: null) : null;
        $state = is_array($save) && is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
        $player = is_array($state) && is_array($state['player'] ?? null) ? $state['player'] : [];
        $owned = is_array($player['imaginationUpgrades'] ?? null) ? $player['imaginationUpgrades'] : [];
        if (!in_array(self::UPGRADE, $owned, true) || !in_array($upgrade, $owned, true)) {
            throw new RestError('groddle_snap_upgrade', 'Get the Snapshottery upgrade first.', 403);
        }
        $level = $player['level'] ?? 0;
        if (!is_numeric($level) || (int) $level < self::LEVEL) {
            throw new RestError('groddle_snap_upgrade', 'Get the Snapshottery upgrade first.', 403);
        }
        return array_values(array_filter($owned, 'is_string'));
    }

    /** One every SNAP_GAP seconds, DAY_MAX a day, KEEP_MAX kept. */
    private function withinLimits(int $me): void
    {
        $db = $this->minn->db;
        $table = $db->table(self::TABLE);
        $row = $db->row("SELECT COUNT(*) AS kept, MAX(created_at) AS last, SUM(created_at > ?) AS today FROM {$table} WHERE user_id = ?", [gmdate('Y-m-d H:i:s', time() - 86400), $me]);
        $kept = (int) ($row['kept'] ?? 0);
        $last = is_string($row['last'] ?? null) ? (int) strtotime($row['last'] . ' UTC') : 0;
        if ($last && time() - $last < self::SNAP_GAP) {
            throw new RestError('groddle_snap_wait', 'That snap was just saved. Try again in a moment.', 429);
        }
        if ((int) ($row['today'] ?? 0) >= self::DAY_MAX) {
            throw new RestError('groddle_snap_day', 'That is all the snaps you can save today. Try again tomorrow.', 429, ['max' => self::DAY_MAX]);
        }
        if ($kept >= self::KEEP_MAX) {
            throw new RestError('groddle_snap_full', 'You have ' . self::KEEP_MAX . ' snaps. Delete one to save another.', 409, ['max' => self::KEEP_MAX]);
        }
    }

    /** A caption as kept: one line of text, no control characters, trimmed, at most CAPTION_MAX characters. */
    public static function caption(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RestError('groddle_snap_caption', 'A caption is text.', 400);
        }
        $text = (string) preg_replace('/\s+/u', ' ', $value);
        $text = trim((string) preg_replace('/\p{C}/u', '', $text));
        if (mb_strlen($text) > self::CAPTION_MAX) {
            throw new RestError('groddle_snap_caption', 'Captions are at most ' . self::CAPTION_MAX . ' characters.', 400, ['max' => self::CAPTION_MAX]);
        }
        return WordFilter::text($text); // the remake's own word filter
    }

    /** The street a Snap leads to: an ordinary street's tsid, or '' (a private place: kept, never offered to the Camera). */
    public static function street(mixed $value): string
    {
        if ($value === '' || $value === null) {
            return '';
        }
        if (!is_string($value) || preg_match(self::STREET, $value) !== 1) {
            throw new RestError('groddle_snap_street', 'That is not a street a snap can lead to.', 400);
        }
        $canonical = str_starts_with($value, 'L') ? 'G' . substr($value, 1) : $value;
        if (in_array($canonical, self::BLOCKED_STREETS, true)) {
            throw new RestError('groddle_snap_street', 'That is not a street a snap can lead to.', 400);
        }
        return $value;
    }

    /** A spot on a street, in the street's own pixels. */
    private static function coordinate(mixed $value): int
    {
        if (!is_int($value) && !(is_float($value) && is_finite($value))) {
            throw new RestError('groddle_snap_spot', 'A snap names the spot it was taken.', 400);
        }
        return max(-100000, min(100000, (int) round($value)));
    }
}
