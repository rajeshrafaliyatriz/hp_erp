<?php

namespace App\Services\Talent;

use App\Support\CandidateLink;
use App\Support\MailGate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE WAY A CANDIDATE IS SENT A TEST (Talent interviewer programme, wave 2, 26 Dec 2026): HR's "Invite", "Resend" and "Retake", and the rule that sends the next test after a clear pass.
 *
 * It was the body of `TalentAssessmentController::invite`; it is a service so that a person pressing a button and the rule that follows a pass walk the same code, and so that nothing about a
 * second kind of sender can drift from the first (the old design said "a second invite path" is the thing never to build).
 *
 * WHAT ONE CALL DOES
 *   1. finds the application (this organisation's) and the test it is for: the one HR named, else the NEXT test of the role's plan (test N + 1 only after N was passed);
 *   2. decides what this is: a NEW sitting, a RESEND (invited or started: a new link on the same row, progress and deadline kept) or a RETAKE (a finished test sat again: the old sitting is kept as
 *      the record). A finished test is never started over by a plain invitation: that asks for Retake;
 *   3. makes sure the test has its ONE PAPER (paperFor): the paper stored on the test when there is one, else, for a test that is written from the role's competencies, written ONCE and kept; a
 *      test HR writes by hand with no published paper refuses with "This test has no paper yet.". Every candidate of a test sits that paper, in an order of their own (the sitting's `question_order`);
 *   4. mints the link (CandidateAssessmentService::mint, which freezes the pass mark, the weight and the time limit on the sitting);
 *   5. sends the e-mail through deliver(), a seam of its own: nothing here talks to a mail server directly, and a mail that cannot go (the gate is closed, the candidate link would not open, the
 *      server refuses) never loses the link: HR is given it to copy.
 *
 * THE RULE'S OWN PATH (origin "rule") IS STRICTER: it sends nothing it cannot deliver. With the mail gate closed or an unset production FRONTEND_URL the candidate would be handed a sitting nobody
 * told them about, so the rule does not make one; the candidate stays at "passed, next test not sent" and appears under "Needs a decision" for a person. A refusal here is an ordinary answer, never an
 * exception, and the caller (afterDecision) swallows and logs whatever comes back: a candidate's submit never fails because of it.
 *
 * On a host that has not run 2027_02_04_100000 (RoundSchema) none of the new rules apply: the role's one template is used, a paper is written for every invitation, and a re-invitation starts the
 * sitting over, exactly as before.
 */
class CandidateInvitations
{
    /** A person pressed a button. */
    public const ORIGIN_PERSON = 'person';

    /** The tests' own rule, after a clear pass. */
    public const ORIGIN_RULE = 'rule';

    public function __construct(
        private CandidateAssessmentService $assessments,
        private RecruitmentAssessmentGenerator $generator,
    ) {
    }

    /**
     * @param  int|null  $blueprintId  the test to send (`talent_assessment_blueprints.id`); null = the next test of the role's plan for this application
     * @param  bool  $retake  let a candidate who already sat the test sit it again (the old sitting is kept)
     * @return array{ok: bool, status: int, code: ?string, message: string, data: array<string, mixed>}  `status` is the HTTP status a controller answers with
     */
    public function invite(int $applicationId, int $tenantId, ?int $actorId, ?int $blueprintId = null, bool $retake = false, string $origin = self::ORIGIN_PERSON): array
    {
        $application = DB::table('talent_job_applications')
            ->where('id', $applicationId)->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first(['id', 'first_name', 'email', 'candidate_id', 'job_id', 'status']);

        if (! $application) {
            return $this->refuse(404, 'not_found', 'Application not found.');
        }

        if (! $application->email) {
            return $this->refuse(422, 'no_email', 'This application has no email address, so an assessment link cannot be sent.');
        }

        $blueprint = $this->blueprintFor($application, $tenantId, $blueprintId);

        if (! $blueprint) {
            return $this->refuse(422, 'no_blueprint', 'No assessment blueprint matches this role. Create one first, then invite.');
        }

        $rounds = RoundSchema::available() && isset($blueprint->round_no);
        $roundNo = $rounds ? max(1, (int) $blueprint->round_no) : 1;
        $current = $rounds ? $this->assessments->currentSitting($applicationId, $tenantId, $roundNo) : null;
        $open = $current !== null && in_array($current->status, [CandidateAssessmentService::STATUS_INVITED, CandidateAssessmentService::STATUS_STARTED], true);
        $name = $this->nameOf($blueprint, $roundNo);

        if ($current !== null && $origin === self::ORIGIN_RULE) {
            return $this->refuse(409, 'already_sent', $name . ' was already sent.');
        }

        if ($current !== null && ! $open && ! $retake) {
            return $this->refuse(409, 'already_sat', 'This candidate has already sat ' . $name . '. Choose Retake to let them sit it again.');
        }

        // the rule sends only what it can deliver: with no way to tell the candidate, nobody is sent a test (a person decides, from "Needs a decision")
        if ($origin === self::ORIGIN_RULE && ($problem = $this->deliveryProblem($tenantId)) !== null) {
            return $this->refuse(422, 'not_deliverable', $problem);
        }

        $testId = 0;
        $strategy = null;
        $order = null;

        if ($open) {
            // a resend never changes the paper or the order a candidate has started on
            $testId = (int) $current->test_id;
            $strategy = $current->strategy ?? null;
        } else {
            $paper = $this->paperFor($blueprint, $tenantId, $actorId);

            if (isset($paper['error'])) {
                return $this->refuse($paper['error']['status'], $paper['error']['code'], $paper['error']['message']);
            }

            $testId = $paper['test_id'];
            $strategy = $paper['strategy'];
            $order = $rounds ? $this->shuffled($this->questionIds($testId, $tenantId)) : null;
        }

        try {
            $minted = $this->assessments->mint(
                $applicationId,
                $testId,
                (int) $blueprint->id,
                $tenantId,
                $actorId,
                // a sitting with a test number is keyed by its own id; the candidate's number is only kept beside it. Before rounds the old fallback (the application) is what keeps the engine key non-empty.
                $rounds ? ($application->candidate_id ? (int) $application->candidate_id : null) : ($application->candidate_id ? (int) $application->candidate_id : $applicationId),
                $strategy,
                ['retake' => $retake, 'question_order' => $order],
            );
        } catch (\DomainException $e) {
            return $this->refuse(409, 'already_sat', 'This candidate has already sat ' . $name . '. Choose Retake to let them sit it again.');
        } catch (QueryException) {
            return $this->refuse(409, 'busy', $name . ' was just sent. Reload the list.');
        }

        // Built from the FRONT END origin, not this API's - /assessment/{token}
        // is a Next.js page and Laravel has no route for it (F-89).
        $url = CandidateLink::to('assessment', $minted['token']);
        $plan = $rounds && ! empty($blueprint->jobrole_id) ? count($this->assessments->plan((int) $blueprint->jobrole_id, $tenantId)) : 1;
        try {
            $mail = $this->deliver($application, $url, $minted['expires_at'], $tenantId, [
                'round_no' => $rounds ? $roundNo : null, 'rounds_total' => $plan, 'name' => $name, 'mode' => $minted['mode'] ?? 'new',
            ]);
        } catch (\Throwable $e) {
            // the seam never throws by contract; if it ever does, the link is made and HR is given it: a mail problem is never a failed invitation
            Log::info('The assessment e-mail seam failed; the link stays with HR', ['application' => $applicationId, 'error' => $e->getMessage()]);
            $mail = ['sent' => false, 'error' => $e->getMessage()];
        }
        $mode = (string) ($minted['mode'] ?? 'new');

        return [
            'ok' => true,
            'status' => 200,
            'code' => null,
            'message' => $this->saidAfter($mode, (bool) $mail['sent']),
            'data' => [
                'application_id' => $applicationId,
                'test_id'        => $testId,
                'strategy'       => $strategy,
                'url'            => $url,
                'expires_at'     => $minted['expires_at']->toDateTimeString(),
                'email_sent'     => $mail['sent'],
                'email_error'    => $mail['error'],
                'sitting_id'     => $minted['id'],
                'mode'           => $mode,
                'blueprint_id'   => (int) $blueprint->id,
                'round_no'       => $rounds ? $roundNo : null,
                'attempt_no'     => $rounds ? (int) ($minted['attempt_no'] ?? 1) : null,
                'rounds_total'   => $plan,
                'origin'         => $origin,
            ],
        ];
    }

    // ── which test ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The test that governs this application.
     *
     * Explicit choice wins (an active test of this organisation); otherwise the posting's job role decides. Falls back to null rather than to "any active blueprint" - assessing a candidate
     * against a paper for a different role is worse than not assessing them. On a host with rounds the role's plan is walked in order and the answer is the NEXT test: the first one the
     * application has no current sitting for, or the first one whose sitting is not a pass (so a candidate who has not passed Test 1 is never silently sent Test 2); when every test is passed, the
     * last one (the caller then answers "already sat" and offers a retake).
     */
    public function blueprintFor(object $application, int $tenantId, $explicitId): ?object
    {
        $query = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $tenantId)->whereNull('deleted_at');

        if ($explicitId) {
            return $query->where('id', (int) $explicitId)->where('is_active', 1)->first();
        }

        $jobroleId = DB::table('talent_job_postings')
            ->where('id', $application->job_id)->where('sub_institute_id', $tenantId)
            ->value('jobrole_id');

        if (! $jobroleId) {
            return null;
        }

        $tests = $query->where('jobrole_id', $jobroleId)->where('is_active', 1)
            ->when(RoundSchema::blueprints(), fn ($q) => $q->orderBy('round_no'))->orderBy('id')->get();

        if ($tests->isEmpty() || ! RoundSchema::available()) {
            return $tests->first();
        }

        $current = [];
        foreach ($this->assessments->currentSittings((int) $application->id, $tenantId) as $sitting) {
            $current[max(1, (int) ($sitting->round_no ?? 1))] = $sitting;
        }

        foreach ($tests as $test) {
            $held = $current[max(1, (int) $test->round_no)] ?? null;

            if ($held === null || $held->qualified === null || (int) $held->qualified !== 1) {
                return $test;
            }
        }

        return $tests->last();
    }

    // ── the paper ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * THE ONE PAPER OF A TEST, as `[test_id, strategy]`, or `['error' => [status, code, message]]`.
     *
     * With rounds: the paper stored on the test when it is published; for a test HR writes by hand with none (or an unpublished one) a plain 422 "This test has no paper yet."; for a test that is
     * written from the role's competencies (or one made before kinds existed) the paper is written ONCE by the unchanged generator and kept as the test's paper, so every candidate sits the same
     * questions. Without rounds: a fresh paper per invitation, exactly as before.
     *
     * @return array{test_id?: int, strategy?: ?string, error?: array{status: int, code: string, message: string}}
     */
    public function paperFor(object $blueprint, int $tenantId, ?int $actorId): array
    {
        $kept = RoundSchema::blueprints();

        if ($kept) {
            $paperId = (int) ($blueprint->paper_test_id ?? 0);
            $paper = $paperId > 0
                ? DB::table('competency_assessment_test')->where('id', $paperId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'status'])
                : null;

            if ($paper !== null && $paper->status === 'published') {
                return ['test_id' => (int) $paper->id, 'strategy' => $this->sittingStrategy($blueprint->paper_strategy ?? null)];
            }

            if (($blueprint->kind ?? null) === 'simple') {
                return ['error' => ['status' => 422, 'code' => 'no_paper', 'message' => $paper === null ? 'This test has no paper yet.' : 'This test\'s paper is not published yet.']];
            }
        }

        try {
            // The strategy (the role's own competencies, or the skills catalogue) is decided HERE, from what the role's map holds today, and is kept on the sitting.
            $generated = $this->generator->generateForBlueprint($blueprint, $tenantId, $actorId);
        } catch (\Throwable $e) {
            return ['error' => ['status' => 502, 'code' => 'generation_failed', 'message' => 'The assessment could not be generated: ' . $e->getMessage()]];
        }

        if ($kept) {
            // kept for every later candidate of this test; the first writer wins (a second request that raced it keeps its own paper unused)
            $won = DB::table('talent_assessment_blueprints')->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)
                ->where(fn ($q) => $q->whereNull('paper_test_id')->orWhere('paper_test_id', 0)->orWhere('paper_test_id', (int) ($blueprint->paper_test_id ?? 0)))
                ->update(['paper_test_id' => $generated['test_id'], 'paper_strategy' => $generated['strategy'], 'updated_at' => now()]);

            if (! $won) {
                $stored = DB::table('talent_assessment_blueprints')->where('id', $blueprint->id)->where('sub_institute_id', $tenantId)->first(['paper_test_id', 'paper_strategy']);

                if ($stored !== null && (int) $stored->paper_test_id > 0) {
                    return ['test_id' => (int) $stored->paper_test_id, 'strategy' => $this->sittingStrategy($stored->paper_strategy)];
                }
            }
        }

        return ['test_id' => (int) $generated['test_id'], 'strategy' => $generated['strategy']];
    }

    /** A hand-written paper cites no competency: the sitting records "not recorded", which is what a paper with nothing to roll up has always been. */
    private function sittingStrategy(?string $paperStrategy): ?string
    {
        return in_array($paperStrategy, ['competency', 'catalogue'], true) ? $paperStrategy : null;
    }

    /**
     * The ids of a paper's questions in the paper's own order.
     *
     * @return list<int>
     */
    private function questionIds(int $testId, int $tenantId): array
    {
        return DB::table('competency_assessment_question')
            ->where('test_id', $testId)->where('sub_institute_id', $tenantId)
            ->orderBy('sort_order')->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * A random order of the ids (what makes two candidates of one paper see its questions differently). A seam of its own so a test can fix the order.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    protected function shuffled(array $ids): array
    {
        shuffle($ids);

        return $ids;
    }

    // ── the mail ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Why a message to a candidate cannot go out right now, in words, or null when it can: the organisation's mail gate is closed, or the link would not open (the front end's address is not set).
     * A seam: a test says "yes, it can" without touching a mail server.
     */
    public function deliveryProblem(int $tenantId): ?string
    {
        if ($problem = CandidateLink::unreachableForCandidates()) {
            return $problem . ' The assessment link would not open, so the email is held back.';
        }

        return MailGate::allowedForTenant($tenantId) ? null : (MailGate::reasonForTenant($tenantId) ?: 'E-mail is not switched on for this organisation.');
    }

    /**
     * E-mail the link. THE SEAM: nothing else in the class sends. Returns whether it was sent and, when it was not, why; it never throws, because a failed send must never lose the link (HR
     * can still copy it) and must never fail a candidate's submit (the rule's path).
     *
     * @param  array{round_no?: ?int, rounds_total?: int, name?: string, mode?: string}  $context
     * @return array{sent: bool, error: ?string}
     */
    public function deliver(object $application, string $url, \DateTimeInterface $expiresAt, int $tenantId, array $context = []): array
    {
        $mail = ['sent' => false, 'error' => MailGate::reasonForTenant($tenantId)];

        /*
         * A link that points at this API cannot open, so sending it would tell
         * HR the candidate has been contacted when they have been handed a 404.
         * The assessment itself is still created and the link still returned -
         * HR can copy it - but the email is held back and the reason is said.
         */
        if ($linkProblem = CandidateLink::unreachableForCandidates()) {
            return [
                'sent' => false,
                // The specific reason, not a guess at it: FRONTEND_URL being
                // unset is only one of the ways this goes wrong, and it is not
                // the one currently in force on the API host.
                'error' => $linkProblem . ' The assessment link would not open, so the email is '
                    . 'held back. Fix the setting, or copy the link to the candidate yourself.',
            ];
        }

        if (! MailGate::allowedForTenant($tenantId)) {
            return $mail;
        }

        $which = (isset($context['round_no'], $context['rounds_total']) && (int) $context['rounds_total'] > 1)
            ? ' (Test ' . (int) $context['round_no'] . ' of ' . (int) $context['rounds_total'] . ')'
            : '';

        try {
            \App\Support\MailSender::mailer($tenantId, 'talent_recruitment')->raw(
                'Hello ' . ($application->first_name ?: 'there') . ",\n\n"
                . 'The next step in your application is a short assessment' . $which . ". You can start it here:\n\n"
                . $url . "\n\n"
                . 'This link is personal to you and expires on ' . $expiresAt->format('j M Y') . ".\n"
                . "You can save your progress and come back, but it can only be submitted once.\n"
                . "Your answers are used only to assess your application. Ask the hiring team to correct or delete them.\n",
                function ($m) use ($application) {
                    $m->to($application->email)->subject('Your assessment');
                }
            );

            return ['sent' => true, 'error' => null];
        } catch (\Throwable $e) {
            Log::info('The assessment e-mail could not be sent; the link stays with HR', ['application' => $application->id ?? null, 'error' => $e->getMessage()]);

            // A failed send must never lose the link - HR can still copy it.
            return ['sent' => false, 'error' => $e->getMessage()];
        }
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function nameOf(object $blueprint, int $roundNo): string
    {
        $title = trim((string) ($blueprint->title ?? ''));

        return $title !== '' ? $title : 'Test ' . $roundNo;
    }

    private function saidAfter(string $mode, bool $sent): string
    {
        return match ($mode) {
            'resend' => $sent
                ? 'A new link was emailed to the candidate. The old link no longer works.'
                : 'A new link was made. Copy it to the candidate - email was not sent. The old link no longer works.',
            'retake' => $sent
                ? 'A new attempt was created and emailed to the candidate. The first attempt is kept.'
                : 'A new attempt was created. Copy the link to the candidate - email was not sent. The first attempt is kept.',
            default => $sent
                ? 'Assessment created and emailed to the candidate.'
                : 'Assessment created. Copy the link to the candidate - email was not sent.',
        };
    }

    /** @return array{ok: false, status: int, code: string, message: string, data: array<string, mixed>} */
    private function refuse(int $status, string $code, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message, 'data' => []];
    }
}
