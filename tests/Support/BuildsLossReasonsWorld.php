<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\LossReasonsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\LossReasons;
use Illuminate\Support\Facades\DB;

/**
 * The world the Loss reasons tests run in: the pipeline world (the real opportunity tables, the stage picklist, the slice 11 columns, users and their rights, the Product Master) plus the
 * REAL migration of the policy table, and the helpers that put an organisation's loss reasons in it exactly as the screen would, cleaned by the area itself.
 *
 * A test class that uses this trait also uses BuildsFactsWorld, BuildsLeadsWorld and BuildsPipelineWorld (call buildLossReasonsWorld() in setUp()). Nothing here sends anything: it writes
 * rows of the policy table and of the opportunity tables, on the in-memory sqlite database.
 */
trait BuildsLossReasonsWorld
{
    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const LR_LONG_AGO = '2020-01-01';

    protected function buildLossReasonsWorld(): void
    {
        $this->buildPipelineWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /**
     * Save the organisation's loss reasons as its own version, cleaned by the area itself so only values a person could really save are ever used. Replaces every earlier version
     * (the test's own reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveReasons(array $payload, int $tenant = self::T): array
    {
        $clean = (new LossReasonsArea())->normalise($tenant, $payload);
        $this->forgetReasons($tenant);
        (new PolicyStore())->append($tenant, LossReasons::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LR_LONG_AGO, self::LR_LONG_AGO, null, 1);

        return $clean;
    }

    /**
     * Save one more version ON TOP of the earlier ones, the way the screen does (so the history keeps every code the organisation ever had). `$from` is the day it starts.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function addReasonsVersion(array $payload, int $tenant = self::T, string $from = self::LR_LONG_AGO): array
    {
        $clean = (new LossReasonsArea())->normalise($tenant, $payload);
        (new PolicyStore())->append($tenant, LossReasons::AREA, Scope::ORGANISATION, '', Version::SET, $clean, $from, self::LR_LONG_AGO, null, 1);

        return $clean;
    }

    protected function forgetReasons(int $tenant = self::T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', LossReasons::AREA)->delete();
    }
}
