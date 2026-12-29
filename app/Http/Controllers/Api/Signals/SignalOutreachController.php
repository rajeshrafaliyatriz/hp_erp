<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Outreach\OutreachDirectory;
use App\Domain\Signals\Outreach\OutreachLeadConverter;
use App\Domain\Signals\Outreach\OutreachWriter;
use App\Domain\Signals\Outreach\SignalContactBridge;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Jobs\EnrichSignalContactsJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Outreach tab of Market Signals (27 Nov 2026): the companies that signals found (or a person added by hand), the people at them, and writing to those people.
 *
 * Tenant and user come from the token only; another organisation's record is answered exactly like a missing one (404). The reads are in OutreachDirectory, the writes in
 * OutreachWriter, and the road into the send engine in SignalContactBridge. Nothing here sends anything: "write a message" saves DRAFTS, and submitting, approving and sending stay
 * on the GTM Outreach endpoints behind their own gates. Contacts found on the public web are never verified, and the responses say so (`verification_status`).
 */
class SignalOutreachController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(
        private readonly OutreachDirectory $directory,
        private readonly OutreachWriter $writer,
        private readonly SignalContactBridge $bridge,
        private readonly OutreachLeadConverter $leads,
    ) {
    }

    // ── reads ────────────────────────────────────────────────────────────────────

    public function companies(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $r = $this->directory->companies($identity['sub_institute_id'], (int) $identity['user_id'], $this->filters($request));

        return response()->json(['status' => 1] + $r);
    }

    public function company(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $row = $this->directory->company($identity['sub_institute_id'], $id);

        return $row ? response()->json(['status' => 1, 'data' => $row]) : $this->notFound('Company not found.');
    }

    public function people(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $r = $this->directory->people($identity['sub_institute_id'], (int) $identity['user_id'], $this->filters($request));

        return response()->json(['status' => 1] + $r);
    }

    /** One person, by id (a shared link to a person opens even when they are not on the page of the list a viewer has). */
    public function person(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $row = $this->directory->person($identity['sub_institute_id'], $id);

        return $row ? response()->json(['status' => 1, 'data' => $row]) : $this->notFound('Person not found.');
    }

    public function personMessages(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        if (! $this->directory->person($identity['sub_institute_id'], $id)) {
            return $this->notFound('Person not found.');
        }

        return response()->json(['status' => 1, 'data' => $this->directory->messages($identity['sub_institute_id'], $id)]);
    }

    // ── companies: add, change, remove ───────────────────────────────────────────

    public function storeCompany(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), $this->companyRules(true));
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $made = $this->writer->addCompany($identity['sub_institute_id'], (int) $identity['user_id'], $v->validated());
        if (! $made['ok']) {
            return $this->refusal($made);
        }

        return response()->json(['status' => 1, 'data' => $this->directory->company($identity['sub_institute_id'], $made['id'])], 201);
    }

    public function updateCompany(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), $this->companyRules(false));
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $done = $this->writer->updateCompany($identity['sub_institute_id'], $id, $v->validated());

        return $done['ok'] ? response()->json(['status' => 1, 'data' => $this->directory->company($identity['sub_institute_id'], $id)]) : $this->refusal($done);
    }

    public function destroyCompany(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $done = $this->writer->deleteCompany($identity['sub_institute_id'], $id);

        return $done['ok'] ? response()->json(['status' => 1]) : $this->refusal($done);
    }

    // ── people: add, change, remove, consent ─────────────────────────────────────

    public function storePerson(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), ['company_id' => 'required|integer|min:1'] + $this->personRules());
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $made = $this->writer->addPerson($identity['sub_institute_id'], (int) $identity['user_id'], $v->validated());
        if (! $made['ok']) {
            return $this->refusal($made);
        }

        return response()->json(['status' => 1, 'data' => $this->directory->person($identity['sub_institute_id'], $made['id'])], 201);
    }

    public function updatePerson(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), $this->personRules());
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $done = $this->writer->updatePerson($identity['sub_institute_id'], $id, $v->validated());

        return $done['ok'] ? response()->json(['status' => 1, 'data' => $this->directory->person($identity['sub_institute_id'], $id)]) : $this->refusal($done);
    }

    public function destroyPerson(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $done = $this->writer->deletePerson($identity['sub_institute_id'], $id);

        return $done['ok'] ? response()->json(['status' => 1]) : $this->refusal($done);
    }

    public function consent(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), ['consent_status' => 'sometimes|string|max:20', 'email_opt_out' => 'sometimes|boolean', 'do_not_call' => 'sometimes|boolean', 'reason' => 'sometimes|nullable|string|max:191']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $t = $identity['sub_institute_id'];
        $done = $this->writer->setConsent($t, $id, $v->validated());
        if (! $done['ok']) {
            return $this->refusal($done);
        }
        // What the person said reaches the send engine too, so the Outreach screen and the mailer refuse them as well.
        $this->bridge->syncConsent($t, $id);

        return response()->json(['status' => 1, 'data' => $this->directory->person($t, $id)]);
    }

    public function assign(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), [
            'company_ids' => 'sometimes|array|max:200', 'company_ids.*' => 'integer', 'person_ids' => 'sometimes|array|max:200', 'person_ids.*' => 'integer', 'assigned_to' => 'present|nullable|integer',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $done = $this->writer->assign($identity['sub_institute_id'], $v->validated()['company_ids'] ?? [], $v->validated()['person_ids'] ?? [], $v->validated()['assigned_to']);

        return $done['ok'] ? response()->json(['status' => 1, 'data' => ['companies' => $done['companies'], 'people' => $done['people']]]) : $this->refusal($done);
    }

    // ── actions ──────────────────────────────────────────────────────────────────

    /** Looks for public contacts for the company's latest signal now (queued). Information only: nothing about the signal or the company changes. */
    public function findContacts(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $t = $identity['sub_institute_id'];
        if (! $this->directory->company($t, $id)) {
            return $this->notFound('Company not found.');
        }
        $search = EnrichSignalContactsJob::isAvailable($t);
        $reads = EnrichSignalContactsJob::canReadWebsites();
        if (! $search && ! $reads) {
            return response()->json(['status' => 0, 'code' => 'not_set_up', 'message' => 'Contact search is not set up: the selected web search provider is not configured.'], 422);
        }
        $people = fn (): int => DB::table('g2g_signal_contacts')->where('sub_institute_id', $t)->where('company_id', $id)->whereNull('deleted_at')->count();
        $before = $people();
        // The company's own website first, here and now: free, and the answer is on screen when this returns.
        if ($reads) {
            set_time_limit(120);
            EnrichSignalContactsJob::readWebsiteNow($t, $id);
        }
        $added = $people() - $before;
        // Then the web, in the background, when there is a signal to search from or the website gave nothing.
        $signal = CompanyOpportunity::where('sub_institute_id', $t)->where('company_id', $id)->orderByDesc('id')->first(['id']);
        $queued = false;
        if ($search && $signal) {
            $queued = EnrichSignalContactsJob::dispatchFor($t, (int) $signal->id, true);
        } elseif ($search && $added === 0) {
            $queued = EnrichSignalContactsJob::dispatchForCompany($t, $id, true);
        }
        $message = $added > 0 ? "{$added} " . ($added === 1 ? 'contact' : 'contacts') . " added from the company's website."
            : ($queued ? 'Searching public sources for contacts. They appear here as they are found.' : 'No new contact was found on the website of this company.');

        return response()->json(['status' => 1, 'message' => $message]);
    }

    /**
     * Contact search for many companies at once (queued). With `web_search` the ticked companies (at most 20) are searched on the web, which spends search credits. Without it
     * only each company's own website is read, at no cost: the ticked ones, or - with none named - every company that has a website and nobody listed yet.
     */
    public function findContactsBulk(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $t = $identity['sub_institute_id'];
        $web = $request->boolean('web_search');
        $v = Validator::make($request->all(), [
            'company_ids' => ($web ? 'required|array|min:1|max:20' : 'sometimes|array|max:500'), 'company_ids.*' => 'integer|min:1', 'web_search' => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        if ($web ? ! EnrichSignalContactsJob::isAvailable($t) : ! EnrichSignalContactsJob::canReadWebsites()) {
            return response()->json(['status' => 0, 'code' => 'not_set_up', 'message' => $web
                ? 'Contact search is not set up: the selected web search provider is not configured.' : 'Reading company websites is switched off on this server.'], 422);
        }
        $ids = array_map('intval', (array) $request->input('company_ids', []));
        $query = DB::table('g2g_companies as c')->where('c.sub_institute_id', $t)->whereNull('c.deleted_at');
        if ($ids !== []) {
            $query->whereIn('c.id', $ids);
        } else {
            $query->whereNotNull('c.website')->where('c.website', '<>', '')->whereNotExists(fn ($q) => $q->from('g2g_signal_contacts as p')
                ->whereColumn('p.company_id', 'c.id')->where('p.sub_institute_id', $t)->whereNull('p.deleted_at'));
        }
        $queued = 0;
        foreach ($query->orderBy('c.id')->limit(5000)->pluck('c.id') as $id) {
            $queued += EnrichSignalContactsJob::dispatchForCompany($t, (int) $id, $web) ? 1 : 0;
        }

        return response()->json(['status' => 1, 'data' => ['queued' => $queued], 'message' => $queued === 0 ? 'There is no company to search.'
            : "Looking for contacts at {$queued} " . ($queued === 1 ? 'company' : 'companies') . '. Results appear in this list as they are found.']);
    }

    public function convertToLead(Request $request, int $id): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), ['person_id' => 'sometimes|nullable|integer|min:1']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $r = $this->leads->convert($identity['sub_institute_id'], (int) $identity['user_id'], $id, $v->validated()['person_id'] ?? null);
        if (! $r['ok']) {
            return $this->refusal($r);
        }

        return response()->json(['status' => 1, 'data' => ['lead_id' => $r['lead_id'], 'created' => $r['created']]], $r['created'] ? 201 : 200);
    }

    /**
     * One DRAFT per person, each refused person named with the reason. Always answers 200/201 with the per-person results (a screen needs them even when every person was refused).
     * Nothing is submitted, approved or sent.
     */
    public function messageDrafts(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $v = Validator::make($request->all(), ['person_ids' => 'required|array|min:1|max:50', 'person_ids.*' => 'integer|min:1', 'subject' => 'required|string|max:255', 'body' => 'required|string|min:20|max:20000']);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $d = $v->validated();
        $results = $this->bridge->write($identity['sub_institute_id'], (int) $identity['user_id'], $d['person_ids'], $d['subject'], $d['body']);
        $drafted = count(array_filter($results, fn ($r) => $r['ok']));

        return response()->json(['status' => 1, 'data' => ['results' => $results, 'drafted' => $drafted, 'refused' => count($results) - $drafted]], $drafted > 0 ? 201 : 200);
    }

    // ── import a customer list ───────────────────────────────────────────────────

    /**
     * Bulk add companies and the people at them from a customer-list file the browser has already read into rows. `dry_run` (default true) shows what WOULD happen and stores
     * nothing; `dry_run=false` saves. Same rules as adding by hand, row by row (see OutreachImporter). Nothing is sent.
     */
    public function import(Request $request): JsonResponse
    {
        [$identity, $stop] = $this->start($request);
        if ($stop) {
            return $stop;
        }
        $max = \App\Domain\Signals\Outreach\OutreachImporter::MAX_ROWS;
        $v = Validator::make($request->all(), [
            'rows' => "required|array|min:1|max:{$max}", 'rows.*' => 'array', 'dry_run' => 'sometimes|boolean', 'scope' => 'sometimes|nullable|array',
        ]);
        if ($v->fails()) {
            return $this->invalid($v);
        }
        $keys = ['company', 'website', 'industry', 'state', 'city', 'address', 'company_phone', 'company_email', 'name', 'designation', 'department', 'email', 'phone', 'linkedin'];
        $rows = array_map(fn ($row) => array_map(fn ($value) => is_scalar($value) ? mb_substr((string) $value, 0, 500) : null, array_intersect_key((array) $row, array_flip($keys))), (array) $request->input('rows'));
        $dry = $request->has('dry_run') ? $request->boolean('dry_run') : true;
        // What the Outreach screen had chosen: the place (names) and the product / sub-product / ICP (filter values). Text only, cut short.
        $scope = array_map(fn ($value) => is_scalar($value) ? mb_substr(trim((string) $value), 0, 100) : null, array_intersect_key((array) $request->input('scope', []), array_flip(['product', 'sub_product', 'icp', 'country', 'state', 'city'])));
        $result = app(\App\Domain\Signals\Outreach\OutreachImporter::class)->run($identity['sub_institute_id'], (int) $identity['user_id'], $rows, ! $dry, $scope);
        if (isset($result['error'])) {
            return response()->json(['status' => 0, 'message' => $result['error'], 'problems' => $result['problems']], 422);
        }

        return response()->json(['status' => 1, 'dry_run' => $dry, 'data' => $result]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────

    /** @return array{0: ?array<string, mixed>, 1: ?JsonResponse} the signed-in identity, or the answer to give instead */
    private function start(Request $request): array
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return [null, $identity];
        }
        if (! OutreachDirectory::ready()) {
            return [null, response()->json(['status' => 0, 'code' => 'not_set_up', 'message' => 'The Outreach tab is not set up on this server yet (its database change has not been applied).'], 503)];
        }

        return [$identity, null];
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return [
            'search' => (string) $request->query('search', ''),
            'reach' => (string) $request->query('reach', 'all'),
            'source' => (string) $request->query('source', 'all'),
            'mine' => $request->boolean('mine'),
            'company_id' => $request->query('company_id'),
            // The four filters of the tab (Product, Sub-product, ICP, Region). The directory cleans them (OutreachFacets::selection): text only, `none` = Not recorded.
            'product' => $request->query('product'),
            'sub_product' => $request->query('sub_product'),
            'icp' => $request->query('icp'),
            'region' => $request->query('region'),
            // The Region > State > City filter (GEO-CONTRACT 2.2): `zone`, `state`, `city` (comma lists, `none` = Not recorded) and `geo_facets=1` for the options. The old `region` above is unchanged.
            'zone' => $request->query('zone'), 'state' => $request->query('state'), 'city' => $request->query('city'), 'geo_facets' => $request->boolean('geo_facets'),
            // The hierarchical place filter (Country > State / Province > City; each optional, a level needs the one above it). Cleaned by OutreachFacets::selection.
            'region_country' => $request->query('region_country'),
            'region_state' => $request->query('region_state'),
            'region_city' => $request->query('region_city'),
            'sort' => (string) $request->query('sort', 'name'),
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            'page' => (int) $request->query('page', 1),
            'per_page' => (int) $request->query('per_page', 20),
        ];
    }

    /** @return array<string, string> */
    private function companyRules(bool $creating): array
    {
        $rules = [
            'website' => 'sometimes|nullable|string|max:490', 'industry' => 'sometimes|nullable|string|max:191', 'location' => 'sometimes|nullable|string|max:191', 'type' => 'sometimes|nullable|string|max:30',
            'state' => 'sometimes|nullable|string|max:100', 'phone' => 'sometimes|nullable|string|max:40', 'email' => 'sometimes|nullable|string|max:191',
            'description' => 'sometimes|nullable|string|max:2000', 'assigned_to' => 'sometimes|nullable|integer',
            // The place picked from the State > City lists (our ids, GEO-CONTRACT 2.3); the writer checks them. null = no place picked.
            'state_id' => 'sometimes|nullable|integer|min:1', 'city_id' => 'sometimes|nullable|integer|min:1',
        ];

        return ($creating ? ['name' => 'required|string|max:191'] : ['name' => 'sometimes|string|max:191']) + $rules;
    }

    /** @return array<string, string> */
    private function personRules(): array
    {
        $text = fn (int $max) => "sometimes|nullable|string|max:{$max}";

        return [
            'full_name' => $text(191), 'designation' => $text(191), 'department' => $text(100), 'contact_role' => $text(40), 'email' => $text(191), 'secondary_email' => $text(191),
            'phone' => $text(40), 'mobile' => $text(40), 'linkedin_url' => $text(490), 'description' => $text(2000), 'is_primary' => 'sometimes|boolean', 'assigned_to' => 'sometimes|nullable|integer',
            'state_id' => 'sometimes|nullable|integer|min:1', 'city_id' => 'sometimes|nullable|integer|min:1',
        ];
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], 404);
    }

    /** @param array<string, mixed> $r a refusal from the writer or the converter */
    private function refusal(array $r): JsonResponse
    {
        return response()->json(['status' => 0] + array_diff_key($r, ['ok' => 1, 'http' => 1]), $r['http'] ?? 422);
    }

    private function invalid($validator): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
    }
}
