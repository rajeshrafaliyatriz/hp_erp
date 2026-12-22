<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CapabilityProgressController;
use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Services\Competency\TaskEvidenceRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C (7 Dec 2026): "3 verified tasks" - the evidence strength line that sits beside a competency on My capability, read through CapabilityProgressController::index.
 *
 * The world is the one every FO1d test uses (person 101 on role 900 with eight requirements C1 to C8); this test adds task evidence for C7 and C8 and checks the numbers by hand:
 *
 *   C7: three verified tasks, one task done and waiting to be checked, one verified task that was reopened (withdrawn), one verified task of ANOTHER organisation, one of ANOTHER person,
 *       one verified task since deleted, one verified task since given to somebody else  ->  3 verified, 1 waiting, line "3 verified tasks, 1 completed task waiting to be checked"
 *   C8: nothing  ->  no strength object at all
 *
 * Which KIND of check: feature test, the controller called directly (its context is overridden the way the other FO1d tests do it).
 */
class TaskEvidenceStrengthTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsFoEngineEverywhereWorld;
    use BuildsTaskEvidenceWorld;

    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildTaskWorld();
    }

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    /** One task row plus its evidence row for $user on competency $competency. */
    private function evidenceOf(int $task, int $user, string $verification, int $competency = 7, int $tenant = self::TENANT, string $status = 'COMPLETED', ?int $assignee = null): void
    {
        $this->tkTask($task, $assignee ?? $user, $tenant, $status);
        DB::table('competency_evidence')->insert([
            'sub_institute_id' => $tenant, 'user_id' => $user, 'competency_id' => $competency, 'task_id' => $task, 'source_type' => 'task', 'source_id' => $task,
            'outcome' => 'task_approved', 'direction' => 'positive', 'verification' => $verification,
            'verified_by' => $verification === 'verified' ? 999 : null, 'verified_at' => $verification === 'verified' ? '2026-12-01 10:00:00' : null,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function progress(): array
    {
        $writer = new class extends RatingWriter {
            public function __construct()
            {
            }

            public function historyFor(int $tenant, int $userId, ?int $competencyId = null, int $limit = 200)
            {
                return [];
            }
        };

        $controller = new class($writer, app(ProficiencyService::class), $this) extends CapabilityProgressController {
            public function __construct($writer, $proficiency, private $test)
            {
                parent::__construct($writer, $proficiency);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        $rows = [];
        foreach ($controller->index(Request::create('/competency/capability-progress', 'GET'))->getData(true)['data']['competencies'] as $row) {
            $rows[(int) $row['competency_id']] = $row;
        }

        return $rows;
    }

    public function test_the_line_counts_verified_tasks_and_tasks_waiting_and_nothing_that_does_not_belong_to_this_person_here(): void
    {
        $me = self::PERSON_A;
        $this->evidenceOf(1, $me, 'verified');
        $this->evidenceOf(2, $me, 'verified');
        $this->evidenceOf(3, $me, 'verified');
        $this->evidenceOf(4, $me, 'recorded');
        $this->evidenceOf(5, $me, 'withdrawn');                                        // reopened: counts for nothing
        $this->evidenceOf(6, $me, 'verified', 7, self::TENANT + 1);                    // another organisation
        $this->evidenceOf(7, 555, 'verified');                                         // another person
        $this->evidenceOf(8, $me, 'verified');
        DB::table('task')->where('id', 8)->update(['deleted_at' => '2026-12-02 09:00:00']);   // deleted since
        $this->evidenceOf(9, $me, 'verified', 7, self::TENANT, 'COMPLETED', 777);            // given to somebody else since
        $this->evidenceOf(10, $me, 'verified', 7, self::TENANT, 'IN-PROGRESS');              // reopened by a path that did not withdraw it: still not completed

        $rows = $this->progress();

        $this->assertSame(['verified' => 3, 'awaiting' => 1, 'last_verified_at' => '2026-12-01 10:00:00', 'line' => '3 verified tasks, 1 completed task waiting to be checked'], $rows[7]['task_evidence']);
        $this->assertNull($rows[8]['task_evidence'], 'no evidence, no object');
    }

    public function test_one_verified_task_reads_in_the_singular_and_a_person_with_no_task_evidence_gets_no_key_value(): void
    {
        $this->assertNull($this->progress()[7]['task_evidence']);

        $this->evidenceOf(1, self::PERSON_A, 'verified');

        $this->assertSame('1 verified task', $this->progress()[7]['task_evidence']['line']);
    }

    public function test_the_line_helper_says_nothing_when_there_is_nothing_to_say(): void
    {
        $this->assertSame('', TaskEvidenceRecorder::line(0, 0));
        $this->assertSame('2 completed tasks waiting to be checked', TaskEvidenceRecorder::line(0, 2));
        $this->assertSame('1 verified task', TaskEvidenceRecorder::line(1, 0));
    }

    public function test_the_existing_keys_of_each_row_are_unchanged(): void
    {
        $this->evidenceOf(1, self::PERSON_A, 'verified');

        $row = $this->progress()[7];

        foreach (['competency_id', 'competency_name', 'competency_code', 'required_proficiency', 'is_mandatory', 'measured_level', 'coverage', 'state', 'changes', 'last_changed_at', 'started_from'] as $key) {
            $this->assertArrayHasKey($key, $row, $key);
        }
    }
}
