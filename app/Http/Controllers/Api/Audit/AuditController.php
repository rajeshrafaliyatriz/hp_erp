<?php

namespace App\Http\Controllers\Api\Audit;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * THE AUDIT LOG API (docs/platform-services/audit-log/CONTRACT.md section 4).
 *
 * Who is asking and for which organisation comes from the token (ResolvesApiIdentity), never from the request. Every endpoint reads through the same Visibility scope, so
 * the list, the detail, one record's history, "my activity" and the export can never disagree about what a person may see.
 *
 * NOTE: a filter must never be called `type`: `type=api` is this product's transport marker and every front-end service sends it (see OrganizationSettingsController::audit).
 */
class AuditController extends Controller
{
    use ResolvesApiIdentity;

    private const FILTERS = [
        'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        'module' => ['sometimes', 'nullable', 'string', 'max:40'],
        'action' => ['sometimes', 'nullable', 'string', 'max:96'],
        'person_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        'actor_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        'subject_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        'q' => ['sometimes', 'nullable', 'string', 'max:100'],
        'mode' => ['sometimes', 'nullable', 'in:manual,automatic'],
        'outcome' => ['sometimes', 'nullable', 'in:success,failure,denied'],
        'tier' => ['sometimes', 'nullable', 'in:security,business,activity'],
        'cursor' => ['sometimes', 'nullable', 'string', 'max:200'],
        'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
    ];

    /**
     * The filter rules. `scope` is the module the person is working in (the Audit Log opened from a module's own dropdown): it must name a module view that exists
     * (config audit.groups), so a typo is an error and not a silently empty list. A scope only narrows what Visibility already allows; it can never widen it.
     */
    private function filterRules(): array
    {
        return ['scope' => ['sometimes', 'nullable', 'string', Rule::in(array_keys((array) config('audit.groups', [])))]] + self::FILTERS;
    }

    public function events(Request $request): JsonResponse
    {
        return $this->listing($request, 'central');
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listing($request, 'mine');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        $entry = (new AuditQuery($viewer))->find($id, 'central');

        return $entry === null ? $this->notFound() : response()->json(['status' => 1, 'data' => $entry]);
    }

    /** One event of "my activity": the same rule as the list (what I did, or what was done about me), and it needs no Audit right. */
    public function showMine(Request $request, int $id): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        $entry = (new AuditQuery($viewer))->find($id, 'mine');

        return $entry === null ? $this->notFound() : response()->json(['status' => 1, 'data' => $entry]);
    }

    /** One event of the history of ONE record: the subject guard first, and the event must really belong to that record. */
    public function showHistory(Request $request, int $id): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        $request->validate(['subject_type' => ['required', 'string', 'max:64'], 'subject_id' => ['required', 'integer', 'min:1']]);

        $type = (string) $request->input('subject_type');
        $subject = (int) $request->input('subject_id');

        if (! $viewer->canViewHistoryOf($type, $subject)) {
            return $this->notFound();
        }

        $filters = in_array($type, (array) config('audit.person_entities', []), true)
            ? ['about_person' => $subject]
            : ['subject_type' => $type, 'subject_id' => $subject];
        $entry = (new AuditQuery($viewer))->find($id, 'history', $filters);

        return $entry === null ? $this->notFound() : response()->json(['status' => 1, 'data' => $entry]);
    }

    /** The history of ONE record, for the tab or drawer inside a module. The guard asks what the record itself would ask. */
    public function history(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        $request->validate($this->filterRules() + [
            'subject_type' => ['required', 'string', 'max:64'],
            'subject_id' => ['required', 'integer', 'min:1'],
        ]);

        $type = (string) $request->input('subject_type');
        $id = (int) $request->input('subject_id');

        if (! $viewer->canViewHistoryOf($type, $id)) {
            return $this->notFound(); // a record you may not read answers like one that does not exist
        }

        $filters = $request->only(array_keys($this->filterRules()));
        $filters += in_array($type, (array) config('audit.person_entities', []), true)
            ? ['about_person' => $id]
            : ['subject_type' => $type, 'subject_id' => $id];

        return response()->json(['status' => 1, 'data' => (new AuditQuery($viewer))->page($filters, 'history')]);
    }

    public function facets(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        return $viewer === null ? $failure : response()->json(['status' => 1, 'data' => (new AuditQuery($viewer))->facets()]);
    }

    public function health(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request, $failure, false);

        return $viewer === null ? $failure : response()->json(['status' => 1, 'data' => (new AuditQuery($viewer))->health()]);
    }

    /** CSV of the filtered list. Only the full tier, and the export itself is written to the audit log first. */
    public function export(Request $request): JsonResponse|StreamedResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        if (! $viewer->isFullTier()) {
            return response()->json(['status' => 0, 'message' => 'Exporting the audit log is for administrators and auditors.'], 403);
        }

        $request->validate($this->filterRules());
        $filters = array_filter($request->only(array_keys($this->filterRules())), fn ($v) => $v !== null && $v !== '');
        $max = (int) config('audit.export_max_rows', 10000);

        // Audit the auditor: the export is recorded before a single row leaves.
        Audit::event('audit.exported')->tenant($viewer->tenantId)->actor($viewer->userId)->with(['rows' => 'up to ' . $max, 'filters' => $filters])->write();

        $query = new AuditQuery($viewer);
        $zone = (string) config('audit.display_timezone', 'Asia/Kolkata');

        return response()->streamDownload(function () use ($query, $filters, $max, $zone) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so a spreadsheet reads the names as UTF-8
            fputcsv($out, ['When', 'Module', 'Action', 'Who', 'Acting for', 'Record', 'What happened', 'Outcome', 'Detail recorded']);

            foreach ($query->export($filters, $max) as $e) {
                fputcsv($out, array_map([self::class, 'cell'], [
                    \Carbon\Carbon::parse($e['occurred_at'])->timezone($zone)->format('d M Y H:i:s'),
                    $e['module']['name'],
                    $e['action']['label'],
                    $e['actor']['name'] ?? '',
                    $e['actor']['acting_for']['name'] ?? '',
                    $e['subject']['name'] ?? '',
                    $e['summary'],
                    $e['outcome'],
                    $e['data_quality'] === 'full' ? 'full' : 'details not recorded',
                ]));
            }

            fclose($out);
        }, 'audit-log-' . now()->format('Ymd-His') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------------------------

    private function listing(Request $request, string $mode): JsonResponse
    {
        $viewer = $this->viewer($request, $failure);

        if ($viewer === null) {
            return $failure;
        }

        $request->validate($this->filterRules());

        return response()->json(['status' => 1, 'data' => (new AuditQuery($viewer))->page($request->only(array_keys($this->filterRules())), $mode)]);
    }

    /** @param JsonResponse|null $failure set when the caller cannot be served */
    private function viewer(Request $request, ?JsonResponse &$failure, bool $needFacts = true): ?AuditViewer
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            $failure = $identity;

            return null;
        }

        if ($needFacts && ! AuditSchema::hasFacts()) {
            $failure = response()->json([
                'status' => 0, 'code' => 'audit_not_installed',
                'message' => 'The audit log is not installed on this server yet. Ask the administrator to run the audit migration.',
            ], 503);

            return null;
        }

        return AuditViewer::fromIdentity($identity);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => 'Not found'], 404);
    }

    /** A spreadsheet runs a cell that starts with = + - or @ as a formula: neutralise it. */
    public static function cell(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
