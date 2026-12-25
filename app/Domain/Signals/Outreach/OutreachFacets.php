<?php

namespace App\Domain\Signals\Outreach;

use App\Domain\Geo\GeoWriter;
use App\Domain\ProductMaster\ProductIsolation;
use App\Domain\Signals\Locations\LocationCatalog;
use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The four filters of the Outreach tab (Product, Sub-product, ICP, Region) as ONE definition, used by Companies, All people and Messages, so a count, a chip and a row can never disagree.
 *
 * A row (a company, a person or a message) has a SET of values per facet. A filter passes a row when the set contains the chosen value; the value `none` passes a row whose set is EMPTY
 * ("Not recorded"); the four filters are ANDed; a value nobody has matches nothing (no error). Most signals lack a product, a sub-product, an ICP or a region, so "Not recorded" is a real
 * choice with a real count.
 *
 *   company   the union over its non-deleted signals, plus the company's own state and the parts of its location
 *   person    its company's sets, plus its own signal's (opportunity_id) and its own location
 *   message   its own product_master_id is authoritative for Product (and Sub-product when that id is a sub-product); everything else comes from the person whose gtm_contact_id is the
 *             message's contact (a contact that is not a signal contact has no sets)
 *
 * Reading is set-based: a handful of queries per list (the product master, the offers, the signals of the listed companies, the people of the listed messages), never one per row. Always
 * tenant-scoped; a deleted signal, person or company is never read. A host that lacks a table or a column answers with empty sets instead of failing: columns are read from
 * ColumnExists::all() (the portable listing; never the bound `SHOW COLUMNS ... LIKE ?` form, it fails on the live MariaDB 10.1). Nothing is written.
 *
 * Facet options (`answer()`): each facet's counts are taken with the OTHER THREE facets applied and not itself, so picking an option never promises rows it does not have. The cascade
 * (only the chosen product's sub-products) is the front end's job: the backend accepts any combination.
 */
final class OutreachFacets
{
    public const NONE = 'none';

    public const PRODUCT = 'product';

    public const SUB_PRODUCT = 'subProduct';

    public const ICP = 'icp';

    public const REGION = 'region';

    /** @var list<string> */
    public const FACETS = [self::PRODUCT, self::SUB_PRODUCT, self::ICP, self::REGION];

    /** The three customer models and what the screen calls them, in the order the ICP list shows them. @var array<string, string> */
    public const ICP_LABELS = ['b2b' => 'B2B: Private organisations', 'b2c' => 'B2C: Consumers', 'b2g' => 'B2G: Government and tenders'];

    /** The Region list shows the most common places only (and the chosen one). */
    public const REGION_LIMIT = 50;

    /** The hierarchical place filter (Country > State / Province > City): the query-string name of each level, top first. Each level is optional; a level needs the one above it. */
    public const LOCATION_PARAMS = ['country' => 'region_country', 'state' => 'region_state', 'city' => 'region_city'];

    private const MAX_TOKEN = 60;

    /** Text a research tool writes in a location when it found no place: not a region, so it is not offered as one (seen on db3: "Identified from Source"). The ONE list the signals flow shares (PlacePlaceholders). */
    private const PLACEHOLDERS = \App\Domain\Signals\Support\PlacePlaceholders::LIST;

    private const CHUNK = 800;

    /** @var array<string, string> facet => the query-string name */
    private const PARAMS = [self::PRODUCT => 'product', self::SUB_PRODUCT => 'sub_product', self::ICP => 'icp', self::REGION => 'region'];

    private bool $catalogLoaded = false;

    /** @var array<int, array{id: int, kind: string, parent: ?int, name: string, offer_row: ?int}> */
    private array $masters = [];

    /** @var array<string, int> lower-cased product_key / signal_key => master id (product and sub-product kinds) */
    private array $masterByKey = [];

    /** @var array<int, int> offer row id => sub-product master id */
    private array $subByOfferRow = [];

    /** @var array<string, int> lower-cased portfolio name => product master id */
    private array $productByPortfolio = [];

    /** @var array<string, list<array{id: int, code: string, name: string, parent: string}>> lower-cased offer code => offer rows, the organisation's own first */
    private array $offersByCode = [];

    /** @var array<int, array<string, mixed>> signal id => its sets */
    private array $signalSets = [];

    /** @var array<int, list<int>> company id => the ids of its signals */
    private array $signalIdsByCompany = [];

    /** @var array<int, true> */
    private array $companyLoaded = [];

    /** @var array<int, object> company id => the product / sub-product / ICP an import filed it under (g2g_company_scope) */
    private array $companyScope = [];

    /** @var array<int, true> */
    private array $scopeLoaded = [];

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<string, bool> */
    private array $tables = [];

    public function __construct(private readonly int $tenant)
    {
    }

    // ── what the request asked for ───────────────────────────────────────────────

    /**
     * The four chosen values from a request (`product`, `sub_product`, `icp`, `region`), cleaned: null = not chosen, `none` = Not recorded, anything else is the value itself
     * (an ICP lower-cased, a region as a key). Anything that is not text (an array in the query string) counts as not chosen.
     *
     * @param  array<string, mixed>  $input
     * `country`, `state` and `city` are the hierarchical place filter (`region_country`, `region_state`, `region_city`): each a region key or null. A level that is chosen without
     * the level above it (a city without a state, a state without a country) is dropped, and `none` is not a place, so it is dropped too.
     *
     * @return array{product: ?string, subProduct: ?string, icp: ?string, region: ?string, country: ?string, state: ?string, city: ?string}
     */
    public static function selection(array $input): array
    {
        $out = [];
        foreach (self::PARAMS as $facet => $param) {
            $raw = $input[$param] ?? null;
            $value = is_int($raw) ? (string) $raw : (is_string($raw) ? trim($raw) : '');
            if ($value === '') {
                $out[$facet] = null;

                continue;
            }
            if (mb_strtolower($value) === self::NONE) {
                $out[$facet] = self::NONE;

                continue;
            }
            $out[$facet] = match ($facet) {
                self::ICP => mb_strtolower($value),
                self::REGION => self::regionKey($value),
                default => ctype_digit($value) ? (string) (int) $value : $value,   // a master id: "007" is 7
            };
        }

        $parent = true;
        foreach (self::LOCATION_PARAMS as $level => $param) {
            $raw = $input[$param] ?? null;
            $key = is_string($raw) ? self::regionKey($raw) : '';
            $out[$level] = $parent && $key !== '' && $key !== self::NONE && mb_strlen($key) <= 120 ? $key : null;
            $parent = $out[$level] !== null;
        }

        return $out;
    }

    /** @param array<string, ?string> $selection */
    public static function isActive(array $selection): bool
    {
        foreach (array_merge(self::FACETS, array_keys(self::LOCATION_PARAMS)) as $facet) {
            if (($selection[$facet] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does a row with these sets pass the chosen filters? `$skip` leaves one facet out (its own options are counted without it).
     *
     * @param  array<string, array<int|string, mixed>>  $sets
     * @param  array<string, ?string>  $selection
     */
    public static function passes(array $sets, array $selection, ?string $skip = null): bool
    {
        foreach (self::FACETS as $facet) {
            $chosen = $selection[$facet] ?? null;
            if ($chosen === null || $facet === $skip) {
                continue;
            }
            $set = $sets[$facet] ?? [];
            if ($chosen === self::NONE) {
                if ($set !== []) {
                    return false;
                }

                continue;
            }
            if (! isset($set[$chosen])) {
                return false;
            }
        }

        // The place filter is the Region facet's replacement on screen, so counting the Region options leaves it out too.
        return $skip === self::REGION || self::passesLocation($sets[self::REGION] ?? [], $selection);
    }

    /**
     * The hierarchical place filter against the places a row names (its Region set, keyed by region key). THE DEEPEST CHOSEN LEVEL decides: a city matches the places that name the
     * city, a state the ones that name the state (whatever city they have or lack), a country the ones that name the country. Nothing is inferred upwards: a row that names only
     * "Gujarat" is a Gujarat row, and a Country-only filter does not claim it (its country was never recorded). A higher chosen level only REFUSES a row that names a different one:
     * the row "Surat, Gujarat" (no country) passes India > Gujarat, "Surat, Maharashtra" does not, and "Texas, United States" does not pass India > Gujarat.
     *
     * @param  array<int|string, mixed>  $set
     * @param  array<string, ?string>  $selection
     */
    public static function passesLocation(array $set, array $selection): bool
    {
        $country = $selection['country'] ?? null;
        $state = $selection['state'] ?? null;
        $city = $selection['city'] ?? null;
        if ($country === null) {
            return true;
        }
        $deepest = $city ?? $state ?? $country;
        if (! isset($set[$deepest])) {
            return false;
        }
        $places = self::placeIndex($country, $state);
        if ($state !== null && $places['states'] !== null && ! isset($places['states'][$state])) {
            return false;   // the catalogue knows this country's states and the chosen state is not one of them: nothing can sit under it
        }
        if ($state !== null) {
            // A different country named by the row, and not the chosen one, refuses it. The deepest name is never judged as a country ("Georgia" the state is not Georgia the country).
            $named = array_filter(array_keys($set), fn ($key) => (string) $key !== $deepest && isset($places['countries'][(string) $key]));
            if ($named !== [] && ! isset($set[$country])) {
                return false;
            }
        }
        if ($city !== null && $places['states'] !== null) {
            $named = array_filter(array_keys($set), fn ($key) => (string) $key !== $deepest && isset($places['states'][(string) $key]));
            if ($named !== [] && ! isset($set[$state])) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the catalogue knows about the chosen country, folded to region keys: every country name (to tell a row that names another country) and, when a city is chosen, the chosen
     * country's states (to tell a row that names another state). A country the catalogue does not know (a custom one) judges nothing. Built once per choice.
     *
     * @return array{countries: array<string, true>, states: ?array<string, true>}
     */
    private static function placeIndex(string $country, ?string $state): array
    {
        static $memo = [];
        $id = $country . '|' . ($state ?? '');
        if (isset($memo[$id])) {
            return $memo[$id];
        }
        $catalog = LocationCatalog::shared();
        $found = $catalog->country($country);
        $countries = [];
        $states = null;
        if ($found !== null) {
            foreach ($catalog->countries() as $c) {
                if ($c['code'] !== $found['code']) {
                    $countries[self::regionKey($c['name'])] = true;
                }
            }
            if ($state !== null && $catalog->states($found['code']) !== []) {
                $states = [];
                foreach ($catalog->states($found['code']) as $s) {
                    $states[self::regionKey($s['name'])] = true;
                }
            }
        }

        return $memo[$id] = ['countries' => $countries, 'states' => $states];
    }

    /** @return array{product: array<int|string, array<string, mixed>>, subProduct: array<int|string, array<string, mixed>>, icp: array<int|string, array<string, mixed>>, region: array<int|string, array<string, mixed>>} */
    public static function emptySets(): array
    {
        return [self::PRODUCT => [], self::SUB_PRODUCT => [], self::ICP => [], self::REGION => []];
    }

    // ── the sets of a row ────────────────────────────────────────────────────────

    /**
     * @param  iterable<array<string, mixed>|object>  $companies  each with id, state, location
     * @return array<int, array<string, mixed>> company id => its sets
     */
    public function companySets(iterable $companies): array
    {
        $rows = [];
        foreach ($companies as $c) {
            $rows[(int) self::get($c, 'id')] = $c;
        }
        $this->loadSignals(array_keys($rows), []);
        $this->loadScope(array_keys($rows));

        $out = [];
        foreach ($rows as $id => $c) {
            $out[$id] = $this->companyTotals($id, self::get($c, 'state'), self::get($c, 'location'));
        }

        return $out;
    }

    /**
     * @param  iterable<array<string, mixed>|object>  $people  each with id, company_id, opportunity_id, location
     * @return array<int, array<string, mixed>> person id => the sets of the company, of the person's own signal and of the person's own location
     */
    public function personSets(iterable $people): array
    {
        $rows = [];
        $companyIds = [];
        $signalIds = [];
        foreach ($people as $p) {
            $id = (int) self::get($p, 'id');
            $rows[$id] = $p;
            if ((int) self::get($p, 'company_id') > 0) {
                $companyIds[(int) self::get($p, 'company_id')] = true;
            }
            if ((int) self::get($p, 'opportunity_id') > 0) {
                $signalIds[(int) self::get($p, 'opportunity_id')] = true;
            }
        }
        $places = $this->companyPlaces(array_keys($companyIds));
        $this->loadSignals(array_keys($companyIds), array_keys($signalIds));
        $this->loadScope(array_keys($companyIds));

        $out = [];
        foreach ($rows as $id => $p) {
            $companyId = (int) self::get($p, 'company_id');
            $sets = $companyId > 0 ? $this->companyTotals($companyId, $places[$companyId]['state'] ?? null, $places[$companyId]['location'] ?? null) : self::emptySets();
            $own = (int) self::get($p, 'opportunity_id');
            if ($own > 0 && isset($this->signalSets[$own])) {
                self::merge($sets, $this->signalSets[$own]);
            }
            self::merge($sets, [self::REGION => self::regionSet(self::textTokens(self::get($p, 'location')))]);
            $out[$id] = $sets;
        }

        return $out;
    }

    /**
     * @param  iterable<array<string, mixed>|object>  $messages  each with id, contact_id, product_master_id
     * @return array<int, array<string, mixed>> message id => its sets
     */
    public function messageSets(iterable $messages): array
    {
        $rows = [];
        $contactIds = [];
        foreach ($messages as $m) {
            $rows[(int) self::get($m, 'id')] = $m;
            if ((int) self::get($m, 'contact_id') > 0) {
                $contactIds[(int) self::get($m, 'contact_id')] = true;
            }
        }

        // The people behind those GTM contacts (a contact that is not a signal contact has no row here and so no sets).
        $byContact = [];
        foreach ($this->peopleOfContacts(array_keys($contactIds)) as $contactId => $people) {
            foreach ($this->personSets($people) as $sets) {
                $byContact[$contactId] ??= self::emptySets();
                self::merge($byContact[$contactId], $sets);
            }
        }

        $this->loadCatalog();
        $out = [];
        foreach ($rows as $id => $m) {
            $sets = $byContact[(int) self::get($m, 'contact_id')] ?? self::emptySets();
            $own = $this->masters[(int) self::get($m, 'product_master_id')] ?? null;
            if ($own !== null) {
                $product = $this->productOf($own);
                if ($product !== null) {
                    $sets[self::PRODUCT] = [$product => ['label' => $this->masters[$product]['name']]];
                }
                if ($own['kind'] === 'sub_product') {
                    $sets[self::SUB_PRODUCT] = [$own['id'] => $this->subEntry($own)];
                }
            }
            $out[$id] = $sets;
        }

        return $out;
    }

    /** The sets of every message of the tenant (the Messages queue is filtered and counted over all of them). @return array<int, array<string, mixed>> */
    public function tenantMessageSets(): array
    {
        if (! $this->has('gtm_outreach_messages')) {
            return [];
        }
        $cols = $this->pick('gtm_outreach_messages', ['id', 'contact_id', 'product_master_id']);
        if (! in_array('id', $cols, true) || ! in_array('sub_institute_id', $this->cols('gtm_outreach_messages'), true)) {
            return [];
        }

        $query = DB::table('gtm_outreach_messages as m')->where('m.sub_institute_id', $this->tenant);
        // Only the messages the queue can SHOW: one whose GTM contact or account no longer exists is counted by the old status tabs but is never listed, and an option that promises
        // rows the list does not show is a broken filter (found on dev: "Not recorded (3)" led to an empty queue).
        if ($this->has('gtm_contacts') && $this->has('gtm_accounts') && in_array('contact_id', $cols, true) && in_array('account_id', $this->cols('gtm_outreach_messages'), true)) {
            $query->whereExists(fn ($c) => $c->from('gtm_contacts as c')->whereColumn('c.id', 'm.contact_id')->where('c.sub_institute_id', $this->tenant))
                ->whereExists(fn ($a) => $a->from('gtm_accounts as a')->whereColumn('a.id', 'm.account_id')->where('a.sub_institute_id', $this->tenant));
        }

        return $this->messageSets($query->orderBy('m.id')->get(array_map(fn (string $column) => 'm.' . $column, $cols)));
    }

    // ── the answer: options with counts ──────────────────────────────────────────

    /**
     * The options of the four filters with live counts: `{products, subProducts, icps, regions, notRecorded, active}`. Each facet is counted over the rows that pass the OTHER three,
     * every active product and sub-product of the organisation and every ICP is offered,
     * with 0 when no row has it (owner, 25 Dec 2026), and "Not recorded" is the number of those rows with nothing in that facet.
     *
     * @param  array<int, array<string, mixed>>  $setsById
     * @param  array<string, ?string>  $selection
     * @return array<string, mixed>
     */
    public function answer(array $setsById, array $selection): array
    {
        ksort($setsById);
        $lists = [];
        $none = [];
        foreach (self::FACETS as $facet) {
            $counts = [];
            $labels = [];
            $parents = [];
            $missing = 0;
            foreach ($setsById as $sets) {
                if (! self::passes($sets, $selection, $facet)) {
                    continue;
                }
                $set = $sets[$facet] ?? [];
                if ($set === []) {
                    $missing++;

                    continue;
                }
                foreach ($set as $value => $meta) {
                    $key = (string) $value;
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $labels[$key] ??= (string) $meta['label'];
                    if ($facet === self::SUB_PRODUCT && ! isset($parents[$key]) && ($meta['productId'] ?? null) !== null) {
                        $parents[$key] = (int) $meta['productId'];
                    }
                }
            }
            $chosen = $selection[$facet] ?? null;
            if ($chosen !== null && $chosen !== self::NONE && ! isset($counts[$chosen])) {
                $counts[$chosen] = 0;
                $labels[$chosen] = $this->labelOf($facet, $chosen);
                if ($facet === self::SUB_PRODUCT && ($parent = $this->parentOf($chosen)) !== null) {
                    $parents[$chosen] = $parent;
                }
            }
            foreach ($this->catalogValues($facet) as $key => $entry) {
                $key = (string) $key;
                $counts[$key] ??= 0;
                $labels[$key] ??= $entry['label'];
                if (($entry['productId'] ?? null) !== null) {
                    $parents[$key] ??= (int) $entry['productId'];
                }
            }
            $none[$facet] = $missing;
            $lists[$facet] = $this->options($facet, $counts, $labels, $parents, $chosen);
        }

        return [
            'products' => $lists[self::PRODUCT], 'subProducts' => $lists[self::SUB_PRODUCT], 'icps' => $lists[self::ICP], 'regions' => $lists[self::REGION],
            'notRecorded' => ['products' => $none[self::PRODUCT], 'subProducts' => $none[self::SUB_PRODUCT], 'icps' => $none[self::ICP], 'regions' => $none[self::REGION]],
            'active' => ['product' => $selection[self::PRODUCT] ?? null, 'subProduct' => $selection[self::SUB_PRODUCT] ?? null, 'icp' => $selection[self::ICP] ?? null, 'region' => $selection[self::REGION] ?? null],
        ];
    }

    /**
     * Everything the organisation can choose in a filter, whether or not a row has it: its active products and sub-products (the shared ones only for an organisation that owns
     * the built-in Products) and the three ICPs. Regions have no catalogue: they are the places the rows name.
     *
     * @return array<int|string, array{label: string, productId?: ?int}>
     */
    private function catalogValues(string $facet): array
    {
        if ($facet === self::ICP) {
            return array_map(fn (string $label) => ['label' => $label], self::ICP_LABELS);
        }
        if ($facet !== self::PRODUCT && $facet !== self::SUB_PRODUCT) {
            return [];
        }
        $this->loadCatalog();
        $shared = in_array($this->tenant, array_map('intval', ProductIsolation::builtinOwners()), true);
        $out = [];
        foreach ($this->masters as $id => $master) {
            if ($master['kind'] !== ($facet === self::PRODUCT ? 'product' : 'sub_product') || ! $master['active'] || ($master['shared'] && ! $shared)) {
                continue;
            }
            $out[$id] = $facet === self::PRODUCT ? ['label' => $master['name']] : $this->subEntry($master);
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, string>  $labels
     * @param  array<string, int>  $parents
     * @return list<array<string, mixed>>
     */
    private function options(string $facet, array $counts, array $labels, array $parents, ?string $chosen): array
    {
        $rows = [];
        foreach ($counts as $value => $count) {
            $value = (string) $value;
            $row = ['value' => $value, 'label' => $labels[$value] ?? $value, 'count' => $count];
            if ($facet === self::SUB_PRODUCT) {
                $row['productId'] = $parents[$value] ?? null;
            }
            $rows[] = $row;
        }
        $byName = fn (array $a, array $b) => [mb_strtolower($a['label']), $a['value']] <=> [mb_strtolower($b['label']), $b['value']];
        if ($facet === self::ICP) {
            $order = array_flip(array_keys(self::ICP_LABELS));
            usort($rows, fn (array $a, array $b) => ($order[$a['value']] ?? 99) <=> ($order[$b['value']] ?? 99) ?: $byName($a, $b));
        } elseif ($facet === self::REGION) {
            usort($rows, fn (array $a, array $b) => ($b['count'] <=> $a['count']) ?: $byName($a, $b));
            if (count($rows) > self::REGION_LIMIT) {
                $top = array_slice($rows, 0, self::REGION_LIMIT);
                $keep = array_values(array_filter($rows, fn (array $r) => $r['value'] === $chosen));
                $rows = $chosen !== null && $keep !== [] && ! in_array($chosen, array_column($top, 'value'), true) ? array_merge($top, $keep) : $top;
            }
        } else {
            usort($rows, $byName);
        }

        return $rows;
    }

    // ── one signal, one company ──────────────────────────────────────────────────

    /** The union of a company's signals, plus the company's own state and the parts of its location. @return array<string, array<int|string, mixed>> */
    private function companyTotals(int $companyId, mixed $state, mixed $location): array
    {
        $sets = self::emptySets();
        foreach ($this->signalIdsByCompany[$companyId] ?? [] as $signalId) {
            self::merge($sets, $this->signalSets[$signalId]);
        }
        if (isset($this->companyScope[$companyId])) {
            self::merge($sets, $this->scopeSets($this->companyScope[$companyId]));
        }
        self::merge($sets, [self::REGION => self::regionSet(array_merge(self::textTokens($state), self::textTokens($location)))]);

        return $sets;
    }

    /** @param list<int> $companyIds */
    private function loadScope(array $companyIds): void
    {
        $table = 'g2g_company_scope';
        if (! $this->has($table) || array_diff(['company_id', 'sub_institute_id', 'product_master_id', 'sub_product_value', 'customer_model'], $this->cols($table)) !== []) {
            return;
        }
        $need = array_values(array_diff($companyIds, array_keys($this->scopeLoaded)));
        foreach (array_chunk($need, self::CHUNK) as $chunk) {
            foreach (DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('company_id', $chunk)->get(['company_id', 'product_master_id', 'sub_product_value', 'customer_model']) as $row) {
                $this->companyScope[(int) $row->company_id] = $row;
            }
            foreach ($chunk as $companyId) {
                $this->scopeLoaded[$companyId] = true;
            }
        }
    }

    /** The sets of a company's filed-under scope, in the very shape a signal gives. @return array<string, array<int|string, mixed>> */
    private function scopeSets(object $s): array
    {
        $this->loadCatalog();
        $sets = self::emptySets();
        $master = $this->masters[(int) ($s->product_master_id ?? 0)] ?? null;
        $productId = $master !== null ? $this->productOf($master) : null;
        if ($productId !== null) {
            $sets[self::PRODUCT][$productId] = ['label' => $this->masters[$productId]['name']];
        }
        $sub = trim((string) ($s->sub_product_value ?? ''));
        if ($sub !== '') {
            if (ctype_digit($sub) && isset($this->masters[(int) $sub]) && $this->masters[(int) $sub]['kind'] === 'sub_product') {
                $sets[self::SUB_PRODUCT][(int) $sub] = $this->subEntry($this->masters[(int) $sub]);
            } elseif (str_starts_with($sub, 'offer:')) {
                [$value, $entry] = $this->subOfCode(substr($sub, 6), $productId);
                $sets[self::SUB_PRODUCT][$value] = $entry;
            }
        }
        $model = mb_strtolower(trim((string) ($s->customer_model ?? '')));
        if (isset(self::ICP_LABELS[$model])) {
            $sets[self::ICP][$model] = ['label' => self::ICP_LABELS[$model]];
        }

        return $sets;
    }

    /**
     * What an import may file its companies under, from the three filter values the Outreach screen holds (`product` = a product master id, `sub_product` = a sub-product master id
     * or `offer:<code>`, `icp` = a customer model). Only values this organisation's catalogue knows are kept; anything else is reported, never stored.
     *
     * @param  array<string, mixed>  $in
     * @return array{scope: array{product_master_id: ?int, sub_product_value: ?string, customer_model: ?string}, problems: list<string>}
     */
    public function normaliseScope(array $in): array
    {
        $this->loadCatalog();
        $out = ['product_master_id' => null, 'sub_product_value' => null, 'customer_model' => null];
        $problems = [];

        $product = trim((string) ($in['product'] ?? ''));
        if ($product !== '' && $product !== 'none') {
            $master = ctype_digit($product) ? ($this->masters[(int) $product] ?? null) : null;
            $id = $master !== null ? $this->productOf($master) : null;
            $id !== null ? $out['product_master_id'] = $id : $problems[] = 'The product you chose is not one of your products.';
        }
        $sub = trim((string) ($in['sub_product'] ?? ''));
        if ($sub !== '' && $sub !== 'none') {
            if (ctype_digit($sub) && isset($this->masters[(int) $sub]) && $this->masters[(int) $sub]['kind'] === 'sub_product') {
                $out['sub_product_value'] = $sub;
                $out['product_master_id'] ??= $this->productOf($this->masters[(int) $sub]);
            } elseif (str_starts_with($sub, 'offer:') && trim(substr($sub, 6)) !== '' && mb_strlen($sub) <= 100) {
                $out['sub_product_value'] = $sub;
            } else {
                $problems[] = 'The sub-product you chose is not one of your sub-products.';
            }
        }
        $icp = mb_strtolower(trim((string) ($in['icp'] ?? '')));
        if ($icp !== '' && $icp !== 'none') {
            isset(self::ICP_LABELS[$icp]) ? $out['customer_model'] = $icp : $problems[] = 'The ICP you chose is not one of the customer types.';
        }

        return ['scope' => $out, 'problems' => $problems];
    }

    /**
     * What one signal says. Product: its product_master_id (a sub-product resolves to its parent product), else its product_key matched to a product master (product_key or signal_key);
     * Sub-product: the offer code (offer_id, else relevant_offer_id) resolved through the offers to a sub-product master, or `offer:<code>` when no master exists, plus its own
     * product_master_id when that is a sub-product; ICP: its customer model when it is one of the three; Region: the country, state and city of every entry of its region_scope.
     *
     * @return array<string, array<int|string, mixed>>
     */
    private function signalOf(object $s): array
    {
        $this->loadCatalog();
        $sets = self::emptySets();

        $master = $this->masters[(int) ($s->product_master_id ?? 0)] ?? null;
        $productId = $master !== null ? $this->productOf($master) : null;
        if ($productId === null) {
            $key = mb_strtolower(trim((string) ($s->product_key ?? '')));
            $byKey = $key !== '' && isset($this->masterByKey[$key]) ? $this->masters[$this->masterByKey[$key]] : null;
            $productId = $byKey !== null ? $this->productOf($byKey) : null;
        }
        if ($productId !== null) {
            $sets[self::PRODUCT][$productId] = ['label' => $this->masters[$productId]['name']];
        }

        if ($master !== null && $master['kind'] === 'sub_product') {
            $sets[self::SUB_PRODUCT][$master['id']] = $this->subEntry($master);
        }
        foreach ([$s->offer_id ?? null, $s->relevant_offer_id ?? null] as $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }
            [$value, $entry] = $this->subOfCode($code, $productId);
            $sets[self::SUB_PRODUCT][$value] ??= $entry;

            break;   // COALESCE(offer_id, relevant_offer_id): the first filled one
        }

        $model = mb_strtolower(trim((string) ($s->customer_model ?? '')));
        if (isset(self::ICP_LABELS[$model])) {
            $sets[self::ICP][$model] = ['label' => self::ICP_LABELS[$model]];
        }

        $sets[self::REGION] = self::regionSet(self::scopeTokens($s->region_scope ?? null));

        return $sets;
    }

    /** @param array{id: int, kind: string, parent: ?int, name: string, offer_row: ?int} $master @return array{label: string, productId: ?int} */
    private function subEntry(array $master): array
    {
        return ['label' => $master['name'], 'productId' => $this->productOf($master)];
    }

    /** @return array{0: string, 1: array{label: string, productId: ?int}} the value and the entry of an offer code */
    private function subOfCode(string $code, ?int $signalProduct): array
    {
        $offers = $this->offersByCode[mb_strtolower($code)] ?? [];
        foreach ($offers as $offer) {
            $masterId = $this->subByOfferRow[$offer['id']] ?? null;
            if ($masterId !== null && isset($this->masters[$masterId])) {
                return [(string) $masterId, $this->subEntry($this->masters[$masterId])];
            }
        }
        if ($offers !== []) {
            $offer = $offers[0];
            $parent = $this->productByPortfolio[mb_strtolower(trim($offer['parent']))] ?? $signalProduct;

            return ['offer:' . $offer['code'], ['label' => $offer['name'] !== '' ? $offer['name'] : $offer['code'], 'productId' => $parent]];
        }

        return ['offer:' . $code, ['label' => $code, 'productId' => $signalProduct]];
    }

    /** The product a master stands for: itself, or the parent product of a sub-product; null for anything else. @param array{id: int, kind: string, parent: ?int, name: string, offer_row: ?int} $master */
    private function productOf(array $master): ?int
    {
        if ($master['kind'] === 'product') {
            return $master['id'];
        }
        if ($master['kind'] === 'sub_product' && $master['parent'] !== null && ($parent = $this->masters[$master['parent']] ?? null) !== null && $parent['kind'] === 'product') {
            return $parent['id'];
        }

        return null;
    }

    // ── the words of a value that no row has (a chosen option at zero) ───────────

    private function labelOf(string $facet, string $value): string
    {
        $this->loadCatalog();
        if ($facet === self::PRODUCT) {
            return $this->masters[(int) $value]['name'] ?? $value;
        }
        if ($facet === self::SUB_PRODUCT) {
            if (str_starts_with($value, 'offer:')) {
                $code = substr($value, 6);
                $offer = ($this->offersByCode[mb_strtolower($code)] ?? [])[0] ?? null;

                return $offer !== null && $offer['name'] !== '' ? $offer['name'] : $code;
            }

            return $this->masters[(int) $value]['name'] ?? $value;
        }
        if ($facet === self::ICP) {
            return self::ICP_LABELS[$value] ?? $value;
        }

        return $value;
    }

    private function parentOf(string $value): ?int
    {
        $this->loadCatalog();
        if (str_starts_with($value, 'offer:')) {
            $offer = ($this->offersByCode[mb_strtolower(substr($value, 6))] ?? [])[0] ?? null;

            return $offer !== null ? ($this->productByPortfolio[mb_strtolower(trim($offer['parent']))] ?? null) : null;
        }

        return isset($this->masters[(int) $value]) ? $this->productOf($this->masters[(int) $value]) : null;
    }

    // ── regions (pure) ───────────────────────────────────────────────────────────

    /** How a place is compared: lower-cased, trimmed, runs of spaces collapsed. */
    public static function regionKey(string $text): string
    {
        // "&" and "and" are the same word: Jammu & Kashmir and Jammu and Kashmir are one region.
        return mb_strtolower(trim(str_replace('&', 'and', preg_replace('/\s+/u', ' ', $text) ?? $text)));
    }

    /**
     * The places a region_scope JSON names: the country, state and city of every entry (a list of entries, one entry, or a plain word). Junk is skipped by regionSet().
     *
     * @return list<string>
     */
    public static function scopeTokens(mixed $scope): array
    {
        $data = $scope;
        if (is_string($scope)) {
            $text = trim($scope);
            if ($text === '') {
                return [];
            }
            $data = json_decode($text, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return str_starts_with($text, '[') || str_starts_with($text, '{') ? [] : [$text];   // not JSON: a plain place, unless it is broken JSON
            }
        }
        if (is_string($data)) {
            return [$data];
        }
        if (! is_array($data)) {
            return [];
        }
        $entries = array_is_list($data) ? $data : [$data];
        $out = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                $out[] = $entry;
            } elseif (is_array($entry)) {
                foreach (['country', 'state', 'city'] as $part) {
                    if (isset($entry[$part]) && is_string($entry[$part])) {
                        $out[] = $entry[$part];
                    }
                }
            }
        }

        return $out;
    }

    /** The comma-separated parts of a free-text place (`Nagpur, Maharashtra` gives both). @return list<string> */
    public static function textTokens(mixed $text): array
    {
        return is_string($text) && trim($text) !== '' ? explode(',', $text) : [];
    }

    /**
     * Tokens to a region set: keyed by regionKey(), labelled with the first spelling seen. Empty, numeric-only (a postcode, a year), over-60-character tokens are skipped, and so is the
     * word "none" (it would collide with the Not recorded choice).
     *
     * @param  list<string>  $tokens
     * @return array<string, array{label: string}>
     */
    public static function regionSet(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $token) {
            $label = trim(preg_replace('/\s+/u', ' ', $token) ?? $token);
            // A postcode written after the place ("Gujarat - 380060") is not part of the place.
            $label = trim(preg_replace('/\s*[-\x{2013}\x{2014}]\s*\d{5,6}$/u', '', $label) ?? $label);
            if ($label === '' || mb_strlen($label) > self::MAX_TOKEN || preg_match('/^[\d\s.,\/\-]+$/u', $label) === 1) {
                continue;
            }
            $key = self::regionKey($label);
            if ($key === self::NONE || in_array($key, self::PLACEHOLDERS, true)) {
                continue;
            }
            $out[$key] ??= ['label' => $label];
        }

        return $out;
    }

    // ── the canonical place (Region > State > City) ─────────────────────────────

    /**
     * Our state and city ids of companies, read from the companies' OWN columns (never from the old text tokens): id => {state, city}, null where the company records none.
     * Empty on a host that has not run the database step (the filter bar then answers `available: false`). The Region facet above is unchanged.
     *
     * @param  list<int>  $companyIds
     * @return array<int, array{state: ?int, city: ?int}>
     */
    public function placeOfCompanies(array $companyIds): array
    {
        $cols = GeoWriter::columns('company');
        $table = 'g2g_companies';
        if ($companyIds === [] || ! GeoWriter::ready('company') || ! $this->has($table) || ! in_array('sub_institute_id', $this->cols($table), true)) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $companyIds))), self::CHUNK) as $chunk) {
            $q = DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('id', $chunk);
            if (in_array('deleted_at', $this->cols($table), true)) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->get(['id', $cols['state'], $cols['city']]) as $row) {
                $out[(int) $row->id] = ['state' => $row->{$cols['state']} !== null ? (int) $row->{$cols['state']} : null, 'city' => $row->{$cols['city']} !== null ? (int) $row->{$cols['city']} : null];
            }
        }

        return $out;
    }

    /**
     * The place of people: their OWN state and city when they have one, else the company's (a person found for a company is at that company).
     *
     * @param  iterable<array<string, mixed>|object>  $people  each with id, company_id and (when this host has them) state_id, city_id
     * @return array<int, array{state: ?int, city: ?int}> person id => place
     */
    public function placeOfPeople(iterable $people): array
    {
        $rows = [];
        $companyIds = [];
        foreach ($people as $p) {
            $rows[(int) self::get($p, 'id')] = $p;
            $companyIds[] = (int) self::get($p, 'company_id');
        }
        $companies = $this->placeOfCompanies(array_values(array_filter(array_unique($companyIds))));
        $out = [];
        foreach ($rows as $id => $p) {
            $state = self::get($p, 'state_id');
            $city = self::get($p, 'city_id');
            $own = $state !== null || $city !== null ? ['state' => $state !== null ? (int) $state : null, 'city' => $city !== null ? (int) $city : null] : null;
            $out[$id] = $own ?? ($companies[(int) self::get($p, 'company_id')] ?? ['state' => null, 'city' => null]);
        }

        return $out;
    }

    /**
     * The place of messages: the place of the person behind the message's GTM contact (a contact that is not a signal contact has none).
     *
     * @param  iterable<array<string, mixed>|object>  $messages  each with id and contact_id
     * @return array<int, array{state: ?int, city: ?int}> message id => place
     */
    public function placeOfMessages(iterable $messages): array
    {
        $rows = [];
        $contactIds = [];
        foreach ($messages as $m) {
            $rows[(int) self::get($m, 'id')] = (int) self::get($m, 'contact_id');
            if ((int) self::get($m, 'contact_id') > 0) {
                $contactIds[(int) self::get($m, 'contact_id')] = true;
            }
        }
        $byContact = [];
        foreach ($this->peopleOfContacts(array_keys($contactIds)) as $contactId => $people) {
            $places = $this->placeOfPeople($people);
            $named = array_values(array_filter($places, fn (array $p) => $p['state'] !== null || $p['city'] !== null));
            $byContact[$contactId] = $named[0] ?? ['state' => null, 'city' => null];
        }
        $out = [];
        foreach ($rows as $id => $contactId) {
            $out[$id] = $byContact[$contactId] ?? ['state' => null, 'city' => null];
        }

        return $out;
    }

    /** The place of every message of the organisation that the queue can show (the same rows as tenantMessageSets). @return array<int, array{state: ?int, city: ?int}> */
    public function tenantMessagePlaces(): array
    {
        if (! $this->has('gtm_outreach_messages')) {
            return [];
        }
        $cols = $this->pick('gtm_outreach_messages', ['id', 'contact_id']);
        if (! in_array('id', $cols, true) || ! in_array('sub_institute_id', $this->cols('gtm_outreach_messages'), true)) {
            return [];
        }
        $query = DB::table('gtm_outreach_messages as m')->where('m.sub_institute_id', $this->tenant);
        if ($this->has('gtm_contacts') && $this->has('gtm_accounts') && in_array('contact_id', $cols, true) && in_array('account_id', $this->cols('gtm_outreach_messages'), true)) {
            $query->whereExists(fn ($c) => $c->from('gtm_contacts as c')->whereColumn('c.id', 'm.contact_id')->where('c.sub_institute_id', $this->tenant))
                ->whereExists(fn ($a) => $a->from('gtm_accounts as a')->whereColumn('a.id', 'm.account_id')->where('a.sub_institute_id', $this->tenant));
        }

        return $this->placeOfMessages($query->orderBy('m.id')->get(array_map(fn (string $column) => 'm.' . $column, $cols)));
    }

    /**
     * The (state, city, count) groups GeoFacets turns into honest option counts, from places by row id (only the rows in `$ids` when given).
     *
     * @param  array<int, array{state: ?int, city: ?int}>  $places
     * @param  list<int>|null  $ids
     * @return list<array{state_id: int|null, city_id: int|null, n: int}>
     */
    public static function placeGroups(array $places, ?array $ids = null): array
    {
        $groups = [];
        foreach ($ids === null ? array_keys($places) : $ids as $id) {
            $p = $places[$id] ?? ['state' => null, 'city' => null];
            $key = ($p['state'] ?? 'n') . '|' . ($p['city'] ?? 'n');
            $groups[$key] ??= ['state_id' => $p['state'] ?? null, 'city_id' => $p['city'] ?? null, 'n' => 0];
            $groups[$key]['n']++;
        }

        return array_values($groups);
    }

    // ── reading ──────────────────────────────────────────────────────────────────

    /** @param list<int> $companyIds @param list<int> $signalIds */
    private function loadSignals(array $companyIds, array $signalIds): void
    {
        $table = 'g2g_company_opportunities';
        if (! $this->has($table)) {
            return;
        }
        $cols = $this->pick($table, ['id', 'company_id', 'product_master_id', 'product_key', 'offer_id', 'relevant_offer_id', 'customer_model', 'region_scope']);
        $all = $this->cols($table);
        if (! in_array('id', $cols, true) || ! in_array('company_id', $cols, true) || ! in_array('sub_institute_id', $all, true)) {
            return;
        }
        $deleted = in_array('deleted_at', $all, true);

        $need = array_values(array_diff($companyIds, array_keys($this->companyLoaded)));
        foreach (array_chunk($need, self::CHUNK) as $chunk) {
            $q = DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('company_id', $chunk);
            if ($deleted) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->orderBy('id')->get($cols) as $row) {
                $id = (int) $row->id;
                $this->signalSets[$id] ??= $this->signalOf($row);
                $this->signalIdsByCompany[(int) $row->company_id][] = $id;
            }
            foreach ($chunk as $companyId) {
                $this->companyLoaded[$companyId] = true;
            }
        }

        $need = array_values(array_diff($signalIds, array_keys($this->signalSets)));
        foreach (array_chunk($need, self::CHUNK) as $chunk) {
            $q = DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('id', $chunk);
            if ($deleted) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->get($cols) as $row) {
                $this->signalSets[(int) $row->id] ??= $this->signalOf($row);
            }
        }
    }

    /** @param list<int> $companyIds @return array<int, array{state: mixed, location: mixed}> the place of each (not deleted) company */
    private function companyPlaces(array $companyIds): array
    {
        $table = 'g2g_companies';
        if ($companyIds === [] || ! $this->has($table)) {
            return [];
        }
        $all = $this->cols($table);
        $cols = $this->pick($table, ['id', 'state', 'location']);
        if (! in_array('id', $cols, true) || ! in_array('sub_institute_id', $all, true)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($companyIds, self::CHUNK) as $chunk) {
            $q = DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('id', $chunk);
            if (in_array('deleted_at', $all, true)) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->get($cols) as $row) {
                $out[(int) $row->id] = ['state' => $row->state ?? null, 'location' => $row->location ?? null];
            }
        }

        return $out;
    }

    /** The signal contacts behind GTM contacts. @param list<int> $contactIds @return array<int, list<object>> gtm contact id => its people */
    private function peopleOfContacts(array $contactIds): array
    {
        $table = 'g2g_signal_contacts';
        if ($contactIds === [] || ! $this->has($table)) {
            return [];
        }
        $all = $this->cols($table);
        $cols = $this->pick($table, ['id', 'company_id', 'opportunity_id', 'location', 'gtm_contact_id', 'state_id', 'city_id']);
        if (! in_array('id', $cols, true) || ! in_array('gtm_contact_id', $cols, true) || ! in_array('sub_institute_id', $all, true)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($contactIds, self::CHUNK) as $chunk) {
            $q = DB::table($table)->where('sub_institute_id', $this->tenant)->whereIn('gtm_contact_id', $chunk);
            if (in_array('deleted_at', $all, true)) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->orderBy('id')->get($cols) as $row) {
                $out[(int) $row->gtm_contact_id][] = $row;
            }
        }

        return $out;
    }

    /** The product master (the organisation's own and the shared rows) and the offers, read once. */
    private function loadCatalog(): void
    {
        if ($this->catalogLoaded) {
            return;
        }
        $this->catalogLoaded = true;

        $table = 'g2g_product_master';
        $cols = $this->has($table) ? $this->pick($table, ['id', 'sub_institute_id', 'product_key', 'kind', 'parent_id', 'name', 'signal_key', 'portfolio_name', 'offer_row_id', 'status']) : [];
        if (array_diff(['id', 'sub_institute_id', 'kind', 'name'], $cols) === []) {
            // Shared rows first, so the organisation's own row wins a clash on a key.
            $rows = DB::table($table)->whereIn('sub_institute_id', [$this->tenant, 0])->orderByRaw('CASE WHEN sub_institute_id = 0 THEN 0 ELSE 1 END')->orderBy('id')->get($cols);
            foreach ($rows as $r) {
                $id = (int) $r->id;
                $this->masters[$id] = ['id' => $id, 'kind' => (string) $r->kind, 'parent' => ($r->parent_id ?? null) ? (int) $r->parent_id : null, 'name' => (string) $r->name,
                    'offer_row' => ($r->offer_row_id ?? null) ? (int) $r->offer_row_id : null,
                    'active' => in_array($r->status ?? null, [null, '', 'active'], true), 'shared' => (int) $r->sub_institute_id === 0];
                if ($r->kind === 'sub_product' && ($r->offer_row_id ?? null)) {
                    $this->subByOfferRow[(int) $r->offer_row_id] = $id;
                }
                if ($r->kind === 'product' && trim((string) ($r->portfolio_name ?? '')) !== '') {
                    $this->productByPortfolio[mb_strtolower(trim((string) $r->portfolio_name))] = $id;
                }
            }
            // signal_key first, product_key after it, so a product_key wins a clash between the two.
            foreach (['signal_key', 'product_key'] as $keyColumn) {
                foreach ($rows as $r) {
                    $key = mb_strtolower(trim((string) ($r->{$keyColumn} ?? '')));
                    if ($key !== '' && in_array($r->kind, ['product', 'sub_product'], true)) {
                        $this->masterByKey[$key] = (int) $r->id;
                    }
                }
            }
        }

        $table = 'g2g_product_offers';
        $cols = $this->has($table) ? $this->pick($table, ['id', 'sub_institute_id', 'offer_id', 'name', 'parent_product']) : [];
        if (array_diff(['id', 'offer_id'], $cols) === []) {
            $q = DB::table($table);
            if (in_array('sub_institute_id', $cols, true)) {
                $q->where(fn ($w) => $w->where('sub_institute_id', $this->tenant)->orWhereNull('sub_institute_id')->orWhere('sub_institute_id', 0));
                $q->orderByRaw('CASE WHEN sub_institute_id = ? THEN 0 ELSE 1 END', [$this->tenant]);
            }
            foreach ($q->orderBy('id')->get($cols) as $o) {
                $code = trim((string) $o->offer_id);
                if ($code !== '') {
                    $this->offersByCode[mb_strtolower($code)][] = ['id' => (int) $o->id, 'code' => $code, 'name' => trim((string) ($o->name ?? '')), 'parent' => (string) ($o->parent_product ?? '')];
                }
            }
        }
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    /** @return list<string> every column of a table that exists on this host (the portable listing) */
    private function cols(string $table): array
    {
        return $this->columns[$table] ??= $this->has($table) ? ColumnExists::all($table) : [];
    }

    /** @param list<string> $wanted @return list<string> the wanted columns this host has, in the wanted order */
    private function pick(string $table, array $wanted): array
    {
        return array_values(array_intersect($wanted, $this->cols($table)));
    }

    /** @param array<string, mixed>|object $row */
    private static function get(array|object $row, string $key): mixed
    {
        return is_array($row) ? ($row[$key] ?? null) : ($row->{$key} ?? null);
    }

    /**
     * Union of sets, the first label (and the first known parent product) wins.
     *
     * @param  array<string, array<int|string, array<string, mixed>>>  $into
     * @param  array<string, array<int|string, array<string, mixed>>>  $from
     */
    private static function merge(array &$into, array $from): void
    {
        foreach ($from as $facet => $entries) {
            foreach ($entries as $value => $meta) {
                if (! isset($into[$facet][$value])) {
                    $into[$facet][$value] = $meta;
                } elseif (($into[$facet][$value]['productId'] ?? null) === null && ($meta['productId'] ?? null) !== null) {
                    $into[$facet][$value]['productId'] = $meta['productId'];
                }
            }
        }
    }
}
