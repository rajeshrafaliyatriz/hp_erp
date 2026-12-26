<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\Crm\Geo\CrmPlace;
use App\Domain\Crm\Leads\LeadLinkNames;
use App\Domain\Crm\Leads\LeadLinks;
use App\Domain\Crm\Sales\GtmSyncGuard;
use App\Domain\Crm\Sales\OpportunityEvents;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\Crm\Sales\OpportunityStageHistory;
use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\Geo\GeoFilter;
use App\Domain\ProductMaster\ProductAccess;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmAuditTrail;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmBulkActions;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmComments;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmDocuments;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmEmailLinks;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmExport;
use App\Http\Controllers\Controller;
use App\Services\Crm\DealOutcomes;
use App\Services\Crm\LossReasons;
use App\Support\ColumnExists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Opportunities - the legacy CRM's "Potentials" module, relabeled. No
 * duplicate-detection/merge pair here, same reasoning as Campaigns: two
 * same-named deals for one Organization can be legitimately different
 * records, not an accidental double-entry the way a Lead/Contact/
 * Organization/Product usually is. Re-confirmed, not just carried over,
 * during Phase 6's cross-cutting polish pass - merging would risk folding
 * two genuinely distinct deals' stage history/line items into one.
 *
 * Deliberately separate from the GTM & Revenue module's `gtm_deals` - see
 * this phase's plan for why. The only connection point is
 * `converted_from_gtm_deal_id`, written by GTM's own deal-won flow
 * (Phase 5), never by anything in this controller.
 */
class CrmOpportunityController extends Controller
{
    use ResolvesApiIdentity;
    use HasCrmBulkActions;
    use HasCrmExport;
    use HasCrmComments;
    use HasCrmDocuments;
    use HasCrmEmailLinks;
    use HasCrmAuditTrail;

    /** @var array<string, string> db column => CSV header, in export column order. */
    private const EXPORT_COLUMNS = [
        'name' => 'Name', 'amount' => 'Amount', 'currency' => 'Currency', 'sales_stage' => 'Sales Stage',
        'probability' => 'Probability', 'closing_date' => 'Closing Date', 'lead_source' => 'Lead Source',
        'potential_type' => 'Type', 'next_step' => 'Next Step', 'forecast_category' => 'Forecast Category',
        'description' => 'Description', 'assigned_to' => 'Assigned To (user id)',
    ];

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = $this->baseQuery($identity['sub_institute_id']);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('op.name', 'like', "%{$search}%");
        }

        if ($salesStage = $request->input('sales_stage')) {
            $query->where('op.sales_stage', $salesStage);
        }

        if ($organizationId = $request->input('organization_id')) {
            $query->where('op.organization_id', $organizationId);
        }

        // Reverse lookup for a Contact's own detail page ("which deals is this
        // person tagged on") - Contact<->Opportunity is a M:M junction, not a
        // column on crm_opportunities, so this can't be a plain ->where().
        if ($contactId = $request->input('contact_id')) {
            $query->whereExists(function ($sub) use ($contactId) {
                $sub->select(DB::raw(1))
                    ->from('crm_opportunity_contacts as oc')
                    ->whereColumn('oc.opportunity_id', 'op.id')
                    ->where('oc.contact_id', $contactId);
            });
        }

        // Region / State / City (GEO-CONTRACT 2.2) on the opportunity's own place; ANDed with the search, the stage, the organisation and the person. The facets count the rows
        // those leave, not the place itself.
        $geo = GeoFilter::fromInput($request);
        $geoFacets = CrmPlace::facets($request, $geo, 'opportunity', $query, 'op.state_id', 'op.city_id');
        CrmPlace::filter($geo, 'opportunity', $query, 'op.state_id', 'op.city_id');

        $sortableColumns = ['name', 'amount', 'sales_stage', 'closing_date', 'created_at'];
        $sortBy = in_array($request->input('sort_by'), $sortableColumns, true) ? $request->input('sort_by') : 'created_at';
        $sortDir = strtolower((string) $request->input('sort_dir')) === 'desc' ? 'desc' : 'asc';

        $total = (clone $query)->count();
        $rows = $query->orderBy('op.' . $sortBy, $sortDir)->forPage($page, $perPage)->get();
        $this->names((int) $identity['sub_institute_id'])->warm($rows);   // the page's products in one query
        $reasons = app(LossReasons::class);   // the organisation's loss reasons, asked once for the whole page

        return response()->json([
            'status' => 1,
            'message' => 'Opportunities.',
            'data' => [
                'items' => $rows->map(fn ($row) => $this->resource($row, $reasons))->all(),
                'pagination' => [
                    'current_page' => $page,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                    'per_page' => $perPage,
                    'total' => $total,
                ],
            ],
        ] + ($geoFacets !== null ? ['geo_facets' => $geoFacets] : []));
    }

    /**
     * Stage-bucketed counts + per-currency totals for the kanban board -
     * mirrors GTM's own DealController::pipeline() shape. Per-currency, never
     * summed across currencies (same discipline GTM's own pipeline uses) -
     * amounts in different currencies are not the same number.
     */
    public function pipeline(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $stages = DB::table('crm_picklist_values')
            ->where('module', 'opportunities')
            ->where('field_key', 'sales_stage')
            ->where('status', true)
            ->orderBy('sort_order')
            ->get(['value', 'label', 'color']);

        $counts = DB::table('crm_opportunities')
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->whereNull('deleted_at')
            ->selectRaw('sales_stage, currency, COUNT(*) as cnt, SUM(amount) as total')
            ->groupBy('sales_stage', 'currency')
            ->get();

        $byStage = [];
        foreach ($counts as $row) {
            $byStage[$row->sales_stage]['count'] = ($byStage[$row->sales_stage]['count'] ?? 0) + (int) $row->cnt;
            if ($row->currency) {
                $byStage[$row->sales_stage]['totals'][$row->currency] = (float) $row->total;
            }
        }

        $result = $stages->map(fn ($stage) => [
            'stage' => $stage->value,
            'label' => $stage->label,
            'color' => $stage->color,
            'count' => $byStage[$stage->value]['count'] ?? 0,
            'totalAmount' => array_sum($byStage[$stage->value]['totals'] ?? []),
        ])->all();

        // Slice 11 (S11b): the codes `lossReasonCode` accepts, with their plain-English labels, so the screens can offer them: the organisation's own list (Master Setup > Loss reasons),
        // which is config/crm_sales.php's until it saves one; a list, in the order the organisation chose (the config's order for the standard seven).
        $lossReasons = [];
        foreach (OpportunityRules::lossReasons((int) $identity['sub_institute_id']) as $code => $label) {
            $lossReasons[] = ['code' => (string) $code, 'label' => $label];
        }

        $data = ['stages' => $result, 'lossReasons' => $lossReasons];
        // Master Setup > Won and lost stages: the stage values the screens treat as won and as lost. Said only once the organisation has chosen words that are not `Closed Won` / `Closed Lost`, so
        // the answer of every other organisation is exactly what it always was (the screens read a missing key as the standard words).
        $outcomes = app(DealOutcomes::class);
        if ($outcomes->isCustom((int) $identity['sub_institute_id'])) {
            [$data['won'], $data['lost']] = $outcomes->closedStages((int) $identity['sub_institute_id']);
        }

        return response()->json(['status' => 1, 'message' => 'Opportunity pipeline.', 'data' => $data]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        if (! $row) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        // The deal's own page also says where it came from (its lead and its signal): read here, never for the list.
        return response()->json(['status' => 1, 'message' => 'Opportunity.', 'data' => array_merge($this->resource($row), $this->sourceLinks($row, (int) $identity['sub_institute_id']))]);
    }

    public function store(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $this->acceptLinkAliases($request);
        $linked = $this->hasLinkColumns();
        CrmPlace::normalise($request, 'opportunity');

        $validator = Validator::make($request->all(), CrmPlace::rules('opportunity') + [
            'name' => 'required|string|max:191',
            'assignedTo' => 'required|integer',
            'organizationId' => 'nullable|integer',
            'campaignId' => 'nullable|integer',
            'amount' => 'nullable|numeric',
            'probability' => 'nullable|numeric|min:0|max:100',
        ] + $this->linkRules($linked, (int) $identity['sub_institute_id']));

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        // A bad organizationId/campaignId would otherwise hit a raw
        // foreign-key violation (a 500, not a clean error) - checked
        // explicitly, same reasoning as CrmProductController's taxRateId fix.
        if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], 'organizationId', 'crm_organizations', 'Organization')) !== null) {
            return $rejection;
        }
        if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], 'campaignId', 'crm_campaigns', 'Campaign')) !== null) {
            return $rejection;
        }

        $data = $this->payload($request, withLinks: $linked);
        // The place (GEO-CONTRACT 2.3): the picker's ids; with none sent, a new opportunity starts in its organisation's place, so the deal is where its customer is.
        $place = CrmPlace::forWrite('opportunity', $request->all(), $data);
        if ($place['problem'] !== null) {
            return response()->json(CrmPlace::problemBody($place['problem']), 422);
        }
        $data = $place['attributes'] === []
            ? CrmPlace::copyPlace(CrmPlace::ofOrganization((int) $identity['sub_institute_id'], ($data['organization_id'] ?? null) !== null ? (int) $data['organization_id'] : null), 'opportunity', $data) + $data
            : $place['attributes'] + $data;

        // The product and the loss reason, the reason a lost deal needs, and the fields a stage may ask for (config/crm_sales.php; slice 11).
        if (($rejection = $this->rejectByLinksAndRules((int) $identity['sub_institute_id'], null, $data, $linked)) !== null) {
            return $rejection;
        }

        $data['opportunity_no'] = 'OPP-' . Str::upper(Str::random(8));
        $data['sub_institute_id'] = $identity['sub_institute_id'];
        $data['created_by'] = $identity['user_id'];
        $data['created_at'] = now();
        $data['updated_at'] = now();

        // The row and its first history row stand together (slice 11).
        $id = DB::transaction(function () use ($data, $identity) {
            $id = DB::table('crm_opportunities')->insertGetId($data);

            if (! empty($data['sales_stage'])) {
                $this->writeStageHistory($id, null, $data['sales_stage'], $data['amount'] ?? null, $data['probability'] ?? null, $data['closing_date'] ?? null, $identity['user_id']);
            }

            return $id;
        });

        OpportunityEvents::created($identity['sub_institute_id'], $id, $identity['user_id'], isset($data['organization_id']) ? (int) $data['organization_id'] : null, false);
        // The sync with GTM is bookkeeping: whatever it does, the saved record answers as it always did (defect D17).
        GtmSyncGuard::opportunityToGtm($identity['sub_institute_id'], $id, $identity['user_id']);

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Opportunity created.', 'data' => $this->resource($row)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $existing = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $existing) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $this->acceptLinkAliases($request);
        $linked = $this->hasLinkColumns();
        CrmPlace::normalise($request, 'opportunity');

        $validator = Validator::make($request->all(), CrmPlace::rules('opportunity') + [
            'name' => 'sometimes|required|string|max:191',
            'assignedTo' => 'sometimes|required|integer',
            'organizationId' => 'nullable|integer',
            'campaignId' => 'nullable|integer',
            'amount' => 'nullable|numeric',
            'probability' => 'nullable|numeric|min:0|max:100',
        ] + $this->linkRules($linked, (int) $identity['sub_institute_id']));

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], 'organizationId', 'crm_organizations', 'Organization')) !== null) {
            return $rejection;
        }
        if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], 'campaignId', 'crm_campaigns', 'Campaign')) !== null) {
            return $rejection;
        }

        $data = $this->payload($request, forUpdate: true, withLinks: $linked);
        // A pick replaces the place; nothing said leaves it alone (an opportunity has no words of its own to re-resolve).
        $place = CrmPlace::forWrite('opportunity', $request->all(), $data, $existing);
        if ($place['problem'] !== null) {
            return response()->json(CrmPlace::problemBody($place['problem']), 422);
        }
        $data = $place['attributes'] + $data;
        $data['updated_by'] = $identity['user_id'];
        $data['updated_at'] = now();

        if (($rejection = $this->rejectByLinksAndRules((int) $identity['sub_institute_id'], $existing, $data, $linked)) !== null) {
            return $rejection;
        }

        // The history row and the update stand together (slice 11).
        DB::transaction(function () use ($existing, $data, $identity, $id) {
            $this->maybeWriteStageHistory($existing, $data, $identity['user_id']);
            DB::table('crm_opportunities')->where('id', $id)->update($data);
        });

        $this->recordCrmAudit('crm.opportunity.updated', $identity['sub_institute_id'], $this->auditEntityType(), $id, $identity['user_id'], (array) $existing, array_merge((array) $existing, $data));
        OpportunityEvents::stageChanged($identity['sub_institute_id'], $id, $existing->sales_stage, $data['sales_stage'] ?? null, $identity['user_id']);
        // A win makes the company a customer: its Organization is found or created now (after the row is saved, before the GTM sync reads it).
        OpportunityWon::afterChange($identity['sub_institute_id'], $id, $existing->sales_stage, $data['sales_stage'] ?? null, $identity['user_id']);
        GtmSyncGuard::opportunityToGtm($identity['sub_institute_id'], $id, $identity['user_id']);

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Opportunity updated.', 'data' => $this->resource($row)]);
    }

    /** Dedicated stage-change endpoint for the kanban board's drag-to-move - same history-writing rule as update(), just a narrower, purpose-built surface. */
    public function changeStage(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $existing = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $existing) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $this->acceptLinkAliases($request);
        $linked = $this->hasLinkColumns();

        $validator = Validator::make($request->all(), [
            'salesStage' => 'required|string|max:100',
            'amount' => 'nullable|numeric',
            'probability' => 'nullable|numeric|min:0|max:100',
            'closingDate' => 'nullable|date',
            'closeReason' => 'nullable|string|max:1000',
        ] + $this->linkRules($linked, (int) $identity['sub_institute_id'], ['productMasterId']));

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $data = ['sales_stage' => $request->input('salesStage'), 'updated_by' => $identity['user_id'], 'updated_at' => now()];

        foreach (['amount', 'probability', 'closingDate'] as $key) {
            $column = $key === 'closingDate' ? 'closing_date' : $key;
            if ($request->has($key)) {
                $data[$column] = $request->input($key);
            }
        }

        if ($request->filled('closeReason')) {
            $data['close_reason'] = $request->input('closeReason');
        }

        if ($linked && $request->has('lossReasonCode')) {
            $data['loss_reason_code'] = trim((string) $request->input('lossReasonCode')) === '' ? null : (string) $request->input('lossReasonCode');
        }

        if (($rejection = $this->rejectByLinksAndRules((int) $identity['sub_institute_id'], $existing, $data, $linked)) !== null) {
            return $rejection;
        }

        DB::transaction(function () use ($existing, $data, $identity, $id) {
            $this->maybeWriteStageHistory($existing, $data, $identity['user_id']);
            DB::table('crm_opportunities')->where('id', $id)->update($data);
        });
        OpportunityEvents::stageChanged($identity['sub_institute_id'], $id, $existing->sales_stage, $data['sales_stage'], $identity['user_id']);
        OpportunityWon::afterChange($identity['sub_institute_id'], $id, $existing->sales_stage, $data['sales_stage'], $identity['user_id']);
        GtmSyncGuard::opportunityToGtm($identity['sub_institute_id'], $id, $identity['user_id']);
        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Stage updated.', 'data' => $this->resource($row)]);
    }

    /**
     * The checks that depend on what an opportunity is FOR and on the pipeline rules in config/crm_sales.php (slice 11), for a create ($existing is null), an
     * edit and a stage move alike. Returns the 422 to answer with, or null. May change $data: a coded loss reason fills an empty free-text reason, and moving
     * out of Closed Lost clears the code (a reopened deal is no longer lost).
     *
     *   - the product must be the organisation's own or a shared one (a product of another organisation is a 422, never stored);
     *   - a loss reason code belongs to a lost opportunity;
     *   - a move INTO Closed Lost needs a reason: the free text that has always been required, or a code (which counts as saying why), and a code when the
     *     organisation's switch says so (Master Setup > Loss reasons; until it saves one, config crm_sales.loss_reason_required, off by default). "Only on the actual
     *     transition INTO Closed Lost, not on every later edit", as before;
     *   - a move INTO a stage the config lists needs that stage's fields filled (crm_sales.required_to_enter, empty by default), answered field by field.
     *
     * @param  array<string, mixed>  $data  column => value about to be written
     */
    private function rejectByLinksAndRules(int $tenantId, ?object $existing, array &$data, bool $linked): ?JsonResponse
    {
        if ($linked) {
            $product = $data['product_master_id'] ?? null;
            if ($product !== null && ! LeadLinks::productVisible($tenantId, (int) $product)) {
                return response()->json(['status' => 0, 'message' => 'Product not found.', 'errors' => ['productMasterId' => ['Choose one of your own products.']]], 422);
            }
        }

        $codeGiven = $linked && ($data['loss_reason_code'] ?? null) !== null;
        $target = array_key_exists('sales_stage', $data) ? $data['sales_stage'] : ($existing->sales_stage ?? null);

        // the stage that means "lost" is the organisation's own choice (Master Setup > Won and lost stages); `Closed Lost` until it saves another
        $outcomes = app(DealOutcomes::class);
        $lost = $outcomes->lostStage($tenantId);

        if ($codeGiven && ! OpportunityRules::isClosedLost($target, $tenantId, $outcomes)) {
            return response()->json(['status' => 0, 'code' => 'loss_reason_not_lost', 'message' => 'A loss reason can only be given for a lost opportunity.', 'errors' => ['lossReasonCode' => ['Only for ' . $lost . '.']]], 422);
        }

        $entering = trim((string) $target) !== '' && ($existing === null || ! OpportunityRules::same($existing->sales_stage ?? null, $target));

        if ($entering && OpportunityRules::isClosedLost($target, $tenantId, $outcomes)) {
            $code = $linked ? trim((string) ($codeGiven ? $data['loss_reason_code'] : ($existing->loss_reason_code ?? ''))) : '';

            if ($linked && OpportunityRules::lossReasonRequired($tenantId) && $code === '') {
                return response()->json(['status' => 0, 'code' => 'loss_reason_required', 'message' => 'Choose why this opportunity was lost.', 'errors' => ['lossReasonCode' => ['Required for ' . $lost . '.']]], 422);
            }

            if (trim((string) ($data['close_reason'] ?? $existing->close_reason ?? '')) === '') {
                if ($code === '') {
                    return response()->json(['status' => 0, 'code' => 'reason_required', 'message' => 'Say why this opportunity was lost - it is the only way the pipeline learns from it.'], 422);
                }
                // A coded reason counts as saying why; the older screens and the GTM deal read the free text, so it carries the code's label.
                $data['close_reason'] = OpportunityRules::lossReason($code, $tenantId)['label'];
            }
        }

        if ($linked && $existing !== null && OpportunityRules::isClosedLost($existing->sales_stage ?? null, $tenantId, $outcomes) && array_key_exists('sales_stage', $data)
            && ! OpportunityRules::isClosedLost($data['sales_stage'], $tenantId, $outcomes) && ! array_key_exists('loss_reason_code', $data)) {
            $data['loss_reason_code'] = null;
        }

        if ($entering) {
            $effective = [];
            foreach (['amount', 'closing_date', 'probability', 'product_master_id'] as $field) {
                $effective[$field] = array_key_exists($field, $data) ? $data[$field] : ($existing->{$field} ?? null);
            }
            $missing = OpportunityRules::missing($target, $effective);
            if ($missing !== []) {
                return response()->json(OpportunityRules::missingBody(trim((string) $target), $missing), 422);
            }
        }

        return null;
    }

    /** The two new fields may be sent in snake_case as the contract spells them; the endpoint reads them in the camelCase it uses everywhere else. */
    private function acceptLinkAliases(Request $request): void
    {
        foreach (['product_master_id' => 'productMasterId', 'loss_reason_code' => 'lossReasonCode'] as $snake => $camel) {
            if ($request->has($snake) && ! $request->has($camel)) {
                $request->merge([$camel => $request->input($snake)]);
            }
        }
    }

    /**
     * Whether this host has the two columns slice 11 adds. The code reaches a server before its migration does: until it has them the fields are ignored (not an
     * error) and the response shows no product and no coded reason. ColumnExists::all, not ::has (has() throws on the live MariaDB 10.1, DB-RULES D20).
     */
    private function hasLinkColumns(): bool
    {
        return array_diff(['product_master_id', 'loss_reason_code'], ColumnExists::all('crm_opportunities')) === [];
    }

    /**
     * @param  int  $tenantId  whose list of loss reasons the code must be in (Master Setup > Loss reasons; the config's seven until the organisation saves one)
     * @param  list<string>  $except  rules to leave out (the stage endpoint takes the loss reason but not the product)
     * @return array<string, mixed>
     */
    private function linkRules(bool $linked, int $tenantId, array $except = []): array
    {
        if (! $linked) {
            return [];
        }

        return array_diff_key([
            'productMasterId' => 'nullable|integer|min:1',
            'lossReasonCode' => ['nullable', 'string', 'max:30', Rule::in(OpportunityRules::lossReasonCodes($tenantId))],
        ], array_flip($except));
    }

    /** @var array<int, LeadLinkNames> the names of one organisation's products, kept for the request (the controller may serve several organisations in a process) */
    private array $linkNames = [];

    private function names(int $tenantId): LeadLinkNames
    {
        return $this->linkNames[$tenantId] ??= new LeadLinkNames($tenantId);
    }

    public function stageHistory(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $rows = DB::table('crm_opportunity_stage_history')
            ->where('opportunity_id', $id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 1,
            'message' => 'Stage history.',
            'data' => $rows->map(fn ($row) => [
                'id' => (string) $row->id,
                'fromStage' => $row->from_stage,
                'toStage' => $row->to_stage,
                'amount' => $row->amount !== null ? (float) $row->amount : null,
                'probability' => $row->probability !== null ? (float) $row->probability : null,
                'closingDate' => $row->closing_date,
                'changedBy' => $row->changed_by ? (string) $row->changed_by : null,
                'createdAt' => $row->created_at,
            ])->all(),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $existing = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $existing) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        DB::table('crm_opportunities')->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $identity['user_id'],
        ]);

        $this->recordCrmAudit(
            'crm.opportunity.deleted', $identity['sub_institute_id'], $this->auditEntityType(), $id, $identity['user_id'],
            (array) $existing,
            array_merge((array) $existing, ['deleted_at' => now()->toDateTimeString(), 'deleted_by' => $identity['user_id']]),
        );

        return response()->json(['status' => 1, 'message' => 'Opportunity moved to Recycle Bin.']);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return $this->bulkDeleteRows($request, 'crm_opportunities', $identity['sub_institute_id'], $identity['user_id'], 'Opportunity');
    }

    public function bulkAssign(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return $this->bulkAssignRows($request, 'crm_opportunities', $identity['sub_institute_id'], $identity['user_id'], 'Opportunity');
    }

    // ── Contacts junction ──────────────────────────────────────────────

    public function contacts(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $rows = DB::table('crm_opportunity_contacts as oc')
            ->join('crm_contacts as c', 'c.id', '=', 'oc.contact_id')
            ->where('oc.opportunity_id', $id)
            ->whereNull('c.deleted_at')
            ->select('oc.id as row_id', 'c.id as contact_id', 'c.first_name', 'c.last_name', 'c.title', 'c.email')
            ->get();

        return response()->json([
            'status' => 1,
            'message' => 'Opportunity contacts.',
            'data' => $rows->map(fn ($row) => [
                'id' => (string) $row->row_id,
                'contactId' => (string) $row->contact_id,
                'name' => trim("{$row->first_name} {$row->last_name}"),
                'subLabel' => $row->title ?: $row->email,
            ])->all(),
        ]);
    }

    public function addContact(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $validator = Validator::make($request->all(), ['contactId' => 'required|integer']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $contactId = (int) $request->input('contactId');
        $contactExists = DB::table('crm_contacts')
            ->where('id', $contactId)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->whereNull('deleted_at')
            ->exists();

        if (! $contactExists) {
            return response()->json(['status' => 0, 'message' => 'Contact not found.'], 404);
        }

        $alreadyLinked = DB::table('crm_opportunity_contacts')->where('opportunity_id', $id)->where('contact_id', $contactId)->exists();

        if (! $alreadyLinked) {
            DB::table('crm_opportunity_contacts')->insert(['opportunity_id' => $id, 'contact_id' => $contactId, 'created_at' => now()]);
        }

        return response()->json(['status' => 1, 'message' => 'Contact added.']);
    }

    public function removeContact(Request $request, int $id, int $rowId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        DB::table('crm_opportunity_contacts')->where('id', $rowId)->where('opportunity_id', $id)->delete();

        return response()->json(['status' => 1, 'message' => 'Contact removed.']);
    }

    // ── Products junction (unpriced interest tag, NOT a line item) ──────

    public function products(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        // The price of each item (S16, read only): its unit price, currency and tax percentage, for a caller who may view the Sell side of that item's type; for anybody else the three
        // keys are not there at all (the same rule as the Product Portfolio's own answers). The tax rate is the organisation's own, read in the same statement.
        $withRates = Schema::hasTable('crm_tax_rates');
        $query = DB::table('crm_opportunity_products as op')
            ->join('crm_products as p', 'p.id', '=', 'op.product_id')
            ->where('op.opportunity_id', $id)
            ->whereNull('p.deleted_at')
            ->select('op.id as row_id', 'p.id as product_id', 'p.name', 'p.item_type', 'op.quantity', 'p.unit_price', 'p.currency');
        if ($withRates) {
            $query->leftJoin('crm_tax_rates as tr', fn ($join) => $join->on('tr.id', '=', 'p.tax_rate_id')->where('tr.sub_institute_id', '=', $identity['sub_institute_id']))
                ->addSelect('tr.percentage as tax_percent');
        }
        $rows = $query->get();
        $mayView = [];

        return response()->json([
            'status' => 1,
            'message' => 'Opportunity products.',
            'data' => $rows->map(function ($row) use ($identity, &$mayView): array {
                $out = [
                    'id' => (string) $row->row_id,
                    'productId' => (string) $row->product_id,
                    'name' => $row->name,
                    'itemType' => $row->item_type,
                    'quantity' => (float) $row->quantity,
                ];
                $type = (string) $row->item_type;
                if ($mayView[$type] ??= ProductAccess::canViewCatalogue($identity, $type)) {
                    $out['unitPrice'] = $row->unit_price !== null ? (float) $row->unit_price : null;
                    $out['currency'] = $row->currency;
                    $out['taxPercent'] = ($row->tax_percent ?? null) !== null ? (float) $row->tax_percent : null;
                }

                return $out;
            })->all(),
        ]);
    }

    public function addProduct(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'productId' => 'required|integer',
            'quantity' => 'nullable|numeric|min:0.01',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $productId = (int) $request->input('productId');
        $productExists = DB::table('crm_products')
            ->where('id', $productId)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->whereNull('deleted_at')
            ->exists();

        if (! $productExists) {
            return response()->json(['status' => 0, 'message' => 'Product not found.'], 404);
        }

        DB::table('crm_opportunity_products')->insert([
            'opportunity_id' => $id,
            'product_id' => $productId,
            'quantity' => $request->input('quantity', 1),
            'created_at' => now(),
        ]);

        return response()->json(['status' => 1, 'message' => 'Product added.']);
    }

    public function removeProduct(Request $request, int $id, int $rowId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        DB::table('crm_opportunity_products')->where('id', $rowId)->where('opportunity_id', $id)->delete();

        return response()->json(['status' => 1, 'message' => 'Product removed.']);
    }

    /** Exports the same rows index() would list (search applied). */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $query = DB::table('crm_opportunities')
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->whereNull('deleted_at');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('name', 'like', "%{$search}%");
        }
        CrmPlace::filter(GeoFilter::fromInput($request), 'opportunity', $query, 'crm_opportunities.state_id', 'crm_opportunities.city_id');

        return $this->exportCsv($query, self::EXPORT_COLUMNS, 'opportunities.csv');
    }

    /** CSV import - a bad/missing owner, Organization, or Campaign rejects the row (no fallback), same discipline as Contacts' own import. */
    public function import(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), ['rows' => 'required|array|min:1|max:500']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $created = 0;
        $results = [];

        foreach ($request->input('rows') as $index => $row) {
            $rowRequest = Request::create('/', 'POST', is_array($row) ? $row : []);

            CrmPlace::normalise($rowRequest, 'opportunity');

            $rowValidator = Validator::make($rowRequest->all(), CrmPlace::rules('opportunity') + [
                'name' => 'required|string|max:191',
                'assignedTo' => 'required|integer',
                'organizationId' => 'nullable|integer',
                'campaignId' => 'nullable|integer',
                'amount' => 'nullable|numeric',
            ]);

            if ($rowValidator->fails()) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => $rowValidator->errors()->first()];
                continue;
            }

            if (($reason = $this->unknownReferenceReason($rowRequest, $identity['sub_institute_id'], 'organizationId', 'crm_organizations')) !== null) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => "Organization {$reason}"];
                continue;
            }
            if (($reason = $this->unknownReferenceReason($rowRequest, $identity['sub_institute_id'], 'campaignId', 'crm_campaigns')) !== null) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => "Campaign {$reason}"];
                continue;
            }

            $data = $this->payload($rowRequest);
            $place = CrmPlace::forWrite('opportunity', $rowRequest->all(), $data);
            if ($place['problem'] !== null) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => $place['problem']['message']];
                continue;
            }
            $data = $place['attributes'] === []
                ? CrmPlace::copyPlace(CrmPlace::ofOrganization((int) $identity['sub_institute_id'], ($data['organization_id'] ?? null) !== null ? (int) $data['organization_id'] : null), 'opportunity', $data) + $data
                : $place['attributes'] + $data;
            $data['opportunity_no'] = 'OPP-' . Str::upper(Str::random(8));
            $data['sub_institute_id'] = $identity['sub_institute_id'];
            $data['created_by'] = $identity['user_id'];
            $data['created_at'] = now();
            $data['updated_at'] = now();

            // An imported row that arrives with a stage gets its first history row like any other new opportunity (slice 11: it got none before).
            $newId = DB::transaction(function () use ($data, $identity) {
                $newId = DB::table('crm_opportunities')->insertGetId($data);

                if (! empty($data['sales_stage'])) {
                    $this->writeStageHistory($newId, null, $data['sales_stage'], $data['amount'] ?? null, $data['probability'] ?? null, $data['closing_date'] ?? null, $identity['user_id']);
                }

                return $newId;
            });
            // A deal imported as already won is a customer: its Organization comes from the opportunity (or is the one the row named).
            OpportunityWon::afterChange($identity['sub_institute_id'], (int) $newId, null, $data['sales_stage'] ?? null, $identity['user_id']);
            $created++;
            $results[] = ['row' => $index + 1, 'ok' => true];
        }

        return response()->json([
            'status' => 1,
            'message' => $created === count($results) ? "{$created} opportunity(s) imported." : "{$created} of " . count($results) . ' row(s) imported.',
            'data' => ['created' => $created, 'results' => $results],
        ]);
    }

    private function rejectUnknownReference(Request $request, int $tenantId, string $field, string $table, string $label): ?JsonResponse
    {
        $reason = $this->unknownReferenceReason($request, $tenantId, $field, $table);

        return $reason === null ? null : response()->json(['status' => 0, 'message' => "{$label} {$reason}"], 422);
    }

    private function unknownReferenceReason(Request $request, int $tenantId, string $field, string $table): ?string
    {
        if (! $request->filled($field)) {
            return null;
        }

        $exists = DB::table($table)
            ->where('id', (int) $request->input($field))
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->exists();

        return $exists ? null : 'not found.';
    }

    /** @param array<string, mixed> $newData */
    private function maybeWriteStageHistory(object $existing, array $newData, int $userId): void
    {
        OpportunityStageHistory::recordIfChanged($existing, $newData, $userId);
    }

    private function writeStageHistory(int $opportunityId, ?string $fromStage, ?string $toStage, $amount, $probability, $closingDate, int $userId): void
    {
        OpportunityStageHistory::record($opportunityId, $fromStage, $toStage, $amount, $probability, $closingDate, $userId);
    }

    private function baseQuery(int $tenantId)
    {
        return DB::table('crm_opportunities as op')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'op.organization_id')
            ->leftJoin('crm_campaigns as c', 'c.id', '=', 'op.campaign_id')
            ->where('op.sub_institute_id', $tenantId)
            ->whereNull('op.deleted_at')
            ->select('op.*', 'o.name as organization_name', 'c.name as campaign_name');
    }

    private function ownRow(int $tenantId, int $id): ?object
    {
        return DB::table('crm_opportunities')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function ownRowJoined(int $tenantId, int $id): ?object
    {
        return $this->baseQuery($tenantId)->where('op.id', $id)->first();
    }

    /**
     * Projects in the Task Management module linked to this Opportunity, via
     * task_management_projects.crm_opportunity_id. Mirrors
     * CrmOrganizationController::projects() exactly; not shared via a trait,
     * same reasoning there - 2 call sites total.
     */
    public function projects(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $rows = DB::table('task_management_projects')
            ->where('crm_opportunity_id', $id)
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->orderByDesc('updated_at')
            ->get(['id', 'code', 'name', 'status', 'priority']);

        return response()->json([
            'status' => 1,
            'message' => 'Linked projects.',
            'data' => $rows->map(fn ($row) => [
                'id' => (string) $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'status' => $row->status,
                'priority' => $row->priority,
            ])->all(),
        ]);
    }

    /**
     * GET opportunities/{id}/projects/options?search= - the projects somebody may connect to this Opportunity (the picker of the Products & Projects tab).
     *
     * Mirrors CrmOrganizationController::projectOptions. Up to 50 projects of the caller's own organisation that are not archived, filtered by `search` (a piece of the name or the code) when one
     * is given. Each carries `linked_to` (null when no opportunity holds it, else {id, name} of the one that does: the one being viewed counts, so a project already on this deal says so) and
     * `other_organization` (null, or {id, name} of the Organization the project belongs to when that is not this deal's own, which is what keeps it from being linked here). Projects that can be
     * linked first, then by name. ONE query: both names come from joins, not a lookup per row. A holder or an Organization that is gone (in the recycle bin, or not of this organisation) holds
     * nothing: the project is offered as free, the same rule linkProject applies.
     */
    public function projectOptions(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];
        $deal = $this->ownRow($tenant, $id);

        if (! $deal) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $dealOrganization = $deal->organization_id === null ? null : (int) $deal->organization_id;

        $query = DB::table('task_management_projects as p')
            ->leftJoin('crm_opportunities as holder', fn ($join) => $join->on('holder.id', '=', 'p.crm_opportunity_id')->where('holder.sub_institute_id', $tenant)->whereNull('holder.deleted_at'))
            ->leftJoin('crm_organizations as org', fn ($join) => $join->on('org.id', '=', 'p.crm_organization_id')->where('org.sub_institute_id', $tenant)->whereNull('org.deleted_at'))
            ->where('p.sub_institute_id', $tenant)
            ->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNull('p.status')->orWhere('p.status', '!=', 'ARCHIVED'));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', 'like', "%{$search}%"));
        }

        // A project belongs elsewhere when its Organization exists and is not the deal's own (a deal with no Organization shares none).
        $elsewhere = $dealOrganization === null ? 'org.id IS NOT NULL' : 'org.id IS NOT NULL AND org.id <> ?';
        $rows = $query->orderByRaw("CASE WHEN holder.id IS NULL AND NOT ({$elsewhere}) THEN 0 ELSE 1 END", $dealOrganization === null ? [] : [$dealOrganization])
            ->orderBy('p.name')->orderBy('p.id')->limit(50)
            ->get(['p.id', 'p.code', 'p.name', 'p.status', 'p.priority', 'holder.id as holder_id', 'holder.name as holder_name', 'org.id as org_id', 'org.name as org_name']);

        return response()->json([
            'status' => 1,
            'message' => 'Projects that can be linked.',
            'data' => $rows->map(fn ($row) => [
                'id' => (string) $row->id,
                'code' => $row->code,
                'name' => $row->name,
                'status' => $row->status,
                'priority' => $row->priority,
                'linked_to' => $row->holder_id === null ? null : ['id' => (string) $row->holder_id, 'name' => $row->holder_name],
                'other_organization' => $row->org_id === null || (int) $row->org_id === $dealOrganization ? null : ['id' => (string) $row->org_id, 'name' => $row->org_name],
            ])->all(),
        ]);
    }

    /**
     * POST opportunities/{id}/projects {project_id} - connect a Task Management project to this Opportunity (the other side of the Products & Projects tab).
     *
     * Mirrors CrmOrganizationController::linkProject. Writes ONE thing: task_management_projects.crm_opportunity_id (and who/when it was touched, as the project's own update does); never the
     * project's Organization, its tasks or its other columns. The project must be of the caller's own organisation (404 otherwise, the same answer as for a missing one) and must not be archived (422).
     *   - free project: linked.
     *   - already linked to THIS Opportunity: answers the same success and changes nothing (`replayed: true`, so the audit floor writes no event for a click that did nothing).
     *   - linked to ANOTHER Opportunity: 422 naming it, nothing written. A project is one deal's; moving it is an unlink there first. A holder that no longer exists (deleted, in the recycle
     *     bin) holds nothing, so such a project is linked here rather than left stuck behind a record nobody can open.
     *   - belonging to an Organization that is not this deal's (or to one while the deal has none): 422 naming it. A project with no Organization, or with the deal's own, can be linked.
     *   - a product's DELIVERY project (see isDeliveryProject) that is not already on this deal: 422. It could not be taken off again from here, so it is not put on from here.
     * The write is guarded in the UPDATE itself (the holder and the Organization as they were read), so two people linking the same project to two deals at once cannot both win.
     */
    public function linkProject(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];
        $deal = $this->ownRow($tenant, $id);

        if (! $deal) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $validator = Validator::make($request->all(), ['project_id' => 'required|integer|min:1'], ['project_id.*' => 'Choose a project to link.']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $project = $this->tenantProject($tenant, (int) $request->input('project_id'));

        if (! $project) {
            return response()->json(['status' => 0, 'message' => 'Project not found.'], 404);
        }

        if ($project->archived_at !== null || strtoupper((string) $project->status) === 'ARCHIVED') {
            return response()->json(['status' => 0, 'message' => 'An archived project cannot be linked.'], 422);
        }

        $this->handToAuditFloor($request, $project);
        $held = $project->crm_opportunity_id === null ? null : (int) $project->crm_opportunity_id;

        if ($held === $id) {
            return response()->json(['status' => 1, 'message' => 'Project linked.', 'data' => $this->projectLinkRow($project), 'replayed' => true]);
        }

        if ($held !== null && ($holder = $this->ownRow($tenant, $held)) !== null) {
            return $this->alreadyLinkedAnswer($holder->name);
        }

        $dealOrganization = $deal->organization_id === null ? null : (int) $deal->organization_id;
        $belongsTo = $project->crm_organization_id === null ? null : $this->organizationRow($tenant, (int) $project->crm_organization_id);

        if ($belongsTo !== null && (int) $belongsTo->id !== $dealOrganization) {
            $name = trim((string) $belongsTo->name);

            return response()->json(['status' => 0, 'message' => 'This project belongs to ' . ($name !== '' ? $name : 'another organization') . ', not to the organization of this opportunity.'], 422);
        }

        if ($this->isDeliveryProject($tenant, (int) $project->id)) {
            return response()->json(['status' => 0, 'message' => 'This project delivers a product the customer bought. It stays with that product and cannot be linked to a deal.'], 422);
        }

        // Free (or held by a record that is gone): take it, but only if it is still in the state that was just read.
        $changed = DB::table('task_management_projects')->where('id', $project->id)->where('sub_institute_id', $tenant)
            ->where(fn ($q) => $held === null ? $q->whereNull('crm_opportunity_id') : $q->where('crm_opportunity_id', $held))
            ->where(fn ($q) => $project->crm_organization_id === null ? $q->whereNull('crm_organization_id') : $q->where('crm_organization_id', $project->crm_organization_id))
            ->update(['crm_opportunity_id' => $id, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);

        if ($changed === 0) {
            // Somebody changed it between the read and the write: say what is true now.
            $now = $this->tenantProject($tenant, (int) $project->id);
            $nowHeld = $now?->crm_opportunity_id === null ? null : (int) $now->crm_opportunity_id;

            if ($nowHeld === $id) {
                return response()->json(['status' => 1, 'message' => 'Project linked.', 'data' => $this->projectLinkRow($now), 'replayed' => true]);
            }

            $holder = $nowHeld === null ? null : $this->ownRow($tenant, $nowHeld);

            return $holder !== null
                ? $this->alreadyLinkedAnswer($holder->name)
                : response()->json(['status' => 0, 'message' => 'The project changed while you were linking it. Try again.'], 409);
        }

        return response()->json(['status' => 1, 'message' => 'Project linked.', 'data' => $this->projectLinkRow($project)]);
    }

    /**
     * DELETE opportunities/{id}/projects/{projectId} - take a project off this Opportunity (sets crm_opportunity_id back to NULL, nothing else: the project's Organization stays).
     *
     * Only a project that is linked to THIS Opportunity (and is of the caller's own organisation) can be unlinked: any other project, a missing one, another organisation's one, and a second call
     * after the first all answer the same 404. An archived project can be unlinked (it must be possible to clean up). The one refusal, 422: a product's DELIVERY project (the project a live
     * crm_customer_products.project_id points at) stays on its deal; nothing is written, and once the product is removed the project can be unlinked like any other.
     */
    public function unlinkProject(Request $request, int $id, int $projectId): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];

        if (! $this->ownRow($tenant, $id)) {
            return response()->json(['status' => 0, 'message' => 'Opportunity not found.'], 404);
        }

        $notLinked = response()->json(['status' => 0, 'message' => 'That project is not linked to this opportunity.'], 404);
        $project = $this->tenantProject($tenant, $projectId);

        if (! $project || $project->crm_opportunity_id === null || (int) $project->crm_opportunity_id !== $id) {
            return $notLinked;
        }

        if ($this->isDeliveryProject($tenant, (int) $project->id)) {
            return response()->json(['status' => 0, 'message' => 'This project delivers a product the customer bought, so it stays linked. Remove the product to unlink it.'], 422);
        }

        $this->handToAuditFloor($request, $project);
        $changed = DB::table('task_management_projects')->where('id', $project->id)->where('sub_institute_id', $tenant)->where('crm_opportunity_id', $id)
            ->update(['crm_opportunity_id' => null, 'updated_by' => $identity['user_id'], 'updated_at' => now()]);

        return $changed === 0 ? $notLinked : response()->json(['status' => 1, 'message' => 'Project unlinked.', 'data' => ['id' => (string) $project->id]]);
    }

    /**
     * Is this project the delivery project of a customer product (a live crm_customer_products.project_id)? The same test ProductProjects::link and CrmOrganizationController apply. A host with
     * no such table has no delivery projects, so the guard stays out of the way there.
     */
    private function isDeliveryProject(int $tenantId, int $projectId): bool
    {
        return Schema::hasTable('crm_customer_products')
            && DB::table('crm_customer_products')->where('sub_institute_id', $tenantId)->where('project_id', $projectId)->whereNull('deleted_at')->exists();
    }

    /** A project of THIS organisation (never another's) by id, with what the link rules read. */
    private function tenantProject(int $tenantId, int $projectId): ?object
    {
        return DB::table('task_management_projects')->where('id', $projectId)->where('sub_institute_id', $tenantId)
            ->first(['id', 'code', 'name', 'status', 'priority', 'crm_organization_id', 'crm_opportunity_id', 'archived_at']);
    }

    /** An Organization of THIS organisation that is still there (not in the recycle bin), by id. */
    private function organizationRow(int $tenantId, int $organizationId): ?object
    {
        return DB::table('crm_organizations')->where('id', $organizationId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'name']);
    }

    /** @return array{id: string, code: mixed, name: mixed, status: mixed, priority: mixed} the same row shape as the Projects list */
    private function projectLinkRow(object $project): array
    {
        return ['id' => (string) $project->id, 'code' => $project->code, 'name' => $project->name, 'status' => $project->status, 'priority' => $project->priority];
    }

    private function alreadyLinkedAnswer(?string $opportunityName): JsonResponse
    {
        $name = trim((string) $opportunityName);

        return response()->json(['status' => 0, 'message' => 'This project is already linked to ' . ($name !== '' ? $name : 'another opportunity') . '. Unlink it there first.'], 422);
    }

    /** The project's name, for the sentence of the audit event ("connected the project Roll-out plan (PRJ-00007) to the opportunity Acme renewal"). The floor writes the event after the answer is sent. */
    private function handToAuditFloor(Request $request, object $project): void
    {
        $request->attributes->set('audit.floor.with', ['project' => trim($project->name . ' (' . $project->code . ')')]);
    }

    protected function commentsTable(): string
    {
        return 'crm_opportunity_comments';
    }

    protected function commentsForeignKey(): string
    {
        return 'opportunity_id';
    }

    protected function documentsLinkedType(): string
    {
        return 'OPPORTUNITY';
    }

    protected function emailsLinkedType(): string
    {
        return 'OPPORTUNITY';
    }

    protected function auditEntityType(): string
    {
        return 'crm_opportunities';
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, bool $forUpdate = false, bool $withLinks = false): array
    {
        $map = [
            'name' => 'name', 'organizationId' => 'organization_id', 'campaignId' => 'campaign_id',
            'amount' => 'amount', 'currency' => 'currency', 'closingDate' => 'closing_date',
            'salesStage' => 'sales_stage', 'probability' => 'probability', 'leadSource' => 'lead_source',
            'potentialType' => 'potential_type', 'nextStep' => 'next_step', 'forecastCategory' => 'forecast_category',
            'description' => 'description', 'closeReason' => 'close_reason', 'assignedTo' => 'assigned_to',
        ];

        $data = [];

        foreach ($map as $requestKey => $column) {
            if ($forUpdate && ! $request->has($requestKey)) {
                continue;
            }

            $data[$column] = $request->input($requestKey);
        }

        foreach (['organization_id', 'campaign_id'] as $nullableIdColumn) {
            if (array_key_exists($nullableIdColumn, $data) && $data[$nullableIdColumn] === '') {
                $data[$nullableIdColumn] = null;
            }
        }

        // Slice 11: only on a host that has the two columns; an empty value clears them.
        if ($withLinks) {
            foreach (['productMasterId' => 'product_master_id', 'lossReasonCode' => 'loss_reason_code'] as $requestKey => $column) {
                if ($forUpdate && ! $request->has($requestKey)) {
                    continue;
                }
                $value = $request->input($requestKey);
                $data[$column] = ($value === null || trim((string) $value) === '') ? null : ($column === 'product_master_id' ? (int) $value : (string) $value);
            }
        }

        return $data;
    }

    /**
     * @param  LossReasons|null  $reasons  the organisation's loss reasons, handed in by a page that draws many rows so they are asked once
     * @return array<string, mixed>
     */
    private function resource(object $row, ?LossReasons $reasons = null): array
    {
        $amount = $row->amount !== null ? (float) $row->amount : null;
        $probability = $row->probability !== null ? (float) $row->probability : null;

        return [
            'id' => (string) $row->id,
            'opportunityNo' => $row->opportunity_no,
            'name' => $row->name,
            'organizationId' => $row->organization_id ? (string) $row->organization_id : null,
            'organizationName' => $row->organization_name ?? null,
            'campaignId' => $row->campaign_id ? (string) $row->campaign_id : null,
            'campaignName' => $row->campaign_name ?? null,
            'amount' => $amount,
            'currency' => $row->currency,
            'closingDate' => $row->closing_date,
            'salesStage' => $row->sales_stage,
            'probability' => $probability,
            // Computed, never stored - amount x probability / 100, same as legacy's "Weighted Revenue" UI label.
            'weightedRevenue' => ($amount !== null && $probability !== null) ? round($amount * $probability / 100, 2) : null,
            'leadSource' => $row->lead_source,
            'potentialType' => $row->potential_type,
            'nextStep' => $row->next_step,
            'forecastCategory' => $row->forecast_category,
            'description' => $row->description,
            'closeReason' => $row->close_reason,
            'convertedFromGtmDealId' => $row->converted_from_gtm_deal_id ? (string) $row->converted_from_gtm_deal_id : null,
            'assignedTo' => $row->assigned_to ? (string) $row->assigned_to : null,
            'createdBy' => $row->created_by ? (string) $row->created_by : null,
            'createdAt' => $row->created_at,
            'updatedAt' => $row->updated_at,
            // Slice 11 (the contract, snake_case as written there; null where there is nothing, or where it is not this organisation's to show).
            'product' => $this->names((int) $row->sub_institute_id)->product(isset($row->product_master_id) ? (int) $row->product_master_id : null),
            'loss_reason' => OpportunityRules::lossReason($row->loss_reason_code ?? null, (int) $row->sub_institute_id, $reasons),
            // Region > State > City (GEO-CONTRACT 2.3): the opportunity's own place; null where none is recorded (or this host has no place columns yet).
            ...CrmPlace::ids('opportunity', $row),
            // The signal the deal carries (Convert Lead and a signal's own conversion stamp it); null where there is none, or where this host has no such column yet.
            'sourceSignalId' => isset($row->source_company_opportunity_id) && $row->source_company_opportunity_id ? (string) $row->source_company_opportunity_id : null,
        ];
    }

    /**
     * Where a deal came from, for the deal's OWN page only (the list does not pay for it): the lead it was converted from, found by `crm_leads.converted_opportunity_id` (no new column, no
     * new index), and the signal behind it, by id and title. The signal the deal itself carries wins; a deal converted before Convert Lead carried the signal has the one its lead came
     * from. Each piece is null when it does not exist; a host that cannot answer (a table or a column it lacks) answers none of them and the page still draws.
     *
     * @return array{sourceSignalId: ?string, sourceSignalTitle: ?string, sourceLead: ?array{id: string, leadNo: ?string}}
     */
    private function sourceLinks(object $row, int $tenantId): array
    {
        $signalId = isset($row->source_company_opportunity_id) && $row->source_company_opportunity_id ? (int) $row->source_company_opportunity_id : null;
        $lead = null;
        $title = null;

        try {
            $lead = DB::table('crm_leads')->where('sub_institute_id', $tenantId)->where('converted_opportunity_id', $row->id)->whereNull('deleted_at')->orderBy('id')->first(['id', 'lead_no', 'source_company_opportunity_id']);
            $signalId ??= $lead && $lead->source_company_opportunity_id ? (int) $lead->source_company_opportunity_id : null;
            if ($signalId !== null) {
                $found = DB::table('g2g_company_opportunities')->where('sub_institute_id', $tenantId)->where('id', $signalId)->value('title');
                $title = $found !== null ? (string) $found : null;
                $signalId = $found !== null ? $signalId : null;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('crm.opportunity.source_links_failed', ['error' => class_basename($e)]);
        }

        return [
            'sourceSignalId' => $signalId !== null ? (string) $signalId : null,
            'sourceSignalTitle' => $title,
            'sourceLead' => $lead ? ['id' => (string) $lead->id, 'leadNo' => $lead->lead_no !== null ? (string) $lead->lead_no : null] : null,
        ];
    }
}
