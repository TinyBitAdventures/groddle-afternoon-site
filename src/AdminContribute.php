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

/**
 * The console's Contribute tab (console/contribute.js; Austin 2026-12-03: "New one-time gift came in. Maybe we
 * should move management of the ledger income/expenses into the database so that we can update it without a
 * deployment"): the Contribute page's money ledger (ContributeLedger), its gifts and its recurring costs.
 * Administrators only (manage_options, as every admin/* route: 401 signed out, 403 signed in without it; the
 * REST nonce as always). Each write is one line in groddle_admin_actions (kind contribute, player 0) and purges
 * /contribute/ from the host's page cache (PageCache), so visitors see it at once.
 *
 *   GET    admin/contribute                         State
 *   POST   admin/contribute/import                  State + {"importedNow":bool,"text","cache"}: seeds the tables from the
 *                                                   deployed data.json, once (again, or before the game is built: nothing)
 *   POST   admin/contribute/gifts {"date","source","cents"}             State + {"text","cache"}
 *   PUT    admin/contribute/gifts/{id} {"date","source","cents"}        the same: a gift corrected
 *   DELETE admin/contribute/gifts/{id}                                  the same
 *   POST   admin/contribute/costs {"name","every":"month"|"year","from","cents"}      a new cost from a day this month or later
 *   POST   admin/contribute/costs/{id}/price {"from","cents"}           a price from a day this month or later, after its last
 *                                                                       change (appended: past months stay as charged)
 *   POST   admin/contribute/costs/{id}/end {"on"}                       not charged on that day or after
 *   PUT    admin/contribute/monthly {"people","cents"}                  monthly supporters on GitHub Sponsors, added to the site's own on the page
 *
 *   400 groddle_contribute_invalid (the reason in words), 404 groddle_contribute_missing, 409 groddle_contribute_import
 *   (a write before the import, or the import without a built data.json)
 *
 *   State: {"imported":bool,"start","today","earliest","costs":[Cost],"gifts":[Gift],"totals":{"out","in","difference",
 *          "months","gifts"},"sources":[label],"seed":{"costs":n,"gifts":n}|null}
 *   Cost:  {"id","slug","name","every","ends":day|null,"prices":[{"from","cents"}],"now","times","total"}   (id 0 before the import)
 *   Gift:  {"id","date","source","cents"}                                                                  (id 0 before the import)
 *
 * Days are YYYY-MM-DD in the site's time zone (Contribute draws the page by it); amounts in cents. Before the
 * import the state is data.json's ledger, to read; the import button is the only write.
 */
final readonly class AdminContribute
{
    private const ADMIN = 'manage_options';
    private const BASE = '/groddle/v1/admin/contribute';

    /** Labels the form suggests for a gift's source (where it came from, never who). */
    public const SOURCES = ['GitHub Sponsors', 'GitHub Sponsors (one time)', 'GitHub Sponsors (upgrade)'];

    public function __construct(private Seams $minn)
    {
    }

    #[Route(Method::Get, self::BASE, policy: new Policy(Access::Cap, self::ADMIN))]
    public function show(Request $request): Response
    {
        return $this->answer([]);
    }

    #[Route(Method::Post, self::BASE . '/import', policy: new Policy(Access::Cap, self::ADMIN))]
    public function import(Request $request): Response
    {
        $admin = $this->admin();
        $json = $this->json();
        if ($json === []) {
            throw new RestError('groddle_contribute_import', 'There is no built ledger to import yet (public/contribute/data.json): deploy the game first.', 409);
        }
        try {
            $done = $this->ledger()->import($json, $admin, time());
        } catch (\InvalidArgumentException $e) {
            throw new RestError('groddle_contribute_import', $e->getMessage(), 409);
        }
        if (!$done['imported']) {
            return $this->answer(['importedNow' => false, 'text' => 'The ledger is already in the database: nothing was imported.']);
        }
        // Stripe payments that came in before the import were owed their gifts (Supports): added now.
        $stripe = (new Supports($this->minn->db, $this->minn->site, $this->minn->http))->giftsOwed(time());
        return $this->wrote($admin, ['op' => 'import', 'costs' => $done['costs'], 'gifts' => $done['gifts'], 'stripe' => $stripe], [
            'importedNow' => true,
            'text' => "Imported {$done['costs']} costs and {$done['gifts']} payments. The page reads the database now."
                . ($stripe === 0 ? '' : ($stripe === 1 ? ' Added 1 Stripe payment that came in before.' : " Added {$stripe} Stripe payments that came in before.")),
        ]);
    }

    #[Route(Method::Post, self::BASE . '/gifts', policy: new Policy(Access::Cap, self::ADMIN))]
    public function addGift(Request $request): Response
    {
        $admin = $this->admin();
        $g = $this->valid(ContributeLedger::gift($request->json(), $this->start(), $this->today()));
        $this->ledger()->addGift($g, time());
        return $this->wrote($admin, ['op' => 'gift_add'] + $g, ['text' => 'Added ' . Contribute::money($g['cents']) . ' from ' . $g['source'] . ' on ' . $g['date'] . '.']);
    }

    #[Route(Method::Put, self::BASE . '/gifts/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function editGift(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $was = $this->gift((int) $id);
        $g = $this->valid(ContributeLedger::gift($request->json(), $this->start(), $this->today()));
        $this->ledger()->editGift($was['id'], $g, time());
        return $this->wrote($admin, ['op' => 'gift_edit', 'was' => ['date' => $was['date'], 'source' => $was['source'], 'cents' => $was['cents']]] + $g, ['text' => 'Saved the payment of ' . $g['date'] . '.']);
    }

    #[Route(Method::Delete, self::BASE . '/gifts/{id:\d+}', policy: new Policy(Access::Cap, self::ADMIN))]
    public function deleteGift(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $was = $this->gift((int) $id);
        $this->ledger()->deleteGift($was['id']);
        return $this->wrote($admin, ['op' => 'gift_delete', 'date' => $was['date'], 'source' => $was['source'], 'cents' => $was['cents']], ['text' => 'Deleted the payment of ' . Contribute::money($was['cents']) . ' on ' . $was['date'] . '.']);
    }

    #[Route(Method::Post, self::BASE . '/costs', policy: new Policy(Access::Cap, self::ADMIN))]
    public function addCost(Request $request): Response
    {
        $admin = $this->admin();
        $this->start();
        $c = $this->valid(ContributeLedger::cost($request->json(), $this->today()));
        $this->ledger()->addCost($c, time());
        return $this->wrote($admin, ['op' => 'cost_add'] + $c, ['text' => "Added {$c['name']}: " . Contribute::money($c['cents']) . " every {$c['every']} from {$c['from']}."]);
    }

    #[Route(Method::Post, self::BASE . '/costs/{id:\d+}/price', policy: new Policy(Access::Cap, self::ADMIN))]
    public function price(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $c = $this->cost((int) $id);
        $p = $this->valid(ContributeLedger::price($request->json(), $c['prices'], $c['ends'], $this->today()));
        $this->ledger()->addPrice($c['id'], $p, time());
        return $this->wrote($admin, ['op' => 'cost_price', 'name' => $c['name']] + $p, ['text' => "{$c['name']} is " . Contribute::money($p['cents']) . " from {$p['from']}."]);
    }

    #[Route(Method::Post, self::BASE . '/costs/{id:\d+}/end', policy: new Policy(Access::Cap, self::ADMIN))]
    public function end(Request $request, string $id): Response
    {
        $admin = $this->admin();
        $c = $this->cost((int) $id);
        $e = $this->valid(ContributeLedger::end($request->json(), $c['prices'], $c['ends'], $this->today()));
        $this->ledger()->endCost($c['id'], $e['on'], time());
        return $this->wrote($admin, ['op' => 'cost_end', 'name' => $c['name'], 'on' => $e['on']], ['text' => "{$c['name']} ends on {$e['on']}: not charged that day or after."]);
    }

    /** GitHub Sponsors' monthly supporters, typed here: how many, and what they give a month together. */
    #[Route(Method::Put, self::BASE . '/monthly', policy: new Policy(Access::Cap, self::ADMIN))]
    public function monthly(Request $request): Response
    {
        $admin = $this->admin();
        $b = $request->json();
        $people = $b['people'] ?? null;
        $cents = $b['cents'] ?? null;
        if (!is_int($people) || !is_int($cents) || $people < 0 || $people > 10000 || $cents < 0 || $cents > 10000000 || ($people === 0) !== ($cents === 0)) {
            throw new RestError('groddle_contribute_invalid', 'Say how many people, and what they give a month together (both 0 for none).', 400);
        }
        $this->minn->site->setOption(Supports::ELSEWHERE_OPTION, (string) json_encode(['people' => $people, 'cents' => $cents]), 'off');
        return $this->wrote($admin, ['op' => 'monthly', 'people' => $people, 'cents' => $cents], ['text' => "GitHub Sponsors: {$people} a month, " . Contribute::money($cents) . '.']);
    }

    // == Helpers ==

    private function admin(): int
    {
        $user = $this->minn->user();
        if ($user === null) {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
        return $user->id;
    }

    private function ledger(): ContributeLedger
    {
        return new ContributeLedger($this->minn->db);
    }

    /** The deployed data.json (the shrine's, and the ledger's seed and fallback), or []. */
    private function json(): array
    {
        $file = StaticRoot::fromSite($this->minn)->dir . '/contribute/data.json';
        $d = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($d) ? $d : [];
    }

    /** Today in the site's time zone (Contribute draws the page by it). */
    private function today(): string
    {
        $zone = Seasons::zone((string) ($this->minn->site->option('timezone_string') ?? ''), $this->minn->site->option('gmt_offset') ?? 0);
        return (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
    }

    /** The ledger's start: writes wait for the import. */
    private function start(): string
    {
        $book = $this->ledger()->load();
        if ($book === null) {
            throw new RestError('groddle_contribute_import', 'Import the ledger first: until then the page reads data.json.', 409);
        }
        return (string) $book['start'];
    }

    /** @template T of array @param T|string $checked @return T */
    private function valid(array|string $checked): array
    {
        if (is_string($checked)) {
            throw new RestError('groddle_contribute_invalid', $checked, 400);
        }
        return $checked;
    }

    private function gift(int $id): array
    {
        $this->start();
        return $this->ledger()->giftRow($id) ?? throw new RestError('groddle_contribute_missing', 'That payment is not in the ledger.', 404);
    }

    private function cost(int $id): array
    {
        $this->start();
        return $this->ledger()->costRow($id) ?? throw new RestError('groddle_contribute_missing', 'That cost is not in the ledger.', 404);
    }

    /** After a write: the log line, the page purged, the state. */
    private function wrote(int $admin, array $detail, array $extra): Response
    {
        $cache = PageCache::purge((string) ($this->minn->site->option('home') ?? ''), ['contribute' => '/contribute/']);
        AdminConsole::recordAction($this->minn->db, $admin, 0, 'contribute', $detail, 'stored');
        return $this->answer($extra + ['cache' => $cache]);
    }

    private function answer(array $extra): Response
    {
        return Response::json(self::state($this->ledger(), $this->json(), $this->today()) + ['monthly' => ['here' => (new Supports($this->minn->db, $this->minn->site, $this->minn->http))->monthly(), 'github' => Supports::elsewhere($this->minn->site)]] + $extra)->withHeader('Cache-Control', 'no-store');
    }

    /** The tab's state: the database's ledger once imported, else data.json's (to read, ids 0), with today's totals. */
    public static function state(ContributeLedger $ledger, array $json, string $today): array
    {
        $book = $ledger->load();
        $d = ContributeLedger::merged($json, $book);
        $start = (string) ($d['start'] ?? '');
        if ($book !== null) {
            $costs = $ledger->costRows();
            $gifts = $ledger->giftRows();
        } else {
            $costs = array_map(static fn (array $c): array => ['id' => 0, 'slug' => (string) $c['id'], 'name' => (string) $c['name'], 'every' => (string) $c['every'],
                'ends' => isset($c['ends']) ? (string) $c['ends'] : null,
                'prices' => is_array($c['amounts'] ?? null) ? $c['amounts'] : [['from' => $start, 'cents' => (int) ($c['cents'] ?? 0)]]], is_array($d['costs'] ?? null) ? $d['costs'] : []);
            $gifts = array_map(static fn (array $g): array => ['id' => 0, 'date' => (string) $g['date'], 'source' => (string) $g['source'], 'cents' => (int) $g['cents']], is_array($d['in'] ?? null) ? $d['in'] : []);
        }
        $totals = null;
        if (Contribute::date($start) !== null && ($d['costs'] ?? []) !== []) {
            try {
                $totals = Contribute::totals($d, $today);
            } catch (\InvalidArgumentException) {
                $totals = null;
            }
        }
        $by = [];
        foreach ($totals['costs'] ?? [] as $t) {
            $by[$t['id']] = $t;
        }
        $costs = array_map(static fn (array $c): array => $c + ['now' => $by[$c['slug']]['now'] ?? 0, 'times' => $by[$c['slug']]['times'] ?? 0, 'total' => $by[$c['slug']]['cents'] ?? 0], $costs);
        $sources = self::SOURCES;
        foreach ($gifts as $g) {
            if (!in_array($g['source'], $sources, true)) {
                $sources[] = $g['source'];
            }
        }
        return [
            'imported' => $book !== null,
            'start' => $start,
            'today' => $today,
            'earliest' => ContributeLedger::earliest($today),
            'costs' => $costs,
            'gifts' => array_reverse($gifts),
            'totals' => $totals === null ? null : ['out' => $totals['out'], 'in' => $totals['in'], 'difference' => $totals['difference'], 'months' => $totals['months'], 'gifts' => $totals['gifts']],
            'sources' => $sources,
            'seed' => $book === null && $json !== [] ? ['costs' => count($json['costs'] ?? []), 'gifts' => count($json['in'] ?? [])] : null,
        ];
    }
}
