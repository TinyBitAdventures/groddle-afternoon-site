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

/**
 * GET groddle/v1/snaps/cards?s=<slug>/<id>,... : the game's Snap cards in chat (ours, Austin 2026-12-13:
 * the Social drawer's Global chat was full of bare Snap links; Glitch's chat showed every link as text).
 * The game reads a Snap's page link out of a chat line (/players/<slug>/snaps/<id>/) and asks here for
 * what its card and its viewer show: the small picture and the picture, their size, the caption, where,
 * when and by whom, and its page.
 *
 * Read-only, public, and under the Snap page's own rule (PlayerPages::snapPage): the path finds its
 * character as the page does (a renamed or numbered path too, PlayerPages::owner), the Snap must be
 * that character's, Snaps::viewable must let the reader see it, and the owner's profile must be the
 * reader's to see (PlayerPages::shown). Anything else is null, with nothing told apart (private,
 * deleted, hidden by moderators, a block either way, no such player): the game draws "Snap not
 * available" and never its picture. The pictures are the site's own routes, which check again.
 *
 * At most MAX Snaps a call (the game asks for the cards in view, a batch at a time); paths that are
 * not a Snap's are dropped. Kept by the reader's browser alone, for CACHE_SECONDS: the owner's answer
 * differs from everyone else's.
 */
final readonly class SnapCards
{
    /** Snaps a call answers. */
    public const MAX = 12;

    /** Seconds the reader's browser may keep an answer. */
    public const CACHE_SECONDS = 60;

    /** One Snap as the link names it: its owner's profile path and its id. */
    private const KEY = '/^([a-z0-9][a-z0-9.-]{0,80})\/([1-9][0-9]{0,11})$/';

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, '/groddle/v1/snaps/cards', policy: new Policy(Access::Public))]
    public function cards(Request $request): Response
    {
        $keys = self::keys((string) $request->query('s', ''));
        $db = $this->minn->db;
        $reader = $this->minn->reader->userId;
        $slugs = $keys === [] ? [] : Profiles::slugs($db);
        $streets = null;
        $names = [];
        $out = [];
        foreach ($keys as $key => [$slug, $id]) {
            $out[$key] = null;
            $owner = PlayerPages::owner($db, $slug, $slugs);
            if ($owner === null) {
                continue;
            }
            [$uid, $canonical] = $owner;
            $row = Snaps::find($db, $uid, $id);
            if ($row === null || !Snaps::viewable($db, $reader, $row) || PlayerPages::shown($db, $uid, $reader) === null) {
                continue;
            }
            $names[$uid] ??= (string) ($db->value('SELECT name FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$uid]) ?? '');
            $streets ??= $this->streetIndex();
            $out[$key] = self::card($row, $canonical, $names[$uid], $streets, $reader);
        }
        return Response::json(['cards' => (object) $out])->withHeader('Cache-Control', 'private, max-age=' . self::CACHE_SECONDS);
    }

    /**
     * PURE: the Snaps a call names, each once, in order, at most MAX: key "<slug>/<id>" => [slug, id].
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function keys(string $list): array
    {
        $out = [];
        foreach (explode(',', $list) as $part) {
            $part = trim($part);
            if (preg_match(self::KEY, $part, $m) !== 1 || isset($out[$part])) {
                continue;
            }
            $out[$part] = [$m[1], (int) $m[2]];
            if (count($out) >= self::MAX) {
                break;
            }
        }
        return $out;
    }

    /**
     * One card: what the Snap's page shows of it. `mine` and `shown` let its owner's own card say that only
     * they can see it (a private Snap, or one moderators hid), as the page does.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $streets
     * @return array<string, mixed>
     */
    public static function card(array $row, string $slug, string $name, array $streets, int $reader): array
    {
        $owner = (int) $row['user_id'];
        $id = (int) $row['id'];
        $v = Snaps::version($row);
        $hidden = Snaps::isHidden($row);
        return [
            'id' => $id,
            'small' => Snaps::url($owner, $id, 'small', $v),
            'picture' => Snaps::url($owner, $id, 'picture', $v),
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'caption' => trim((string) $row['caption']),
            'line' => PlayerPages::snapLine(['name' => $name, 'streets' => $streets], $row),
            'owner' => ['name' => $name, 'page' => "/players/{$slug}/"],
            'at' => SaveShape::time((string) $row['created_at']),
            'page' => Snaps::page($slug, $id),
            'mine' => $reader > 0 && $reader === $owner,
            'shown' => (int) ($row['public'] ?? 0) === 1 && !$hidden,
            'hidden' => $hidden,
        ];
    }

    /** The game's street index (tsid => row), or empty: a Snap's street name (PlayerPages streetIndex). */
    private function streetIndex(): array
    {
        $all = Json::file(StaticRoot::fromSite($this->minn)->dir . '/assets/streets/index.json', or: []);
        return is_array($all['streets'] ?? null) ? $all['streets'] : [];
    }
}
