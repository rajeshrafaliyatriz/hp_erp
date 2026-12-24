<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Controller;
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
 * THE EMPLOYEE'S OWN CERTIFICATIONS - and nobody else's.
 *
 * ── PL4a (7 Dec 2026, owner decision DEC20 = A): A PERSON MAY SUBMIT THEIR OWN CREDENTIAL ─
 *
 * This controller used to be read-only ("HR remains the issuer of record"). It now also lets the person put a credential they hold on the register - waiting for HR to verify - and
 * change or withdraw it while it waits: `store`, `update`, `destroy` and `storeDocument`. The design above is unchanged and is what makes this safe: NONE of them takes a subject.
 * The holder is the caller, `created_by` is the caller, the organisation is the token's, the verification state is born `pending` and only HR's update path can move it. A `user_id`,
 * `verification_status`, `status` or `created_by` in the request is never read. The rules that have no HTTP in them live in App\Support\Competency\MyCredential (what "their own"
 * means, the order of refusals, the status that follows the valid-until date); the attach-a-file code is the HR path's own (CredentialDocuments).
 *
 * The writes return the same item shape as the list, so the screen can show what the server saved rather than what it sent.
 *
 * ── (the original read-only design, kept) ───────────────────────────────────
 *
 * ── WHY THIS EXISTS AT ALL ──────────────────────────────────────────────────
 *
 * The Certification & Compliance Center has a "My Certifications" TAB. A tab
 * cannot express ownership. Its filter is `user_id_filter: user.id` sent from
 * the browser, over an endpoint that accepts any id it is handed - so the tab
 * is a convenience, not a boundary, and the screen it sits on is an admin
 * surface that can create, edit, verify, revoke and delete anyone's records.
 *
 * That leaves an administrator with no good option. Grant the module to an
 * employee so they can see their own certificate, and they can also edit a
 * colleague's. Withhold it, and they cannot see their own at all. Both answers
 * are wrong, which is the sign the capability was in the wrong place.
 *
 * ── THE SECURITY DESIGN IS THE SIGNATURE, NOT A CHECK ───────────────────────
 *
 * This endpoint TAKES NO SUBJECT PARAMETER. Same principle as
 * MyCapabilityController, quoted from its docblock because it is exactly right:
 *
 *     AN ENDPOINT THAT ACCEPTS NO user_id CANNOT BE MADE TO RETURN SOMEBODY
 *     ELSE'S DATA. There is no parameter to tamper with, no id to guess, and no
 *     authorisation rule that can be got wrong later, because there is no
 *     decision being made.
 *
 * A `user_id` in the request is IGNORED, not refused. A stale value in a
 * caller's localStorage is common and must not lock a legitimate employee out;
 * ignoring it is equally safe because it never reaches a query.
 *
 * ── WHY DOCUMENTS ARE EMBEDDED RATHER THAN FETCHED PER ROW ──────────────────
 *
 * The obvious build was to reuse GET /certifications/{id}/documents for the
 * download links. That endpoint is tenant-scoped only: it checks the
 * certification belongs to the caller's institute, not to the caller. Pointing
 * an employee screen at it would hand every employee a working read of any
 * colleague's evidence, one id at a time - reintroducing on the employee
 * surface the exact hole this controller exists to avoid.
 *
 * So the documents come back inside this response, for certification ids that
 * were themselves derived from the caller's own rows. The employee page needs
 * no other endpoint, and there is no id for it to pass.
 *
 * ── WHY IT DOES NOT COMPUTE COMPLIANCE ITSELF ───────────────────────────────
 *
 * CertificationCompliance does that, and CertificationController now calls the
 * same class. If this controller re-implemented the ladder, HR and the employee
 * could disagree about whether the same credential is valid - and nobody would
 * catch it, because the two screens are never open side by side.
 *
 * R20 - THE CHAIN THIS RELIES ON:
 *   route     routes/api.php, api.token guarded - any authenticated employee
 *   identity  competencyContext() -> resolveApiIdentity(), token only
 *   subject   THE CALLER. Never a request field.
 *   writes    only the caller's OWN, still-waiting submissions (PL4a). HR remains the issuer of record: it alone verifies, rejects, revokes or deletes a verified credential.
 */
class MyCertificationsController extends Controller
{
    use ResolvesCompetencyContext;

    private const TABLE = 's_competency_certifications';
    private const EVIDENCE = 's_competency_evidence';

    /**
     * An employee holds a handful of credentials, not hundreds, so this is
     * unpaginated on purpose - a pager over four rows is noise. The cap is a
     * backstop against a data-entry accident, and when it bites the response
     * says so rather than quietly showing a prefix.
     */
    private const MAX_ROWS = 200;

    /** GET /competency/my-certifications */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        // THE SUBJECT IS THE CALLER, from the resolved identity. No request
        // field is consulted here and there must never be one.
        $me = (int) $context['user_id'];

        if ($me <= 0) {
            return response()->json(['status' => 0, 'message' => 'Unable to identify your record.'], 401);
        }

        $rows = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->where('user_id', $me)
            ->whereNull('deleted_at')
            /*
             * Soonest expiry first, and rows that never expire last rather than
             * first. An employee opens this page to answer "what do I need to
             * renew", so the thing needing action has to be at the top; MySQL
             * sorts NULL first by default, which would bury it.
             */
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END, expiry_date ASC, id DESC')
            ->limit(self::MAX_ROWS + 1)
            ->get();

        $truncated = $rows->count() > self::MAX_ROWS;
        if ($truncated) {
            $rows = $rows->take(self::MAX_ROWS);
        }

        $documents = $this->documentsFor($rows->pluck('id')->all(), $sid);

        $items = $rows->map(fn ($r) => $this->present($r, $documents[(int) $r->id] ?? [], $me, $sid))->values()->all();

        return response()->json([
            'status'  => 1,
            'message' => 'Certifications fetched successfully',
            'data'    => $items,
            // Counted off the rows returned, not queried separately, so the
            // tiles can never disagree with the list under them.
            'summary' => $this->summarise($items),
            'meta'    => [
                'total'     => count($items),
                'truncated' => $truncated,
                // QF14: the "expiring soon" window the rows were classified with (the organisation's own number, else 90), so the screen never types a number into its own label.
                'window_days' => CertificationCompliance::expiringDays($sid),
            ],
        ]);
    }

    /* ================================================================== *
     * PL4a - the person's own submissions
     * ================================================================== */

    /** Column => the label the Audit Center's Change Summary shows (the HR path's words). */
    private const CHANGE_LABELS = [
        'name'               => 'Certification Name',
        'issuing_body'       => 'Issuing Body',
        'certification_type' => 'Certification Type',
        'credential_id'      => 'Credential ID',
        'competency_id'      => 'Linked Competency',
        'status'             => 'Status',
        'issued_date'        => 'Issued Date',
        'expiry_date'        => 'Expiry Date',
        'notes'              => 'Notes',
    ];

    /**
     * POST /competency/my-certifications
     *
     * The caller puts a credential they hold on the register. It is born `pending` (waiting for HR) and held by, created by and attributed to the caller; nothing in the request can
     * change that. The valid-until date is optional ("Leave empty if it never expires") and the status follows it.
     */
    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $me = (int) $context['user_id'];

        if ($me <= 0) {
            return response()->json(['status' => 0, 'message' => 'Unable to identify your record.'], 401);
        }

        $validator = Validator::make($request->all(), MyCredential::rules(false), MyCredential::messages());
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->first(), $validator->errors());
        }

        $given = MyCredential::given($request);
        $problem = MyCredential::rangeProblem($given['issued_date'] ?? null, $given['expiry_date'] ?? null)
            ?? MyCredential::competencyProblem($sid, $given['competency_id'] ?? null);
        if ($problem !== null) {
            return $this->invalid($problem);
        }

        // A backstop against a runaway script: the list the screen reads stops at the same number, so a person must never be able to hold credentials they cannot see.
        $held = DB::table(self::TABLE)->where('sub_institute_id', $sid)->where('user_id', $me)->whereNull('deleted_at')->count();
        if ($held >= MyCredential::MAX_PER_PERSON) {
            return $this->invalid('You already hold ' . MyCredential::MAX_PER_PERSON . ' credentials on the register, which is the most this page can show. Ask HR if you need more.');
        }

        // The department and role come from the person, so the register's Department filter and the department-scoped requirements find the row.
        $placement = CredentialPlacement::for($me, $sid);

        $id = DB::table(self::TABLE)->insertGetId([
            'sub_institute_id'    => $sid,
            'name'                => $given['name'],
            'user_id'             => $me,
            'competency_id'       => $given['competency_id'] ?? null,
            'issuing_body'        => $given['issuing_body'] ?? null,
            'certification_type'  => $given['certification_type'] ?? null,
            'credential_id'       => $given['credential_id'] ?? null,
            'department_id'       => $placement['department_id'],
            'jobrole'             => $placement['jobrole'],
            'jobrole_id'          => $placement['jobrole_id'],
            'status'              => MyCredential::statusFor($given['expiry_date'] ?? null),
            // A credential must never verify itself: it is born pending and only HR's update path (which stamps verified_by / verified_at) can move it.
            'verification_status' => 'pending',
            'issued_date'         => $given['issued_date'] ?? null,
            'expiry_date'         => $given['expiry_date'] ?? null,
            'notes'               => $given['notes'] ?? null,
            'created_by'          => $me,
            'updated_by'          => $me,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        $this->logCompetencyActivity(
            $sid,
            $me,
            MyCredential::SUBMITTED_ACTION,
            'Submitted credential "' . $given['name'] . '" for verification',
            'certification',
            $id,
            $given['name']
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Credential submitted for verification',
            'data'    => $this->itemFor($id, $sid, $me),
        ], 201);
    }

    /**
     * PUT /competency/my-certifications/{id}
     *
     * Only the caller's own submission, only while it waits. Only the keys sent are written; a `user_id`, `verification_status`, `status` or `created_by` in the body is not read.
     */
    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $me = (int) $context['user_id'];

        $row = $this->ownWaitingRow($id, $sid, $me);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        $validator = Validator::make($request->all(), MyCredential::rules(true), MyCredential::messages());
        if ($validator->fails()) {
            return $this->invalid($validator->errors()->first(), $validator->errors());
        }

        $given = MyCredential::given($request);
        $issued = array_key_exists('issued_date', $given) ? $given['issued_date'] : $row->issued_date;
        $expiry = array_key_exists('expiry_date', $given) ? $given['expiry_date'] : $row->expiry_date;

        $problem = MyCredential::rangeProblem($issued, $expiry)
            ?? MyCredential::competencyProblem($sid, $given['competency_id'] ?? null, $row->competency_id);
        if ($problem !== null) {
            return $this->invalid($problem);
        }

        $update = $given;
        if (array_key_exists('expiry_date', $given)) {
            $update['status'] = MyCredential::statusAfterEdit($row->status, $expiry);
        }
        $update['updated_by'] = $me;
        $update['updated_at'] = now();

        DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $sid)->update($update);

        $this->logCompetencyActivity(
            $sid,
            $me,
            'updated_certification',
            'Updated their own credential "' . ($given['name'] ?? $row->name) . '"',
            'certification',
            (int) $row->id,
            $given['name'] ?? $row->name,
            $this->diffChanges($row, $update, self::CHANGE_LABELS)
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Credential updated',
            'data'    => $this->itemFor((int) $row->id, $sid, $me),
        ]);
    }

    /**
     * DELETE /competency/my-certifications/{id}
     *
     * Withdraws the caller's own waiting submission (soft delete, like every delete in the register) together with the files attached to it, so a withdrawn credential leaves
     * nothing searchable behind.
     */
    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $me = (int) $context['user_id'];

        $row = $this->ownWaitingRow($id, $sid, $me);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        DB::table(self::TABLE)->where('id', $row->id)->where('sub_institute_id', $sid)->update([
            'deleted_at' => now(),
            'deleted_by' => $me,
        ]);

        $documentIds = DB::table(self::EVIDENCE)
            ->where('sub_institute_id', $sid)
            ->where('certification_id', $row->id)
            ->whereNull('deleted_at')
            ->pluck('id')->all();

        if ($documentIds !== []) {
            DB::table(self::EVIDENCE)->whereIn('id', $documentIds)->update(['deleted_at' => now(), 'deleted_by' => $me]);
            foreach ($documentIds as $documentId) {
                CredentialDocuments::unindex((int) $documentId);
            }
        }

        $this->logCompetencyActivity(
            $sid,
            $me,
            'deleted_certification',
            'Deleted their own credential "' . $row->name . '"',
            'certification',
            (int) $row->id,
            $row->name
        );

        return response()->json(['status' => 1, 'message' => 'Credential deleted']);
    }

    /**
     * POST /competency/my-certifications/{id}/documents
     *
     * A file or a link on the caller's own waiting submission - the same storage, size and type rules as HR's attach (CredentialDocuments).
     */
    public function storeDocument(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $me = (int) $context['user_id'];

        $row = $this->ownWaitingRow($id, $sid, $me);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        $stored = CredentialDocuments::store($request, $sid, $row, $me);
        if ($stored instanceof JsonResponse) {
            return $stored;
        }

        $this->logCompetencyActivity(
            $sid,
            $me,
            'added_certification_document',
            'Attached document "' . $request->input('title') . '" to their credential "' . $row->name . '"',
            'certification',
            (int) $row->id,
            $request->input('title')
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Document added successfully',
            'data'    => ['id' => $stored],
        ], 201);
    }

    /**
     * GET /competency/my-certifications/{id}/certificate   (PL4c)
     *
     * The PDF of a credential the caller HOLDS, once HR has verified it. It takes no subject, like every route here: the holder is the token's owner. Unlike an edit, a download needs only
     * that the person holds the credential (HR-recorded rows are listed on this page too and nothing is changed). Order of refusals: another organisation's or a missing row 404, a
     * colleague's row 403 (never 409, so a colleague's pending state is not revealed), then 409 with a sentence when it is not verified or is revoked. One audit row with the person as actor.
     */
    public function certificate(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $me = (int) $context['user_id'];

        if ($me <= 0) {
            return response()->json(['status' => 0, 'message' => 'Unable to identify your record.'], 401);
        }

        $row = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();

        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Credential not found'], 404);
        }
        if ((int) $row->user_id !== $me) {
            return response()->json(['status' => 0, 'message' => 'You can only download the certificate of your own credentials.'], 403);
        }

        $refusal = CredentialCertificate::refusal($row, $sid);
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal[1]], $refusal[0]);
        }

        try {
            $pdf = CredentialCertificate::pdf($row, $sid);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Credential certificate not produced', ['certification' => (int) $row->id, 'error' => $e->getMessage()]);

            return response()->json(['status' => 0, 'message' => 'The certificate could not be produced. Try again, or ask HR if it keeps failing.'], 500);
        }

        $this->logCompetencyActivity(
            $sid,
            $me,
            CredentialCertificate::ACTION,
            CredentialCertificate::auditDescription($row, '', true),
            'certification',
            (int) $row->id,
            $row->name
        );

        return response($pdf, 200, CredentialCertificate::headers($pdf, CredentialCertificate::filename($row)));
    }

    /**
     * The caller's own submission that still waits for HR, or the refusal to send back: 404 (another organisation's or a missing row - decided by the tenant-scoped query, so an
     * id cannot be probed across organisations), then 403 / 409 from MyCredential::refusal.
     *
     * @return object|JsonResponse
     */
    private function ownWaitingRow($id, int $sid, int $me)
    {
        if ($me <= 0) {
            return response()->json(['status' => 0, 'message' => 'Unable to identify your record.'], 401);
        }

        $row = DB::table(self::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();

        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Credential not found'], 404);
        }

        $refusal = MyCredential::refusal($row, $me);
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal[1]], $refusal[0]);
        }

        return $row;
    }

    private function invalid(string $message, $errors = null): JsonResponse
    {
        return response()->json(array_filter(['status' => 0, 'message' => $message, 'errors' => $errors], fn ($v) => $v !== null), 422);
    }

    /** The saved row, in the shape the list uses. */
    private function itemFor(int $id, int $sid, int $me): ?array
    {
        $row = DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $sid)->first();

        return $row ? $this->present($row, $this->documentsFor([$id], $sid)[$id] ?? [], $me, $sid) : null;
    }

    /**
     * One credential as the screen reads it. Every key the list always had is unchanged; the four new ones are additive (an older screen ignores them): `can_edit` (still the
     * person's to change: their own submission, still waiting), `submitted_by_me` (they put it in, as opposed to HR), `rejection_reason` (what HR wrote when it rejected it, or null),
     * `verified_on` (the date HR decided).
     *
     * @return array<string, mixed>
     */
    private function present($r, array $documents, int $me, int $sid): array
    {
        $state = CertificationCompliance::state($r, $sid);

        return [
            'id'                  => (int) $r->id,
            'name'                => $r->name,
            'issuing_body'        => $r->issuing_body,
            'certification_type'  => $r->certification_type,
            'credential_id'       => $r->credential_id,
            'competency_id'       => $r->competency_id ? (int) $r->competency_id : null,
            'status'              => $r->status,
            'status_label'        => CertificationCompliance::statusLabel($r->status),
            'compliance'          => $state['label'],
            'compliance_key'      => $state['key'],
            'compliance_reason'   => $state['reason'],
            /*
             * Whether HR has verified it. The employee should see this -
             * "submitted but not yet verified" is the state they most often
             * need to chase - but they cannot change it from here.
             */
            'verification_status' => $r->verification_status,
            'issued_date'         => $r->issued_date,
            'expiry_date'         => $r->expiry_date,
            'issued_date_label'   => CertificationCompliance::humanDate($r->issued_date),
            'expiry_date_label'   => CertificationCompliance::humanDate($r->expiry_date),
            'days_to_expiry'      => CertificationCompliance::daysToExpiry($r->expiry_date),
            'notes'               => $r->notes,
            'documents'           => $documents,
            // PL4a, additive:
            'can_edit'            => MyCredential::canEdit($r, $me),
            'submitted_by_me'     => (int) ($r->created_by ?? 0) === $me,
            'rejection_reason'    => MyCredential::rejectionReason($r->verification_status, $r->notes),
            'verified_on'         => in_array($r->verification_status, ['verified', 'rejected'], true) ? CertificationCompliance::humanDate($r->verified_at ?? null) : null,
        ];
    }

    /**
     * Attached files, grouped by certification id.
     *
     * @param  array<int, mixed>  $certificationIds  Already known to be the caller's own.
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function documentsFor(array $certificationIds, int $sid): array
    {
        if ($certificationIds === []) {
            return [];
        }

        $rows = DB::table(self::EVIDENCE)
            ->where('sub_institute_id', $sid)
            ->whereIn('certification_id', $certificationIds)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->get();

        $grouped = [];

        foreach ($rows as $r) {
            $url = $r->file_path ? $this->fileUrl($r->file_path) : null;

            $grouped[(int) $r->certification_id][] = [
                'id'            => (int) $r->id,
                'title'         => $r->title,
                'evidence_type' => $r->evidence_type,
                'file_name'     => $r->file_name,
                /*
                 * `url` is what the download button uses: an uploaded file when
                 * there is one, otherwise the external link the record carries.
                 * Null means the row exists but points nowhere - the button has
                 * to be disabled rather than linking to "null".
                 */
                'url'           => $url ?: $r->link,
                'is_file'       => $url !== null,
                'uploaded_on'   => CertificationCompliance::humanDate($r->created_at),
            ];
        }

        return $grouped;
    }

    /**
     * The tiles above the list.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, int>
     */
    private function summarise(array $items): array
    {
        $summary = ['total' => count($items), 'compliant' => 0, 'expiring' => 0, 'non_compliant' => 0];

        foreach ($items as $item) {
            $key = $item['compliance_key'];
            if (isset($summary[$key])) {
                $summary[$key]++;
            }
        }

        return $summary;
    }

    private function fileUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        try {
            return Storage::disk('digitalocean')->url($path);
        } catch (\Throwable $e) {
            // A misconfigured disk must not take the whole page down; the row
            // simply comes back with no download target.
            return null;
        }
    }
}
