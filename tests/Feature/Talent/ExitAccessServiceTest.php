<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Models\auth\tbluserModel;
use App\Services\Attendance\ShiftSchema;
use App\Services\Talent\ExitAccessService;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE TWO DOORS OF AN EXIT, through `ExitAccessService` (S2 / E, 30 Dec 2026), on the world of My Talent: two organisations, real Sanctum tokens, in-memory sqlite, the clock frozen at
 * 21 Dec 2026 10:00 UTC (= 15:30 on the organisation's own clock, the same day). Every test reads the database back after the action ("assert the side effect"): the person's row, the case row,
 * the sign-in tokens and the audit line, never only the answer.
 *
 *   Door 1  writes the person's leaving date (and the relieving date when empty), the case's record and a before-image, one audit line; twice is the same as once;
 *   Door 2  `status` 0 and every token of that person (and nobody else's) deleted; the person is never deleted;
 *   Restore for a withdrawn exit puts back exactly what the doors wrote, and leaves a date HR changed by hand;
 *   The refusals each say why in one plain sentence and change nothing: yourself, the last administrator, a group delegate, a withdrawn exit, a last working day that is not set or has not passed
 *   (in the organisation's time, at the boundary hour), another organisation's case (404);
 *   The daily run closes what is due, says what it would do first, leaves alone a newer case, a later joiner and a date HR changed, and does nothing the second time.
 */
class ExitAccessServiceTest extends TestCase
{
    use BuildsMyTalentWorld;
    use CreatesEventStore;

    private ExitAccessService $service;

    private int $hr;

    private int $asha;

    private int $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal', '2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases', '2027_02_09_090000_add_access_doors_to_talent_offboarding_cases', '2027_01_22_100000_create_g2g_ms_policy_version_table'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
            $t->date('relieving_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([[1, self::ORG, 'administrator'], [2, self::ORG, 'hr_manager'], [3, self::ORG, 'employee'], [4, self::OTHER_ORG, 'administrator'], [5, self::OTHER_ORG, 'hr_manager'], [6, self::OTHER_ORG, 'employee']] as [$id, $tenant, $key]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'name' => ucfirst($key), 'role_key' => $key]);
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        ShiftSchema::flush();
        RoleKey::flushCache();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->service = new ExitAccessService();
        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'HR', 'user_profile_id' => 2]);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'user_profile_id' => 3, 'joined_date' => '2024-04-01']);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'user_profile_id' => 3, 'joined_date' => '2024-05-01']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A case whose last working day is `$lastDay`. @param array<string, mixed> $over */
    private function exit(int $employee, string $lastDay = '2026-12-18', array $over = [], int $tenant = self::ORG): int
    {
        return $this->mtCase($employee, $over + ['last_working_day' => $lastDay], $tenant);
    }

    /** @return array<string, mixed> */
    private function person(int $id): array
    {
        return (array) DB::table('tbluser')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    private function caseRow(int $id): array
    {
        return (array) DB::table('talent_offboarding_cases')->where('id', $id)->first();
    }

    private function tokens(int $user): int
    {
        return DB::table('personal_access_tokens')->where('tokenable_id', $user)->count();
    }

    /** @return list<string> the audit types written, in order */
    private function audited(): array
    {
        return DB::table('g2g_event')->orderBy('id')->pluck('type')->all();
    }

    private function admin(string $first = 'Anil'): int
    {
        return $this->mtUser(['first_name' => $first, 'last_name' => 'Admin', 'user_profile_id' => 1]);
    }

    // ── Door 1 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_door_one_writes_the_leaving_date_the_case_record_the_before_image_and_one_audit_line(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');

        $result = $this->service->closeWork(self::ORG, $case, $this->hr);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertTrue($result['changed']);
        $this->assertSame('Work access closed for Asha Patel. They can still open their payslips and documents until 17 Jan 2027.', $result['message'], 'the last working day plus the 30 days of the default window, said in the neutral "they"');

        $person = $this->person($this->asha);
        $this->assertSame('2026-12-18', $person['terminated_date'], 'the leaving date is the last working day');
        $this->assertSame('2026-12-18', $person['relieving_date'], 'the relieving date was empty, so it follows');
        $this->assertSame(1, (int) $person['status'], 'Door 1 does not switch the login off');
        $this->assertNull($person['deleted_at'], 'nothing is deleted');

        $row = $this->caseRow($case);
        $this->assertSame(self::NOW, $row['access_closed_at']);
        $this->assertSame($this->hr, (int) $row['access_closed_by']);
        $this->assertNull($row['login_closed_at'], 'the second door is still open');
        $image = json_decode($row['access_before'], true);
        $this->assertSame(['terminated_date' => null, 'relieving_date' => null], $image['before'], 'what the person held BEFORE the door wrote to them');
        $this->assertSame(['terminated_date' => '2026-12-18', 'relieving_date' => '2026-12-18'], $image['written']);

        $this->assertSame(['offboarding.access_closed'], $this->audited(), 'exactly one audit line');
        $event = DB::table('g2g_event')->first();
        $this->assertSame($this->hr, (int) $event->actor_id);
        $this->assertSame((string) $case, (string) $event->entity_id);
    }

    public function test_door_one_keeps_a_relieving_date_that_was_already_there(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['relieving_date' => '2026-12-19']);
        $case = $this->exit($this->asha, '2026-12-18');

        $this->service->closeWork(self::ORG, $case, $this->hr);

        $person = $this->person($this->asha);
        $this->assertSame('2026-12-19', $person['relieving_date'], 'a relieving date HR already filled in is not overwritten');
        $this->assertSame(['terminated_date' => '2026-12-18'], json_decode($this->caseRow($case)['access_before'], true)['written']);
    }

    public function test_door_one_twice_is_the_same_as_once(): void
    {
        $case = $this->exit($this->asha);
        $this->service->closeWork(self::ORG, $case, $this->hr);
        $first = [$this->person($this->asha), $this->caseRow($case)];

        $again = $this->service->closeWork(self::ORG, $case, $this->hr);

        $this->assertTrue($again['ok']);
        $this->assertFalse($again['changed'], 'a second press changes nothing and says so');
        $this->assertSame('Work access is already closed.', $again['message']);
        $this->assertSame($first, [$this->person($this->asha), $this->caseRow($case)], 'both rows are exactly as after the first press');
        $this->assertSame(['offboarding.access_closed'], $this->audited(), 'and no second audit line');
    }

    public function test_the_last_working_day_has_to_have_passed_in_the_organisations_own_time(): void
    {
        // 21 Dec 2026, 15:30 in the organisation: the last working day is today, which is still a working day
        $today = $this->exit($this->asha, '2026-12-21');
        $result = $this->service->closeWork(self::ORG, $today, $this->hr);
        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('The last working day (21 Dec 2026) has not passed yet. Change the last working day if access should close sooner.', $result['message']);
        $this->assertNull($this->person($this->asha)['terminated_date'], 'nothing was written');
        $this->assertSame([], $this->audited());

        // 20 Dec 2026, 19:00 UTC is 00:30 on 21 Dec in the organisation: the 20th has passed THERE although it is still the 20th on the server
        Carbon::setTestNow(Carbon::parse('2026-12-20 19:00:00', 'UTC'));
        $boundary = $this->exit($this->ravi, '2026-12-20');
        $result = $this->service->closeWork(self::ORG, $boundary, $this->hr);
        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('2026-12-20', $this->person($this->ravi)['terminated_date'], 'closed by the organisation\'s calendar, not the server\'s');

        // and one minute earlier (20 Dec 2026, 18:29 UTC = 23:59 on the 20th in the organisation) it is still the last working day
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:29:00', 'UTC'));
        $early = $this->exit($this->mtUser(['first_name' => 'Esha', 'last_name' => 'Shah', 'user_profile_id' => 3]), '2026-12-20');
        $this->assertFalse($this->service->closeWork(self::ORG, $early, $this->hr)['ok']);
    }

    // ── the refusals ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nobody_closes_their_own_access(): void
    {
        $case = $this->exit($this->hr);

        $result = $this->service->closeWork(self::ORG, $case, $this->hr);

        $this->assertFalse($result['ok']);
        $this->assertSame('You cannot close your own access.', $result['message']);
        $this->assertNull($this->person($this->hr)['terminated_date']);
    }

    public function test_the_last_administrator_is_refused_and_the_same_person_is_allowed_once_there_is_another(): void
    {
        $boss = $this->admin('Bhavin');
        $case = $this->exit($boss);

        foreach (['closeWork', 'switchOffLogin'] as $door) {
            $result = $this->service->{$door}(self::ORG, $case, $this->hr);
            $this->assertFalse($result['ok'], $door);
            $this->assertSame('Bhavin Admin is the last administrator of this organisation. Make somebody else an administrator first.', $result['message']);
        }
        $this->assertNull($this->person($boss)['terminated_date']);
        $this->assertSame(1, (int) $this->person($boss)['status']);
        $this->assertSame([], $this->audited());

        $second = $this->admin('Chirag');
        $this->assertTrue($this->service->closeWork(self::ORG, $case, $this->hr)['ok'], 'with a second administrator the first can go');

        // the second one is now the last
        $caseTwo = $this->exit($second);
        $this->assertFalse($this->service->closeWork(self::ORG, $caseTwo, $this->hr)['ok']);

        // an administrator of ANOTHER organisation does not count
        $this->mtUser(['first_name' => 'Other', 'last_name' => 'Admin', 'user_profile_id' => 4], self::OTHER_ORG);
        $this->assertFalse($this->service->closeWork(self::ORG, $caseTwo, $this->hr)['ok'], 'another organisation\'s administrator is not this organisation\'s second');
    }

    public function test_a_group_delegate_is_refused(): void
    {
        $delegate = $this->mtUser(['first_name' => 'Group', 'last_name' => 'Delegate', 'user_profile_id' => 3, 'status' => 0, 'group_home_user_id' => 99]);
        $case = $this->exit($delegate);

        $result = $this->service->switchOffLogin(self::ORG, $case, $this->hr);

        $this->assertFalse($result['ok']);
        $this->assertSame('Group Delegate\'s login is a group account and is not closed here.', $result['message']);
        $this->assertNull($this->person($delegate)['terminated_date']);
    }

    public function test_a_withdrawn_exit_cannot_be_closed_in_either_spelling(): void
    {
        foreach (['Withdrawn', 'cancelled'] as $word) {
            $case = $this->exit($this->asha, '2026-12-18', ['status' => $word]);

            foreach (['closeWork', 'switchOffLogin'] as $door) {
                $result = $this->service->{$door}(self::ORG, $case, $this->hr);
                $this->assertFalse($result['ok'], "{$word} {$door}");
                $this->assertSame('This exit was withdrawn.', $result['message']);
            }
        }
        $this->assertNull($this->person($this->asha)['terminated_date']);
        $this->assertSame([], $this->audited());
    }

    public function test_an_exit_with_no_last_working_day_says_to_set_one(): void
    {
        $case = $this->exit($this->asha, '2026-12-18', ['last_working_day' => null]);

        $result = $this->service->closeWork(self::ORG, $case, $this->hr);

        $this->assertFalse($result['ok']);
        $this->assertSame('Set the last working day on this exit first.', $result['message']);
    }

    public function test_another_organisations_case_is_a_404_and_nothing_of_theirs_changes(): void
    {
        $theirs = $this->mtUser(['first_name' => 'Their', 'last_name' => 'Person', 'user_profile_id' => 6], self::OTHER_ORG);
        $case = $this->exit($theirs, '2026-12-18', [], self::OTHER_ORG);

        foreach (['closeWork', 'switchOffLogin', 'restore'] as $door) {
            $result = $this->service->{$door}(self::ORG, $case, $this->hr);
            $this->assertFalse($result['ok'], $door);
            $this->assertSame(404, $result['status'], $door);
        }
        $this->assertNull($this->person($theirs)['terminated_date']);
        $this->assertNull($this->caseRow($case)['access_closed_at']);
        $this->assertNull($this->service->card(self::ORG, $case), 'the card of another organisation\'s case is a 404 too');
    }

    // ── Door 2 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_door_two_switches_the_account_off_ends_every_sign_in_of_that_person_only_and_keeps_the_person(): void
    {
        $case = $this->exit($this->asha, '2026-10-01');
        $this->mtToken($this->asha);
        $this->mtToken($this->asha);
        $this->mtToken($this->ravi);
        $this->assertSame(2, $this->tokens($this->asha));

        $result = $this->service->switchOffLogin(self::ORG, $case, $this->hr);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('The login of Asha Patel is switched off.', $result['message']);

        $person = $this->person($this->asha);
        $this->assertSame(0, (int) $person['status']);
        $this->assertNull($person['deleted_at'], 'the person is never deleted: their payslips and history stay');
        $this->assertSame('Asha', $person['first_name']);
        $this->assertSame('2026-10-01', $person['terminated_date'], 'Door 1 was closed with it');
        $this->assertSame(0, $this->tokens($this->asha), 'every sign-in of that person is ended');
        $this->assertSame(1, $this->tokens($this->ravi), 'and nobody else\'s');

        $row = $this->caseRow($case);
        $this->assertSame(self::NOW, $row['login_closed_at']);
        $this->assertSame(self::NOW, $row['access_closed_at']);
        $image = json_decode($row['access_before'], true);
        $this->assertSame(1, $image['before']['status']);
        $this->assertSame(0, $image['written']['status']);
        $this->assertSame(['offboarding.access_closed', 'offboarding.login_closed'], $this->audited());

        $again = $this->service->switchOffLogin(self::ORG, $case, $this->hr);
        $this->assertFalse($again['changed']);
        $this->assertSame(['offboarding.access_closed', 'offboarding.login_closed'], $this->audited(), 'a second press writes nothing');
    }

    public function test_door_two_for_a_person_who_was_already_switched_off_by_hand_still_records_the_door_and_ends_stray_sign_ins(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['status' => 0]);
        $this->mtToken($this->asha);
        $case = $this->exit($this->asha, '2026-10-01');

        $result = $this->service->switchOffLogin(self::ORG, $case, $this->hr);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame(0, $this->tokens($this->asha));
        $this->assertNotNull($this->caseRow($case)['login_closed_at']);
        $this->assertArrayNotHasKey('status', json_decode($this->caseRow($case)['access_before'], true)['written'], 'we did not write the status, so a restore will not put one back');
    }

    // ── restore ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_restore_for_a_withdrawn_exit_puts_back_exactly_what_the_doors_wrote(): void
    {
        $case = $this->exit($this->asha, '2026-10-01');
        $before = $this->person($this->asha);
        $this->service->switchOffLogin(self::ORG, $case, $this->hr);
        DB::table('talent_offboarding_cases')->where('id', $case)->update(['status' => 'Withdrawn']);

        $result = $this->service->restore(self::ORG, $case, $this->hr);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('Access restored for Asha Patel. They can sign in again.', $result['message']);

        $person = $this->person($this->asha);
        $this->assertNull($person['terminated_date']);
        $this->assertNull($person['relieving_date']);
        $this->assertSame(1, (int) $person['status']);
        foreach (['first_name', 'last_name', 'joined_date', 'user_profile_id', 'sub_institute_id', 'deleted_at'] as $field) {
            $this->assertSame($before[$field], $person[$field], "{$field} is as it was");
        }

        $row = $this->caseRow($case);
        $this->assertNull($row['access_closed_at']);
        $this->assertNull($row['login_closed_at']);
        $this->assertNull($row['access_before']);
        $this->assertSame(self::NOW, $row['access_restored_at']);
        $this->assertSame(['offboarding.access_closed', 'offboarding.login_closed', 'offboarding.access_restored'], $this->audited());

        $again = $this->service->restore(self::ORG, $case, $this->hr);
        $this->assertFalse($again['changed'], 'restoring twice changes nothing');
        $this->assertSame('Nothing was closed for this exit, so there is nothing to restore.', $again['message']);
    }

    public function test_restore_leaves_a_date_that_hr_changed_by_hand(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');
        $this->service->closeWork(self::ORG, $case, $this->hr);
        DB::table('tbluser')->where('id', $this->asha)->update(['terminated_date' => '2026-12-19']);   // HR corrected the date by hand
        DB::table('talent_offboarding_cases')->where('id', $case)->update(['status' => 'cancelled']);

        $this->service->restore(self::ORG, $case, $this->hr);

        $person = $this->person($this->asha);
        $this->assertSame('2026-12-19', $person['terminated_date'], 'a date the doors did not write is left as HR set it');
        $this->assertNull($person['relieving_date'], 'the one the doors did write goes back');
    }

    public function test_restore_needs_a_withdrawn_exit(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');
        $this->service->closeWork(self::ORG, $case, $this->hr);

        $result = $this->service->restore(self::ORG, $case, $this->hr);

        $this->assertFalse($result['ok']);
        $this->assertSame('This exit has not been withdrawn, so access cannot be restored.', $result['message']);
        $this->assertSame('2026-12-18', $this->person($this->asha)['terminated_date'], 'nothing was undone');
    }

    public function test_switching_a_person_back_on_in_the_directory_clears_the_leaving_date_and_marks_the_case_restored(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');
        $this->service->closeWork(self::ORG, $case, $this->hr);

        $cleared = $this->service->reactivated(self::ORG, $this->asha, $this->hr);

        $this->assertSame('2026-12-18', $cleared);
        $this->assertNull($this->person($this->asha)['terminated_date'], 'the date no longer applies, or the gate would keep refusing a person HR switched back on');
        $row = $this->caseRow($case);
        $this->assertNull($row['access_closed_at']);
        $this->assertSame(self::NOW, $row['access_restored_at']);
        $this->assertNull($this->service->reactivated(self::ORG, $this->asha, $this->hr), 'nothing left to clear');
        $this->assertNull($this->service->reactivated(self::ORG, $this->ravi, $this->hr), 'a person who never left costs one read and nothing else');
    }

    public function test_a_rehire_clears_an_old_leaving_date_only_when_it_is_before_the_day_the_new_job_starts(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['terminated_date' => '2026-06-30']);

        $this->assertNull($this->service->reactivated(self::ORG, $this->asha, $this->hr, '2026-06-30'), 'a leaving date on or after the start day is not the old job\'s');
        $this->assertSame('2026-06-30', $this->person($this->asha)['terminated_date']);

        $this->assertSame('2026-06-30', $this->service->reactivated(self::ORG, $this->asha, $this->hr, '2026-07-01'), 'the old leaving date does not follow a person into the new job');
        $this->assertNull($this->person($this->asha)['terminated_date']);
    }

    // ── the card ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_card_tells_each_state_and_what_each_button_may_do(): void
    {
        $case = $this->exit($this->asha, '2026-12-28');   // still to come

        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertTrue($card['available']);
        $this->assertSame('Asha Patel', $card['person']['name']);
        $this->assertSame('Notice Period', $card['exit_status']);
        $this->assertSame(30, $card['grace_days']);
        $this->assertSame(['state' => 'open', 'enforced' => false, 'closes_after' => '2026-12-28', 'closed_at' => null, 'closed_by' => null], $card['work_access']);
        $this->assertSame('on', $card['login']['state']);
        $this->assertSame('2027-01-27', $card['login']['switches_off_after']);
        $this->assertSame(['close_work' => false, 'switch_off_login' => false, 'restore' => false], $card['can']);
        $this->assertStringContainsString('has not passed yet', $card['why_not']['close_work']);
        $this->assertSame('The exit has not been withdrawn.', $card['why_not']['restore']);

        DB::table('talent_offboarding_cases')->where('id', $case)->update(['last_working_day' => '2026-12-18']);
        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertSame('due', $card['work_access']['state'], 'the day has passed and nothing has written it yet');
        $this->assertFalse($card['work_access']['enforced'], 'the gate is not refusing yet: the person\'s row has no leaving date');
        $this->assertTrue($card['can']['close_work']);
        $this->assertTrue($card['can']['switch_off_login']);

        $this->service->closeWork(self::ORG, $case, $this->hr);
        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertSame('closed', $card['work_access']['state']);
        $this->assertTrue($card['work_access']['enforced'], 'the leaving date is written, so the gate refuses everything but payslips and documents');
        $this->assertSame('Hema HR', $card['work_access']['closed_by']);
        $this->assertSame('2026-12-21 15:30:00', $card['work_access']['closed_at'], 'shown on the organisation\'s own clock');
        $this->assertFalse($card['can']['close_work']);
        $this->assertSame('Work access is already closed.', $card['why_not']['close_work']);

        $this->service->switchOffLogin(self::ORG, $case, $this->hr);
        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertSame('off', $card['login']['state']);
        $this->assertTrue($card['login']['enforced']);
        $this->assertFalse($card['can']['switch_off_login']);

        DB::table('talent_offboarding_cases')->where('id', $case)->update(['status' => 'Withdrawn']);
        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertTrue($card['withdrawn']);
        $this->assertSame('Withdrawn', $card['exit_status']);
        $this->assertTrue($card['can']['restore']);
    }

    public function test_the_card_never_offers_to_close_your_own_access(): void
    {
        $case = $this->exit($this->hr);

        $card = $this->service->card(self::ORG, $case, $this->hr);

        $this->assertFalse($card['can']['close_work']);
        $this->assertSame('You cannot close your own access.', $card['why_not']['close_work']);
    }

    public function test_the_card_says_not_available_when_the_server_has_not_got_the_columns_and_every_action_refuses(): void
    {
        $case = $this->exit($this->asha);
        Schema::table('talent_offboarding_cases', fn ($t) => $t->dropColumn('access_before'));
        ShiftSchema::flush();

        $card = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertFalse($card['available']);
        $this->assertSame(['close_work' => false, 'switch_off_login' => false, 'restore' => false], $card['can']);

        $result = $this->service->closeWork(self::ORG, $case, $this->hr);
        $this->assertFalse($result['ok']);
        $this->assertSame('Closing and restoring access is not set up on this server yet.', $result['message']);
        $this->assertNull($this->person($this->asha)['terminated_date']);
        $this->assertSame([], $this->audited());
    }

    // ── the grace window is the one that applied the day they left ──────────────────────────────────────────────────────────────

    public function test_the_window_in_the_message_and_on_the_card_is_the_one_saved_for_the_day_they_left(): void
    {
        (new PolicyStore())->append(self::ORG, 'people.leaving_rules', Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 10, 'payroll_ready_day' => 0], '2026-12-01', '2026-12-01', null, $this->hr);
        $case = $this->exit($this->asha, '2026-12-18');

        $result = $this->service->closeWork(self::ORG, $case, $this->hr);

        $this->assertSame('Work access closed for Asha Patel. They can still open their payslips and documents until 28 Dec 2026.', $result['message'], '18 Dec + the 10 days this organisation chose');
        $this->assertSame(10, $this->service->card(self::ORG, $case, $this->hr)['grace_days']);
    }

    // -- payroll keeps the login on (30 Dec 2026, the owner: payroll is generated monthly, HR decides when)

    public function test_the_login_stays_on_until_payroll_for_the_last_month_is_generated_and_the_card_says_why(): void
    {
        // nothing saved: the built-in 30 days and payroll by the 10th. Left on 2 Dec: the 30 days end on 1 Jan, December's payroll is generated by 10 Jan.
        $case = $this->exit($this->asha, '2026-12-02');

        $card = $this->service->card(self::ORG, $case, $this->hr);

        $this->assertSame(39, $card['grace_days'], '2 Dec to 10 Jan');
        $this->assertSame('2027-01-10', $card['login']['switches_off_after']);
        $this->assertSame('Payroll for December 2026 is generated by 10 Jan 2027, so the login stays on until then.', $card['payroll_note']);

        // left late in the month: the 30 days already cover payroll, so there is nothing to explain
        $late = $this->service->card(self::ORG, $this->exit($this->ravi, '2026-12-18'), $this->hr);
        $this->assertSame(30, $late['grace_days']);
        $this->assertNull($late['payroll_note']);

        // HR turns the rule off: only the days count again
        (new PolicyStore())->append(self::ORG, 'people.leaving_rules', Scope::ORGANISATION, '', Version::SET, ['access_grace_days' => 30, 'payroll_ready_day' => 0], '2026-12-01', '2026-12-01', null, $this->hr);
        $off = $this->service->card(self::ORG, $case, $this->hr);
        $this->assertSame([30, '2027-01-01', null], [$off['grace_days'], $off['login']['switches_off_after'], $off['payroll_note']]);
    }

    public function test_the_daily_run_does_not_switch_the_login_off_before_payroll_day(): void
    {
        $case = $this->exit($this->asha, '2026-12-02');
        $this->mtToken($this->asha);

        // 5 Jan 2027: the 30 days are over (1 Jan) but December's payroll is not generated yet (by the 10th)
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-05 10:00:00', 'UTC'));
        $before = $this->service->applyDue(self::ORG);
        $this->assertSame(0, $before['counts']['login_closed'], 'payroll is still to be generated');
        $this->assertSame(1, (int) $this->person($this->asha)['status'], 'the login is still on');

        // 11 Jan: payroll day has passed
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2027-01-11 10:00:00', 'UTC'));
        $after = $this->service->applyDue(self::ORG);
        $this->assertSame(1, $after['counts']['login_closed'], 'now the login is switched off');
        $this->assertSame(0, (int) $this->person($this->asha)['status']);
        $this->assertContains($case, array_column($after['rows'], 'case_id'));
    }

    // ── the daily run ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_daily_run_says_what_it_would_do_then_does_it_and_does_nothing_the_second_time(): void
    {
        $recent = $this->exit($this->asha, '2026-12-18');                                                   // Door 1 due, login window still running
        $old = $this->exit($this->ravi, '2026-10-01');                                                      // both doors due
        $future = $this->exit($this->mtUser(['first_name' => 'Fiona', 'last_name' => 'Future', 'user_profile_id' => 3]), '2026-12-28');   // not yet
        $this->mtToken($this->ravi);

        $dry = $this->service->applyDue(self::ORG, true);

        $this->assertTrue($dry['dry']);
        $this->assertSame(2, $dry['counts']['work_closed'], 'the dry run counts what it would close');
        $this->assertSame(1, $dry['counts']['login_closed']);
        $this->assertNull($this->person($this->asha)['terminated_date'], 'and writes nothing');
        $this->assertNull($this->person($this->ravi)['terminated_date']);
        $this->assertSame(1, $this->tokens($this->ravi));
        $this->assertSame([], $this->audited());
        $this->assertNotContains($future, array_column($dry['rows'], 'case_id'), 'a last working day that has not passed is not listed');

        $run = $this->service->applyDue(self::ORG);

        $this->assertSame(['work_closed' => 2, 'login_closed' => 1, 'skipped' => 0, 'blocked' => 0, 'failed' => 0], $run['counts']);
        $this->assertSame('2026-12-18', $this->person($this->asha)['terminated_date']);
        $this->assertSame(1, (int) $this->person($this->asha)['status'], 'inside the window: the login stays');
        $this->assertSame(0, (int) $this->person($this->ravi)['status'], 'past the window: the login is off');
        $this->assertSame(0, $this->tokens($this->ravi));
        $this->assertNull($this->caseRow($recent)['access_closed_by'], 'the daily job is the actor, so nobody\'s id is on it');
        $this->assertNull($this->caseRow($old)['login_closed_by']);
        $this->assertNull($this->caseRow($future)['access_closed_at']);
        $this->assertSame(3, count($this->audited()));
        $this->assertSame('schedule', json_decode((string) DB::table('g2g_event')->first()->metadata, true)['actor_kind'] ?? 'schedule');

        $second = $this->service->applyDue(self::ORG);

        $this->assertSame(['work_closed' => 0, 'login_closed' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 0], $second['counts'], 'a second run finds nothing to do');
        $this->assertSame(3, count($this->audited()), 'and writes nothing');
    }

    public function test_the_daily_run_holds_back_the_last_administrator_and_says_so(): void
    {
        $boss = $this->admin('Bhavin');
        $case = $this->exit($boss, '2026-10-01');

        $run = $this->service->applyDue(self::ORG);

        $this->assertSame(1, $run['counts']['blocked']);
        $this->assertSame(0, $run['counts']['work_closed']);
        $this->assertStringContainsString('last administrator', $run['rows'][0]['reason']);
        $this->assertNull($this->person($boss)['terminated_date']);
        $this->assertSame(1, (int) $this->person($boss)['status']);
        $this->assertNull($this->caseRow($case)['access_closed_at']);
    }

    public function test_the_daily_run_leaves_alone_a_withdrawn_exit_a_newer_exit_a_later_joiner_and_a_date_hr_changed(): void
    {
        $withdrawn = $this->exit($this->asha, '2026-10-01', ['status' => 'Withdrawn']);

        // a person with an old closed exit AND a newer one: only the newest counts
        $twice = $this->mtUser(['first_name' => 'Tara', 'last_name' => 'Twice', 'user_profile_id' => 3, 'joined_date' => '2020-01-01']);
        $oldCase = $this->exit($twice, '2025-03-01', ['status' => 'Closed']);
        $newCase = $this->exit($twice, '2026-12-28');

        // joined after the exit's last working day (re-hired on the same row)
        $rehired = $this->mtUser(['first_name' => 'Rhea', 'last_name' => 'Rehired', 'user_profile_id' => 3, 'joined_date' => '2026-06-01']);
        $rehiredCase = $this->exit($rehired, '2025-12-31', ['status' => 'Closed']);

        // Door 1 was closed, then HR changed the leaving date by hand
        $moved = $this->mtUser(['first_name' => 'Mona', 'last_name' => 'Moved', 'user_profile_id' => 3, 'joined_date' => '2022-01-01']);
        $movedCase = $this->exit($moved, '2026-10-01');
        $this->service->closeWork(self::ORG, $movedCase, $this->hr);
        DB::table('tbluser')->where('id', $moved)->update(['terminated_date' => null]);   // HR cleared it: the person is staying

        $run = $this->service->applyDue(self::ORG);

        $reasons = [];
        foreach ($run['rows'] as $row) {
            $reasons[$row['case_id']] = $row['reason'];
        }

        $this->assertArrayNotHasKey($withdrawn, $reasons, 'a withdrawn exit is not even looked at');
        $this->assertSame('a newer exit case of this person exists', $reasons[$oldCase]);
        $this->assertArrayNotHasKey($newCase, $reasons, 'the newest has not passed yet');
        $this->assertSame('the person joined after this exit\'s last working day', $reasons[$rehiredCase]);
        $this->assertSame('the leaving date on the person was changed after the work access was closed', $reasons[$movedCase]);

        $this->assertNull($this->person($twice)['terminated_date']);
        $this->assertNull($this->person($rehired)['terminated_date'], 'a person who came back is not closed because of an old exit');
        $this->assertSame(1, (int) $this->person($rehired)['status']);
        $this->assertNull($this->person($moved)['terminated_date'], 'HR\'s correction stands');
        $this->assertSame(1, (int) $this->person($moved)['status']);
    }

    public function test_the_daily_run_is_per_organisation(): void
    {
        $theirs = $this->mtUser(['first_name' => 'Their', 'last_name' => 'Person', 'user_profile_id' => 6], self::OTHER_ORG);
        $this->exit($theirs, '2026-10-01', [], self::OTHER_ORG);
        $mine = $this->exit($this->asha, '2026-10-01');

        $run = $this->service->applyDue(self::ORG);

        $this->assertSame([$mine], array_values(array_unique(array_column($run['rows'], 'case_id'))), 'only the case of this organisation (it has two doors, so two rows)');
        $this->assertNull($this->person($theirs)['terminated_date'], 'another organisation was not touched');
        $this->assertSame(1, (int) $this->person($theirs)['status']);
    }

    public function test_the_daily_run_respects_the_limit(): void
    {
        $a = $this->exit($this->asha, '2026-10-01');
        $this->exit($this->ravi, '2026-10-02');

        $run = $this->service->applyDue(self::ORG, false, 1);

        $this->assertSame([$a], array_values(array_unique(array_column($run['rows'], 'case_id'))), 'one case in this run, the oldest last working day first');
        $this->assertSame(1, $run['counts']['work_closed']);
        $this->assertSame(1, $run['counts']['login_closed'], 'a case taken on gets both its doors');
        $this->assertNull($this->person($this->ravi)['terminated_date']);
    }

    public function test_a_failure_in_one_case_is_reported_and_the_next_case_still_runs(): void
    {
        $this->exit($this->asha, '2026-10-01');
        $this->exit($this->ravi, '2026-10-02');
        // make the FIRST person's write blow up, as a real database error would
        DB::unprepared("CREATE TRIGGER boom BEFORE UPDATE ON tbluser WHEN NEW.id = {$this->asha} BEGIN SELECT RAISE(ABORT, 'boom'); END");

        $run = $this->service->applyDue(self::ORG);

        $this->assertSame(1, $run['counts']['failed']);
        $this->assertSame('2026-10-02', $this->person($this->ravi)['terminated_date'], 'the next case still ran');
        $this->assertNull($this->person($this->asha)['terminated_date'], 'and the failed one rolled back completely');
        $this->assertNull($this->caseRow(DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->value('id'))['access_closed_at']);
    }

    public function test_the_person_row_is_a_tbluser_model_for_the_token_deletion(): void
    {
        // the tokens the service deletes are found by the model class Sanctum stored, the same way the Directory's "Suspend access" does
        $this->mtToken($this->asha);
        $this->assertSame(tbluserModel::class, DB::table('personal_access_tokens')->where('tokenable_id', $this->asha)->value('tokenable_type'));
    }
}
