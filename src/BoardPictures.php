<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;
use Minn\Extension\Seams;
use Minn\Html;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\Http\RouteMiss;
use Minn\RestError;

/**
 * Pictures of your own in a board's posts (I1343, Austin 2026-12-30: "Pictures of your own in board topics, from
 * level 5 and a few days old like votes are"). A topic's first post or a reply carries up to PER_POST:
 *
 *   POST community/boards/{board}/threads, community/threads/{id}/posts  {…, "pictures": ["<base64>", …]}
 *   GET  /board-pictures/{id}                                            the picture, as a JPEG
 *
 * Each goes through a report's own picture checks (ReportPicture::acceptUpload): the type is read from the bytes,
 * the size checked, and GD draws it again as a new JPEG of at most 1280 a side and 300 KB, which is all that is
 * kept: no name, no place, nothing the file said about itself. Who may is who may vote (MapVotes::minimum: a
 * character at level 5 and an account 3 days old), PER_DAY a login.
 *
 * A picture shows to whoever may read its post, asked again each time (Community::thread, so a group's board
 * stays the group's): a post that is deleted, or removed by the team, shows no picture. The writer's own delete
 * throws the picture away, unless the post was reported. A report of the post is a report of its picture.
 */
final readonly class BoardPictures
{
    public const TABLE = 'groddle_board_pictures';
    public const PATH = '/board-pictures/';

    public const PER_POST = 4;
    /** Pictures one login posts in 24 hours. */
    public const PER_DAY = 20;

    public const CODE = 'groddle_board_picture';

    /** Why somebody can't add one yet, by MapVotes::minimum's key. */
    public const WHY = [
        'level_new' => 'You can add pictures once you reach level 5 and your account is 3 days old.',
        'level' => 'You can add pictures once you reach level 5.',
        'new' => 'You can add pictures once your account is 3 days old.',
    ];

    public function __construct(private Seams $minn)
    {
    }

    /** Why the reader can't add a picture yet, or null. @param array<string, mixed> $viewer */
    public static function refusal(Db $db, array $viewer): ?string
    {
        $why = ($viewer['admin'] ?? false) || ($viewer['id'] ?? 0) <= 0 ? null : MapVotes::minimum($db, (int) $viewer['id']);
        return $why === null ? null : self::WHY[$why];
    }

    /**
     * The pictures a post's body carries, each checked and drawn again; nothing is kept yet.
     *
     * @param array<string, mixed> $viewer
     * @return list<array{bytes: string, width: int, height: int}>
     */
    public static function take(Db $db, array $viewer, mixed $sent): array
    {
        if ($sent === null || $sent === []) {
            return [];
        }
        if (!is_array($sent) || !array_is_list($sent) || count($sent) > self::PER_POST) {
            throw new RestError(self::CODE . '_count', 'A post holds up to ' . self::PER_POST . ' pictures.', 400);
        }
        if (($why = self::refusal($db, $viewer)) !== null) {
            throw new RestError(self::CODE . '_level', $why, 403);
        }
        $today = (int) $db->value('SELECT COUNT(*) FROM ' . $db->table(self::TABLE) . ' WHERE author_id IN (?) AND created_at >= ?', [(new Logins($db))->siblings((int) $viewer['id']) ?: [(int) $viewer['id']], gmdate('Y-m-d H:i:s', time() - 86400)]);
        if ($today + count($sent) > self::PER_DAY) {
            throw new RestError(self::CODE . '_slow', 'You have added a lot of pictures today. Try again tomorrow.', 429);
        }
        return array_map(static function (mixed $one): array {
            $bytes = is_string($one) && strlen($one) <= intdiv(ReportPicture::UPLOAD_MAX_BYTES * 4, 3) + 8 ? base64_decode($one, true) : false;
            if (!is_string($bytes) || $bytes === '') {
                throw new RestError(self::CODE, 'That picture could not be read.', 400);
            }
            return ReportPicture::acceptUpload($bytes);
        }, $sent);
    }

    /** Keeps a new post's pictures, in the order they were added. @param list<array{bytes: string, width: int, height: int}> $pictures */
    public static function keep(Db $db, int $post, int $author, array $pictures): void
    {
        foreach ($pictures as $i => $p) {
            // Raw bytes are not a valid string to bind (TicketStore).
            $db->execute('INSERT INTO ' . $db->table(self::TABLE) . ' (post_id, author_id, position, picture, width, height, bytes, created_at) VALUES (?, ?, ?, FROM_BASE64(?), ?, ?, ?, ?)', [$post, $author, $i, base64_encode($p['bytes']), $p['width'], $p['height'], strlen($p['bytes']), gmdate('Y-m-d H:i:s')]);
        }
    }

    /** The pictures of posts, without their bytes. @param list<int> $posts @return array<int, list<array{id: int, url: string, width: int, height: int}>> by post */
    public static function of(Db $db, array $posts): array
    {
        $out = [];
        if ($posts !== []) {
            foreach ($db->rows('SELECT id, post_id, width, height FROM ' . $db->table(self::TABLE) . ' WHERE post_id IN (?) ORDER BY post_id, position', [$posts]) as $r) {
                $out[(int) $r['post_id']][] = ['id' => (int) $r['id'], 'url' => self::PATH . (int) $r['id'], 'width' => (int) $r['width'], 'height' => (int) $r['height']];
            }
        }
        return $out;
    }

    /** The writer took the post down: its pictures go, unless somebody reported it (the team still has to look). */
    public static function forget(Db $db, int $post): void
    {
        $db->execute('DELETE FROM ' . $db->table(self::TABLE) . ' WHERE post_id = ? AND NOT EXISTS (SELECT 1 FROM ' . $db->table(Community::POSTS) . ' p WHERE p.id = ? AND p.reports > 0)', [$post, $post]);
    }

    #[Route(Method::Get, '/board-pictures/{id:\d{1,18}}', policy: new Policy(Access::Public))]
    public function picture(Request $request, string $id): Response
    {
        $db = $this->minn->db;
        $row = $db->row('SELECT x.picture, p.thread_id, p.status FROM ' . $db->table(self::TABLE) . ' x JOIN ' . $db->table(Community::POSTS) . ' p ON p.id = x.post_id WHERE x.id = ?', [(int) $id]);
        if ($row === null) {
            throw new RouteMiss();
        }
        $community = new Community($this->minn);
        $viewer = $community->viewer();
        if (($row['status'] !== 'shown' && !$viewer['admin']) || $community->thread((int) $row['thread_id'], $viewer) === null) {
            throw new RouteMiss();
        }
        $bytes = (string) $row['picture'];
        return new Response(200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // Kept by the reader's own browser for a few minutes: a removed one is gone soon after.
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex',
        ], $bytes);
    }

    // —— Drawing ——

    /** A post's pictures under its words; each opens larger over the page (picture-dialog.js). @param list<array<string, mixed>> $pictures */
    public static function html(array $pictures, string $name, int $at): string
    {
        $out = '';
        $n = count($pictures);
        foreach ($pictures as $i => $p) {
            $alt = $n > 1 ? 'Picture ' . ($i + 1) . " of {$n} from {$name}" : "A picture from {$name}";
            $url = Html::attr((string) $p['url']);
            $out .= '<a class="csupport-pic" href="' . $url . '" target="_blank" rel="noopener" data-snap-open="" data-snap-line="' . Html::attr($name . ', ' . gmdate('M j, Y H:i', $at) . ' UTC') . '" data-snap-name="groddle-board-picture-' . (int) $p['id'] . '.jpg">'
                . '<img src="' . $url . '" width="' . (int) $p['width'] . '" height="' . (int) $p['height'] . '" alt="' . Html::attr($alt) . '" loading="lazy" decoding="async" /></a>';
        }
        return $out === '' ? '' : '<div class="csupport-pics">' . $out . '</div>';
    }

    /** The button that adds pictures to what is being written (board-pictures.js): why not, when the reader can't yet. @param array<string, mixed> $viewer */
    public static function button(Db $db, array $viewer): string
    {
        $why = self::refusal($db, $viewer);
        return '<button type="button" class="cx-send cx-add-pic" data-cx-add-pic="' . self::PER_POST . '"' . ($why === null ? '' : ' data-why="' . Html::attr($why) . '" aria-disabled="true"') . ' aria-label="Add pictures" title="' . Html::attr($why ?? 'Add pictures') . '" hidden>'
            . '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="2.8" y="4" width="14.4" height="12" rx="2.4"/><circle cx="7.2" cy="8.2" r="1.4"/><path d="m3.4 14.4 4-3.4 2.6 2.2 3-2.8 3.8 3.6"/></svg></button>';
    }

    /** The picture pop-up, drawn closed and empty: the script fills in the one opened. */
    public static function dialog(): string
    {
        return '<dialog class="snap-modal csupport-modal" data-snap-modal="" data-snap-fill="" aria-label="Picture"><div class="snap-modal-inner">'
            . '<img class="snap-modal-img" data-snap-img="" alt="" decoding="async" /><div class="snap-modal-foot"><div class="snap-modal-words">'
            . '<p class="snap-modal-caption" data-snap-count=""></p><p class="snap-modal-meta" data-snap-meta=""></p></div><div class="snap-modal-actions">'
            . '<span class="snap-modal-steps"><button type="button" class="snap-modal-step" data-snap-prev="">Previous</button><button type="button" class="snap-modal-step" data-snap-next="">Next</button></span>'
            . '<a class="snap-modal-download" data-snap-download="">Download</a><button type="button" class="snap-modal-close" data-snap-close="">Close</button></div></div></div></dialog>';
    }
}
