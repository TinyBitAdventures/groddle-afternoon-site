<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Db;

/**
 * The Contribute page's money ledger in the database (Austin 2026-12-03: "move management of the ledger
 * income/expenses into the database so that we can update it without a deployment"). The source of truth
 * once the console's one-time import has run (AdminContribute import, from the deployed data.json, which the
 * game's tools/contribute/build-data.mjs writes from its ledger.json); before that, Contribute draws data.json.
 *
 * Four tables (minn.json):
 *   groddle_contribute_ledger  one row (id 1): the day the ledger starts, and when and by whom it was imported
 *   groddle_contribute_costs   each recurring cost: slug (data.json's id), name, every month or year, ends_on
 *                              (not charged on that day or after; null while it runs)
 *   groddle_contribute_prices  a cost's price history: from_on and cents, one row a change, never rewritten
 *   groddle_contribute_gifts   money in: given_on, a source label (where it came from, never who: no
 *                              sponsor's name is stored or shown) and cents
 *
 * load() hands Contribute the ledger in data.json's own shape (start, costs with `amounts` and `ends`, in),
 * so the page's arithmetic (Contribute::totals) is the one that reads data.json. The checks (startOf, gift,
 * cost, price, end) are pure: what an administrator may write, and why not.
 */
final class ContributeLedger
{
    public const BOOK = 'groddle_contribute_ledger';
    public const COSTS = 'groddle_contribute_costs';
    public const PRICES = 'groddle_contribute_prices';
    public const GIFTS = 'groddle_contribute_gifts';

    public const EVERY = ['month', 'year'];
    public const NAME_MAX = 120;
    public const SOURCE_MAX = 60;
    /** The largest amount one entry takes, in cents ($100,000): a typo guard. */
    public const CENTS_MAX = 10000000;

    public function __construct(private Db $db)
    {
    }

    /**
     * The ledger as data.json carries it, {start, costs: [{id, name, every, amounts: [{from, cents}], ends?}],
     * in: [{date, source, cents}]}, or null before the import (no ledger row, or no costs).
     */
    public function load(): ?array
    {
        $db = $this->db;
        $start = $db->value('SELECT start_on FROM ' . $db->table(self::BOOK) . ' WHERE id = 1');
        if (!is_string($start) || Contribute::date($start) === null) {
            return null;
        }
        $costs = $db->rows('SELECT id, slug, name, every, ends_on FROM ' . $db->table(self::COSTS) . ' ORDER BY id');
        if ($costs === []) {
            return null;
        }
        $prices = [];
        foreach ($db->rows('SELECT cost_id, from_on, cents FROM ' . $db->table(self::PRICES) . ' ORDER BY cost_id, from_on') as $p) {
            $prices[(int) $p['cost_id']][] = ['from' => (string) $p['from_on'], 'cents' => (int) $p['cents']];
        }
        $out = [];
        foreach ($costs as $c) {
            $amounts = $prices[(int) $c['id']] ?? [];
            if ($amounts === []) {
                continue;
            }
            $out[] = ['id' => (string) $c['slug'], 'name' => (string) $c['name'], 'every' => (string) $c['every'], 'amounts' => $amounts]
                + (is_string($c['ends_on'] ?? null) && $c['ends_on'] !== '' ? ['ends' => (string) $c['ends_on']] : []);
        }
        $gifts = array_map(static fn (array $g): array => ['date' => (string) $g['given_on'], 'source' => (string) $g['source'], 'cents' => (int) $g['cents']],
            $db->rows('SELECT given_on, source, cents FROM ' . $db->table(self::GIFTS) . ' ORDER BY given_on, id'));
        return $out === [] ? null : ['start' => $start, 'costs' => $out, 'in' => $gifts];
    }

    /** load(), or null when the tables cannot be read (not made yet, the database away): the page falls back to data.json. */
    public static function loadSafely(Db $db): ?array
    {
        try {
            return (new self($db))->load();
        } catch (\Throwable) {
            return null;
        }
    }

    /** PURE: data.json with the database's ledger (start, costs, in) in place of its own; data.json alone before the import. */
    public static function merged(array $json, ?array $book): array
    {
        return $book === null ? $json : array_merge($json, $book);
    }

    /** Whether the import has run. */
    public function imported(): bool
    {
        return $this->load() !== null;
    }

    /**
     * Seeds the tables from data.json's ledger, once: {imported: true, costs, gifts}, or {imported: false} when
     * the ledger is already in the database (nothing is written; a second press, or two at once, is harmless).
     *
     * @throws \InvalidArgumentException when data.json's ledger is not one the page can draw
     */
    public function import(array $d, int $admin, int $now): array
    {
        $seed = self::seedOf($d);
        $db = $this->db;
        return $db->transaction(function () use ($db, $seed, $admin, $now): array {
            $book = $db->table(self::BOOK);
            if ($db->value("SELECT COUNT(*) FROM {$book}") > 0 || $db->value('SELECT COUNT(*) FROM ' . $db->table(self::COSTS)) > 0) {
                return ['imported' => false, 'costs' => 0, 'gifts' => 0];
            }
            $at = gmdate('Y-m-d H:i:s', $now);
            $db->execute("INSERT INTO {$book} (id, start_on, imported_at, imported_by) VALUES (1, ?, ?, ?)", [$seed['start'], $at, $admin]);
            foreach ($seed['costs'] as $c) {
                $db->execute('INSERT INTO ' . $db->table(self::COSTS) . ' (slug, name, every, ends_on, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$c['id'], $c['name'], $c['every'], $c['ends'], $at, $at]);
                $id = $db->insertId();
                foreach ($c['amounts'] as $p) {
                    $db->execute('INSERT INTO ' . $db->table(self::PRICES) . ' (cost_id, from_on, cents, created_at) VALUES (?, ?, ?, ?)', [$id, $p['from'], $p['cents'], $at]);
                }
            }
            foreach ($seed['in'] as $g) {
                $db->execute('INSERT INTO ' . $db->table(self::GIFTS) . ' (given_on, source, cents, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [$g['date'], $g['source'], $g['cents'], $at, $at]);
            }
            return ['imported' => true, 'costs' => count($seed['costs']), 'gifts' => count($seed['in'])];
        });
    }

    /**
     * PURE: data.json's ledger as the tables hold it, checked: a real start, each cost a slug, name, every and a
     * price history in date order (data.json from before price histories has one `cents`, from the start), and
     * each gift a day on or after the start, a source and an amount.
     *
     * @return array{start: string, costs: list<array{id: string, name: string, every: string, amounts: list<array{from: string, cents: int}>, ends: ?string}>, in: list<array{date: string, source: string, cents: int}>}
     * @throws \InvalidArgumentException
     */
    public static function seedOf(array $d): array
    {
        $start = (string) ($d['start'] ?? '');
        if (Contribute::date($start) === null) {
            throw new \InvalidArgumentException('data.json has no ledger start date.');
        }
        $costs = [];
        $slugs = [];
        foreach (is_array($d['costs'] ?? null) ? $d['costs'] : [] as $i => $c) {
            $slug = (string) ($c['id'] ?? '');
            $name = trim((string) ($c['name'] ?? ''));
            $every = (string) ($c['every'] ?? '');
            if (preg_match('/^[a-z][a-z0-9-]{0,39}$/', $slug) !== 1 || isset($slugs[$slug]) || $name === '' || !in_array($every, self::EVERY, true)) {
                throw new \InvalidArgumentException("data.json cost {$i} is not one the page can draw.");
            }
            $slugs[$slug] = true;
            $raw = is_array($c['amounts'] ?? null) && $c['amounts'] !== [] ? $c['amounts'] : [['from' => $start, 'cents' => $c['cents'] ?? null]];
            $amounts = [];
            foreach ($raw as $p) {
                $from = (string) ($p['from'] ?? '');
                $cents = $p['cents'] ?? null;
                if (Contribute::date($from) === null || !is_int($cents) || $cents < 0 || ($amounts !== [] && $from <= $amounts[count($amounts) - 1]['from'])) {
                    throw new \InvalidArgumentException("data.json cost {$slug} has a price history out of order.");
                }
                $amounts[] = ['from' => $from, 'cents' => $cents];
            }
            $ends = isset($c['ends']) && Contribute::date((string) $c['ends']) !== null ? (string) $c['ends'] : null;
            $costs[] = ['id' => $slug, 'name' => mb_substr($name, 0, self::NAME_MAX), 'every' => $every, 'amounts' => $amounts, 'ends' => $ends];
        }
        if ($costs === []) {
            throw new \InvalidArgumentException('data.json has no costs.');
        }
        $in = [];
        foreach (is_array($d['in'] ?? null) ? $d['in'] : [] as $i => $g) {
            $date = (string) ($g['date'] ?? '');
            $cents = $g['cents'] ?? null;
            $source = self::sourceText($g['source'] ?? '');
            if (Contribute::date($date) === null || $date < $start || !is_int($cents) || $cents <= 0 || $source === '') {
                throw new \InvalidArgumentException("data.json gift {$i} is not one the page can draw.");
            }
            $in[] = ['date' => $date, 'source' => $source, 'cents' => $cents];
        }
        return ['start' => $start, 'costs' => $costs, 'in' => $in];
    }

    // == The checks: what an administrator may write ==

    /** PURE: a source label as stored: one plain line, spaces folded, at most SOURCE_MAX characters. */
    public static function sourceText(mixed $text): string
    {
        $text = is_string($text) ? mb_scrub($text, 'UTF-8') : '';
        $text = trim((string) preg_replace('/[\p{C}\s\x{00A0}]+/u', ' ', $text));
        return trim(mb_substr($text, 0, self::SOURCE_MAX));
    }

    /** PURE: an amount in cents, more than nothing (or nothing too with $zero) and at most CENTS_MAX, or null. */
    public static function centsOf(mixed $cents, bool $zero = false): ?int
    {
        return is_int($cents) && $cents >= ($zero ? 0 : 1) && $cents <= self::CENTS_MAX ? $cents : null;
    }

    /** PURE: the first day of $today's month: no new price, new cost or end may start before it (past months stay as they were charged). */
    public static function earliest(string $today): string
    {
        return substr($today, 0, 8) . '01';
    }

    /**
     * PURE: a gift as stored, or the reason it is refused: a day from the ledger's start to today, a source
     * label (where it came from, never who; no @ handles or addresses) and an amount.
     *
     * @return array{date: string, source: string, cents: int}|string
     */
    public static function gift(mixed $body, string $start, string $today): array|string
    {
        $body = is_array($body) ? $body : [];
        $date = (string) ($body['date'] ?? '');
        if (Contribute::date($date) === null) {
            return 'Choose the day it came in.';
        }
        if ($date < $start || $date > $today) {
            return 'A payment is dated from ' . $start . ' (the ledger\'s start) to today.';
        }
        $source = self::sourceText($body['source'] ?? '');
        if ($source === '') {
            return 'Say where it came from, like GitHub Sponsors (one time).';
        }
        if (str_contains($source, '@')) {
            return 'Where it came from, never who: no names, handles or addresses.';
        }
        $cents = self::centsOf($body['cents'] ?? null);
        if ($cents === null) {
            return 'An amount above $0.';
        }
        return ['date' => $date, 'source' => $source, 'cents' => $cents];
    }

    /**
     * PURE: a new cost, or the reason it is refused: a name, every month or year, the day it starts (this month
     * or later) and its price.
     *
     * @return array{name: string, every: string, from: string, cents: int}|string
     */
    public static function cost(mixed $body, string $today): array|string
    {
        $body = is_array($body) ? $body : [];
        $name = trim((string) preg_replace('/[\p{C}\s\x{00A0}]+/u', ' ', is_string($body['name'] ?? null) ? mb_scrub($body['name'], 'UTF-8') : ''));
        if ($name === '') {
            return 'Name the cost.';
        }
        $every = (string) ($body['every'] ?? '');
        if (!in_array($every, self::EVERY, true)) {
            return 'A cost is charged every month or every year.';
        }
        $from = (string) ($body['from'] ?? '');
        if (Contribute::date($from) === null || $from < self::earliest($today)) {
            return 'A new cost starts this month or later (' . self::earliest($today) . ' or after).';
        }
        $cents = self::centsOf($body['cents'] ?? null);
        if ($cents === null) {
            return 'A price above $0.';
        }
        return ['name' => mb_substr($name, 0, self::NAME_MAX), 'every' => $every, 'from' => $from, 'cents' => $cents];
    }

    /**
     * PURE: a price change, or the reason it is refused: from a day this month or later and after the cost's
     * last change (the history only grows), on a cost that has not ended; $0 is a price (nothing charged).
     *
     * @param list<array{from: string, cents: int}> $history
     * @return array{from: string, cents: int}|string
     */
    public static function price(mixed $body, array $history, ?string $ends, string $today): array|string
    {
        $body = is_array($body) ? $body : [];
        if ($ends !== null) {
            return 'This cost has ended.';
        }
        $from = (string) ($body['from'] ?? '');
        $last = $history === [] ? '' : $history[count($history) - 1]['from'];
        if (Contribute::date($from) === null || $from < self::earliest($today)) {
            return 'A new price starts this month or later (' . self::earliest($today) . ' or after): past months stay as they were charged.';
        }
        if ($from <= $last) {
            return 'A new price starts after the last change (' . $last . ').';
        }
        $cents = self::centsOf($body['cents'] ?? null, true);
        if ($cents === null) {
            return 'A price of $0 or more.';
        }
        return ['from' => $from, 'cents' => $cents];
    }

    /** PURE: the day a cost ends (not charged on it or after), or the reason it is refused: this month or later, after it started. */
    public static function end(mixed $body, array $history, ?string $ends, string $today): string|array
    {
        $body = is_array($body) ? $body : [];
        if ($ends !== null) {
            return 'This cost has already ended.';
        }
        $on = (string) ($body['on'] ?? '');
        $first = $history === [] ? '' : $history[0]['from'];
        if (Contribute::date($on) === null || $on < self::earliest($today)) {
            return 'A cost ends this month or later (' . self::earliest($today) . ' or after): past months stay as they were charged.';
        }
        if ($on <= $first) {
            return 'A cost ends after it started (' . $first . ').';
        }
        return ['on' => $on];
    }

    /** PURE: a new cost's slug from its name: lowercase letters, digits and dashes, starting with a letter, not one of $taken. */
    public static function slugOf(string $name, array $taken): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $base = substr($base, 0, 32);
        if ($base === '' || preg_match('/^[a-z]/', $base) !== 1) {
            $base = 'cost' . ($base === '' ? '' : '-' . $base);
        }
        $base = rtrim(substr($base, 0, 32), '-');
        $slug = $base;
        for ($n = 2; in_array($slug, $taken, true); $n++) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    // == The writes ==

    /** One cost's row with its price history ({id, slug, name, every, ends, prices}), or null. */
    public function costRow(int $id): ?array
    {
        $db = $this->db;
        $c = $db->row('SELECT id, slug, name, every, ends_on FROM ' . $db->table(self::COSTS) . ' WHERE id = ?', [$id]);
        if ($c === null) {
            return null;
        }
        $prices = array_map(static fn (array $p): array => ['from' => (string) $p['from_on'], 'cents' => (int) $p['cents']],
            $db->rows('SELECT from_on, cents FROM ' . $db->table(self::PRICES) . ' WHERE cost_id = ? ORDER BY from_on', [$id]));
        return ['id' => (int) $c['id'], 'slug' => (string) $c['slug'], 'name' => (string) $c['name'], 'every' => (string) $c['every'],
            'ends' => is_string($c['ends_on'] ?? null) && $c['ends_on'] !== '' ? (string) $c['ends_on'] : null, 'prices' => $prices];
    }

    /** Every cost row, in the order the page lists them. */
    public function costRows(): array
    {
        $db = $this->db;
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $db->rows('SELECT id FROM ' . $db->table(self::COSTS) . ' ORDER BY id'));
        return array_values(array_filter(array_map($this->costRow(...), $ids)));
    }

    /** Every gift row ({id, date, source, cents}), oldest first. */
    public function giftRows(): array
    {
        $db = $this->db;
        return array_map(static fn (array $g): array => ['id' => (int) $g['id'], 'date' => (string) $g['given_on'], 'source' => (string) $g['source'], 'cents' => (int) $g['cents']],
            $db->rows('SELECT id, given_on, source, cents FROM ' . $db->table(self::GIFTS) . ' ORDER BY given_on, id'));
    }

    public function giftRow(int $id): ?array
    {
        foreach ($this->giftRows() as $g) {
            if ($g['id'] === $id) {
                return $g;
            }
        }
        return null;
    }

    public function addGift(array $g, int $now): int
    {
        $at = gmdate('Y-m-d H:i:s', $now);
        $this->db->execute('INSERT INTO ' . $this->db->table(self::GIFTS) . ' (given_on, source, cents, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [$g['date'], $g['source'], $g['cents'], $at, $at]);
        return $this->db->insertId();
    }

    public function editGift(int $id, array $g, int $now): void
    {
        $this->db->execute('UPDATE ' . $this->db->table(self::GIFTS) . ' SET given_on = ?, source = ?, cents = ?, updated_at = ? WHERE id = ?', [$g['date'], $g['source'], $g['cents'], gmdate('Y-m-d H:i:s', $now), $id]);
    }

    public function deleteGift(int $id): void
    {
        $this->db->execute('DELETE FROM ' . $this->db->table(self::GIFTS) . ' WHERE id = ?', [$id]);
    }

    /** Adds a cost with its first price; its id. */
    public function addCost(array $c, int $now): int
    {
        $db = $this->db;
        return $db->transaction(function () use ($db, $c, $now): int {
            $at = gmdate('Y-m-d H:i:s', $now);
            $taken = array_map(static fn (array $r): string => (string) $r['slug'], $db->rows('SELECT slug FROM ' . $db->table(self::COSTS)));
            $db->execute('INSERT INTO ' . $db->table(self::COSTS) . ' (slug, name, every, ends_on, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, ?)', [self::slugOf($c['name'], $taken), $c['name'], $c['every'], $at, $at]);
            $id = $db->insertId();
            $db->execute('INSERT INTO ' . $db->table(self::PRICES) . ' (cost_id, from_on, cents, created_at) VALUES (?, ?, ?, ?)', [$id, $c['from'], $c['cents'], $at]);
            return $id;
        });
    }

    /** Appends a price to a cost's history (never changes an earlier row). */
    public function addPrice(int $cost, array $p, int $now): void
    {
        $at = gmdate('Y-m-d H:i:s', $now);
        $db = $this->db;
        $db->transaction(function () use ($db, $cost, $p, $at): void {
            $db->execute('INSERT INTO ' . $db->table(self::PRICES) . ' (cost_id, from_on, cents, created_at) VALUES (?, ?, ?, ?)', [$cost, $p['from'], $p['cents'], $at]);
            $db->execute('UPDATE ' . $db->table(self::COSTS) . ' SET updated_at = ? WHERE id = ?', [$at, $cost]);
        });
    }

    public function endCost(int $cost, string $on, int $now): void
    {
        $this->db->execute('UPDATE ' . $this->db->table(self::COSTS) . ' SET ends_on = ?, updated_at = ? WHERE id = ? AND ends_on IS NULL', [$on, gmdate('Y-m-d H:i:s', $now), $cost]);
    }
}
