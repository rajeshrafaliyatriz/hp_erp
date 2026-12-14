<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C, step S9 (7 Dec 2026): `lms:backfill-evidence` and `tasks:backfill-evidence` as COMMANDS - a dry run by default that writes nothing, `--apply` after a saved before-image, a
 * summary that names what was created and changed, and `--rollback` that puts it back. The REAL commands on in-memory tables, the before-image and summary in a temporary folder.
 *
 * Which KIND of check: feature tests; nothing here touches a real database (the lead runs the dry run on dev and then on the real host with the owner's word).
 */
class BackfillEvidenceCommandsTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsTaskEvidenceWorld;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildLmsWorld(true);
        $this->buildLmsIdentity();
        $this->buildTaskWorld();
        $this->buildTaskIdentities();
        $this->evCompetency(5, 'Report writing', [1, 1]);
        $this->dir = sys_get_temp_dir() . '/evidence-backfill-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array{0:int, 1:string} */
    private function artisan_(string $command, array $options): array
    {
        $code = Artisan::call($command, $options + ['--image-dir' => $this->dir]);

        return [$code, Artisan::output()];
    }

    private function passedCourse(): void
    {
        $this->lmsCourse(10, self::ET, 2, ['passing_score' => 60]);
        [$paper] = $this->lmsPaper(10);
        $this->lmsMap(10, 5, 3);
        $this->lmsAttempt(63, 10, $paper, 100.0, 60);
    }

    private function summaryFile(): array
    {
        $files = glob($this->dir . '/*-summary.json') ?: [];
        $this->assertNotEmpty($files, 'a summary was saved');
        sort($files);

        return [end($files), json_decode((string) file_get_contents(end($files)), true)];
    }

    public function test_the_lms_dry_run_is_the_default_writes_nothing_and_says_so(): void
    {
        $this->passedCourse();

        [$code, $out] = $this->artisan_('lms:backfill-evidence', ['--tenant' => self::ET]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN (nothing is written)', $out);
        $this->assertStringContainsString('would write 1', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame([], glob($this->dir . '/*') ?: [], 'a dry run saves no file either');
    }

    public function test_an_organisation_must_be_named_and_a_wrong_connection_is_refused(): void
    {
        [$code, $out] = $this->artisan_('lms:backfill-evidence', []);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--tenant=<id>', $out);

        [$code2, $out2] = $this->artisan_('tasks:backfill-evidence', ['--tenant' => self::ET, '--connection' => 'no_such_connection']);
        $this->assertSame(2, $code2);
        $this->assertStringContainsString("no database connection named 'no_such_connection'", $out2);
    }

    public function test_the_lms_apply_saves_a_before_image_writes_the_rows_once_and_names_them_in_the_summary(): void
    {
        $this->passedCourse();

        [$code, $out] = $this->artisan_('lms:backfill-evidence', ['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('before-image saved to', $out);
        $this->assertStringContainsString('no level, certificate or message was written', $out);
        $this->assertSame(1, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        [, $summary] = $this->summaryFile();
        $this->assertSame([(int) DB::table('competency_evidence')->value('id')], $summary['created_evidence']);
        $this->assertSame(self::ET, $summary['tenant']);
        $this->assertCount(1, glob($this->dir . '/*-before.json') ?: []);

        // the same command again finds the fact recorded
        $this->artisan_('lms:backfill-evidence', ['--tenant' => self::ET, '--apply' => true]);
        $this->assertSame(1, DB::table('competency_evidence')->count());
    }

    public function test_a_rollback_deletes_exactly_what_the_run_created_and_refuses_a_file_that_is_not_its_own(): void
    {
        $this->passedCourse();
        // a row of the live path that must survive the rollback
        DB::table('competency_evidence')->insert([
            'sub_institute_id' => self::ET, 'user_id' => 64, 'competency_id' => 5, 'source_type' => 'lms_assessment', 'source_id' => 99, 'direction' => 'positive', 'verification' => 'system',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
        $this->artisan_('lms:backfill-evidence', ['--tenant' => self::ET, '--apply' => true]);
        $this->assertSame(2, DB::table('competency_evidence')->count());
        [$file] = $this->summaryFile();

        [$code, $out] = $this->artisan_('tasks:backfill-evidence', ['--rollback' => $file]);
        $this->assertSame(2, $code, 'a task command does not undo an lms run');
        $this->assertSame(2, DB::table('competency_evidence')->count());

        [$code2, $out2] = $this->artisan_('lms:backfill-evidence', ['--rollback' => $file]);
        $this->assertSame(0, $code2);
        $this->assertStringContainsString('deleted 1 evidence row(s)', $out2);
        $this->assertSame([99], DB::table('competency_evidence')->pluck('source_id')->map(fn ($v) => (int) $v)->all(), 'the row that was there before is untouched');

        [$code3] = $this->artisan_('lms:backfill-evidence', ['--rollback' => $this->dir . '/missing.json']);
        $this->assertSame(2, $code3);
    }

    public function test_the_tasks_dry_run_reports_the_events_and_writes_nothing(): void
    {
        $this->tkTask(101, 40, self::ET, 'COMPLETED');
        $this->tkApprovalEvent(101, 40, 29);

        [$code, $out] = $this->artisan_('tasks:backfill-evidence', ['--tenant' => self::ET]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 task.approved (1 tasks)', $out);
        $this->assertStringContainsString('not linked: 1 - those write nothing until somebody links them', $out);
        // Whether the task-level rule is on or off for the organisation, the command says it writes no level.
        $this->assertMatchesRegularExpression('/writes no level/i', $out);
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_the_tasks_apply_with_the_duty_copy_then_rollback_puts_everything_back(): void
    {
        DB::table('s_user_jobrole_task')->insert(['id' => 900, 'jobrole' => 'Analyst', 'task' => 'Write the report', 'sub_institute_id' => self::ET, 'catalogue_task_id' => null]);
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => self::ET, 'user_jobrole_task_id' => 900, 'jobrole_task_id' => null, 'competency_id' => 5]);
        $this->tkTask(101, 40, self::ET, 'COMPLETED', ['jobrole_task_id' => 900]);
        $this->tkTask(102, 40, self::ET, 'COMPLETED');
        $this->tkLink(102, 5, 3);
        $this->tkApprovalEvent(102, 40, 29);
        // an existing recorded row for task 102 that the apply will bring to `verified`
        DB::table('competency_evidence')->insert([
            'sub_institute_id' => self::ET, 'user_id' => 40, 'competency_id' => 5, 'task_id' => 102, 'source_type' => 'task', 'source_id' => 102, 'outcome' => 'task_completed', 'direction' => 'positive',
            'verification' => 'recorded', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);

        [$code, $out] = $this->artisan_('tasks:backfill-evidence', ['--tenant' => self::ET, '--apply' => true, '--link-from-duty' => true]);

        $this->assertSame(0, $code);
        $this->assertSame(['recorded', 'verified'], DB::table('competency_evidence')->orderBy('source_id')->pluck('verification')->all(), 'task 101 (copied from its duty, no approval on file) recorded; task 102 verified by the approval event');
        $this->assertSame(2, DB::table('task_competency_link')->count(), 'the duty copy added one link');
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        [$file, $summary] = $this->summaryFile();
        $this->assertCount(1, $summary['created_links']);
        $this->assertCount(1, $summary['changed_evidence'], 'the recorded row that became verified');

        [$code2, $out2] = $this->artisan_('tasks:backfill-evidence', ['--rollback' => $file]);

        $this->assertSame(0, $code2);
        $this->assertSame(1, DB::table('task_competency_link')->count(), 'the link the run added is gone; the one that was there stays');
        $rows = DB::table('competency_evidence')->orderBy('source_id')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('recorded', $rows[0]->verification, 'put back as it was');
        $this->assertNull($rows[0]->verified_by);
    }

    public function test_one_organisation_is_never_touched_by_a_run_for_another(): void
    {
        $this->passedCourse();
        $this->evCompetency(55, 'Elsewhere', [1], self::EO);
        $this->lmsCourse(20, self::EO, 2, ['passing_score' => 60]);
        [$paper] = $this->lmsPaper(20, self::EO);
        $this->lmsMap(20, 55, 3, self::EO);
        $this->lmsAttempt(900, 20, $paper, 90.0, 60, self::EO);

        $this->artisan_('lms:backfill-evidence', ['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame([self::ET], DB::table('competency_evidence')->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->unique()->values()->all());

        $this->artisan_('lms:backfill-evidence', ['--all-tenants' => true, '--apply' => true]);
        $this->assertEqualsCanonicalizing([self::ET, self::EO], DB::table('competency_evidence')->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $this->assertSame(2, DB::table('competency_evidence')->count());
    }
}
