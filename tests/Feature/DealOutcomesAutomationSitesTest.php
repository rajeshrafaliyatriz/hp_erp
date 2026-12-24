<?php

namespace Tests\Feature;

use App\Domain\Crm\Automation\LeadAutomationInstaller;
use App\Domain\Crm\Automation\LeadAutomationPresets;
use App\Domain\MasterSetup\Areas\DealOutcomesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsWorkflowWorld;
use Tests\TestCase;

/**
 * The recommended workflows (the Workflows screen's recipes) take the organisation's own won stage (Master Setup > Won and lost stages) for the one that waits for a WON deal, "Closed Won - support
 * onboarding". Until an organisation chooses, the condition says `Closed Won`, exactly as before; with a choice, a recipe added NOW says the organisation's stage; one added BEFORE keeps the stage
 * it was added with ("reports and automations made before this change keep their own words"). The name of the recipe, which is how "already added" is found, never changes.
 *
 * Organisation 1 saves "Signed" as won and "Dropped" as lost; organisation 2 saves nothing. Nothing here sends anything: a recipe is added as a draft.
 */
class DealOutcomesAutomationSitesTest extends TestCase
{
    use BuildsWorkflowWorld;

    private const KEY = '7-closed-won-support-onboarding';

    private const NAME = 'Lead Automation 7 Closed Won - support onboarding';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorkflowWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        foreach (['Signed', 'Dropped'] as $i => $stage) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $stage, 'label' => $stage, 'sort_order' => 30 + $i, 'is_default' => false, 'status' => true]);
        }
    }

    private function choose(int $tenant = self::T): void
    {
        $clean = (new DealOutcomesArea())->normalise($tenant, ['won_stage' => 'Signed', 'lost_stage' => 'Dropped']);
        (new PolicyStore())->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    /** @return array<string, mixed> the recipe's list entry */
    private function recipe(array $h): array
    {
        return array_column($this->getJson('/api/gtm/workflows/recipes', $h)->assertOk()->json('data.items'), null, 'key')[self::KEY];
    }

    private function stored(int $id): array
    {
        return json_decode((string) DB::table('gtm_workflows')->where('id', $id)->value('conditions'), true);
    }

    public function test_the_preset_says_closed_won_unless_it_is_told_the_organisations_stage_and_its_name_never_changes(): void
    {
        $find = fn (array $options) => collect(LeadAutomationPresets::all($options + ['support_user_id' => 1]))->firstWhere('key', self::KEY);

        $standard = $find([]);
        $this->assertSame([['field' => 'event.to', 'op' => 'eq', 'value' => 'Closed Won']], $standard['conditions']);
        $this->assertSame(self::NAME, $standard['name']);

        $own = $find(['won_stage' => 'Signed']);
        $this->assertSame([['field' => 'event.to', 'op' => 'eq', 'value' => 'Signed']], $own['conditions']);
        $this->assertSame(self::NAME, $own['name'], 'the name is how "already added" is found: it does not follow the stage');
        $this->assertSame($standard['actions'], $own['actions']);
        $this->assertSame(24, count(LeadAutomationPresets::all(['support_user_id' => 1, 'won_stage' => 'Signed'])));
    }

    public function test_the_installer_adds_the_organisations_won_stage_unless_the_caller_names_one(): void
    {
        $this->assertSame('Closed Won', LeadAutomationInstaller::withOutcomes(self::T, [])['won_stage']);

        $this->choose();
        $this->assertSame('Signed', LeadAutomationInstaller::withOutcomes(self::T, ['support_user_id' => 5])['won_stage']);
        $this->assertSame('Closed Won', LeadAutomationInstaller::withOutcomes(self::T, ['won_stage' => 'Closed Won'])['won_stage'], 'a caller that names the stage is obeyed');
        $this->assertSame('Closed Won', LeadAutomationInstaller::withOutcomes(self::T2, [])['won_stage'], 'another organisation');
    }

    public function test_nothing_saved_the_recipe_and_the_workflow_it_makes_say_closed_won_as_before(): void
    {
        $admin = $this->person('administrator');

        $this->assertStringContainsString('Closed Won', $this->recipe($admin['h'])['sentence']);

        $this->postJson('/api/gtm/workflows/recipes/' . self::KEY . '/install', [], $admin['h'])->assertSuccessful();
        $id = (int) DB::table('gtm_workflows')->where('name', self::NAME)->value('id');
        $this->assertGreaterThan(0, $id);
        $this->assertSame([['field' => 'event.to', 'op' => 'eq', 'value' => 'Closed Won']], $this->stored($id));
    }

    public function test_a_saved_won_stage_is_in_the_recipe_and_in_the_workflow_made_now_and_not_in_the_one_made_before(): void
    {
        $admin = $this->person('administrator');

        $before = $this->postJson('/api/gtm/workflows/recipes/' . self::KEY . '/install', [], $admin['h'])->assertSuccessful();
        $beforeId = (int) DB::table('gtm_workflows')->where('name', self::NAME)->value('id');
        $this->assertSame('Closed Won', $this->stored($beforeId)[0]['value']);

        $this->choose();

        $this->assertStringContainsString('Signed', $this->recipe($admin['h'])['sentence'], 'the gallery says the organisation\'s own stage');
        $this->assertStringNotContainsString('Closed Won', $this->recipe($admin['h'])['sentence']);
        $this->assertSame('Closed Won', $this->stored($beforeId)[0]['value'], 'the workflow made before keeps its own words');

        // the recipe is already added: asking again makes no second workflow and does not rewrite the first
        $this->postJson('/api/gtm/workflows/recipes/' . self::KEY . '/install', [], $admin['h'])->assertSuccessful();
        $this->assertSame(1, DB::table('gtm_workflows')->where('name', self::NAME)->count());
        $this->assertSame('Closed Won', $this->stored($beforeId)[0]['value']);
        $this->assertNotNull($before);
    }

    public function test_a_recipe_added_after_the_choice_says_the_organisations_stage_and_another_organisation_still_says_closed_won(): void
    {
        $this->choose();
        $admin = $this->person('administrator');
        $other = $this->person('administrator', [], self::T2);

        $this->postJson('/api/gtm/workflows/recipes/' . self::KEY . '/install', [], $admin['h'])->assertSuccessful();
        $this->postJson('/api/gtm/workflows/recipes/' . self::KEY . '/install', [], $other['h'])->assertSuccessful();

        $mine = DB::table('gtm_workflows')->where('sub_institute_id', self::T)->where('name', self::NAME)->value('id');
        $theirs = DB::table('gtm_workflows')->where('sub_institute_id', self::T2)->where('name', self::NAME)->value('id');
        $this->assertSame('Signed', $this->stored((int) $mine)[0]['value']);
        $this->assertSame('Closed Won', $this->stored((int) $theirs)[0]['value']);
        $this->assertStringContainsString('Closed Won', $this->recipe($other['h'])['sentence']);
    }
}
