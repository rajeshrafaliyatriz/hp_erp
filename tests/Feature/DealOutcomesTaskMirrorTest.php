<?php

namespace Tests\Feature;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The task mirror (every CRM record given to a person gives that person a task) and its drift report take the organisation's own won and lost stages (Master Setup > Won and lost stages) for the one
 * record type that names them, the opportunity: it is closed in the organisation's won or lost stage, and `config/task_link_sources.php` keeps its text as the answer for every organisation that
 * has chosen nothing. The mirror judges each record by the words of ITS organisation, and so does the report, even when it runs for every organisation at once.
 *
 * Organisation 6 saves "Deal Won" and "Dropped"; organisation 7 saves nothing. Nothing here sends anything: a task is a row.
 */
class DealOutcomesTaskMirrorTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    private function choose(int $tenant): void
    {
        (new PolicyStore())->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], '2020-01-01', '2020-01-01', null, 1);
    }

    /** One deal of the organisation in the stage, assigned to the person of that organisation (28 and 90). */
    private function deal(string $stage, int $tenant): int
    {
        return $this->record('crm_opportunities', ['name' => $stage . ' deal', 'sales_stage' => $stage, 'sub_institute_id' => $tenant, 'assigned_to' => $tenant === $this->T ? 28 : 90, 'closing_date' => '2026-12-22']);
    }

    /** @return array<string, int> the report's count for each check (every organisation unless one is named) */
    private function report(?int $tenant = null): array
    {
        Artisan::call('tasks:reconcile-links', ($tenant !== null ? ['--tenant' => $tenant] : []) + ['--json' => true, '--types' => 'opportunity']);

        return array_column(json_decode(Artisan::output(), true)['checks'], 'count', 'check');
    }

    // ── the mirror ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_a_deal_in_closed_won_has_no_task_and_a_deal_in_deal_won_has_one(): void
    {
        $closed = $this->deal('Closed Won', $this->T);
        $open = $this->deal('Deal Won', $this->T);

        $result = $this->sweep(['opportunity']);

        $this->assertSame(1, $result['types']['opportunity']['created']);
        $this->assertNull($this->taskFor('opportunity', $closed), 'a closed deal is nobody\'s work');
        $this->assertNotNull($this->taskFor('opportunity', $open));
    }

    public function test_a_saved_pair_is_what_closes_a_deal_for_the_mirror_and_the_old_word_is_work_again(): void
    {
        $this->choose($this->T);
        $old = $this->deal('Closed Won', $this->T);
        $own = $this->deal('Deal Won', $this->T);
        $lost = $this->deal('Dropped', $this->T);

        $result = $this->sweep(['opportunity']);

        $this->assertSame(1, $result['types']['opportunity']['created']);
        $this->assertNotNull($this->taskFor('opportunity', $old), 'Closed Won is just a stage for this organisation');
        $this->assertNull($this->taskFor('opportunity', $own));
        $this->assertNull($this->taskFor('opportunity', $lost));
    }

    public function test_another_organisation_is_judged_by_the_old_words_in_the_same_run_of_the_mirror(): void
    {
        $this->choose($this->T);
        $theirsClosed = $this->deal('Closed Won', $this->OTHER);
        $theirsOpen = $this->deal('Deal Won', $this->OTHER);

        $this->sweep(['opportunity'], tenant: $this->OTHER);

        $this->assertNull($this->taskFor('opportunity', $theirsClosed, $this->OTHER));
        $this->assertNotNull($this->taskFor('opportunity', $theirsOpen, $this->OTHER));
    }

    public function test_a_deal_that_closes_under_the_organisations_words_completes_its_task(): void
    {
        $deal = $this->deal('Deal Won', $this->T);
        $this->sweep(['opportunity']);
        $this->assertSame('PENDING', $this->taskFor('opportunity', $deal)->status);

        $this->choose($this->T);
        DB::table('crm_opportunities')->where('id', $deal)->update(['updated_at' => now()->addMinute()]);
        $this->sweep(['opportunity']);

        $this->assertSame('COMPLETED', $this->taskFor('opportunity', $deal)->status, 'the deal is now in the won stage');
    }

    // ── the drift report ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_report_finds_a_closed_deal_with_an_open_task_by_the_words_of_its_own_organisation(): void
    {
        // one deal in "Deal Won" for each organisation, each with the task the mirror made while the stage meant nothing
        $mine = $this->deal('Deal Won', $this->T);
        $theirs = $this->deal('Deal Won', $this->OTHER);
        $this->sweep(['opportunity']);
        $this->sweep(['opportunity'], tenant: $this->OTHER);
        $this->assertNotNull($this->taskFor('opportunity', $mine));
        $this->assertNotNull($this->taskFor('opportunity', $theirs, $this->OTHER));
        $this->assertSame(0, $this->report()['closed_open_task'] ?? 0, 'nothing saved: no deal is closed');

        $this->choose($this->T);

        $this->assertSame(1, $this->report()['closed_open_task'], 'only organisation 6\'s deal is closed now, and the report found it in a run over every organisation');
        $this->assertSame(1, $this->report($this->T)['closed_open_task']);
        $this->assertSame(0, $this->report($this->OTHER)['closed_open_task'] ?? 0, 'organisation 7 chose nothing');
    }

    public function test_the_report_finds_a_reopened_deal_by_the_words_of_its_own_organisation(): void
    {
        $this->choose($this->T);
        $deal = $this->deal('Closed Won', $this->T);
        $this->sweep(['opportunity']);
        $task = $this->taskFor('opportunity', $deal);
        DB::table('task')->where('id', $task->id)->update(['status' => 'COMPLETED']);
        DB::table('task_links')->where('task_id', $task->id)->update(['source_completed_at' => now()]);

        $this->assertSame(1, $this->report($this->T)['reopened_done_task'], 'the deal is open for this organisation, the mirror had completed its task and has not reopened it');
        $this->assertSame(0, $this->report($this->OTHER)['reopened_done_task'] ?? 0);
    }
}
