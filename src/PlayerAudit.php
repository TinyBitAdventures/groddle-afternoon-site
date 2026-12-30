<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Db;

/**
 * Behavioral safety & moderation audit engine (groddle/v1/mod/audit).
 *
 * Surfaces patterns of potential harm or boundary abuse across players using
 * content-free social metadata (playtime vs. messaging, private IM vs. public
 * participation, door-knocking persistence, house/apartment keys shared with
 * external strangers vs. same-household accounts, blocks, reports, gifting
 * asymmetry, and network/alt clusters).
 *
 * PRIVACY: Never reads IM message text or raw IP addresses.
 */
final readonly class PlayerAudit
{
    public const REVIEWS = 'groddle_mod_reviews';
    public const REVIEW_STATUSES = ['reviewed', 'watch', 'trusted'];
    public const DEFAULT_DAYS = 14;
    public const MAX_DAYS = 90;

    private static function hasTable(Db $db, string $name): bool
    {
        return $db->value(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$db->table($name)]
        ) !== null;
    }

    /**
     * Ranked list of players with computed risk scores and signal summaries.
     *
     * @return array{days: int, filter: string, players: list<array<string, mixed>>, totals: array<string, int>}
     */
    public static function overview(Db $db, int $days = self::DEFAULT_DAYS, string $filter = 'all', string $query = '', int $limit = 100, ?int $onlyUserId = null): array
    {
        $days = max(1, min(self::MAX_DAYS, $days));
        $limit = max(1, min(200, $limit));
        $sinceSec = time() - $days * 86400;
        $sinceDt = gmdate('Y-m-d H:i:s', $sinceSec);
        $sinceMs = $sinceSec * 1000;

        $chatTable = $db->table(ChatHistory::LINES);
        $postTable = $db->table(Community::POSTS);
        $houseKeys = $db->table(Neighbours::KEYS);
        $aptKeys = $db->table(Neighbours::APT_KEYS);
        $homeKeys = $db->table(Neighbours::HOME_KEYS);
        $ignores = $db->table(Buddies::IGNORES);
        $buddies = $db->table(Buddies::TABLE);
        $modRep = $db->table(ModReports::TABLE);
        $playerRep = $db->table(PlayerReports::TABLE);
        $gifts = $db->table(LedgerGift::TABLE);
        $parcels = $db->table(ButlerParcels::TABLE);
        $saves = $db->table(MultiplayerSave::TABLE);
        $users = $db->table('users');
        $usermeta = $db->table('usermeta');
        $hasKnocks = self::hasTable($db, ChatHistory::KNOCKS);
        $hasReviews = self::hasTable($db, self::REVIEWS);
        $hasNet = self::hasTable($db, PlayerNet::TABLE);

        // 1. Collect per-player aggregated behavioral counts in the window (no IM text ever read).
        $stats = [];
        $ensure = static function (int $uid) use (&$stats): void {
            if ($uid <= 0 || isset($stats[$uid])) {
                return;
            }
            $stats[$uid] = [
                'imSent' => 0, 'imPartners' => 0, 'imOneSided' => 0, 'imNonBuddyPartners' => 0,
                'publicLines' => 0, 'groupLines' => 0, 'boardPosts' => 0,
                'knocksTotal' => 0, 'knocksPush' => 0, 'knocksDenied' => 0, 'knocksAllow' => 0, 'knocksOwners' => 0,
                'keysGiven' => 0, 'keysHeld' => 0, 'externalKeys' => 0, 'externalStrangerKeys' => 0,
                'blocksReceived' => 0, 'openFlags' => 0, 'playerReports' => 0,
                'giftsOutNew' => 0, 'giftsInNew' => 0,
                'bannedNetPeer' => false,
            ];
        };

        // IM counts per sender & pair (content-free metadata via ChatHistory: counts & IDs only)
        $imPairs = ChatHistory::imPairCounts($db, $sinceMs);
        $pairSent = [];
        foreach ($imPairs as $r) {
            $a = (int) $r['a_id'];
            $b = (int) $r['b_id'];
            $from = (int) $r['from_id'];
            $n = (int) $r['n'];
            $to = $from === $a ? $b : $a;
            $ensure($from);
            $stats[$from]['imSent'] += $n;
            $pairSent["{$a}:{$b}"][$from] = ($pairSent["{$a}:{$b}"][$from] ?? 0) + $n;
            $pairSent["{$a}:{$b}"]['_a'] = $a;
            $pairSent["{$a}:{$b}"]['_b'] = $b;
        }

        // Buddy pairs map for fast lookup
        $buddySet = [];
        foreach ($db->rows("SELECT user_id, buddy_id FROM {$buddies}") as $r) {
            $u1 = (int) $r['user_id'];
            $u2 = (int) $r['buddy_id'];
            $buddySet["{$u1}:{$u2}"] = true;
            $buddySet["{$u2}:{$u1}"] = true;
        }

        foreach ($pairSent as $p) {
            $a = (int) $p['_a'];
            $b = (int) $p['_b'];
            $sa = (int) ($p[$a] ?? 0);
            $sb = (int) ($p[$b] ?? 0);
            $isBuddy = isset($buddySet["{$a}:{$b}"]);
            if ($sa > 0) {
                $stats[$a]['imPartners']++;
                if (!$isBuddy) {
                    $stats[$a]['imNonBuddyPartners']++;
                }
                if ($sa >= 5 && $sb <= 1) {
                    $stats[$a]['imOneSided']++;
                }
            }
            if ($sb > 0) {
                $stats[$b]['imPartners']++;
                if (!$isBuddy) {
                    $stats[$b]['imNonBuddyPartners']++;
                }
                if ($sb >= 5 && $sa <= 1) {
                    $stats[$b]['imOneSided']++;
                }
            }
        }

        // Public channel & group chat counts
        foreach ($db->rows(
            "SELECT author_id, SUM(CASE WHEN room LIKE 'group:%' THEN 1 ELSE 0 END) AS grp, SUM(CASE WHEN room NOT LIKE 'group:%' THEN 1 ELSE 0 END) AS pub FROM {$chatTable} WHERE at_ms >= ? AND deleted_ms = 0 AND " . BuddyChats::notThese() . ' GROUP BY author_id',
            [$sinceMs]
        ) as $r) {
            $uid = (int) $r['author_id'];
            $ensure($uid);
            $stats[$uid]['publicLines'] += (int) $r['pub'];
            $stats[$uid]['groupLines'] += (int) $r['grp'];
        }

        // Community board posts
        foreach ($db->rows(
            "SELECT author_id, COUNT(*) AS n FROM {$postTable} WHERE created_at >= ? AND status = 'shown' GROUP BY author_id",
            [$sinceDt]
        ) as $r) {
            $uid = (int) $r['author_id'];
            $ensure($uid);
            $stats[$uid]['boardPosts'] += (int) $r['n'];
        }

        // Door knocks (if table exists)
        if ($hasKnocks) {
            $kt = $db->table(ChatHistory::KNOCKS);
            foreach ($db->rows(
                "SELECT knocker_id, COUNT(*) AS total, COUNT(DISTINCT owner_id) AS owners, SUM(CASE WHEN outcome IN ('cooldown','locked','blocked') THEN 1 ELSE 0 END) AS push, SUM(CASE WHEN outcome IN ('deny','timeout') THEN 1 ELSE 0 END) AS denied, SUM(CASE WHEN outcome = 'allow' THEN 1 ELSE 0 END) AS allowed FROM {$kt} WHERE at_ms >= ? GROUP BY knocker_id",
                [$sinceMs]
            ) as $r) {
                $uid = (int) $r['knocker_id'];
                $ensure($uid);
                $stats[$uid]['knocksTotal'] = (int) $r['total'];
                $stats[$uid]['knocksOwners'] = (int) $r['owners'];
                $stats[$uid]['knocksPush'] = (int) $r['push'];
                $stats[$uid]['knocksDenied'] = (int) $r['denied'];
                $stats[$uid]['knocksAllow'] = (int) $r['allowed'];
            }
        }

        // Blocks received in window
        foreach ($db->rows(
            "SELECT ignored_id, COUNT(DISTINCT user_id) AS n FROM {$ignores} WHERE added_at >= ? GROUP BY ignored_id",
            [$sinceDt]
        ) as $r) {
            $uid = (int) $r['ignored_id'];
            $ensure($uid);
            $stats[$uid]['blocksReceived'] = (int) $r['n'];
        }

        // Open mod flags
        foreach ($db->rows(
            "SELECT reported_id, COUNT(*) AS n FROM {$modRep} WHERE status = 'open' GROUP BY reported_id"
        ) as $r) {
            $uid = (int) $r['reported_id'];
            $ensure($uid);
            $stats[$uid]['openFlags'] = (int) $r['n'];
        }

        // Player reports against
        foreach ($db->rows(
            "SELECT reported_id, COUNT(*) AS n FROM {$playerRep} WHERE created_at >= ? GROUP BY reported_id",
            [$sinceDt]
        ) as $r) {
            $uid = (int) $r['reported_id'];
            $ensure($uid);
            $stats[$uid]['playerReports'] = (int) $r['n'];
        }

        // House + Apartment keys and those to every other home (all standing keys; check external vs household below). The
        // ones Neighbours::splitKeys made out of one key, given at its very time, count as the one that was given.
        $keyEdges = [];
        $given = [];
        foreach ($db->rows("SELECT owner_id, holder_id, granted_at, 'house' AS place FROM {$houseKeys} UNION ALL SELECT owner_id, holder_id, granted_at, 'apartment' AS place FROM {$aptKeys} UNION ALL SELECT owner_id, holder_id, granted_at, place FROM {$homeKeys}") as $r) {
            $o = (int) $r['owner_id'];
            $h = (int) $r['holder_id'];
            if ($o <= 0 || $h <= 0 || $o === $h || isset($given["{$o}:{$h}:{$r['granted_at']}"])) {
                continue;
            }
            $given["{$o}:{$h}:{$r['granted_at']}"] = true;
            $ensure($o);
            $ensure($h);
            $stats[$o]['keysGiven']++;
            $stats[$h]['keysHeld']++;
            $keyEdges[] = ['owner' => $o, 'holder' => $h, 'at' => (string) $r['granted_at'], 'place' => (string) $r['place']];
        }

        // Gifts + Butler parcels in window
        $giftEdges = [];
        foreach ($db->rows("SELECT from_id, to_id, COUNT(*) AS n FROM {$gifts} WHERE created_at >= ? GROUP BY from_id, to_id", [$sinceDt]) as $r) {
            $giftEdges[] = ['from' => (int) $r['from_id'], 'to' => (int) $r['to_id'], 'n' => (int) $r['n']];
        }
        foreach ($db->rows("SELECT from_id, owner_id AS to_id, COUNT(*) AS n FROM {$parcels} WHERE created_at >= ? GROUP BY from_id, owner_id", [$sinceDt]) as $r) {
            $giftEdges[] = ['from' => (int) $r['from_id'], 'to' => (int) $r['to_id'], 'n' => (int) $r['n']];
        }

        // Also include recently active players & anyone with a review/watch entry or search match
        $q = trim($query);
        $exactUid = $onlyUserId !== null && $onlyUserId > 0 ? $onlyUserId : null;
        if ($exactUid !== null) {
            $ensure($exactUid);
        } elseif ($q !== '') {
            if (ctype_digit($q)) {
                $ensure((int) $q);
            } else {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                foreach ($db->rows('SELECT user_id FROM ' . $db->table(Characters::TABLE) . ' WHERE name LIKE ? LIMIT 50', [$like]) as $r) {
                    $ensure((int) $r['user_id']);
                }
            }
        } elseif ($hasReviews) {
            foreach ($db->rows('SELECT user_id FROM ' . $db->table(self::REVIEWS) . " WHERE status = 'watch' LIMIT 100") as $r) {
                $ensure((int) $r['user_id']);
            }
        }

        $uids = array_keys($stats);
        if ($uids === []) {
            return ['days' => $days, 'filter' => $filter, 'players' => [], 'totals' => ['scanned' => 0, 'high' => 0, 'medium' => 0, 'watch' => 0]];
        }

        // 2. Bulk load player metadata: names, registration date, level, playtime, login id, subnets, bans, reviews
        $names = (new Characters($db))->namesOf($uids);
        $loginsObj = new Logins($db);
        $loginOf = $loginsObj->loginsOf($uids);
        $regDays = [];
        foreach ($db->rows("SELECT ID, user_registered FROM {$users} WHERE ID IN (?)", [$uids]) as $u) {
            $regDays[(int) $u['ID']] = max(0, (int) floor((time() - (int) strtotime((string) $u['user_registered'] . ' UTC')) / 86400));
        }
        $levels = [];
        $saveAges = [];
        foreach ($db->rows('SELECT s.user_id, ' . Profiles::storedLevelSql('s') . " AS level, s.updated_at FROM {$saves} s WHERE s.user_id IN (?)", [$uids]) as $s) {
            $levels[(int) $s['user_id']] = $s['level'] === null ? 1 : max(1, (int) $s['level']);
            $saveAges[(int) $s['user_id']] = SaveShape::time((string) $s['updated_at']);
        }
        $playSec = [];
        foreach ($db->rows("SELECT user_id, meta_value FROM {$usermeta} WHERE user_id IN (?) AND meta_key = ?", [$uids, PlayTime::META]) as $m) {
            $playSec[(int) $m['user_id']] = max(0, (int) $m['meta_value']);
        }

        $net = PlayerNet::subnetsFor($db, $uids, 90);
        $subnetsByUser = $net['byUser'];
        $regionByUser = $net['regionByUser'];
        $sameHousehold = static function (int $u1, int $u2) use ($loginOf, $subnetsByUser): bool {
            if (($loginOf[$u1] ?? $u1) === ($loginOf[$u2] ?? $u2)) {
                return true;
            }
            $s1 = $subnetsByUser[$u1] ?? [];
            $s2 = $subnetsByUser[$u2] ?? [];
            if ($s1 === [] || $s2 === []) {
                return false;
            }
            return array_intersect($s1, $s2) !== [];
        };

        // Evaluate key edges (external vs household)
        foreach ($keyEdges as $ke) {
            $o = $ke['owner'];
            $h = $ke['holder'];
            if ($sameHousehold($o, $h)) {
                continue;
            }
            $stats[$o]['externalKeys']++;
            $stats[$h]['externalKeys']++;
            $isBuddy = isset($buddySet["{$o}:{$h}"]);
            $recentKey = strtotime($ke['at'] . ' UTC') >= $sinceSec;
            $eitherNew = ($regDays[$o] ?? 99) < 14 || ($regDays[$h] ?? 99) < 14;
            if (!$isBuddy || ($recentKey && $eitherNew)) {
                $stats[$o]['externalStrangerKeys']++;
                $stats[$h]['externalStrangerKeys']++;
            }
        }

        // Evaluate asymmetric gifts involving new accounts
        foreach ($giftEdges as $ge) {
            $f = $ge['from'];
            $t = $ge['to'];
            $n = $ge['n'];
            if ($n < 5 || !isset($stats[$f]) || !isset($stats[$t]) || $sameHousehold($f, $t)) {
                continue;
            }
            if (($regDays[$t] ?? 99) < 14 || ($levels[$t] ?? 99) <= 5) {
                $stats[$f]['giftsOutNew'] += $n;
            }
            if (($regDays[$f] ?? 99) < 14 || ($levels[$f] ?? 99) <= 5) {
                $stats[$t]['giftsInNew'] += $n;
            }
        }

        // Banned logins & banned subnet peers
        $bannedLogins = array_flip(AdminConsole::bannedLogins($db));
        if ($hasNet && $bannedLogins !== []) {
            $nt = $db->table(PlayerNet::TABLE);
            $bannedSubnets = [];
            $banLoginIds = array_keys($bannedLogins);
            foreach ($db->rows("SELECT DISTINCT subnet_hash FROM {$nt} WHERE login_id IN (?)", [$banLoginIds]) as $r) {
                $bannedSubnets[(string) $r['subnet_hash']] = true;
            }
            if ($bannedSubnets !== []) {
                foreach ($subnetsByUser as $uid => $list) {
                    $myLogin = $loginOf[$uid] ?? $uid;
                    if (isset($bannedLogins[$myLogin])) {
                        continue;
                    }
                    foreach ($list as $sh) {
                        if (isset($bannedSubnets[$sh])) {
                            $stats[$uid]['bannedNetPeer'] = true;
                            break;
                        }
                    }
                }
            }
        }

        // Standing reviews
        $reviews = [];
        if ($hasReviews) {
            foreach ($db->rows('SELECT * FROM ' . $db->table(self::REVIEWS) . ' WHERE user_id IN (?)', [$uids]) as $r) {
                $reviews[(int) $r['user_id']] = [
                    'status' => (string) $r['status'],
                    'note' => (string) $r['note'],
                    'by' => (string) $r['reviewed_by'],
                    'at' => SaveShape::time((string) $r['reviewed_at']),
                    'snoozeUntil' => $r['snooze_until'] === null ? null : SaveShape::time((string) $r['snooze_until']),
                ];
            }
        }

        // Active bans (with expiry) & restrictions
        $banRows = [];
        $nowDt = gmdate('Y-m-d H:i:s');
        foreach ($db->rows('SELECT user_id, reason, expires_at FROM ' . $db->table(AdminConsole::BANS) . ' WHERE expires_at IS NULL OR expires_at > ?', [$nowDt]) as $r) {
            $banRows[(int) $r['user_id']] = ['reason' => (string) $r['reason'], 'until' => $r['expires_at'] === null ? null : SaveShape::time((string) $r['expires_at'])];
        }
        $caps = Capabilities::fromDb($db);

        // 3. Score every candidate transparently
        $scored = [];
        $totals = ['scanned' => count($uids), 'high' => 0, 'medium' => 0, 'watch' => 0];
        $qLower = mb_strtolower($q);

        foreach ($uids as $uid) {
            $name = (string) ($names[$uid] ?? "#{$uid}");
            if ($exactUid !== null) {
                if ($uid !== $exactUid) {
                    continue;
                }
            } elseif ($qLower !== '' && !str_contains(mb_strtolower($name), $qLower) && (string) $uid !== $q) {
                continue;
            }
            $s = $stats[$uid];
            $lvl = $levels[$uid] ?? 1;
            $age = $regDays[$uid] ?? null;
            $pSec = $playSec[$uid] ?? 0;
            $pHours = round($pSec / 3600, 1);
            $pubTotal = $s['publicLines'] + $s['groupLines'] + $s['boardPosts'];
            $msgTotal = $s['imSent'] + $pubTotal;
            $imShare = $msgTotal > 0 ? (int) round(($s['imSent'] / $msgTotal) * 100) : 0;

            $signals = self::scoreSignals($s, $lvl, $age, $pSec, $pubTotal, $msgTotal, $imShare);
            $score = 0;
            foreach ($signals as $sig) {
                $score += $sig['points'];
            }
            $rev = $reviews[$uid] ?? null;
            $snoozed = $rev !== null && $rev['status'] === 'reviewed' && $rev['snoozeUntil'] !== null && strtotime($rev['snoozeUntil']) > time();
            $trusted = $rev !== null && $rev['status'] === 'trusted';
            $watching = $rev !== null && $rev['status'] === 'watch';
            if ($trusted) {
                $score = 0;
            }
            $tier = $score >= 45 ? 'high' : ($score >= 20 ? 'medium' : ($score > 0 ? 'low' : 'clean'));

            if ($tier === 'high') {
                $totals['high']++;
            } elseif ($tier === 'medium') {
                $totals['medium']++;
            }
            if ($watching) {
                $totals['watch']++;
            }

            if ($q === '' && $exactUid === null) {
                if ($filter === 'unreviewed' && ($snoozed || $trusted || ($score === 0 && !$watching))) {
                    continue;
                }
                if ($filter === 'watch' && !$watching) {
                    continue;
                }
                if ($filter === 'flagged' && $score < 20 && !$watching) {
                    continue;
                }
                if ($filter === 'all' && $score === 0 && !$watching && $s['knocksTotal'] === 0 && $s['externalKeys'] === 0 && $s['blocksReceived'] === 0) {
                    continue;
                }
            }

            $loginId = $loginOf[$uid] ?? $uid;
            $scored[] = [
                'player' => [
                    'id' => $uid,
                    'name' => $name,
                    'level' => $lvl,
                    'accountDays' => $age,
                    'newAccount' => $age !== null && $age < ModReports::NEW_ACCOUNT_DAYS,
                    'admin' => $caps->can($uid, 'manage_options'),
                    'region' => $regionByUser[$uid] ?? '',
                    'lastActive' => $saveAges[$uid] ?? null,
                ],
                'score' => $score,
                'tier' => $tier,
                'signals' => $signals,
                'stats' => [
                    'playHours' => $pHours,
                    'imSent' => $s['imSent'],
                    'imPartners' => $s['imPartners'],
                    'imOneSided' => $s['imOneSided'],
                    'publicTotal' => $pubTotal,
                    'imShare' => $imShare,
                    'knocksTotal' => $s['knocksTotal'],
                    'knocksPush' => $s['knocksPush'],
                    'knocksOwners' => $s['knocksOwners'],
                    'keysGiven' => $s['keysGiven'],
                    'keysHeld' => $s['keysHeld'],
                    'externalKeys' => $s['externalKeys'],
                    'externalStrangerKeys' => $s['externalStrangerKeys'],
                    'blocksReceived' => $s['blocksReceived'],
                    'openFlags' => $s['openFlags'],
                    'playerReports' => $s['playerReports'],
                ],
                'review' => $rev,
                'snoozed' => $snoozed,
                'ban' => $banRows[$loginId] ?? $banRows[$uid] ?? null,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            $aw = ($a['review']['status'] ?? '') === 'watch' ? 1 : 0;
            $bw = ($b['review']['status'] ?? '') === 'watch' ? 1 : 0;
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($aw !== $bw) {
                return $bw <=> $aw;
            }
            return $b['stats']['knocksTotal'] <=> $a['stats']['knocksTotal'];
        });

        return [
            'days' => $days,
            'filter' => $filter,
            'players' => array_slice($scored, 0, $limit),
            'totals' => $totals,
        ];
    }

    /**
     * Pure transparent signal scoring from per-player counts.
     *
     * @param array<string, mixed> $s
     * @return list<array{key: string, label: string, points: int, summary: string}>
     */
    public static function scoreSignals(array $s, int $level, ?int $accountDays, int $playSeconds, int $pubTotal, int $msgTotal, int $imShare): array
    {
        $out = [];
        // 1. Door knocking persistence & pushing past cooldown / locked / blocked doors
        if ($s['knocksPush'] > 0) {
            $pts = min(35, $s['knocksPush'] * 10);
            $out[] = ['key' => 'door_knock_push', 'label' => 'Pushed past door limits', 'points' => $pts, 'summary' => "{$s['knocksPush']} knocks hit cooldown, locked, or blocked doors"];
        }
        if ($s['knocksTotal'] >= 6 && $s['knocksAllow'] <= 1) {
            $pts = $s['knocksTotal'] >= 12 ? 20 : 12;
            $out[] = ['key' => 'door_knock_volume', 'label' => 'Heavy door knocking', 'points' => $pts, 'summary' => "{$s['knocksTotal']} knocks across {$s['knocksOwners']} owners ({$s['knocksAllow']} let in, {$s['knocksDenied']} denied/ignored)"];
        }

        // 2. House / apartment keys shared with external strangers (non-household)
        if ($s['externalStrangerKeys'] > 0) {
            $pts = min(30, $s['externalStrangerKeys'] * 12);
            $out[] = ['key' => 'stranger_keys', 'label' => 'Keys with external strangers', 'points' => $pts, 'summary' => "{$s['externalStrangerKeys']} external non-buddy/new-account house or apt keys ({$s['keysGiven']} given, {$s['keysHeld']} held)"];
        } elseif ($s['externalKeys'] >= 4) {
            $pts = min(15, ($s['externalKeys'] - 2) * 4);
            $out[] = ['key' => 'many_external_keys', 'label' => 'Many external keys', 'points' => $pts, 'summary' => "{$s['externalKeys']} keys with accounts outside their household"];
        }

        // 3. Private IM dominance vs public community spaces
        if ($s['imSent'] >= 15 && $imShare >= 75 && $pubTotal < 5) {
            $pts = 15 + ($s['imOneSided'] >= 2 ? 12 : ($s['imOneSided'] === 1 ? 6 : 0)) + ($s['imNonBuddyPartners'] >= 4 ? 10 : 0);
            $out[] = ['key' => 'im_dominance', 'label' => 'Private IM heavy', 'points' => min(35, $pts), 'summary' => "{$imShare}% private IMs ({$s['imSent']} IMs to {$s['imPartners']} players vs {$pubTotal} public lines" . ($s['imOneSided'] > 0 ? ", {$s['imOneSided']} one-sided" : '') . ')'];
        } elseif ($s['imOneSided'] >= 2) {
            $out[] = ['key' => 'im_one_sided', 'label' => 'One-sided IMs', 'points' => min(20, $s['imOneSided'] * 8), 'summary' => "{$s['imOneSided']} IM threads with 5+ messages sent and 0-1 replies"];
        }

        // 4. Playtime & progression vs social messaging ratio
        $playHours = $playSeconds / 3600;
        if ($msgTotal >= 20 && ($level <= 4 || $playSeconds < 1800)) {
            $hStr = number_format($playHours, 1);
            $out[] = ['key' => 'play_vs_social', 'label' => 'Low gameplay vs messaging', 'points' => 15, 'summary' => "Level {$level}, {$hStr} h played vs {$msgTotal} messages ({$s['imSent']} IMs)"];
        } elseif ($playHours >= 0.5 && $level <= 8 && ($msgTotal / $playHours) >= 40) {
            $rate = (int) round($msgTotal / $playHours);
            $out[] = ['key' => 'high_msg_rate', 'label' => 'High messaging pace', 'points' => 10, 'summary' => "~{$rate} messages/hour at level {$level}"];
        }

        // 5. Blocks received (catches quiet 1-2 person friction)
        if ($s['blocksReceived'] > 0) {
            $pts = $s['blocksReceived'] >= 3 ? 40 : ($s['blocksReceived'] === 2 ? 28 : 15);
            $out[] = ['key' => 'blocks_received', 'label' => 'Blocked by players', 'points' => $pts, 'summary' => "Blocked by {$s['blocksReceived']} player" . ($s['blocksReceived'] === 1 ? '' : 's') . ' in window'];
        }

        // 6. Player reports & open automated flags
        if ($s['playerReports'] > 0 || $s['openFlags'] > 0) {
            $pts = min(45, $s['playerReports'] * 20 + $s['openFlags'] * 15);
            $bits = [];
            if ($s['playerReports'] > 0) {
                $bits[] = "{$s['playerReports']} player report" . ($s['playerReports'] === 1 ? '' : 's');
            }
            if ($s['openFlags'] > 0) {
                $bits[] = "{$s['openFlags']} open flag" . ($s['openFlags'] === 1 ? '' : 's');
            }
            $out[] = ['key' => 'reports_and_flags', 'label' => 'Reports & flags', 'points' => $pts, 'summary' => implode(', ', $bits)];
        }

        // 7. Asymmetric gifting to/from new accounts outside household
        if ($s['giftsOutNew'] >= 5 || $s['giftsInNew'] >= 5) {
            $out[] = ['key' => 'gift_asymmetry', 'label' => 'Heavy gifting with new accounts', 'points' => 10, 'summary' => "{$s['giftsOutNew']} gifts to new accounts, {$s['giftsInNew']} from new accounts"];
        }

        // 8. Network peer linked to a banned login
        if (!empty($s['bannedNetPeer'])) {
            $out[] = ['key' => 'banned_net_peer', 'label' => 'Shares network with banned account', 'points' => 25, 'summary' => 'Seen on the same /24 subnet hash as a currently banned login'];
        }

        return $out;
    }

    /**
     * Deep single-player behavioral audit report (zero IM text ever read).
     *
     * @return array<string, mixed>|null
     */
    public static function detail(Db $db, int $uid, int $days = self::DEFAULT_DAYS): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $days = max(1, min(self::MAX_DAYS, $days));
        $sinceSec = time() - $days * 86400;
        $sinceDt = gmdate('Y-m-d H:i:s', $sinceSec);
        $sinceMs = $sinceSec * 1000;

        $users = $db->table('users');
        $uRow = $db->row("SELECT ID, user_registered FROM {$users} WHERE ID = ?", [$uid]);
        if ($uRow === null) {
            return null;
        }

        $overview = self::overview($db, $days, 'all', '', 1, $uid);
        $summary = $overview['players'][0] ?? null;

        $loginsObj = new Logins($db);
        $loginId = $loginsObj->loginOf($uid);
        $loginMeta = Moderation::loginOut($db, $uid);
        $names = (new Characters($db))->namesOf([$uid]);
        $accountDays = max(0, (int) floor((time() - (int) strtotime((string) $uRow['user_registered'] . ' UTC')) / 86400));

        // Playtime & save stats
        $playSec = (int) ($db->value('SELECT meta_value FROM ' . $db->table('usermeta') . ' WHERE user_id = ? AND meta_key = ?', [$uid, PlayTime::META]) ?? 0);
        $saveRow = $db->row('SELECT s.version, s.updated_at, ' . Profiles::storedLevelSql('s') . ' AS level FROM ' . $db->table(MultiplayerSave::TABLE) . ' s WHERE s.user_id = ?', [$uid]);
        $level = $saveRow && $saveRow['level'] !== null ? max(1, (int) $saveRow['level']) : 1;

        // Public chat breakdown (channels, groups, boards)
        $chatTable = $db->table(ChatHistory::LINES);
        $chatByRoom = $db->rows("SELECT room, COUNT(*) AS n FROM {$chatTable} WHERE author_id = ? AND at_ms >= ? AND deleted_ms = 0 AND " . BuddyChats::notThese() . ' GROUP BY room ORDER BY n DESC LIMIT 20', [$uid, $sinceMs]);
        $boardPosts = (int) ($db->value('SELECT COUNT(*) FROM ' . $db->table(Community::POSTS) . " WHERE author_id = ? AND created_at >= ? AND status = 'shown'", [$uid, $sinceDt]) ?? 0);

        // IM partner metadata (content-free counts & timestamps via ChatHistory; never reads IM text)
        $imRows = ChatHistory::imPlayerPairCounts($db, $uid, $sinceMs);
        $imPartnerMap = [];
        foreach ($imRows as $r) {
            $other = (int) $r['a_id'] === $uid ? (int) $r['b_id'] : (int) $r['a_id'];
            $imPartnerMap[$other] ??= ['id' => $other, 'sentByPlayer' => 0, 'sentByOther' => 0, 'lastAt' => 0];
            if ((int) $r['from_id'] === $uid) {
                $imPartnerMap[$other]['sentByPlayer'] += (int) $r['n'];
            } else {
                $imPartnerMap[$other]['sentByOther'] += (int) $r['n'];
            }
            $imPartnerMap[$other]['lastAt'] = max($imPartnerMap[$other]['lastAt'], (int) $r['last_at']);
        }

        // Door knocks by owner
        $knocksByOwner = [];
        $knockTotals = ['total' => 0, 'sent' => 0, 'allow' => 0, 'deny' => 0, 'timeout' => 0, 'cooldown' => 0, 'locked' => 0, 'blocked' => 0, 'away' => 0, 'offline' => 0];
        if (self::hasTable($db, ChatHistory::KNOCKS)) {
            $kt = $db->table(ChatHistory::KNOCKS);
            foreach ($db->rows(
                "SELECT owner_id, place, outcome, COUNT(*) AS n, MAX(at_ms) AS last_at FROM {$kt} WHERE knocker_id = ? AND at_ms >= ? GROUP BY owner_id, place, outcome",
                [$uid, $sinceMs]
            ) as $r) {
                $o = (int) $r['owner_id'];
                $out = (string) $r['outcome'];
                $n = (int) $r['n'];
                $knockTotals['total'] += $n;
                if (isset($knockTotals[$out])) {
                    $knockTotals[$out] += $n;
                }
                $key = "{$o}:{$r['place']}";
                $knocksByOwner[$key] ??= ['ownerId' => $o, 'place' => (string) $r['place'], 'total' => 0, 'sent' => 0, 'allow' => 0, 'deny' => 0, 'timeout' => 0, 'cooldown' => 0, 'locked' => 0, 'blocked' => 0, 'away' => 0, 'offline' => 0, 'lastAt' => 0];
                $knocksByOwner[$key]['total'] += $n;
                if (isset($knocksByOwner[$key][$out])) {
                    $knocksByOwner[$key][$out] += $n;
                }
                $knocksByOwner[$key]['lastAt'] = max($knocksByOwner[$key]['lastAt'], (int) $r['last_at']);
            }
        }

        // Keys given & held
        $homeKeys = $db->table(Neighbours::HOME_KEYS);
        $houseKeys = $db->table(Neighbours::KEYS);
        $aptKeys = $db->table(Neighbours::APT_KEYS);
        $keysGiven = $db->rows("SELECT holder_id AS other_id, granted_at, 'house' AS place FROM {$houseKeys} WHERE owner_id = ? UNION ALL SELECT holder_id AS other_id, granted_at, 'apartment' AS place FROM {$aptKeys} WHERE owner_id = ? UNION ALL SELECT holder_id AS other_id, granted_at, place FROM {$homeKeys} WHERE owner_id = ? ORDER BY granted_at DESC", [$uid, $uid, $uid]);
        $keysHeld = $db->rows("SELECT owner_id AS other_id, granted_at, 'house' AS place FROM {$houseKeys} WHERE holder_id = ? UNION ALL SELECT owner_id AS other_id, granted_at, 'apartment' AS place FROM {$aptKeys} WHERE holder_id = ? UNION ALL SELECT owner_id AS other_id, granted_at, place FROM {$homeKeys} WHERE holder_id = ? ORDER BY granted_at DESC", [$uid, $uid, $uid]);

        // Blocks received & given
        $ignores = $db->table(Buddies::IGNORES);
        $blockedBy = $db->rows("SELECT user_id AS other_id, added_at FROM {$ignores} WHERE ignored_id = ? ORDER BY added_at DESC LIMIT 50", [$uid]);
        $blocking = $db->rows("SELECT ignored_id AS other_id, added_at FROM {$ignores} WHERE user_id = ? ORDER BY added_at DESC LIMIT 50", [$uid]);

        // Gifts & parcels counterparties
        $giftsT = $db->table(LedgerGift::TABLE);
        $parcelsT = $db->table(ButlerParcels::TABLE);
        $giftMap = [];
        foreach ($db->rows("SELECT from_id, to_id, COUNT(*) AS n FROM {$giftsT} WHERE (from_id = ? OR to_id = ?) AND created_at >= ? GROUP BY from_id, to_id", [$uid, $uid, $sinceDt]) as $r) {
            $other = (int) $r['from_id'] === $uid ? (int) $r['to_id'] : (int) $r['from_id'];
            $giftMap[$other] ??= ['id' => $other, 'sent' => 0, 'recv' => 0];
            if ((int) $r['from_id'] === $uid) {
                $giftMap[$other]['sent'] += (int) $r['n'];
            } else {
                $giftMap[$other]['recv'] += (int) $r['n'];
            }
        }
        foreach ($db->rows("SELECT from_id, owner_id AS to_id, COUNT(*) AS n FROM {$parcelsT} WHERE (from_id = ? OR owner_id = ?) AND created_at >= ? GROUP BY from_id, owner_id", [$uid, $uid, $sinceDt]) as $r) {
            $other = (int) $r['from_id'] === $uid ? (int) $r['to_id'] : (int) $r['from_id'];
            $giftMap[$other] ??= ['id' => $other, 'sent' => 0, 'recv' => 0];
            if ((int) $r['from_id'] === $uid) {
                $giftMap[$other]['sent'] += (int) $r['n'];
            } else {
                $giftMap[$other]['recv'] += (int) $r['n'];
            }
        }

        // Network peers (same /24 subnet hash)
        $netPeers = PlayerNet::peersOf($db, $uid, $loginId, 90);

        // Collect all referenced player IDs to resolve names, buddies, and household status in one pass
        $otherIds = array_values(array_unique(array_filter(array_merge(
            [$uid],
            array_keys($imPartnerMap),
            array_map(static fn (array $r): int => (int) $r['ownerId'], array_values($knocksByOwner)),
            array_map(static fn (array $r): int => (int) $r['other_id'], $keysGiven),
            array_map(static fn (array $r): int => (int) $r['other_id'], $keysHeld),
            array_map(static fn (array $r): int => (int) $r['other_id'], $blockedBy),
            array_map(static fn (array $r): int => (int) $r['other_id'], $blocking),
            array_keys($giftMap),
            array_map(static fn (array $r): int => (int) $r['id'], $netPeers)
        ))));
        $allNames = (new Characters($db))->namesOf($otherIds);
        $allLogins = $loginsObj->loginsOf($otherIds);
        $netInfo = PlayerNet::subnetsFor($db, $otherIds, 90);
        $mySubnets = $netInfo['byUser'][$uid] ?? [];
        $isHousehold = static function (int $other) use ($loginId, $allLogins, $mySubnets, $netInfo): bool {
            if (($allLogins[$other] ?? $other) === $loginId) {
                return true;
            }
            $os = $netInfo['byUser'][$other] ?? [];
            return $mySubnets !== [] && $os !== [] && array_intersect($mySubnets, $os) !== [];
        };

        $myBuddies = [];
        foreach ($db->rows('SELECT buddy_id AS id FROM ' . $db->table(Buddies::TABLE) . ' WHERE user_id = ? UNION SELECT user_id AS id FROM ' . $db->table(Buddies::TABLE) . ' WHERE buddy_id = ?', [$uid, $uid]) as $r) {
            $myBuddies[(int) $r['id']] = true;
        }
        $bannedLogins = array_flip(AdminConsole::bannedLogins($db));

        $imPartnersOut = array_values($imPartnerMap);
        usort($imPartnersOut, static fn (array $a, array $b): int => ($b['sentByPlayer'] + $b['sentByOther']) <=> ($a['sentByPlayer'] + $a['sentByOther']));
        $imPartnersOut = array_map(static fn (array $p): array => [
            'with' => ['id' => $p['id'], 'name' => (string) ($allNames[$p['id']] ?? "#{$p['id']}")],
            'sentByPlayer' => $p['sentByPlayer'],
            'sentByOther' => $p['sentByOther'],
            'isBuddy' => isset($myBuddies[$p['id']]),
            'sameHousehold' => $isHousehold($p['id']),
            'lastAt' => $p['lastAt'] > 0 ? gmdate('c', intdiv($p['lastAt'], 1000)) : null,
        ], array_slice($imPartnersOut, 0, 25));

        $knocksOut = array_values($knocksByOwner);
        usort($knocksOut, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);
        $knocksOut = array_map(static fn (array $k): array => [
            'owner' => ['id' => $k['ownerId'], 'name' => (string) ($allNames[$k['ownerId']] ?? "#{$k['ownerId']}")],
            'place' => $k['place'],
            'total' => $k['total'],
            'sent' => $k['sent'],
            'allow' => $k['allow'],
            'deny' => $k['deny'],
            'timeout' => $k['timeout'],
            'cooldown' => $k['cooldown'],
            'locked' => $k['locked'],
            'blocked' => $k['blocked'],
            'away' => $k['away'],
            'offline' => $k['offline'],
            'sameHousehold' => $isHousehold($k['ownerId']),
            'lastAt' => $k['lastAt'] > 0 ? gmdate('c', intdiv($k['lastAt'], 1000)) : null,
        ], array_slice($knocksOut, 0, 25));

        $formatKey = static fn (array $r): array => [
            'player' => ['id' => (int) $r['other_id'], 'name' => (string) ($allNames[(int) $r['other_id']] ?? "#{$r['other_id']}")],
            'place' => (string) $r['place'],
            'grantedAt' => SaveShape::time((string) $r['granted_at']),
            'isBuddy' => isset($myBuddies[(int) $r['other_id']]),
            'sameHousehold' => $isHousehold((int) $r['other_id']),
            'region' => $netInfo['regionByUser'][(int) $r['other_id']] ?? '',
        ];

        $giftsOut = array_values($giftMap);
        usort($giftsOut, static fn (array $a, array $b): int => ($b['sent'] + $b['recv']) <=> ($a['sent'] + $a['recv']));
        $giftsOut = array_map(static fn (array $g): array => [
            'with' => ['id' => $g['id'], 'name' => (string) ($allNames[$g['id']] ?? "#{$g['id']}")],
            'sent' => $g['sent'],
            'recv' => $g['recv'],
            'sameHousehold' => $isHousehold($g['id']),
        ], array_slice($giftsOut, 0, 15));

        // Open & recent flags, player reports, restrictions, recent mod actions
        $flags = ModReports::out($db, $db->rows('SELECT * FROM ' . $db->table(ModReports::TABLE) . ' WHERE reported_id = ? ORDER BY id DESC LIMIT 20', [$uid]));
        $pReps = array_map(static fn (array $r): array => [
            'ticketId' => (int) $r['ticket_id'],
            'reporterId' => (int) $r['reporter_id'],
            'at' => SaveShape::time((string) $r['created_at']),
        ], $db->rows('SELECT ticket_id, reporter_id, created_at FROM ' . $db->table(PlayerReports::TABLE) . ' WHERE reported_id = ? ORDER BY id DESC LIMIT 20', [$uid]));
        $activeRestrictions = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'kind' => (string) $r['kind'],
            'scope' => (string) $r['scope'],
            'reason' => (string) $r['reason'],
            'until' => $r['expires_at'] === null ? null : SaveShape::time((string) $r['expires_at']),
        ], $db->rows('SELECT id, kind, scope, reason, expires_at FROM ' . $db->table(Moderation::RESTRICTIONS) . ' WHERE user_id IN (?) AND lifted_at IS NULL AND (expires_at IS NULL OR expires_at > ?) ORDER BY id DESC', [$loginsObj->siblings($uid), gmdate('Y-m-d H:i:s')]));

        $review = null;
        if (self::hasTable($db, self::REVIEWS)) {
            $rv = $db->row('SELECT * FROM ' . $db->table(self::REVIEWS) . ' WHERE user_id = ?', [$uid]);
            if ($rv !== null) {
                $review = [
                    'status' => (string) $rv['status'],
                    'note' => (string) $rv['note'],
                    'by' => (string) $rv['reviewed_by'],
                    'at' => SaveShape::time((string) $rv['reviewed_at']),
                    'snoozeUntil' => $rv['snooze_until'] === null ? null : SaveShape::time((string) $rv['snooze_until']),
                ];
            }
        }

        return [
            'days' => $days,
            'player' => [
                'id' => $uid,
                'name' => (string) ($names[$uid] ?? "#{$uid}"),
                'level' => $level,
                'accountDays' => $accountDays,
                'newAccount' => $accountDays < ModReports::NEW_ACCOUNT_DAYS,
                'playSeconds' => $playSec,
                'playHours' => round($playSec / 3600, 1),
                'saveVersion' => $saveRow ? (int) $saveRow['version'] : 0,
                'lastActive' => $saveRow ? SaveShape::time((string) $saveRow['updated_at']) : null,
                'region' => $netInfo['regionByUser'][$uid] ?? '',
                'admin' => Capabilities::fromDb($db)->can($uid, 'manage_options'),
                'login' => $loginMeta,
            ],
            'score' => $summary['score'] ?? 0,
            'tier' => $summary['tier'] ?? 'clean',
            'signals' => $summary['signals'] ?? [],
            'stats' => $summary['stats'] ?? null,
            'ban' => AdminConsole::banned($db, $uid),
            'safetyHold' => Moderation::activeHold($db, $uid),
            'restrictions' => $activeRestrictions,
            'publicChat' => [
                'byRoom' => array_map(static fn (array $r): array => ['room' => (string) $r['room'], 'count' => (int) $r['n']], $chatByRoom),
                'boardPosts' => $boardPosts,
            ],
            'imPartners' => $imPartnersOut,
            'knocks' => ['totals' => $knockTotals, 'byOwner' => $knocksOut],
            'keys' => [
                'given' => array_map($formatKey, $keysGiven),
                'held' => array_map($formatKey, $keysHeld),
            ],
            'blocks' => [
                'blockedBy' => array_map(static fn (array $r): array => ['player' => ['id' => (int) $r['other_id'], 'name' => (string) ($allNames[(int) $r['other_id']] ?? "#{$r['other_id']}")], 'at' => SaveShape::time((string) $r['added_at'])], $blockedBy),
                'blocking' => array_map(static fn (array $r): array => ['player' => ['id' => (int) $r['other_id'], 'name' => (string) ($allNames[(int) $r['other_id']] ?? "#{$r['other_id']}")], 'at' => SaveShape::time((string) $r['added_at'])], $blocking),
            ],
            'gifts' => $giftsOut,
            'network' => [
                'region' => $netInfo['regionByUser'][$uid] ?? '',
                'subnetCount' => count($mySubnets),
                'peers' => array_map(static fn (array $p): array => [
                    'player' => ['id' => $p['id'], 'name' => (string) ($allNames[$p['id']] ?? "#{$p['id']}")],
                    'loginId' => $p['loginId'],
                    'sameLogin' => $p['sameLogin'],
                    'region' => $p['region'],
                    'lastSeen' => $p['lastSeen'],
                    'banned' => isset($bannedLogins[$p['loginId']]),
                ], $netPeers),
            ],
            'flags' => $flags,
            'playerReports' => $pReps,
            'review' => $review,
        ];
    }

    /** Records or updates a moderator's review status & note on a player. */
    public static function saveReview(Db $db, int $uid, string $status, string $note, string $by, int $snoozeDays = 0): array
    {
        $t = $db->table(self::REVIEWS);
        $now = gmdate('Y-m-d H:i:s');
        $snooze = $status === 'reviewed' && $snoozeDays > 0 ? gmdate('Y-m-d H:i:s', time() + $snoozeDays * 86400) : null;
        $db->execute(
            "INSERT INTO {$t} (user_id, status, note, reviewed_by, reviewed_at, snooze_until) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), note = VALUES(note), reviewed_by = VALUES(reviewed_by), reviewed_at = VALUES(reviewed_at), snooze_until = VALUES(snooze_until)",
            [$uid, $status, ModReports::note($note), mb_substr($by, 0, 80), $now, $snooze]
        );
        return [
            'status' => $status,
            'note' => ModReports::note($note),
            'by' => mb_substr($by, 0, 80),
            'at' => SaveShape::time($now),
            'snoozeUntil' => $snooze === null ? null : SaveShape::time($snooze),
        ];
    }
}
