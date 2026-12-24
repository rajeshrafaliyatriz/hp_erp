<?php

namespace Tests\Feature;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Domain\OrgAccounts\OrgAccount;
use App\Domain\OrgAccounts\OrgAccountPresenter;
use App\Domain\Reports\SystemReportFolders;
use App\Domain\Reports\SystemReportSeeds;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOrgAccountsWorld;
use Tests\TestCase;

/**
 * The Organisation 360 and the starter report "Closed Opportunities" take the organisation's own won and lost stages (Master Setup > Won and lost stages).
 *
 *   - The 360's "open deals" count asks the database for the deals that are not in the organisation's two stages. Its deal lines say whether a CRM deal is closed ONLY for an organisation that chose
 *     words of its own: the line of every other organisation is exactly what it always was, and the screen reads the standard words when a line says nothing.
 *   - The starter report is a COPY made the first time Reports is opened: a copy made before the organisation chose keeps its words, one made after takes the chosen ones.
 *
 * Organisation 1 saves "Deal Won" and "Dropped"; organisation 2 saves nothing. Nothing here sends anything.
 */
class DealOutcomesOrganisationSitesTest extends TestCase
{
    use BuildsOrgAccountsWorld;

    private const T = 1;

    private const T2 = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrgAccountsWorld();
        foreach (['2026_11_20_090400_create_crm_campaigns_table', '2026_11_24_080300_create_crm_opportunities_table', '2027_01_22_100000_create_g2g_ms_policy_version_table',
            '2026_11_28_100000_create_report_folders_table', '2026_11_28_100100_create_reports_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
    }

    private function choose(int $tenant = self::T): void
    {
        (new PolicyStore())->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], '2020-01-01', '2020-01-01', null, 1);
    }

    // ── the Organisation 360 ────────────────────────────────────────────────────────────────────────────────────────────────────

    /** An organisation with four deals, one in each stage; its identity. */
    private function threeSixty(int $tenant = self::T): array
    {
        $crm = $this->crm('Greenfield ' . $tenant, $tenant);
        foreach (['Prospecting', 'Closed Won', 'Deal Won', 'Dropped'] as $i => $stage) {
            DB::table('crm_opportunities')->insert(['opportunity_no' => "D-{$tenant}-{$i}", 'name' => $stage . ' deal', 'organization_id' => $crm, 'sales_stage' => $stage, 'sub_institute_id' => $tenant,
                'closing_date' => '2026-12-' . (10 + $i), 'created_at' => now(), 'updated_at' => now()]);
        }
        $identity = DB::table('g2g_org_accounts')->insertGetId(['sub_institute_id' => $tenant, 'name' => 'Greenfield ' . $tenant, 'normalized_name' => 'greenfield ' . $tenant, 'lifecycle' => 'customer',
            'crm_organization_id' => $crm, 'created_at' => '2026-11-01 09:00:00', 'updated_at' => '2026-11-01 09:00:00']);

        return (new OrgAccountPresenter($tenant))->threeSixty(OrgAccount::query()->findOrFail($identity));
    }

    public function test_nothing_saved_the_open_deals_are_those_not_in_the_old_two_stages_and_the_lines_are_exactly_what_they_were(): void
    {
        $d = $this->threeSixty();

        $this->assertSame(3, $d['why_now']['open_deals'], 'Prospecting, Deal Won and Dropped');
        $this->assertSame(4, $d['totals']['deals']);
        foreach ($d['deals'] as $line) {
            $this->assertSame(['source', 'id', 'name', 'stage', 'amount', 'currency', 'closing_date'], array_keys($line), 'a deal line has no new key');
        }
    }

    public function test_a_saved_pair_is_what_closes_a_deal_in_the_count_and_the_lines_say_so(): void
    {
        $this->choose();
        $d = $this->threeSixty();

        $this->assertSame(2, $d['why_now']['open_deals'], 'Prospecting and Closed Won are open now');
        $closed = [];
        foreach ($d['deals'] as $line) {
            $this->assertSame(['source', 'id', 'name', 'stage', 'amount', 'currency', 'closing_date', 'closed'], array_keys($line));
            $closed[$line['stage']] = $line['closed'];
        }
        ksort($closed);
        $this->assertSame(['Closed Won' => false, 'Deal Won' => true, 'Dropped' => true, 'Prospecting' => false], $closed);
    }

    public function test_another_organisations_360_is_not_touched(): void
    {
        $this->choose();
        $theirs = $this->threeSixty(self::T2);

        $this->assertSame(3, $theirs['why_now']['open_deals']);
        $this->assertSame(['source', 'id', 'name', 'stage', 'amount', 'currency', 'closing_date'], array_keys($theirs['deals'][0]));
    }

    // ── the starter report ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> the stages the "Closed Opportunities" report of the organisation filters on */
    private function reportedStages(int $tenant = self::T): array
    {
        $row = DB::table('reports')->where('sub_institute_id', $tenant)->where('title', 'Closed Opportunities')->first();
        $this->assertNotNull($row, 'the starter report was made');

        return json_decode((string) $row->definition, true)['advanced_filter']['conditions'][0]['value'];
    }

    private function openReports(int $tenant = self::T): void
    {
        SystemReportFolders::ensure($tenant, 'crm');
        SystemReportSeeds::ensure($tenant, 7, 'crm');
    }

    public function test_nothing_saved_the_starter_report_filters_on_the_old_two_stages(): void
    {
        $this->openReports();

        $this->assertSame(['Closed Won', 'Closed Lost'], $this->reportedStages());
    }

    public function test_a_copy_made_after_the_choice_takes_the_chosen_stages_and_another_organisations_copy_does_not(): void
    {
        $this->choose();
        $this->openReports();
        $this->openReports(self::T2);

        $this->assertSame(['Deal Won', 'Dropped'], $this->reportedStages());
        $this->assertSame(['Closed Won', 'Closed Lost'], $this->reportedStages(self::T2));
    }

    public function test_a_copy_made_before_the_choice_keeps_its_own_words(): void
    {
        $this->openReports();
        $this->choose();
        $this->openReports();

        $this->assertSame(['Closed Won', 'Closed Lost'], $this->reportedStages(), 'reports made before the change keep their own words');
        $this->assertSame(1, DB::table('reports')->where('sub_institute_id', self::T)->where('title', 'Closed Opportunities')->count(), 'and opening Reports again makes no second copy');
    }
}
