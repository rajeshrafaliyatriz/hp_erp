<?php

namespace Tests\Feature\Mobility;

use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * UI rework of 25 Dec 2026, track T2: `GET /api/mobility/transfers/{id}`, the drawer the Transfers tab opens when a row is clicked.
 *
 * Real requests over the real route table, with real tokens, in the in-memory world of the team rule. What is proved:
 *   - HR reads one transfer in full: the person moved with their name resolved, the department and role each side, the day it takes effect, who recorded it and who last changed it (names,
 *     never bare ids), where it stands in its approval chain, and a short list of what happened to it;
 *   - the approval chain (each step, who decided it, the comment, the date) is for the callers who read the whole organisation (administrator, HR, executive, auditor) and for nobody else: for the
 *     person moved the `chain` key is ABSENT, while the one open step (`approval`) stays, as it does on the list;
 *   - the reach is the list's own: a person reads their own move and nobody else's (a reporting manager included), and a transfer that is not theirs, one of another organisation, a deleted
 *     one and a number that is no transfer are ONE 404 with one body;
 *   - a name outside the organisation is never resolved, whoever's id the row holds;
 *   - the centre of each side appears only on a host that has the columns, from the name stored on the transfer, else from the organisation's own centre list (never another organisation's).
 */
class MobilityTransferShowTest extends TeamScopeWorldTestCase
{
    private int $transfer;       // Asha, Pending, with a two-step chain whose first step was decided

    private int $ravisTransfer;  // Ravi, Pending, no chain

    private int $doneTransfer;   // Asha, Completed, changed later by Hema

    private int $deletedTransfer;

    private int $otherOrgTransfer;

    protected function setUp(): void
    {
        parent::setUp();

        // the approval steps table of the platform engine, as the real migration makes it
        (require base_path('database/migrations/2026_09_29_150000_create_g2g_platform_approval_steps_table.php'))->up();

        $row = fn (int $user, array $over = []) => array_merge([
            'sub_institute_id' => self::ORG, 'user_id' => $user,
            'from_department_id' => self::LEGAL, 'from_department' => 'Legal',
            'to_department_id' => self::DEVELOPMENT, 'to_department' => 'Development',
            'from_jobrole' => 'Accountant', 'to_jobrole' => 'Developer',
            'effective_date' => '2027-01-15', 'status' => 'Pending', 'remarks' => 'Moving to build the finance tools',
            'created_by' => $this->hema, 'updated_by' => null,
            'created_at' => '2026-12-20 09:00:00', 'updated_at' => '2026-12-20 09:00:00', 'deleted_at' => null,
        ], $over);

        $this->transfer = (int) DB::table('s_mobility_transfers')->insertGetId($row($this->asha));
        $this->ravisTransfer = (int) DB::table('s_mobility_transfers')->insertGetId($row($this->ravi, ['to_jobrole' => 'Analyst']));
        $this->doneTransfer = (int) DB::table('s_mobility_transfers')->insertGetId($row($this->asha, [
            'status' => 'Completed', 'effective_date' => '2026-06-01', 'updated_by' => $this->hema, 'updated_at' => '2026-12-22 15:30:00',
        ]));
        $this->deletedTransfer = (int) DB::table('s_mobility_transfers')->insertGetId($row($this->asha, ['deleted_at' => '2026-12-21 10:00:00']));
        $this->otherOrgTransfer = (int) DB::table('s_mobility_transfers')->insertGetId($row($this->olga, ['sub_institute_id' => self::OTHER_ORG, 'created_by' => $this->oscar]));

        $step = fn (int $order, string $role, string $status, array $over = []) => array_merge([
            'sub_institute_id' => self::ORG, 'flow_key' => 'talent.mobility.transfer', 'subject_type' => 'mobility_transfer', 'subject_id' => $this->transfer,
            'step_order' => $order, 'approver_role' => $role, 'step_name' => null, 'status' => $status, 'source' => 'platform',
            'decision' => null, 'approver_id' => null, 'approver_name' => null, 'comment' => null, 'decided_at' => null, 'pending_since' => null,
            'created_at' => '2026-12-20 09:00:00', 'updated_at' => '2026-12-20 09:00:00',
        ], $over);

        DB::table('g2g_platform_approval_steps')->insert([
            $step(1, 'hr_manager', 'approved', [
                'step_name' => 'HR review', 'decision' => 'approved', 'approver_id' => $this->hema, 'approver_name' => 'Hema Test',
                'comment' => 'Fine by HR, the move helps the finance tools team.', 'decided_at' => '2026-12-21 11:00:00',
            ]),
            $step(2, 'administrator', 'pending', ['step_name' => 'Final sign-off', 'pending_since' => '2026-12-21 11:00:00']),
        ]);
    }

    private function show(int $caller, int $id): TestResponse
    {
        return $this->api($caller, 'GET', '/mobility/transfers/' . $id);
    }

    /** @return array<string, mixed> the `data` of an answer that must be a 200 */
    private function data(TestResponse $response): array
    {
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, $response->json('status'));

        return $response->json('data');
    }

    /** Adds the four centre columns of the real migration (the base world has none) and the centre list the helpers read. */
    private function installCentres(): void
    {
        (require base_path('database/migrations/2027_01_10_090300_add_location_columns_to_s_mobility_transfers.php'))->up();

        Schema::create('org_locations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('hrms_departments', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('location_id')->nullable());
        OrgLocations::forget();
    }

    // ── what HR reads ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_reads_one_transfer_in_full_with_names_not_ids(): void
    {
        $data = $this->data($this->show($this->hema, $this->transfer));

        $this->assertSame($this->transfer, (int) $data['id']);
        $this->assertSame('Pending', $data['status']);
        $this->assertSame('2027-01-15', $data['effective_date'], 'the day as it was written');
        $this->assertSame('Moving to build the finance tools', $data['remarks']);

        $this->assertSame('Asha Test', $data['employee']['name']);
        $this->assertSame('E-Asha', $data['employee']['employee_no']);
        $this->assertSame('AT', $data['employee']['initials']);

        $this->assertSame(['department_id' => self::LEGAL, 'department' => 'Legal', 'jobrole' => 'Accountant'], $data['from']);
        $this->assertSame(['department_id' => self::DEVELOPMENT, 'department' => 'Development', 'jobrole' => 'Developer'], $data['to']);

        $this->assertSame(['id' => $this->hema, 'name' => 'Hema Test'], $data['requested_by']);
        $this->assertNull($data['updated_by'], 'nobody has changed it since it was recorded');
        $this->assertSame($this->hema, (int) $data['created_by'], 'the row fields stay');
    }

    public function test_the_open_step_is_summarised_as_the_list_does(): void
    {
        $data = $this->data($this->show($this->hema, $this->transfer));

        $this->assertSame(['pending' => true, 'step_name' => 'Final sign-off', 'approver_role' => 'administrator', 'step' => 2, 'of' => 2], $data['approval']);

        $this->assertNull($this->data($this->show($this->hema, $this->ravisTransfer))['approval'], 'a transfer with no frozen chain has no open step');
    }

    public function test_the_events_say_what_happened_in_order_and_who_did_it(): void
    {
        $recorded = $this->data($this->show($this->hema, $this->transfer))['events'];
        $this->assertSame(['Transfer recorded', 'Step 1 approved'], array_column($recorded, 'label'));
        $this->assertSame(['Hema Test', 'Hema Test'], array_column($recorded, 'by'));
        $this->assertSame('2026-12-20T09:00:00+00:00', $recorded[0]['at']);
        $this->assertSame('2026-12-21T11:00:00+00:00', $recorded[1]['at']);

        $done = $this->data($this->show($this->hema, $this->doneTransfer));
        $this->assertSame(['Transfer recorded', 'Transfer completed'], array_column($done['events'], 'label'));
        $this->assertSame(['id' => $this->hema, 'name' => 'Hema Test'], $done['updated_by']);
        $this->assertSame('2026-12-22T15:30:00+00:00', $done['events'][1]['at']);
        $this->assertNull($done['approval'], 'a completed transfer has no open step');
    }

    // ── who sees the chain ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_chain_is_for_the_people_who_read_the_whole_organisation(): void
    {
        foreach (['hema' => $this->hema, 'adam' => $this->adam, 'xavier' => $this->xavier, 'arun' => $this->arun] as $who => $caller) {
            $data = $this->data($this->show($caller, $this->transfer));

            $this->assertArrayHasKey('chain', $data, $who . ' reads the chain');
            $this->assertCount(2, $data['chain'], $who);
            $this->assertSame(1, $data['chain'][0]['step']);
            $this->assertSame('hr_manager', $data['chain'][0]['approver_role']);
            $this->assertSame('Hema Test', $data['chain'][0]['approver_name']);
            $this->assertSame('approved', $data['chain'][0]['decision']);
            $this->assertSame('Fine by HR, the move helps the finance tools team.', $data['chain'][0]['comment']);
            $this->assertSame('2026-12-21T11:00:00+00:00', $data['chain'][0]['decided_at']);
            $this->assertSame('administrator', $data['chain'][1]['approver_role']);
            $this->assertSame('pending', $data['chain'][1]['status']);
            $this->assertNull($data['chain'][1]['decision']);
            $this->assertNull($data['chain'][1]['decided_at']);
        }
    }

    public function test_a_transfer_with_no_chain_has_an_empty_chain_for_hr(): void
    {
        $data = $this->data($this->show($this->hema, $this->ravisTransfer));

        $this->assertArrayHasKey('chain', $data);
        $this->assertSame([], $data['chain'], 'HR is told there is no chain; the key is there');
    }

    public function test_the_person_moved_does_not_get_the_chain_but_keeps_the_open_step(): void
    {
        $response = $this->show($this->asha, $this->transfer);
        $data = $this->data($response);

        $this->assertArrayNotHasKey('chain', $data, 'the key is absent, not empty: an empty list would read as "no chain is set"');
        $this->assertStringNotContainsString('Fine by HR', (string) $response->getContent(), 'what the approver wrote does not leave the chain');
        $this->assertSame('Final sign-off', $data['approval']['step_name']);
        $this->assertSame(['Transfer recorded'], array_column($data['events'], 'label'), 'the decided step is not narrated to somebody who may not read the chain');
        $this->assertSame('Asha Test', $data['employee']['name']);
        $this->assertSame('Legal', $data['from']['department']);
        $this->assertSame('Development', $data['to']['department']);
    }

    // ── who may ask ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_reads_their_own_move_and_nobody_elses(): void
    {
        $this->assertSame($this->ravisTransfer, (int) $this->data($this->show($this->ravi, $this->ravisTransfer))['id']);

        $notTheirs = $this->show($this->asha, $this->ravisTransfer);
        $this->assertSame(404, $notTheirs->getStatusCode());
        $this->assertSame(['status' => 0, 'message' => 'Transfer record not found'], $notTheirs->json());
    }

    public function test_a_reporting_manager_and_a_department_head_read_their_own_row_only_like_the_list(): void
    {
        // Meera is Asha's reporting manager and Dhruv heads Development, where the transfer goes: the list narrows both to their own moves, so this does too
        foreach ([$this->meera, $this->dhruv] as $caller) {
            $this->assertSame(404, $this->show($caller, $this->transfer)->getStatusCode());
            $this->assertSame(404, $this->show($caller, $this->ravisTransfer)->getStatusCode());
        }

        $own = (int) DB::table('s_mobility_transfers')->insertGetId([
            'sub_institute_id' => self::ORG, 'user_id' => $this->meera, 'to_department_id' => self::LEGAL, 'to_department' => 'Legal', 'to_jobrole' => 'Lead',
            'effective_date' => '2027-02-01', 'status' => 'Pending', 'created_by' => $this->hema, 'created_at' => '2026-12-20 09:00:00', 'updated_at' => '2026-12-20 09:00:00',
        ]);
        $data = $this->data($this->show($this->meera, $own));
        $this->assertSame($own, (int) $data['id']);
        $this->assertArrayNotHasKey('chain', $data);
        $this->assertSame(['department_id' => null, 'department' => null, 'jobrole' => null], $data['from'], 'a transfer that names no origin shows none');
    }

    public function test_another_organisation_a_deleted_row_and_an_unknown_number_are_one_and_the_same_404(): void
    {
        $unknown = $this->show($this->hema, 999999);
        $this->assertSame(404, $unknown->getStatusCode());

        foreach ([$this->otherOrgTransfer, $this->deletedTransfer, 999999] as $id) {
            $answer = $this->show($this->hema, $id);
            $this->assertSame(404, $answer->getStatusCode(), 'id ' . $id);
            $this->assertSame($unknown->json(), $answer->json(), 'id ' . $id . ' says what the unknown number says');
        }

        // the other organisation cannot read this one either, whatever its HR holds
        $this->assertSame(404, $this->show($this->olga, $this->transfer)->getStatusCode());
        $this->assertSame(404, $this->show($this->oscar, $this->transfer)->getStatusCode());
    }

    public function test_a_missing_token_is_refused(): void
    {
        $this->getJson('/api/mobility/transfers/' . $this->transfer)->assertStatus(401);
    }

    // ── names stay inside the organisation ─────────────────────────────────────────────────────────────────────────────────────

    public function test_a_name_of_another_organisation_is_never_resolved(): void
    {
        // the row names a person of the other organisation as its recorder and its last editor: the id is on the row, the name is not for this organisation to read
        DB::table('s_mobility_transfers')->where('id', $this->ravisTransfer)->update(['created_by' => $this->olga, 'updated_by' => $this->oscar, 'updated_at' => '2026-12-23 10:00:00']);

        $data = $this->data($this->show($this->hema, $this->ravisTransfer));

        $this->assertNull($data['requested_by']);
        $this->assertNull($data['updated_by']);
        $this->assertStringNotContainsString('Olga', json_encode($data));
        $this->assertStringNotContainsString('Oscar', json_encode($data));
        $this->assertNull($data['events'][0]['by'], 'the event does not name them either');
    }

    // ── centres ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_centre_columns_answers_without_any_centre_key(): void
    {
        $data = $this->data($this->show($this->hema, $this->transfer));

        $this->assertArrayNotHasKey('center', $data['from']);
        $this->assertArrayNotHasKey('center_id', $data['from']);
        $this->assertArrayNotHasKey('center', $data['to']);
        $this->assertArrayNotHasKey('center_id', $data['to']);
    }

    public function test_the_centre_of_each_side_comes_from_the_stored_name_else_from_the_organisations_own_list(): void
    {
        $this->installCentres();
        $surat = (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => self::ORG, 'name' => 'Surat Campus', 'status' => 1, 'sort_order' => 1]);
        $theirs = (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => self::OTHER_ORG, 'name' => 'Pune Campus', 'status' => 1, 'sort_order' => 1]);
        $this->assertTrue(OrgLocations::ready());

        // from: the name stored at the time wins, even though the centre has been renamed since; to: only the id was stored, the list names it
        DB::table('s_mobility_transfers')->where('id', $this->transfer)->update([
            'from_location_id' => $surat, 'from_location' => 'Surat (old name)', 'to_location_id' => $surat, 'to_location' => null,
        ]);
        $data = $this->data($this->show($this->hema, $this->transfer));
        $this->assertSame($surat, $data['from']['center_id']);
        $this->assertSame('Surat (old name)', $data['from']['center']);
        $this->assertSame($surat, $data['to']['center_id']);
        $this->assertSame('Surat Campus', $data['to']['center']);

        // a centre id of ANOTHER organisation is never turned into its name; a transfer with no centre at all says null
        DB::table('s_mobility_transfers')->where('id', $this->transfer)->update(['to_location_id' => $theirs, 'from_location_id' => null, 'from_location' => null]);
        $data = $this->data($this->show($this->hema, $this->transfer));
        $this->assertSame($theirs, $data['to']['center_id']);
        $this->assertNull($data['to']['center'], 'the name of another organisation\'s centre does not leave it');
        $this->assertStringNotContainsString('Pune', json_encode($data));
        $this->assertNull($data['from']['center_id']);
        $this->assertNull($data['from']['center']);
    }
}
