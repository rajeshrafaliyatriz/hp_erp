<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\DealOutcomesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;

/**
 * The world the Won and lost stages tests run in: the pipeline world (the real opportunity tables, the GTM deal tables, the shared stage list, the slice 11 columns, users and their rights, the Product
 * Master) plus the REAL migration of the policy table, three more stages in the shared list ("Deal Won", "Dropped" and "Signed", which an organisation may choose), and the helpers that put an
 * organisation's two stages in the policy table exactly as the screen would, cleaned by the area itself.
 *
 * A test class that uses this trait also uses BuildsFactsWorld, BuildsLeadsWorld and BuildsPipelineWorld (call buildDealOutcomesWorld() in setUp()). Nothing here sends anything: it writes rows of the
 * policy table and of the opportunity tables, on the in-memory sqlite database.
 */
trait BuildsDealOutcomesWorld
{
    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const DO_LONG_AGO = '2020-01-01';

    protected function buildDealOutcomesWorld(bool $withPolicyTable = true): void
    {
        $this->buildPipelineWorld();
        foreach (['Deal Won', 'Dropped', 'Signed'] as $i => $stage) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $stage, 'label' => $stage, 'sort_order' => 20 + $i, 'is_default' => false, 'status' => true]);
        }
        if ($withPolicyTable) {
            (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        }
    }

    /**
     * Save the organisation's two stages as its own version, cleaned by the area itself so only values a person could really save are ever used. Replaces every earlier version (the test's own
     * reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveOutcomes(array $payload, int $tenant = self::T): array
    {
        $clean = (new DealOutcomesArea())->normalise($tenant, $payload);
        $this->forgetOutcomes($tenant);
        (new PolicyStore())->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::DO_LONG_AGO, self::DO_LONG_AGO, null, 1);

        return $clean;
    }

    /** Nothing saved: the organisation is back to how it was before it ever opened the screen. */
    protected function forgetOutcomes(int $tenant = self::T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', DealOutcomes::AREA)->delete();
    }
}
