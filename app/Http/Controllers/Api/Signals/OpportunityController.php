<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Crm\Leads\LeadFactory;
use App\Domain\Crm\Leads\LeadLinks;
use App\Domain\Crm\Leads\LeadSignalEvidence;
use App\Domain\Crm\Records\RecordNote;
use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Market\QualificationGate;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\DateStatus;
use App\Domain\Signals\Opportunities\FeedFilters;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Signals\Support\SourceUrl;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\ProductProfileService;
use App\Domain\Signals\Opportunities\ResearchRun;
use App\Domain\Signals\Opportunities\SearchProviderFactory;
use App\Domain\Signals\SignalRunner;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Jobs\RunOpportunityResearchJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * ScholarClone daily research and the buying-signal feed.
 *
 * Tenant identity comes from the token only. Another organisation's record is answered
 * exactly like a missing one (404). Nothing here contacts a company or performs a sales
 * action; the review actions only change the record's own status.
 */
class OpportunityController extends Controller
{
    use ResolvesApiIdentity;

    /** The original screen's URL actions => the decision each one records (SignalReviewService turns it into the stored status). */
    private const REVIEW_ACTIONS = ['review' => 'reviewed', 'dismiss' => 'dismissed', 'follow-up' => 'follow_up'];

    public function __construct(private readonly ProductProfileService $profiles)
    {
    }

    // ── product profile ──────────────────────────────────────────────────────

    public function showProfile(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $profile = ProductProfile::where('sub_institute_id', $identity['sub_institute_id'])->first();

        return response()->json(['status' => 1, 'data' => [
            'profile' => $profile,
            'completeness' => $this->profiles->completeness($profile),
            'defaults' => [
                'schedule_time' => config('signals.opportunities.default_schedule_time'),
                'timezone' => config('signals.timezone'),
                'recency_days' => config('signals.opportunities.default_recency_days'),
            ],
        ]]);
    }

    public function saveProfile(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $list = ['nullable', 'array', 'max:30'];
        $v = Validator::make($request->all(), [
            'product_name' => 'nullable|string|max:191',
            'description' => 'nullable|string|max:4000',
            'problems_solved' => 'nullable|string|max:4000',
            'features' => 'nullable|string|max:4000',
            'target_industries' => $list, 'target_industries.*' => 'nullable|string|max:100',
            'target_company_types' => $list, 'target_company_types.*' => 'nullable|string|max:100',
            'target_markets' => $list, 'target_markets.*' => 'nullable|string|max:100',
            'keywords' => $list, 'keywords.*' => 'nullable|string|max:100',
            'excluded' => $list, 'excluded.*' => 'nullable|string|max:100',
            'competitors' => $list, 'competitors.*' => 'nullable|string|max:100',
            'target_company_size' => 'nullable|string|max:100',
            'ideal_customer_profile' => 'nullable|string|max:4000',
            'research_enabled' => 'nullable|boolean',
            'research_frequency' => 'nullable|in:daily,weekdays,weekly',
            'schedule_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'recency_days' => 'nullable|integer|min:1|max:365',
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => 'Validation failed', 'errors' => $v->errors()], 422);
        }

        $data = $v->validated();
        foreach (['target_industries', 'target_company_types', 'target_markets', 'keywords', 'excluded', 'competitors'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = array_values(array_unique(array_filter(array_map('trim', (array) $data[$key]), fn ($x) => $x !== '')));
            }
        }

        $profile = ProductProfile::firstOrNew(['sub_institute_id' => $identity['sub_institute_id']]);
        $profile->fill($data);
        $profile->updated_by = $identity['user_id'];

        // Research may only be switched on once the profile can support it. Refusing
        // here is what stops an empty profile from ever producing "personalised" results.
        $completeness = $this->profiles->completeness($profile);
        if ($profile->research_enabled && ! $completeness['complete']) {
            return response()->json([
                'status' => 0, 'message' => 'Complete the product profile before enabling daily research.',
                'missing' => $completeness['missing'],
            ], 422);
        }

        $profile->save();

        return response()->json(['status' => 1, 'data' => ['profile' => $profile, 'completeness' => $completeness]]);
    }

    // ── research runs ────────────────────────────────────────────────────────

    public function status(Request $request, SignalRunner $signals): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        \App\Domain\Signals\Opportunities\ResearchRunReaper::sweep($tenantId);   // a dead run is closed with a reason, never left "running"

        $profile = ProductProfile::where('sub_institute_id', $tenantId)->first();
        $completeness = $this->profiles->completeness($profile);
        $search = SearchProviderFactory::make($tenantId);

        // Readiness of the product the screen has selected: what is configured and what is still missing for discovery.
        $productStatus = null;
        $scopeKey = null;
        if ($request->query('product') !== null && $request->query('product') !== '') {
            $key = ProductCatalog::normalise((string) $request->query('product'), $tenantId);
            if ($key === null) {
                return response()->json(['status' => 0, 'code' => 'unknown_product', 'message' => 'Unknown product.'], 422);
            }
            $catalog = new ProductCatalog();
            $d = $catalog->describe($tenantId, $key);
            $model = strtolower(trim((string) $request->query('customer_model', 'b2b')));
            if (! in_array($model, ['b2b', 'b2c', 'b2g'], true)) {
                return response()->json(['status' => 0, 'code' => 'invalid_customer_model', 'message' => 'Choose B2B, B2C, or B2G.'], 422);
            }
            try {
                $statusRegion = \App\Domain\Signals\Support\RegionScope::fromInput($request->query('regions'));
            } catch (\App\Domain\Signals\Support\RegionInvalid $e) {
                return response()->json(['status' => 0, 'code' => 'invalid_region', 'message' => $e->getMessage()], 422);
            }
            $selectedOffer = trim((string) $request->query('offer_id', '')) ?: null;
            $hasRunScope = $request->query('customer_model') !== null || $request->query('offer_id') !== null || $request->query('regions') !== null;
            $scopeKey = $hasRunScope ? \App\Domain\Signals\Opportunities\ResearchRunScope::key($tenantId, $key, $selectedOffer, $model, $statusRegion?->selections()) : null;
            $modelStatus = ['ready' => true, 'missing' => []];
            if ($selectedOffer !== null) {
                $child = $catalog->subProduct($tenantId, $key, $selectedOffer, $model);
                if ($child['offer'] === null) {
                    return response()->json(['status' => 0, 'code' => 'unknown_sub_product', 'message' => 'That sub-product is not one of this product\'s products.'], 422);
                }
            }
            $productStatus = ['key' => $d['key'], 'label' => $d['label'], 'ready' => true, 'missing' => [], 'icp_models' => $d['icp_models']];
        }
        // With a product selected, the run shown is THAT product's (runs made before products were recorded are ScholarClone's). `busy_elsewhere`
        // tells the screen that another product's run holds the organisation's single run slot.
        $forProduct = fn ($q) => isset($key)
            ? $q->where(fn ($w) => $key === 'scholarclone' ? $w->whereNull('product_key')->orWhere('product_key', $key) : $w->where('product_key', $key))
                ->when($scopeKey !== null, fn ($w) => $this->runInScope($w, $scopeKey, $selectedOffer, $model, $statusRegion?->selections()))
            : $q;
        $latest = ResearchRun::where('sub_institute_id', $tenantId)->where($forProduct)->orderByDesc('id')->first();
        $success = ResearchRun::where('sub_institute_id', $tenantId)->where($forProduct)->whereIn('status', ['success', 'partial'])->orderByDesc('id')->first();
        $active = ResearchRun::where('sub_institute_id', $tenantId)->where('status', 'running')->orderByDesc('id')->first();
        $running = $active !== null && (! isset($key) || ($active->product_key ?? 'scholarclone') === $key)
            && ($scopeKey === null || $this->runIsInScope($active, $scopeKey, $selectedOffer, $model, $statusRegion?->selections()));
        $busyElsewhere = $active !== null && ! $running;
        $next = $profile ? $this->profiles->nextRun($profile) : null;

        return response()->json(['status' => 1, 'data' => [
            'requirements' => [
                'profile_complete' => $completeness['complete'],
                'profile_missing' => $completeness['missing'],
                'search_configured' => $search !== null && $search->isConfigured(),
                'search_driver' => $search?->name(),
                'ai_configured' => $signals->aiConfigured($tenantId),
                'research_enabled' => (bool) ($profile?->research_enabled),
            ],
            'product' => $productStatus,
            'running' => $running,
            'busy_elsewhere' => $busyElsewhere,
            'latest_run' => $latest ? $this->presentRun($latest) : null,
            'last_successful_run' => $success ? $this->presentRun($success) : null,
            'next_scheduled_at' => $next?->toIso8601String(),
            'daily_time' => config('signals.opportunities.default_schedule_time'),
            'timezone' => config('signals.timezone'),
        ]]);
    }

    public function runs(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        \App\Domain\Signals\Opportunities\ResearchRunReaper::sweep($identity['sub_institute_id']);
        $runs = ResearchRun::where('sub_institute_id', $identity['sub_institute_id'])->orderByDesc('id')->limit(60)->get();

        return response()->json(['status' => 1, 'data' => $runs->map(fn ($r) => $this->presentRun($r))->values()]);
    }

    /**
     * The dates a product has research to look back on: one entry per day (the application's timezone, `report_date`) on which at least one of
     * the product's runs finished successfully. "Successful" is the backend's existing rule (`last_successful_run`, `report_dates`): status
     * `success`, or `partial` (finished, with some searches or sources unavailable; its results are real and stored). Failed, skipped, timed-out
     * and still-running runs never make a date. A run with zero qualified opportunities still counts: running well and finding something are
     * separate. Runs made before products were recorded (no product) belong to no product and are not offered. Reads only; starts nothing.
     */
    public function runDates(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $allSignals = $request->boolean('all_signals');
        $productQuery = (string) $request->query('product', '');
        $isAllProducts = $productQuery === 'all';
        $key = null;
        if (! $isAllProducts) {
            $key = ProductCatalog::normalise($productQuery, $identity['sub_institute_id']);
            if ($key === null) {
                return response()->json(['status' => 0, 'code' => 'unknown_product', 'message' => 'Choose a product.'], 422);
            }
        }

        $model = strtolower(trim((string) $request->query('customer_model', 'b2b')));
        if (! in_array($model, ['b2b', 'b2c', 'b2g'], true)) {
            return response()->json(['status' => 0, 'code' => 'invalid_customer_model', 'message' => 'Choose B2B, B2C, or B2G.'], 422);
        }
        $offerId = trim((string) $request->query('offer_id', '')) ?: null;
        try {
            $regionScope = \App\Domain\Signals\Support\RegionScope::fromInput($request->query('regions'));
        } catch (\App\Domain\Signals\Support\RegionInvalid $e) {
            return response()->json(['status' => 0, 'code' => 'invalid_region', 'message' => $e->getMessage()], 422);
        }
        $hasRunScope = $request->query('customer_model') !== null || $request->query('offer_id') !== null || $request->query('regions') !== null;
        $scopeKey = (! $allSignals && $hasRunScope && $key !== null) ? \App\Domain\Signals\Opportunities\ResearchRunScope::key($identity['sub_institute_id'], $key, $offerId, $model, $regionScope?->selections()) : null;
        $runsQuery = ResearchRun::where('sub_institute_id', $identity['sub_institute_id']);
        if (! $isAllProducts && $key !== null) {
            $runsQuery->where('product_key', $key);
        }
        $runs = $runsQuery
            ->when($scopeKey !== null, fn ($q) => $this->runInScope($q, $scopeKey, $offerId, $model, $regionScope?->selections()))
            ->whereIn('status', self::SUCCESS_STATUSES)->whereNotNull('report_date')
            ->orderByDesc('report_date')->orderByDesc('id')->limit(500)->get(['id', 'report_date', 'status', 'completed_at', 'opportunities_qualified', 'queries_run', 'queries_failed', 'sources_found', 'companies_researched', 'opportunities_rejected', 'stage_message']);

        $dates = $runs->groupBy(fn ($r) => Carbon::parse($r->report_date)->toDateString())->map(fn ($day, $date) => [
            'date' => $date,
            'runs' => $day->count(),
            // The day's headline status: success only if every counted run was a clean success.
            'status' => $day->every(fn ($r) => $r->status === 'success') ? 'success' : 'partial',
            'last_completed_at' => $day->max('completed_at')?->toIso8601String(),
            'qualified' => (int) $day->sum('opportunities_qualified'),
            // What the day's runs did, so a day with no signals can say why (searches made, pages found, organisations looked at, checks failed).
            'searches' => (int) $day->sum('queries_run'),
            'sources' => (int) $day->sum('sources_found'),
            'organisations' => (int) $day->sum('companies_researched'),
            'rejected' => (int) $day->sum('opportunities_rejected'),
            'note' => $day->first()->stage_message,
        ]);

        // Days on which a person SAVED an opportunity by hand for this scope are days too (they have no run): counted under the day they were saved.
        $tz = (string) config('signals.timezone', 'Asia/Kolkata');
        $regionJson = \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($regionScope?->selections());
        $manualQuery = DB::table('g2g_company_opportunities')
            ->where('sub_institute_id', $identity['sub_institute_id'])->whereNull('research_run_id')->whereIn('import_source', [MarketImporter::MANUAL_SOURCE, 'manual']);
        if (! $isAllProducts && $key !== null) {
            $manualQuery->where('product_key', $key);
        }
        $manual = $manualQuery
            ->when(! $allSignals && $hasRunScope, function ($q) use ($model, $offerId, $regionJson) {
                $q->where('customer_model', $model);
                $offerId === null ? $q->whereNull('offer_id') : $q->where('offer_id', $offerId);
                $regionJson === null ? $q->whereNull('region_scope') : $q->where('region_scope', $regionJson);
            })
            ->orderByDesc('created_at')->limit(500)->pluck('created_at');
        foreach ($manual->groupBy(fn ($at) => Carbon::parse($at, config('app.timezone'))->setTimezone($tz)->toDateString()) as $day => $rows) {
            if ($dates->has($day)) {
                $dates[$day] = ['qualified' => $dates[$day]['qualified'] + $rows->count()] + $dates[$day];
            } else {
                $dates[$day] = ['date' => $day, 'runs' => 0, 'status' => 'manual', 'last_completed_at' => null, 'qualified' => $rows->count(),
                    'searches' => 0, 'sources' => 0, 'organisations' => 0, 'rejected' => 0, 'note' => 'Added by hand: no research ran for these.'];
            }
        }
        // Days on which a connector or an analysed page/document SAVED signals for this scope are days too (they have no run).
        $ingestedQuery = DB::table('g2g_company_opportunities')
            ->where('sub_institute_id', $identity['sub_institute_id'])->whereNull('research_run_id')
            ->where(fn ($y) => $y->whereNotNull('ingestion_source_id')->orWhere('import_source', 'like', 'ai:%'));
        if (! $isAllProducts && $key !== null) {
            $ingestedQuery->where('product_key', $key);
        }
        $ingested = $ingestedQuery
            ->when(! $allSignals && $hasRunScope, function ($q) use ($model, $offerId, $regionScope) {
                $q->where(fn ($m) => $m->where('customer_model', $model)->orWhereNull('customer_model')->orWhere('customer_model', ''));
                if ($offerId !== null) {
                    $q->where('offer_id', $offerId);
                }
                if ($regionScope !== null) {
                    $q->where(function ($w) use ($regionScope) {
                        $w->whereNull('region_scope')->orWhere('region_scope', '');
                        foreach ($regionScope->selections() as $place) {
                            $w->orWhereRaw("region_scope LIKE ? ESCAPE '!'", [self::regionLike($place)]);
                        }
                    });
                }
            })
            ->orderByDesc('created_at')->limit(1000)->pluck('created_at');
        foreach ($ingested->groupBy(fn ($at) => Carbon::parse($at, config('app.timezone'))->setTimezone($tz)->toDateString()) as $day => $rows) {
            if ($dates->has($day)) {
                $dates[$day] = ['qualified' => $dates[$day]['qualified'] + $rows->count()] + $dates[$day];
            } else {
                $dates[$day] = ['date' => $day, 'runs' => 0, 'status' => 'connector', 'last_completed_at' => null, 'qualified' => $rows->count(),
                    'searches' => 0, 'sources' => 0, 'organisations' => 0, 'rejected' => 0, 'note' => 'Found by connectors or analysed pages and documents: no research run.'];
            }
        }
        // API and CSV imports have no run and no ingestion link: they are days too, under the day they were saved.
        $importedQuery = DB::table('g2g_company_opportunities')
            ->where('sub_institute_id', $identity['sub_institute_id'])->whereNull('research_run_id')->whereNull('ingestion_source_id')
            ->where(fn ($y) => $y->whereNull('import_source')->orWhere(fn ($z) => $z->whereNotIn('import_source', [MarketImporter::MANUAL_SOURCE, 'manual'])->where('import_source', 'not like', 'ai:%')));
        if (! $isAllProducts && $key !== null) {
            $importedQuery->where('product_key', $key);
        }
        $imported = $importedQuery
            ->when(! $allSignals && $hasRunScope, function ($q) use ($model, $offerId, $regionJson) {
                $q->where('customer_model', $model);
                $offerId === null ? $q->whereNull('offer_id') : $q->where('offer_id', $offerId);
                $regionJson === null ? $q->whereNull('region_scope') : $q->where('region_scope', $regionJson);
            })
            ->whereNotNull('created_at')->orderByDesc('created_at')->limit(1000)->pluck('created_at');
        foreach ($imported->groupBy(fn ($at) => Carbon::parse($at, config('app.timezone'))->setTimezone($tz)->toDateString()) as $day => $rows) {
            if ($dates->has($day)) {
                $dates[$day] = ['qualified' => $dates[$day]['qualified'] + $rows->count()] + $dates[$day];
            } else {
                $dates[$day] = ['date' => $day, 'runs' => 0, 'status' => 'imported', 'last_completed_at' => null, 'qualified' => $rows->count(),
                    'searches' => 0, 'sources' => 0, 'organisations' => 0, 'rejected' => 0, 'note' => 'Imported by API or file: no research run.'];
            }
        }
        $dates = $dates->sortByDesc('date')->values();

        return response()->json(['status' => 1, 'data' => ['product' => $isAllProducts ? 'all' : $key, 'timezone' => config('signals.timezone'), 'dates' => $dates]]);
    }

    public function run(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        \App\Domain\Signals\Opportunities\ResearchRunReaper::sweep($tenantId);

        // Optional: scan ONE named school instead of the day's rotation, or (as before) a custom topic / industry / geography scan.
        $company = trim((string) $request->input('company', '')) ?: null;
        $custom = array_filter([
            'topic' => $request->input('topic'),
            'geography' => $request->input('geography'),
            'industry' => $request->input('industry'),
            'signal_type' => $request->input('signal_type'),
            'recency_days' => $request->input('recency_days'),
        ]);
        $custom = ($custom === [] || ($company !== null)) ? null : $custom;

        // The product this run is for. Not given = ScholarClone (what every earlier caller meant). It must be configured: a run never
        // borrows another product's ICP or profile.
        $productKey = ProductCatalog::normalise((string) $request->input('product', 'scholarclone'), $tenantId);
        if ($productKey === null) {
            return response()->json(['status' => 0, 'code' => 'unknown_product', 'message' => 'Unknown product.'], 422);
        }
        // The geography of THIS request (null = All Regions, the existing behaviour). It is validated here. For ONE sub-product it is also saved to that
        // sub-product's ICP for the chosen customer type (SubProductIcpRegionSync, below); for Whole Product and All Regions it is never saved to an ICP.
        try {
            $region = \App\Domain\Signals\Support\RegionScope::fromInput($request->input('regions'));
        } catch (\App\Domain\Signals\Support\RegionInvalid $e) {
            return response()->json(['status' => 0, 'code' => 'invalid_region', 'message' => $e->getMessage(), 'errors' => ['regions' => $e->problems]], 422);
        }
        // A Market Context needs a customer type. A search started WITHOUT one still runs (with the b2b ICP, as before) but its signals are saved
        // Unassigned / Needs Classification: no default context is ever stamped on them silently.
        $contextAssigned = trim((string) ($request->input('customer_model') ?? $request->input('icp_type', ''))) !== '';
        $customerModel = strtolower(trim((string) ($request->input('customer_model') ?? $request->input('icp_type', 'b2b'))));
        if ($customerModel === '') {
            $customerModel = 'b2b';
        }
        if (! in_array($customerModel, ['b2b', 'b2c', 'b2g'], true)) {
            return response()->json(['status' => 0, 'code' => 'invalid_customer_model', 'message' => 'Choose B2B, B2C, or B2G.'], 422);
        }

        // Optional: ONE sub-product of the product (one of its offers). The run is then about that sub-product alone, with its own ICP.
        $offerId = trim((string) $request->input('offer_id', '')) ?: null;
        $subName = null;
        if ($offerId !== null) {
            $found = (new ProductCatalog())->subProduct($tenantId, $productKey, $offerId, $customerModel);
            if ($found['offer'] === null) {
                return response()->json(['status' => 0, 'code' => 'unknown_sub_product', 'message' => 'That sub-product is not one of this product\'s products.'], 422);
            }
            $offerId = (string) $found['offer']->offer_id;
            $subName = (string) $found['offer']->name;
        }
        $product = (new ProductCatalog())->describe($tenantId, $productKey);

        $search = SearchProviderFactory::make($tenantId);

        // Refuse up front, with the reason, instead of starting a run that can only skip.
        if ($search === null || ! $search->isConfigured()) {
            return response()->json(['status' => 0, 'code' => 'research_not_configured', 'message' => 'The selected web search provider is not configured. An administrator can choose and set it up under AI & web search connectivity.'], 422);
        }
        if (! app(SignalRunner::class)->aiConfigured($tenantId)) {
            return response()->json(['status' => 0, 'code' => 'ai_not_configured', 'message' => 'No AI provider is configured for this organisation.'], 422);
        }

        $stale = now()->subMinutes((int) config('signals.stale_run_minutes', 15));
        if (ResearchRun::where('sub_institute_id', $tenantId)->where('status', 'running')->where('started_at', '>=', $stale)->exists()
            || ! Cache::add("signals:research-pending:{$tenantId}", 1, 60)) {
            return response()->json(['status' => 0, 'code' => 'already_running', 'message' => 'Research is already running.'], 409);
        }

        $cooldown = (int) config('signals.opportunities.manual_cooldown_minutes', 10);
        // The cool-down is per product AND scope (sub-product, customer model, places): running B2G for a product does not hold back its B2B run, and
        // running one product does not hold back another. (Runs made before products were recorded count as ScholarClone's.)
        // The cool-down is about work that was done. A run that failed or was skipped (no worker, a timeout, nothing configured) can be retried at once,
        // by a person pressing the button again: nothing here ever retries by itself.
        $recent = ResearchRun::where('sub_institute_id', $tenantId)->where('trigger', 'manual')->whereIn('status', ['success', 'partial', 'running'])
            ->where(fn ($q) => $productKey === 'scholarclone' ? $q->whereNull('product_key')->orWhere('product_key', $productKey) : $q->where('product_key', $productKey))
            ->where(fn ($q) => $this->runInScope($q, \App\Domain\Signals\Opportunities\ResearchRunScope::key($tenantId, $productKey, $offerId, $customerModel, $region?->selections()), $offerId, $customerModel, $region?->selections()))
            ->where('started_at', '>=', now()->subMinutes($cooldown))->orderByDesc('started_at')->first();
        if ($recent) {
            Cache::forget("signals:research-pending:{$tenantId}");
            $wait = max(1, (int) ceil($recent->started_at->copy()->addMinutes($cooldown)->diffInSeconds(now(), true)));

            return response()->json(['status' => 0, 'code' => 'cooldown', 'message' => 'Research ran a moment ago. Please wait before running it again.', 'retry_after_seconds' => $wait], 429)->header('Retry-After', (string) $wait);
        }

        $runAttributes = [
            'sub_institute_id' => $tenantId,
            'report_date' => now(config('signals.timezone'))->toDateString(),
            'trigger' => 'manual',
            'status' => 'running',
            'stage' => 'queued',
            'stage_message' => 'Queued. Waiting for a worker to start the run…' . ($subName !== null ? ' Sub-product: ' . $subName . ' (' . $offerId . '), using its own ICP.' : '') . $this->regionNote($region, $product),
            'triggered_by' => $identity['user_id'],
            'started_at' => now(),
            'search_provider' => $search->name(),
            'product_key' => $productKey,
            'customer_model' => $contextAssigned ? $customerModel : null,
            'offer_id' => $offerId,
            'region_scope' => \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($region?->selections()),
            'scope_key' => \App\Domain\Signals\Opportunities\ResearchRunScope::key($tenantId, $productKey, $offerId, $customerModel, $region?->selections()),
        ];
        // Keep requests compatible with databases that have not yet received the additive scope migration.
        foreach (['customer_model', 'offer_id', 'region_scope', 'scope_key'] as $column) {
            if (! \App\Support\ColumnExists::has('g2g_research_runs', $column)) {
                unset($runAttributes[$column]);
            }
        }
        // The Region chosen for ONE sub-product is also that sub-product's ICP Region for this customer type (created if the ICP does not exist yet).
        // Whole Product and All Regions never touch an ICP. The ICP change and the run record are saved together: if either fails, neither is kept.
        try {
            [$run, $icpSync] = DB::transaction(function () use ($tenantId, $identity, $productKey, $offerId, $customerModel, $region, $runAttributes) {
                $sync = app(\App\Domain\Signals\Products\SubProductIcpRegionSync::class)->sync($tenantId, $identity['user_id'], $productKey, $offerId, $customerModel, $region);

                return [ResearchRun::create($runAttributes), $sync];
            });
        } catch (\App\Domain\Signals\Products\RegionSyncRejected $e) {
            Cache::forget("signals:research-pending:{$tenantId}");

            return response()->json(['status' => 0, 'code' => 'icp_region_sync_failed', 'reason' => $e->codeName, 'message' => $e->getMessage(), 'problems' => $e->problems], 422);
        } catch (\Throwable $e) {
            Cache::forget("signals:research-pending:{$tenantId}");   // nothing was started: the next click must not be told "already running"

            throw $e;
        }

        // Sanitized: ids, the product key and the normalised place names the person chose. No credentials, no page text.
        \Illuminate\Support\Facades\Log::info('signals.run_region', [
            'run' => $run->id, 'tenant' => $tenantId, 'product' => $productKey, 'sub_product' => $offerId,
            'region_source' => $region !== null ? 'request' : (! empty($product['icp']['regions']) ? 'saved ICP' : 'All Regions'),
            'region' => $region?->label(),
        ]);
        RunOpportunityResearchJob::dispatch($tenantId, $identity['user_id'], $company, $run->id, $custom, $productKey, $region?->selections(), $offerId, $customerModel, $contextAssigned);

        $this->ensureQueueWorkerRunning();

        return response()->json([
            'status' => 1,
            'message' => 'Research started.',
            'data' => [
                'run_id' => $run->id,
                'run' => $this->presentRun($run),
                // What happened to the sub-product's ICP Region: created | updated | unchanged | skipped (Whole Product, All Regions, shared sub-product).
                'icp_sync' => $icpSync,
            ],
        ], 202);
    }

    /**
     * What the first run message says about geography, and where it came from: the request, the product's saved ICP regions (the default when no
     * region is asked for), or no region at all. Only what is known at this moment: what the run actually used is in its stage statistics.
     *
     * @param  array<string, mixed>  $product  ProductCatalog::describe()
     */
    private function regionNote(?\App\Domain\Signals\Support\RegionScope $region, array $product): string
    {
        if ($region !== null) {
            return ' Region: ' . $region->label() . ' (selected for this run).';
        }
        $saved = array_values(array_map('strval', (array) ($product['icp']['regions'] ?? [])));

        return $saved !== []
            ? ' Region: All Regions requested; the saved ICP regions (' . implode(', ', array_slice($saved, 0, 4)) . ') apply as the default.'
            : ' Region: All Regions (no region set).';
    }

    /** Stable identity for the exact selector values of a research run (explicit All Regions is distinct from named places). */
    public function showRun(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        \App\Domain\Signals\Opportunities\ResearchRunReaper::sweep($tenantId);

        $run = ResearchRun::where('sub_institute_id', $tenantId)->find($id);
        if (! $run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }

        return response()->json(['status' => 1, 'data' => $this->presentRun($run)]);
    }

    private function ensureQueueWorkerRunning(): void
    {
        if (config('queue.default') === 'sync') {
            return;
        }

        // Absolute paths and the CLI PHP binary: a bare `php artisan` depends on the web server's working directory and PATH (see QueueWorkerLauncher).
        // When the host does not allow starting a process, a standing `queue:work --queue=signals,default` worker drains the queue instead.
        \App\Support\QueueWorkerLauncher::start((string) config('signals.queue', 'signals'));
    }

    /** Every source a run retrieved (cited or not), with exploration details, for auditing a report. */
    public function runSources(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $run = ResearchRun::where('sub_institute_id', $tenantId)->find($id);
        if (! $run) {
            return response()->json(['status' => 0, 'message' => 'Run not found'], 404);
        }

        $rows = \App\Domain\Signals\Opportunities\ResearchSource::where('sub_institute_id', $tenantId)->where('research_run_id', $id)
            ->orderByDesc('cited')->orderBy('id')->limit(500)->get();

        $stats = is_string($run->stage_stats) ? (json_decode($run->stage_stats, true) ?: []) : (is_array($run->stage_stats) ? $run->stage_stats : []);
        $zeroReasons = (array) ($stats['zero_reasons'] ?? []);

        $sources = $rows->map(function ($r) {
            $parsedHost = parse_url($r->url, PHP_URL_HOST);
            $domain = $r->domain ?: ($parsedHost ? preg_replace('/^www\./i', '', $parsedHost) : 'Web');
            $sourceName = $r->title ?: $domain;

            // Factual source classification based on domain and URL markers
            $host = strtolower($domain);
            $probe = strtolower($domain . ' ' . $r->url);
            $sourceType = 'Web Publication';
            if (preg_match('/(\.gov\.in|\.nic\.in|eprocure|gem\.gov|tenders\.gov|cbse\.gov|ncert\.nic)/i', $probe)) {
                $sourceType = 'Government Registry';
            } elseif (preg_match('/(timesofindia|indiatimes|thehindu|hindustantimes|indianexpress|ndtv|livemint|news18|tribuneindia|telegraphindia|deccanchronicle|theprint|moneycontrol|thewire|dailyhunt)/i', $host)) {
                $sourceType = 'News Media';
            } elseif (preg_match('/(linkedin\.com|naukri\.com|indeed\.com|monster|shine\.com|foundit|glassdoor)/i', $host)) {
                $sourceType = 'Job Portal';
            } elseif (preg_match('/(tender|bid|procure|rfp|eoi)/i', $probe)) {
                $sourceType = 'Tender Portal';
            } elseif (preg_match('/(\.edu|\.ac\.in|school|vidyalaya|academy|campus|education|shiksha)/i', $probe)) {
                $sourceType = 'School Website';
            }

            $isCited = (bool) $r->cited;
            $isPageFetched = (bool) $r->page_fetched;

            // Exploration status: truthfully reflects whether full page was fetched or only search excerpt
            $explorationStatus = $isCited ? 'Qualified' : ($isPageFetched ? 'Read' : 'Discovered');
            $qualificationResult = $isCited ? 'Qualified' : 'Not qualified';

            $rejectionReason = null;
            if (! $isCited) {
                if ($isPageFetched) {
                    $rejectionReason = 'Page read in full; no qualifying requirement or buying signal was evidenced for this product.';
                } else {
                    $rejectionReason = 'Discovered as search result; page content was not inspected in full (kept within fetch budget).';
                }
            }

            return [
                'id' => $r->id,
                'url' => $r->url,
                'title' => $r->title,
                'source_name' => $sourceName,
                'domain' => $domain,
                'source_type' => $sourceType,
                'snippet' => $r->snippet,
                'content_finding' => $r->snippet ?: 'No snippet extracted',
                'published_at' => $r->published_at?->toDateString(),
                'retrieved_at' => $r->retrieved_at?->toIso8601String(),
                'page_fetched' => $isPageFetched,
                'pages_searched' => $isPageFetched ? 1 : 0,
                'cited' => $isCited,
                'exploration_status' => $explorationStatus,
                'qualification_result' => $qualificationResult,
                'rejection_reason' => $rejectionReason,
                'search_query' => $r->search_query ?? null,
            ];
        })->values();

        $queries = (array) ($stats['queries'] ?? []);
        $results = (array) ($stats['results'] ?? []);
        $pages = (array) ($stats['pages'] ?? []);
        $registry = (array) ($stats['registry'] ?? []);

        return response()->json([
            'status' => 1,
            'data' => $sources,
            'metrics' => [
                'sources_found' => (int) $run->sources_found,
                'queries_run' => (int) $run->queries_run,
                'queries_failed' => (int) $run->queries_failed,
                'queries_attempted' => (int) ($queries['attempted'] ?? $run->queries_run),
                'queries_succeeded' => (int) ($queries['succeeded'] ?? ($run->queries_run - $run->queries_failed)),
                'queries_with_results' => isset($queries['with_results']) && $queries['with_results'] !== null ? (int) $queries['with_results'] : null,
                'queries_empty' => isset($queries['empty']) && $queries['empty'] !== null ? (int) $queries['empty'] : null,
                'results_returned' => (int) ($results['returned'] ?? $run->sources_found),
                'pages_read_in_full' => (int) ($pages['fetched'] ?? $rows->where('page_fetched', true)->count()),
                'registry_searched' => isset($registry['searched']) ? (int) $registry['searched'] : null,
                'registry_selected' => isset($registry['selected']) ? (int) $registry['selected'] : null,
                'opportunities_qualified' => (int) $run->opportunities_qualified,
                'opportunities_rejected' => (int) $run->opportunities_rejected,
                'opportunities_new' => (int) $run->opportunities_new,
            ],
            'zero_reasons' => $zeroReasons,
            'next_action' => $stats['next_action'] ?? null,
            'run' => $this->presentRun($run),
        ]);
    }

    // ── opportunity feed ─────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        // `scope_filter`: the four selectors of Company Opportunities filter the list (see applyScopeFilters). A model that is not one of the three is
        // refused in words, with its own code, before the general validation below.
        if ($request->boolean('scope_filter') && $request->query('customer_model') !== null) {
            $asked = $request->query('customer_model');
            if (! is_string($asked) || ! in_array(strtolower(trim($asked)), ['b2b', 'b2c', 'b2g'], true)) {
                return response()->json(['status' => 0, 'code' => 'invalid_customer_model', 'message' => 'Choose B2B, B2C, or B2G.'], 422);
            }
        }

        $v = Validator::make($request->query(), [
            'scope_filter' => 'nullable|boolean',
            'search' => 'nullable|string|max:100',
            'category' => 'nullable|string|in:' . implode(',', array_keys(config('signals.opportunities.categories'))),
            'kind' => 'nullable|string|in:' . implode(',', array_keys(config('signals.opportunities.signal_kinds'))),
            'priority' => 'nullable|in:High,Medium,Low',
            'qualification' => 'nullable|in:New Opportunity,Needs Verification,Relevant Requirement Found,Monitoring',
            'review_status' => 'nullable|in:New,Reviewed,Follow-up,Dismissed',
            'feed_section' => 'nullable|string|in:immediate_action,watchlist,market_intelligence,competitor_intelligence,top_actions',
            'run_id' => 'nullable|integer|min:1',
            'expired' => 'nullable|in:hide,only,include',
            'include_samples' => 'nullable|boolean',
            'claim_level' => 'nullable|in:confirmed,inference,hypothesis',
            'fetch_level' => 'nullable|in:full_document,page_text,search_snippet,blocked',
            'business_fit' => 'nullable|in:eb,scholar,g2g,multiple',
            'product' => ['nullable', 'string', 'in:all,unassigned,' . implode(',', array_keys(ProductCatalog::definitionsFor($tenantId)))],
            'pipeline_status' => 'nullable|in:NEW,REVIEWING,ENGAGED,WON,LOST,ARCHIVED',
            'government_track' => 'nullable|boolean',
            'need_code' => ['nullable', 'regex:/^N(0[1-9]|1\d|20)$/'],
            'trigger_type' => 'nullable|string|max:30',
            'report_date' => 'nullable|date',
            'run_date' => 'nullable|date_format:Y-m-d',
            'customer_model' => 'nullable|in:b2b,b2c,b2g',
            'offer_id' => 'nullable|string|max:80',
            'regions' => 'nullable|array|max:30',
            'latest_saved' => 'nullable|boolean',
            'all_signals' => 'nullable|boolean',
            'source' => 'nullable|in:' . implode(',', \App\Domain\Signals\Context\SignalSource::TABS),
            'source_provider' => 'nullable|string|max:40',
            // The Market Context status: assigned (has a customer type), unassigned (Needs Classification) or needs_review (a possible duplicate that was not merged).
            'context' => 'nullable|in:all,assigned,unassigned,needs_review',
            'include_unclassified' => 'nullable|boolean', 'include_unscoped' => 'nullable|boolean',
            'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from',
            // The market date: the signal's own published / event date (never when it was imported). A signal with no such date is not in a range.
            'event_from' => 'nullable|date_format:Y-m-d', 'event_to' => 'nullable|date_format:Y-m-d|after_or_equal:event_from',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50',
            'sort' => 'nullable|in:default,priority,qualification,' . FeedFilters::SORT_RECENT,
            'freshness' => 'nullable|in:' . implode(',', FeedFilters::FRESHNESS),
            'date_status' => 'nullable|in:' . implode(',', DateStatus::ALL),
            'product_master_id' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => 'Validation failed', 'errors' => $v->errors()], 422);
        }
        if ($problem = FeedFilters::problem($request->query())) {
            return response()->json(['status' => 0, 'code' => 'product_filter_unavailable', 'message' => $problem], 422);
        }

        // `latest_saved`: the screen's fallback when the chosen day saved nothing. It reads the newest research day of this product that really
        // has saved signals (stored rows only: nothing is generated or copied) and answers with that day's own signals, naming the day.
        $resolvedDate = null;
        if ($request->boolean('latest_saved')) {
            // Always for ONE named product: never across products, never "all" or "unassigned".
            if (! array_key_exists((string) $request->query('product', ''), ProductCatalog::definitionsFor($tenantId))) {
                return response()->json(['status' => 0, 'code' => 'product_required', 'message' => 'Choose one product to look up its latest saved signals.'], 422);
            }
        }
        if ($request->boolean('latest_saved') && ! $request->query('run_date')) {
            $resolvedDate = $this->filtered($request, $tenantId)->whereIn('r.status', self::SUCCESS_STATUSES)->whereNotNull('r.report_date')->max(DB::raw('date(r.report_date)'));
            $resolvedDate = $resolvedDate ? Carbon::parse($resolvedDate)->toDateString() : null;
            $request->query->set('run_date', $resolvedDate ?? '1900-01-01');   // no saved signals at all: an empty list, not an unfiltered one
        }

        $base = fn () => $this->filtered($request, $tenantId);

        $list = $base()
            ->when($request->query('review_status'), fn ($q, $s) => $q->where('o.review_status', $s))
            ->when($request->query('priority'), fn ($q, $p) => $q->where('o.priority', $p))
            // Asked-for sorts come first and keep the usual order for ties: priority (High first), or how settled the finding is
            // (confirmed opportunities and requirements, then ones to verify, then monitoring). `default` / absent is the order below, unchanged.
            ->when($request->query('sort') === 'priority', fn ($q) => $q->orderByRaw("CASE o.priority WHEN 'High' THEN 1 WHEN 'Medium' THEN 2 ELSE 3 END"))
            ->when($request->query('sort') === 'qualification', fn ($q) => $q->orderByRaw("CASE o.qualification WHEN 'Relevant Requirement Found' THEN 1 WHEN 'New Opportunity' THEN 2 WHEN 'Needs Verification' THEN 3 WHEN 'Monitoring' THEN 4 ELSE 5 END"))
            // Soonest expiry first (rows with no expiry after them); the "Expired" view lists the most
            // recently expired first. Then score, then the order researched rows always had.
            ->orderByRaw('(o.expires_at IS NULL) ASC')
            ->when($request->query('expired') === 'only', fn ($q) => $q->orderByDesc('o.expires_at'), fn ($q) => $q->orderBy('o.expires_at'))
            ->orderByRaw('o.score_total DESC')
            ->orderByRaw("CASE o.priority WHEN 'High' THEN 1 WHEN 'Medium' THEN 2 ELSE 3 END")
            ->orderByDesc('o.first_discovered_at')->orderByDesc('o.id')
            // `recent` replaces the whole order above (it does not refine it): newest effective date first, undated last.
            ->when($request->query('sort') === FeedFilters::SORT_RECENT, fn ($q) => FeedFilters::orderRecent($q->reorder()))
            ->paginate((int) $request->query('per_page', 10));

        // The place options, only when asked (`geo_facets=1`): over the signals that pass every filter but the place, so choosing an option with its parents kept lists exactly its count.
        $geoFacets = null;
        if ($request->boolean('geo_facets')) {
            $geo = \App\Domain\Geo\GeoFilter::fromInput($request);
            $geoFacets = $geo->canApply('signal')
                ? \App\Domain\Geo\GeoFacets::compute(\App\Domain\Geo\GeoFilter::groups(
                    $this->filtered($request, $tenantId, false)
                        ->when($request->query('review_status'), fn ($q, $s) => $q->where('o.review_status', $s))
                        ->when($request->query('priority'), fn ($q, $p) => $q->where('o.priority', $p)),
                    'o.state_id', 'o.city_id'
                ), $geo)
                : \App\Domain\Geo\GeoFacets::unavailable();
        }

        $counts = $base()->selectRaw(
            "COUNT(*) AS total,
             COALESCE(SUM(CASE WHEN o.review_status = 'New' THEN 1 ELSE 0 END), 0) AS new_count,
             COALESCE(SUM(CASE WHEN o.priority = 'High' AND o.review_status <> 'Dismissed' THEN 1 ELSE 0 END), 0) AS high_count,
             COALESCE(SUM(CASE WHEN o.review_status = 'Follow-up' THEN 1 ELSE 0 END), 0) AS follow_up_count,
             COALESCE(SUM(CASE WHEN o.feed_section = 'immediate_action' THEN 1 ELSE 0 END), 0) AS immediate_count,
             COALESCE(SUM(CASE WHEN o.feed_section = 'watchlist' THEN 1 ELSE 0 END), 0) AS watchlist_count,
             COALESCE(SUM(CASE WHEN o.feed_section = 'market_intelligence' THEN 1 ELSE 0 END), 0) AS market_intel_count,
             COALESCE(SUM(CASE WHEN o.feed_section = 'competitor_intelligence' THEN 1 ELSE 0 END), 0) AS competitor_intel_count"
        )->first();

        return response()->json([
            'status' => 1,
            'data' => $this->presentMany($list->items(), $tenantId),
            'meta' => ['page' => $list->currentPage(), 'per_page' => $list->perPage(), 'total' => $list->total(), 'last_page' => $list->lastPage()] + ($request->boolean('latest_saved') ? ['resolved_run_date' => $resolvedDate] : []),
            'summary' => [
                'total' => (int) ($counts->total ?? 0),
                'new' => (int) ($counts->new_count ?? 0),
                'high_priority' => (int) ($counts->high_count ?? 0),
                'follow_up' => (int) ($counts->follow_up_count ?? 0),
                'immediate' => (int) ($counts->immediate_count ?? 0),
                'watchlist' => (int) ($counts->watchlist_count ?? 0),
                'market_intelligence' => (int) ($counts->market_intel_count ?? 0),
                'competitor_intelligence' => (int) ($counts->competitor_intel_count ?? 0),
                // Hidden by default; shown under the Expired filter / Include samples toggle.
                'expired' => (int) $this->query($tenantId)->where('o.is_sample', false)->whereNotNull('o.expires_at')->where('o.expires_at', '<', Carbon::today((string) config('signals.timezone', 'Asia/Kolkata'))->toDateString())->count(),
                'samples' => (int) $this->query($tenantId)->where('o.is_sample', true)->count(),
            ],
            'filters' => [
                'claim_levels' => ['confirmed', 'inference', 'hypothesis'],
                'fetch_levels' => ['full_document', 'page_text', 'search_snippet', 'blocked'],
                'business_fits' => ['eb', 'scholar', 'g2g', 'multiple'],
                'products' => collect(ProductCatalog::definitionsFor($tenantId))->map(fn ($d, $k) => ['value' => $k, 'label' => $d['label'], 'business_fit' => $d['business_fit']])->values(),
                'pipeline_statuses' => ['NEW', 'REVIEWING', 'ENGAGED', 'WON', 'LOST', 'ARCHIVED'],
                'categories' => collect(config('signals.opportunities.categories'))->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
                'kinds' => collect(config('signals.opportunities.signal_kinds'))->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values(),
                'report_dates' => ResearchRun::where('sub_institute_id', $tenantId)->whereIn('status', ['success', 'partial'])
                    ->orderByDesc('report_date')->limit(60)->pluck('report_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->values(),
                'review_reasons' => FeedFilters::reviewReasons(),
                'date_statuses' => FeedFilters::dateStatusOptions(),
            ],
        ] + ($geoFacets !== null ? ['geo_facets' => $geoFacets] : []));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $row = $this->query($identity['sub_institute_id'])->where('o.id', $id)->first();

        return $row
            ? response()->json(['status' => 1, 'data' => $this->presentMany([$row], $identity['sub_institute_id'])[0] + $this->presentOpportunity($row, true)])
            : response()->json(['status' => 0, 'message' => 'Opportunity not found'], 404);
    }

    /**
     * The original screen's buttons (review / dismiss / follow-up). Lenient: no reason is needed, and pressing a button the signal is already in is
     * answered with success and writes nothing. It records through the same SignalReviewService as the Signal Review screen, as `legacy_screen`.
     */
    public function act(Request $request, int $id, string $action, \App\Domain\Signals\Review\SignalReviewService $reviews): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if (! isset(self::REVIEW_ACTIONS[$action])) {
            return response()->json(['status' => 0, 'message' => 'Unknown action'], 404);
        }

        try {
            $reviews->decideLegacy($tenantId, $id, $identity['user_id'], self::REVIEW_ACTIONS[$action], $request->input('reason_code'), $request->input('notes'));
        } catch (\App\Domain\Signals\Review\SignalReviewRefused $e) {
            return $this->refusal($e);
        }

        return response()->json(['status' => 1, 'data' => $this->presentOpportunity($this->query($tenantId)->where('o.id', $id)->first(), true)]);
    }

    /**
     * POST /signals/opportunities/{id}/decisions: the Signal Review screen's decision. Strict: dismissing needs a reason from the list, a decision
     * that changes nothing is a 409, and `expected_status` guards against deciding on a signal someone else has just decided on.
     */
    public function decide(Request $request, int $id, \App\Domain\Signals\Review\SignalReviewService $reviews): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        try {
            $review = $reviews->decide($tenantId, $id, $identity['user_id'], $request->only(['decision', 'reason_code', 'note', 'expected_status', 'contact_id', 'channel']));
        } catch (\App\Domain\Signals\Review\SignalReviewRefused $e) {
            return $this->refusal($e);
        }

        $row = $this->query($tenantId)->where('o.id', $id)->first();

        return response()->json([
            'status' => 1,
            'data' => $this->presentMany([$row], $tenantId)[0] + $this->presentOpportunity($row, true),
            'review' => $review,
        ]);
    }

    /** GET /signals/opportunities/{id}/reviews: the decisions made on a signal, newest first. */
    public function reviews(Request $request, int $id, \App\Domain\Signals\Review\SignalReviewService $reviews): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        try {
            return response()->json(['status' => 1, 'data' => $reviews->history($identity['sub_institute_id'], $id)]);
        } catch (\App\Domain\Signals\Review\SignalReviewRefused $e) {
            return $this->refusal($e);
        }
    }

    private function refusal(\App\Domain\Signals\Review\SignalReviewRefused $e): JsonResponse
    {
        return match ($e->reason) {
            \App\Domain\Signals\Review\SignalReviewRefused::NOT_FOUND => response()->json(['status' => 0, 'message' => $e->getMessage()], 404),
            \App\Domain\Signals\Review\SignalReviewRefused::INVALID => response()->json(['status' => 0, 'message' => $e->getMessage(), 'errors' => $e->errors], 422),
            \App\Domain\Signals\Review\SignalReviewRefused::UNAVAILABLE => response()->json(['status' => 0, 'code' => $e->reason, 'message' => $e->getMessage()], 503),
            default => response()->json(['status' => 0, 'code' => $e->reason, 'message' => $e->getMessage(), 'current' => $e->current], 409),
        };
    }

    /**
     * The start and end (in the application's timezone, as stored) of one calendar day of the SIGNALS timezone: the day a manually saved
     * opportunity is listed under is the day it was saved, in the timezone the research days use.
     *
     * @return array{0: string, 1: string}
     */
    public static function captureDayBounds(string $day): array
    {
        $start = Carbon::parse($day, (string) config('signals.timezone', 'Asia/Kolkata'))->startOfDay()->setTimezone((string) config('app.timezone', 'UTC'));

        return [$start->toDateTimeString(), $start->copy()->addDay()->toDateTimeString()];
    }

    /**
     * The one date rule of the signal list, in the signals time zone (Asia/Kolkata): a signal belongs to the day it was GENERATED. A researched signal
     * belongs to its successful run's report day; every other signal (typed by hand, found by a connector or an AI source, imported by API or CSV: no
     * run) to the day it was saved, taken from its creation time. The source's own event date is never used here. Both ends are whole days in that
     * zone. A picked day, a range and the Today button all call this, so they cannot disagree.
     */
    private static function applyDayWindow($q, ?string $from, ?string $to): void
    {
        $from = $from !== null ? Carbon::parse($from)->toDateString() : null;
        $to = $to !== null ? Carbon::parse($to)->toDateString() : null;
        $q->where(function ($w) use ($from, $to) {
            $w->where(function ($x) use ($from, $to) {
                $x->whereIn('r.status', self::SUCCESS_STATUSES)->whereNotNull('r.report_date');
                if ($from !== null) {
                    $x->whereDate('r.report_date', '>=', $from);
                }
                if ($to !== null) {
                    $x->whereDate('r.report_date', '<=', $to);
                }
            })->orWhere(function ($x) use ($from, $to) {
                $x->whereNull('o.research_run_id')->whereNotNull('o.created_at');
                if ($from !== null) {
                    $x->where('o.created_at', '>=', self::captureDayBounds($from)[0]);
                }
                if ($to !== null) {
                    $x->where('o.created_at', '<', self::captureDayBounds($to)[1]);
                }
            });
        });
    }

    /**
     * POST /signals/opportunities/manual: a person adds an opportunity they found themselves (for example a LinkedIn post). It goes through the same
     * qualification gate and importer as every other record, so identity, de-duplication and product/ICP scope are the same; it just has no
     * research run. It is stored as the person's own unverified claim (never "confirmed"), and its creation time is the SERVER's clock at the
     * moment of saving: the date of the post it came from is kept separately, as the source's publication date, and never moves the record.
     */
    public function storeManual(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $tz = (string) config('signals.timezone', 'Asia/Kolkata');

        $v = Validator::make($request->all(), [
            'product' => 'required|string|max:60',
            'customer_model' => 'nullable|in:b2b,b2c,b2g',
            'offer_id' => 'nullable|string|max:80',
            'company_name' => 'required|string|min:2|max:191',
            'summary' => 'required|string|min:10|max:600',
            // Any website or platform: checked and normalised by SourceUrl (a real http(s) address, nothing unsafe). Never fetched.
            'source_url' => 'required|string|max:2000',
            'source_title' => 'nullable|string|max:191',
            'source_published_at' => 'nullable|date_format:Y-m-d',
            'contact' => 'nullable|string|max:191',
            'website' => 'nullable|url:http,https|max:500',
            'location' => 'nullable|string|max:191',
            // The place picked from the State > City lists (our ids, GEO-CONTRACT 2.3); checked when the signal is saved (a city must belong to its state).
            'state_id' => 'nullable|integer|min:1', 'city_id' => 'nullable|integer|min:1',
        ]);
        $v->after(function ($validator) use ($request, $tz) {
            $link = SourceUrl::normalize((string) $request->input('source_url'));
            if (! $link['ok']) {
                $validator->errors()->add('source_url', $link['error']);
            }
            $published = (string) $request->input('source_published_at', '');
            if ($published !== '' && Carbon::parse($published, $tz)->startOfDay()->gt(Carbon::now($tz))) {
                $validator->errors()->add('source_published_at', 'The post cannot have been published in the future.');
            }
        });
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => (string) $v->errors()->first(), 'errors' => $v->errors()], 422);
        }

        $key = ProductCatalog::normalise((string) $request->input('product'), $tenantId);
        if ($key === null) {
            return response()->json(['status' => 0, 'code' => 'unknown_product', 'message' => 'Choose one of your products.'], 422);
        }
        // A Market Context needs a customer type. Without one the signal is still saved, Unassigned / Needs Classification: no default is stamped.
        $contextAssigned = trim((string) $request->input('customer_model', '')) !== '';
        $model = strtolower((string) ($request->input('customer_model') ?: 'b2b'));
        $offerId = trim((string) $request->input('offer_id', '')) ?: null;
        $catalog = new ProductCatalog();
        if ($offerId !== null && $catalog->subProduct($tenantId, $key, $offerId, $model)['offer'] === null) {
            return response()->json(['status' => 0, 'code' => 'unknown_sub_product', 'message' => 'That sub-product is not one of this product\'s products.'], 422);
        }

        // The scope it is entered for, the same fields research stamps on what it finds (product, sub-product, customer model, the ICP and its version).
        $icp = $catalog->icpFor($tenantId, $key, $model)['icp'] ?? [];
        $profileId = isset($icp['profile_id']) ? (int) $icp['profile_id'] : null;
        $scope = [
            'product_key' => $key, 'offer_id' => $offerId, 'customer_model' => $model, 'icp_profile_id' => $profileId,
            'icp_version' => $profileId !== null && \Illuminate\Support\Facades\Schema::hasTable('g2g_icp_profiles')
                ? \App\Domain\Signals\Icp\IcpProfile::where('sub_institute_id', $tenantId)->where('id', $profileId)->value('version') : null,
            'region_scope' => null,
        ];
        $fit = ProductCatalog::businessFit($key, $tenantId);
        if (! empty(ProductCatalog::definitionsFor($tenantId)[$key]['custom']) && $fit !== null) {
            QualificationGate::allowOwnProductFit($fit);
        }

        // The address as a valid absolute http(s) URL (validated above). Stored as the person's evidence; the server never opens it.
        $url = (string) SourceUrl::normalize((string) $request->input('source_url'))['url'];
        $summary = trim((string) $request->input('summary'));
        $record = [
            // The place is what the person typed in `location` (read against the location data by the importer: a city, a state, "Surat, Gujarat") or picked (`state_id` / `city_id`).
            // Nothing is taken from the scope the signal is entered for.
            'buyer' => ['name' => trim((string) $request->input('company_name')), 'type' => null, 'state' => null,
                'website' => $request->input('website') ?: null, 'location' => trim((string) $request->input('location', '')) ?: null,
                'state_id' => $request->input('state_id'), 'city_id' => $request->input('city_id')],
            'trigger_type' => 'other', 'trigger_summary' => $summary, 'what_happened' => $summary,
            'source_url' => $url, 'source_title' => trim((string) $request->input('source_title', '')) ?: null,
            // The post's own date, if the person knows it. Kept as the source's date; it never becomes the record's date.
            'source_published_at' => $request->input('source_published_at') ?: null,
            'event_date' => null,
            // "Seen" is the moment of saving, by the server's clock. Nothing the client sends can change it.
            'observed_at' => now()->toDateTimeString(),
            // The person's own account of it: not something the system has read or checked.
            'claim_level' => 'hypothesis', 'fetch_level' => 'search_snippet',
            'business_fit' => $fit, 'likely_stakeholder' => trim((string) $request->input('contact', '')) ?: null,
        ];

        $result = app(MarketImporter::class)->import($tenantId, [$record], [
            'source_label' => MarketImporter::MANUAL_SOURCE, 'origin' => 'manual', 'user_id' => $identity['user_id'], 'scope' => $scope,
            'context_assigned' => $contextAssigned,
        ] + \App\Domain\Signals\Context\SignalSource::manual());
        $r = $result['results'][0] ?? ['outcome' => 'rejected', 'reason' => 'It could not be saved.'];

        if ($r['outcome'] === 'rejected') {
            return response()->json(['status' => 0, 'code' => $r['reason_code'] ?? 'rejected', 'message' => (string) ($r['reason'] ?? 'It could not be saved.')], 422);
        }
        $opportunityId = (int) ($r['id'] ?? 0);
        if ($r['outcome'] === 'duplicate') {
            return response()->json(['status' => 0, 'code' => 'already_saved', 'message' => 'This opportunity is already saved.', 'data' => ['id' => $opportunityId]], 409);
        }
        if ($opportunityId > 0 && $r['outcome'] === 'accepted') {
            CompanyOpportunity::where('sub_institute_id', $tenantId)->whereKey($opportunityId)->update([
                'evidence_note' => 'Added by hand from ' . mb_substr($url, 0, 200) . '. Not read or checked by the system.',
            ]);
        }
        $row = $opportunityId > 0 ? CompanyOpportunity::where('sub_institute_id', $tenantId)->find($opportunityId) : null;

        return response()->json(['status' => 1, 'message' => $r['outcome'] === 'accepted' ? 'Opportunity saved.' : 'This matches an opportunity already saved: the new source was added to it.', 'data' => [
            'id' => $opportunityId,
            'outcome' => $r['outcome'],
            'created_at' => $row?->created_at?->toIso8601String(),
            // The day it is listed under (the signals timezone), so the screen can show it straight away.
            'captured_on' => ($row?->created_at ?? now())->copy()->setTimezone($tz)->toDateString(),
            'source_published_at' => $row?->source_published_at,
        ]], $r['outcome'] === 'accepted' ? 201 : 200);
    }

    /**
     * Convert to lead (the signal's lead button). Idempotent on `source_company_opportunity_id`: one lead per signal, however many times (or at once) this is pressed.
     * A lead named after the signal's company, with the signal's summary, its evidence and one note; no account, no person (Convert Lead asks for those later).
     */
    public function promoteToCrm(Request $request, int $id, \App\Domain\Signals\Review\SignalReviewService $reviews): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $t = $identity['sub_institute_id'];

        $opportunity = CompanyOpportunity::where('sub_institute_id', $t)->find($id);
        if (! $opportunity) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found'], 404);
        }

        // One lead per opportunity, however many times (or at once) this is pressed. The opportunity's row is locked for the length of the
        // check-and-create, so a second request waits, then finds the lead the first one made instead of making another.
        return DB::transaction(function () use ($t, $id, $opportunity, $identity, $reviews, $request) {
            CompanyOpportunity::where('sub_institute_id', $t)->whereKey($id)->lockForUpdate()->first();
            $existing = DB::table('crm_leads')->where('sub_institute_id', $t)->where('source_company_opportunity_id', $id)->whereNull('deleted_at')->first('id');
            if ($existing) {
                return response()->json(['status' => 1, 'data' => ['lead_id' => (string) $existing->id, 'created' => false]]);
            }

            return $this->createLeadFor($opportunity, $t, $identity, $reviews, $request->filled('contact_id') ? (int) $request->input('contact_id') : null);
        });
    }

    /**
     * A signal's place as the list and the card read it (GEO-CONTRACT 2.3): `state_id`, `city_id`, `country_code` and the words `place` ("Ahmedabad, Gujarat", null when it names none),
     * `place_state`, `place_city`. Only on a host that has run the database step; before it a signal is exactly what it was. India-wide signals have a country and no place.
     *
     * @return array<string, mixed>
     */
    private function signalPlaceKeys(object $row): array
    {
        if (! \App\Domain\Geo\GeoWriter::ready('signal') || ! \App\Domain\Geo\GeoCatalog::ready()) {
            return [];
        }
        $p = \App\Domain\Geo\GeoWriter::placeOf('signal', $row);

        return ['state_id' => $p->stateId, 'city_id' => $p->cityId, 'country_code' => $p->countryCode, 'place' => $p->label() ?: null, 'place_state' => $p->stateName, 'place_city' => $p->cityName];
    }

    /**
     * The place the new lead is born with: the signal's own state and city (read from its own ids), else its company's, copied - never worked out again and never taken from the scope
     * the signal was generated for. GeoWriter writes the ids, the country and the catalogue's words into the lead's own columns, only those this host has (none before the database
     * step), so the lead carries the same place as the signal and the conversions after it can copy it on. LeadFactory just inserts what it is given.
     *
     * @return array<string, mixed>
     */
    private function leadPlace(CompanyOpportunity $opportunity, ?object $company): array
    {
        if (! \App\Domain\Geo\GeoWriter::ready('lead')) {
            return [];
        }
        $own = \App\Domain\Geo\GeoWriter::ready('signal') ? \App\Domain\Geo\GeoWriter::placeOf('signal', $opportunity->getAttributes()) : \App\Domain\Geo\GeoPlace::none();
        $place = \App\Domain\Signals\Support\SignalPlace::forSignal($own, $company?->getAttributes());

        return \App\Domain\Geo\GeoWriter::attributes('lead', $place);
    }

    /** @param array<string, mixed> $identity */
    private function createLeadFor(CompanyOpportunity $opportunity, int $t, array $identity, \App\Domain\Signals\Review\SignalReviewService $reviews, ?int $contactId = null): JsonResponse
    {
        $company = $opportunity->company;
        $companyName = $company->name ?? (string) ($opportunity->product_name ?: 'Unnamed company');

        // The summary is cut by LeadFactory (LeadDescription): at 2,000 characters on a host that has widened crm_leads.description, and on a character
        // boundary at 255 bytes on one that has not (the column was a TINYTEXT, and a multi-byte character near the cut can push an insert over the limit).
        $summaryParts = array_filter([$opportunity->observed_event, $opportunity->why_indicates_need, $opportunity->recommended_action]);
        $description = implode(' ', $summaryParts);

        // What the lead is FOR and WHO it is about, only where they resolve: the signal's own product (else the one its stored fit names) and the
        // organisation identity that holds its company. Nothing is guessed from a title or a name.
        $productId = LeadLinks::productForSignal($t, $opportunity);
        $orgAccountId = LeadLinks::orgAccountForCompany($t, (int) $opportunity->company_id);

        // The person found for this company (the one the request names, else the best one the contact lookup stored), when there is one: their real name, title,
        // email, phone and consent go on the lead. With nobody found (or the person since removed) the lead is named after the company, as it always was.
        $contact = $this->contactForLead($t, $opportunity, $contactId);
        $leadId = LeadFactory::create(($contact ? array_intersect_key(\App\Domain\Signals\Outreach\OutreachLeadConverter::personAttributes((object) ['name' => $companyName], $contact), array_flip(\App\Support\ColumnExists::all('crm_leads'))) : []) + [
            'last_name' => mb_substr($companyName, 0, 191),
            'company' => mb_substr($companyName, 0, 191),
            'designation' => $opportunity->likely_stakeholder ? mb_substr($opportunity->likely_stakeholder, 0, 191) : null,
            'website' => $company->website ? mb_substr($company->website, 0, 191) : null,
            'industry' => $company->industry ?? null,
            'lead_source' => 'Signals',
            'lead_status' => 'New',
            'description' => $description !== '' ? $description : $opportunity->title,
            'source_company_opportunity_id' => $opportunity->id,
            'assigned_to' => $identity['user_id'],
            'product_master_id' => $productId,
            'org_account_id' => $orgAccountId,
        ] + $this->leadPlace($opportunity, $company), $t, $identity['user_id']);

        // Inside the caller's transaction: the lead, its line in the signal's history and its one note stand together or not at all. The note carries what the
        // signal says (its quote, source, date and fit) through the shared note writer; it is written here and nowhere else, and this runs only when the
        // signal has no lead yet (promoteToCrm's locked check), so a signal never gets a second note.
        if ($contact !== null && \App\Support\ColumnExists::has('g2g_signal_contacts', 'lead_id')) {
            // The loose pointer Outreach keeps from a person to the lead made about them, so Outreach shows it and never makes this person a second one.
            DB::table('g2g_signal_contacts')->where('sub_institute_id', $t)->where('id', $contact->id)->whereNull('lead_id')->update(['lead_id' => $leadId, 'updated_at' => now()]);
        }
        $reviews->recordPromotion($t, (int) $opportunity->id, $identity['user_id'], $leadId);
        (new RecordNote)->record($t, 'lead', $leadId, $identity['user_id'],
            LeadSignalEvidence::noteText(LeadSignalEvidence::of($opportunity), LeadSignalEvidence::productName($productId)));

        return response()->json(['status' => 1, 'data' => ['lead_id' => (string) $leadId, 'created' => true]], 201);
    }

    /**
     * The found person a signal's lead is about: the one chosen (`contact_id`, which must be this organisation's and this signal's company's), else the primary one, else the
     * most complete one who has not opted out. null when nobody is stored, the contacts table is missing, or the person has been removed: the lead is then company-based.
     */
    private function contactForLead(int $t, CompanyOpportunity $opportunity, ?int $contactId): ?object
    {
        $companyId = (int) $opportunity->company_id;
        if ($companyId <= 0) {
            return null;
        }
        $people = \App\Domain\Signals\Opportunities\SignalContactStore::forCompanies($t, [$companyId])[$companyId] ?? [];   // tenant-scoped, soft-deleted people left out, best first
        if ($contactId !== null) {
            foreach ($people as $p) {
                if ((int) $p['id'] === $contactId) {
                    return (object) $p;
                }
            }

            return null;
        }
        $people = array_values(array_filter($people, fn ($p) => \App\Domain\Signals\Outreach\OutreachReach::forPerson($p) !== \App\Domain\Signals\Outreach\OutreachReach::BLOCKED));
        usort($people, fn ($a, $b) => (int) ($b['is_primary'] ?? 0) <=> (int) ($a['is_primary'] ?? 0));   // stable: ties keep the best-first order

        return $people === [] ? null : (object) $people[0];
    }

    /**
     * POST /signals/opportunities/{id}/convert-to-opportunity (S20): a signal becomes an Organization, an OPTIONAL Person and an Opportunity in one step, with the same
     * choices as the Convert Lead pop-up (the work is Signals\SignalOpportunityConverter, on the records Convert Lead makes: Crm\Leads\ConversionRecords). The route needs the
     * Signals edit tier and CRM Opportunities add; making a NEW organization also needs Organizations add (checked here, because an existing one needs no such right).
     */
    public function convertToOpportunity(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $t = $identity['sub_institute_id'];

        $signal = CompanyOpportunity::where('sub_institute_id', $t)->find($id);
        if (! $signal) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found'], 404);
        }

        $v = Validator::make($request->all(), [
            'organizationName' => 'nullable|string|max:191',
            'industry' => 'nullable|string|max:100',
            'existingOrganizationId' => 'nullable|integer',
            'createOrganization' => 'nullable|boolean',
            'existingContactId' => 'nullable|integer',
            'signalContactId' => 'nullable|integer',
            'person' => 'nullable|array',
            'person.firstName' => 'nullable|string|max:191',
            'person.lastName' => 'nullable|string|max:191',
            'person.email' => 'nullable|email|max:191',
            'person.phone' => 'nullable|string|max:50',
            'person.title' => 'nullable|string|max:191',
            'makePrimary' => 'nullable|boolean',
            'contactRole' => 'nullable|string|max:40',
            'opportunity' => 'nullable|array',
            'opportunity.name' => 'nullable|string|max:191',
            'opportunity.amount' => 'nullable|numeric|min:0|max:9999999999999.99',
            'opportunity.currency' => 'nullable|string|max:10',
            'opportunity.closeDate' => 'nullable|date',
            'opportunity.stage' => 'nullable|string|max:100',
            'assignedTo' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => (string) $v->errors()->first()], 422);
        }
        $input = $request->all();
        // `createOrganization: false` (27 Nov 2026) makes an opportunity with NO organization: the customer's Organization is made when it is won. Absent means the old way.
        $needsNewOrganization = ! $request->filled('existingOrganizationId') && \App\Domain\Signals\SignalOpportunityConverter::wantsOrganization($input);
        if ($needsNewOrganization && ! $this->mayAddOrganizations($request)) {
            return response()->json(['status' => 0, 'code' => 'forbidden', 'message' => 'You do not have permission to add an organization. Choose an existing one.'], 403);
        }

        $result = \App\Domain\Signals\SignalOpportunityConverter::convert($signal, $t, (int) $identity['user_id'], $input);

        return response()->json($result['body'], $result['http']);
    }

    /** The people found at the signal's company, for the Convert to opportunity pop-up to offer (same tier as the conversion). */
    public function convertPeople(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $t = $identity['sub_institute_id'];
        $signal = CompanyOpportunity::where('sub_institute_id', $t)->find($id);
        if (! $signal) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found'], 404);
        }
        $companyId = (int) $signal->company_id;
        $people = $companyId > 0 ? (\App\Domain\Signals\Opportunities\SignalContactStore::forCompanies($t, [$companyId])[$companyId] ?? []) : [];

        return response()->json(['status' => 1, 'data' => array_values(array_map(function ($p) {
            $p = (object) $p;

            return ['id' => (int) $p->id, 'full_name' => $p->full_name ?? null, 'designation' => $p->designation ?? null, 'email' => $p->email ?? null, 'phone' => $p->phone ?? null];
        }, is_array($people) ? $people : $people->all()))]);
    }

    /** Whether the caller holds Organizations `add` (either CRM branch), by the very rule the organization routes use (RequirePlatformRight). */
    private function mayAddOrganizations(Request $request): bool
    {
        $gate = app(\App\Http\Middleware\RequirePlatformRight::class)->handle($request, fn () => response()->json(['ok' => 1]), '/module/crm/marketing/organizations|/module/crm/support/organizations', 'add');

        return $gate->getStatusCode() === 200;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** Platform names as people say them. */
    private const PLATFORM_LABELS = [
        'youtube' => 'YouTube', 'linkedin' => 'LinkedIn', 'facebook_page' => 'Facebook', 'instagram_business' => 'Instagram',
        'public_web_page' => 'Web page connector',
        'x_account' => 'X', 'reddit' => 'Reddit', 'pinterest' => 'Pinterest', 'telegram_channel' => 'Telegram', 'whatsapp_business' => 'WhatsApp',
    ];

    /**
     * Where an opportunity that did not come from a research run was found: a connector (with its platform), or a page or document
     * someone analysed in the Ingestion Engine. Null for researched and hand-entered records.
     *
     * @return array{kind: string, platform: ?string, label: string}|null
     */
    private static function foundVia(object $row): ?array
    {
        return self::foundViaRaw($row);
    }

    /**
     * The origin of a signal that came through a connector: name, platform, original post URL, account and the three dates. Null without an ingestion
     * source. A value that is not stored is null (never guessed); published_at is the source's own date and is never replaced by the received or synced time.
     *
     * @return array<string, mixed>|null
     */
    private static function connectorOrigin(object $row): ?array
    {
        if (empty($row->ingestion_source_id)) {
            return null;
        }
        $iso = static fn ($v) => ! empty($v) ? Carbon::parse($v)->toIso8601String() : null;
        $platform = isset($row->ingestion_platform) && $row->ingestion_platform !== '' ? (string) $row->ingestion_platform : null;
        $url = isset($row->ingestion_url) && preg_match('#^https?://#i', (string) $row->ingestion_url) ? (string) $row->ingestion_url : null;

        return [
            'connector_id' => ! empty($row->ingestion_connector_id) ? (int) $row->ingestion_connector_id : null,
            'name' => $row->connector_name ?? null,
            'platform' => $platform,
            'platform_label' => $platform === null ? null : (self::PLATFORM_LABELS[$platform] ?? ucfirst(str_replace('_', ' ', $platform))),
            'account' => $row->connector_account ?? null,
            'original_url' => $url,
            'published_at' => $iso($row->ingestion_published_at ?? null),
            'received_at' => $iso($row->ingestion_received_at ?? null),
            'synced_at' => $iso($row->ingestion_synced_at ?? null),
        ];
    }

    private static function foundViaRaw(object $row): ?array
    {
        // Delivered by an AI source (Claude, GPT, DeepSeek, Gemini): its import_source says which.
        if (($ai = \App\Domain\Signals\AiSignals\AiSignalProviders::keyFromSourceLabel($row->import_source ?? null)) !== null) {
            return ['kind' => 'connector', 'platform' => 'ai_' . $ai, 'label' => \App\Domain\Signals\AiSignals\AiSignalProviders::label($ai)];
        }
        if (empty($row->ingestion_source_id)) {
            return null;
        }
        $platform = isset($row->ingestion_platform) && $row->ingestion_platform !== '' ? (string) $row->ingestion_platform : null;
        if ($platform !== null) {
            return ['kind' => 'connector', 'platform' => $platform, 'label' => self::PLATFORM_LABELS[$platform] ?? ucfirst(str_replace('_', ' ', $platform))];
        }

        return ['kind' => 'ingestion', 'platform' => null, 'label' => ($row->ingestion_type ?? null) === 'file' ? 'Document' : 'Web page'];
    }

    /**
     * Source identity (type, provider, original reference) and the Market Context of a row. A row saved before source_type existed is read by the rule the
     * list always used (never guessed: 'unknown' when it says nothing). A row with no customer type is Unassigned.
     *
     * @return array<string, mixed>
     */
    private static function identityFields(object $row): array
    {
        $legacy = \App\Domain\Signals\Context\SignalSource::legacy(
            ! empty($row->research_run_id) ? (int) $row->research_run_id : null,
            ! empty($row->ingestion_source_id) ? (int) $row->ingestion_source_id : null,
            $row->import_source ?? null,
            isset($row->ingestion_platform) ? (string) $row->ingestion_platform : null,
            isset($row->ingestion_type) ? (string) $row->ingestion_type : null,
        );
        $type = ! empty($row->source_type) ? (string) $row->source_type : $legacy['source_type'];
        $provider = ! empty($row->source_type) ? ($row->source_provider ?? null) : $legacy['source_provider'];
        $model = isset($row->customer_model) && $row->customer_model !== '' ? (string) $row->customer_model : null;
        $region = isset($row->region_scope) && is_string($row->region_scope) && $row->region_scope !== '' ? json_decode($row->region_scope, true) : null;

        return [
            'source_type' => $type, 'source_provider' => $provider, 'source_label' => \App\Domain\Signals\Context\SignalSource::label($type, $provider),
            'source_ref' => $row->source_ref ?? null,
            'context' => [
                'status' => $model === null ? 'unassigned' : 'assigned',
                'id' => \App\Domain\Signals\Context\MarketContext::idFor((int) $row->sub_institute_id, $row->product_key ?? null, $row->offer_id ?? null, $model, is_string($row->region_scope ?? null) ? $row->region_scope : null),
                'product_key' => $row->product_key ?? null, 'offer_id' => $row->offer_id ?? null, 'customer_model' => $model,
                'regions' => is_array($region) ? $region : null,
                'classified_by' => $row->context_classified_by ?? null,
                'classified_at' => ! empty($row->context_classified_at) ? Carbon::parse($row->context_classified_at)->toIso8601String() : null,
            ],
            'possible_duplicate_of' => ! empty($row->possible_duplicate_of) ? (int) $row->possible_duplicate_of : null,
        ];
    }

    /**
     * POST /signals/opportunities/{id}/context: a person assigns a Market Context to a signal that has none. Only an UNASSIGNED signal can be classified
     * (an assigned one is never re-assigned here), the context is validated against THIS organisation's catalogue (a product or sub-product of another
     * organisation is invalid), the source and its evidence are untouched, and who classified it and when is kept. `dry_run=1` only describes the context
     * that would be saved, so the screen can show it before the person confirms. Nothing is ever assigned automatically.
     */
    public function classifyContext(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $input = array_filter([
            'product' => $request->input('product'), 'offer_id' => $request->input('offer_id'),
            'customer_model' => $request->input('customer_model') ?? $request->input('icp_type'), 'regions' => $request->input('regions'),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        $context = \App\Domain\Signals\Context\MarketContext::fromInput($tenantId, $input);
        if (! $context->valid()) {
            return response()->json([
                'status' => 0, 'code' => $context->status === 'missing' ? 'context_missing' : 'context_invalid',
                'message' => $context->status === 'missing' ? 'Choose a Market Context (at least a customer type).' : 'That Market Context is not valid for this organisation.',
                'problems' => $context->problems,
            ], 422);
        }
        $scope = (array) $context->scope();
        $details = $scope + ['id' => \App\Domain\Signals\Context\MarketContext::idFor($tenantId, $scope['product_key'], $scope['offer_id'], $scope['customer_model'], $scope['region_scope']),
            'product_label' => $scope['product_key'] === null ? 'All Products' : (ProductCatalog::definitionsFor($tenantId)[$scope['product_key']]['label'] ?? $scope['product_key']),
            'regions' => $scope['region_scope'] === null ? null : json_decode($scope['region_scope'], true)];

        $row = $this->query($tenantId)->where('o.id', $id)->first();
        if ($row === null) {
            return response()->json(['status' => 0, 'code' => 'not_found', 'message' => 'Signal not found.'], 404);
        }
        if (isset($row->customer_model) && $row->customer_model !== null && $row->customer_model !== '') {
            return response()->json(['status' => 0, 'code' => 'already_assigned', 'message' => 'This signal already has a Market Context.'], 409);
        }
        if ($request->boolean('dry_run')) {
            return response()->json(['status' => 1, 'dry_run' => true, 'data' => ['context' => $details]]);
        }

        // Only an unassigned signal is written to (the condition is in the UPDATE, so two people classifying at once cannot overwrite each other).
        $changes = array_filter($scope, fn ($v) => $v !== null);
        $update = $changes + (\App\Support\ColumnExists::has('g2g_company_opportunities', 'context_classified_by')
            ? ['context_classified_by' => $identity['user_id'], 'context_classified_at' => now()] : []);
        $done = DB::transaction(function () use ($tenantId, $id, $update, $details, $identity) {
            $n = CompanyOpportunity::where('sub_institute_id', $tenantId)->whereKey($id)->where(fn ($w) => $w->whereNull('customer_model')->orWhere('customer_model', ''))->update($update);
            if ($n === 1) {
                \App\Domain\Signals\Market\OpportunityEvent::create(['sub_institute_id' => $tenantId, 'opportunity_id' => $id, 'event_type' => 'context_classified',
                    'changes' => ['context' => [null, $details['id']], 'by' => $identity['user_id']]]);
            }

            return $n === 1;
        });
        if (! $done) {
            return response()->json(['status' => 0, 'code' => 'already_assigned', 'message' => 'This signal already has a Market Context.'], 409);
        }

        $row = $this->query($tenantId)->where('o.id', $id)->first();

        return response()->json(['status' => 1, 'data' => $this->presentMany([$row], $tenantId)[0] + $this->presentOpportunity($row, true), 'context' => $details]);
    }

    /**
     * The Market Signals one ingested file or page produced, presented exactly as the Market Signals list presents them (same joined rows, same
     * presenter), each with `generated_at` (the row's own creation time, apart from the source's event date). Tenant-scoped; newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forIngestionSource(int $tenantId, int $sourceId, int $limit = 200): array
    {
        $rows = $this->query($tenantId)->where('o.ingestion_source_id', $sourceId)->orderByDesc('o.id')->limit($limit)->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $created = $rows->pluck('created_at', 'id');

        return array_map(
            fn ($o) => $o + ['generated_at' => ($c = $created[$o['id']] ?? null) ? \Illuminate\Support\Carbon::parse($c)->toIso8601String() : null],
            $this->presentMany($rows, $tenantId)
        );
    }

    private function query(int $tenantId)
    {
        $hasConnector = \App\Support\ColumnExists::has('g2g_ingestion_sources', 'connector_id') && \App\Support\ColumnExists::has('g2g_data_connectors', 'name');
        $hasSync = $hasConnector && \App\Support\ColumnExists::has('g2g_ingestion_sources', 'connector_sync_id') && \App\Support\ColumnExists::has('g2g_data_connector_syncs', 'started_at');
        $q = DB::table('g2g_company_opportunities as o')
            ->leftJoin('g2g_companies as c', function ($join) use ($tenantId) {
                $join->on('c.id', '=', 'o.company_id')->where('c.sub_institute_id', '=', $tenantId);
            })
            ->leftJoin('g2g_research_runs as r', function ($join) use ($tenantId) {
                $join->on('r.id', '=', 'o.research_run_id')->where('r.sub_institute_id', '=', $tenantId);
            })
            ->leftJoin('g2g_ingestion_sources as isrc', function ($join) use ($tenantId) {
                $join->on('isrc.id', '=', 'o.ingestion_source_id')->where('isrc.sub_institute_id', '=', $tenantId);
            })
            ->when($hasConnector, fn ($qq) => $qq->leftJoin('g2g_data_connectors as dcn', function ($join) use ($tenantId) {
                $join->on('dcn.id', '=', 'isrc.connector_id')->where('dcn.sub_institute_id', '=', $tenantId);
            }))
            ->when($hasSync, fn ($qq) => $qq->leftJoin('g2g_data_connector_syncs as dsy', function ($join) use ($tenantId) {
                $join->on('dsy.id', '=', 'isrc.connector_sync_id')->where('dsy.sub_institute_id', '=', $tenantId);
            }))
            ->where('o.sub_institute_id', $tenantId)
            ->select('o.*', 'c.name as company_name', 'c.website as company_website', 'c.industry as company_industry', 'c.location as company_location', 'c.type as company_type', 'c.state as company_state', 'r.report_date', 'r.started_at as run_started_at', 'r.completed_at as run_completed_at', 'isrc.type as ingestion_type', DB::raw(\App\Support\ColumnExists::has('g2g_ingestion_sources', 'source_platform') ? 'isrc.source_platform as ingestion_platform' : 'NULL as ingestion_platform'));
        // The origin of a connector post, from the same joined rows (additive; no existing column is replaced): where it was posted, when it was
        // received (the ingestion row's creation) and which sync fetched it.
        if (\App\Support\ColumnExists::has('g2g_ingestion_sources', 'published_at')) {
            $q->addSelect(DB::raw('isrc.url as ingestion_url'), DB::raw('isrc.published_at as ingestion_published_at'), DB::raw('isrc.created_at as ingestion_received_at'), DB::raw('isrc.connector_id as ingestion_connector_id'), DB::raw('isrc.connector_sync_id as ingestion_sync_id'));
            if ($hasConnector) {
                $q->addSelect(DB::raw('dcn.name as connector_name'), DB::raw(\App\Support\ColumnExists::has('g2g_data_connectors', 'account_name') ? 'dcn.account_name as connector_account' : 'NULL as connector_account'));
            }
            if ($hasSync) {
                $q->addSelect(DB::raw('COALESCE(dsy.completed_at, dsy.started_at) as ingestion_synced_at'));
            }
        }

        return $q;
    }

    private function filtered(Request $request, int $tenantId, bool $withPlace = true)
    {
        $q = $this->query($tenantId);
        $allSignals = $request->boolean('all_signals');

        foreach (['category' => 'o.category', 'kind' => 'o.signal_kind', 'qualification' => 'o.qualification', 'run_id' => 'o.research_run_id', 'feed_section' => 'o.feed_section'] as $param => $column) {
            if ($value = $request->query($param)) {
                $q->where($column, $value);
            }
        }
        // Expiry: expired signals are hidden unless asked for (expired=only|include). A signal with no
        // expiry never expires.
        $today = Carbon::today((string) config('signals.timezone', 'Asia/Kolkata'))->toDateString();
        $expired = $request->query('expired', 'hide');
        if ($expired === 'hide') {
            $q->where(fn ($w) => $w->whereNull('o.expires_at')->orWhere('o.expires_at', '>=', $today));
        } elseif ($expired === 'only') {
            $q->whereNotNull('o.expires_at')->where('o.expires_at', '<', $today);
        }
        // Sample rows never appear unless the caller explicitly includes them.
        if (! $request->boolean('include_samples')) {
            $q->where('o.is_sample', false);
        }
        foreach (['claim_level' => 'o.claim_level', 'fetch_level' => 'o.fetch_level', 'business_fit' => 'o.business_fit', 'pipeline_status' => 'o.pipeline_status', 'trigger_type' => 'o.trigger_type'] as $param => $column) {
            if ($value = $request->query($param)) {
                $q->where($column, $value);
            }
        }

        // Source tabs, applied here so totals and pages match the tab: 'all' (default), 'generated' (a research run's own signals), 'connectors'
        // (found by a connector, an analysed page/document, or an AI source) and 'manual' (everything else with no run: typed by hand, API, CSV).
        // One definition of the tabs (SignalSource): web_search (also `generated`), llm, connectors (social), ingestion (website / document) and manual
        // (typed by hand, CSV or API). A row saved before source_type existed is placed by the rule this list always used.
        \App\Domain\Signals\Context\SignalSource::applyFilter($q, is_string($request->query('source')) ? $request->query('source') : null, \App\Support\ColumnExists::has('g2g_company_opportunities', 'source_type'), \App\Support\ColumnExists::has('g2g_ingestion_sources', 'connector_id'));
        \App\Domain\Signals\Context\SignalSource::applyProvider($q, is_string($request->query('source_provider')) ? $request->query('source_provider') : null, \App\Support\ColumnExists::has('g2g_company_opportunities', 'source_type'), \App\Support\ColumnExists::has('g2g_ingestion_sources', 'source_platform'));

        // Market Context status. Unassigned signals are never counted as assigned, and they are not filtered by the context selectors (they have none).
        $contextStatus = (string) $request->query('context', 'all');
        $hasModel = fn ($w) => $w->whereNotNull('o.customer_model')->where('o.customer_model', '<>', '');
        if ($contextStatus === 'assigned') {
            $q->where($hasModel);
        } elseif ($contextStatus === 'unassigned') {
            $q->where(fn ($w) => $w->whereNull('o.customer_model')->orWhere('o.customer_model', ''));
        } elseif ($contextStatus === 'needs_review') {
            // The one explicit review flag the system sets: a signal that looks like another one but was NOT merged (possible_duplicate_of).
            if (\App\Support\ColumnExists::has('g2g_company_opportunities', 'possible_duplicate_of')) {
                $q->whereNotNull('o.possible_duplicate_of');
            } else {
                $q->whereRaw('1 = 0');
            }
        }

        // The product filter uses the product stored on each record (product_key / business_fit), never the title or a keyword.
        $product = (string) $request->query('product', '');
        if ($product === 'unassigned') {
            $q->whereNull('o.business_fit')->whereNull('o.product_key');
        } elseif ($product !== '' && $product !== 'all') {
            $fit = ProductCatalog::businessFit($product, $tenantId);
            $q->where(function ($w) use ($product, $fit) {
                $w->where('o.product_key', $product);
                if ($fit !== null) {
                    $w->orWhere('o.business_fit', $fit);
                }
            });
        }

        // `scope_filter` (Company Opportunities' selectors): independent, inclusive filters, for any product including `all`; they replace the exact
        // run-scope match below, which stays as it was for every request that does not send it. Unassigned signals have no market context, so
        // neither block may filter them by customer_model / region / offer.
        if ($request->boolean('scope_filter')) {
            if ($contextStatus !== 'unassigned') {
                $this->applyScopeFilters($q, $request);
            }
        }
        // Specific scope filters: bypassed in All Signals mode. In specific-scope mode, they narrow results.
        elseif ($contextStatus !== 'unassigned' && ! $allSignals && $product !== '' && $product !== 'all' && $request->query('customer_model')) {
            try {
                $region = \App\Domain\Signals\Support\RegionScope::fromInput($request->query('regions'));
            } catch (\App\Domain\Signals\Support\RegionInvalid $e) {
                abort(422, $e->getMessage());
            }
            $offerId = trim((string) $request->query('offer_id', '')) ?: null;
            $model = strtolower(trim((string) $request->query('customer_model')));
            $regionJson = \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($region?->selections());
            $hasScope = \App\Support\ColumnExists::has('g2g_company_opportunities', 'customer_model');
            $hash = \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key')
                ? \App\Domain\Signals\Opportunities\ResearchRunScope::key($tenantId, $product, $offerId, $model, $region?->selections())
                : null;
            // A record is in the selection by the scope stored ON it (product, offer, customer model, region): that does not change when an ICP or an
            // offer is edited. Records saved before the scope was stored are matched as before, through their run's scope key; records with
            // neither are not in any scoped view (their scope is unknown, never guessed).
            if ($hasScope) {
                $q->where(function ($w) use ($product, $model, $offerId, $regionJson, $hash) {
                    $w->where(function ($x) use ($product, $model, $offerId, $regionJson) {
                        $x->where(function ($pk) use ($product) {
                            $pk->where('o.product_key', $product)->orWhere('o.business_fit', $product);
                        })->where('o.customer_model', $model);
                        $offerId === null ? $x->whereNull('o.offer_id') : $x->where('o.offer_id', $offerId);
                        $regionJson === null ? $x->whereNull('o.region_scope') : $x->where('o.region_scope', $regionJson);
                    });
                    if ($hash !== null) {
                        $w->orWhere(fn ($x) => $x->whereNull('o.customer_model')->where('r.scope_key', $hash));
                    }
                });
            } elseif ($hash !== null) {
                $q->where('r.scope_key', $hash);
            }
        }
        if ($request->query('government_track') !== null && $request->query('government_track') !== '') {
            $q->where('o.is_government_track', $request->boolean('government_track'));
        }
        if ($code = $request->query('need_code')) {
            $q->where('o.candidate_need_codes', 'like', '%"' . $code . '"%');
        }
        // One day or a range of days (the picked day, the Today button and a from/to range all end up here): the same rule for each.
        if ($runDate = $request->query('run_date')) {
            self::applyDayWindow($q, (string) $runDate, (string) $runDate);
        }
        if ($date = $request->query('report_date')) {
            $q->whereDate('r.report_date', Carbon::parse($date)->toDateString());
        }
        $fromDay = $request->query('from');
        $toDay = $request->query('to');
        if (($fromDay !== null && $fromDay !== '') || ($toDay !== null && $toDay !== '')) {
            self::applyDayWindow($q, $fromDay ? (string) $fromDay : null, $toDay ? (string) $toDay : null);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $q->where(fn ($w) => $w->where('c.name', 'like', $like)->orWhere('o.title', 'like', $like)->orWhere('o.observed_event', 'like', $like));
        }
        // Signal Review facets (freshness, date status, product): each adds a condition only when it is sent.
        FeedFilters::apply($q, $request->query(), null, $tenantId);
        // The Region > State > City filter (GEO-CONTRACT 2.2): `zone`, `state`, `city` on the signal's own ids. ANDed with everything above; ignored (not an error) on a host that has not run the
        // database step. Switched off for the facets, which count every other filter's rows (GeoFacets).
        if ($withPlace) {
            $place = \App\Domain\Geo\GeoFilter::fromInput($request);
            if ($place->isActive() && $place->canApply('signal')) {
                $place->apply($q, 'o.state_id', 'o.city_id');
            }
        }
        // Market date range: the SIGNAL's published / event date (FeedFilters::effectiveDate), never the import or generation time. Undated signals are
        // not fabricated into a range; they stay reachable through freshness=undated or by not sending a range.
        if ($request->query('event_from')) {
            $q->whereRaw(FeedFilters::effectiveDate() . ' >= ?', [Carbon::parse((string) $request->query('event_from'))->toDateString()]);
        }
        if ($request->query('event_to')) {
            $q->whereRaw(FeedFilters::effectiveDate() . ' <= ?', [Carbon::parse((string) $request->query('event_to'))->toDateString()]);
        }

        return $q;
    }

    /**
     * The selectors as filters of the list (`scope_filter`). Each one narrows only when it is sent, and each looks at the scope stored ON the record:
     * `offer_id` = the sub-product; `customer_model` = b2b|b2c|b2g (the controller has already refused anything else); `regions` = the record's stored
     * places contain at least one of the chosen places (a country matches every place in it, a state every city in it). A record with no stored
     * region (All Regions) is not in a region filter. Plain LIKE on the stored text: no JSON functions, so it also runs on MariaDB 10.1.
     */
    private function applyScopeFilters($q, Request $request): void
    {
        $offerId = $request->query('offer_id');
        if (is_string($offerId) && trim($offerId) !== '' && \App\Support\ColumnExists::has('g2g_company_opportunities', 'offer_id')) {
            $q->where('o.offer_id', trim($offerId));
        }
        $model = $request->query('customer_model');
        if (is_string($model) && trim($model) !== '' && \App\Support\ColumnExists::has('g2g_company_opportunities', 'customer_model')) {
            // The untouched default selector (include_unclassified) also keeps signals with no customer model (Unclassified); an explicit choice is strict.
            $request->boolean('include_unclassified')
                ? $q->where(fn ($w) => $w->where('o.customer_model', strtolower(trim($model)))->orWhereNull('o.customer_model')->orWhere('o.customer_model', ''))
                : $q->where('o.customer_model', strtolower(trim($model)));
        }
        try {
            $region = \App\Domain\Signals\Support\RegionScope::fromInput($request->query('regions'));
        } catch (\App\Domain\Signals\Support\RegionInvalid $e) {
            abort(422, $e->getMessage());
        }
        if ($region !== null && \App\Support\ColumnExists::has('g2g_company_opportunities', 'region_scope')) {
            $keepUnscoped = $request->boolean('include_unscoped');
            $hasSourceType = \App\Support\ColumnExists::has('g2g_company_opportunities', 'source_type');
            $hasConnectorCol = \App\Support\ColumnExists::has('g2g_ingestion_sources', 'connector_id');
            $q->where(function ($w) use ($region, $keepUnscoped, $hasSourceType, $hasConnectorCol) {
                if ($keepUnscoped) {
                    $w->orWhereNull('o.region_scope')->orWhere('o.region_scope', '');
                } else {
                    // Submitted documents and links without a stored region cannot carry a region filter in Ingestion Engine:
                    // keep them visible under a region selection unless the ingested record itself has an explicit region_scope.
                    $w->orWhere(function ($ing) use ($hasSourceType, $hasConnectorCol) {
                        $ing->where(fn ($r) => $r->whereNull('o.region_scope')->orWhere('o.region_scope', ''));
                        $ing->where(fn ($s) => \App\Domain\Signals\Context\SignalSource::applyTabPredicate($s, 'ingestion', $hasSourceType, $hasConnectorCol));
                    });
                }
                foreach ($region->selections() as $place) {
                    if (isset($place['zone'])) {
                        // A zone is ANY of its states: a signal stored for that very zone, or for one state of it (by the stored scope), or whose own state is one of them. A signal with
                        // no state, or in another zone, is not in it.
                        $w->orWhereRaw("o.region_scope LIKE ? ESCAPE '!'", ['%"zone":"' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $place['zone']) . '"%']);
                        foreach (\App\Domain\Signals\Support\RegionScope::zoneStates((string) $place['zone']) as $stateName) {
                            $w->orWhereRaw("o.region_scope LIKE ? ESCAPE '!'", [self::regionLike(['country' => (string) $place['country'], 'state' => $stateName, 'city' => null])]);
                        }
                        if (\App\Domain\Geo\GeoWriter::ready('signal')) {
                            $w->orWhereIn('o.state_id', \App\Domain\Geo\GeoCatalog::shared()->stateIdsOfZones([(string) $place['zone']]) ?: [0]);
                        }

                        continue;
                    }
                    $w->orWhereRaw("o.region_scope LIKE ? ESCAPE '!'", [self::regionLike($place)]);
                }
            });
        }
    }

    /**
     * The LIKE pattern for one chosen place, written the way ResearchRunScope::regionJson stores it ({"country":..,"state":..,"city":..}, in that order,
     * a missing part as null). A state is a prefix of its cities and a country of its states, so the places in the chosen one match too. `!` is the escape
     * character (the same on MySQL and sqlite) for the wildcards `%` and `_` in a name.
     *
     * @param array{country: string, state: ?string, city: ?string} $place
     */
    private static function regionLike(array $place): string
    {
        $part = fn (string $v): string => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], substr((string) json_encode($v, JSON_UNESCAPED_UNICODE), 1, -1));
        $text = '"country":"' . $part($place['country']) . '"';
        if ($place['state'] !== null) {
            $text .= ',"state":"' . $part($place['state']) . '"';
        } elseif ($place['city'] !== null) {
            $text .= ',"state":null';
        }
        if ($place['city'] !== null) {
            $text .= ',"city":"' . $part($place['city']) . '"';
        }

        return '%' . $text . '%';
    }

    /**
     * A page of rows, each with its stored offer matches (one query for the whole page).
     *
     * @param  iterable<object>  $rows
     * @return list<array<string, mixed>>
     */
    public function presentMany(iterable $rows, int $tenantId): array
    {
        $rows = collect($rows);
        $ids = $rows->pluck('id')->map(fn ($i) => (int) $i)->all();
        $matches = $this->matchedOffers($tenantId, $ids);

        $accounts = $this->accountsFor($tenantId, $rows->pluck('company_id')->filter()->map(fn ($i) => (int) $i)->unique()->all());
        $productNames = FeedFilters::productNames($tenantId, $rows);

        $promotedLeads = \Illuminate\Support\Facades\Schema::hasTable('crm_leads') ? DB::table('crm_leads')
            ->where('sub_institute_id', $tenantId)
            ->whereIn('source_company_opportunity_id', $ids)
            ->whereNull('deleted_at')   // a deleted lead no longer counts as "Lead created" (same rule as Outreach's converter)
            ->get()   // all columns: the contact block reads email/phone/designation/location only if the CRM table has them
            ->keyBy('source_company_opportunity_id') : collect();
        $converted = $this->convertedOpportunities($tenantId, $ids);

        // The full text the signal was found in: a connector post/comment (stored as ingestion-source segments) and the search snippets of its research
        // run. Contact details are read from all of it, not only from the summary fields.
        $sourceText = $this->sourceTextFor($tenantId, $rows);
        $companyIds = $rows->pluck('company_id')->filter()->map(fn ($i) => (int) $i)->unique()->all();
        try {
            $foundContacts = \App\Domain\Signals\Opportunities\SignalContactStore::forCompanies($tenantId, $companyIds);
        } catch (\Throwable $e) {
            $foundContacts = [];   // contacts are extra information: a problem reading them must never stop the signals from loading
            \Illuminate\Support\Facades\Log::warning('signals.contact_read_failed', ['error' => class_basename($e)]);
        }
        $searchOn = \App\Jobs\EnrichSignalContactsJob::isAvailable($tenantId);

        return $rows->map(function ($row) use ($matches, $accounts, $promotedLeads, $productNames, $converted, $sourceText, $foundContacts, $searchOn, $tenantId) {
            $out = $this->presentOpportunity($row, false, $productNames);
            $out['matched_offers'] = $matches[(int) $row->id] ?? [];
            $out['account'] = $out['card']['account'] = $accounts[(int) $row->company_id] ?? null;

            $prom = $promotedLeads[(int) $row->id] ?? null;
            $out['promoted_lead_id'] = $prom ? (string) $prom->id : null;
            $out['promoted_lead_no'] = $prom ? (string) $prom->lead_no : null;
            $out['promoted_lead_status'] = $prom ? (string) $prom->lead_status : null;
            // S20: the opportunity the signal was converted into, if any.
            $out['converted_opportunity'] = $converted[(int) $row->id] ?? null;

            $out['crm_qualification'] = $this->qualifyForCrm($row, $accounts[(int) $row->company_id] ?? null);
            // Contact details are information on the signal, never a condition of it: qualification, scoring and visibility are untouched.
            $out['contact'] = $this->contactBlock($row, $prom, $accounts[(int) $row->company_id] ?? null, $out['primary_source'] ? [$out['primary_source']] : [], $sourceText[(int) $row->id] ?? [],
                $foundContacts[(int) $row->company_id] ?? [], $this->contactResearchState($tenantId, (int) $row->company_id, $foundContacts[(int) $row->company_id] ?? [], $searchOn));

            return $out;
        })->all();
    }

    /**
     * The contact block of one signal. It can never take the signal down with it: if building it fails for any reason the signal is still listed, with a
     * plain "could not be loaded" contact block, and the failure is logged without any contact value.
     */
    private function contactBlock(object $row, ?object $lead, ?array $account, array $sources, array $extraText, array $stored, array $research): array
    {
        try {
            return \App\Domain\Signals\Opportunities\SignalContact::build($row, $lead, $account, $sources, $extraText, $stored, $research);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('signals.contact_block_failed', ['opportunity' => $row->id ?? null, 'error' => class_basename($e)]);

            return [
                'status' => 'not_available', 'name' => null, 'designation' => null, 'company' => $row->company_name ?? null, 'email' => null, 'phone' => null,
                'website' => $row->company_website ?? null, 'linkedin' => null, 'location' => [], 'email_source' => null, 'phone_source' => null,
                'contacts' => [], 'research' => $research, 'verified' => false,
                'message' => 'Contact details could not be loaded for this signal. The signal itself is unaffected.',
            ];
        }
    }

    /** Where the public contact lookup stands for this organisation, in words the screen can use. */
    private function contactResearchState(int $tenantId, int $companyId, array $found, bool $searchOn): array
    {
        $last = $companyId > 0 ? \App\Domain\Signals\Opportunities\SignalContactStore::lastSearch($tenantId, $companyId) : null;
        $state = $found !== [] ? 'found' : ($last !== null ? 'none_found' : ($searchOn ? 'not_searched' : 'not_set_up'));

        return ['state' => $state, 'searched_at' => $last['at'] ?? null, 'can_search' => $searchOn,
            'attempt' => $companyId > 0 ? \App\Domain\Signals\Opportunities\SignalContactStore::lastAttempt($tenantId, $companyId) : null];
    }

    /** Looks for public contacts for one signal's organisation now (queued). Information only: the signal itself is never touched. */
    public function researchContacts(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];
        $row = CompanyOpportunity::where('sub_institute_id', $tenantId)->whereKey($id)->first();
        if (! $row) {
            return response()->json(['status' => 0, 'message' => 'Signal not found.'], 404);
        }
        if (! \App\Jobs\EnrichSignalContactsJob::isAvailable($tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Contact search is not set up: the selected web search provider is not configured.'], 422);
        }
        if (! \App\Jobs\EnrichSignalContactsJob::dispatchFor($tenantId, (int) $row->id, true)) {
            return response()->json(['status' => 0, 'message' => 'The contact search could not be started. Please try again in a moment.'], 503);
        }

        return response()->json(['status' => 1, 'message' => 'Searching public sources for contacts. Reopen this signal in a minute.']);
    }

    /**
     * For a page of signals, the CRM opportunity each was converted into (S20, "Convert to opportunity"): one query for the whole page; empty on a server that does not have the
     * link column yet.
     *
     * @param  list<int>  $ids
     * @return array<int, array{id: int, name: string}>
     */
    private function convertedOpportunities(int $tenantId, array $ids): array
    {
        $converted = [];
        if ($ids !== [] && \App\Domain\Signals\SignalOpportunityConverter::ready()) {
            foreach (DB::table('crm_opportunities')->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->whereIn('source_company_opportunity_id', $ids)->orderBy('id')->get(['id', 'name', 'source_company_opportunity_id']) as $o) {
                $converted[(int) $o->source_company_opportunity_id] ??= ['id' => (int) $o->id, 'name' => (string) $o->name];
            }

            // A signal whose LEAD was converted has its opportunity too, even where the opportunity never carried the signal id (a conversion made before Convert Lead began to carry it): the card then
            // shows it and hides "Convert to opportunity". The signal's own link wins when both exist. An extra lookup: a host that cannot answer it still draws the page.
            try {
                foreach (DB::table('crm_leads as l')->join('crm_opportunities as o', 'o.id', '=', 'l.converted_opportunity_id')
                    ->where('l.sub_institute_id', $tenantId)->whereNull('l.deleted_at')->whereIn('l.source_company_opportunity_id', $ids)
                    ->where('o.sub_institute_id', $tenantId)->whereNull('o.deleted_at')->orderBy('o.id')->get(['o.id', 'o.name', 'l.source_company_opportunity_id']) as $o) {
                    $converted[(int) $o->source_company_opportunity_id] ??= ['id' => (int) $o->id, 'name' => (string) $o->name];
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('signals.converted_via_lead_failed', ['error' => class_basename($e)]);
            }
        }

        return $converted;
    }

    /**
     * Stored source text per opportunity id (tenant-scoped, read-only): the connector item's segments and the search snippets of the run's sources.
     * Only used to look for contact details the source itself printed.
     *
     * @return array<int, list<string>>
     */
    private function sourceTextFor(int $tenantId, \Illuminate\Support\Collection $rows): array
    {
        $out = [];
        $schema = \Illuminate\Support\Facades\Schema::class;
        try {
            $srcIds = $rows->pluck('ingestion_source_id')->filter()->map(fn ($i) => (int) $i)->unique()->all();
            if ($srcIds !== [] && $schema::hasTable('g2g_ingestion_sources')) {
                $segments = DB::table('g2g_ingestion_sources')->where('sub_institute_id', $tenantId)->whereIn('id', $srcIds)->pluck('segments', 'id');
                foreach ($rows as $r) {
                    if (($seg = $segments[(int) ($r->ingestion_source_id ?? 0)] ?? null) !== null) {
                        $out[(int) $r->id][] = (string) $seg;
                    }
                }
            }
            $urls = $rows->pluck('source_url')->filter()->unique()->all();
            if ($urls !== [] && $schema::hasTable('g2g_research_sources')) {
                $snips = DB::table('g2g_research_sources')->where('sub_institute_id', $tenantId)->whereIn('url', $urls)->get(['url', 'title', 'snippet'])->groupBy('url');
                foreach ($rows as $r) {
                    foreach ($snips[$r->source_url ?? ''] ?? [] as $s) {
                        $out[(int) $r->id][] = trim(($s->title ?? '') . "\n" . ($s->snippet ?? ''));
                    }
                }
            }
        } catch (\Throwable $e) {
            // Contact details are an extra: a lookup problem must never stop the list from loading.
            \Illuminate\Support\Facades\Log::warning('signals.contact_source_text_failed', ['error' => class_basename($e)]);
        }

        return $out;
    }

    /**
     * Identifies verified vs missing fields required for CRM lead creation and qualification for outreach.
     */
    public function qualifyForCrm(object $row, ?array $account): array
    {
        $contactName = $account['contact_name'] ?? null;
        $hasWebsite = ! empty($row->company_website);
        $hasStakeholder = ! empty($row->likely_stakeholder);

        $verified = [];
        if (! empty($row->company_name)) {
            $verified[] = 'School/Company: ' . $row->company_name;
        }
        if (! empty($row->source_title ?? $row->source_url)) {
            $verified[] = 'Source: ' . ($row->source_title ?? 'Verified source URL');
        }
        if (! empty($row->observed_event)) {
            $verified[] = 'Signal: ' . mb_strimwidth($row->observed_event, 0, 90, '...');
        }
        if ($hasWebsite) {
            $verified[] = 'Website: ' . $row->company_website;
        }
        if (! empty($contactName)) {
            $verified[] = 'Known Contact: ' . $contactName;
        }

        $missing = [];
        if (empty($contactName)) {
            $missing[] = 'Contact person name';
        }
        if (! $hasStakeholder) {
            $missing[] = 'Confirmed designation / role';
        }
        $missing[] = 'Direct email address';
        $missing[] = 'Direct phone number';
        if (! $hasWebsite) {
            $missing[] = 'Official website';
        }

        $enrichmentStatus = 'Needs Review';
        if (! empty($contactName) && $hasWebsite) {
            $enrichmentStatus = 'Partially Complete';
        }

        return [
            'can_promote' => true,
            'promotion_requirements_met' => true,
            'outreach_ready' => false,
            'verified_fields' => $verified,
            'missing_for_outreach' => $missing,
            'enrichment_status' => $enrichmentStatus,
        ];
    }

    /**
     * The target account (CRM school) behind each organisation, so the card can say where the contact is.
     * Phone numbers and emails are not stored; `crm_ref` is the lead number to look up in the CRM.
     *
     * @param  list<int>  $companyIds
     * @return array<int, array<string, mixed>>
     */
    private function accountsFor(int $tenantId, array $companyIds): array
    {
        if ($companyIds === [] || ! \Illuminate\Support\Facades\Schema::hasTable('g2g_target_accounts')) {
            return [];
        }
        $out = [];
        foreach (DB::table('g2g_target_accounts')->where('sub_institute_id', $tenantId)->whereIn('company_id', $companyIds)->orderByDesc('watch_priority')->get() as $a) {
            $out[(int) $a->company_id] = [
                'crm_ref' => $a->crm_ref, 'crm_owner' => $a->crm_owner, 'contact_name' => $a->contact_name,
                'city' => $a->city, 'icp_status' => $a->icp_status, 'icp_tier' => $a->icp_tier,
            ];
        }

        return $out;
    }

    /**
     * Stored matches per opportunity id, best first, with each offer's CURRENT readiness.
     * `is_deliverable` is what the offer is now; `readiness_at_match` is what it was when matched.
     * Readiness never affects the order: match_score decides it.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array<string, mixed>>>
     */
    private function matchedOffers(int $tenantId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = DB::table('g2g_opportunity_matches as m')
            ->leftJoin('g2g_product_offers as p', function ($join) use ($tenantId) {
                $join->on('p.offer_id', '=', 'm.offer_id')->where(fn ($w) => $w->where('p.sub_institute_id', $tenantId)->orWhereNull('p.sub_institute_id'));
            })
            ->where('m.sub_institute_id', $tenantId)->where('m.signal_type', 'opportunity')->whereIn('m.signal_id', $ids)
            ->orderByDesc('m.match_score')
            ->get(['m.signal_id', 'm.offer_id', 'm.match_score', 'm.matched_need_codes', 'm.readiness_at_match', 'm.match_status', 'm.rationale', 'p.name as offer_name', 'p.parent_product as offer_category', 'p.readiness_status', 'p.readiness_confirmed']);

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->signal_id][] = [
                'offer_id' => $r->offer_id,
                'offer_name' => $r->offer_name,
                'offer_category' => $r->offer_category,
                // Why it matches, in the words of the signal and the product (what the matcher found shared). Empty when it was stored without one.
                'rationale' => $r->rationale,
                'match_score' => $r->match_score === null ? null : (int) $r->match_score,
                'matched_need_codes' => json_decode($r->matched_need_codes ?? '[]', true) ?: [],
                'readiness_status' => $r->readiness_status,
                'readiness_at_match' => $r->readiness_at_match,
                'is_deliverable' => (bool) $r->readiness_confirmed,
                'match_status' => $r->match_status,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, string>|null  $productNames  Product Master names by id for the page this row is on (presentMany looks them up once for
     *                                                  all rows); null looks this row's product up by itself
     * @return array<string, mixed>
     */
    public function presentOpportunity(object $row, bool $detail = false, ?array $productNames = null): array
    {
        $sources = json_decode($row->sources ?? '[]', true) ?: [];
        if (is_string($sources)) {
            $sources = json_decode($sources, true) ?: [];
        }
        if (! is_array($sources)) {
            $sources = [];
        }
        $confirmedFacts = json_decode($row->confirmed_facts ?? '[]', true) ?: [];
        $unverifiedClaims = json_decode($row->unverified_claims ?? '[]', true) ?: [];
        $categories = config('signals.opportunities.categories');

        $out = [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'company_name' => $row->company_name,
            'website' => $row->company_website,
            'industry' => $row->company_industry,
            'location' => $row->company_location,
            'company_id' => $row->company_id ? (int) $row->company_id : null,
            'company_name' => $row->company_name ?? 'Identified Enterprise',
            'website' => $row->company_website ?? null,
            'industry' => $row->company_industry ?? null,
            'location' => $row->company_location ?? null,
            'title' => $row->title,
            'category' => $row->category,
            'category_label' => $categories[$row->category] ?? $row->category,
            'signal_kind' => $row->signal_kind ?? null,
            'signal_kind_label' => config('signals.opportunities.signal_kinds')[$row->signal_kind ?? ''] ?? null,
            'observed_event' => $row->observed_event,
            'why_indicates_need' => $row->why_indicates_need,
            'product_fit' => $row->product_fit,
            'product_name' => $row->product_name,
            // The ten-family classification of what kind of signal this is (null when its trigger type does not clearly belong to one).
            'signal_family' => ($fam = \App\Domain\Portfolio\TaxonomyService::familyForTrigger($row->trigger_type ?? null)) === null ? null
                : ['code' => $fam, 'label' => \App\Domain\Portfolio\TaxonomyService::signalFamilies()[$fam]['label'], 'examples' => \App\Domain\Portfolio\TaxonomyService::signalFamilies()[$fam]['examples']],
            'relevant_offer_id' => $row->relevant_offer_id ?? null,
            'relevant_offer_name' => $row->relevant_offer_name ?? null,
            'urgency' => $row->urgency ?? '30-60 days',
            'feed_section' => $row->feed_section ?? 'watchlist',
            'confirmed_facts' => $confirmedFacts,
            'unverified_claims' => $unverifiedClaims,
            'recommended_action' => $row->recommended_action,
            'priority' => $row->priority,
            'qualification' => $row->qualification,
            'confidence' => $row->confidence,
            'review_status' => $row->review_status,
            'review_notes' => $row->review_notes ?? null,
            'ingestion_source_id' => $row->ingestion_source_id ? (int) $row->ingestion_source_id : null,
            'primary_source' => $sources[0] ?? null,
            'source_count' => count($sources),
            'source_published_at' => $row->source_published_at,
            'event_date' => $row->event_date,
            'report_date' => Carbon::parse($row->report_date)->toDateString(),
            'report_date' => $row->report_date ? Carbon::parse($row->report_date)->toDateString() : null,
            'first_discovered_at' => Carbon::parse($row->first_discovered_at)->toIso8601String(),
            'last_verified_at' => Carbon::parse($row->last_verified_at)->toIso8601String(),
            // Was this signal first discovered on the research day it is listed under, or only re-observed by that day's run? (null = no run date to compare)
            'discovered_on_report_date' => $row->report_date
                ? Carbon::parse($row->first_discovered_at)->setTimezone((string) config('signals.timezone', 'Asia/Kolkata'))->toDateString() === Carbon::parse($row->report_date)->toDateString()
                : null,
            'research_run_id' => (int) $row->research_run_id,
            'research_run_id' => $row->research_run_id ? (int) $row->research_run_id : null,
            // Added by a person, not found by research: it has no run, and its day is the day it was saved.
            'found_via' => self::foundVia($row),
            // Where a connector post came from, with its three dates kept apart (published by the source / received into G2G / fetched by a sync).
            'connector' => self::connectorOrigin($row),
            // Source identity and Market Context, kept apart: where it came from vs which market it was found for (or Unassigned).
        ] + self::identityFields($row) + [
            // Which AI delivered it (claude | gpt | deepseek | gemini), or null.
            'ai_source' => \App\Domain\Signals\AiSignals\AiSignalProviders::keyFromSourceLabel($row->import_source ?? null),
            'entered_manually' => in_array($row->import_source ?? null, [MarketImporter::MANUAL_SOURCE, 'manual'], true) && ! $row->research_run_id,
            // The day it was saved, in the signals timezone (the day it is listed under). Null for researched rows.
            'captured_on' => in_array($row->import_source ?? null, [MarketImporter::MANUAL_SOURCE, 'manual'], true) && ! $row->research_run_id && $row->created_at
                ? Carbon::parse($row->created_at, (string) config('app.timezone', 'UTC'))->setTimezone((string) config('signals.timezone', 'Asia/Kolkata'))->toDateString() : null,
        ];
        // Imported (demand-side) fields. Present as null on researched rows.
        $expiresAt = $row->expires_at ?? null;
        $daysLeft = $expiresAt ? (int) Carbon::today()->diffInDays(Carbon::parse($expiresAt)->startOfDay(), false) : null;
        $scoreKeys = ['buying_signal', 'problem_fit', 'product_fit', 'accessibility', 'urgency', 'potential_value', 'evidence_quality'];
        $scores = isset($row->score_total) ? array_combine($scoreKeys, array_map(fn ($k) => isset($row->{'score_' . $k}) ? (int) $row->{'score_' . $k} : null, $scoreKeys)) + ['total' => (int) $row->score_total] : null;
        $out['card'] = (new \App\Domain\Signals\Market\CardPresenter())->face([
            'company_name' => $out['company_name'], 'company_type' => $row->company_type ?? null, 'company_state' => $row->company_state ?? null,
            'location' => $out['location'], 'website' => $out['website'],
            'title' => $row->title, 'trigger_summary' => $row->trigger_summary ?? null,
            'observed_event' => $row->observed_event, 'likely_problem' => $row->likely_problem ?? null, 'why_indicates_need' => $row->why_indicates_need,
            'soft_marketing_angle' => $row->soft_marketing_angle ?? null, 'recommended_action' => $row->recommended_action,
            'entry_point' => $row->entry_point ?? null, 'urgency' => $row->urgency ?? null, 'score_urgency' => isset($row->score_urgency) ? (int) $row->score_urgency : null,
            'feed_section' => $row->feed_section ?? null, 'days_left' => $daysLeft, 'claim_level' => $row->claim_level ?? null,
            'import_source' => $row->import_source ?? null, 'source_url' => $row->source_url ?? null, 'primary_source' => $sources[0] ?? null,
            'source_published_at' => $row->source_published_at, 'event_date' => $row->event_date,
        ]);
        $productId = (int) ($row->product_master_id ?? 0);
        $out += [
            'strength' => ['act_this_week' => 'hot', 'act_this_month' => 'warm', 'nurture' => 'watch'][$out['card']['urgency_band'] ?? 'nurture'] ?? 'watch',
            'strength_reason' => $row->score_reasoning ?? null,
            'buying_intent' => $row->buying_intent ?? null,
            'assessment' => is_string($row->assessment ?? null) ? (json_decode($row->assessment, true) ?: null) : ($row->assessment ?? null),
            'pipeline_status' => $row->pipeline_status ?? 'NEW',
            'trigger_type' => $row->trigger_type ?? null,
            'trigger_summary' => $row->trigger_summary ?? null,
            'reference_no' => $row->reference_no ?? null,
            'source_url' => $row->source_url ?? null,
            'source_title' => $row->source_title ?? null,
            'expires_at' => $expiresAt ? Carbon::parse($expiresAt)->toDateString() : null,
            'days_left' => $daysLeft,
            'is_expired' => $daysLeft !== null && $daysLeft < 0,
            'claim_level' => $row->claim_level ?? null,
            'fetch_level' => $row->fetch_level ?? null,
            'evidence_note' => $row->evidence_note ?? null,
            'business_fit' => $row->business_fit ?? null,
            'product' => $this->productKeyOf($row->business_fit ?? null, (int) ($row->sub_institute_id ?? 0)),
            'candidate_need_codes' => json_decode($row->candidate_need_codes ?? '[]', true) ?: [],
            'buyer_segment' => $row->buyer_segment ?? null,
            'buyer_type' => $row->company_type ?? null,
            'buyer_state' => $row->company_state ?? null,
            'likely_problem' => $row->likely_problem ?? null,
            'likely_stakeholder' => $row->likely_stakeholder ?? null,
            'what_we_could_sell' => $row->what_we_could_sell ?? null,
            'entry_point' => $row->entry_point ?? null,
            'scale' => $row->scale ?? null,
            'estimated_value' => $row->estimated_value ?? null,
            'is_government_track' => (bool) ($row->is_government_track ?? false),
            'partner_route_note' => $row->partner_route_note ?? null,
            'soft_marketing_angle' => $row->soft_marketing_angle ?? null,
            'scores' => $scores,
            'score_reasoning' => $row->score_reasoning ?? null,
            'is_sample' => (bool) ($row->is_sample ?? false),
            'matched_offers' => [],
            // How far the age can be trusted, from the date columns themselves (the stored date_status column may not be filled yet).
            'date_info' => DateStatus::classify($row->event_date, $row->source_published_at),
            'product_master_id' => $productId > 0 ? $productId : null,
            'product_master_name' => $productId > 0 ? (($productNames ?? FeedFilters::productNames((int) ($row->sub_institute_id ?? 0), [$row]))[$productId] ?? null) : null,
            'product_key' => $row->product_key ?? $this->productKeyOf($row->business_fit ?? null, (int) ($row->sub_institute_id ?? 0)),
            'offer_id' => $row->offer_id ?? null,
            // How the product relationship is known (additive): the signal's own product_key, or an older record's business_fit; null when neither is stored.
            'product_match_basis' => trim((string) ($row->product_key ?? '')) !== '' ? 'product_key' : ($this->productKeyOf($row->business_fit ?? null, (int) ($row->sub_institute_id ?? 0)) !== null ? 'business_fit' : null),
            'customer_model' => $row->customer_model ?? null,
            'region_scope' => ($row->region_scope ?? null) ? (is_string($row->region_scope) ? (json_decode($row->region_scope, true) ?: $row->region_scope) : $row->region_scope) : null,
            'icp_version' => ($row->icp_version ?? null) ? (int) $row->icp_version : null,
            'import_source' => $row->import_source ?? null,
            // How it was ingested (additive): the ingestion source's type (file | url) and connector platform, from the existing join.
            'ingestion_type' => $row->ingestion_type ?? null,
            'ingestion_platform' => $row->ingestion_platform ?? null,
            'updated_at' => ($row->updated_at ?? null) ? Carbon::parse($row->updated_at)->toIso8601String() : null,
            'created_at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
            'run_started_at' => isset($row->run_started_at) && $row->run_started_at ? Carbon::parse($row->run_started_at)->toIso8601String() : null,
            'sources' => $sources,
        ];

        $out += $this->signalPlaceKeys($row);

        if ($detail) {
            $out['sources'] = $sources;
            $out['reviewed_at'] = $row->reviewed_at ? Carbon::parse($row->reviewed_at)->toIso8601String() : null;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    /** The product key a stored `business_fit` value stands for (null for an unassigned or multi-product record). */
    /**
     * Narrows a runs query to the selected scope by what each run STORES (customer model, sub-product, region), which does not change when an ICP
     * or an offer is edited. A run saved before those were stored is matched, as before, by its scope key.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $q
     * @param  list<array<string, mixed>>|null  $regions
     */
    private function runInScope($q, ?string $scopeKey, ?string $offerId, string $model, ?array $regions)
    {
        $hasHash = $scopeKey !== null && \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key');
        if (! \App\Support\ColumnExists::has('g2g_research_runs', 'customer_model')) {
            return $hasHash ? $q->where('scope_key', $scopeKey) : $q;
        }
        $regionJson = \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($regions);

        return $q->where(function ($w) use ($offerId, $model, $regionJson, $hasHash, $scopeKey) {
            $w->where(function ($x) use ($offerId, $model, $regionJson) {
                $x->where('customer_model', $model);
                $offerId === null ? $x->whereNull('offer_id') : $x->where('offer_id', $offerId);
                $regionJson === null ? $x->whereNull('region_scope') : $x->where('region_scope', $regionJson);
            });
            if ($hasHash) {
                $w->orWhere(fn ($x) => $x->whereNull('customer_model')->where('scope_key', $scopeKey));
            }
        });
    }

    /** The same test for one run already loaded. @param list<array<string, mixed>>|null $regions */
    private function runIsInScope(ResearchRun $run, ?string $scopeKey, ?string $offerId, string $model, ?array $regions): bool
    {
        if ($run->customer_model === null) {
            return ! \App\Support\ColumnExists::has('g2g_research_runs', 'scope_key') || $run->scope_key === $scopeKey;
        }

        return $run->customer_model === $model && ($run->offer_id ?: null) === $offerId
            && ($run->region_scope ?: null) === \App\Domain\Signals\Opportunities\ResearchRunScope::regionJson($regions);
    }

    /** Run statuses that count as a successful run for the date history (see runDates). */
    private const SUCCESS_STATUSES = ['success', 'partial'];

    private function productKeyOf(?string $fit, int $tenantId = 0): ?string
    {
        foreach (ProductCatalog::definitionsFor($tenantId) as $key => $d) {
            if ($fit !== null && $d['business_fit'] === $fit) {
                return $key;
            }
        }

        return null;
    }

    private function presentRun(ResearchRun $r): array
    {
        return [
            'id' => $r->id,
            'product_key' => $r->product_key,
            'customer_model' => $r->customer_model,
            'offer_id' => $r->offer_id,
            'region_scope' => $r->region_scope ? json_decode((string) $r->region_scope, true) : null,
            'scope_key' => $r->scope_key,
            'updated_at' => $r->updated_at?->toIso8601String(),   // the run's heartbeat: it changes whenever progress is saved
            'report_date' => $r->report_date?->toDateString(),
            'trigger' => $r->trigger,
            'status' => $r->status,
            'stage' => $r->stage ?? ($r->status === 'running' ? 'preparing' : ($r->status === 'failed' ? 'failed' : 'completed')),
            'stage_message' => $r->stage_message ?? ($r->status === 'running' ? 'Research is in progress...' : $r->error_message),
            'started_at' => $r->started_at?->toIso8601String(),
            'completed_at' => $r->completed_at?->toIso8601String(),
            'duration_ms' => $r->duration_ms,
            'queries_run' => $r->queries_run,
            'queries_failed' => $r->queries_failed,
            'sources_found' => $r->sources_found,
            'companies_researched' => $r->companies_researched,
            'opportunities_qualified' => $r->opportunities_qualified,
            'opportunities_new' => $r->opportunities_new,
            'opportunities_rejected' => $r->opportunities_rejected,
            'search_provider' => $r->search_provider,
            'ai_provider' => $r->ai_provider,
            'ai_model' => $r->ai_model,
            'error_code' => $r->error_code,
            'error_message' => $r->error_message,
            // Stage-by-stage accounting (null for runs made before the stage_stats column existed).
            'stage_stats' => $r->getAttribute('stage_stats'),
            'stage_stats_persisted' => array_key_exists('stage_stats', $r->getAttributes()),
            // What the run was for and what it cost. null is "unknown" and stays null (a host that has not run the cost migration, a run made
            // before it, a cost whose model has no price, calls priced in two currencies): it is never shown as 0. A run that spent nothing stores 0, and
            // that is shown as 0. ai_cost is in ai_cost_currency; the two are null together.
            'product_master_id' => $r->product_master_id === null ? null : (int) $r->product_master_id,
            'ai_input_tokens' => $r->ai_input_tokens === null ? null : (int) $r->ai_input_tokens,
            'ai_output_tokens' => $r->ai_output_tokens === null ? null : (int) $r->ai_output_tokens,
            'ai_cost' => $r->ai_cost === null ? null : (float) $r->ai_cost,
            'ai_cost_currency' => $r->ai_cost_currency === null ? null : (string) $r->ai_cost_currency,
            'search_requests' => $r->search_requests === null ? null : (int) $r->search_requests,
            'search_credits' => $r->search_credits === null ? null : (float) $r->search_credits,
            'duration_seconds' => $r->status === 'running' || $r->started_at === null || $r->completed_at === null
                ? null
                : max(0, $r->completed_at->getTimestamp() - $r->started_at->getTimestamp()),
        ];
    }
}
