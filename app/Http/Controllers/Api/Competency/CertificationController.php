<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
use App\Support\Competency\CompetencyNames;
use App\Services\Competency\CredentialWindows;
use App\Services\Documents\Federation\CompetencyEvidenceIndexer;
use App\Support\Competency\CertificationCompliance;
use App\Support\Competency\CredentialCertificate;
use App\Support\Competency\CredentialDocuments;
use App\Support\Competency\CredentialPlacement;
use App\Support\Competency\MyCredential;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Certifications (s_competency_certifications) for the Certification &
 * Compliance Center.
 *
 * index/store/destroy already backed the Command Center's "Add Certification"
 * quick action and its Certifications tile; the compliance center additionally
 * needs KPI metrics, filter options, a single credential's detail, edit /
 * verify / revoke, bulk actions, export, the requirement + compliance view
 * behind a credential, its documents (stored on the shared evidence table) and
 * its history.
 *
 * All of it is additive - index() keeps the same route and the same
 * {status,message,data,pagination} envelope and only widens the row shape and
 * the accepted filters, so existing consumers keep reading what they read
 * before.
 */
class CertificationController extends Controller
{
    use \App\Http\Controllers\Concerns\ResolvesJobRoleId;

    use ResolvesCompetencyContext;

    private const TABLE = 's_competency_certifications';
    private const REQUIREMENTS = 's_competency_certification_requirements';
    private const EVIDENCE = 's_competency_evidence';

    /** Raw DB status -> the label the screen renders. */
    private const STATUS_LABELS = CertificationCompliance::STATUS_LABELS;

    private const SORTABLE = [
        'name'         => 'name',
        'status'       => 'status',
        'issued_date'  => 'issued_date',
        'expiry_date'  => 'expiry_date',
        'created_at'   => 'created_at',
    ];

    /**
     * Columns worth reporting in the Audit Center's Change Summary, with the
     * label that card shows. Bookkeeping columns (updated_by/_at, verified_by/_at)
     * are deliberately absent - they change on every edit and would bury the
     * change the reader is actually looking for.
     */
    private const CHANGE_LABELS = [
        'name'                => 'Certification Name',
        'user_id'             => 'Holder',
        'competency_id'       => 'Linked Competency',
        'requirement_id'      => 'Requirement',
        'issuing_body'        => 'Issuing Body',
        'certification_type'  => 'Certification Type',
        'credential_id'       => 'Credential ID',
        'department_id'       => 'Department',
        'jobrole'             => 'Job Role',
        'status'              => 'Status',
        'verification_status' => 'Verification Status',
        'issued_date'         => 'Issued Date',
        'expiry_date'         => 'Expiry Date',
        'notes'               => 'Notes',
    ];

    /* ================================================================== *
     * List
     * ================================================================== */

    /**
     * GET /competency/certifications
     *
     * Filters: status, search (name / credential id / employee name),
     *          compliance=compliant|expiring|non_compliant,
     *          expiry_window=30|60|90|expired, department_id, jobrole,
     *          certification_type, issuing_body, verification_status,
     *          user_id_filter (the "My Certifications" tab),
     *          issued_from, issued_to, expiry_from, expiry_to
     * Sort:    sort=name|status|issued_date|expiry_date|created_at, direction=asc|desc
     */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $perPage = min(max((int) $request->input('per_page', 15), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $query = $this->filteredQuery($request, $sid);
        $total = (clone $query)->count();

        $sortKey = (string) $request->input('sort', 'created_at');
        $column = self::SORTABLE[$sortKey] ?? 'id';
        $direction = strtolower((string) $request->input('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $rows = $query->orderBy($column, $direction)->orderByDesc('id')
            ->forPage($page, $perPage)->get();

        return response()->json([
            'status'     => 1,
            'message'    => 'Certifications fetched successfully',
            'data'       => $this->decorateRows($rows, $sid),
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
        ]);
    }

    /**
     * GET /competency/certifications/export
     *
     * Every row matching the current filters, uncapped, for the header's Export
     * button (the CSV itself is assembled client side so no new dependency is
     * needed). Hard limit of 5000 rows keeps a runaway export bounded.
     */
    public function export(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $rows = $this->filteredQuery($request, $sid)->orderByDesc('id')->limit(5000)->get();

        return response()->json([
            'status'  => 1,
            'message' => 'Certifications exported successfully',
            'data'    => $this->decorateRows($rows, $sid),
        ]);
    }

    /**
     * GET /competency/certifications/metrics
     *
     * The screen's five KPI cards.
     */
    public function metrics(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $base = fn () => DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $today = now()->toDateString();
        $windowDays = $this->windowDays($sid);
        $window = now()->addDays($windowDays)->toDateString();

        $total = (clone $base())->count();

        // Expiring soon: still live, expiry inside the window.
        $expiringSoon = (clone $base())
            ->whereNotIn('status', ['revoked', 'expired'])
            ->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $window])
            ->count();

        // Expired: flagged expired, or the date has simply passed.
        $expired = (clone $base())
            ->where('status', '!=', 'revoked')
            ->where(function ($q) use ($today) {
                $q->where('status', 'expired')
                    ->orWhere(function ($inner) use ($today) {
                        $inner->whereNotNull('expiry_date')->where('expiry_date', '<', $today);
                    });
            })
            ->count();

        $pendingVerification = (clone $base())->where('verification_status', 'pending')->count();

        $compliance = $this->employeeCompliance($sid);

        return response()->json([
            'status'  => 1,
            'message' => 'Certification metrics fetched successfully',
            'data'    => [
                'total'                  => $total,
                'compliant_employees'    => $compliance['compliant'],
                'employees_evaluated'    => $compliance['universe'],
                'compliant_percent'      => $compliance['percent'],
                'expiring_soon'          => $expiringSoon,
                'expiring_window_days'   => $windowDays,
                'expired'                => $expired,
                'pending_verification'   => $pendingVerification,
                'revoked'                => (clone $base())->where('status', 'revoked')->count(),
                'verified'               => (clone $base())->where('verification_status', 'verified')->count(),
                'requirements'           => DB::table(self::REQUIREMENTS)
                    ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                    ->where('status', 'active')->count(),
            ],
        ]);
    }

    /**
     * GET /competency/certifications/filters
     *
     * Options for the Department / Certification Type / Issuing Body selects.
     * Only values that actually occur in this tenant's data, so a filter can
     * never produce an empty result set.
     */
    public function filters(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $base = fn () => DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at');

        $departmentIds = (clone $base())->whereNotNull('department_id')
            ->distinct()->pluck('department_id')->all();

        $departments = [];
        if ($departmentIds) {
            $names = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)
                ->whereIn('department_id', $departmentIds)
                ->whereNull('deleted_at')
                ->pluck('department', 'department_id')
                ->all();

            foreach ($departmentIds as $id) {
                $departments[] = [
                    'value' => (string) $id,
                    'label' => $names[$id] ?? ('Department ' . $id),
                ];
            }
            usort($departments, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
        }

        $simpleList = function (string $column) use ($base) {
            $values = (clone $base())->whereNotNull($column)->where($column, '!=', '')
                ->distinct()->orderBy($column)->pluck($column)->all();

            return array_map(fn ($v) => ['value' => (string) $v, 'label' => (string) $v], $values);
        };

        return response()->json([
            'status'  => 1,
            'message' => 'Certification filters fetched successfully',
            'data'    => [
                'departments'         => $departments,
                'certification_types' => $simpleList('certification_type'),
                'issuing_bodies'      => $simpleList('issuing_body'),
                'jobroles'            => $simpleList('jobrole'),
                'statuses'            => [
                    ['value' => 'valid', 'label' => 'Active'],
                    ['value' => 'expiring', 'label' => 'Expiring'],
                    ['value' => 'expired', 'label' => 'Expired'],
                    ['value' => 'revoked', 'label' => 'Revoked'],
                ],
                'compliance'          => [
                    ['value' => 'compliant', 'label' => 'Compliant'],
                    ['value' => 'expiring', 'label' => 'Expiring Soon'],
                    ['value' => 'non_compliant', 'label' => 'Non-Compliant'],
                ],
                'expiry_windows'      => [
                    ['value' => 'soon', 'label' => 'Expiring soon (next ' . $this->windowDays($sid) . ' days)'],
                    ['value' => '30', 'label' => 'Next 30 days'],
                    ['value' => '60', 'label' => 'Next 60 days'],
                    ['value' => '90', 'label' => 'Next 90 days'],
                    ['value' => 'expired', 'label' => 'Already expired'],
                ],
                'verification'        => [
                    // PL4a: one name for this state on every screen (the person's page says "Waiting for HR to verify").
                    ['value' => 'pending', 'label' => 'Waiting for verification'],
                    ['value' => 'verified', 'label' => 'Verified'],
                    ['value' => 'rejected', 'label' => 'Rejected'],
                ],
            ],
        ]);
    }

    /* ================================================================== *
     * Course certificates - the other kind (PL4d, DEC7 = A)
     * ================================================================== */

    /**
     * GET /competency/certifications/course-certificates
     *
     * The certificates the LEARNING area issued when people completed a course, for the organisation's people, read-only - the register's second tab. Two kinds of certificate
     * exist and this is the one that comes from the LMS (`lms_certificates`, a number, a public verification code and a PDF): it never expires unless the course was set up to,
     * and it is not a credential HR verifies, so it is not in the credential list and the credential figures do not count it.
     *
     * SAME SOURCE AND SAME RULES AS THE LMS'S OWN LIST (`LmsLearningController::certificates`, scope all): the organisation's rows by `lms_certificates.sub_institute_id`, not
     * deleted, newest first, `expiry_state` / `days_to_expiry` worked out the same way, a replaced certificate kept and marked. The keys are the LMS list's own (plus `title`),
     * so the screen words a row with the one function QF15 already uses.
     *
     * The route is `subject:record_readers` (the register's tier): the people who read other people's records. NO DOWNLOAD IS OFFERED HERE: the LMS download endpoint answers only an
     * administrator or HR for another person's certificate, which is narrower than that tier, so a button would be a 403 for the rest. The verification code is shown instead.
     *
     * Competencies are NOT raised by a certificate. Whether a course certificate should count as evidence of a competency changes ratings and is the owner's decision.
     *
     * Params: search (course, certificate number, verification code, person name or employee number), page, per_page (1..200, default 15).
     */
    public function courseCertificates(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $perPage = min(max((int) $request->input('per_page', 15), 1), 200);
        $page = max((int) $request->input('page', 1), 1);
        // the organisation's own "expiring soon" number when it saved one; else the installation's setting (config/lms.php), as before
        $warningDays = app(CredentialWindows::class)->warningDays($sid);

        // An installation without the Learning tables is not an error: the register just has no second kind to show.
        if (!$this->tableExists('lms_certificates')) {
            return response()->json([
                'status'     => 1,
                'message'    => 'Course certificates fetched successfully',
                'data'       => [],
                'pagination' => ['page' => 1, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1],
                'meta'       => ['available' => false, 'warning_days' => $warningDays],
            ]);
        }

        $search = $this->activeFilter($request->input('search'));

        $query = DB::table('lms_certificates as c')
            ->leftJoin('tbluser as u', 'u.id', '=', 'c.user_id')
            ->where('c.sub_institute_id', $sid)
            ->whereNull('c.deleted_at')
            ->when($search, function ($q, $search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('c.course_title', 'like', "%{$search}%")
                        ->orWhere('c.name', 'like', "%{$search}%")
                        ->orWhere('c.certificate_number', 'like', "%{$search}%")
                        ->orWhere('c.verification_code', 'like', "%{$search}%")
                        ->orWhere('u.first_name', 'like', "%{$search}%")
                        ->orWhere('u.last_name', 'like', "%{$search}%")
                        ->orWhere('u.employee_no', 'like', "%{$search}%");
                });
            });

        $total = (clone $query)->count();

        $rows = $query
            ->orderByDesc('c.issued_at')->orderByDesc('c.id')
            ->forPage($page, $perPage)
            ->get([
                'c.id', 'c.user_id', 'c.course_id', 'c.certificate_number', 'c.course_title', 'c.name',
                'c.issued_at', 'c.expires_at', 'c.status', 'c.superseded_by', 'c.verification_code',
                'u.employee_no', 'u.first_name', 'u.last_name',
            ]);

        $now = now();
        $soon = $now->copy()->addDays($warningDays);

        $data = $rows->map(function ($c) use ($now, $soon) {
            $expiresAt = $c->expires_at ? \Carbon\Carbon::parse($c->expires_at) : null;
            $daysToExpiry = null;
            $state = 'active';
            if ($expiresAt) {
                $daysToExpiry = (int) $now->diffInDays($expiresAt, false);
                $state = $expiresAt < $now ? 'expired' : ($expiresAt <= $soon ? 'expiring' : 'active');
            }
            $learner = trim(trim((string) $c->first_name) . ' ' . trim((string) $c->last_name));

            return [
                'id'                 => (int) $c->id,
                'user_id'            => (int) $c->user_id,
                'learner_name'       => $learner !== '' ? $learner : null,
                'employee_no'        => $c->employee_no,
                'course_id'          => $c->course_id ? (int) $c->course_id : null,
                'certificate_number' => $c->certificate_number,
                'course_title'       => $c->course_title,
                'name'               => $c->name,
                'title'              => trim((string) ($c->name ?: $c->course_title)) ?: 'Course certificate',
                'issued_at'          => $c->issued_at,
                'expires_at'         => $c->expires_at,
                'days_to_expiry'     => $daysToExpiry,
                'expiry_state'       => $state,
                'status'             => $c->status,
                'superseded_by'      => $c->superseded_by ? (int) $c->superseded_by : null,
                'verification_code'  => $c->verification_code,
            ];
        })->values()->all();

        return response()->json([
            'status'     => 1,
            'message'    => 'Course certificates fetched successfully',
            'data'       => $data,
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
            'meta'       => ['available' => true, 'warning_days' => $warningDays],
        ]);
    }

    /* ================================================================== *
     * Single credential
     * ================================================================== */

    /**
     * GET /competency/certifications/{id}
     *
     * The side panel's Overview tab: the credential, the employee behind it and
     * the derived compliance / days-to-expiry figures.
     */
    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $data = $this->decorateRows(collect([$row]), $sid)[0];
        $data['employee'] = $row->user_id ? $this->employeeCard((int) $row->user_id, $sid) : null;
        $data['requirement'] = $row->requirement_id
            ? DB::table(self::REQUIREMENTS)->where('id', $row->requirement_id)
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')->first()
            : null;
        // QF3: resolved inside this organisation (competency or skill), not the bare-id skills lookup.
        $data['competency'] = $row->competency_id
            ? CompetencyNames::resolve((int) $sid, $row->competency_id, $row->created_at ?? null)
            : null;

        return response()->json([
            'status'  => 1,
            'message' => 'Certification fetched successfully',
            'data'    => $data,
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'name'                => 'required|string|max:191',
            // user_id stays accepted for the two existing consumers (the
            // command-center quick create and employeeProfileService
            // .addCertification, which both post the holder as user_id).
            // user_id_target is the unambiguous form and wins when both arrive.
            'user_id'             => 'nullable|integer',
            'user_id_target'      => 'nullable|integer',
            'competency_id'       => 'nullable|integer',
            'requirement_id'      => 'nullable|integer',
            'issuing_body'        => 'nullable|string|max:191',
            'certification_type'  => 'nullable|string|max:100',
            'credential_id'       => 'nullable|string|max:191',
            'department_id'       => 'nullable|integer',
            'jobrole'             => 'nullable|string|max:191',
            'status'              => 'nullable|in:valid,expiring,expired,revoked',
            // G-SEC-08: verification_status is no longer accepted on create.
            // Validating a field the server then ignores would advertise a
            // capability that does not exist.
            'issued_date'         => 'nullable|date',
            'expiry_date'         => 'nullable|date',
            'notes'               => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $ownerId = (int) ($request->input('user_id_target') ?: $request->input('user_id'));

        /*
         * THE OWNER MUST BE SOMEBODY IN THIS ORGANISATION.
         *
         * `user_id_target` was validated only as `integer`, so a foreign-tenant
         * id could be written into user_id while the row carried THIS tenant's
         * sub_institute_id - the same defect as LearningAssignmentController's
         * unchecked user_ids[], in a table that feeds compliance reporting.
         *
         * competencySubject() answers both halves at once: it 404s an id that
         * is not in the caller's tenant, and it enforces ownership for a caller
         * who is not elevated. The route gate already limits this to HR, so in
         * practice this is the tenant check - which is exactly the half a role
         * gate cannot do.
         *
         * Only when an owner is named: the column is nullable and an unassigned
         * credential is a legitimate row.
         */
        if ($ownerId > 0) {
            $subject = $this->competencySubject($context, $ownerId);

            if (!is_int($subject)) {
                return $subject;
            }
        }

        /*
         * Inherited from the owner when the caller did not say.
         * CertificationDialog sends neither department nor role, so without
         * this every credential created through the UI is invisible to the
         * Department filter and can never satisfy a department-scoped
         * requirement. See employeePlacement().
         */
        $placement = $this->employeePlacement($ownerId, (int) $context['sub_institute_id']);

        $id = DB::table(self::TABLE)->insertGetId([
            'sub_institute_id'    => $context['sub_institute_id'],
            'name'                => $request->input('name'),
            'user_id'             => $ownerId ?: null,
            'competency_id'       => $request->input('competency_id'),
            'requirement_id'      => $request->input('requirement_id'),
            'issuing_body'        => $request->input('issuing_body'),
            'certification_type'  => $request->input('certification_type'),
            'credential_id'       => $request->input('credential_id'),
            'department_id'       => $request->input('department_id') ?: $placement['department_id'],
            // The id is what the merge, renames and every id-based reader use;
            // the name stays because ~20 screens still read it. NULL when the
            // name is ambiguous - ResolvesJobRoleId refuses to guess.
            'jobrole'             => $request->input('jobrole') ?: $placement['jobrole'],
            // The owner's own role id is more reliable than matching the name
            // the request happened to send, so it is the fallback.
            'jobrole_id' => $this->resolveJobRoleIdFromRequest($request, (int) $context['sub_institute_id'])
                ?: $placement['jobrole_id'],
            'status'              => $request->input('status', 'valid'),
            // G-SEC-08: verification state is SERVER-OWNED. It was taken from the
            // request, so an uploaded credential could declare itself already
            // verified. A credential must never verify itself: it is born
            // 'pending' and only the update path (which stamps verified_by /
            // verified_at) may move it.
            'verification_status' => 'pending',
            'issued_date'         => $request->input('issued_date'),
            'expiry_date'         => $request->input('expiry_date'),
            'notes'               => $request->input('notes'),
            'created_by'          => $context['user_id'],
            'updated_by'          => $context['user_id'],
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'added_certification',
            'Added certification "' . $request->input('name') . '"',
            'certification',
            $id,
            $request->input('name')
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Certification created successfully',
            'data'    => ['id' => $id],
        ], 201);
    }

    /**
     * PUT /competency/certifications/{id}
     *
     * Backs Edit, the row menu's "Update Status" and "Revoke", and the
     * Verify / Reject verification actions. Only the keys actually present in
     * the request are written, so a status-only call cannot blank the rest.
     */
    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $existing = $this->findCertification($id, $sid);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name'                => 'sometimes|required|string|max:191',
            // NB: the credential's holder travels as user_id_target. Plain
            // user_id is the CONTEXT ACTOR on every /competency/* call, so
            // accepting it here would silently reassign the credential to
            // whoever performed the update.
            'user_id_target'      => 'sometimes|nullable|integer',
            'competency_id'       => 'sometimes|nullable|integer',
            'requirement_id'      => 'sometimes|nullable|integer',
            'issuing_body'        => 'sometimes|nullable|string|max:191',
            'certification_type'  => 'sometimes|nullable|string|max:100',
            'credential_id'       => 'sometimes|nullable|string|max:191',
            'department_id'       => 'sometimes|nullable|integer',
            'jobrole'             => 'sometimes|nullable|string|max:191',
            'status'              => 'sometimes|required|in:valid,expiring,expired,revoked',
            'verification_status' => 'sometimes|required|in:pending,verified,rejected',
            'issued_date'         => 'sometimes|nullable|date',
            'expiry_date'         => 'sometimes|nullable|date',
            'notes'               => 'sometimes|nullable|string',
            // PL4a: why a credential was rejected. Not a column: it is kept as a dated line in `notes` (see below), the module's existing mechanism.
            'rejection_reason'    => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $fields = ['name', 'competency_id', 'requirement_id', 'issuing_body',
            'certification_type', 'credential_id', 'department_id', 'jobrole', 'status',
            'verification_status', 'issued_date', 'expiry_date', 'notes'];

        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];
        foreach ($fields as $field) {
            if ($request->has($field)) {
                $update[$field] = $request->input($field);
            }
        }
        // The id has to move with the name, or editing the role on a
        // certification would leave it keyed to the role it used to name.
        if ($request->has('jobrole') || $request->has('jobrole_id')) {
            $update['jobrole_id'] = $this->resolveJobRoleIdFromRequest($request, (int) $context['sub_institute_id']);
        }

        // Reassigning the holder is deliberate and explicit only.
        if ($request->has('user_id_target')) {
            // Same tenant + ownership check as store(). A retarget is a create
            // in every respect that matters here.
            $newOwner = (int) $request->input('user_id_target');

            if ($newOwner > 0) {
                $subject = $this->competencySubject($context, $newOwner);

                if (!is_int($subject)) {
                    return $subject;
                }
            }

            $update['user_id'] = $request->input('user_id_target');

            /*
             * The placement has to move with the holder. A credential
             * reassigned to somebody in another department would otherwise
             * keep the old department, so it would be filtered to the wrong
             * one and measured against the wrong requirements - and nothing
             * would say so.
             *
             * Only fills what this request did not set explicitly, so an
             * intentional department change in the same call still wins.
             */
            $placement = $this->employeePlacement(
                (int) $request->input('user_id_target'),
                (int) $context['sub_institute_id'],
            );

            if (!$request->has('department_id') && $placement['department_id'] !== null) {
                $update['department_id'] = $placement['department_id'];
            }
            if (!$request->has('jobrole') && $placement['jobrole'] !== null) {
                $update['jobrole'] = $placement['jobrole'];
                $update['jobrole_id'] = $placement['jobrole_id'];
            }
        }

        // Stamp who signed the credential off whenever verification moves on.
        if ($request->has('verification_status')) {
            $newState = $request->input('verification_status');

            /*
             * A CREDENTIAL CANNOT BE VERIFIED BY THE PERSON WHO HOLDS IT.
             *
             * store() already refuses to let a credential verify itself - it
             * forces 'pending' and says so. But the update path then stamped
             * verified_by with the caller's own id and checked nothing, so the
             * holder could simply verify it in a second request. The route gate
             * does NOT close this: it limits the route to HR, and an HR user
             * holds credentials of their own.
             *
             * Same shape as the appraisal self-approval in S6, one table over,
             * and the audit missed it because it was reasoning about who may
             * reach the endpoint rather than about what they may do once there.
             */
            if ($newState !== 'pending' && (int) $existing->user_id === (int) $context['user_id']) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'A credential cannot be verified by the person who holds it.',
                ], 403);
            }

            $update['verified_by'] = $newState === 'pending' ? null : $context['user_id'];
            $update['verified_at'] = $newState === 'pending' ? null : now();

            /*
             * A REJECTION KEEPS ITS REASON (PL4a). The person who submitted the credential sees it on their own page, so a rejection with no word is a dead end for them. It is
             * appended to the notes as a dated line - the format the notes panel's "+" already writes - and no column was added. Optional on the server so an older screen that
             * does not send one still works; the screen asks for it.
             */
            $reason = $newState === 'rejected' ? trim((string) $request->input('rejection_reason')) : '';
            if ($reason !== '') {
                $update['notes'] = MyCredential::appendNote(
                    array_key_exists('notes', $update) ? $update['notes'] : $existing->notes,
                    MyCredential::noteLine($this->actorName((int) $context['user_id']), 'Rejected: ' . $reason)
                );
            }
        }

        DB::table(self::TABLE)->where('id', $id)->update($update);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            $this->updateAction($request),
            $this->updateDescription($request, $existing->name),
            'certification',
            (int) $id,
            $existing->name,
            // Field-level diff for the Audit Center's Change Summary card.
            $this->diffChanges($existing, $update, self::CHANGE_LABELS)
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Certification updated successfully',
            'data'    => ['id' => (int) $id],
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $existing = $this->findCertification($id, $context['sub_institute_id']);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        DB::table(self::TABLE)->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'deleted_certification',
            'Deleted certification "' . $existing->name . '"',
            'certification',
            (int) $id,
            $existing->name
        );

        return response()->json(['status' => 1, 'message' => 'Certification deleted successfully']);
    }

    /**
     * POST /competency/certifications/bulk
     *
     * The table's "Bulk Actions" menu over the checkbox selection.
     * action = verify | reject | update_status | revoke | delete
     */
    public function bulk(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'action' => 'required|in:verify,reject,update_status,revoke,delete',
            'ids'    => 'required|array|min:1',
            'ids.*'  => 'integer',
            'status' => 'required_if:action,update_status|nullable|in:valid,expiring,expired,revoked',
            // PL4a: the reason for a bulk rejection, kept on each rejected credential (see update()).
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $action = $request->input('action');
        $ids = array_values(array_unique(array_map('intval', $request->input('ids'))));

        // Tenant guard: only ever touch rows this tenant owns.
        $ownedIds = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->whereIn('id', $ids)->pluck('id')->all();

        if (!$ownedIds) {
            return response()->json(['status' => 0, 'message' => 'No matching certifications found'], 404);
        }

        /*
         * The caller's OWN credentials are excluded from verify and reject, for
         * the same reason as the single-row path above: a bulk select-all would
         * otherwise be the easy way to self-verify. Excluded rather than
         * refused, so selecting 40 rows that happen to include your own still
         * does the other 39 - and the count is reported, so the one that was
         * skipped is not silent.
         */
        $selfSkipped = 0;

        if (in_array($action, ['verify', 'reject'], true)) {
            $mine = DB::table(self::TABLE)
                ->where('sub_institute_id', $sid)
                ->whereIn('id', $ownedIds)
                ->where('user_id', (int) $context['user_id'])
                ->pluck('id')->all();

            if ($mine) {
                $selfSkipped = count($mine);
                $ownedIds = array_values(array_diff($ownedIds, $mine));
            }

            if (!$ownedIds) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'A credential cannot be verified by the person who holds it.',
                ], 403);
            }
        }

        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];

        switch ($action) {
            case 'verify':
                $update += ['verification_status' => 'verified', 'verified_by' => $context['user_id'], 'verified_at' => now()];
                $label = 'Verified';
                break;
            case 'reject':
                $update += ['verification_status' => 'rejected', 'verified_by' => $context['user_id'], 'verified_at' => now()];
                $label = 'Rejected';
                break;
            case 'revoke':
                $update += ['status' => 'revoked'];
                $label = 'Revoked';
                break;
            case 'update_status':
                $update += ['status' => $request->input('status')];
                $label = 'Status updated for';
                break;
            default: // delete
                $update += ['deleted_at' => now(), 'deleted_by' => $context['user_id']];
                $label = 'Deleted';
                break;
        }

        DB::table(self::TABLE)->whereIn('id', $ownedIds)->update($update);

        // A rejection keeps its reason on every credential it rejected (PL4a): one dated line each, like update().
        $reason = $action === 'reject' ? trim((string) $request->input('reason')) : '';
        if ($reason !== '') {
            $line = MyCredential::noteLine($this->actorName((int) $context['user_id']), 'Rejected: ' . $reason);
            foreach (DB::table(self::TABLE)->whereIn('id', $ownedIds)->get(['id', 'notes']) as $rejected) {
                DB::table(self::TABLE)->where('id', $rejected->id)->update(['notes' => MyCredential::appendNote($rejected->notes, $line)]);
            }
        }

        $count = count($ownedIds);
        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'bulk_' . $action . '_certifications',
            $label . ' ' . $count . ' certification' . ($count === 1 ? '' : 's'),
            'certification',
            null,
            $count . ' certification' . ($count === 1 ? '' : 's')
        );

        return response()->json([
            'status'  => 1,
            'message' => $label . ' ' . $count . ' certification' . ($count === 1 ? '' : 's')
                . ($selfSkipped ? ' (' . $selfSkipped . ' of your own skipped - a credential cannot be verified by its holder)' : ''),
            // Reported, not silent: a bulk that quietly did fewer rows than were
            // selected, under a success message, is the false-success shape.
            'data'    => ['affected' => $count, 'self_skipped' => $selfSkipped],
        ]);
    }

    /**
     * POST /competency/certifications/{id}/notes
     *
     * The Overview panel's Notes "+" action. Notes are appended as dated lines
     * on the credential's notes column rather than living in their own table.
     */
    public function addNote(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $existing = $this->findCertification($id, $sid);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $validator = Validator::make($request->all(), ['note' => 'required|string|max:2000']);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $notes = MyCredential::appendNote(
            $existing->notes,
            MyCredential::noteLine($this->actorName((int) $context['user_id']), $request->input('note'))
        );

        DB::table(self::TABLE)->where('id', $id)->update([
            'notes'      => $notes,
            'updated_by' => $context['user_id'],
            'updated_at' => now(),
        ]);

        // Logged as a comment so the note surfaces in the Audit Center's
        // Comments tab. The note text itself is the description, which is what
        // that tab renders.
        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'commented_certification',
            trim($request->input('note')),
            'certification',
            (int) $id,
            $existing->name
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Note added successfully',
            'data'    => ['notes' => $notes],
        ]);
    }

    /* ================================================================== *
     * Side-panel tabs
     * ================================================================== */

    /**
     * GET /competency/certifications/{id}/compliance
     *
     * The Compliance tab: where this credential sits in its validity window,
     * whether it satisfies a mandatory requirement, and how the holder is doing
     * overall.
     */
    public function compliance(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $state = $this->complianceState($row, $sid);
        $requirements = $this->requirementsFor($sid, $row->jobrole, $row->department_id);
        $matched = $this->matchRequirement($requirements, $row->name, $row->requirement_id);

        // Validity progress: how far through the issued -> expiry window we are.
        $percentElapsed = null;
        if ($row->issued_date && $row->expiry_date) {
            $start = strtotime((string) $row->issued_date);
            $end = strtotime((string) $row->expiry_date);
            if ($end > $start) {
                $percentElapsed = (int) min(100, max(0, round(((time() - $start) / ($end - $start)) * 100)));
            }
        }

        // How the holder looks across every credential they hold.
        $holder = null;
        if ($row->user_id) {
            $all = DB::table(self::TABLE)
                ->where('sub_institute_id', $sid)->where('user_id', $row->user_id)
                ->whereNull('deleted_at')->get();

            $counts = ['compliant' => 0, 'expiring' => 0, 'non_compliant' => 0];
            foreach ($all as $cert) {
                $counts[$this->complianceState($cert, $sid)['key']]++;
            }

            $employeeCompliance = $this->employeeCompliance($sid, (int) $row->user_id);
            $holder = [
                'total'          => $all->count(),
                'compliant'      => $counts['compliant'],
                'expiring'       => $counts['expiring'],
                'non_compliant'  => $counts['non_compliant'],
                'is_compliant'   => $employeeCompliance['compliant'] > 0,
                'missing'        => $employeeCompliance['missing'],
            ];
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Compliance fetched successfully',
            'data'    => [
                'compliance'          => $state['label'],
                'compliance_key'      => $state['key'],
                'reason'              => $state['reason'],
                'days_to_expiry'      => $this->daysToExpiry($row->expiry_date),
                'validity_percent'    => $percentElapsed,
                'issued_date'         => $this->humanDate($row->issued_date),
                'expiry_date'         => $this->humanDate($row->expiry_date),
                'verification_status' => $row->verification_status,
                'verified_at'         => $this->humanDate($row->verified_at),
                'verified_by'         => $row->verified_by
                    ? ($this->userMap([(int) $row->verified_by])[(int) $row->verified_by]['name'] ?? null)
                    : null,
                'requirement'         => $matched ? $this->requirementRow($matched) : null,
                'is_required'         => (bool) $matched,
                'window_days'         => $this->windowDays($sid),
                'holder'              => $holder,
            ],
        ]);
    }

    /**
     * GET /competency/certifications/{id}/requirements
     *
     * The Requirements tab: every requirement that applies to this credential's
     * holder (their job role / department / org-wide), and whether they are met.
     */
    public function requirements(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $requirements = $this->requirementsFor($sid, $row->jobrole, $row->department_id);

        // What the holder currently has, to mark each requirement met / unmet.
        $held = $row->user_id
            ? DB::table(self::TABLE)
                ->where('sub_institute_id', $sid)->where('user_id', $row->user_id)
                ->whereNull('deleted_at')->get()
            : collect();
        // PL4a: a credential the person put in themselves does not satisfy a requirement until HR has verified it.
        $unproven = $this->unverifiedSelfSubmissions($sid, $held);
        $held = $held->reject(fn ($cert) => isset($unproven[(int) $cert->id]))->values();

        $data = [];
        foreach ($requirements as $requirement) {
            $match = null;
            foreach ($held as $cert) {
                $sameRequirement = $cert->requirement_id && (int) $cert->requirement_id === (int) $requirement->id;
                if ($sameRequirement || $this->sameName($cert->name, $requirement->name)) {
                    $state = $this->complianceState($cert, $sid);
                    // Prefer a genuinely compliant credential over a lapsed one.
                    if (!$match || $state['key'] === 'compliant') {
                        $match = ['cert' => $cert, 'state' => $state];
                    }
                }
            }

            $entry = $this->requirementRow($requirement);
            $entry['is_met'] = $match !== null && $match['state']['key'] !== 'non_compliant';
            $entry['held_certification_id'] = $match ? (int) $match['cert']->id : null;
            $entry['held_status'] = $match ? $match['state']['label'] : 'Not Held';
            $entry['held_expiry'] = $match ? $this->humanDate($match['cert']->expiry_date) : null;
            $entry['is_current'] = $match ? ((int) $match['cert']->id === (int) $row->id) : false;
            $data[] = $entry;
        }

        $met = count(array_filter($data, fn ($r) => $r['is_met']));

        return response()->json([
            'status'  => 1,
            'message' => 'Requirements fetched successfully',
            'data'    => $data,
            'summary' => [
                'total'       => count($data),
                'met'         => $met,
                'unmet'       => count($data) - $met,
                'mandatory'   => count(array_filter($data, fn ($r) => $r['is_mandatory'])),
                'met_percent' => count($data) ? (int) round(($met / count($data)) * 100) : 0,
            ],
        ]);
    }

    /**
     * GET /competency/certifications/{id}/history
     *
     * The History tab, straight off the shared activity feed this controller
     * already writes to.
     */
    public function history(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $entries = DB::table('s_competency_activity_log')
            ->where('sub_institute_id', $sid)
            ->where('subject_type', 'certification')
            ->where('subject_id', $id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $data = $entries->map(fn ($e) => [
            'id'          => (int) $e->id,
            'action'      => $e->action,
            'description' => $e->description,
            'by'          => $e->actor_name ?: 'System',
            'date'        => $this->humanDate($e->created_at),
            'at'          => $e->created_at,
        ])->all();

        // The credential's own audit stamps, so a row that predates the feed
        // still shows something meaningful.
        $users = $this->userMap(array_filter([$row->created_by, $row->updated_by, $row->verified_by]));
        $stamps = [
            ['label' => 'Certification recorded', 'by' => $row->created_by, 'at' => $row->created_at],
            ['label' => 'Last updated', 'by' => $row->updated_by, 'at' => $row->updated_at],
            ['label' => 'Verified', 'by' => $row->verified_by, 'at' => $row->verified_at],
        ];

        $audit = [];
        foreach ($stamps as $stamp) {
            if (!$stamp['at']) {
                continue;
            }
            $audit[] = [
                'label' => $stamp['label'],
                'by'    => $stamp['by'] ? ($users[(int) $stamp['by']]['name'] ?? 'User ' . $stamp['by']) : 'System',
                'date'  => $this->humanDate($stamp['at']),
            ];
        }

        return response()->json([
            'status'  => 1,
            'message' => 'History fetched successfully',
            'data'    => $data,
            'audit'   => $audit,
        ]);
    }

    /* ================================================================== *
     * PL4c - the certificate PDF of a verified credential
     * ================================================================== */

    /**
     * GET /competency/certifications/{id}/certificate
     *
     * HR (the people who own the register) issues the PDF of a VERIFIED credential from the Learning certificate's look. Order of refusals: another organisation's or a missing row 404
     * (decided by the tenant-scoped query, so an id cannot be probed across organisations), then 409 with a sentence when the credential is not verified (or is revoked). One audit row
     * with the actor. NO verification code and no public page: the page says the credential was verified, nothing more (see App\Support\Competency\CredentialCertificate).
     */
    public function certificate(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $refusal = CredentialCertificate::refusal($row, $sid);
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal[1]], $refusal[0]);
        }

        try {
            $pdf = CredentialCertificate::pdf($row, $sid);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Credential certificate not produced', ['certification' => (int) $row->id, 'error' => $e->getMessage()]);

            return response()->json(['status' => 0, 'message' => 'The certificate could not be produced. Try again, or ask for help if it keeps failing.'], 500);
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'] ? (int) $context['user_id'] : null,
            CredentialCertificate::ACTION,
            CredentialCertificate::auditDescription($row, CredentialCertificate::holderName($row, $sid), false),
            'certification',
            (int) $row->id,
            $row->name
        );

        return response($pdf, 200, CredentialCertificate::headers($pdf, CredentialCertificate::filename($row)));
    }

    /* ================================================================== *
     * Documents (stored on the shared s_competency_evidence table)
     * ================================================================== */

    /** GET /competency/certifications/{id}/documents */
    public function documents(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        $rows = DB::table(self::EVIDENCE)
            ->where('sub_institute_id', $sid)
            ->where('certification_id', $id)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->get();

        $users = $this->userMap($rows->pluck('created_by')->filter()->all());

        $data = $rows->map(fn ($r) => [
            'id'            => (int) $r->id,
            'title'         => $r->title,
            'evidence_type' => $r->evidence_type,
            'description'   => $r->description,
            'link'          => $r->link,
            'file_name'     => $r->file_name,
            'file_url'      => $r->file_path ? $this->fileUrl($r->file_path) : null,
            'url'           => $r->file_path ? $this->fileUrl($r->file_path) : $r->link,
            'status'        => $r->status,
            'uploaded_by'   => $r->created_by ? ($users[(int) $r->created_by]['name'] ?? null) : null,
            'uploaded_on'   => $this->humanDate($r->created_at),
        ])->all();

        return response()->json([
            'status'  => 1,
            'message' => 'Documents fetched successfully',
            'data'    => $data,
        ]);
    }

    /**
     * POST /competency/certifications/{id}/documents
     *
     * Accepts either an uploaded file (multipart `file`) or an external `link`.
     * Uploads go to the same DigitalOcean Spaces disk the rest of the ERP uses.
     */
    public function storeDocument(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findCertification($id, $sid);
        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Certification not found'], 404);
        }

        // The validation, the storage and the insert live in CredentialDocuments: a person attaching to their own credential (PL4a) runs exactly the same code, so the two paths can never accept different files.
        $stored = CredentialDocuments::store($request, (int) $sid, $row, $context['user_id'] ? (int) $context['user_id'] : null);
        if ($stored instanceof JsonResponse) {
            return $stored;
        }
        $evidenceId = $stored;

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'added_certification_document',
            'Attached document "' . $request->input('title') . '" to certification "' . $row->name . '"',
            'certification',
            (int) $id,
            $request->input('title')
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Document added successfully',
            'data'    => ['id' => $evidenceId],
        ], 201);
    }

    /** DELETE /competency/certifications/{id}/documents/{documentId} */
    public function destroyDocument(Request $request, $id, $documentId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $document = DB::table(self::EVIDENCE)
            ->where('id', $documentId)
            ->where('sub_institute_id', $sid)
            ->where('certification_id', $id)
            ->whereNull('deleted_at')
            ->first();

        if (!$document) {
            return response()->json(['status' => 0, 'message' => 'Document not found'], 404);
        }

        DB::table(self::EVIDENCE)->where('id', $documentId)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'deleted_certification_document',
            'Removed document "' . $document->title . '"',
            'certification',
            (int) $id,
            $document->title
        );

        try {
            app(CompetencyEvidenceIndexer::class)->removeById((int) $documentId);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['status' => 1, 'message' => 'Document deleted successfully']);
    }

    /* ================================================================== *
     * Helpers
     * ================================================================== */

    /** Shared filter pipeline for index() and export(). */
    private function filteredQuery(Request $request, int $sid)
    {
        $today = now()->toDateString();

        $query = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        if ($status = $this->activeFilter($request->input('status'))) {
            $query->where('status', $status);
        }

        if ($search = $this->activeFilter($request->input('search'))) {
            // Name / credential id on the row itself, plus the employee behind
            // it - the placeholder promises "certification or employee".
            $userIds = DB::table('tbluser')
                ->where('sub_institute_id', $sid)
                ->where(function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('employee_no', 'like', "%{$search}%")
                        ->orWhereRaw("CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')) like ?", ["%{$search}%"]);
                })
                ->limit(500)
                ->pluck('id')->all();

            $query->where(function ($q) use ($search, $userIds) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('credential_id', 'like', "%{$search}%")
                    ->orWhere('issuing_body', 'like', "%{$search}%");
                if ($userIds) {
                    $q->orWhereIn('user_id', $userIds);
                }
            });
        }

        if ($departmentId = $this->activeFilter($request->input('department_id'))) {
            $query->where('department_id', $departmentId);
        }
        if ($jobrole = $this->activeFilter($request->input('jobrole'))) {
            $query->where('jobrole', $jobrole);
        }
        if ($type = $this->activeFilter($request->input('certification_type'))) {
            $query->where('certification_type', $type);
        }
        // Drill-through from a competency's detail panel ("Certifications").
        if ($competencyId = $this->activeFilter($request->input('competency_id'))) {
            $query->where('competency_id', $competencyId);
        }
        if ($issuer = $this->activeFilter($request->input('issuing_body'))) {
            $query->where('issuing_body', $issuer);
        }
        if ($verification = $this->activeFilter($request->input('verification_status'))) {
            $query->where('verification_status', $verification);
        }
        // "My Certifications" - user_id alone is the context actor, so the
        // employee filter travels under its own key (same as development plans).
        if ($userFilter = $this->activeFilter($request->input('user_id_filter'))) {
            $query->where('user_id', $userFilter);
        }
        if ($from = $this->activeFilter($request->input('issued_from'))) {
            $query->where('issued_date', '>=', $from);
        }
        if ($to = $this->activeFilter($request->input('issued_to'))) {
            $query->where('issued_date', '<=', $to);
        }
        if ($from = $this->activeFilter($request->input('expiry_from'))) {
            $query->where('expiry_date', '>=', $from);
        }
        if ($to = $this->activeFilter($request->input('expiry_to'))) {
            $query->where('expiry_date', '<=', $to);
        }

        // Derived compliance - mirrors complianceState() exactly so the badge,
        // the filter and the KPI cards can never disagree.
        if ($compliance = $this->activeFilter($request->input('compliance'))) {
            $window = now()->addDays($this->windowDays($sid))->toDateString();

            if ($compliance === 'non_compliant') {
                $query->where(function ($q) use ($today) {
                    $q->whereIn('status', ['revoked', 'expired'])
                        ->orWhere(function ($inner) use ($today) {
                            $inner->whereNotNull('expiry_date')->where('expiry_date', '<', $today);
                        });
                });
            } elseif ($compliance === 'expiring') {
                $query->whereNotIn('status', ['revoked', 'expired'])
                    ->whereNotNull('expiry_date')
                    ->whereBetween('expiry_date', [$today, $window]);
            } elseif ($compliance === 'compliant') {
                $query->whereNotIn('status', ['revoked', 'expired'])
                    ->where(function ($q) use ($window) {
                        $q->whereNull('expiry_date')->orWhere('expiry_date', '>', $window);
                    });
            }
        }

        // Expiry window pill / filter.
        if ($window = $this->activeFilter($request->input('expiry_window'))) {
            if ($window === 'expired') {
                $query->where(function ($q) use ($today) {
                    $q->where('status', 'expired')
                        ->orWhere(function ($inner) use ($today) {
                            $inner->whereNotNull('expiry_date')->where('expiry_date', '<', $today);
                        });
                });
            } elseif ($window === 'soon' || is_numeric($window)) {
                // `soon` is the ONE shared "expiring soon" window (QF14, owner decision: 90 days until the organisation sets its own). The Expiring Soon tab and tile send it, so no
                // screen types a number of its own; the explicit "Next 30 / 60 / 90 days" choices below it stay as ordinary filters.
                $days  = $window === 'soon' ? $this->windowDays($sid) : (int) $window;
                $until = now()->addDays($days)->toDateString();
                $query->whereNotIn('status', ['revoked', 'expired'])
                    ->whereNotNull('expiry_date')
                    ->whereBetween('expiry_date', [$today, $until]);
            }
        }

        return $query;
    }

    private function findCertification($id, int $sid)
    {
        return DB::table(self::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * The single source of truth for the Compliance column, the Compliance
     * filter and the compliance tab. Evaluated as an ordered ladder.
     *
     * @return array{key:string, label:string, reason:string}
     */
    private function complianceState($row, int $sid): array
    {
        return CertificationCompliance::state($row, $sid);
    }

    /** How many days before it lapses a credential of this organisation reads as "Expiring Soon": the organisation's own number (Master Setup > Credential reminders), else 90. */
    private function windowDays(int $sid): int
    {
        return CertificationCompliance::expiringDays($sid);
    }

    private function daysToExpiry($expiryDate): ?int
    {
        return CertificationCompliance::daysToExpiry($expiryDate);
    }

    /** @return array<int, array<string, mixed>> */
    private function decorateRows($rows, int $sid): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $users = $this->userMap($rows->pluck('user_id')->filter()->all());

        $departmentIds = $rows->pluck('department_id')->filter()->unique()->all();
        $departments = [];
        if ($departmentIds) {
            $departments = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)
                ->whereIn('department_id', $departmentIds)
                ->whereNull('deleted_at')
                ->pluck('department', 'department_id')
                ->all();
        }

        return $rows->map(function ($r) use ($users, $departments, $sid) {
            $employee = $r->user_id ? ($users[(int) $r->user_id] ?? null) : null;
            $state = $this->complianceState($r, $sid);

            return [
                'id'                  => (int) $r->id,
                'name'                => $r->name,
                'user_id'             => $r->user_id ? (int) $r->user_id : null,
                'employee_name'       => $employee['name'] ?? null,
                'employee_initials'   => $employee['initials'] ?? null,
                'employee_no'         => $employee['employee_no'] ?? null,
                'department_id'       => $r->department_id ? (int) $r->department_id : null,
                'department'          => $r->department_id ? ($departments[$r->department_id] ?? null) : null,
                'jobrole'             => $r->jobrole,
                'issuing_body'        => $r->issuing_body,
                'certification_type'  => $r->certification_type,
                'credential_id'       => $r->credential_id,
                'competency_id'       => $r->competency_id ? (int) $r->competency_id : null,
                'requirement_id'      => $r->requirement_id ? (int) $r->requirement_id : null,
                'status'              => $r->status,
                'status_label'        => self::STATUS_LABELS[$r->status] ?? ucfirst((string) $r->status),
                'compliance'          => $state['label'],
                'compliance_key'      => $state['key'],
                'compliance_reason'   => $state['reason'],
                'verification_status' => $r->verification_status,
                // PL4a, additive: true when the holder put this credential in themselves (as opposed to HR recording it), so HR can tell a submission from its own entry.
                'submitted_by_holder' => MyCredential::submittedByHolder($r),
                'issued_date'         => $r->issued_date,
                'expiry_date'         => $r->expiry_date,
                'issued_date_label'   => $this->humanDate($r->issued_date),
                'expiry_date_label'   => $this->humanDate($r->expiry_date),
                'days_to_expiry'      => $this->daysToExpiry($r->expiry_date),
                'notes'               => $r->notes,
                'created_at'          => $r->created_at,
            ];
        })->values()->all();
    }

    /** The Overview panel's employee block. */
    private function employeeCard(int $userId, int $sid): ?array
    {
        $user = DB::table('tbluser')->where('id', $userId)->first();
        if (!$user) {
            return null;
        }

        $first = trim((string) $user->first_name);
        $last = trim((string) $user->last_name);
        $name = trim($first . ' ' . $last) ?: ('User ' . $user->id);

        // Same role resolution the rest of the module uses: jobtitle_id first,
        // then allocated_standards, which is what this tenant actually fills in.
        $roleId = ($user->jobtitle_id ?? 0) ?: $this->firstNumeric($user->allocated_standards ?? null);
        $role = $roleId
            ? DB::table('s_user_jobrole')->where('id', $roleId)->whereNull('deleted_at')->first()
            : null;

        $departmentId = $user->department_id ?? null;
        $department = $role->department ?? null;
        if (!$department && $departmentId) {
            $department = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)->where('department_id', $departmentId)
                ->whereNull('deleted_at')->value('department');
        }

        return [
            'id'          => (int) $user->id,
            'name'        => $name,
            'initials'    => (strtoupper(substr($first ?: $name, 0, 1) . substr($last, 0, 1)) ?: strtoupper(substr($name, 0, 2))),
            'employee_no' => $user->employee_no ?? null,
            'email'       => $user->email ?? null,
            'jobrole'     => $role->jobrole ?? null,
            'department'  => $department,
        ];
    }

    /**
     * Where an employee sits - the department and role a credential inherits.
     *
     * ── WHY THE WRITE PATHS BACKFILL THIS ──────────────────────────────────
     *
     * `department_id` and `jobrole` were taken straight from the request, and
     * CertificationDialog sends neither. So every certification created through
     * the UI stored NULL for both, and the consequences are all silent:
     *
     *   - the list renders "--" for Department
     *   - the Department filter cannot find the row, because it filters on a
     *     column the create path never set
     *   - requirementsFor() matches on role and department, so a
     *     department-scoped requirement can never be satisfied by it - which
     *     makes the "Compliant Employees" KPI under-count
     *
     * Nothing errors. The row just quietly fails to participate.
     *
     * An explicit value from the caller still wins; this only fills a blank.
     *
     * Role resolution mirrors employeeCard(): `jobtitle_id` first, then
     * `allocated_standards`, which is what this tenant actually fills in.
     * Unlike employeeCard() the user lookup IS tenant-scoped - a credential's
     * owner must belong to the caller's organisation.
     *
     * @return array{department_id:?int, jobrole:?string, jobrole_id:?int}
     */
    private function employeePlacement(int $userId, int $sid): array
    {
        // One copy for HR's form and for a person's own submission (PL4a): see CredentialPlacement.
        return CredentialPlacement::for($userId, $sid);
    }

    /** Requirements that apply to a given role / department (or org-wide). */
    private function requirementsFor(int $sid, ?string $jobrole, $departmentId)
    {
        return DB::table(self::REQUIREMENTS)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->where(function ($q) use ($jobrole, $departmentId) {
                // Org-wide: scoped to neither a role nor a department.
                $q->where(function ($inner) {
                    $inner->where(function ($j) {
                        $j->whereNull('jobrole')->orWhere('jobrole', '');
                    })->whereNull('department_id');
                });
                if ($jobrole) {
                    $q->orWhere('jobrole', $jobrole);
                }
                if ($departmentId) {
                    $q->orWhere('department_id', $departmentId);
                }
            })
            ->orderByDesc('is_mandatory')
            ->orderBy('name')
            ->get();
    }

    private function requirementRow($r): array
    {
        return [
            'id'                    => (int) $r->id,
            'name'                  => $r->name,
            'certification_type'    => $r->certification_type,
            'issuing_body'          => $r->issuing_body,
            'description'           => $r->description,
            'department_id'         => $r->department_id ? (int) $r->department_id : null,
            'jobrole'               => $r->jobrole,
            'is_mandatory'          => (bool) $r->is_mandatory,
            'validity_months'       => $r->validity_months ? (int) $r->validity_months : null,
            'renewal_reminder_days' => $r->renewal_reminder_days ? (int) $r->renewal_reminder_days : null,
            'grace_period_days'     => $r->grace_period_days ? (int) $r->grace_period_days : null,
            'scope'                 => $r->jobrole ?: ($r->department_id ? 'Department' : 'Organisation-wide'),
            'status'                => $r->status,
        ];
    }

    /** Find the requirement a held credential satisfies, by id or by name. */
    private function matchRequirement($requirements, ?string $certName, $requirementId)
    {
        foreach ($requirements as $requirement) {
            if ($requirementId && (int) $requirement->id === (int) $requirementId) {
                return $requirement;
            }
        }
        foreach ($requirements as $requirement) {
            if ($this->sameName($certName, $requirement->name)) {
                return $requirement;
            }
        }

        return null;
    }

    private function sameName(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && strcasecmp(trim($a), trim($b)) === 0;
    }

    /**
     * The "Compliant Employees" KPI.
     *
     * Compliance is measured against REQUIREMENTS, not against every credential
     * a person happens to hold: an employee counts as compliant when every
     * mandatory requirement applying to them (job role, department, or
     * organisation-wide) is satisfied by a credential that is currently live -
     * i.e. neither revoked nor past its expiry date.
     *
     * A lapsed credential that nobody asked for does NOT make its holder
     * non-compliant; that is what the Expired KPI counts. Conversely a
     * mandatory requirement that is unmet, or met only by an expired
     * credential, does.
     *
     * The denominator is every employee who either holds a credential or has an
     * applicable requirement - people the module has nothing to say about are
     * counted neither way.
     *
     * Pass $onlyUserId to evaluate a single employee.
     *
     * @return array{compliant:int, universe:int, percent:int, missing:array}
     */
    private function employeeCompliance(int $sid, ?int $onlyUserId = null): array
    {
        $requirements = DB::table(self::REQUIREMENTS)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->get();

        $certQuery = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('user_id');

        if ($onlyUserId) {
            $certQuery->where('user_id', $onlyUserId);
        }
        $allCerts = $certQuery->get();
        // PL4a: a credential the person put in themselves does not satisfy a requirement until HR has verified it (HR's own entries and every older row count exactly as before).
        $unproven = $this->unverifiedSelfSubmissions($sid, $allCerts);
        $certs = $allCerts->groupBy('user_id');

        $employeeQuery = DB::table('tbluser')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        if ($onlyUserId) {
            $employeeQuery->where('id', $onlyUserId);
        }
        $employees = $employeeQuery->limit(2000)
            ->get(['id', 'jobtitle_id', 'department_id', 'allocated_standards']);

        // Resolve each employee's role once.
        $roleIds = [];
        foreach ($employees as $employee) {
            $roleId = ($employee->jobtitle_id ?? 0) ?: $this->firstNumeric($employee->allocated_standards ?? null);
            if ($roleId) {
                $roleIds[$employee->id] = $roleId;
            }
        }
        $roles = $roleIds
            ? DB::table('s_user_jobrole')->whereIn('id', array_values($roleIds))->whereNull('deleted_at')
                ->pluck('jobrole', 'id')->all()
            : [];

        $compliant = 0;
        $universe = 0;
        $missing = [];

        foreach ($employees as $employee) {
            $held = $certs[$employee->id] ?? collect();
            $jobrole = isset($roleIds[$employee->id]) ? ($roles[$roleIds[$employee->id]] ?? null) : null;
            $departmentId = $employee->department_id ?? null;

            // A certification row also records the role/department it was filed
            // against, so fall back to that when tbluser has neither.
            if (!$jobrole && $held->isNotEmpty()) {
                $jobrole = $held->first()->jobrole;
            }
            if (!$departmentId && $held->isNotEmpty()) {
                $departmentId = $held->first()->department_id;
            }

            $applicable = $requirements->filter(function ($requirement) use ($jobrole, $departmentId) {
                $orgWide = (!$requirement->jobrole || $requirement->jobrole === '') && !$requirement->department_id;
                if ($orgWide) {
                    return true;
                }
                if ($requirement->jobrole && $jobrole && strcasecmp($requirement->jobrole, $jobrole) === 0) {
                    return true;
                }

                return $requirement->department_id && $departmentId
                    && (int) $requirement->department_id === (int) $departmentId;
            });

            if ($held->isEmpty() && $applicable->isEmpty()) {
                continue; // Nothing to judge this employee on.
            }
            $universe++;

            $isCompliant = true;
            $employeeMissing = [];

            foreach ($applicable as $requirement) {
                if (!$requirement->is_mandatory) {
                    continue;
                }
                $met = false;
                foreach ($held as $cert) {
                    if (isset($unproven[(int) $cert->id])) {
                        continue;
                    }
                    $sameRequirement = $cert->requirement_id && (int) $cert->requirement_id === (int) $requirement->id;
                    if (($sameRequirement || $this->sameName($cert->name, $requirement->name))
                        && $this->complianceState($cert, $sid)['key'] !== 'non_compliant') {
                        $met = true;
                        break;
                    }
                }
                if (!$met) {
                    $isCompliant = false;
                    $employeeMissing[] = $requirement->name;
                }
            }

            if ($isCompliant) {
                $compliant++;
            } elseif ($employeeMissing) {
                $missing = array_values(array_unique(array_merge($missing, $employeeMissing)));
            }
        }

        return [
            'compliant' => $compliant,
            'universe'  => $universe,
            'percent'   => $universe ? (int) round(($compliant / $universe) * 100) : 0,
            'missing'   => $missing,
        ];
    }

    /**
     * THE CREDENTIALS A PERSON SUBMITTED THEMSELVES AND HR HAS NOT VERIFIED (PL4a) - ids, as a set.
     *
     * Until a person could add a row to the register, every row was HR's own entry, and "holds a credential with the right name" was a fair way to say a requirement is met. Now a
     * person can type any name, and without this a mandatory requirement would be satisfied by a credential nobody has checked - self-certification, the shape this module already
     * refuses for ratings. So a credential submitted through My Certifications counts toward a requirement only once HR has verified it.
     *
     * "Submitted through My Certifications" is read from the audit row that path writes (`submitted_certification`) - so HR's own entries, and every row that existed before this step
     * (60 on dev tenant 1 were created by their holder's own account), are untouched and count exactly as before. The audit table is asked only about the candidates
     * (held by the person who created them, not verified), not about the whole register.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $certs
     * @return array<int, true>
     */
    private function unverifiedSelfSubmissions(int $sid, $certs): array
    {
        $candidates = $certs
            ->filter(fn ($cert) => ($cert->verification_status ?? null) !== 'verified' && MyCredential::submittedByHolder($cert))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $set = [];
        foreach (array_chunk($candidates, 500) as $chunk) {
            $ids = DB::table('s_competency_activity_log')
                ->where('sub_institute_id', $sid)
                ->where('subject_type', 'certification')
                ->where('action', MyCredential::SUBMITTED_ACTION)
                ->whereIn('subject_id', $chunk)
                ->pluck('subject_id');
            foreach ($ids as $id) {
                $set[(int) $id] = true;
            }
        }

        return $set;
    }

    /** @return array<int, array{name:string, initials:string, employee_no:?string}> */
    private function userMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));
        if (!$ids) {
            return [];
        }

        return DB::table('tbluser')
            ->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name', 'employee_no'])
            ->mapWithKeys(function ($u) {
                $first = trim((string) $u->first_name);
                $last = trim((string) $u->last_name);
                $name = trim($first . ' ' . $last) ?: ('User ' . $u->id);
                $initials = strtoupper(substr($first ?: $name, 0, 1) . substr($last, 0, 1));

                return [(int) $u->id => [
                    'name'        => $name,
                    'initials'    => $initials ?: strtoupper(substr($name, 0, 2)),
                    'employee_no' => $u->employee_no,
                ]];
            })
            ->all();
    }

    /** The name a dated note line is signed with: the person's name, else their login name, 'System' when there is no such user. */
    private function actorName(int $userId): string
    {
        $author = $userId > 0 ? DB::table('tbluser')->where('id', $userId)->first() : null;

        return $author
            ? (trim(($author->first_name ?? '') . ' ' . ($author->last_name ?? '')) ?: ($author->user_name ?? 'User'))
            : 'System';
    }

    /** information_schema directly on MySQL / MariaDB - some connections run MariaDB 10.1, where Schema::hasTable() throws; the schema builder everywhere else (the tests' in-memory database). */
    private function tableExists(string $table): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return DB::select(
                    'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
                    [$table]
                ) !== [];
            }

            return \Illuminate\Support\Facades\Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    private function updateAction(Request $request): string
    {
        if ($request->has('verification_status')) {
            // A rejection used to be logged as "verified_certification" (the Audit Center read it as "Verified"); it is now what it says.
            return $request->input('verification_status') === 'rejected' ? 'rejected_certification' : 'verified_certification';
        }
        if ($request->input('status') === 'revoked') {
            return 'revoked_certification';
        }
        if ($request->has('status')) {
            return 'updated_certification_status';
        }

        return 'updated_certification';
    }

    private function updateDescription(Request $request, ?string $name): string
    {
        $name = $name ?: 'certification';

        if ($request->has('verification_status')) {
            $reason = $request->input('verification_status') === 'rejected' ? trim((string) $request->input('rejection_reason')) : '';

            return ucfirst((string) $request->input('verification_status')) . ' certification "' . $name . '"' . ($reason !== '' ? ': ' . $reason : '');
        }
        if ($request->input('status') === 'revoked') {
            return 'Revoked certification "' . $name . '"';
        }
        if ($request->has('status')) {
            return 'Set certification "' . $name . '" to ' . (self::STATUS_LABELS[$request->input('status')] ?? $request->input('status'));
        }

        return 'Updated certification "' . $name . '"';
    }

    private function fileUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        try {
            return Storage::disk('digitalocean')->url($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function firstNumeric($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        foreach (array_map('trim', explode(',', (string) $value)) as $part) {
            if (is_numeric($part)) {
                return (int) $part;
            }
        }

        return null;
    }

    private function humanDate($value): ?string
    {
        return CertificationCompliance::humanDate($value);
    }
}
