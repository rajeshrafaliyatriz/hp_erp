<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Talent\BulkApplicationService;
use App\Services\Talent\BulkBatchRefused;
use App\Services\Talent\BulkEmailBatch;
use App\Services\Talent\BulkRecruitingSchema;
use App\Services\Talent\CandidateMessageRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Bulk actions on candidates, from the Recruitment screen's selection bar (22 Dec 2026): who can be a recruiter, the tags in use, assign a recruiter, add / remove tags,
 * and send one e-mail to many candidates. The contract is Docs/talent-management/BULK-ACTIONS-CONTRACT.md; the work is in BulkApplicationService.
 *
 * ── WHAT THIS CLASS DECIDES ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Who is calling and for which organisation (the token, never the request: ResolvesApiIdentity), whether the database has the new tables yet (409 when it has not), and
 * whether the request is well formed (422 with ONE plain sentence). Which candidates it applies to is the service's job, inside the caller's organisation.
 *
 * The routes (routes/api.php) carry `profile:admin,hr,recruiter`, the same tier that edits an application today, and the e-mail route is throttled on top (per person: see the line
 * in routes/api.php and App\Http\Middleware\ThrottleByTokenOwner).
 *
 * Envelope: `{status: 1|0, message, data}`.
 */
class BulkApplicationController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly BulkApplicationService $service)
    {
    }

    /** GET /api/talent/recruiters - who can be chosen as a recruiter: name and role only, no e-mail. */
    public function recruiters(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return $this->ok('Recruiters fetched.', $this->service->recruiters($identity['sub_institute_id']));
    }

    /** GET /api/talent/application-tags - the tags in use in this organisation, most used first. */
    public function tags(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! BulkRecruitingSchema::hasTagsTable()) {
            return $this->notReady();
        }

        return $this->ok('Tags fetched.', $this->service->tagCounts($identity['sub_institute_id']));
    }

    /** POST /api/talent/applications/bulk/recruiter - `{application_ids: int[1..200], recruiter_id: int|null}`; null removes the recruiter. */
    public function assignRecruiter(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! BulkRecruitingSchema::hasRecruiterColumn()) {
            return $this->notReady();
        }

        $validator = Validator::make($request->all(), [
            'application_ids' => ['required', 'array', 'min:1', 'max:' . BulkApplicationService::MAX_IDS],
            'application_ids.*' => ['integer', 'min:1'],
            'recruiter_id' => ['present', 'nullable', 'integer', 'min:1'],
        ], $this->messages(BulkApplicationService::MAX_IDS) + [
            'recruiter_id.present' => 'Choose a recruiter, or send null to remove the recruiter.',
            'recruiter_id.integer' => 'Choose a recruiter from the list.',
            'recruiter_id.min' => 'Choose a recruiter from the list.',
        ]);

        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first());
        }

        $tenant = $identity['sub_institute_id'];
        $recruiterId = $request->input('recruiter_id');
        $recruiterId = $recruiterId === null ? null : (int) $recruiterId;

        // somebody who is not an ACTIVE Recruiter / HR Manager of THIS organisation is refused outright: the screen only ever offers the roster
        if ($recruiterId !== null && ! $this->service->isRecruiterOfTenant($tenant, $recruiterId)) {
            return $this->refuse('Choose an active Recruiter or HR Manager from your hiring team.');
        }

        $result = $this->service->assignRecruiter($tenant, $identity['user_id'], $request->input('application_ids'), $recruiterId);

        // for the Audit log: how many candidates, and the recruiter by name (nobody else is named)
        $this->tellAudit(
            $request,
            '(' . ($recruiterId === null ? 'recruiter removed' : 'recruiter ' . ($this->recruiterName($tenant, $recruiterId) ?? 'chosen from the hiring team')) . ': ' . self::candidates($result['updated']) . ')',
            ['candidates' => $result['updated'], 'skipped' => count($result['skipped'])]
        );

        return $this->ok(
            ($recruiterId === null ? 'Recruiter removed from ' : 'Recruiter assigned to ') . $result['updated'] . ' ' . ($result['updated'] === 1 ? 'candidate' : 'candidates') . '.',
            $result
        );
    }

    /** POST /api/talent/applications/bulk/tags - `{application_ids: int[1..200], add?: string[], remove?: string[]}`. */
    public function changeTags(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! BulkRecruitingSchema::hasTagsTable()) {
            return $this->notReady();
        }

        $limit = BulkApplicationService::MAX_TAGS_PER_CANDIDATE;
        $validator = Validator::make($request->all(), [
            'application_ids' => ['required', 'array', 'min:1', 'max:' . BulkApplicationService::MAX_IDS],
            'application_ids.*' => ['integer', 'min:1'],
            'add' => ['nullable', 'array', 'max:' . $limit],
            'add.*' => ['string'],
            'remove' => ['nullable', 'array', 'max:' . $limit],
            'remove.*' => ['string'],
        ], $this->messages(BulkApplicationService::MAX_IDS) + [
            'add.array' => 'The tags to add must be a list.',
            'add.max' => "Add at most {$limit} tags at a time.",
            'add.*.string' => 'Each tag must be text.',
            'remove.array' => 'The tags to remove must be a list.',
            'remove.max' => "Remove at most {$limit} tags at a time.",
            'remove.*.string' => 'Each tag must be text.',
        ]);

        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first());
        }

        [$add, $problem] = $this->tagList($request->input('add'));
        if ($problem !== null) {
            return $this->refuse($problem);
        }

        [$remove, $problem] = $this->tagList($request->input('remove'));
        if ($problem !== null) {
            return $this->refuse($problem);
        }

        if ($add === [] && $remove === []) {
            return $this->refuse('Choose at least one tag to add or remove.');
        }

        if (array_intersect_key($add, $remove) !== []) {
            return $this->refuse('The same tag cannot be added and removed in one go.');
        }

        $result = $this->service->changeTags($identity['sub_institute_id'], $identity['user_id'], $request->input('application_ids'), array_values($add), array_values($remove));

        // for the Audit log: how many candidates and how many tags each way, never a tag's name
        $this->tellAudit(
            $request,
            '(' . self::candidates($result['updated']) . ': ' . implode(', ', array_filter([$add === [] ? '' : 'adding ' . self::tagsPhrase(count($add)), $remove === [] ? '' : 'removing ' . self::tagsPhrase(count($remove))])) . ')',
            ['candidates' => $result['updated'], 'skipped' => count($result['skipped'])]
        );

        return $this->ok('Tags updated for ' . $result['updated'] . ' ' . ($result['updated'] === 1 ? 'candidate' : 'candidates') . '.', $result);
    }

    /**
     * POST /api/talent/applications/bulk/email - `{application_ids: int[1..50], subject: 1..150 without line breaks, body: 1..5000, batch_id?: uuid}`.
     *
     * Plain text, one send per candidate, a row in the log for each. A closed mail gate sends nothing and says so (`mail_open: false`).
     *
     * `batch_id` is a UUID the screen makes once per dialog opening. With it, the same request again returns the stored answer with `replayed: true` and sends nothing; while the first
     * one is still going the repeat is a 409; after a crash a repeat sends only the recipients that are not done; the same id with another message or list is a 409; and
     * `GET .../bulk/email/{batch_id}` says what was sent, failed and not tried so far. Without it the server makes the id and each request is its own batch. One e-mail per distinct
     * address in a batch, and three failed sends in a row stop it (`not_attempted` names the candidates it left alone). Rules and the state are in BulkEmailBatch / BulkApplicationService.
     */
    public function sendEmail(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        if (! BulkRecruitingSchema::hasMessagesTable()) {
            return $this->notReady();
        }

        $validator = Validator::make($request->all(), [
            'application_ids' => ['required', 'array', 'min:1', 'max:' . BulkApplicationService::MAX_EMAIL_IDS],
            'application_ids.*' => ['integer', 'min:1'],
            'subject' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'batch_id' => ['nullable', 'string', 'uuid'],
        ], $this->messages(BulkApplicationService::MAX_EMAIL_IDS) + [
            'subject.required' => 'Write a subject.',
            'subject.max' => 'The subject can be at most 150 characters.',
            'body.required' => 'Write a message.',
            'body.max' => 'The message can be at most 5000 characters.',
            'batch_id.string' => 'The batch reference is not valid. Please close this window and try again.',
            'batch_id.uuid' => 'The batch reference is not valid. Please close this window and try again.',
        ]);

        if ($validator->fails()) {
            return $this->refuse($validator->errors()->first());
        }

        $subject = (string) $request->input('subject');
        $body = (string) $request->input('body');

        // The subject becomes a mail header. A line break in it would let the text after it be read as ANOTHER header (a hidden Bcc, a forged From): header injection.
        if (preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            return $this->refuse('The subject cannot contain line breaks.');
        }

        $unknown = CandidateMessageRenderer::unknownDetails($subject, $body);
        if ($unknown !== []) {
            return $this->refuse(
                'These details are not known: ' . implode(', ', $unknown) . '. You can use {candidate_name}, {position} and {company_name}.',
                ['unknown_details' => $unknown]
            );
        }

        $tenant = $identity['sub_institute_id'];

        if (in_array('company_name', CandidateMessageRenderer::usedDetails($subject, $body), true) && $this->service->companyName($tenant) === '') {
            return $this->refuse('Your organisation has no company name on record, so {company_name} cannot be filled in. Remove it from the message or set the name first.');
        }

        // up to 50 sends in a row, each a conversation with a mail server
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $batchId = trim((string) $request->input('batch_id')) ?: null;

        try {
            $result = $this->service->sendEmail($tenant, $identity['user_id'], $request->input('application_ids'), $subject, $body, $batchId);
        } catch (BulkBatchRefused $refused) {
            return response()->json(['status' => 0, 'message' => $refused->getMessage(), 'data' => null], $refused->status);
        }

        // for the Audit log: the subject line as the sender wrote it (before any detail is merged in, so no candidate's name is in it, and an address typed into it is left out) and the
        // counts. Never the message, a recipient or a result line. A batch answered from its record (`replayed`) is not an action: the floor writes nothing for it, whatever is handed here.
        $notTried = count($result['not_attempted']);
        $this->tellAudit(
            $request,
            '(subject "' . self::subjectForAudit($subject) . '": ' . ($result['mail_open']
                ? $result['counts']['sent'] . ' sent, ' . $result['counts']['not_sent'] . ' not sent, ' . $result['counts']['failed'] . ' failed' . ($notTried > 0 ? ', stopped early with ' . $notTried . ' not tried' : '')
                : "nothing sent, the organisation's e-mail is switched off") . ')',
            $result['mail_open'] ? ['sent' => $result['counts']['sent'], 'not_sent' => $result['counts']['not_sent'], 'failed' => $result['counts']['failed']] : []
        );

        $message = $result['mail_open']
            ? $result['counts']['sent'] . ' sent, ' . $result['counts']['not_sent'] . ' not sent, ' . $result['counts']['failed'] . ' failed.'
            : "Your organisation's e-mail is switched off, so nothing was sent.";

        $notTried = count($result['not_attempted']);
        if ($result['mail_open'] && $notTried > 0) {
            $message .= ' Sending stopped after ' . BulkEmailBatch::STOP_AFTER_FAILURES . ' failed sends in a row, so ' . $notTried . ($notTried === 1 ? ' candidate was' : ' candidates were') . ' not tried.';
        }

        if ($result['replayed']) {
            $message = 'This batch had already been processed, so nothing was sent again. ' . $message;
        }

        return $this->ok($message, $result);
    }

    /**
     * GET /api/talent/applications/bulk/email/{batch_id} - what a batch has sent, failed and not tried so far, by name: `{state: finished|running|interrupted, counts, results,
     * not_attempted, ...}` as the batch answered. 404 when this organisation has no such batch (a batch is kept for 24 hours). Same gate as the POST; changes nothing.
     */
    public function emailBatch(Request $request, string $batch_id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $batch = Str::isUuid($batch_id) ? $this->service->emailBatchStatus($identity['sub_institute_id'], $batch_id) : null;

        if ($batch === null) {
            return response()->json(['status' => 0, 'message' => BulkApplicationService::BATCH_NOT_FOUND, 'data' => null], 404);
        }

        return $this->ok('Batch fetched.', $batch);
    }

    /**
     * The tags of one list, normalised and checked, keyed by their case-insensitive key so the same tag twice (in any capitals) is one tag.
     *
     * @return array{0: array<string, string>, 1: ?string}  the tags, and the first problem found (null when there is none)
     */
    private function tagList(mixed $raw): array
    {
        $tags = [];

        foreach ((array) $raw as $item) {
            $tag = BulkApplicationService::normaliseTag((string) $item);

            if (($problem = BulkApplicationService::tagProblem($tag)) !== null) {
                return [[], $problem];
            }

            $tags[BulkApplicationService::tagKey($tag)] ??= $tag;
        }

        return [$tags, null];
    }

    // ── what the Audit log is told ───────────────────────────────────────────

    /**
     * What only this controller knows, for the typed events of the three bulk routes (23 Dec 2026): ONE plain phrase (`detail`, which the catalogue sentences read) and plain numbers, handed
     * to the floor with the request attribute `audit.floor.with`. Never a candidate, a recipient, an address, a tag's name or the text of a message: how many, which recruiter, and the
     * subject line the sender wrote.
     *
     * @param  array<string, int>  $numbers
     */
    private function tellAudit(Request $request, string $detail, array $numbers = []): void
    {
        $request->attributes->set('audit.floor.with', ['detail' => $detail] + $numbers);
    }

    /** The name of a recruiter of the roster, or null when the roster does not hold them (the caller has checked it, so this is only a guard). */
    private function recruiterName(int $tenant, int $userId): ?string
    {
        foreach ($this->service->recruiters($tenant) as $row) {
            if ((int) $row['user_id'] === $userId) {
                return (string) $row['name'];
            }
        }

        return null;
    }

    private static function candidates(int $count): string
    {
        return $count . ($count === 1 ? ' candidate' : ' candidates');
    }

    private static function tagsPhrase(int $count): string
    {
        return $count . ($count === 1 ? ' tag' : ' tags');
    }

    /** The subject as the sender wrote it, one line of at most 150 characters (the validation has seen to that), with anything that looks like an address left out. */
    private static function subjectForAudit(string $subject): string
    {
        return trim((string) preg_replace('/\S+@\S+/u', '(address left out)', $subject));
    }

    // ── answers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param mixed $data */
    private function ok(string $message, $data): JsonResponse
    {
        return response()->json(['status' => 1, 'message' => $message, 'data' => $data]);
    }

    /** 422 with one plain sentence. @param array<string, mixed>|null $data */
    private function refuse(string $message, ?array $data = null): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message, 'data' => $data], 422);
    }

    /** The migration has not been applied on this host: the endpoints cannot work yet, and say so instead of failing with an SQL error. */
    private function notReady(): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => BulkRecruitingSchema::NOT_READY_MESSAGE, 'data' => null], 409);
    }

    /** @return array<string, string> */
    private function messages(int $max): array
    {
        return [
            'application_ids.required' => 'Choose at least one candidate.',
            'application_ids.array' => 'Choose at least one candidate.',
            'application_ids.min' => 'Choose at least one candidate.',
            'application_ids.max' => "Choose at most {$max} candidates at a time.",
            'application_ids.*.integer' => 'The list of candidates is not valid.',
            'application_ids.*.min' => 'The list of candidates is not valid.',
        ];
    }
}
