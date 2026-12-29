<?php

namespace Tests\Support;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Services\DeepSeekService;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidateInvitations;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use Illuminate\Support\Facades\DB;

/**
 * The world the ROUND-WISE TESTS are tested in (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3): the candidate pack's world (BuildsCandidatePackWorld: organisations 6 and 7, a recruiter,
 * HR and an employee with real tokens, postings, applications, the Accountant role with its competencies, the five shortlist columns), the event store and the audit tables (a decision and an edit write
 * their own lines), and THE ROUNDS MIGRATION RUN FOR REAL (2027_02_04_100000): the blueprints have their test number, kind, pass mark in percent, weight, switch, days and paper; the sittings have their
 * test number, attempt, frozen rule and question order; both keys are the new ones. `buildRoundsWorld(false)` leaves the migration out: the host that has not run it yet.
 *
 * NOTHING CAN SEND OR CALL A MODEL. The invitations service in the container is replaced by one whose mail seam (`deliver`) records what it was asked to send instead of sending it, whose
 * `deliveryProblem` says "can go" (or not, on request), and whose shuffle is fixed (the questions reversed), so the order a sitting gets is known by hand. The generator is a fake that writes a
 * published competency paper of four questions without a model and counts how many times it was asked.
 *
 * A NEW file, because the existing kits are shared with other suites.
 */
trait BuildsTalentRoundsWorld
{
    use BuildsCandidatePackWorld;
    use CreatesEventStore;

    /** The invitations service in the container, so a test can read what it was asked to deliver. */
    protected object $invitations;

    /** The generator the invitations use. */
    protected object $generator;

    protected function buildRoundsWorld(bool $migrated = true): void
    {
        $this->buildPackWorld();
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid()), 'audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on']);

        if ($migrated) {
            (require base_path('database/migrations/2027_02_04_100000_add_rounds_to_talent_assessments.php'))->up();
        }

        $this->fakeInvitations();
    }

    /** Put the fake invitations (and the fake generator) into the container. */
    protected function fakeInvitations(): void
    {
        $this->generator = new class(new class extends DeepSeekService {
            public function __construct()
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }
        }) extends RecruitmentAssessmentGenerator {
            /** @var int how many papers were written */
            public int $written = 0;

            /** @var string|null set to make the generator fail */
            public ?string $failWith = null;

            public function generateForBlueprint(object $blueprint, int $tenantId, ?int $actorId): array
            {
                if ($this->failWith !== null) {
                    throw new \RuntimeException($this->failWith);
                }

                $this->written++;
                $test = (int) DB::table('competency_assessment_test')->insertGetId([
                    'sub_institute_id' => $tenantId, 'jobrole_id' => $blueprint->jobrole_id, 'scope_type' => 'recruitment', 'title' => 'Written paper ' . $this->written,
                    'status' => 'published', 'published_at' => '2026-12-23 10:00:00', 'created_at' => '2026-12-23 10:00:00', 'updated_at' => '2026-12-23 10:00:00',
                ]);
                for ($i = 1; $i <= 4; $i++) {
                    DB::table('competency_assessment_question')->insert([
                        'sub_institute_id' => $tenantId, 'test_id' => $test, 'kasba_item_id' => null, 'format' => 'mcq', 'question_text' => 'Generated question ' . $i,
                        'options' => json_encode(['Right', 'Wrong']), 'correct_option' => 'Right', 'max_score' => 5, 'sort_order' => $i,
                        'created_at' => '2026-12-23 10:00:00', 'updated_at' => '2026-12-23 10:00:00',
                    ]);
                }

                return ['test_id' => $test, 'strategy' => 'catalogue', 'competencies' => 0];
            }
        };

        $this->invitations = new class(app(CandidateAssessmentService::class), $this->generator) extends CandidateInvitations {
            /** @var list<array<string, mixed>> what was asked to be delivered */
            public array $delivered = [];

            public ?string $problem = null;

            public bool $throws = false;

            /** @var bool make the whole invitation blow up (a bug in the next test's path must never fail a candidate's submit) */
            public bool $explodes = false;

            public function invite(int $applicationId, int $tenantId, ?int $actorId, ?int $blueprintId = null, bool $retake = false, string $origin = self::ORIGIN_PERSON): array
            {
                if ($this->explodes && $origin === self::ORIGIN_RULE) {
                    throw new \RuntimeException('Something unexpected broke the next test.');
                }

                return parent::invite($applicationId, $tenantId, $actorId, $blueprintId, $retake, $origin);
            }

            protected function shuffled(array $ids): array
            {
                return array_reverse($ids);
            }

            public function deliveryProblem(int $tenantId): ?string
            {
                return $this->problem;
            }

            public function deliver(object $application, string $url, \DateTimeInterface $expiresAt, int $tenantId, array $context = []): array
            {
                if ($this->throws) {
                    throw new \RuntimeException('The mail server is down.');
                }

                $this->delivered[] = ['application' => (int) $application->id, 'url' => $url, 'round_no' => $context['round_no'] ?? null, 'name' => $context['name'] ?? null];

                return ['sent' => true, 'error' => null];
            }
        };

        $this->app->instance(CandidateInvitations::class, $this->invitations);
    }

    /** Put the REAL invitations (no fake mail seam) into the container: the mail gate and the candidate-link guard decide, exactly as on a server where nothing is set up. */
    protected function realInvitations(): CandidateInvitations
    {
        $real = new CandidateInvitations(app(CandidateAssessmentService::class), $this->generator);
        $this->app->instance(CandidateInvitations::class, $real);

        return $real;
    }

    // ── tests and papers ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One test of the Accountant's plan. Four questions of five marks are the paper it expects (20 marks); the pass mark is 60 percent unless said.
     *
     * @param  array<string, mixed>  $over
     */
    protected function roundTest(int $roundNo, array $over = [], int $role = self::R_ACCOUNTANT, int $tenant = self::HS_T): int
    {
        return $this->assessmentTemplate($role, $over + [
            'round_no' => $roundNo, 'kind' => 'simple', 'title' => 'Test ' . $roundNo . ' paper', 'pass_percent' => 60, 'weight' => 1, 'auto_advance' => 1, 'valid_days' => 7,
            'question_count' => 4, 'total_marks' => 20, 'qualification_marks' => 12, 'time_limit_minutes' => 30, 'test_types' => 'aptitude',
        ], $tenant);
    }

    /**
     * A published paper of hand-written multiple choice for a test: `$count` questions of `$marks` marks, "Right" is the answer. It becomes the test's paper.
     *
     * @return array{test: int, questions: list<int>}
     */
    protected function roundPaper(int $blueprintId, int $count = 4, int $marks = 5, string $status = 'published', int $tenant = self::HS_T): array
    {
        $test = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Paper of ' . $blueprintId, 'status' => $status,
            'model' => 'human-authored', 'published_at' => $status === 'published' ? self::HS_NOW : null, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $questions = [];
        for ($i = 1; $i <= $count; $i++) {
            $questions[] = (int) DB::table('competency_assessment_question')->insertGetId([
                'sub_institute_id' => $tenant, 'test_id' => $test, 'kasba_item_id' => null, 'format' => 'mcq', 'question_text' => 'Question ' . $i . ' of ' . $blueprintId,
                'options' => json_encode(['Right', 'Wrong']), 'correct_option' => 'Right', 'max_score' => $marks, 'sort_order' => $i, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }
        DB::table('talent_assessment_blueprints')->where('id', $blueprintId)->update(['paper_test_id' => $test, 'paper_strategy' => 'human']);

        return ['test' => $test, 'questions' => $questions];
    }

    /** An application at the Assessment stage whose posting names the Accountant role, so the role's plan is its plan. */
    protected function roundApplication(string $status = 'Assessment', int $tenant = self::HS_T, ?int $role = null): int
    {
        $role ??= $tenant === self::HS_T ? self::R_ACCOUNTANT : self::R_OTHER;

        // a role other than the Accountant is applied for through a posting of its own
        $over = $role === self::R_ACCOUNTANT || $tenant !== self::HS_T ? [] : ['job_id' => $this->hsPosting('Posting for role ' . $role, $tenant, ['jobrole_id' => $role])];
        $application = $this->packApplication($over, $status, $tenant);
        $job = (int) DB::table('talent_job_applications')->where('id', $application)->value('job_id');
        DB::table('talent_job_postings')->where('id', $job)->update(['jobrole_id' => $role]);

        return $application;
    }

    // ── the two sides, through the real routes ───────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} */
    protected function asStaff(int $userId, string $method, string $uri, array $body = []): array
    {
        $this->flushHeaders();
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->hsToken($userId)])->json($method, $uri, $body);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    protected function asCandidate(string $method, string $uri, array $body = []): array
    {
        // the public routes share ONE rate-limit bucket per address (throttle:20 / 120 / 10 with no prefix), so a test that sits several papers in a second would be refused by its own earlier requests
        \Illuminate\Support\Facades\Cache::flush();
        $this->flushHeaders();
        $response = $this->json($method, $uri, $body);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    /** The raw token in the link an invitation answered with. */
    protected function tokenOf(array $answer): string
    {
        return (string) basename((string) ($answer['data']['url'] ?? ''));
    }

    /**
     * A candidate sits a paper through the public routes: picks "Right" for the questions of `$right` (by the paper's own order) and "Wrong" for the others, and hands it in.
     *
     * @param  list<int>  $paperQuestions  the paper's question ids in the paper's own order
     * @param  list<bool>  $right
     * @return array{0: int, 1: array<string, mixed>} the submit answer
     */
    protected function sit(string $token, array $paperQuestions, array $right, bool $submit = true): array
    {
        // (the page itself is opened by the tests that are about it: it is throttled to 20 a minute, and a test that sits many papers must not hit that)
        foreach ($paperQuestions as $i => $question) {
            $saved = $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/answer', ['question_id' => $question, 'selected_option' => ($right[$i] ?? false) ? 'Right' : 'Wrong']);

            if ($saved[0] !== 200) {
                return $saved;   // a refusal while answering is returned as it came, so the test that sat the paper can say what it was
            }
        }

        return $submit ? $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/submit') : [200, []];
    }

    protected function sittingRow(int $application, int $roundNo = 1, int $attempt = 0): ?object
    {
        $query = DB::table('talent_candidate_assessments')->where('application_id', $application)->where('round_no', $roundNo);

        return ($attempt > 0 ? $query->where('attempt_no', $attempt) : $query->orderByDesc('attempt_no'))->first();
    }
}
