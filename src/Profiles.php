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
 * groddle/v1/profile: a multiplayer character's public profile (register
 * G338), drawn at /players/<name>/ (PlayerPages). In Glitch every player had
 * one on the website, fed by the game server's adminGetInfo (GameServerJS
 * players/inc_admin.js 238-290: achievements_get_profile, the avatar hash,
 * profile_get_houses / profile_get_home_street from players/inc_profile.js),
 * and the client drew the avatar's pictures itself and posted them to the
 * site (glitch-client AvatarSheetMaker.as save_all_singles,
 * ss_singles_post_url; PNGUtil.as saveSinglesFromAvatarMc made image.png
 * 172x248 and image_100.png). The same here: the game renders the avatar
 * and the home street and uploads them (ProfilePng checks every byte), and
 * the player writes the description (the website's profile-bio) in the game.
 * The home street is HomePicture's: WebP, JPEG or PNG, kept as GD writes it
 * with its type, size and a phone-sized copy; and, beside it, its layout
 * (HomeLayout: what is on the street and where, read off the game's stage),
 * which the profile draws as a diorama from the game's own art.
 * G1283: a player with a Tower also sends its cutaway, every floor stacked
 * (HomePicture's 'tower' limits) with the Tower's name, as Glitch's
 * saveHomeImg did for a Tower location; the public pages
 * /players/<name>/home-street/ and /players/<name>/tower/ show them
 * (PlayerPages). House interiors are never sent or shown (Glitch never did).
 * Level and badges are read from the character's own save; the email and
 * the account's made-up username are never shown or sent.
 *
 * Only signed-in players with a character (Characters' table) have one,
 * and each call writes the caller's own row only: the user is never read
 * from the request. Pictures are stored as blobs (table groddle_profiles),
 * written through FROM_BASE64 since the engine's database door only takes
 * text.
 */
final readonly class Profiles
{
    public const TABLE = 'groddle_profiles';

    /** The description's cap in characters (the source keeps no limit for profile-bio; ours). */
    public const ABOUT_MAX = 500;

    /** I806: the longest old name ("In Glitch I was ...", a player's own claim), in characters. */
    public const WAS_MAX = 32;

    /** Seconds between two uploads of the same picture (the game throttles itself; this stops a loop). */
    public const UPLOAD_GAP = 15;

    /**
     * Subdirectory under ABSPATH where listed, non-banned players' avatar and tile PNGs are mirrored
     * as real static .png files so Nginx serves them directly (zero PHP workers, zero phpzone 429s)
     * and Cloudflare caches them at the edge. Survives kinsta.sh deploys (under wp-content/uploads/).
     */
    public const STATIC_SUBDIR = 'wp-content/uploads/groddle-profiles';

    /** Kinds mirrored as static .png files (fixed image/png, burst-loaded on grids & buddy lists). */
    public const STATIC_KINDS = ['tile', 'avatar'];

    /**
     * The level a character must reach before the Players page lists it and
     * its page and pictures are public (Austin 2026-10-26: keeps fresh spam
     * accounts off the site). Below it only the owner sees their page.
     */
    public const LISTED_LEVEL = 5;

    /**
     * SQL for a save row's level read out of the save itself (s.data: entries.playerState is JSON
     * inside JSON). Slow: it parses the whole save (about half a megabyte) for every row, so lists
     * read the stored column instead (MultiplayerSave::levelOf) and keep this only as the fallback
     * for a save stored before the column (storedLevelSql).
     */
    public static function levelSql(string $alias): string
    {
        return "CAST(JSON_EXTRACT(JSON_UNQUOTE(JSON_EXTRACT({$alias}.data, '$.entries.playerState')), '$.player.level') AS UNSIGNED)";
    }

    /**
     * SQL for a save row's level where the stored column may still be empty (a save written before
     * it, minn.json 0.5.65, that MultiplayerSave::fillLevels has not reached): the column, and the
     * save's own JSON only for such a row (COALESCE reads its second argument only when the first is NULL).
     */
    public static function storedLevelSql(string $alias): string
    {
        return "COALESCE({$alias}.level, " . self::levelSql($alias) . ')';
    }

    /**
     * The level a save's player state names, as the profile shows it: a whole number kept within
     * 1-999; null when it names none (no state, no level, not a whole number).
     */
    public static function levelIn(mixed $state): ?int
    {
        $level = is_array($state) && is_array($state['player'] ?? null) ? ($state['player']['level'] ?? null) : null;
        if (is_int($level) || (is_numeric($level) && (int) $level == $level)) {
            return max(1, min(999, (int) $level));
        }
        return null;
    }

    public function __construct(private Seams $minn)
    {
    }

    /** The caller's profile as the Account panel shows it. */
    #[Route(Method::Get, '/groddle/v1/profile', policy: new Policy(Access::SignedIn))]
    public function read(Request $request): Response
    {
        return Response::json($this->answer($this->character()));
    }

    /** Saves the description, and with `was` the name they had in Glitch (I806; left as it is when the call does not say). */
    #[Route(Method::Put, '/groddle/v1/profile', policy: new Policy(Access::SignedIn))]
    public function write(Request $request): Response
    {
        $character = $this->character();
        $body = $request->json();
        // The profile page (players/bio.js) names the character it shows: a login that has since switched to
        // another of its characters never writes this one's words onto that one. The game sends no id.
        if (isset($body['id']) && $body['id'] !== $character['id']) {
            throw new RestError('groddle_profile_other', 'You are playing another character now. Switch back to this one to change its bio.', 409);
        }
        $about = self::about($body['about'] ?? null);
        $was = array_key_exists('was', $body) ? self::was($body['was']) : null;
        $this->ensureRow($character['id']);
        $db = $this->minn->db;
        if ($was !== null) {
            $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET was_name = ? WHERE user_id = ?', [$was, $character['id']]);
        }
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET about = ?, updated_at = ? WHERE user_id = ?', [$about, gmdate('Y-m-d H:i:s'), $character['id']]);
        return Response::json($this->answer($character));
    }

    /** The avatar's two pictures: the profile still and the grid tile, with the look's key. */
    #[Route(Method::Put, '/groddle/v1/profile/avatar', policy: new Policy(Access::SignedIn))]
    public function avatar(Request $request): Response
    {
        $character = $this->character();
        $body = $request->json();
        $key = self::key($body['key'] ?? null);
        $this->throttle($character['id'], 'avatar_at');
        $avatar = ProfilePng::accept('avatar', $body['avatar'] ?? null);
        $tile = ProfilePng::accept('tile', $body['tile'] ?? null);
        $this->ensureRow($character['id']);
        $db = $this->minn->db;
        $now = gmdate('Y-m-d H:i:s');
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET avatar = FROM_BASE64(?), tile = FROM_BASE64(?), avatar_key = ?, avatar_at = ?, updated_at = ? WHERE user_id = ?', [base64_encode($avatar['bytes']), base64_encode($tile['bytes']), $key, $now, $now, $character['id']]);
        $level = (int) ($db->value('SELECT ' . self::storedLevelSql('s') . ' FROM ' . $db->table(MultiplayerSave::TABLE) . ' s WHERE s.user_id = ?', [$character['id']]) ?? 0);
        if ($level >= self::LISTED_LEVEL && AdminConsole::banned($db, $character['id']) === null) {
            $stamp = self::stamp($now);
            self::writeStatic($character['id'], 'avatar', $stamp, $avatar['bytes']);
            self::writeStatic($character['id'], 'tile', $stamp, $tile['bytes']);
        } else {
            self::purgeStatic($character['id']);
        }
        return Response::json($this->answer($character));
    }

    /** The home street as the player saw it, with the home's key. */
    #[Route(Method::Put, '/groddle/v1/profile/home', policy: new Policy(Access::SignedIn))]
    public function home(Request $request): Response
    {
        $character = $this->character();
        $body = $request->json();
        $key = self::key($body['key'] ?? null);
        $this->throttle($character['id'], 'home_at');
        $home = HomePicture::accept($body['home'] ?? null);
        $this->ensureRow($character['id']);
        $db = $this->minn->db;
        $now = gmdate('Y-m-d H:i:s');
        // FROM_BASE64(NULL) is NULL: no phone copy when the picture is already small (or GD is missing).
        $small = $home['small'] === null ? null : base64_encode($home['small']);
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET home = FROM_BASE64(?), home_type = ?, home_w = ?, home_h = ?, home_small = FROM_BASE64(?), home_key = ?, home_at = ?, updated_at = ? WHERE user_id = ?', [base64_encode($home['bytes']), $home['type'], $home['width'], $home['height'], $small, $key, $now, $now, $character['id']]);
        return Response::json($this->answer($character));
    }

    /**
     * G1283: the Tower's cutaway (every floor, 720 wide as Glitch's saveHomeImg posted it) with
     * the picture's key and the Tower's name, which the Tower's public page shows.
     */
    #[Route(Method::Put, '/groddle/v1/profile/tower', policy: new Policy(Access::SignedIn))]
    public function tower(Request $request): Response
    {
        $character = $this->character();
        $body = $request->json();
        $key = self::key($body['key'] ?? null);
        $name = self::towerName($body['name'] ?? '');
        $this->throttle($character['id'], 'tower_at');
        $tower = HomePicture::accept($body['tower'] ?? null, 'tower');
        $this->ensureRow($character['id']);
        $db = $this->minn->db;
        $now = gmdate('Y-m-d H:i:s');
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET tower = FROM_BASE64(?), tower_type = ?, tower_w = ?, tower_h = ?, tower_name = ?, tower_key = ?, tower_at = ?, updated_at = ? WHERE user_id = ?', [base64_encode($tower['bytes']), $tower['type'], $tower['width'], $tower['height'], $name, $key, $now, $now, $character['id']]);
        return Response::json($this->answer($character));
    }

    /**
     * The home street as a layout (HomeLayout), with its key: checked,
     * normalized and kept as JSON. The answer, like every other here, carries
     * homeLayout (null until one is sent), which is how the game knows this
     * site takes layouts.
     */
    #[Route(Method::Put, '/groddle/v1/profile/home-layout', policy: new Policy(Access::SignedIn))]
    public function homeLayout(Request $request): Response
    {
        $character = $this->character();
        $body = $request->json();
        $key = self::key($body['key'] ?? null);
        $this->throttle($character['id'], 'home_layout_at');
        $layout = HomeLayout::accept($body['layout'] ?? null, StaticRoot::fromSite($this->minn)->dir);
        $this->ensureRow($character['id']);
        $db = $this->minn->db;
        $now = gmdate('Y-m-d H:i:s');
        $db->execute('UPDATE ' . $db->table(self::TABLE) . ' SET home_layout = ?, home_layout_key = ?, home_layout_at = ?, updated_at = ? WHERE user_id = ?', [Json::encode($layout), $key, $now, $now, $character['id']]);
        return Response::json($this->answer($character));
    }

    /**
     * The caller's character: id and name. An account with no character
     * (the site's own people) has no profile.
     *
     * @return array{id: int, name: string}
     */
    private function character(): array
    {
        $id = $this->minn->reader->userId;
        $db = $this->minn->db;
        // The Account panel can ask before the first realtime ticket: claim the display name here too.
        $user = $this->minn->user();
        if ($user !== null) {
            (new Characters($db))->claimOwnName($user);
        }
        $name = $db->value('SELECT name FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($name) || $name === '') {
            throw new RestError('groddle_profile_none', 'Only multiplayer characters have a profile.', 403);
        }
        return ['id' => $id, 'name' => $name];
    }

    private function ensureRow(int $id): void
    {
        $db = $this->minn->db;
        $db->execute('INSERT IGNORE INTO ' . $db->table(self::TABLE) . ' (user_id, about, updated_at) VALUES (?, \'\', ?)', [$id, gmdate('Y-m-d H:i:s')]);
    }

    /** A second upload of one picture within UPLOAD_GAP seconds is refused. */
    private function throttle(int $id, string $column): void
    {
        $db = $this->minn->db;
        $at = $db->value("SELECT {$column} FROM " . $db->table(self::TABLE) . ' WHERE user_id = ?', [$id]);
        if (is_string($at) && $at !== '' && time() - (int) strtotime($at . ' UTC') < self::UPLOAD_GAP) {
            throw new RestError('groddle_profile_wait', 'That picture was just saved. Try again in a moment.', 429);
        }
    }

    /** The answer for the caller: what the Account panel and the game's uploader need. */
    private function answer(array $character): array
    {
        $db = $this->minn->db;
        $row = $db->row('SELECT about, was_name, avatar_key, avatar_at, home_key, home_at, home_layout_key, home_layout_at, tower_key, tower_at FROM ' . $db->table(self::TABLE) . ' WHERE user_id = ?', [$character['id']]);
        $slug = self::slugs($db)[$character['id']] ?? self::slug($character['name']);
        return [
            'id' => $character['id'],
            'name' => $character['name'],
            'url' => '/players/' . $slug . '/',
            'about' => (string) ($row['about'] ?? ''),
            'aboutMax' => self::ABOUT_MAX,
            'was' => (string) ($row['was_name'] ?? ''),
            'avatar' => self::picture($character['id'], 'avatar', $row['avatar_key'] ?? null, $row['avatar_at'] ?? null),
            'home' => self::picture($character['id'], 'home', $row['home_key'] ?? null, $row['home_at'] ?? null),
            // G1283: the Tower's cutaway (null until one is sent); the field is how the game knows this site takes one.
            'tower' => self::picture($character['id'], 'tower-image', $row['tower_key'] ?? null, $row['tower_at'] ?? null),
            'homeLayout' => is_string($row['home_layout_at'] ?? null) && $row['home_layout_at'] !== ''
                ? ['key' => (string) ($row['home_layout_key'] ?? ''), 'at' => SaveShape::time($row['home_layout_at'])]
                : null,
            // The layout versions this site takes (HomeLayout::accept): the game sends the newest it knows.
            'homeLayoutVersions' => HomeLayout::VERSIONS,
        ];
    }

    private static function picture(int $id, string $kind, mixed $key, mixed $at): ?array
    {
        if (!is_string($at) || $at === '') {
            return null;
        }
        return ['key' => (string) $key, 'at' => SaveShape::time($at), 'url' => self::imageUrl($id, $kind, $at)];
    }

    /** Where a picture is served: static .png under wp-content/uploads/ when mirrored, else PlayerPages::image. */
    public static function imageUrl(int $id, string $kind, string $at): string
    {
        $stamp = self::stamp($at);
        if ($id > 0 && $stamp !== '' && in_array($kind, self::STATIC_KINDS, true)) {
            $file = self::staticFile($id, $kind, $stamp);
            if ($file !== null && is_file($file)) {
                return '/' . self::STATIC_SUBDIR . "/{$id}-{$kind}-{$stamp}.png";
            }
        }
        return "/players/{$id}/{$kind}?v={$stamp}";
    }

    /** Test hook: override the webroot used for static profile PNG mirrors (null restores ABSPATH). */
    public static function setStaticRootForTest(?string $dir): void
    {
        self::staticRoot($dir, true);
    }

    /** Resolves (and optionally overrides for tests) the webroot holding static profile PNGs. */
    private static function staticRoot(?string $dir = null, bool $set = false): string
    {
        static $override = null;
        if ($set) {
            $override = $dir === null ? null : rtrim($dir, '/');
        }
        return $override ?? (defined('ABSPATH') ? rtrim((string) constant('ABSPATH'), '/') : '');
    }

    /** Absolute directory holding mirrored static profile PNGs, or null if no webroot is defined. */
    public static function staticDir(): ?string
    {
        $root = self::staticRoot();
        return $root === '' ? null : $root . '/' . self::STATIC_SUBDIR;
    }

    /** Absolute path for a player's static mirrored PNG, or null when invalid or no webroot is set. */
    public static function staticFile(int $id, string $kind, string $stamp): ?string
    {
        if ($id <= 0 || !in_array($kind, self::STATIC_KINDS, true) || preg_match('/^\d+$/', $stamp) !== 1) {
            return null;
        }
        $dir = self::staticDir();
        return $dir === null ? null : "{$dir}/{$id}-{$kind}-{$stamp}.png";
    }

    /**
     * Atomically write a listed, non-banned player's PNG to disk and remove any superseded stamps
     * for that player+kind. Safe no-op if the uploads directory is unavailable.
     */
    public static function writeStatic(int $id, string $kind, string $stamp, string $bytes): bool
    {
        if ($bytes === '') {
            return false;
        }
        $dest = self::staticFile($id, $kind, $stamp);
        if ($dest === null) {
            return false;
        }
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $dir . "/.{$id}-{$kind}-{$stamp}." . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $bytes) === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);
            return false;
        }
        $base = basename($dest);
        foreach (@glob("{$dir}/{$id}-{$kind}-*.png") ?: [] as $old) {
            if (basename($old) !== $base) {
                @unlink($old);
            }
        }
        return true;
    }

    /** Lazily mirror a listed, non-banned player's PNG on first PHP serve if not on disk yet. */
    public static function ensureStatic(int $id, string $kind, string $stamp, string $bytes): bool
    {
        $dest = self::staticFile($id, $kind, $stamp);
        if ($dest === null) {
            return false;
        }
        if (is_file($dest)) {
            return true;
        }
        return self::writeStatic($id, $kind, $stamp, $bytes);
    }

    /** Remove every mirrored static PNG for a player (called immediately on ban or unlist). */
    public static function purgeStatic(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $dir = self::staticDir();
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        foreach (@glob("{$dir}/{$id}-*.png") ?: [] as $path) {
            @unlink($path);
        }
    }

    /** A stored UTC time as the version a picture's URL carries. */
    public static function stamp(string $at): string
    {
        return (string) (int) strtotime($at . ' UTC');
    }

    /**
     * The name somebody says they had in Glitch, as kept: one line, at most WAS_MAX characters, letters, numbers, spaces and
     * the marks names had there; never an address, and a bad word is refused as in any name (WordFilter). '' for none.
     */
    public static function was(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RestError('groddle_profile_was', 'The old name is text.', 400);
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($name === '') {
            return '';
        }
        if (mb_strlen($name) > self::WAS_MAX) {
            throw new RestError('groddle_profile_was', 'An old name is at most ' . self::WAS_MAX . ' characters.', 400);
        }
        if (preg_match("/^[\p{L}\p{M}\p{N} _.,'!&*+~()-]+$/u", $name) !== 1 || preg_match('/\p{L}|\p{N}/u', $name) !== 1 || preg_match('/www\.|\.(com|net|org|io|gg|me|tv)\b/i', $name) === 1) {
            throw new RestError('groddle_profile_was', 'An old name has letters, numbers, spaces and simple marks.', 400);
        }
        if (WordFilter::has($name)) {
            throw new RestError('groddle_profile_was', WordFilter::NAME_REFUSED, 400);
        }
        return $name;
    }

    /** The description as kept: text, line breaks as \n, no control characters, trimmed, at most ABOUT_MAX characters, bad words a grawlix (WordFilter). */
    public static function about(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RestError('groddle_profile_about', 'The description is text.', 400);
        }
        $text = str_replace(["\r\n", "\r"], "\n", $value);
        $text = (string) preg_replace('/[^\P{C}\n]/u', '', $text);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
        if (mb_strlen($text) > self::ABOUT_MAX) {
            throw new RestError('groddle_profile_about', 'Descriptions are at most ' . self::ABOUT_MAX . ' characters.', 400, ['max' => self::ABOUT_MAX]);
        }
        return WordFilter::text($text); // the remake's own word filter: kept as everyone reads it
    }

    /**
     * A Tower's name as kept (G1283): text, no control characters, trimmed, at most
     * HomeLayout::NAME_MAX characters, bad words a grawlix (WordFilter). '' is no name (the page
     * says "<owner>'s Tower", as Glitch named one).
     */
    public static function towerName(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new RestError('groddle_profile_tower_name', 'A Tower\'s name is text.', 400);
        }
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($value, \Normalizer::FORM_C);
            if ($norm !== false) {
                $value = $norm;
            }
        }
        $name = trim((string) preg_replace('/[\p{C}]/u', '', $value));
        if (mb_strlen($name) > HomeLayout::NAME_MAX) {
            throw new RestError('groddle_profile_tower_name', 'A Tower\'s name is at most ' . HomeLayout::NAME_MAX . ' characters.', 400);
        }
        return $name === '' ? '' : WordFilter::text($name);
    }

    /** The key the game sends with a picture (what it was made from, so it knows when to make a new one). */
    private static function key(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9:._-]{1,64}$/', $value) !== 1) {
            throw new RestError('groddle_profile_key', 'A picture names the key it was made from.', 400);
        }
        return $value;
    }

    /** A character name as a path: lower case, spaces, - and _ as one -. */
    public static function slug(string $name): string
    {
        return trim((string) preg_replace('/[ _-]+/', '-', strtolower($name)), '-');
    }

    /**
     * Every character's path, id => slug. Two names can make one slug
     * ("Bo Peep", "bo-peep"): the first made keeps it, a later one adds its
     * id after a dot (bo-peep.57), which no name can hold.
     *
     * @return array<int, string>
     */
    public static function slugs(Db $db): array
    {
        // A retired character (Logins) has no page: it is hidden, and its name may go to someone else after the hold.
        $rows = $db->rows('SELECT c.user_id, c.name FROM ' . $db->table(Characters::TABLE) . ' c JOIN ' . $db->table('users') . ' u ON u.ID = c.user_id LEFT JOIN ' . $db->table(Logins::TABLE) . ' l ON l.user_id = c.user_id WHERE l.retired_at IS NULL ORDER BY c.created_at ASC, c.user_id ASC');
        $owner = [];
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['user_id'];
            $slug = self::slug((string) $row['name']);
            if ($slug === '') {
                continue;
            }
            if (!isset($owner[$slug])) {
                $owner[$slug] = $id;
                $out[$id] = $slug;
            } else {
                $out[$id] = "{$slug}.{$id}";
            }
        }
        return $out;
    }

    /**
     * What a character's save says about them for the profile: the level,
     * the badges unlocked and the skills learned, each newest first (the
     * save keeps them in the order they came; it keeps no times). I942: also the
     * streets seen and quests done as the leaderboards count them, and `toward`,
     * the save's own badge counts, for its owner's eyes only (NearBadges); and `learning`
     * (I1148), what they study now, for its owner's eyes only too (SkillTable).
     *
     * @return array{level: int, badges: list<string>, skills: list<string>, saved: bool, streets: int, quests: int, toward: array<mixed>, learning: array{id: string, left: int, total: int}|null}
     */
    public static function fromSave(Db $db, int $id): array
    {
        $out = ['level' => 1, 'badges' => [], 'skills' => [], 'saved' => false, 'streets' => 0, 'quests' => 0, 'toward' => [], 'learning' => null];
        $stored = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$id]);
        if (!is_string($stored) || $stored === '') {
            return $out;
        }
        $save = Json::decode($stored, or: null);
        $state = is_array($save) && is_string($save['entries']['playerState'] ?? null) ? Json::decode($save['entries']['playerState'], or: null) : null;
        if (!is_array($state)) {
            return $out;
        }
        $out['saved'] = true;
        $out['level'] = self::levelIn($state) ?? $out['level'];
        $out['badges'] = self::ids($state['systems']['achievements']['unlocked'] ?? []);
        $out['skills'] = self::ids($state['systems']['skills']['learned'] ?? []);
        // I1148: what they are learning now, for their own Skills page alone (PlayerPages::skillTable).
        $out['learning'] = SkillTable::learning($state['systems']['skills']['queue'] ?? null, (int) (microtime(true) * 1000));
        ['streets' => $out['streets'], 'quests' => $out['quests']] = Leaderboards::statsOf($state);
        $out['toward'] = is_array($state['systems']['achievements'] ?? null) ? $state['systems']['achievements'] : [];
        return $out;
    }

    /**
     * A save's list of class ids, newest first, each once; anything else in
     * it is dropped.
     *
     * @return list<string>
     */
    public static function ids(mixed $list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $ids = [];
        foreach ($list as $id) {
            if (is_string($id) && preg_match('/^[a-z0-9_]{1,80}$/', $id) === 1) {
                $ids[$id] = true;
            }
        }
        return array_reverse(array_keys($ids));
    }
}
