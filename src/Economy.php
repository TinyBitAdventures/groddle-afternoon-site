<?php

declare(strict_types=1);

namespace Groddle\Minn;

/**
 * The economy table the ledger checks against (data/economy.json, written
 * by the game repo's tools/build-economy.mjs, do not edit it by hand): for
 * each tradeable class its unit value (round(0.9 * base_cost), the best
 * haggled vendor price, else the fallback), its names, a tool's points
 * capacity, the kind of words a copy carries (tag, with the rules in tags:
 * CopyTags) and its gate (credit: nothing in the remake grants it; capped:
 * only drop tables do, so a write gains at most cap a day); the transforms
 * a write's losses may explain (recipes, Cubimal boxes, artifact assembly,
 * garden seeds; w: timed, the output comes in a later write, G905);
 * and the rewards credited once per character (quests, badges, level-ups,
 * imagination cards). Plain PHP, no engine calls, so tests can load it on
 * its own.
 */
final class Economy
{
    /** @var array<string, array{v: int|float, n?: string, p?: string, pts?: int, g?: string}> */
    private array $items;

    private int $fallback;

    /** @var list<array{s: string, i: array<string,int>, o: array<string,int>, r?: int, w?: int}> */
    private array $transforms;

    /** @var array<string, list<int>> output class -> transform indexes */
    private ?array $producing = null;

    private array $credits;

    /** @var array<string, true>|null classes a timed transform takes */
    private ?array $timedInputs = null;

    /** @var array<string, true>|null classes a timed garden:* transform takes */
    private ?array $gardenSeeds = null;

    /** @var array<string, mixed> the rules for a copy's words, by kind (CopyTags) */
    private array $tags;

    private static ?self $shared = null;

    /** @param array{items?: array, fallback?: int} $table */
    public function __construct(array $table)
    {
        $this->items = is_array($table['items'] ?? null) ? $table['items'] : [];
        $this->fallback = max(1, (int) ($table['fallback'] ?? 1000));
        $this->transforms = is_array($table['transforms'] ?? null) ? array_values(array_filter($table['transforms'], static fn ($t) => is_array($t) && is_array($t['i'] ?? null) && is_array($t['o'] ?? null))) : [];
        $this->credits = is_array($table['credits'] ?? null) ? $table['credits'] : [];
        $this->tags = is_array($table['tags'] ?? null) ? $table['tags'] : [];
    }

    /**
     * The site's table, cached per worker process and backed by APCu or an OPcache-compiled PHP array
     * file keyed on file path, mtime and size so PHP-FPM / FrankenPHP requests skip re-parsing the
     * ~120 KB JSON blob while still picking up any file change immediately.
     */
    public static function shared(): self
    {
        if (self::$shared !== null) {
            return self::$shared;
        }
        $file = dirname(__DIR__) . '/data/economy.json';
        $table = self::loadTable($file);
        self::$shared = new self($table);
        return self::$shared;
    }

    /** Loads and caches the decoded economy.json array via APCu or an OPcache-friendly compiled PHP file. */
    private static function loadTable(string $file): array
    {
        $stat = @stat($file);
        if (!is_array($stat)) {
            return [];
        }
        $real = realpath($file) ?: $file;
        $key = hash('sha256', $real . ':' . $stat['mtime'] . ':' . $stat['size']);

        if (function_exists('apcu_fetch') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOL)) {
            $apcuKey = 'groddle_economy_' . substr($key, 0, 24);
            $hit = false;
            $cached = apcu_fetch($apcuKey, $hit);
            if ($hit && is_array($cached)) {
                return $cached;
            }
            $decoded = json_decode((string) file_get_contents($file), true);
            $table = is_array($decoded) ? $decoded : [];
            if ($table !== []) {
                @apcu_store($apcuKey, $table, 3600);
            }
            return $table;
        }

        $tmpDir = rtrim(sys_get_temp_dir(), '/\\');
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        $cacheFile = $tmpDir . '/groddle-economy-' . $uid . '-' . substr($key, 0, 16) . '.php';
        if (is_file($cacheFile) && @fileowner($cacheFile) === $uid) {
            $loaded = @include $cacheFile;
            if (is_array($loaded)) {
                return $loaded;
            }
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        $table = is_array($decoded) ? $decoded : [];
        if ($table !== [] && is_dir($tmpDir) && is_writable($tmpDir)) {
            $tmp = $cacheFile . '.' . getmypid() . '.' . bin2hex(random_bytes(4));
            $php = "<?php\nreturn " . var_export($table, true) . ";\n";
            if (@file_put_contents($tmp, $php, LOCK_EX) !== false) {
                @chmod($tmp, 0600);
                if (!@rename($tmp, $cacheFile)) {
                    @unlink($tmp);
                }
            }
        }
        return $table;
    }

    /** Whether a class may change hands (and so lives in the ledger). */
    public function tradeable(string $class): bool
    {
        return isset($this->items[$class]);
    }

    /** The value of one, in currants (a currant is 1). */
    public function value(string $class): float
    {
        $v = (float) ($this->items[$class]['v'] ?? $this->fallback);
        return $v > 0 ? $v : (float) $this->fallback;
    }

    /** C2: max vendor sell value of one, in currants (0 when vendors never buy it). */
    public function sellValue(string $class): float
    {
        $row = $this->items[$class] ?? null;
        if (is_array($row) && array_key_exists('sv', $row)) {
            return max(0.0, (float) $row['sv']);
        }
        if (str_starts_with($class, 'emblem_') || str_starts_with($class, 'icon_')) {
            return 0.0;
        }
        return $this->value($class);
    }

    /** Only an exact credit (a trade receipt) may add this class. */
    public function creditOnly(string $class): bool
    {
        return ($this->items[$class]['g'] ?? '') === 'credit';
    }

    /** I699: the quest a player finishes before a vendor sells them this class ('' for none). */
    public function needsQuest(string $class): string
    {
        return (string) ($this->items[$class]['q'] ?? '');
    }

    /** Gains of this class a day, when only drop tables grant it (0: not capped). */
    public function cap(string $class): int
    {
        return ($this->items[$class]['g'] ?? '') === 'capped' ? max(1, (int) ($this->items[$class]['cap'] ?? 1)) : 0;
    }

    /**
     * G905 (#438): gains of this class a day that may stand or wait through the budget: a capped class's
     * cap, else dcap (the Gameshow Ticket a drop table gives, beyond the donations G895 credits); 0 for
     * none.
     */
    public function dayCap(string $class): int
    {
        return $this->cap($class) ?: max(0, (int) ($this->items[$class]['dcap'] ?? 0));
    }

    /**
     * G905: a drop table gives this class as well as an ordinary source (d 1: a quest's Musicblock, a
     * vendor's Plank, a mined gem), so a gain the budget is short for waits as a capped one does.
     */
    public function drop(string $class): bool
    {
        return !empty($this->items[$class]['d']) || $this->cap($class) > 0;
    }

    /**
     * The transforms that make this class, in the table's order.
     *
     * @return list<array{s: string, i: array<string,int>, o: array<string,int>, r?: int}>
     */
    public function producing(string $class): array
    {
        if ($this->producing === null) {
            $this->producing = [];
            foreach ($this->transforms as $n => $t) {
                foreach (array_keys($t['o']) as $c) {
                    $this->producing[(string) $c][] = $n;
                }
            }
        }
        return array_map(fn (int $n) => $this->transforms[$n], $this->producing[$class] ?? []);
    }

    /**
     * G905: whether a timed transform (w: a machine's recipe, a garden seed's crop) takes this class,
     * so a write's loss of it may wait in the ledger's pool for the output a later write shows.
     */
    public function timedInput(string $class): bool
    {
        if ($this->timedInputs === null) {
            $this->timedInputs = [];
            foreach ($this->transforms as $t) {
                if (!empty($t['w'])) {
                    foreach (array_keys($t['i']) as $c) {
                        $this->timedInputs[(string) $c] = true;
                    }
                }
            }
        }
        return isset($this->timedInputs[$class]);
    }

    /** C2: whether a timed garden:* transform takes this class as input. */
    public function gardenSeed(string $class): bool
    {
        if ($this->gardenSeeds === null) {
            $this->gardenSeeds = [];
            foreach ($this->transforms as $t) {
                if (!empty($t['w']) && str_starts_with((string) ($t['s'] ?? ''), 'garden:')) {
                    foreach (array_keys($t['i']) as $c) {
                        $this->gardenSeeds[(string) $c] = true;
                    }
                }
            }
        }
        return isset($this->gardenSeeds[$class]);
    }

    /** G905: whether a timed transform (w) makes this class (a machine's output, a garden's crop). */
    public function timedOutput(string $class): bool
    {
        foreach ($this->producing($class) as $t) {
            if (!empty($t['w'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * G895: the classes artifact assembly takes (the pieces and beads of the "artifact:" and
     * "necklace:" transforms, js/artifacts.js), sorted.
     *
     * @return list<string>
     */
    public function assemblyInputs(): array
    {
        $out = [];
        foreach ($this->transforms as $t) {
            if (str_starts_with((string) ($t['s'] ?? ''), 'artifact:') || str_starts_with((string) ($t['s'] ?? ''), 'necklace:')) {
                foreach (array_keys($t['i']) as $c) {
                    $out[(string) $c] = true;
                }
            }
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /**
     * One part of the credit table: quests, badges, levels, cards (maps),
     * xp (level thresholds), questBonus / badgeBonus (card -> bonus), buff.
     */
    public function credits(string $part): mixed
    {
        return $this->credits[$part] ?? null;
    }

    /** The kind of words a copy of this class carries (name, phrases, giant, still), '' for none. */
    public function tagKind(string $class): string
    {
        $k = $this->items[$class]['tag'] ?? '';
        return is_string($k) ? $k : '';
    }

    /**
     * Why a player keeps this class their own on shared ground, '' when it is shared like any other: a
     * note ('note'), a Still that works there ('works'). The game's list (js/drops-mp.js KEPT_OWN, its
     * shareReason), carried here as each class's "own" by tools/build-economy.mjs (report #670).
     */
    public function own(string $class): string
    {
        $k = $this->items[$class]['own'] ?? '';
        return is_string($k) ? $k : '';
    }

    /**
     * R64: a rare_item (antique_spigot.js 326-334 canPickup): off the shared ground only its owner, the
     * player who dropped it, takes it (LedgerDrop::give). The game's trade table's rare, carried here as
     * each class's "rare" by tools/build-economy.mjs.
     */
    public function rare(string $class): bool
    {
        return !empty($this->items[$class]['rare']);
    }

    /** The rules for a copy's words, by kind (CopyTags::clean). */
    public function tagRules(): array
    {
        return $this->tags;
    }

    /** The points a copy holds when new or full (a tool's wear, a potion's uses, a powder's charges, what a jar holds), 0 for a class whose copies keep none. */
    public function points(string $class): int
    {
        return (int) ($this->items[$class]['pts'] ?? 0);
    }

    /** "Cherry", "Cherries": the trade table's name for one or more of a class. */
    public function name(string $class, int $n): string
    {
        $row = $this->items[$class] ?? [];
        return $n === 1 ? ($row['n'] ?? $class) : ($row['p'] ?? $row['n'] ?? $class);
    }

    /** "3 Cherries", "1 Pick": the trade table's names. */
    public function label(string $class, int $n): string
    {
        return number_format($n) . ' ' . $this->name($class, $n);
    }
}
