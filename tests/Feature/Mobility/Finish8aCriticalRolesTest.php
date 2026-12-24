<?php

namespace Tests\Feature\Mobility;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * D5 of the finish run (24 Dec 2026): CRITICAL ROLES for succession.
 *
 * HR marks job roles of its own organisation as critical (`PUT /api/mobility/jobroles/{id}/critical`, `s_user_jobrole.is_critical`). Once at least one role of an organisation is marked, the
 * list the "Add successor" form offers (`GET /api/mobility/filters`, key `critical_jobroles`) holds ONLY the marked roles; while none is, it holds every role of the organisation, exactly as the
 * form always had. `critical_roles_flagged` says which. `jobroles` itself is never narrowed (Record Transfer, Record Promotion and the internal jobs pick from it).
 *
 * Real requests over the real route table, with real tokens, in the in-memory world of the team rule (people of every role, two organisations). What is proved: the flag is set and cleared by
 * HR and nobody else (the route's gate: an employee, a reporting manager and an auditor get 403, a missing token 401, and nothing changes); a role of another organisation, a deleted role and a
 * number that is no role are all the same 404; a flag of another organisation never counts; the list is narrowed only for the people who may read the succession slate, and only on a host that has
 * the column (on a host without it the write is a plain 503 and the answer of `filters` has neither key); the nomination rule itself is untouched (an unmarked role can still be named); the
 * migration adds one nullable column that reads 0 for every role that exists, is safe to repeat, and drops only itself.
 */
class Finish8aCriticalRolesTest extends TeamScopeWorldTestCase
{
    private const MIGRATION = '2027_01_29_130100_add_is_critical_to_s_user_jobrole.php';

    private const ENGINEERING = 31;

    private const FINANCE = 32;

    private const ACCOUNTANT = 33;

    private const RETIRED_ROLE = 34;

    private const OTHER_ORG_ROLE = 39;

    protected function setUp(): void
    {
        parent::setUp();

        // sqlite has no CONCAT, which the filters endpoint names people with (MariaDB's behaviour is what the endpoint is written for)
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));

        DB::table('s_user_jobrole')->insert([
            ['id' => self::ENGINEERING, 'sub_institute_id' => self::ORG, 'jobrole' => 'Head of Engineering', 'deleted_at' => null],
            ['id' => self::FINANCE, 'sub_institute_id' => self::ORG, 'jobrole' => 'Finance Controller', 'deleted_at' => null],
            ['id' => self::ACCOUNTANT, 'sub_institute_id' => self::ORG, 'jobrole' => 'Accountant', 'deleted_at' => null],
            ['id' => self::RETIRED_ROLE, 'sub_institute_id' => self::ORG, 'jobrole' => 'Retired role', 'deleted_at' => '2026-11-01 10:00:00'],
            ['id' => self::OTHER_ORG_ROLE, 'sub_institute_id' => self::OTHER_ORG, 'jobrole' => 'Role of the other organisation', 'deleted_at' => null],
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The migration of this run, for real, on the world's table (which has no such column). */
    private function addTheColumn(): void
    {
        (require base_path('database/migrations/' . self::MIGRATION))->up();
    }

    private function mark(int $caller, int $role, mixed $value = true): TestResponse
    {
        return $this->api($caller, 'PUT', '/mobility/jobroles/' . $role . '/critical', ['is_critical' => $value]);
    }

    /** @return list<int> the ids of the roles of the organisation that are marked, ascending */
    private function marked(int $tenant = self::ORG): array
    {
        return DB::table('s_user_jobrole')->where('sub_institute_id', $tenant)->where('is_critical', 1)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<string, mixed> the `data` of `GET /api/mobility/filters` as a person */
    private function filters(int $caller): array
    {
        $response = $this->api($caller, 'GET', '/mobility/filters');
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        return $response->json('data');
    }

    /** @param  array<int, array{value: int, label: string}>  $options @return list<int> */
    private function values(array $options): array
    {
        $values = array_map(fn (array $option) => (int) $option['value'], $options);
        sort($values);

        return $values;
    }

    // ── the migration ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_migration_adds_one_nullable_column_that_reads_zero_for_every_role_that_exists_and_is_safe_to_repeat(): void
    {
        $this->assertFalse(Schema::hasColumn('s_user_jobrole', 'is_critical'));

        $migration = require base_path('database/migrations/' . self::MIGRATION);
        $migration->up();
        $migration->up();   // twice: nothing happens the second time

        $column = collect(Schema::getColumns('s_user_jobrole'))->firstWhere('name', 'is_critical');
        $this->assertTrue($column['nullable']);
        $this->assertSame(5, DB::table('s_user_jobrole')->where('is_critical', 0)->count(), 'every role that exists reads "not critical"');
        $this->assertSame([], $this->marked());

        $migration->down();
        $migration->down();   // twice: nothing happens the second time
        $this->assertFalse(Schema::hasColumn('s_user_jobrole', 'is_critical'));
        $this->assertSame(5, DB::table('s_user_jobrole')->count(), 'down() removed only the column');
    }

    // ── setting and clearing the mark ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_marks_a_role_and_takes_the_mark_away(): void
    {
        $this->addTheColumn();

        $set = $this->mark($this->hema, self::FINANCE, true);

        $this->assertSame(200, $set->getStatusCode(), $set->getContent());
        $this->assertSame(1, $set->json('status'));
        $this->assertSame(self::FINANCE, (int) $set->json('data.id'));
        $this->assertSame('Finance Controller', $set->json('data.jobrole'));
        $this->assertTrue($set->json('data.is_critical'));
        $this->assertTrue($set->json('data.critical_roles_flagged'));
        $this->assertSame([self::FINANCE], $this->marked());

        $again = $this->mark($this->hema, self::FINANCE, true);
        $this->assertSame(200, $again->getStatusCode(), 'marking a marked role again is not an error');
        $this->assertSame([self::FINANCE], $this->marked());

        $cleared = $this->mark($this->hema, self::FINANCE, false);
        $this->assertSame(200, $cleared->getStatusCode(), $cleared->getContent());
        $this->assertFalse($cleared->json('data.is_critical'));
        $this->assertFalse($cleared->json('data.critical_roles_flagged'), 'no role of the organisation is marked any more');
        $this->assertSame([], $this->marked());
    }

    public function test_an_administrator_may_do_it_too(): void
    {
        $this->addTheColumn();

        $this->assertSame(200, $this->mark($this->adam, self::ENGINEERING)->getStatusCode());
        $this->assertSame([self::ENGINEERING], $this->marked());
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function spellings(): array
    {
        return [
            'true'  => [true, true],
            'one'   => [1, true],
            '"1"'   => ['1', true],
            'false' => [false, false],
            'zero'  => [0, false],
            '"0"'   => ['0', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('spellings')]
    public function test_the_usual_spellings_of_yes_and_no_are_understood(mixed $value, bool $critical): void
    {
        $this->addTheColumn();
        DB::table('s_user_jobrole')->where('id', self::ACCOUNTANT)->update(['is_critical' => $critical ? 0 : 1]);

        $response = $this->mark($this->hema, self::ACCOUNTANT, $value);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertSame($critical, $response->json('data.is_critical'));
        $this->assertSame($critical ? [self::ACCOUNTANT] : [], $this->marked());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badBodies(): array
    {
        return [
            'nothing'      => [[]],
            'a word'       => [['is_critical' => 'maybe']],
            'a list'       => [['is_critical' => [1]]],
            'a big number' => [['is_critical' => 7]],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('badBodies')]
    public function test_a_body_that_is_not_yes_or_no_is_a_422_and_writes_nothing(array $body): void
    {
        $this->addTheColumn();

        $response = $this->api($this->hema, 'PUT', '/mobility/jobroles/' . self::FINANCE . '/critical', $body);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(0, $response->json('status'));
        $this->assertSame([], $this->marked());
    }

    // ── who may ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nobody_but_hr_and_the_administrator_may_mark_a_role(): void
    {
        $this->addTheColumn();

        foreach (['an employee' => $this->asha, 'a reporting manager' => $this->meera, 'a department head' => $this->dhruv, 'an auditor' => $this->arun, 'an executive' => $this->xavier] as $who => $person) {
            $response = $this->mark($person, self::FINANCE);
            $this->assertSame(403, $response->getStatusCode(), $who . ': ' . $response->getContent());
        }

        $noToken = $this->json('PUT', '/api/mobility/jobroles/' . self::FINANCE . '/critical', ['is_critical' => true]);
        $this->assertSame(401, $noToken->getStatusCode(), 'no token, no write');

        $this->assertSame([], $this->marked(), 'not one of them changed anything');
    }

    // ── whose role ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_role_of_another_organisation_a_deleted_role_and_a_number_that_is_no_role_are_the_same_404(): void
    {
        $this->addTheColumn();

        foreach ([self::OTHER_ORG_ROLE, self::RETIRED_ROLE, 987654] as $role) {
            $response = $this->mark($this->hema, $role);
            $this->assertSame(404, $response->getStatusCode(), 'role ' . $role . ': ' . $response->getContent());
            $this->assertSame('Job role not found', $response->json('message'));
        }

        $this->assertSame([], $this->marked(self::ORG));
        $this->assertSame([], $this->marked(self::OTHER_ORG), 'the other organisation\'s role was not touched either');
    }

    public function test_the_other_organisations_hr_marks_its_own_role_and_that_flips_nothing_here(): void
    {
        $this->addTheColumn();
        $otherHr = $this->person('Hana', 20, self::OTHER_ORG);

        $this->assertSame(200, $this->mark($otherHr, self::OTHER_ORG_ROLE)->getStatusCode());
        $this->assertSame([self::OTHER_ORG_ROLE], $this->marked(self::OTHER_ORG));

        $mine = $this->filters($this->hema);
        $this->assertFalse($mine['critical_roles_flagged'], 'a role the other organisation marked is not a flag of this one');
        $this->assertSame([self::ENGINEERING, self::FINANCE, self::ACCOUNTANT], $this->values($mine['critical_jobroles']));

        // and the other organisation's HR cannot reach a role of this one
        $this->assertSame(404, $this->mark($otherHr, self::FINANCE)->getStatusCode());
        $this->assertSame([], $this->marked(self::ORG));
    }

    // ── the list the "Add successor" form offers ────────────────────────────────────────────────────────────────────────────────

    public function test_while_no_role_is_marked_the_list_is_every_role_as_before(): void
    {
        $this->addTheColumn();

        $data = $this->filters($this->hema);

        $this->assertFalse($data['critical_roles_flagged']);
        $this->assertSame([self::ENGINEERING, self::FINANCE, self::ACCOUNTANT], $this->values($data['critical_jobroles']), 'the live roles of the organisation, not the deleted one, not the other organisation\'s');
        $this->assertSame($data['jobroles'], $data['critical_jobroles'], 'the very same list, in the same order and shape');
        $this->assertSame(['value', 'label'], array_keys($data['critical_jobroles'][0]));
    }

    public function test_once_a_role_is_marked_the_list_holds_only_the_marked_roles_and_jobroles_is_never_narrowed(): void
    {
        $this->addTheColumn();
        $this->mark($this->hema, self::FINANCE);
        $this->mark($this->hema, self::ENGINEERING);

        $data = $this->filters($this->hema);

        $this->assertTrue($data['critical_roles_flagged']);
        $this->assertSame([self::ENGINEERING, self::FINANCE], $this->values($data['critical_jobroles']));
        $this->assertSame(['Finance Controller', 'Head of Engineering'], array_column($data['critical_jobroles'], 'label'), 'in the same order as jobroles');
        $this->assertSame([self::ENGINEERING, self::FINANCE, self::ACCOUNTANT], $this->values($data['jobroles']), 'Record Transfer, Record Promotion and the internal jobs still pick from every role');

        // taking the last mark away is the way back to every role
        $this->mark($this->hema, self::FINANCE, false);
        $this->mark($this->hema, self::ENGINEERING, false);
        $back = $this->filters($this->hema);
        $this->assertFalse($back['critical_roles_flagged']);
        $this->assertSame([self::ENGINEERING, self::FINANCE, self::ACCOUNTANT], $this->values($back['critical_jobroles']));
    }

    public function test_a_marked_role_that_was_deleted_no_longer_counts(): void
    {
        $this->addTheColumn();
        $this->mark($this->hema, self::ACCOUNTANT);
        DB::table('s_user_jobrole')->where('id', self::ACCOUNTANT)->update(['deleted_at' => '2026-12-20 10:00:00']);

        $data = $this->filters($this->hema);

        $this->assertFalse($data['critical_roles_flagged'], 'the only marked role is gone: no role is marked');
        $this->assertSame([self::ENGINEERING, self::FINANCE], $this->values($data['critical_jobroles']));
    }

    public function test_only_the_people_who_may_read_the_succession_slate_are_told_which_roles_are_critical(): void
    {
        $this->addTheColumn();
        $this->mark($this->hema, self::FINANCE);

        foreach (['hr' => $this->hema, 'an administrator' => $this->adam, 'an executive' => $this->xavier, 'an auditor' => $this->arun] as $who => $person) {
            $data = $this->filters($person);
            $this->assertSame([self::FINANCE], $this->values($data['critical_jobroles']), $who);
        }

        foreach (['an employee' => $this->asha, 'a reporting manager' => $this->meera, 'a department head' => $this->dhruv] as $who => $person) {
            $data = $this->filters($person);
            $this->assertArrayNotHasKey('critical_jobroles', $data, $who);
            $this->assertArrayNotHasKey('critical_roles_flagged', $data, $who);
            $this->assertArrayHasKey('jobroles', $data, $who . ' still has the list every form of Mobility uses');
        }
    }

    public function test_the_mark_narrows_what_is_offered_and_is_not_a_new_rule_of_nominating(): void
    {
        $this->addTheColumn();
        $this->mark($this->hema, self::FINANCE);
        $successor = $this->person('Sam', 17);

        $response = $this->api($this->hema, 'POST', '/mobility/successions', [
            'critical_jobrole_id' => self::ACCOUNTANT, 'successor_user_id' => $successor, 'readiness' => 'Ready Now', 'emergency_successor' => false, 'status' => 'Active',
        ]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, DB::table('s_mobility_succession_plans')->count());
    }

    // ── a host that does not have the column yet ────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_column_answers_a_plain_503_to_the_write_and_the_filters_answer_is_what_it_was(): void
    {
        $this->assertFalse(Schema::hasColumn('s_user_jobrole', 'is_critical'));

        $write = $this->mark($this->hema, self::FINANCE);
        $this->assertSame(503, $write->getStatusCode(), $write->getContent());
        $this->assertSame('Critical roles are not available on this host yet.', $write->json('message'));
        $this->assertFalse(Schema::hasColumn('s_user_jobrole', 'is_critical'), 'the controller never alters a table');

        // a role that does not exist is still a 404 on such a host (the role is looked up first)
        $this->assertSame(404, $this->mark($this->hema, 987654)->getStatusCode());

        $data = $this->filters($this->hema);
        $this->assertArrayNotHasKey('critical_jobroles', $data);
        $this->assertArrayNotHasKey('critical_roles_flagged', $data);
        $this->assertSame([self::ENGINEERING, self::FINANCE, self::ACCOUNTANT], $this->values($data['jobroles']));
    }
}
