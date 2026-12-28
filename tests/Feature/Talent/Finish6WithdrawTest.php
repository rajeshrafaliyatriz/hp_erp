<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Offboarding\OffboardingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * HR'S "WITHDRAW RESIGNATION" KEEPS THE CASE (finish run of 24 Dec 2026, track BE-6, decision D3), through OffboardingController as the routes call it, on the world of My Talent (two
 * organisations, real Sanctum tokens, in-memory sqlite, the clock frozen at 21 Dec 2026 10:00 UTC; the exit case tables are the real migrations plus the withdrawal columns).
 *
 *   - `DELETE offboarding/cases/{id}` no longer deletes: the case becomes status `Withdrawn`, with who, when and an optional note. Nothing else of it changes (its clearance, documents and
 *     comments are left as they were), and it is not soft-deleted.
 *   - It stays in HR's list (under its own filter "Withdrawn" too, which also lists the Employee's own `cancelled` ones), and is in nobody's totals. The unfiltered list still leaves out the
 *     Employee's own withdrawn resignation, as before.
 *   - Every further write on it (HR's or the Employee's withdrawn exit) is a plain 422 "This exit was withdrawn."; a closed exit cannot be withdrawn; another organisation's case is a 404.
 *   - A person whose exit was withdrawn can be given a new one; the Employee's own withdraw is untouched.
 *
 * The audit line (`offboarding.case_withdrawn`) is proved on the real floor in Finish6AuditTest.
 */
class Finish6WithdrawTest extends TestCase
{
    use BuildsMyTalentWorld;

    private const MIGRATION = 'database/migrations/2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases.php';

    private const WITHDRAWN = 'This exit was withdrawn.';

    private int $hr;

    private int $asha;

    private int $ravi;

    private int $meera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        (require base_path(self::MIGRATION))->up();
        // the closure approval steps a case may wait on (the case read asks for them): the real migration
        (require base_path('database/migrations/2026_09_29_150000_create_g2g_platform_approval_steps_table.php'))->up();

        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'HR']);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 11]);
        $this->meera = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi', 'department_id' => 12]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One call of an HR centre endpoint as a person; returns [http status, decoded body]. @param array<string, mixed> $params */
    private function hr(string $method, string $verb = 'GET', array $params = [], mixed ...$arguments): array
    {
        return $this->asPerson($this->hr, $method, $verb, $params, ...$arguments);
    }

    /** @param array<string, mixed> $params */
    private function asPerson(int $person, string $method, string $verb = 'GET', array $params = [], mixed ...$arguments): array
    {
        $request = Request::create('/api/offboarding/x', $verb, $params);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($person));

        $response = app(OffboardingController::class)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** A case with a checklist, documents and a comment on it, so that "left as it was" means something. @param array<string, mixed> $over */
    private function liveCase(int $employee, array $over = [], int $tenant = self::ORG): int
    {
        return $this->mtCase($employee, $over + [
            'clearance_tasks' => json_encode([['id' => 'c1', 'department' => 'IT', 'item' => 'Laptop Return', 'status' => 'Pending'], ['id' => 'c2', 'department' => 'HR', 'item' => 'ID Card Return', 'status' => 'Cleared']]),
            'documents' => json_encode([['id' => 'd1', 'title' => 'Resignation Letter', 'fileName' => null, 'status' => 'Pending', 'isMandatory' => true]]),
            'comments' => json_encode([['id' => 'k1', 'comment' => 'Spoke to the manager', 'author' => 'Hema HR']]),
            'activity_log' => json_encode([['id' => 'a1', 'action' => 'Resignation Registered', 'description' => 'Exit case initialized.', 'actor' => 'Hema HR']]),
        ], $tenant);
    }

    private function row(int $case): array
    {
        return (array) DB::table('talent_offboarding_cases')->where('id', $case)->first();
    }

    /** @return list<string> the names of the people a list carries, in order */
    private function names(array $body): array
    {
        return array_map(fn (array $row) => $row['employee']['name'], $body['data']);
    }

    // ── the withdraw ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_withdraw_marks_the_case_withdrawn_with_who_when_and_the_note_and_deletes_nothing(): void
    {
        $case = $this->liveCase($this->asha);
        $before = $this->row($case);

        [$status, $body] = $this->hr('destroy', 'DELETE', ['note' => '  The employee decided to stay  '], $case);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(1, $body['status']);
        $this->assertSame(['id' => $case, 'status' => 'Withdrawn'], $body['data']);

        $row = $this->row($case);
        $this->assertSame('Withdrawn', $row['status']);
        $this->assertSame($this->hr, (int) $row['withdrawn_by']);
        $this->assertSame(now()->toDateTimeString(), $row['withdrawn_at']);
        $this->assertSame('The employee decided to stay', $row['withdraw_note'], 'the note is trimmed');
        $this->assertNull($row['deleted_at'], 'not soft-deleted: the row is kept in the lists');
        $this->assertNull($row['deleted_by']);
        $this->assertSame($this->hr, (int) $row['updated_by']);
        $this->assertSame(1, DB::table('talent_offboarding_cases')->count());

        foreach (['employee_id', 'exit_type', 'exit_reason', 'notice_date', 'last_working_day', 'clearance_tasks', 'documents', 'comments', 'created_at', 'exit_interview_done'] as $untouched) {
            $this->assertSame($before[$untouched], $row[$untouched], "{$untouched} is left as it was: its open clearance steps stay exactly as they were");
        }

        $log = json_decode($row['activity_log'], true);
        $this->assertCount(2, $log);
        $this->assertSame('Resignation Withdrawn', $log[1]['action']);
        $this->assertSame('Hema HR', $log[1]['actor']);
        $this->assertStringContainsString('The employee decided to stay', $log[1]['description']);
        $this->assertSame('Resignation Registered', $log[0]['action'], 'the earlier entries are kept');
    }

    public function test_the_note_is_optional_and_is_checked(): void
    {
        foreach ([[[], null], [['note' => ''], null], [['note' => '     '], null], [['note' => str_repeat('é', 500)], str_repeat('é', 500)]] as [$params, $stored]) {
            $case = $this->liveCase($this->asha);

            [$status] = $this->hr('destroy', 'DELETE', $params, $case);

            $this->assertSame(200, $status, json_encode($params));
            $this->assertSame($stored, $this->row($case)['withdraw_note']);
            $this->assertSame('Withdrawn', $this->row($case)['status']);
            DB::table('talent_offboarding_cases')->where('id', $case)->delete();
        }

        foreach ([['note' => str_repeat('x', 501)], ['note' => ['a', 'note']]] as $params) {
            $case = $this->liveCase($this->asha);
            $before = $this->row($case);

            [$status, $body] = $this->hr('destroy', 'DELETE', $params, $case);

            $this->assertSame(422, $status);
            $this->assertSame(0, $body['status']);
            $this->assertSame($before, $this->row($case), 'a refused note writes nothing');
            DB::table('talent_offboarding_cases')->where('id', $case)->delete();
        }
    }

    public function test_a_closed_exit_cannot_be_withdrawn_and_another_organisations_case_is_a_404(): void
    {
        foreach (['Closed', 'closed'] as $word) {
            $closed = $this->liveCase($this->asha, ['status' => $word]);
            $before = $this->row($closed);

            [$status, $body] = $this->hr('destroy', 'DELETE', [], $closed);

            $this->assertSame(422, $status, $word);
            $this->assertSame('A closed exit cannot be withdrawn.', $body['message']);
            $this->assertSame($before, $this->row($closed), 'nothing was written');
            DB::table('talent_offboarding_cases')->where('id', $closed)->delete();
        }

        $outsider = $this->mtUser(['first_name' => 'Olga'], self::OTHER_ORG);
        $theirs = $this->liveCase($outsider, [], self::OTHER_ORG);
        $theirsBefore = $this->row($theirs);

        [$status, $body] = $this->hr('destroy', 'DELETE', [], $theirs);
        $this->assertSame(404, $status);
        $this->assertSame('Exit case not found', $body['message']);
        $this->assertSame(404, $this->hr('destroy', 'DELETE', [], 987654)[0], 'an id that is nobody\'s');
        $this->assertSame($theirsBefore, $this->row($theirs), 'another organisation\'s exit is untouched');
    }

    public function test_an_exit_that_is_already_withdrawn_cannot_be_withdrawn_again_whoever_withdrew_it(): void
    {
        $mine = $this->liveCase($this->asha);
        $this->assertSame(200, $this->hr('destroy', 'DELETE', ['note' => 'First note'], $mine)[0]);
        $employees = $this->mtCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'cancelled']);
        $snapshots = [$mine => $this->row($mine), $employees => $this->row($employees)];

        foreach ([$mine, $employees] as $case) {
            [$status, $body] = $this->hr('destroy', 'DELETE', ['note' => 'Second note'], $case);

            $this->assertSame(422, $status);
            $this->assertSame(self::WITHDRAWN, $body['message']);
            $this->assertSame($snapshots[$case], $this->row($case), 'the first withdrawal (and its note) is not overwritten');
        }
    }

    // ── the lists ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_withdrawn_exit_stays_in_hrs_list_and_under_its_own_filter_and_is_in_nobodys_totals(): void
    {
        $hrs = $this->liveCase($this->asha);
        $this->assertSame(200, $this->hr('destroy', 'DELETE', ['note' => 'Stays after all'], $hrs)[0]);
        $employees = $this->mtCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'cancelled']);
        $live = $this->liveCase($this->meera);

        // the unfiltered list: HR's own withdrawn exit stays in it, the Employee's own withdrawn resignation is left out as it always was
        [$code, $all] = $this->hr('index');
        $this->assertSame(200, $code);
        $this->assertEqualsCanonicalizing(['Asha Patel', 'Meera Joshi'], $this->names($all));
        $this->assertSame(2, $all['pagination']['total']);
        $ashaRow = collect($all['data'])->firstWhere('employee.name', 'Asha Patel');
        $this->assertSame('Withdrawn', $ashaRow['status']);
        $this->assertSame(['by' => 'Hema HR', 'by_employee' => false, 'on' => '21 Dec 2026'], $ashaRow['withdrawal'], 'who and when; never the note on a list');
        $this->assertNull(collect($all['data'])->firstWhere('employee.name', 'Meera Joshi')['withdrawal']);
        $this->assertStringNotContainsString('Stays after all', json_encode($all), 'the note is in the case, not on the list');

        // the filter "Withdrawn" lists both kinds, whatever its case
        foreach (['Withdrawn', 'withdrawn'] as $word) {
            [, $withdrawn] = $this->hr('index', 'GET', ['status' => $word]);
            $this->assertEqualsCanonicalizing(['Asha Patel', 'Ravi Shah'], $this->names($withdrawn), $word);
            $this->assertSame(['Withdrawn', 'Withdrawn'], array_column($withdrawn['data'], 'status'), "{$word}: the Employee's own `cancelled` reads Withdrawn too");
        }
        [, $withdrawn] = $this->hr('index', 'GET', ['status' => 'Withdrawn']);
        $ravi = collect($withdrawn['data'])->firstWhere('employee.name', 'Ravi Shah');
        $this->assertSame(['by_employee' => true, 'on' => '21 Dec 2026'], $ravi['withdrawal'], 'the Employee\'s own: no HR person, and it says so');

        // another stage's filter does not carry a withdrawn exit (the stored word changed with the withdraw)
        [, $notice] = $this->hr('index', 'GET', ['status' => 'Notice Period']);
        $this->assertSame(['Meera Joshi'], $this->names($notice));

        // the totals: a withdrawn exit is in nobody's
        [, $overview] = $this->hr('overview');
        $totals = $overview['data']['totals'];
        $this->assertSame(1, $totals['total_exits'], 'only Meera\'s');
        $this->assertSame(1, $totals['notice_period']);
        $this->assertSame(0, $totals['closed']);
        $this->assertSame(1, $totals['resignations'], 'a voluntary exit; Asha\'s and Ravi\'s are withdrawn');
    }

    public function test_the_case_shows_its_withdrawal_with_the_note_and_reading_it_writes_nothing(): void
    {
        $hrs = $this->liveCase($this->asha);
        $this->assertSame(200, $this->hr('destroy', 'DELETE', ['note' => 'Stays after all'], $hrs)[0]);
        $employees = $this->mtCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'cancelled']);   // the checklist, documents and log are NULL on it
        $before = [$this->row($hrs), $this->row($employees)];

        [$code, $body] = $this->hr('show', 'GET', [], $hrs);
        $this->assertSame(200, $code);
        $this->assertSame('Withdrawn', $body['data']['status']);
        $this->assertSame(['by' => 'Hema HR', 'by_employee' => false, 'on' => '21 Dec 2026', 'note' => 'Stays after all'], $body['data']['withdrawal']);
        $this->assertSame('Laptop Return', $body['data']['clearance_tasks'][0]['item'], 'its open clearance steps are still readable');

        [, $theirs] = $this->hr('show', 'GET', [], $employees);
        $this->assertSame('Withdrawn', $theirs['data']['status']);
        $this->assertSame(['by_employee' => true, 'on' => '21 Dec 2026'], $theirs['data']['withdrawal']);
        $this->assertSame($before, [$this->row($hrs), $this->row($employees)], 'reading a withdrawn exit does not even fill its empty columns');

        // a live case is as before, and has no withdrawal
        $live = $this->mtCase($this->meera);
        [, $liveBody] = $this->hr('show', 'GET', [], $live);
        $this->assertNull($liveBody['data']['withdrawal']);
        $this->assertNotNull($this->row($live)['clearance_tasks'], 'a live case still has its empty columns filled when it is opened');
    }

    // ── every further write is refused ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_write_on_a_withdrawn_exit_is_a_plain_422_and_changes_nothing(): void
    {
        $viaHr = $this->liveCase($this->asha);
        $this->assertSame(200, $this->hr('destroy', 'DELETE', ['note' => 'Stays after all'], $viaHr)[0]);
        $viaEmployee = $this->liveCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'cancelled']);

        foreach (['withdrawn by HR' => $viaHr, 'withdrawn by the employee' => $viaEmployee] as $who => $case) {
            $before = $this->row($case);
            $writes = [
                'update' => fn () => $this->hr('update', 'PUT', ['exit_reason' => 'Changed my mind again'], $case),
                'updateStatus' => fn () => $this->hr('updateStatus', 'POST', ['status' => 'Notice Period'], $case),
                'decideClearance' => fn () => $this->hr('decideClearance', 'POST', ['decision' => 'approve'], $case),
                'updateClearance' => fn () => $this->hr('updateClearance', 'POST', ['tasks' => [['id' => 'c1', 'status' => 'Cleared']]], $case),
                'updateDocuments' => fn () => $this->hr('updateDocuments', 'POST', ['documents' => [['id' => 'd1', 'status' => 'Pending']]], $case),
                'uploadDocument' => fn () => $this->hr('uploadDocument', 'POST', [], $case, 'd1'),
                'addComment' => fn () => $this->hr('addComment', 'POST', ['comment' => 'Anything'], $case),
                'updateExitInterview' => fn () => $this->hr('updateExitInterview', 'POST', ['exit_interview_done' => true], $case),
                'destroy' => fn () => $this->hr('destroy', 'DELETE', [], $case),
            ];

            foreach ($writes as $name => $call) {
                [$status, $body] = $call();

                $this->assertSame(422, $status, "{$who}: {$name}");
                $this->assertSame(0, $body['status'], "{$who}: {$name}");
                $this->assertStringContainsString('withdrawn', $body['message'], "{$who}: {$name}");

                if ($name !== 'updateStatus' || $who === 'withdrawn by HR') {
                    $this->assertSame(self::WITHDRAWN, $body['message'], "{$who}: {$name}");
                }
            }

            $this->assertSame($before, $this->row($case), "{$who}: nothing was written by any of them");
        }
    }

    public function test_a_refused_write_is_refused_before_anything_is_checked_so_even_a_bad_body_gets_the_same_sentence(): void
    {
        $case = $this->liveCase($this->asha, ['status' => 'Withdrawn']);

        foreach (['updateClearance', 'updateDocuments', 'addComment', 'updateExitInterview', 'decideClearance'] as $method) {
            [$status, $body] = $this->hr($method, 'POST', [], $case);   // no body at all: it would be a validation error on a live case

            $this->assertSame(422, $status, $method);
            $this->assertSame(self::WITHDRAWN, $body['message'], $method);
        }
    }

    // ── a withdrawn exit is over ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_whose_exit_was_withdrawn_can_be_given_a_new_one_and_a_person_with_an_open_one_cannot(): void
    {
        $hrs = $this->liveCase($this->asha);
        $this->assertSame(200, $this->hr('destroy', 'DELETE', [], $hrs)[0]);
        $this->mtCase($this->ravi, ['exit_type' => 'resignation', 'status' => 'cancelled']);
        $this->liveCase($this->meera);

        [, $filters] = $this->hr('filters');
        $offered = array_column($filters['data']['employees'], 'value');
        $this->assertContains((string) $this->asha, $offered, 'HR withdrew hers: she can be given a new exit');
        $this->assertContains((string) $this->ravi, $offered, 'and so can the one who withdrew his own');
        $this->assertNotContains((string) $this->meera, $offered, 'Meera has an open exit');

        $body = ['exit_type' => 'involuntary', 'exit_reason' => 'Involuntary/Termination', 'notice_date' => '2026-12-21', 'last_working_day' => '2027-01-21'];
        $this->assertSame(201, $this->hr('store', 'POST', $body + ['employee_id' => $this->asha])[0]);
        $this->assertSame(400, $this->hr('store', 'POST', $body + ['employee_id' => $this->meera])[0], 'an open exit still blocks a second one');
        $this->assertSame(2, DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->count(), 'the withdrawn case stays as history, the new one is its own row');
    }

    public function test_the_employees_own_withdraw_is_unchanged_and_is_told_apart_by_the_missing_hr_columns(): void
    {
        $own = $this->mtCase($this->asha, ['exit_type' => 'resignation', 'status' => 'initiated']);

        [$code] = $this->mtCall('withdraw', $this->asha, 'POST');

        $this->assertSame(200, $code);
        $row = $this->row($own);
        $this->assertSame('cancelled', $row['status'], 'the Employee\'s word is still `cancelled`');
        $this->assertNull($row['withdrawn_by']);
        $this->assertNull($row['withdrawn_at']);
        $this->assertNull($row['withdraw_note']);
    }

    // ── a host that has not run the migration yet ───────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_three_columns_can_still_withdraw_and_the_migration_comes_and_goes_cleanly(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->up();   // repeatable: a second run changes nothing
        foreach (['withdrawn_by', 'withdrawn_at', 'withdraw_note'] as $column) {
            $this->assertTrue(Schema::hasColumn('talent_offboarding_cases', $column), $column);
        }

        $migration->down();
        foreach (['withdrawn_by', 'withdrawn_at', 'withdraw_note'] as $column) {
            $this->assertFalse(Schema::hasColumn('talent_offboarding_cases', $column), "down() removes {$column}");
        }
        foreach (['status', 'activity_log', 'deleted_by', 'deleted_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('talent_offboarding_cases', $column), "and only those: {$column} is still there");
        }

        $case = $this->liveCase($this->asha);
        [$status, $body] = $this->hr('destroy', 'DELETE', ['note' => 'Nowhere to keep this yet'], $case);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame('Withdrawn', $this->row($case)['status'], 'withdrawn all the same');

        [, $all] = $this->hr('index');
        $this->assertSame('Withdrawn', $all['data'][0]['status']);
        $this->assertSame(['by_employee' => false, 'on' => '21 Dec 2026'], $all['data'][0]['withdrawal'], 'without who: the columns are not there yet');
        [$shown] = $this->hr('show', 'GET', [], $case);
        $this->assertSame(200, $shown);

        $migration->up();
        $this->assertTrue(Schema::hasColumn('talent_offboarding_cases', 'withdraw_note'), 'and the migration can run again');
    }
}
