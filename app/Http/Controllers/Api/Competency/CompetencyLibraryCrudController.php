<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Support\ColumnExists;
use App\Support\Competency\ApprovalGate;
use App\Support\Competency\CompetencyArchive;
use App\Support\Competency\CompetencyDetails;
use App\Support\Competency\ProficiencyDescriptions;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * THE COMPETENCY LIBRARY — REAL COMPETENCIES, BEHIND THE EXISTING RICH SCREEN.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHY THIS EXISTS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * `cm-competency-library.tsx` is 1,799 lines of good screen: list, filters,
 * sorting, detail drawer, import, taxonomy editing. It has always been fed by
 * SkillLibraryCrudController on `s_users_skills` - a SKILL table wearing
 * competency labels. That is G-RBAC-02b, and its own docblock admits it.
 *
 * `cm-competency-definitions.tsx` reads the REAL competency tables but is 186
 * lines: a list and a create form, nothing else.
 *
 *     ONE SCREEN HAD THE INTERFACE. THE OTHER HAD THE DATA.
 *
 * So this controller serves the SAME RESPONSE SHAPE the rich screen already
 * expects, from `competency` and `competency_kasba_item`. The screen keeps every
 * feature and starts showing competencies. No component is rewritten, and the
 * skill endpoints are left untouched so skill management is not orphaned.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * FIELDS THE SKILL TABLE HAD AND A COMPETENCY DOES NOT
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Returned as NULL rather than invented or borrowed:
 *
 *   category / sub_category   a competency belongs to a FRAMEWORK, not a skill
 *                             taxonomy. framework_name is returned as `category`
 *                             because that is the honest equivalent - the thing
 *                             it is filed under.
 *   department                competencies are not departmental; job roles are.
 *   approve_status            NO LONGER NULL — corrected 2026-08-31. The claim
 *                             below was wrong twice over: `s_competency_approvals`
 *                             has a complete submit/review workflow in
 *                             ApprovalController, and it was pointed at
 *                             `s_users_skills` while this screen moved to
 *                             `competency`. Since the two tables' ids overlap, a
 *                             submission from here would have stamped an
 *                             unrelated skill row. Both are fixed; this returns
 *                             the real value, and NULL still means "never
 *                             submitted" rather than a decision nobody made.
 *   the ten detail fields     department, proficiency-scale note, business link,
 *                             learning resources, assessment method,
 *                             certifications, experience, SOP link, related
 *                             competencies, tags. Stored since FO3 in the side
 *                             table `competency_detail` (CompetencyDetails) and
 *                             returned by show() and detail() in a `details`
 *                             block - never on a list row, where they stay
 *                             NULL. Absent and empty are different answers.
 *
 * WHAT A COMPETENCY HAS THAT A SKILL NEVER DID is returned as well: its KASBA
 * items, counted by dimension. That is the whole point of the model and no skill
 * row could express it.
 */
class CompetencyLibraryCrudController extends Controller
{
    use ResolvesCompetencyContext;

    private const LIFECYCLE_STATUSES = ['draft', 'active', 'published', 'archived'];

    private const SORTABLE = [
        'title'           => 'c.name',
        'category'        => 'f.name',
        'competency_type' => 'c.competency_type',
        'updated_at'      => 'c.updated_at',
        'created_at'      => 'c.created_at',
    ];

    /** GET /competency-library/competency-list */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid     = (int) $context['sub_institute_id'];
        $perPage = min(max((int) $request->input('per_page', 25), 1), 200);
        $page    = max((int) $request->input('page', 1), 1);
        $search  = trim((string) $request->input('search', ''));
        /*
         * THE SCREEN SENDS `sort` AND `direction`. THIS READ `sort_by` AND
         * `sort_dir`, SO EVERY COLUMN-HEADER CLICK RETURNED THE SAME PAGE.
         *
         * Both spellings are accepted rather than picking one and breaking the
         * other caller: `sort_by`/`sort_dir` is what this controller has always
         * documented, `sort`/`direction` is what cm-competency-library.tsx has
         * always sent. An unknown column still falls back to `updated_at` rather
         * than erroring, which is what made the mismatch invisible.
         */
        $sortKey = (string) ($request->input('sort_by') ?? $request->input('sort') ?? 'updated_at');
        $dirRaw  = (string) ($request->input('sort_dir') ?? $request->input('direction') ?? 'desc');

        $sort = self::SORTABLE[$sortKey] ?? 'c.updated_at';
        $dir  = strtolower($dirRaw) === 'asc' ? 'asc' : 'desc';

        $base = fn () => $this->listQuery($request, $sid);

        $total = $base()->count();

        $rows = $base()->orderBy($sort, $dir)
            ->forPage($page, $perPage)
            ->get([
                'c.id', 'c.name', 'c.code', 'c.description', 'c.competency_type',
                'c.criticality', 'c.status', 'c.approve_status', 'c.framework_id', 'c.created_by',
                'c.created_at', 'c.updated_at', 'f.name as framework_name',
            ]);

        // Item counts in one query rather than N - a library page listing 200
        // competencies must not fire 200 follow-ups.
        $counts = DB::table('competency_kasba_item')
            ->whereIn('competency_id', $rows->pluck('id'))
            ->selectRaw('competency_id, COUNT(*) n')
            ->groupBy('competency_id')->pluck('n', 'competency_id');

        return response()->json([
            'status'  => true,
            'message' => 'Success',
            'data'    => $rows->map(fn ($r) => $this->shape($r, (int) ($counts[$r->id] ?? 0)))->values(),
            'pagination' => [
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $page,
                'last_page'    => (int) ceil($total / $perPage),
            ],
            'empty_is_expected' => $total === 0,
            'empty_reason' => $total === 0
                ? 'No competencies have been created for your organisation yet.'
                : null,
        ]);
    }

    /**
     * The filtered library, WITHOUT paging or ordering.
     *
     * Extracted so index() and export() cannot drift apart. They had no shared
     * definition, which is how an export silently answering a different question
     * from the screen that launched it becomes possible.
     */
    private function listQuery(Request $request, int $sid)
    {
        $search = trim((string) $request->input('search', ''));

        return DB::table('competency as c')
            ->leftJoin('s_competency_frameworks as f', 'f.id', '=', 'c.framework_id')
            ->where('c.sub_institute_id', $sid)
            ->whereNull('c.deleted_at')
            /*
             * ARCHIVED COMPETENCIES ARE LEFT OUT UNLESS THE CALLER ASKS (QF2b).
             *
             * This list feeds two kinds of reader. The Competency Library itself must see archived rows - that is where an archive is undone - and so sends
             * `include_archived=1` (and its "Archived competencies" view sends status = Cancelled, which asks for them by name). Every other reader is a picker
             * (the Job Role and Course inline panels, and the two create forms) and must not OFFER an archived competency for a new choice. Putting the default here
             * rather than in each picker is what fixes all of them at once. The export shares this query, so it follows the screen's own switch.
             */
            ->when(!$this->listsArchived($request), fn ($w) => CompetencyArchive::scopeNotArchived($w, 'c.approve_status'))
            // FO10 (DEC6 = A): with the organisation's approval gate ON, the same readers that must not be OFFERED an archived competency are offered only APPROVED ones. The Library itself
            // sends include_archived=1 (it lists everything: that is where a competency is approved), so it is not affected; while the gate is OFF nothing is added.
            ->when(!$this->listsArchived($request), fn ($w) => ApprovalGate::scopeUsable($w, $sid, 'c.approve_status'))
            ->when($search !== '', function ($w) use ($search) {
                $w->where(function ($x) use ($search) {
                    $x->where('c.name', 'like', "%{$search}%")
                      ->orWhere('c.code', 'like', "%{$search}%")
                      ->orWhere('c.description', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('competency_type'), fn ($w) => $w->where('c.competency_type', $request->input('competency_type')))
            ->when($request->filled('framework_id'), fn ($w) => $w->where('c.framework_id', $request->integer('framework_id')))
            /*
             * THE STATUS DROPDOWN NOW DOES SOMETHING. There was no status filter
             * here at all, so the control was inert.
             *
             * Matched case-insensitively against BOTH columns because the screen's
             * one dropdown covers two different lifecycles: `status` holds
             * active/draft/published (what the competency IS) and `approve_status`
             * holds Pending/Approved/Rejected (where it is in review). Requiring
             * the user to know which column their word lives in would be a schema
             * detail leaking into a filter.
             */
            ->when($request->filled('status') && $request->input('status') !== 'all', function ($w) use ($request) {
                $value = strtolower(trim((string) $request->input('status')));

                /*
                 * `not_submitted` - THE MOST COMMON STATE, AND THE ONE THAT
                 * COULD NOT BE FILTERED TO.
                 *
                 * The list renders "Not submitted" whenever approve_status is
                 * null, and null is the default: store(), the CSV import,
                 * clone() and restore() all leave it unset, which covered all
                 * 231 competencies. The COALESCE below already matches an empty
                 * string, but filled('status') above means an empty value can
                 * never arrive - so the state was unreachable through a guard
                 * rather than through a missing clause.
                 *
                 * A NAMED sentinel rather than an empty value, because a filter
                 * whose "off" and whose "unset" look identical on the wire is
                 * how this became unreachable in the first place.
                 */
                if ($value === 'not_submitted') {
                    $w->where(function ($x) {
                        $x->whereNull('c.approve_status')
                          ->orWhereRaw("TRIM(COALESCE(c.approve_status, '')) = ''");
                    });

                    return;
                }
                $w->where(function ($x) use ($value) {
                    $x->whereRaw('LOWER(c.status) = ?', [$value])
                      ->orWhereRaw('LOWER(COALESCE(c.approve_status, \'\')) = ?', [$value]);
                });
            });
    }

    /**
     * Does this list request want archived competencies? Yes when it says so (`include_archived`), or when it asks for them by name: the screen's saved view
     * "Archived competencies" sends status = Cancelled, and an older copy of the screen that does not send the switch must still be able to reach and restore them.
     */
    private function listsArchived(Request $request): bool
    {
        if (CompetencyArchive::wantsArchived($request)) {
            return true;
        }

        return strtolower(trim((string) $request->input('status', ''))) === 'cancelled';
    }

    /** GET /competency-library/competency/{id} */
    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $row = DB::table('competency as c')
            ->leftJoin('s_competency_frameworks as f', 'f.id', '=', 'c.framework_id')
            ->where('c.id', (int) $id)->where('c.sub_institute_id', $sid)->whereNull('c.deleted_at')
            ->first([
                'c.id', 'c.name', 'c.code', 'c.description', 'c.competency_type',
                'c.criticality', 'c.status', 'c.approve_status', 'c.framework_id', 'c.created_by',
                'c.created_at', 'c.updated_at', 'f.name as framework_name',
            ]);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        $items = DB::table('competency_kasba_item')
            ->where('competency_id', $row->id)->where('sub_institute_id', $sid)
            ->orderBy('kasba_type')->orderBy('item_label')
            ->get(['id', 'kasba_type', 'item_id', 'item_label', 'weight']);

        $shaped = $this->shape($row, $items->count());
        // THE PART NO SKILL ROW COULD CARRY.
        $shaped['items'] = $items;
        $shaped['items_by_type'] = $items->groupBy('kasba_type')->map->count();

        /*
         * The scale, so the edit dialog can seed it without a second request.
         * Each level carries what it INHERITS as well as what it overrides -
         * an editor that showed only an empty box could not tell an author
         * what they were replacing.
         */
        $shaped['levels'] = $this->readLevels((int) $row->id, $sid);

        /*
         * THE TEN DETAILS (FO3) - department, proficiency-scale note, business link, learning resources, assessment method, certifications, experience, SOP link,
         * related competencies, tags - from their side table, in ONE block.
         *
         * The block is present ONLY when that table exists. An older database answers exactly as before, and the form takes the block's presence as proof that this
         * server stores those fields: a record that does not carry it is never shown the boxes and never sends the keys (a save would otherwise throw away what was typed).
         * Nested rather than flat because `proficiency_level` already means CRITICALITY in this response and `department` is null on every row.
         */
        $details = CompetencyDetails::read((int) $row->id, $sid);
        if ($details !== null) {
            $shaped['details'] = $details;
        }

        /*
         * WHO A CHANGE HERE WOULD REACH.
         *
         * A competency's bundle and weights are shared by everyone assessed
         * against it: re-weighting one item silently re-scores every employee
         * who holds it, including people the editor is not looking at. An
         * editor that does not say so is asking for a decision without showing
         * its cost.
         *
         * Two different numbers, deliberately:
         *   roles_requiring  - how many job roles ask for this competency
         *   employees_rated  - how many people already have a rating that
         *                      feeds its roll-up, i.e. whose LEVEL moves
         *
         * The second is the one that matters for a weight change; the first
         * is what matters for renaming or re-describing it.
         */
        $shaped['usage'] = [
            'roles_requiring' => (int) DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $sid)
                ->where('competency_id', $row->id)
                ->count(),
            'employees_rated' => (int) UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')
                ->join('competency_kasba_item as k', 'k.id', '=', 'r.kasba_item_id')
                ->where('k.competency_id', $row->id)
                ->where('r.sub_institute_id', $sid)
                ->distinct()
                ->count('r.user_id'),
        ];

        return response()->json(['status' => true, 'message' => 'Success', 'data' => $shaped]);
    }

    /** POST /competency-library/competency */
    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'name'            => 'required|string|max:191',
            'code'            => 'nullable|string|max:64',
            'description'     => 'nullable|string',
            'competency_type' => 'nullable|string|max:64',
            'criticality'     => 'nullable|string|max:32',
            'framework_id'    => 'nullable|integer',
            // THE KASBA ITEMS, OPTIONAL ON CREATE BUT ACCEPTED HERE.
            // Without these the library could only make an empty competency -
            // a heading with nothing measurable under it. The Definitions screen
            // could build them and the library could not, which is why the two
            // screens could not simply be merged by renaming a menu.
            'items'              => 'nullable|array',
            'items.*.kasba_type' => 'required_with:items|string|in:knowledge,ability,skill,behaviour,attitude',
            'items.*.item_id'    => 'nullable|integer',
            'items.*.item_label' => 'nullable|string|max:191',
            'items.*.weight'     => 'nullable|numeric|min:0|max:100',

            /*
             * The competency's own L1-L5 scale, riding the same payload as its
             * bundle. Levels are keyed by competency_id, which does not exist
             * during create - sending them together is what lets create and
             * edit behave identically without threading a new id back through
             * the mutation layer.
             */
            'levels'              => 'nullable|array|max:5',
            'levels.*.level'      => 'required_with:levels|integer|min:1|max:5',
            'levels.*.descriptor' => 'nullable|string',
            'levels.*.indicators' => 'nullable|string',
        ] + CompetencyDetails::rules(), [], CompetencyDetails::attributes());
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }
        // FO7: a level description over the limit is refused with a sentence, never cut (the competency form saves its levels here).
        if (($tooLong = ProficiencyDescriptions::tooLong($request->input('levels'))) !== null) {
            return response()->json(['status' => false, 'message' => $tooLong], 422);
        }

        $sid   = (int) $context['sub_institute_id'];
        $actor = (int) $context['user_id'];

        // Same tenant check as CompetencyDefinitionController: a bare exists rule
        // would accept another organisation's framework id.
        $fw = $request->input('framework_id') !== null ? (int) $request->input('framework_id') : null;
        if ($fw !== null && !DB::table('s_competency_frameworks')->where('id', $fw)->where('sub_institute_id', $sid)->exists()) {
            return response()->json(['status' => false, 'message' => 'That framework does not exist in your organisation.'], 404);
        }

        $code = $request->input('code');
        if ($code && DB::table('competency')->where('sub_institute_id', $sid)->where('code', $code)->exists()) {
            return response()->json(['status' => false, 'message' => 'That competency code is already used in this organisation.'], 422);
        }

        /*
         * competency.code is NOT NULL, and the library form has no Code field.
         *
         * So every create from that screen inserted NULL and died with
         * "Column 'code' cannot be null" - a 500, not a validation message.
         * Creating a competency from the Competency Library has never worked.
         *
         * A code is generated from the name rather than made required: it is a
         * human reference, the existing 226 rows carry curated ones like
         * HC-CLIN-01, and asking every author to invent a unique string before
         * they can save is a worse screen than deriving one they can edit later.
         */
        if (!$code) {
            $code = $this->generateCode($sid, (string) $request->input('name'));
        }

        $items = $request->input('items', []);
        $id = null;
        $written = 0;
        // FO3: only the detail keys this request carries. `null` after the transaction means "asked for, but the side table is not there yet".
        $details = CompetencyDetails::given($request);
        $detailChanges = [];

        // ONE TRANSACTION. A competency that lands without its items is worse
        // than one that fails outright: it looks authored and measures nothing.
        DB::transaction(function () use (&$id, &$written, &$detailChanges, $sid, $fw, $code, $actor, $request, $items, $details) {
            $id = DB::table('competency')->insertGetId([
                'sub_institute_id' => $sid,
                'framework_id'     => $fw,
                'code'             => $code,
                'name'             => $request->input('name'),
                'description'      => $request->input('description'),
                'competency_type'  => $request->input('competency_type'),
                'criticality'      => $request->input('criticality'),
                // The lifecycle word is 'active', never the number 1: migration 2026_08_31_230000 turned every stored '1' into 'active', and this line then wrote 8 new ones on DB3 (tenant 6, 10 Dec 2026).
                'status'           => 'active',
                'created_by'       => $actor,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            foreach ($items as $item) {
                // item_id is the TARGET - a row in a canonical table. item_label
                // is the HOLDING - free text for something not yet canonical.
                // Both are permitted; neither is invented from the other.
                DB::table('competency_kasba_item')->insert([
                    'sub_institute_id' => $sid,
                    'competency_id'    => $id,
                    'kasba_type'       => $item['kasba_type'],
                    'item_id'          => isset($item['item_id']) ? (int) $item['item_id'] : null,
                    'item_label'       => $item['item_label'] ?? null,
                    'weight'           => $item['weight'] ?? 1,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
                $written++;
            }

            // The competency's own L1-L5 scale, in the SAME transaction and
            // through the SAME writer the standalone endpoint uses. A blank
            // level stores nothing and inherits the organisation default.
            $this->writeLevels($id, $sid, $request->input('levels', []), $actor);

            // The ten details, in the SAME transaction: null means the side table is not there yet.
            $detailChanges = CompetencyDetails::write($id, $sid, $actor, $details);
        });

        $message = $written
            ? sprintf('Competency created with %d capability item(s).', $written)
            : 'Competency created.';
        $data = ['id' => $id, 'items_created' => $written];
        if ($details !== []) {
            // Said plainly, never swallowed: asking for details on a database that cannot hold them yet must not look like a save.
            $data['details_stored'] = $detailChanges !== null;
            if ($detailChanges === null) {
                $message .= ' Its extra details were not stored: the database has not been updated for them yet.';
            }
        }

        // Graph projection - after the transaction commits, not inside it, same
        // as every other EventRecorder call site: the event is a claim about
        // what the rows now look like. Only raised when levels were actually
        // sent, so creating a competency with no scale does not emit a no-op.
        if (!empty($request->input('levels'))) {
            app(\App\Services\Events\EventRecorder::class)->record(
                'competency_proficiency_level.changed',
                (int) $sid,
                'competency',
                (int) $id,
                (int) $actor,
                ['levels' => $request->input('levels', [])]
            );
        }

        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $data,
            // Said plainly rather than left for the user to discover: a
            // competency with no items cannot be rated against.
            'next_step' => $written
                ? null
                : 'Add capability items to this competency so people can be rated against it.',
        ], 201);
    }

    /** PUT /competency-library/competency/{id} */
    /**
     * A tenant-unique code derived from the competency's name.
     *
     * Shape follows what is already in the table - uppercase, hyphenated, short
     * - so a generated code sits beside the curated ones without looking alien.
     * The numeric suffix only appears when it has to, and uq_competency_tenant_code
     * is what it is defending.
     */
    private function generateCode(int $sid, string $name): string
    {
        $stem = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '-', trim($name)) ?: 'COMPETENCY');
        $stem = trim($stem, '-');
        // Leave room for a "-99" suffix inside varchar(64).
        $stem = substr($stem, 0, 60) ?: 'COMPETENCY';

        $candidate = $stem;
        $suffix    = 1;

        while (DB::table('competency')->where('sub_institute_id', $sid)->where('code', $candidate)->exists()) {
            $candidate = $stem . '-' . (++$suffix);
        }

        return $candidate;
    }

    /**
     * Competency lifecycle status is a word, not the legacy boolean-shaped
     * value that older clients sent. The migration deliberately repaired
     * stored `1` values to `active`; keep this write path from recreating the
     * illegal value when an older client edits an existing competency.
     */
    private function normalizeLifecycleStatus(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
            return (int) $value === 1 ? 'active' : null;
        }

        $status = strtolower(trim((string) $value));

        return in_array($status, self::LIFECYCLE_STATUSES, true) ? $status : null;
    }

    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $exists = DB::table('competency')->where('id', (int) $id)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();

        if (!$exists) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        $normalizedStatus = $request->has('status')
            ? $this->normalizeLifecycleStatus($request->input('status'))
            : null;

        if ($request->has('status') && $request->input('status') !== null && $normalizedStatus === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Status must be one of: draft, active, published, archived.',
            ], 422);
        }

        $validationData = $request->all();
        if ($request->has('status')) {
            $validationData['status'] = $normalizedStatus;
        }

        $validator = Validator::make($validationData, [
            'name'            => 'sometimes|required|string|max:191',
            'code'            => 'nullable|string|max:64',
            'description'     => 'nullable|string',
            'competency_type' => 'nullable|string|max:64',
            'criticality'     => 'nullable|string|max:32',
            'framework_id'    => 'nullable|integer',
            'status'          => 'nullable|in:' . implode(',', self::LIFECYCLE_STATUSES),
            // THE COMPOSITION, EDITABLE AT LAST.
            //
            // store() has always accepted items; update() did not, so once a
            // competency existed its KASBA bundle was frozen - there was no
            // route and no screen that could add, correct or remove one. That
            // is a large part of why 66 of 266 items on live are still
            // free-text labels: whoever typed them had no way back in.
            //
            // Omitting `items` leaves the composition untouched. Sending it
            // REPLACES it, the same sync semantics RoleCompetencyMapController
            // uses, so the client sends the state it wants rather than a diff.
            'items'              => 'nullable|array',
            'items.*.kasba_type' => 'required_with:items|string|in:knowledge,ability,skill,behaviour,attitude',
            'items.*.item_id'    => 'nullable|integer',
            'items.*.item_label' => 'nullable|string|max:191',
            'items.*.weight'     => 'nullable|numeric|min:0|max:100',

            /*
             * The competency's own L1-L5 scale, riding the same payload as its
             * bundle. Levels are keyed by competency_id, which does not exist
             * during create - sending them together is what lets create and
             * edit behave identically without threading a new id back through
             * the mutation layer.
             */
            'levels'              => 'nullable|array|max:5',
            'levels.*.level'      => 'required_with:levels|integer|min:1|max:5',
            'levels.*.descriptor' => 'nullable|string',
            'levels.*.indicators' => 'nullable|string',
        ] + CompetencyDetails::rules(), [], CompetencyDetails::attributes());
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }
        // FO7: a level description over the limit is refused with a sentence, never cut; the whole edit is refused with it.
        if (($tooLong = ProficiencyDescriptions::tooLong($request->input('levels'))) !== null) {
            return response()->json(['status' => false, 'message' => $tooLong], 422);
        }

        $update = array_filter([
            'name'            => $request->input('name'),
            'code'            => $request->input('code'),
            'description'     => $request->input('description'),
            'competency_type' => $request->input('competency_type'),
            'criticality'     => $request->input('criticality'),
            'status'          => $normalizedStatus,
        ], fn ($v) => $v !== null);

        if ($request->has('framework_id')) {
            $fw = $request->input('framework_id') !== null ? (int) $request->input('framework_id') : null;
            if ($fw !== null && !DB::table('s_competency_frameworks')->where('id', $fw)->where('sub_institute_id', $sid)->exists()) {
                return response()->json(['status' => false, 'message' => 'That framework does not exist in your organisation.'], 404);
            }
            $update['framework_id'] = $fw;
        }

        $update['updated_by'] = (int) $context['user_id'];
        $update['updated_at'] = now();

        // FO10 (DEC6 = A): with the organisation's approval gate ON, editing an APPROVED competency sends it back for approval. The new review state and the version bump ride in the SAME
        // update as the edit, so the two cannot come apart; the queue row and the audit row are written in the same transaction below. Only an Approved competency re-opens - never-submitted,
        // Pending, Rejected and archived ones keep their state. While the gate is OFF (the default) nothing here runs and the save is exactly what it was.
        $reopen        = ApprovalGate::isOn($sid)
            && ApprovalGate::isApproved(DB::table('competency')->where('id', (int) $id)->where('sub_institute_id', $sid)->value('approve_status'));
        $versionBumped = false;
        if ($reopen) {
            $update['approve_status'] = ApprovalGate::PENDING;
            if (ColumnExists::has('competency', 'version')) {
                $update['version'] = DB::raw('version + 1');
                $versionBumped     = true;
            }
        }

        $itemsGiven = $request->has('items');
        $items      = $request->input('items', []);
        $written    = 0;
        // FO3: ONLY the detail keys this request carries - a key that is not here is left exactly as stored.
        $details       = CompetencyDetails::given($request);
        $detailChanges = [];

        // One transaction: a competency whose row updated but whose composition
        // did not is a competency that measures something other than it claims.
        DB::transaction(function () use ($id, $sid, $update, $itemsGiven, $items, $request, $context, &$written, $details, &$detailChanges, $reopen, $versionBumped) {
            DB::table('competency')->where('id', (int) $id)->where('sub_institute_id', $sid)->update($update);

            // FO10: the competency is Pending again, so a reviewer must be able to find it (a pending row in the queue) and the trail must say why. ONE audit row; its readable detail is
            // in `description` (the log's `changes` column is varchar(50) on live). Inside the transaction ON PURPOSE: a re-opened approval with no queue row or no audit row is worse
            // than a refused save, so if either cannot be written the edit is undone with them.
            if ($reopen) {
                $now = DB::table('competency')->where('id', (int) $id)->where('sub_institute_id', $sid)->first($versionBumped ? ['name', 'version'] : ['name']);
                ApprovalGate::queueAgain($sid, (int) $id, (string) $now->name, (int) $context['user_id'], 'Edited after it was approved.');
                $this->logCompetencyActivity(
                    $sid,
                    (int) $context['user_id'],
                    ApprovalGate::ACTION_REOPENED,
                    'Edited competency "' . $now->name . '", which was approved. Approval is switched on for this organisation, so it is back in the approval queue'
                        . ($versionBumped ? ' (version ' . (int) $now->version . ').' : '.'),
                    'competency',
                    (int) $id,
                    (string) $now->name
                );
            }

            // The ten details, BEFORE the early return below (an edit that sends no items must still save them). Null = the side table is not there yet.
            $detailChanges = CompetencyDetails::write((int) $id, $sid, (int) $context['user_id'], $details);

            /*
             * Levels are written BEFORE the items early-return, because a
             * caller may edit the scale without touching the bundle. Putting
             * it after `if (!$itemsGiven) return;` would silently drop every
             * scale edit that did not also resend the items.
             */
            if ($request->has('levels')) {
                $this->writeLevels((int) $id, $sid, $request->input('levels', []), $context['user_id']);
            }

            if (!$itemsGiven) {
                return;
            }

            /*
             * ── RECONCILE, DO NOT DELETE-AND-REINSERT ──────────────────────
             *
             * This block used to hard-delete every row and insert the list
             * afresh. That is data loss, and it is not obvious from here:
             * `competency_kasba_rating.kasba_item_id` points at these rows, so
             * deleting them ORPHANS EVERY RATING on the competency. Adjusting
             * one weight silently destroyed every employee's assessment for it.
             *
             * Proved by doing it: changing a weight on a 4-item competency
             * orphaned 4 ratings, whose levels then read "not assessed".
             *
             * So an item that is STILL PRESENT keeps its id and just has its
             * weight updated; only genuinely removed items are deleted, and
             * only genuinely new ones inserted. Identity is (kasba_type, item_id)
             * for a library-linked atom and (kasba_type, item_label) for a held
             * label - the same two shapes store() writes, and the same pair the
             * ratings themselves carry.
             */
            $existing = DB::table('competency_kasba_item')
                ->where('competency_id', (int) $id)
                ->where('sub_institute_id', $sid)
                ->get(['id', 'kasba_type', 'item_id', 'item_label']);

            $identity = static function ($type, $itemId, $label): string {
                return strtolower(trim((string) $type)) . '|'
                    . ($itemId ? 'id:' . (int) $itemId : 'label:' . strtolower(trim((string) $label)));
            };

            $byIdentity = [];
            foreach ($existing as $row) {
                $byIdentity[$identity($row->kasba_type, $row->item_id, $row->item_label)] = (int) $row->id;
            }

            $keptIds = [];
            foreach ($items as $item) {
                $itemId = isset($item['item_id']) ? (int) $item['item_id'] : null;
                $label  = $item['item_label'] ?? null;
                $key    = $identity($item['kasba_type'], $itemId, $label);

                if (isset($byIdentity[$key])) {
                    // SAME ATOM, POSSIBLY A NEW WEIGHT. Its id survives, so
                    // every rating hanging off it survives with it.
                    DB::table('competency_kasba_item')
                        ->where('id', $byIdentity[$key])
                        ->update(['weight' => $item['weight'] ?? 1, 'updated_at' => now()]);
                    $keptIds[] = $byIdentity[$key];
                } else {
                    $keptIds[] = DB::table('competency_kasba_item')->insertGetId([
                        'sub_institute_id' => $sid,
                        'competency_id'    => (int) $id,
                        'kasba_type'       => $item['kasba_type'],
                        // Same rule as store(): item_id is the resolved target,
                        // item_label the holding state. Neither is invented from
                        // the other.
                        'item_id'          => $itemId,
                        'item_label'       => $label,
                        'weight'           => $item['weight'] ?? 1,
                        'created_at'       => now(),
                        'updated_at'       => now(),
                    ]);
                }
                $written++;
            }

            /*
             * Anything the author actually removed. Still a hard delete - an
             * item taken out of a competency was never part of it rather than
             * retired from it - and its ratings go with it, which is correct:
             * they measured something this competency no longer contains.
             */
            DB::table('competency_kasba_item')
                ->where('competency_id', (int) $id)
                ->where('sub_institute_id', $sid)
                ->when($keptIds !== [], fn ($q) => $q->whereNotIn('id', $keptIds))
                ->delete();
        });

        /*
         * ONE AUDIT ROW when a detail actually changed (a re-send of the same values is not a change), through the module's own helper so it shows in the Audit &
         * Activity Center as a Competency edit with its field-by-field summary. This controller logged nothing before; the details are the part a person types
         * the most prose into, so they are the part worth a trail. AFTER the transaction and never allowed to fail the save: the competency is already stored.
         */
        if ($detailChanges !== null && $detailChanges !== []) {
            try {
                $name = (string) DB::table('competency')->where('id', (int) $id)->value('name');
                // The readable diff goes in `description` (text). `changes` is varchar(50) on dev AND live - every one of its 612 stored values is cut at exactly 50 characters - so a
                // field-by-field diff cannot live there: dev (strict) refuses it with error 1406 and the catch below would swallow it; live (non-strict) would cut it into broken JSON.
                $summary = implode('; ', array_map(
                    fn ($c) => $c['label'] . ': "' . (($c['old'] ?? '') === '' ? '(empty)' : $c['old']) . '" -> "' . (($c['new'] ?? '') === '' ? '(empty)' : $c['new']) . '"',
                    $detailChanges
                ));
                $this->logCompetencyActivity(
                    $sid,
                    (int) $context['user_id'],
                    'updated_competency_details',
                    'Updated the details of competency "' . $name . '": ' . $summary,
                    'competency',
                    (int) $id,
                    $name,
                    null
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $message = 'Competency updated.';
        $data    = ['id' => (int) $id, 'items_written' => $itemsGiven ? $written : null];
        if ($reopen) {
            // Said plainly: it is no longer Approved, and the person who edited it should not be surprised to see it in the queue.
            $data['approval_reopened'] = true;
            $message .= ' It was approved, so it is back in the approval queue.';
        }
        if ($details !== []) {
            // Said plainly, never swallowed: asking for details on a database that cannot hold them yet must not look like a save.
            $data['details_stored'] = $detailChanges !== null;
            if ($detailChanges === null) {
                $message .= ' Its extra details were not stored: the database has not been updated for them yet.';
            }
        }

        // Graph projection, after commit. Same guard as the SQL write above
        // (`$request->has('levels')`), not `filled`: an explicit empty array is
        // a legitimate "clear everything sent", and withholding the key entirely
        // is a legitimate "do not touch the scale" - writeLevels() already draws
        // that line and this mirrors it rather than re-deciding it.
        if ($request->has('levels')) {
            app(\App\Services\Events\EventRecorder::class)->record(
                'competency_proficiency_level.changed',
                (int) $sid,
                'competency',
                (int) $id,
                (int) $context['user_id'],
                ['levels' => $request->input('levels', [])]
            );
        }

        return response()->json([
            'status'  => true,
            'message' => $message,
            'data'    => $data,
        ]);
    }

    /** DELETE /competency-library/competency/{id} — SOFT, and it says what it kept. */
    /**
     * WHAT L1 VERSUS L4 ACTUALLY LOOKS LIKE, PER COMPETENCY.
     *
     * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
     *
     * A target level was a number with no definition behind it. `s_proficiency_
     * levels` is keyed by `skill_id` and has no `competency_id` column at all,
     * so a competency could not say what "Level 3" means for it — which is why
     * the proficiency scale never felt real. `competency_proficiency_levels`
     * (2026_08_24_100000) fixes that, and this is its only reader and writer.
     *
     * ── SPARSE BY DESIGN: BLANK MEANS "USE THE ORGANISATION DEFAULT" ────────
     *
     * The table holds ONLY authored overrides. Seeding five rows per competency
     * would be 1,135 copies of the same boilerplate and would make every
     * competency look authored when none were. A level with no row falls back
     * to the organisation's generic descriptor, returned here as `default_
     * descriptor` so the editor can show what it would inherit rather than an
     * empty box that says nothing.
     *
     * ── SAVING A BLANK DELETES, IT DOES NOT STORE AN EMPTY STRING ──────────
     *
     * Clearing a descriptor must return the level to the default, not pin it to
     * "". An empty override and no override look identical on screen and mean
     * opposite things.
     */
    public function levels(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $competency = DB::table('competency')
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if (!$competency) {
            return response()->json(['status' => 0, 'message' => 'Competency not found'], 404);
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Proficiency levels fetched successfully',
            'data'    => [
                'competency_id' => (int) $id,
                'levels'        => $this->readLevels((int) $id, $sid),
            ],
        ]);
    }

    /**
     * THE ONE READER for a competency's scale — used by `levels()` and by
     * `show()`, so the edit dialog and the standalone endpoint cannot disagree
     * about what a level says.
     *
     * Always returns five rows, authored or not. A level the competency has not
     * overridden carries `is_authored: false` and the `default_descriptor` it
     * inherits, because an editor showing only an empty box cannot tell an
     * author what they would be replacing.
     *
     * @return list<array{level:int, descriptor:?string, indicators:?string, default_descriptor:?string, is_authored:bool}>
     */
    private function readLevels(int $competencyId, int $subInstituteId): array
    {
        // FO7: the reader moved to ProficiencyDescriptions::scale() unchanged, so the drawer's read (`detail()`) and this one are the same code.
        return ProficiencyDescriptions::scale($competencyId, $subInstituteId);
    }

    /**
     * GET /competency-library/level-descriptions?ids=4,5,6 — what each level looks like, for MANY competencies in ONE call (FO7).
     *
     * The rating screens (the employee's self-rating, Role Requirements) show a quiet line under the control: "Level 3 - Applied Expertise: ...". One request per visible competency
     * would be a request per row, so they ask once. The answer is authored text ONLY - [competency id => [level => text]] - never the organisation's generic wording (a competency
     * nobody described adds nothing to the screen), and only for the caller's own organisation: another organisation's id, a retired competency and an unknown id are simply absent
     * (the organisation comes from the token, never from the ids). Read-only, token-gated like `levels()`: these are the definitions every rater is meant to see.
     */
    public function levelDescriptions(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $ids = ProficiencyDescriptions::parseIds($request->input('ids'));
        if (count($ids) > ProficiencyDescriptions::BATCH_MAX) {
            return response()->json([
                'status'  => 0,
                'message' => 'Ask for at most ' . ProficiencyDescriptions::BATCH_MAX . ' competencies at a time; ' . count($ids) . ' were asked for.',
            ], 422);
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Level descriptions fetched successfully',
            // an object even when empty, so a client can always index it by competency id
            'data'    => ['descriptions' => (object) ProficiencyDescriptions::forCompetencies($ids, (int) $context['sub_institute_id'])],
        ]);
    }

    /** PUT — replace this competency's authored levels. */
    public function saveLevels(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $competency = DB::table('competency')
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if (!$competency) {
            return response()->json(['status' => 0, 'message' => 'Competency not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'levels'              => 'required|array|max:5',
            'levels.*.level'      => 'required|integer|min:1|max:5',
            'levels.*.descriptor' => 'nullable|string',
            'levels.*.indicators' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // FO7: over the limit is refused with a sentence that names the level, BEFORE anything is written (the competency was found first, so a stranger learns nothing from it).
        if (($tooLong = ProficiencyDescriptions::tooLong($request->input('levels'))) !== null) {
            return response()->json(['status' => 0, 'message' => $tooLong, 'errors' => ['levels' => [$tooLong]]], 422);
        }

        $before = ProficiencyDescriptions::scale((int) $id, $sid);

        $result = DB::transaction(
            fn () => $this->writeLevels((int) $id, $sid, $request->input('levels', []), $context['user_id'])
        );

        // FO7: ONE audit row when a description actually changed (a re-send of the same text is not a change), because this is what every rater reads a level as. AFTER the
        // transaction and never allowed to fail the save: the competency's levels are already stored. The readable diff goes in `description` (the log's `changes` column is
        // too short for prose on live).
        try {
            $sent    = array_values(array_unique(array_map(fn ($r) => (int) ($r['level'] ?? 0), array_filter((array) $request->input('levels', []), 'is_array'))));
            $changes = ProficiencyDescriptions::changes($before, ProficiencyDescriptions::scale((int) $id, $sid), array_filter($sent, fn ($l) => $l >= 1 && $l <= 5));
            if ($changes !== []) {
                $this->logCompetencyActivity(
                    $sid,
                    (int) $context['user_id'],
                    'updated_competency_levels',
                    'Updated what the levels look like for competency "' . $competency->name . '": ' . implode('; ', $changes),
                    'competency',
                    (int) $id,
                    (string) $competency->name,
                    null
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }

        app(\App\Services\Events\EventRecorder::class)->record(
            'competency_proficiency_level.changed',
            (int) $sid,
            'competency',
            (int) $id,
            (int) $context['user_id'],
            ['levels' => $request->input('levels', [])]
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Proficiency levels saved successfully',
            'data'    => ['competency_id' => (int) $id] + $result,
        ]);
    }

    /**
     * THE ONE WRITER for a competency's authored levels.
     *
     * Called by three entry points — `PUT .../levels`, `store()` and `update()`
     * — because the rule below must have exactly one implementation. Two copies
     * of it would be two behaviours, and the one that drifted would be the one
     * nobody tested.
     *
     * ── A BLANK DELETES; IT DOES NOT STORE AN EMPTY STRING ─────────────────
     *
     * Clearing a descriptor returns that level to the organisation default. An
     * empty override and no override render identically and mean opposite
     * things — "we decided L3 means nothing" versus "we have not decided yet" —
     * so the empty one must not be storable.
     *
     * @param  array<int, array<string, mixed>>  $levels
     * @return array{written:int, cleared:int}
     */
    private function writeLevels(int $competencyId, int $subInstituteId, array $levels, $userId): array
    {
        $written = 0;
        $cleared = 0;

        foreach ($levels as $row) {
            $level = (int) ($row['level'] ?? 0);
            if ($level < 1 || $level > 5) {
                continue;               // outside the scale is not a level
            }

            $descriptor = trim((string) ($row['descriptor'] ?? ''));
            $indicators = trim((string) ($row['indicators'] ?? ''));

            if ($descriptor === '' && $indicators === '') {
                $cleared += DB::table('competency_proficiency_levels')
                    ->where('competency_id', $competencyId)->where('level', $level)->delete();
                continue;
            }

            DB::table('competency_proficiency_levels')->updateOrInsert(
                ['competency_id' => $competencyId, 'level' => $level],
                [
                    'sub_institute_id' => $subInstituteId,
                    'descriptor'       => $descriptor !== '' ? $descriptor : null,
                    'indicators'       => $indicators !== '' ? $indicators : null,
                    'updated_by'       => $userId,
                    'updated_at'       => now(),
                    'created_at'       => now(),
                ],
            );
            $written++;
        }

        return ['written' => $written, 'cleared' => $cleared];
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $row = DB::table('competency')->where('id', (int) $id)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->first(['id']);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        // WHAT WOULD BE ORPHANED, COUNTED AND REPORTED. A competency in use by a
        // job role is not a free deletion, and the caller should know before the
        // gap analysis quietly loses a requirement.
        $roles = DB::table('jobrole_competency_map')->where('competency_id', $row->id)->count();
        $items = DB::table('competency_kasba_item')->where('competency_id', $row->id)->count();

        DB::table('competency')->where('id', $row->id)->update([
            'deleted_at' => now(),
            'deleted_by' => (int) $context['user_id'],
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Competency removed.',
            // SOFT DELETE: the row is retained and can be restored. Its items and
            // role mappings are NOT removed - deleting them would destroy history
            // that a restore could not rebuild.
            'retained' => ['kasba_items' => $items, 'jobrole_mappings' => $roles],
        ]);
    }

    /*
     * ═══════════════════════════════════════════════════════════════════════
     * THE FIVE ENDPOINTS THE SCREEN CALLED AND NOBODY REGISTERED
     * ═══════════════════════════════════════════════════════════════════════
     *
     * `services/competency/library.ts` moved its BASE to `/competency-library`
     * when this controller took over the screen, but only six routes came with
     * it. Five service methods kept calling paths that were never registered:
     *
     *   getDetail   /competency-library/competency/{id}/detail
     *   exportRows  /competency-library/competency-export
     *   importRows  /competency-library/competency-import
     *   clone       /competency-library/competency/{id}/clone
     *   archive     /competency-library/competency/{id}/archive
     *
     * All five are wired to visible controls on menu 34 — the detail drawer,
     * Export Library, Import Competencies, Clone and Archive/Restore — so every
     * one of those buttons returned a 404.
     *
     * They are NOT re-pointed at the surviving /skill_library equivalents. Those
     * read `s_users_skills`, so the detail drawer would have described a skill
     * that merely shared an id with the competency on screen — a wrong answer
     * rendered confidently, which is worse than the 404 it replaced.
     */

    /**
     * GET /competency-library/competency/{id}/detail
     *
     * The Overview tab: where this competency is actually used. Every count is a
     * real query — none is a placeholder — and a table that does not exist on
     * this database contributes 0 rather than aborting the drawer.
     */
    public function detail(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $row = DB::table('competency as c')
            ->leftJoin('s_competency_frameworks as f', 'f.id', '=', 'c.framework_id')
            ->where('c.id', (int) $id)->where('c.sub_institute_id', $sid)->whereNull('c.deleted_at')
            ->first([
                'c.id', 'c.name', 'c.code', 'c.description', 'c.competency_type',
                'c.criticality', 'c.status', 'c.approve_status', 'c.framework_id',
                'c.created_by', 'c.created_at', 'c.updated_at', 'f.name as framework_name',
            ]);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        $cid = (int) $row->id;

        // ── where it is in use ──────────────────────────────────────────────
        $roles = DB::table('jobrole_competency_map as m')
            ->leftJoin('s_user_jobrole as r', 'r.id', '=', 'm.jobrole_id')
            ->where('m.competency_id', $cid)
            ->where('m.sub_institute_id', $sid)
            ->orderBy('r.jobrole')
            ->limit(200)
            ->get(['r.jobrole', 'm.required_proficiency', 'r.department']);

        $frameworks = DB::table('s_competency_framework_items as fi')
            ->join('s_competency_frameworks as fr', 'fr.id', '=', 'fi.framework_id')
            ->where('fi.competency_id', $cid)
            ->where('fi.sub_institute_id', $sid)
            ->limit(100)
            ->get(['fr.id', 'fr.name', 'fr.status', 'fi.required_proficiency']);

        $ratedEmployees = (int) UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')
            ->join('competency_kasba_item as i', 'i.id', '=', 'r.kasba_item_id')
            ->where('i.competency_id', $cid)
            ->where('r.sub_institute_id', $sid)
            ->distinct()
            ->count('r.user_id');

        $summary = [
            'description'        => $row->description,
            'category'           => $row->framework_name,
            'sub_category'       => null,
            'competency_type'    => $row->competency_type,
            'status'             => $row->status !== null && $row->status !== '' ? ucfirst((string) $row->status) : null,
            'role_count'         => $roles->count(),
            'framework_count'    => $frameworks->count(),
            'rated_employees'    => $ratedEmployees,
            'plan_count'         => $this->countIfTable('s_competency_development_plans', 'competency_id', $cid, $sid),
            'certification_count' => $this->countIfTable('s_competency_certifications', 'competency_id', $cid, $sid),
            'assessment_count'   => $this->countIfTable('competency_assessment_test', 'competency_id', $cid, $sid),
            'learning_count'     => $this->countIfTable('course_competency_map', 'competency_id', $cid, $sid),
            'evidence_count'     => $this->countIfTable('competency_evidence', 'competency_id', $cid, $sid),
        ];

        // ── the proficiency scale: the same reader as levels() (FO7) ──
        // Five levels, an authored text as the DESCRIPTION (it used to be shown as the name), the organisation's wording for a level nobody described.
        $proficiency = ProficiencyDescriptions::drawer($cid, $sid);

        // FO3: the stored details and what the Attachments tab is built from. `details` is left out entirely while the side table does not exist.
        $drawer = CompetencyDetails::forDrawer($cid, $sid);

        return response()->json([
            'status'  => true,
            'message' => 'Success',
            'data'    => [
                'summary'   => $summary,
                'top_roles' => $roles->take(5)->map(fn ($r) => [
                    'jobrole'           => $r->jobrole,
                    'proficiency_level' => $r->required_proficiency,
                    'department'        => $r->department ?? null,
                ])->values(),
                // Named honestly: a competency with no levels of its own is shown the organisation's default scale, and the scope says which of the two the reader is looking at.
                'proficiency' => $proficiency,
                'associations' => [
                    'roles' => $roles->map(fn ($r) => [
                        'jobrole'           => $r->jobrole,
                        'proficiency_level' => $r->required_proficiency,
                    ])->values(),
                    'frameworks' => $frameworks->map(fn ($f) => [
                        'id'                   => (int) $f->id,
                        'name'                 => $f->name,
                        'status'               => $f->status,
                        'required_proficiency' => $f->required_proficiency,
                    ])->values(),
                    'role_count'      => $roles->count(),
                    'framework_count' => $frameworks->count(),
                ],
                // Built from the stored details (FO3): learning resources, assessment
                // method, certifications, experience, SOP link, business link - only
                // the ones somebody filled in. EMPTY, AND SAYING SO, when none is (or
                // the side table is not there yet): there is no file store for a
                // competency, and inventing entries would be fabricating evidence.
                'attachments' => $drawer['attachments'],
                // No per-row change log for a competency: [] is the truthful answer,
                // and inventing entries from created_at/updated_at would be
                // fabricating a history.
                'history'     => [],
            ] + ($drawer['details'] !== null ? ['details' => $drawer['details']] : []),
        ]);
    }

    /**
     * GET /competency-library/competency-export
     *
     * Every row matching the CURRENT filters, unpaginated. Deliberately shares
     * listQuery() with index() so an export can never disagree with the screen
     * it was launched from.
     */
    public function export(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid  = (int) $context['sub_institute_id'];
        $rows = $this->listQuery($request, $sid)
            ->orderBy('c.name')
            // A ceiling, so one tenant cannot pull an unbounded result set into
            // memory. Named in the response rather than silently truncating.
            ->limit(5000)
            ->get([
                'c.id', 'c.name', 'c.code', 'c.description', 'c.competency_type',
                'c.criticality', 'c.status', 'c.approve_status', 'c.framework_id',
                'c.created_by', 'c.created_at', 'c.updated_at', 'f.name as framework_name',
            ]);

        $counts = DB::table('competency_kasba_item')
            ->whereIn('competency_id', $rows->pluck('id'))
            ->selectRaw('competency_id, COUNT(*) n')
            ->groupBy('competency_id')->pluck('n', 'competency_id');

        return response()->json([
            'status'   => true,
            'message'  => 'Success',
            'data'     => $rows->map(fn ($r) => $this->shape($r, (int) ($counts[$r->id] ?? 0)))->values(),
            'truncated' => $rows->count() >= 5000,
        ]);
    }

    /**
     * POST /competency-library/competency-import
     *
     * Rows parsed in the browser. Reports per-row outcomes rather than a single
     * pass/fail: a 200-row file with three bad rows should import 197 and name
     * the three, not refuse the file.
     */
    public function import(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // Only the shape of the file is validated up front. Each ROW is checked in the loop below, so one bad row is named and the rest still import (QF26): validating
        // `rows.*.name` as required here answered 422 for the WHOLE file when a single row had no name, which is the opposite of what this method promises.
        $validator = Validator::make($request->all(), [
            'rows' => 'required|array|min:1|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()], 422);
        }

        $sid    = (int) $context['sub_institute_id'];
        $userId = (int) $context['user_id'];

        $created     = 0;
        $skipped     = 0;
        $skippedRows = [];
        $errors      = [];

        foreach ($request->input('rows') as $index => $raw) {
            // `row` counts the competencies in the file: row 1 is the first one under the header.
            $row  = $index + 1;
            $raw  = is_array($raw) ? $raw : [];
            $name = trim((string) ($raw['name'] ?? ''));
            $code = trim((string) ($raw['code'] ?? ''));
            $type = trim((string) ($raw['competency_type'] ?? ''));

            if ($name === '') {
                $errors[] = ['row' => $row, 'reason' => 'Name is required.'];
                continue;
            }
            if (mb_strlen($name) > 191) {
                $errors[] = ['row' => $row, 'name' => mb_substr($name, 0, 60) . '…', 'reason' => 'Name is longer than 191 characters.'];
                continue;
            }
            if (mb_strlen($code) > 64) {
                $errors[] = ['row' => $row, 'name' => $name, 'reason' => 'Code is longer than 64 characters.'];
                continue;
            }
            if (mb_strlen($type) > 64) {
                $errors[] = ['row' => $row, 'name' => $name, 'reason' => 'Category is longer than 64 characters.'];
                continue;
            }

            // A NAME COLLISION IS A SKIP, NOT AN ERROR. Re-importing a file that
            // overlaps one already loaded is normal, and failing the row would
            // make a partially-applied import impossible to finish.
            $exists = DB::table('competency')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();

            if ($exists) {
                $skipped++;
                // Named, not only counted (QF26): the screen has to be able to say WHICH rows were left out. A name repeated inside the file lands here too, the
                // second time, because the first copy has been inserted by then.
                $skippedRows[] = ['row' => $row, 'name' => $name, 'reason' => 'Already in the library.'];
                continue;
            }

            DB::table('competency')->insert([
                'sub_institute_id' => $sid,
                'name'             => $name,
                // `competency.code` is NOT NULL, and a spreadsheet's Code column
                // is very often blank. Generated from the name when absent —
                // the same fallback store() uses — so a valid file is not
                // rejected row by row over a column nobody filled in.
                'code'             => $code !== '' ? $code : $this->generateCode($sid, $name),
                'description'      => isset($raw['description']) && is_string($raw['description']) ? $raw['description'] : null,
                'competency_type'  => $type !== '' ? $type : null,
                // An imported competency is a draft until somebody reviews it.
                // Landing a file straight into 'active' would let a spreadsheet
                // publish to the whole organisation.
                'status'           => 'draft',
                'approve_status'   => null,
                'created_by'       => $userId,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
            $created++;
        }

        return response()->json([
            'status'  => true,
            'message' => sprintf('%d imported, %d already present%s.',
                $created, $skipped, $errors === [] ? '' : ', ' . count($errors) . ' rejected'),
            'data'    => [
                'created'      => $created,
                'skipped'      => $skipped,
                'skipped_rows' => $skippedRows,
                'errors'       => $errors,
            ],
        ]);
    }

    /**
     * POST /competency-library/competency/{id}/clone
     *
     * Copies the competency AND its KASBA items. Copying the row alone would
     * produce an empty shell that looks like a competency and measures nothing,
     * which is the opposite of what "duplicate" means to the person clicking it.
     */
    public function clone(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid    = (int) $context['sub_institute_id'];
        $userId = (int) $context['user_id'];

        $row = DB::table('competency')
            ->where('id', (int) $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->first();

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        $name = trim((string) $request->input('name', '')) ?: $this->uniqueCopyName($sid, (string) $row->name);

        $newId = DB::transaction(function () use ($row, $sid, $userId, $name) {
            $newId = (int) DB::table('competency')->insertGetId([
                'sub_institute_id' => $sid,
                'name'             => $name,
                /*
                 * A FRESH CODE, NOT THE ORIGINAL'S AND NOT NULL.
                 *
                 * Copying it would put two competencies under one organisational
                 * identifier, which is a data problem rather than a duplicate.
                 * NULL is not available either — `competency.code` is NOT NULL,
                 * and store() carries a note about that same constraint
                 * surfacing as a 500 instead of a validation message. So the
                 * clone generates one the same way a new competency does.
                 */
                'code'             => $this->generateCode($sid, $name),
                'description'      => $row->description,
                'competency_type'  => $row->competency_type,
                'criticality'      => $row->criticality,
                'framework_id'     => $row->framework_id,
                'status'           => 'draft',
                'approve_status'   => null,
                'created_by'       => $userId,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);

            $items = DB::table('competency_kasba_item')
                ->where('competency_id', $row->id)->where('sub_institute_id', $sid)
                ->get(['kasba_type', 'item_id', 'item_label', 'weight']);

            foreach ($items as $item) {
                DB::table('competency_kasba_item')->insert([
                    'competency_id'    => $newId,
                    'sub_institute_id' => $sid,
                    'kasba_type'       => $item->kasba_type,
                    'item_id'          => $item->item_id,
                    'item_label'       => $item->item_label,
                    'weight'           => $item->weight,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }

            // FO3: the ten details travel with the copy (nothing happens until the side table exists).
            CompetencyDetails::copy((int) $row->id, $newId, $sid, $userId);

            return $newId;
        });

        return response()->json([
            'status'  => true,
            'message' => 'Competency duplicated.',
            'data'    => ['id' => $newId, 'name' => $name],
        ]);
    }

    /**
     * PUT /competency-library/competency/{id}/archive
     *
     * Archive is `approve_status = 'Cancelled'`. NOT a delete: the competency stays
     * referenced by role mappings, framework items, ratings, plans and
     * certifications, and removing the row would orphan every one of them. What it
     * does mean (QF2b, see App\Support\Competency\CompetencyArchive): the pickers
     * stop OFFERING it; the gap and the engine still count it until FO11.
     *
     * EACH ARCHIVE AND EACH RESTORE LEAVES ONE AUDIT ROW (GAP24), through the
     * module's own logCompetencyActivity, and the archive row records the review
     * state the competency had (Approved, Pending, Rejected, or never submitted).
     * Archive used to overwrite that state and write nothing anywhere, so an
     * Approved competency archived by mistake came back as "Not submitted" and had
     * to go through approval again.
     *
     * A RESTORE PUTS THAT STATE BACK, read from the competency's latest archive row.
     * With no such row - it was archived before this step - it returns to NULL
     * (never submitted), exactly as before, and the answer says so. Nothing is
     * invented: only Approved, Pending or Rejected can be put back.
     *
     * NOTHING-TO-DO IS NOT AN ERROR AND WRITES NOTHING: a second archive, or a
     * restore of a competency that is not archived (which used to wipe its Approved
     * state), answers 200 with `changed: false`. The change itself is conditional on
     * the competency still being in the state this request saw, so a double click
     * cannot write two rows.
     *
     * THE AUDIT ROW NEVER FAILS THE CHANGE - and is never silent: `audit_recorded`
     * says whether it was written, and the message says so when it was not.
     */
    public function archive(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid     = (int) $context['sub_institute_id'];
        $userId  = (int) $context['user_id'];
        $restore = filter_var($request->input('restore', false), FILTER_VALIDATE_BOOLEAN);

        $row = DB::table('competency')
            ->where('id', (int) $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->first(['id', 'name', 'approve_status']);

        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Competency not found.'], 404);
        }

        // Asking for what is already so (archive an archived one, restore one that is not archived) changes nothing and logs nothing.
        if ($restore !== CompetencyArchive::isArchived($row->approve_status)) {
            return $this->archiveUnchanged((int) $row->id, $restore, $row->approve_status);
        }

        $query = DB::table('competency')->where('id', (int) $row->id)->where('sub_institute_id', $sid)->whereNull('deleted_at');
        $stamp = ['updated_by' => $userId, 'updated_at' => now()];
        $name  = (string) $row->name;

        if ($restore) {
            $trail  = CompetencyArchive::stateBeforeArchive($sid, (int) $row->id);
            $entry  = CompetencyArchive::restoreEntry($name, $trail['recorded'], $trail['state']);
            $moved  = CompetencyArchive::scopeArchived($query)->update(['approve_status' => $trail['state']] + $stamp);
            $action = CompetencyArchive::RESTORED_ACTION;
        } else {
            $before = CompetencyArchive::recordable($row->approve_status);
            $entry  = CompetencyArchive::archiveEntry($name, $before);
            $moved  = CompetencyArchive::scopeNotArchived($query)->update(['approve_status' => CompetencyArchive::MARKER] + $stamp);
            $action = CompetencyArchive::ARCHIVED_ACTION;
        }

        if ($moved === 0) {
            // Somebody changed it between the read and the write: this request changed nothing, so it logs nothing.
            return $this->archiveUnchanged((int) $row->id, $restore, DB::table('competency')->where('id', (int) $row->id)->value('approve_status'));
        }

        $recorded = $this->logArchiveTrail($sid, $userId, $action, (int) $row->id, $name, $entry);

        if ($restore) {
            return response()->json([
                'status'  => true,
                'message' => 'Competency restored. ' . $entry['sentence'] . ($recorded ? '' : ' The audit entry could not be saved.'),
                'data'    => [
                    'id'                   => (int) $row->id,
                    'approve_status'       => $trail['state'],
                    'restored_from_record' => $trail['recorded'],
                    'changed'              => true,
                    'audit_recorded'       => $recorded,
                ],
            ]);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Competency archived.' . ($recorded ? '' : ' The audit entry could not be saved, so a restore will not bring back its earlier review state.'),
            'data'    => [
                'id'                      => (int) $row->id,
                'approve_status'          => CompetencyArchive::MARKER,
                'previous_approve_status' => $before,
                'changed'                 => true,
                'audit_recorded'          => $recorded,
            ],
        ]);
    }

    /** The answer for an archive / restore that had nothing to do. */
    private function archiveUnchanged(int $id, bool $restore, $approveStatus)
    {
        return response()->json([
            'status'  => true,
            'message' => $restore ? 'This competency is not archived, so there is nothing to restore.' : 'This competency is already archived.',
            'data'    => [
                'id'             => $id,
                'approve_status' => $approveStatus !== null && $approveStatus !== '' ? (string) $approveStatus : null,
                'changed'        => false,
            ],
        ]);
    }

    /** One audit row for an archive or a restore. It must not fail the change, so a failure is reported and returned (false), never thrown. */
    private function logArchiveTrail(int $sid, int $userId, string $action, int $id, string $name, array $entry): bool
    {
        try {
            $this->logCompetencyActivity($sid, $userId, $action, $entry['description'], 'competency', $id, $name, $entry['changes']);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** "Name (copy)", then "(copy 2)" and so on — never a silent duplicate. */
    private function uniqueCopyName(int $sid, string $base): string
    {
        $candidate = $base . ' (copy)';
        $n = 2;

        while (DB::table('competency')->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($candidate)])->exists()) {
            $candidate = $base . ' (copy ' . $n . ')';
            $n++;

            if ($n > 50) {
                // Bounded rather than looping forever on a pathological library.
                return $base . ' (copy ' . uniqid() . ')';
            }
        }

        return $candidate;
    }

    /**
     * COUNT, OR 0 IF THAT TABLE IS NOT ON THIS DATABASE.
     *
     * The detail drawer summarises across eight subsystems and the two databases
     * do not carry an identical set of them. A missing table must contribute 0 to
     * a summary rather than taking the whole drawer down with a SQL error —
     * "nothing recorded" is the right answer for a subsystem that is not
     * installed. Schema::hasTable() is avoided because it throws on live
     * (MariaDB 10.1.48).
     */
    private function countIfTable(string $table, string $column, int $competencyId, int $sid): int
    {
        $exists = DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );

        if ((int) ($exists->c ?? 0) === 0) {
            return 0;
        }

        $hasTenant = DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, 'sub_institute_id']
        );

        return (int) DB::table($table)
            ->where($column, $competencyId)
            ->when((int) ($hasTenant->c ?? 0) > 0, fn ($q) => $q->where('sub_institute_id', $sid))
            ->count();
    }

    /**
     * The shape the existing screen expects, from a competency row.
     *
     * Fields with no competency equivalent are NULL, never a placeholder string.
     * Absent and empty are different answers, and a screen that shows "-" for
     * both cannot tell a user which it is looking at.
     */
    private function shape($r, int $itemCount): array
    {
        return [
            'id'              => (int) $r->id,
            'name'            => $r->name,
            'code'            => $r->code,
            'description'     => $r->description,
            // The framework is what a competency is filed under - the honest
            // equivalent of the skill taxonomy's category.
            'category'        => $r->framework_name,
            'sub_category'    => null,
            'competency_type' => $r->competency_type,
            'proficiency_level' => $r->criticality,
            'department'      => null,
            'department_id'   => null,
            /*
             * `competency.status` IS A VARCHAR, NOT A FLAG.
             *
             * This read `((int) $r->status) === 1 ? 'Active' : 'Inactive'`. The
             * column holds 'active' / 'draft' / 'published', and `(int) 'active'`
             * is 0 — so every one of the 231 competencies on dev and 232 on live
             * was labelled Inactive, which also meant isArchived() was never true
             * and the Archive/Restore toggle was permanently mislabelled.
             *
             * Passed through as stored, capitalised for display. An unrecognised
             * value shows itself rather than collapsing into a wrong label.
             */
            'status'          => $r->status !== null && $r->status !== ''
                ? ucfirst((string) $r->status)
                : null,
            /*
             * The workflow DOES exist — ApprovalController submits and reviews —
             * it was simply pointed at `s_users_skills` while this screen moved to
             * `competency`. Repointed, and this now reports what it finds.
             *
             * NULL means NEVER SUBMITTED, and stays null. It is a different fact
             * from Approved and from Pending, and none of the existing rows has
             * been through the workflow; defaulting them to either would be a
             * claim nobody made. The client renders the null case explicitly
             * rather than falling back to 'Pending'.
             */
            'approve_status'  => $r->approve_status !== null && $r->approve_status !== ''
                ? (string) $r->approve_status
                : null,
            'owner'           => null,
            'created_at'      => $r->created_at,
            'updated_at'      => $r->updated_at,
            'created_by'      => $r->created_by !== null ? (int) $r->created_by : null,
            'framework_id'    => $r->framework_id !== null ? (int) $r->framework_id : null,
            // What no skill row could carry.
            'items_count'     => $itemCount,
        ];
    }
}
