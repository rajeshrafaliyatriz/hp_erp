<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\InterviewRulesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Talent\InterviewPolicy;
use Illuminate\Support\Facades\DB;

/**
 * What the tests of Master Setup > Interview rules (`InterviewRulesArea`, `InterviewPolicy`; Talent interviewer programme, wave 4, slice S8a) share: the policy table, and a way to save an
 * organisation's rules the way a person does.
 *
 * The rules are SAVED THROUGH THE FRAMEWORK'S OWN WRITER (`PolicyStore::append`, the one the Master Setup API uses) after the area has cleaned them (`InterviewRulesArea::normalise`), exactly as
 * `hsSave` does for the hiring stages: no SQL of this file's own writes a version. The table is made by the REAL migration. `irSavePayload` stores a payload as it is, without cleaning it, for the
 * tests of what the reader does with a row that a person could never have saved (a hand-edited one).
 *
 * The test class sets nothing up itself: `irPolicyTable()` in setUp when the test needs the table (a test of a host WITHOUT it simply does not call it).
 */
trait BuildsInterviewRulesWorld
{
    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const IR_LONG_AGO = '2020-01-01';

    /** The organisations the tests use: the one under test and another one whose rules must never be read for it. */
    protected const IR_A = 6;

    protected const IR_B = 7;

    /** Make the policy table with the real migration, as every host that has Master Setup has it. */
    protected function irPolicyTable(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /**
     * A full set of rules, as a person would save them: today's defaults, with `$over` changed. Every key is there because the area refuses a payload that leaves a box out.
     *
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    protected function irRules(array $over = []): array
    {
        return array_replace([
            'scorecard_visibility' => 'after_own', 'edit_window_hours' => 24, 'overdue_after_hours' => 24, 'first_after_minutes' => 60, 'repeat_every_hours' => 24, 'max' => 7,
            'window_start' => '08:00', 'window_end' => '20:00', 'manual_nudge_hours' => 6, 'guest_access_days' => 3,
        ], $over);
    }

    /**
     * Save an organisation's rules as its version in force (replacing any earlier one of this test's world), cleaned by the area itself so only rules a person could really save are ever used,
     * and make the next question go to the policy again.
     *
     * @param  array<string, mixed>  $over  what differs from today's defaults
     */
    protected function irSave(array $over, int $tenant = self::IR_A): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();   // the test's own reset; the application never deletes a version

        $clean = (new InterviewRulesArea())->normalise($tenant, $this->irRules($over));
        app(PolicyStore::class)->append($tenant, InterviewPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::IR_LONG_AGO, self::IR_LONG_AGO, null, 1);

        app(InterviewPolicy::class)->forget();
    }

    /**
     * Store a payload exactly as given, through the same writer, WITHOUT cleaning it: what a hand-edited row would hold. Replaces any earlier version of this test's world.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function irSavePayload(array $payload, int $tenant = self::IR_A): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();

        app(PolicyStore::class)->append($tenant, InterviewPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $payload, self::IR_LONG_AGO, self::IR_LONG_AGO, null, 1);

        app(InterviewPolicy::class)->forget();
    }

    /** Take an organisation's rules back to nothing saved. */
    protected function irClear(int $tenant = self::IR_A): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();
        app(InterviewPolicy::class)->forget();
    }
}
