<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ManagesCompetencySettings;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesKasbaTitles;
use App\Http\Controllers\Controller;
use App\Support\Competency\FrameworkAdoption;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Read models for the Framework & Role Mapping Studio that don't belong to a
 * single CRUD resource: the five summary cards, the Framework Structure
 * category tree, and the Proficiency Scale (+ KASA behavioural indicators).
 *
 * Everything here reads EXISTING tables:
 *   - competencies / categories -> s_users_skills
 *   - job roles                 -> s_user_jobrole
 *   - role mapping coverage      -> s_user_skill_jobrole (tenant) vs s_jobrole_skills (master baseline)
 *   - proficiency scale          -> s_proficiency_levels (+ s_proficiency_{knowledge,ability,attitude,behaviour})
 *   - frameworks                 -> s_competency_frameworks
 */
class StudioController extends Controller
{
    use ResolvesCompetencyContext;
    use ResolvesKasbaTitles;
    use ManagesCompetencySettings;

    /**
     * The "Weighting Configuration" panel's scoring rules, with the defaults a
     * tenant that has never saved them gets. Keys are the allowed set: anything
     * else in the request body is ignored.
     */
    private const WEIGHTING_DEFAULTS = [
        // weighted | simple - how a competency score rolls up across categories
        'scoring_model'     => 'weighted',
        // none | half | whole - rounding applied to the rolled-up score
        'rounding'          => 'half',
        // the score a role is expected to reach, as a percentage
        'target_threshold'  => 80,
        // zero | exclude - how a competency with no mapping counts
        'unmapped_handling' => 'exclude',
        // which surfaces the category weights are applied to
        'apply_to'          => ['assessments', 'gap_analysis'],
    ];

    private const SCORING_MODELS = ['weighted', 'simple'];
    private const ROUNDING_MODES = ['none', 'half', 'whole'];
    private const UNMAPPED_MODES = ['zero', 'exclude'];
    private const APPLY_TARGETS = ['assessments', 'gap_analysis', 'role_readiness', 'development_plans'];

    /* ----------------------------------------------------------------- *
     * Weighting Configuration (scoring rules behind the category weights)
     * ----------------------------------------------------------------- */

    /** GET /competency/studio/weighting-config */
    public function weightingConfig(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Weighting configuration fetched successfully',
            'data'    => [
                'settings' => $this->competencySettings(
                    $context['sub_institute_id'],
                    'weighting',
                    self::WEIGHTING_DEFAULTS
                ),
                'options'  => [
                    'scoring_model'     => [
                        ['value' => 'weighted', 'label' => 'Weighted average', 'hint' => 'Each category contributes in proportion to its weight.'],
                        ['value' => 'simple',   'label' => 'Simple average',   'hint' => 'Every competency counts equally; weights are ignored.'],
                    ],
                    'rounding'          => [
                        ['value' => 'none',  'label' => 'No rounding'],
                        ['value' => 'half',  'label' => 'Nearest 0.5'],
                        ['value' => 'whole', 'label' => 'Nearest whole level'],
                    ],
                    'unmapped_handling' => [
                        ['value' => 'exclude', 'label' => 'Excluded', 'hint' => 'Competencies with no mapping are left out of the score.'],
                        ['value' => 'zero',    'label' => 'Counted as zero', 'hint' => 'An unmapped competency drags the score down.'],
                    ],
                    'apply_to'          => [
                        ['value' => 'assessments',       'label' => 'Assessment scoring'],
                        ['value' => 'gap_analysis',      'label' => 'Gap analysis'],
                        ['value' => 'role_readiness',    'label' => 'Role readiness / % match'],
                        ['value' => 'development_plans', 'label' => 'Development plan priorities'],
                    ],
                ],
            ],
        ]);
    }

    /** PUT /competency/studio/weighting-config */
    public function saveWeightingConfig(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'scoring_model'     => 'sometimes|required|in:' . implode(',', self::SCORING_MODELS),
            'rounding'          => 'sometimes|required|in:' . implode(',', self::ROUNDING_MODES),
            'target_threshold'  => 'sometimes|required|integer|min:0|max:100',
            'unmapped_handling' => 'sometimes|required|in:' . implode(',', self::UNMAPPED_MODES),
            'apply_to'          => 'sometimes|array',
            'apply_to.*'        => 'in:' . implode(',', self::APPLY_TARGETS),
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $before = $this->competencySettings($sid, 'weighting', self::WEIGHTING_DEFAULTS);

        $settings = $this->saveCompetencySettings(
            $sid,
            'weighting',
            $request->all(),
            self::WEIGHTING_DEFAULTS,
            $context['user_id']
        );

        $labels = [
            'scoring_model'     => 'Scoring Model',
            'rounding'          => 'Rounding',
            'target_threshold'  => 'Target Threshold',
            'unmapped_handling' => 'Unmapped Competencies',
            'apply_to'          => 'Applied To',
        ];

        $changes = [];
        foreach ($labels as $key => $label) {
            $old = is_array($before[$key]) ? implode(', ', $before[$key]) : $before[$key];
            $new = is_array($settings[$key]) ? implode(', ', $settings[$key]) : $settings[$key];
            if ((string) $old !== (string) $new) {
                $changes[] = ['field' => $key, 'label' => $label, 'old' => $old, 'new' => $new];
            }
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_weighting_config',
            'Updated the competency scoring configuration',
            'framework_weight',
            null,
            'Weighting Configuration',
            $changes
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Weighting configuration saved successfully',
            'data'    => ['settings' => $settings],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Remediation (capability-gap -> auto-assignment) governance settings
     * ----------------------------------------------------------------- */

    /**
     * GET /competency/studio/remediation-config
     *
     * Reads the same `s_competency_settings` scope (`remediation`) and the
     * same defaults `App\Services\Competency\RemediationDueDate` resolves
     * against for a tenant that has never saved them - the due-date tier a
     * gap-driven assignment falls through to when neither the course nor the
     * requirement has its own override. One row here, not a new table: this
     * module's settings store already exists for exactly this shape of panel.
     */
    public function remediationConfig(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Remediation configuration fetched successfully',
            'data'    => [
                'settings' => $this->competencySettings(
                    $context['sub_institute_id'],
                    'remediation',
                    \App\Services\Competency\RemediationDueDate::SETTINGS_DEFAULTS
                ),
            ],
        ]);
    }

    /** PUT /competency/studio/remediation-config */
    public function saveRemediationConfig(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'due_days_mandatory'               => 'sometimes|required|integer|min:1|max:365',
            'due_days_optional'                => 'sometimes|required|integer|min:1|max:365',
            'auto_assign_enabled'               => 'sometimes|required|boolean',
            'suggest_course_creation_enabled'   => 'sometimes|required|boolean',
            'reflag_cooldown_days'              => 'sometimes|required|integer|min:1|max:365',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $defaults = \App\Services\Competency\RemediationDueDate::SETTINGS_DEFAULTS;
        $before = $this->competencySettings($sid, 'remediation', $defaults);

        $settings = $this->saveCompetencySettings(
            $sid,
            'remediation',
            $request->all(),
            $defaults,
            $context['user_id']
        );

        $labels = [
            'due_days_mandatory'             => 'Mandatory Course Due Days',
            'due_days_optional'              => 'Optional Course Due Days',
            'auto_assign_enabled'            => 'Auto-Assign Enabled',
            'suggest_course_creation_enabled' => 'Suggest Course Creation',
            'reflag_cooldown_days'           => 'Re-Flag Cooldown Days',
        ];

        $changes = $this->diffChanges($before, $settings, $labels);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_remediation_config',
            'Updated the capability-gap remediation settings',
            'competency_settings',
            null,
            'Remediation Configuration',
            $changes
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Remediation configuration saved successfully',
            'data'    => ['settings' => $settings],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Summary cards + mapping-coverage donut
     * ----------------------------------------------------------------- */
    public function summary(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // Active framework (most recently touched 'active' one).
        $activeFramework = DB::table('s_competency_frameworks')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        /*
         * FROM `competency`, the table the Library owns — not `s_users_skills`.
         *
         * The old comment ("a competency == an approved skill in the catalog")
         * described the world before the Competency Library moved tables. It left
         * this counting 124 for tenant 6 while the Library listed 22. See
         * CommandCenterService::competenciesCount(), which had the identical bug
         * and is fixed the same way.
         */
        $totalCompetencies = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->count();

        // Roles + mapping coverage (distinct jobrole names, internally consistent).
        $allRoles = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('jobrole')
            ->where('jobrole', '!=', '')
            ->distinct()
            ->pluck('jobrole')
            ->all();
        $totalRoles = count($allRoles);

        // Tenant per-role distinct skill counts (actual mapping).
        $tenantCounts = DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('jobrole')
            ->select('jobrole', DB::raw('COUNT(DISTINCT skill) as c'))
            ->groupBy('jobrole')
            ->pluck('c', 'jobrole')
            ->all();

        // Master baseline distinct skill counts per role (recommended set).
        $masterCounts = DB::table('s_jobrole_skills')
            ->whereIn('jobrole', $totalRoles > 0 ? $allRoles : ['\0__none__'])
            ->select('jobrole', DB::raw('COUNT(DISTINCT skill) as c'))
            ->groupBy('jobrole')
            ->pluck('c', 'jobrole')
            ->all();

        $fully = 0;
        $partial = 0;
        $notMapped = 0;
        foreach ($allRoles as $role) {
            $actual = (int) ($tenantCounts[$role] ?? 0);
            $expected = (int) ($masterCounts[$role] ?? 0);

            if ($actual === 0) {
                $notMapped++;
            } elseif ($expected > 0 && $actual < $expected) {
                $partial++;
            } else {
                $fully++;
            }
        }
        $rolesMapped = $fully + $partial;
        $coverage = $totalRoles > 0 ? (int) round(($rolesMapped / $totalRoles) * 100) : 0;

        $pct = fn ($n) => $totalRoles > 0 ? (int) round(($n / $totalRoles) * 100) : 0;

        return response()->json([
            'status'  => 1,
            'message' => 'Studio summary fetched successfully',
            'data'    => [
                'active_framework' => $activeFramework ? [
                    'id'      => (int) $activeFramework->id,
                    'name'    => $activeFramework->name,
                    'status'  => $activeFramework->status,
                    'version' => $activeFramework->version,
                ] : null,
                'total_competencies' => $totalCompetencies,
                'roles_mapped'       => $rolesMapped,
                'total_roles'        => $totalRoles,
                'coverage_percent'   => $coverage,
                // Last published: the active framework's timestamp, else the most
                // recently touched framework of any status (so it's never blank
                // when frameworks exist).
                'last_published'     => $this->lastPublished($sid, $activeFramework),
                'mapping_summary' => [
                    'total_roles'     => $totalRoles,
                    'fully_mapped'    => $fully,
                    'partially_mapped'=> $partial,
                    'not_mapped'      => $notMapped,
                    'fully_pct'       => $pct($fully),
                    'partial_pct'     => $pct($partial),
                    'not_pct'         => $pct($notMapped),
                ],
            ],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Framework Structure — category tree from the skill catalog
     * ----------------------------------------------------------------- */
    public function frameworkStructure(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $search = $this->activeFilter($request->input('search'));

        /*
         * FRAMEWORK -> COMPETENCY -> KASBA BUNDLE.
         *
         * This method used to return a SKILL CATEGORY tree read from
         * `s_users_skills`, which is why a screen called Competency Framework
         * showed the skill taxonomy and why framework, competency and KASBA felt
         * impossible to tell apart. The competency table was never consulted.
         *
         * Three flat queries assembled in PHP rather than one nested join: the
         * populations are small (33 frameworks, 227 competencies, 269 bundle
         * items on live) and a three-level join returns the framework row once
         * per leaf, which is more rows to ship and more shape to unpick than the
         * tree it is meant to produce.
         */

        $frameworks = DB::table('s_competency_frameworks')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'version', 'department_id', 'jobrole_id', 'jobrole']);

        /*
         * ⚠ TWO LINKS EXIST BETWEEN A COMPETENCY AND A FRAMEWORK, AND THEY HAVE
         * NEVER ONCE AGREED.
         *
         *     competency.framework_id            18 competencies (live)
         *     s_competency_framework_items      155 rows
         *     rows where the two agree            0
         *
         * Measured on both databases. Not "mostly disagree" - ZERO overlap. They
         * are two parallel systems that have never described the same competency,
         * which is a broken link of the same family as the varchar/tinyint target
         * fixed in 2026_08_24_100000.
         *
         * WHICH ONE IS THE FILING: `competency.framework_id`. It is the column
         * the Competency Library form writes (the Framework picker added in
         * Phase 1), it is a real foreign key, and it expresses the rule that a
         * competency belongs to exactly ONE framework - which a join table
         * cannot enforce.
         *
         * `s_competency_framework_items` keeps a narrower job: the framework's
         * DEFAULT TARGET LEVEL for a competency. Its rows are read here as a
         * lookup, never as the filing, and any row that does not correspond to a
         * competency's actual filing is REPORTED rather than silently honoured.
         */
        $competencies = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('framework_id')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'framework_id']);

        $targetRows = DB::table('s_competency_framework_items')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            // TINYINT since 2026_08_24_100000. It was varchar 'Level 3', which
            // could never be compared with a role's integer target.
            ->get(['framework_id', 'competency_id', 'required_proficiency']);

        $targetBy = [];
        foreach ($targetRows as $t) {
            $targetBy[(int) $t->framework_id . ':' . (int) $t->competency_id] = $t->required_proficiency;
        }

        // Shaped like the old $items so the assembly below is unchanged.
        $items = $competencies->map(function ($c) use ($targetBy) {
            $key = (int) $c->framework_id . ':' . (int) $c->id;

            return (object) [
                'framework_id'         => $c->framework_id,
                'competency_id'        => $c->id,
                'required_proficiency' => $targetBy[$key] ?? null,
                'competency_name'      => $c->name,
                'competency_code'      => $c->code,
            ];
        });

        $kasba = collect();
        if ($items->isNotEmpty()) {
            $kasba = DB::table('competency_kasba_item')
                ->where('sub_institute_id', $sid)
                ->whereIn('competency_id', $items->pluck('competency_id')->unique()->all())
                ->get(['competency_id', 'kasba_type', 'item_id', 'item_label', 'weight']);

            // THE SHARED RESOLVER, not a second copy - see ResolvesKasbaTitles.
            $kasba = $this->attachKasbaTitles($kasba, (int) $sid);
        }

        $bundleByCompetency = [];
        foreach ($kasba as $k) {
            $bundleByCompetency[(int) $k->competency_id][] = [
                'kasba_type'    => $k->kasba_type,
                'item_id'       => $k->item_id !== null ? (int) $k->item_id : null,
                'title'         => $k->title,
                'title_missing' => $k->title_missing,
                'weight'        => (float) $k->weight,
            ];
        }

        $competenciesByFramework = [];
        foreach ($items as $row) {
            $competenciesByFramework[(int) $row->framework_id][] = [
                'competency_id'   => (int) $row->competency_id,
                'name'            => $row->competency_name,
                'code'            => $row->competency_code,
                // The framework DEFAULT. A role may override it; the effective
                // target is `role override ?? this`.
                'framework_target' => $row->required_proficiency !== null
                    ? (int) $row->required_proficiency
                    : null,
                'items'           => $bundleByCompetency[(int) $row->competency_id] ?? [],
            ];
        }

        $matches = function (string $haystack) use ($search): bool {
            return !$search || stripos($haystack, $search) !== false;
        };

        $tree = [];
        $index = 0;
        foreach ($frameworks as $f) {
            $own = $competenciesByFramework[(int) $f->id] ?? [];

            // A framework survives the search if it matches, or if any
            // competency inside it does - searching for a competency should
            // show you where it lives, not hide it.
            if ($search) {
                $childMatch = collect($own)->contains(fn ($c) => $matches((string) $c['name']));
                if (!$matches((string) $f->name) && !$childMatch) {
                    continue;
                }
            }

            $index++;
            $tree[] = [
                'index'         => $index,
                'framework_id'  => (int) $f->id,
                'name'          => $f->name,
                'status'        => $f->status,
                'version'       => $f->version,
                'department_id' => $f->department_id !== null ? (int) $f->department_id : null,
                'jobrole_id'    => $f->jobrole_id !== null ? (int) $f->jobrole_id : null,
                'jobrole'       => $f->jobrole,
                'count'         => count($own),
                'competencies'  => $own,
            ];
        }

        /*
         * COMPETENCIES BELONGING TO NO FRAMEWORK ARE REPORTED, NOT HIDDEN.
         *
         * On live, tenant 1 holds 199 competencies with no `framework_id` -
         * damage from the period when the create form sent a skill `category`
         * that the backend correctly discarded. A structure view that silently
         * omitted them would show an author a tidy tree and no hint that most of
         * their library is missing from it.
         */
        $unfiled = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNull('framework_id')
            ->when($search !== null && $search !== '', fn ($q) => $q->where('name', 'like', '%' . $search . '%'))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return response()->json([
            'status'  => 1,
            'message' => 'Framework structure fetched successfully',
            'data'    => $tree,
            'meta'    => [
                'frameworks'    => count($tree),
                'competencies'  => $items->count(),
                'unfiled_count' => $unfiled->count(),
                'unfiled'       => $unfiled,
                /*
                 * Target rows that describe a (framework, competency) pairing
                 * the competency itself does not claim. Currently that is EVERY
                 * row - the two links have zero overlap - so this number is the
                 * size of the disagreement, and it belongs on screen rather than
                 * in a comment.
                 */
                'orphan_targets' => $targetRows
                    ->reject(function ($t) use ($competencies) {
                        return $competencies->contains(
                            fn ($c) => (int) $c->id === (int) $t->competency_id
                                && (int) $c->framework_id === (int) $t->framework_id
                        );
                    })
                    ->count(),
            ],
        ]);
    }

    /**
     * THE REQUIREMENTS GRID — competencies × job roles, every axis an id.
     *
     * ── WHAT THIS REPLACES ──────────────────────────────────────────────────
     *
     * `RoleMappingController::matrix` reads `s_users_skills` for its rows and
     * `s_user_skill_jobrole` for its cells, and BOTH are keyed by NAME. It is a
     * skill grid wearing the Competency Framework label, which is why the Role
     * Mapping Matrix never showed competencies and why its roles were neither
     * department-scoped nor stable across a rename.
     *
     * That endpoint is deliberately left alone: existing tenants hold 84,380
     * rows behind it and it still serves export. Only the TAB moves here.
     *
     * ── THE MERGE, VISIBLE IN EVERY CELL ────────────────────────────────────
     *
     * `level` is the EFFECTIVE target and `source` says where it came from:
     *
     *   'role'      the role's own row in jobrole_competency_map - a decision
     *               somebody made about this role
     *   'framework' inherited from the framework's default for that competency
     *
     * Without `source`, an inherited default renders identically to a chosen
     * value, and an author cannot tell what they have actually decided. That
     * distinction IS the merge you asked for.
     *
     * ── INHERITANCE IS NARROW ON PURPOSE ────────────────────────────────────
     *
     * A framework default reaches a role ONLY where the framework names that
     * role (`s_competency_frameworks.jobrole_id`, the id link added in Phase 1).
     * Letting every role inherit every framework's defaults would fill the grid
     * with requirements nobody set and quietly inflate every gap report.
     *
     * ── WRITES DO NOT LIVE HERE ─────────────────────────────────────────────
     *
     * Cells are saved through the existing guarded `POST /competency/role-map`.
     * One table, one writer - the rule Phase 1 established when it made the old
     * matrix read-only.
     */
    public function requirementsMatrix(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $department  = $this->activeFilter($request->input('department'));
        $frameworkId = $request->filled('framework_id') ? (int) $request->input('framework_id') : null;

        /* ---- Columns: job roles, BY ID, scoped to a department ---------- */
        $roleQuery = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('jobrole')
            ->where('jobrole', '!=', '');

        if ($department !== null) {
            $roleQuery->where('department', $department);
        }

        $explicit = array_values(array_filter(array_map('intval', (array) $request->input('jobrole_ids', []))));
        if ($explicit !== []) {
            $roleQuery->whereIn('id', $explicit);
        }

        // A grid is read across, so the column count is bounded by what a person
        // can actually scan rather than by what the tenant happens to hold.
        $roles = $roleQuery->orderBy('jobrole')->limit(40)->get(['id', 'jobrole', 'department']);
        $roleTotal = (clone $roleQuery)->count();

        /* ---- Rows: competencies, from the competency table -------------- */
        $compQuery = DB::table('competency as c')
            ->leftJoin('s_competency_frameworks as f', 'f.id', '=', 'c.framework_id')
            ->where('c.sub_institute_id', $sid)
            ->whereNull('c.deleted_at');

        // QF2b: an archived competency is not offered as a NEW row - but one a role already requires must stay a visible, editable row, or its requirement would become invisible.
        $compQuery->where(function ($w) use ($sid) {
            \App\Support\Competency\CompetencyArchive::scopeNotArchived($w, 'c.approve_status');
            $w->orWhereIn('c.id', DB::table('jobrole_competency_map')->where('sub_institute_id', $sid)->select('competency_id'));
        });

        if ($frameworkId !== null) {
            $compQuery->where('c.framework_id', $frameworkId);
        }

        $competencies = $compQuery
            ->orderBy('c.name')
            ->limit(300)
            ->get(['c.id', 'c.name', 'c.code', 'c.framework_id', 'f.name as framework_name', 'f.jobrole_id as framework_jobrole_id']);

        /* ---- Framework defaults, keyed (framework, competency) ---------- */
        $defaults = [];
        foreach (
            DB::table('s_competency_framework_items')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->get(['framework_id', 'competency_id', 'required_proficiency']) as $d
        ) {
            $defaults[(int) $d->framework_id . ':' . (int) $d->competency_id] = $d->required_proficiency;
        }

        /* ---- Cells: the role's own requirements come first -------------- */
        $cells = [];
        if ($roles->isNotEmpty() && $competencies->isNotEmpty()) {
            $rows = DB::table('jobrole_competency_map')
                ->where('sub_institute_id', $sid)
                ->whereIn('jobrole_id', $roles->pluck('id')->all())
                ->whereIn('competency_id', $competencies->pluck('id')->all())
                ->get(['id', 'jobrole_id', 'competency_id', 'required_proficiency', 'is_mandatory']);

            foreach ($rows as $r) {
                $cells[(int) $r->jobrole_id][(int) $r->competency_id] = [
                    'id'           => (int) $r->id,
                    'level'        => $r->required_proficiency !== null ? (int) $r->required_proficiency : null,
                    'is_mandatory' => (bool) $r->is_mandatory,
                    'source'       => 'role',
                ];
            }
        }

        /* ---- Then inherit, only where the framework names the role ------ */
        $inherited = 0;
        foreach ($roles as $role) {
            foreach ($competencies as $c) {
                if (isset($cells[(int) $role->id][(int) $c->id])) {
                    continue;                       // an explicit decision wins
                }
                if ((int) ($c->framework_jobrole_id ?? 0) !== (int) $role->id) {
                    continue;                       // this framework is not this role's
                }

                $level = $defaults[(int) $c->framework_id . ':' . (int) $c->id] ?? null;
                if ($level === null) {
                    continue;                       // no default to inherit
                }

                $cells[(int) $role->id][(int) $c->id] = [
                    'id'           => null,         // nothing persisted yet
                    'level'        => (int) $level,
                    'is_mandatory' => false,
                    'source'       => 'framework',
                ];
                $inherited++;
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Requirements matrix fetched successfully',
            'data'    => [
                'department'   => $department,
                'framework_id' => $frameworkId,
                'roles'        => $roles,
                'competencies' => $competencies,
                'cells'        => $cells,
            ],
            'meta'    => [
                'role_total'    => $roleTotal,
                'roles_shown'   => $roles->count(),
                // Reported rather than silently truncated: a grid that quietly
                // drops columns reads as "this role has no requirements".
                'roles_truncated' => $roleTotal > $roles->count(),
                'competencies'  => $competencies->count(),
                'inherited_cells' => $inherited,
            ],
        ]);
    }

    /**
     * RECONCILIATION — the broken links between frameworks and roles, named.
     *
     * Every list here returns ROWS, not a count: a number tells you something is wrong, a list tells you what to fix.
     *
     * FO9 (DEC3 = A, 7 Dec 2026): THE LISTS NOW READ ONE MEMBERSHIP SOURCE. `competency.framework_id` (the filing the Competency Library writes) IS membership;
     * `s_competency_framework_items` only carries the optional DEFAULT LEVEL of a member. Before this step the first three lists read the target rows as if they were
     * membership, and no screen could create a target row, so "no framework" could never be cleared (17 rows on tenant 6). The rules live in
     * App\Support\Competency\FrameworkAdoption (pure, tested); this method only loads one organisation's rows and hands them over.
     *
     *   1. NOT_APPLIED     a member of the framework tied to a role that the role does not require - adopt the framework for that role (it adds the ones with a default level)
     *   2. NO_FRAMEWORK    a requirement whose competency is filed under no framework (`reason`: not_filed / framework_missing / competency_missing)
     *   3. CONTRADICTS     the role's level differs from the member's DEFAULT level - legitimate as an override, but it should be a choice somebody made
     *   4. ORPHAN_TARGET   a target row for a (framework, competency) pairing the competency itself does not claim (unchanged)
     *
     * A framework that is archived expects nothing, and an archived or deleted competency is never expected: they are left out of 1 and 3.
     * The lists are never cut here; the screen pages them ("Showing 50 of 2,251") and `meta` carries the whole counts.
     */
    public function reconciliation(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $frameworks = DB::table('s_competency_frameworks')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'status', 'jobrole_id']);

        $roleNames = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->pluck('jobrole', 'id')
            ->all();

        // this organisation's own competencies only: a competency of another organisation that was filed under one of these frameworks by mistake is not a member
        $competencies = DB::table('competency')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'framework_id', 'approve_status']);

        $items = DB::table('s_competency_framework_items')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->get(['framework_id', 'competency_id', 'required_proficiency']);

        $requirements = DB::table('jobrole_competency_map')
            ->where('sub_institute_id', $sid)
            ->get(['id', 'jobrole_id', 'competency_id', 'required_proficiency']);

        $lists = FrameworkAdoption::reconcile($frameworks, $competencies, $items, $requirements, $roleNames);

        return response()->json([
            'status'  => 1,
            'message' => 'Reconciliation fetched successfully',
            'data'    => $lists,
            'meta'    => [
                'not_applied'    => count($lists['not_applied']),
                'no_framework'   => count($lists['no_framework']),
                'contradicts'    => count($lists['contradicts']),
                'orphan_targets' => count($lists['orphan_targets']),
                // how many of the "not applied" rows a framework gave a default level for: those are the ones adopting the framework can add
                'not_applied_with_default' => count(array_filter($lists['not_applied'], fn ($r) => $r['framework_target'] !== null)),
                'source'         => 'competency.framework_id',
                'clean'          => $lists['not_applied'] === [] && $lists['no_framework'] === [] && $lists['contradicts'] === [] && $lists['orphan_targets'] === [],
            ],
        ]);
    }

    /* ----------------------------------------------------------------- *
     * Proficiency scale + KASA behavioural indicators
     * ----------------------------------------------------------------- */
    public function proficiencyScale(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // Tenant-global scale (skill_id NULL). Fall back to any tenant rows.
        $levelQuery = DB::table('s_proficiency_levels')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $levels = (clone $levelQuery)->whereNull('skill_id')
            ->orderByRaw('CAST(proficiency_type AS UNSIGNED)')
            ->get();

        if ($levels->isEmpty()) {
            $levels = $levelQuery->orderByRaw('CAST(proficiency_type AS UNSIGNED)')->get();
        }

        $scale = $levels->map(fn ($row) => [
            'id'          => (int) $row->id,
            'level'       => (int) $row->proficiency_type,
            'label'       => $row->proficiency_level,      // "Level 3"
            'name'        => $row->type_description,        // "Applied Expertise"
            'description' => $row->description,
        ])->values()->all();

        // KASA descriptors (one small read per dimension).
        $kasa = [];
        foreach ([
            'knowledge' => 's_proficiency_knowledge',
            'ability'   => 's_proficiency_ability',
            'attitude'  => 's_proficiency_attitude',
            'behaviour' => 's_proficiency_behaviour',
        ] as $key => $table) {
            $rows = DB::table($table)
                ->where('sub_institute_id', $sid)
                ->orderByRaw('CAST(level AS UNSIGNED)')
                ->get(['level', 'descriptor', 'indicators']);

            $kasa[$key] = $rows->map(fn ($r) => [
                'level'      => (int) $r->level,
                'descriptor' => $r->descriptor,
                'indicators' => $r->indicators,
            ])->values()->all();
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Proficiency scale fetched successfully',
            'data'    => [
                'levels' => $scale,
                'kasa'   => $kasa,
            ],
        ]);
    }

    /** Add a level to the tenant-global proficiency scale. */
    public function storeLevel(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:191',
            'description' => 'nullable|string',
            'level'       => 'nullable|integer|min:1|max:20',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $next = $request->input('level');
        if (!$next) {
            $max = DB::table('s_proficiency_levels')
                ->where('sub_institute_id', $sid)
                ->whereNull('skill_id')
                ->whereNull('deleted_at')
                ->max(DB::raw('CAST(proficiency_type AS UNSIGNED)'));
            $next = (int) $max + 1;
        }

        $id = DB::table('s_proficiency_levels')->insertGetId([
            'skill_id'          => null,
            'proficiency_level' => 'Level ' . $next,
            'proficiency_type'  => (string) $next,
            'type_description'  => $request->input('name'),
            'description'       => $request->input('description'),
            'sub_institute_id'  => $sid,
            'created_by'        => $context['user_id'],
            'updated_by'        => $context['user_id'],
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'created_proficiency_level',
            'Added proficiency level ' . $next . ' "' . $request->input('name') . '"',
            'proficiency_level',
            $id,
            $request->input('name')
        );

        return response()->json(['status' => 1, 'message' => 'Level added successfully', 'data' => ['id' => $id]], 201);
    }

    /** Edit a proficiency level's name / description / label. */
    public function updateLevel(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'name'        => 'required|string|max:191',
            'description' => 'nullable|string',
            'label'       => 'nullable|string|max:191',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $existing = DB::table('s_proficiency_levels')
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Level not found'], 404);
        }

        $update = [
            'type_description' => $request->input('name'),
            'description'      => $request->input('description'),
        ];
        if ($request->filled('label')) {
            $update['proficiency_level'] = $request->input('label');
        }

        DB::table('s_proficiency_levels')->where('id', $id)->update($update + [
            'updated_by'       => $context['user_id'],
            'updated_at'       => now(),
        ]);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_proficiency_level',
            'Updated proficiency level "' . $request->input('name') . '"',
            'proficiency_level',
            (int) $id,
            $request->input('name'),
            $this->diffChanges($existing, $update, [
                'type_description'  => 'Level Name',
                'description'       => 'Description',
                'proficiency_level' => 'Level Label',
            ])
        );

        return response()->json(['status' => 1, 'message' => 'Level updated successfully']);
    }

    /** Soft-delete a proficiency level. */
    public function deleteLevel(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $existing = DB::table('s_proficiency_levels')
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Level not found'], 404);
        }

        DB::table('s_proficiency_levels')->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $levelName = $existing->type_description ?: $existing->proficiency_level;

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'deleted_proficiency_level',
            'Deleted proficiency level "' . $levelName . '"',
            'proficiency_level',
            (int) $id,
            $levelName
        );

        return response()->json(['status' => 1, 'message' => 'Level deleted successfully']);
    }

    /** Formatted last-published date: active framework, else latest of any status. */
    private function lastPublished(int $sid, $activeFramework): ?string
    {
        $latest = $activeFramework ?: DB::table('s_competency_frameworks')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        return $latest && $latest->updated_at
            ? Carbon::parse($latest->updated_at)->format('M j, Y')
            : null;
    }

    /* ----------------------------------------------------------------- *
     * Default category weighting profile (framework_id = null).
     * The Weighting & Configuration tab edits this tenant-wide profile;
     * per-framework overrides live on FrameworkController::weights.
     * ----------------------------------------------------------------- */
    public function weights(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $categories = DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('approve_status', 'Approved')
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->select('category', DB::raw('COUNT(*) as c'))
            ->groupBy('category')
            ->orderByDesc('c')
            ->pluck('category')
            ->all();

        $saved = DB::table('s_competency_framework_weights')
            ->where('sub_institute_id', $sid)
            ->whereNull('framework_id')
            ->whereNull('deleted_at')
            ->pluck('weight', 'category')
            ->all();

        $rows = [];
        foreach ($categories as $category) {
            $rows[] = [
                'category' => $category,
                'weight'   => isset($saved[$category]) ? (float) $saved[$category] : 0.0,
            ];
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Weighting fetched successfully',
            'data'    => $rows,
        ]);
    }

    public function saveWeights(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'weights'            => 'required|array',
            'weights.*.category' => 'required|string|max:191',
            'weights.*.weight'   => 'required|numeric|min:0|max:100',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // Each category that actually moved becomes one line of the audit
        // entry's Change Summary, so a re-weighting reads as a single event.
        $changes = [];

        foreach ($request->input('weights') as $row) {
            $category = $row['category'];
            $weight = (float) $row['weight'];

            $existing = DB::table('s_competency_framework_weights')
                ->where('sub_institute_id', $sid)
                ->whereNull('framework_id')
                ->where('category', $category)
                ->whereNull('deleted_at')
                ->first();

            if ($existing) {
                if ((float) $existing->weight !== $weight) {
                    $changes[] = [
                        'field' => 'weight:' . $category,
                        'label' => $category . ' Weight',
                        'old'   => $existing->weight . '%',
                        'new'   => $weight . '%',
                    ];
                }

                DB::table('s_competency_framework_weights')->where('id', $existing->id)->update([
                    'weight'     => $weight,
                    'updated_by' => $context['user_id'],
                    'updated_at' => now(),
                ]);
            } else {
                $changes[] = [
                    'field' => 'weight:' . $category,
                    'label' => $category . ' Weight',
                    'old'   => null,
                    'new'   => $weight . '%',
                ];

                DB::table('s_competency_framework_weights')->insert([
                    'sub_institute_id' => $sid,
                    'framework_id'     => null,
                    'category'         => $category,
                    'weight'           => $weight,
                    'created_by'       => $context['user_id'],
                    'updated_by'       => $context['user_id'],
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_framework_weights',
            'Updated the tenant default competency weighting profile',
            'framework_weight',
            null,
            'Default Weighting Profile',
            $changes
        );

        return response()->json(['status' => 1, 'message' => 'Weighting saved successfully']);
    }
}
