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
use Minn\RestError;
use SQLite3;

/**
 * Live "What's New" / Next Release readiness feed for the Explainer (/explainer/release).
 *
 * Reads the local monorepo report ledger (research/reports/ledger.sqlite) strictly read-only
 * alongside play/whats-new.json so Austin always sees a real-time running total of every
 * verified/fixed report and non-ticket work item queued for the next release.
 *
 * Safe on live/Kinsta: if ledger.sqlite is absent, returns available:false with empty arrays
 * (and readyCount() returns null) without ever touching or creating files.
 * Strictly gated to signed-in administrators (manage_options).
 */
final readonly class AdminRelease
{
    public const ADMIN = 'manage_options';
    private const DRAFT = '/research/release/whats-new-next.json';
    /** Austin's answers to the draft's pictures, beside the draft (spike tools/release/whats-new.mjs pickOf reads them). */
    private const PICKS = '/research/release/picture-picks.json';
    /** keep it, take another, or leave the line as text; '' takes an answer back. */
    private const PICK = ['keep', 'again', 'text', ''];
    private const NOTE_MAX = 500;

    public function __construct(private Seams $minn)
    {
    }

    /** Locate research/reports/ledger.sqlite in the local monorepo, or null when absent (e.g. live). */
    public static function ledgerPath(): ?string
    {
        $env = getenv('GRODDLE_LEDGER_PATH');
        if (is_string($env) && $env !== '' && is_file($env) && is_readable($env)) {
            return $env;
        }
        $candidate = dirname(__DIR__, 2) . '/research/reports/ledger.sqlite';
        return is_file($candidate) && is_readable($candidate) ? $candidate : null;
    }

    /** Locate play/whats-new.json (local spike repo first, then built StaticRoot). */
    private function whatsNewPath(): ?string
    {
        $repo = dirname(__DIR__, 2) . '/spike/public/play/whats-new.json';
        if (is_file($repo) && is_readable($repo)) {
            return $repo;
        }
        $built = StaticRoot::fromSite($this->minn)->dir . '/play/whats-new.json';
        return is_file($built) && is_readable($built) ? $built : null;
    }

    /**
     * The next release's What's New lines, written by hand as work finishes
     * (research/release/whats-new-next.json; spike tools/release/whats-new.mjs --release ships the
     * same lines). Null when there is no draft, or it is for another version (already shipped).
     *
     * A line's `pic` is its picture highlight, and `changes` the release's full list (I967, spike
     * js/whats-new-days.js); both are as written, the game's own rules check them in the preview.
     *
     * A `pic` also carries Austin's answer to it (`pick`, `note`) while its file is the one he answered, and a line
     * without one what to show in it (`shot`, a suggestion of /groddle-check).
     *
     * @return array{updatedAt:string,lines:list<array{text:string,covers:list<string>,shot:string,pic:?array}>,changes:list<array{0:string,1:string,2:string}>,leftOut:list<string>}|null
     */
    private static function readDraft(string $next): ?array
    {
        $path = dirname(__DIR__, 2) . self::DRAFT;
        $raw = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['version'] ?? '') !== $next || !is_array($data['lines'] ?? null)) {
            return null;
        }
        $ids = static fn (mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        $picks = self::readPicks($next);
        $lines = [];
        foreach ($data['lines'] as $line) {
            if (is_array($line) && is_string($line['text'] ?? null) && trim($line['text']) !== '') {
                $lines[] = ['text' => trim($line['text']), 'covers' => $ids($line['covers'] ?? null), 'shot' => is_string($line['shot'] ?? null) ? trim($line['shot']) : '', 'pic' => is_array($line['pic'] ?? null) ? self::withPick($line['pic'], $picks) : null];
            }
        }
        $changes = [];
        foreach (is_array($data['changes'] ?? null) ? $data['changes'] : [] as $c) {
            if (is_array($c) && is_string($c['t'] ?? null) && trim($c['t']) !== '') {
                $changes[] = [(string) ($c['a'] ?? ''), (string) ($c['k'] ?? ''), trim($c['t'])];
            }
        }
        return ['updatedAt' => (string) ($data['updatedAt'] ?? ''), 'lines' => $lines, 'changes' => $changes, 'leftOut' => $ids($data['leftOut'] ?? null)];
    }

    /** @return array<string, array{pick:string,note:string,sum:string,at:string}> The answers for `$next`'s pictures, by picture id. */
    private static function readPicks(string $next): array
    {
        $path = dirname(__DIR__, 2) . self::PICKS;
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) && ($data['version'] ?? '') === $next && is_array($data['picks'] ?? null) ? $data['picks'] : [];
    }

    /** The first 12 of a picture's sha256, '' when there is no such file. */
    private static function pictureSum(mixed $file): string
    {
        if (!is_string($file) || preg_match('/^[\w-]+\.webp$/', $file) !== 1) {
            return '';
        }
        $path = dirname(__DIR__, 2) . '/spike/public/play/whats-new/' . $file;
        return is_file($path) ? substr((string) hash_file('sha256', $path), 0, 12) : '';
    }

    /**
     * @param array<string, mixed> $pic
     * @param array<string, mixed> $picks
     * @return array<string, mixed>
     */
    private static function withPick(array $pic, array $picks): array
    {
        $said = $picks[(string) ($pic['id'] ?? '')] ?? null;
        $sum = self::pictureSum($pic['file'] ?? null);
        $fits = is_array($said) && $sum !== '' && ($said['sum'] ?? '') === $sum;
        return [...$pic, 'sum' => $sum, 'pick' => $fits ? (string) $said['pick'] : '', 'note' => $fits ? (string) ($said['note'] ?? '') : ''];
    }

    /** Austin's answer to one of the draft's pictures. Local only, like the draft itself. */
    #[Route(Method::Post, '/groddle/v1/admin/explainer/release/picture', policy: new Policy(Access::Cap, self::ADMIN))]
    public function pickPicture(Request $request): Response
    {
        $next = self::nextVersion($this->readWhatsNew()[0]['version'] ?? null);
        $draft = self::readDraft($next);
        if (self::ledgerPath() === null || $draft === null) {
            throw new RestError('groddle_release_no_draft', 'There is no draft for the next release here.', 404);
        }
        $body = $request->json();
        $id = is_array($body) && is_string($body['id'] ?? null) ? $body['id'] : '';
        $pick = is_array($body) && is_string($body['pick'] ?? null) ? $body['pick'] : null;
        $note = is_array($body) && is_string($body['note'] ?? null) ? mb_substr(trim($body['note']), 0, self::NOTE_MAX) : '';
        $pics = array_values(array_filter(array_column($draft['lines'], 'pic'), static fn (?array $p): bool => $p !== null && ($p['id'] ?? null) === $id));
        if ($pics === [] || ($pics[0]['sum'] ?? '') === '') {
            throw new RestError('groddle_release_no_picture', 'The draft has no such picture now. Refresh the page.', 404);
        }
        if (!in_array($pick, self::PICK, true)) {
            throw new RestError('groddle_release_bad_pick', 'Pick keep, again or text.', 400);
        }
        $picks = self::readPicks($next);
        unset($picks[$id]);
        if ($pick !== '') {
            $picks[$id] = ['pick' => $pick, 'note' => $pick === 'again' ? $note : '', 'sum' => $pics[0]['sum'], 'at' => gmdate('Y-m-d\TH:i:s\Z')];
        }
        $path = dirname(__DIR__, 2) . self::PICKS;
        $json = json_encode(['version' => $next, 'picks' => (object) $picks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents("$path.tmp", $json . "\n", LOCK_EX) === false || !rename("$path.tmp", $path)) {
            throw new RestError('groddle_release_not_saved', 'The answer could not be saved.', 500);
        }
        return Response::json(['draft' => self::readDraft($next)])->withHeader('Cache-Control', 'no-store');
    }

    /** Open ledger.sqlite strictly read-only, or null if unavailable. */
    private static function openLedger(): ?SQLite3
    {
        if (!class_exists(SQLite3::class)) {
            return null;
        }
        $path = self::ledgerPath();
        if ($path === null) {
            return null;
        }
        try {
            $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(1000);
            return $db;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Fast running total for the Explainer nav badge across Decisions / Ideas / Release tabs. */
    public static function readyCount(): ?int
    {
        $db = self::openLedger();
        if ($db === null) {
            return null;
        }
        try {
            $reports = (int) $db->querySingle("SELECT COUNT(*) FROM reports WHERE state IN ('fixed', 'verified')");
            $work = (int) $db->querySingle("SELECT COUNT(*) FROM work WHERE state IN ('fixed', 'verified')");
            return $reports + $work;
        } catch (\Throwable) {
            return null;
        } finally {
            $db->close();
        }
    }

    /** Compute the next minor version tag (e.g. v0.118.0 -> v0.119.0). */
    private static function nextVersion(?string $latest): string
    {
        if (is_string($latest) && preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', trim($latest), $m) === 1) {
            return sprintf('v%d.%d.0', (int) $m[1], (int) $m[2] + 1);
        }
        return 'Next release';
    }

    /** Classify a track into What's New display bucket: 'features' (New & Improved) or 'fixes' (Bug Fixes & Polish). */
    private static function bucketFor(string $track): string
    {
        $t = strtolower(trim($track));
        return ($t === 'ui' || $t === 'idea' || $t === 'feature') ? 'features' : 'fixes';
    }

    /** Split comma-separated player names cleanly. @return list<string> */
    private static function splitPlayers(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $part) {
            $name = trim($part);
            if ($name !== '' && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** Split space- or comma-separated commit refs cleanly. @return list<string> */
    private static function splitCommits(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[\s,]+/', trim($raw)) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    #[Route(Method::Get, '/groddle/v1/admin/explainer/release', policy: new Policy(Access::Cap, self::ADMIN))]
    public function snapshot(Request $request): Response
    {
        $db = self::openLedger();
        $whatsNew = $this->readWhatsNew();
        $latestVersion = $whatsNew[0]['version'] ?? null;
        $latestDate = $whatsNew[0]['date'] ?? null;

        if ($db === null) {
            return Response::json([
                'available' => false,
                'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'version' => [
                    'latest' => $latestVersion,
                    'latestDate' => $latestDate,
                    'next' => self::nextVersion($latestVersion),
                    'recent' => array_slice($whatsNew, 0, 5),
                ],
                'counts' => [
                    'readyTotal' => 0,
                    'readyReports' => 0,
                    'readyWork' => 0,
                    'verified' => 0,
                    'fixed' => 0,
                    'inProgress' => 0,
                    'openTraced' => 0,
                    'playersCount' => 0,
                    'byBucket' => ['features' => 0, 'fixes' => 0],
                    'byOwner' => ['neon' => 0, 'claude' => 0, 'austin' => 0, 'other' => 0],
                ],
                'players' => [],
                'items' => [],
            ])->withHeader('Cache-Control', 'no-store');
        }

        try {
            $items = [];
            $releaseCounts = [];

            $relRes = $db->query("SELECT release, COUNT(*) AS n FROM reports WHERE release IS NOT NULL AND release != '' GROUP BY release");
            if ($relRes !== false) {
                while ($row = $relRes->fetchArray(SQLITE3_ASSOC)) {
                    $releaseCounts[(string) $row['release']] = (int) $row['n'];
                }
            }
            $workRelRes = $db->query("SELECT release, COUNT(*) AS n FROM work WHERE release IS NOT NULL AND release != '' GROUP BY release");
            if ($workRelRes !== false) {
                while ($row = $workRelRes->fetchArray(SQLITE3_ASSOC)) {
                    $k = (string) $row['release'];
                    $releaseCounts[$k] = ($releaseCounts[$k] ?? 0) + (int) $row['n'];
                }
            }

            $repRes = $db->query(
                "SELECT ticket, player, subject, state, state_at, state_by, owner, track, commits, summary, verified_by, verified_note, root "
                . "FROM reports WHERE state IN ('verified', 'fixed', 'fixing', 'reproduced') "
                . "ORDER BY CASE state WHEN 'verified' THEN 0 WHEN 'fixed' THEN 1 WHEN 'fixing' THEN 2 ELSE 3 END, state_at DESC, ticket DESC"
            );
            if ($repRes !== false) {
                while ($r = $repRes->fetchArray(SQLITE3_ASSOC)) {
                    $ticket = (int) $r['ticket'];
                    $owner = strtolower(trim((string) ($r['owner'] ?? '')));
                    $track = strtolower(trim((string) ($r['track'] ?? 'bug')));
                    $state = strtolower(trim((string) ($r['state'] ?? '')));
                    $summary = trim((string) ($r['summary'] ?? ''));
                    $subject = trim((string) ($r['subject'] ?? ''));
                    $items[] = [
                        'id' => '#' . $ticket,
                        'kind' => 'report',
                        'ticket' => $ticket,
                        'workId' => null,
                        'title' => $subject !== '' ? $subject : ('Report #' . $ticket),
                        'summary' => $summary !== '' ? $summary : $subject,
                        'hasSummary' => $summary !== '',
                        'state' => $state,
                        'ready' => $state === 'verified' || $state === 'fixed',
                        'owner' => $owner !== '' ? $owner : 'unassigned',
                        'track' => $track !== '' ? $track : 'bug',
                        'bucket' => self::bucketFor($track),
                        'players' => self::splitPlayers(isset($r['player']) ? (string) $r['player'] : null),
                        'commits' => self::splitCommits(isset($r['commits']) ? (string) $r['commits'] : null),
                        'root' => trim((string) ($r['root'] ?? '')),
                        'verifiedBy' => trim((string) ($r['verified_by'] ?? '')),
                        'verifiedNote' => trim((string) ($r['verified_note'] ?? '')),
                        'updatedAt' => trim((string) ($r['state_at'] ?? '')),
                        'url' => '/console/reports/' . $ticket . '/',
                    ];
                }
            }

            $workRes = $db->query(
                "SELECT id, title, owner, track, state, source, player, commits, summary, verified_by, verified_note, updated_at "
                . "FROM work WHERE state IN ('verified', 'fixed', 'fixing') "
                . "ORDER BY CASE state WHEN 'verified' THEN 0 WHEN 'fixed' THEN 1 ELSE 2 END, updated_at DESC, id DESC"
            );
            if ($workRes !== false) {
                while ($w = $workRes->fetchArray(SQLITE3_ASSOC)) {
                    $wid = (int) $w['id'];
                    $owner = strtolower(trim((string) ($w['owner'] ?? '')));
                    $track = strtolower(trim((string) ($w['track'] ?? 'bug')));
                    $state = strtolower(trim((string) ($w['state'] ?? '')));
                    $summary = trim((string) ($w['summary'] ?? ''));
                    $title = trim((string) ($w['title'] ?? ''));
                    $items[] = [
                        'id' => 'W' . $wid,
                        'kind' => 'work',
                        'ticket' => null,
                        'workId' => $wid,
                        'title' => $title !== '' ? $title : ('Work item W' . $wid),
                        'summary' => $summary !== '' ? $summary : $title,
                        'hasSummary' => $summary !== '',
                        'state' => $state,
                        'ready' => $state === 'verified' || $state === 'fixed',
                        'owner' => $owner !== '' ? $owner : 'unassigned',
                        'track' => $track !== '' ? $track : 'bug',
                        'bucket' => self::bucketFor($track),
                        'players' => self::splitPlayers(isset($w['player']) ? (string) $w['player'] : null),
                        'commits' => self::splitCommits(isset($w['commits']) ? (string) $w['commits'] : null),
                        'source' => trim((string) ($w['source'] ?? '')),
                        'root' => '',
                        'verifiedBy' => trim((string) ($w['verified_by'] ?? '')),
                        'verifiedNote' => trim((string) ($w['verified_note'] ?? '')),
                        'updatedAt' => trim((string) ($w['updated_at'] ?? '')),
                        'url' => '',
                    ];
                }
            }

            $openTraced = (int) $db->querySingle("SELECT COUNT(*) FROM reports WHERE state IN ('new', 'traced')");

            $counts = [
                'readyTotal' => 0,
                'readyReports' => 0,
                'readyWork' => 0,
                'verified' => 0,
                'fixed' => 0,
                'inProgress' => 0,
                'openTraced' => $openTraced,
                'playersCount' => 0,
                'byBucket' => ['features' => 0, 'fixes' => 0],
                'byOwner' => ['neon' => 0, 'claude' => 0, 'austin' => 0, 'other' => 0],
            ];
            $playerMap = [];

            foreach ($items as $it) {
                if (!$it['ready']) {
                    $counts['inProgress']++;
                    continue;
                }
                $counts['readyTotal']++;
                if ($it['kind'] === 'report') {
                    $counts['readyReports']++;
                } else {
                    $counts['readyWork']++;
                }
                if ($it['state'] === 'verified') {
                    $counts['verified']++;
                } else {
                    $counts['fixed']++;
                }
                $counts['byBucket'][$it['bucket']]++;
                $o = $it['owner'];
                if (isset($counts['byOwner'][$o])) {
                    $counts['byOwner'][$o]++;
                } else {
                    $counts['byOwner']['other']++;
                }
                foreach ($it['players'] as $p) {
                    $playerMap[$p] = ($playerMap[$p] ?? 0) + 1;
                }
            }

            arsort($playerMap);
            $players = [];
            foreach ($playerMap as $name => $n) {
                $players[] = ['name' => $name, 'count' => $n];
            }
            $counts['playersCount'] = count($players);

            $recent = [];
            foreach (array_slice($whatsNew, 0, 5) as $rel) {
                $v = (string) ($rel['version'] ?? '');
                $recent[] = [
                    'version' => $v,
                    'date' => (string) ($rel['date'] ?? ''),
                    'lines' => is_array($rel['lines'] ?? null) ? array_values($rel['lines']) : [],
                    'itemCount' => $releaseCounts[$v] ?? null,
                ];
            }

            return Response::json([
                'available' => true,
                'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'version' => [
                    'latest' => $latestVersion,
                    'latestDate' => $latestDate,
                    'next' => self::nextVersion($latestVersion),
                    'recent' => $recent,
                ],
                'draft' => self::readDraft(self::nextVersion($latestVersion)),
                'counts' => $counts,
                'players' => $players,
                'items' => $items,
            ])->withHeader('Cache-Control', 'no-store');
        } finally {
            $db->close();
        }
    }

    /** @return list<array{version:string,date:string,lines:list<string>}> */
    private function readWhatsNew(): array
    {
        $path = $this->whatsNewPath();
        if ($path === null) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        $releases = is_array($decoded) && is_array($decoded['releases'] ?? null) ? $decoded['releases'] : [];
        $out = [];
        foreach ($releases as $rel) {
            if (!is_array($rel) || empty($rel['version'])) {
                continue;
            }
            $out[] = [
                'version' => (string) $rel['version'],
                'date' => (string) ($rel['date'] ?? ''),
                'lines' => is_array($rel['lines'] ?? null) ? array_values(array_map('strval', $rel['lines'])) : [],
            ];
        }
        return $out;
    }
}
