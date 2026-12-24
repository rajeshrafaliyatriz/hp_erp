<?php

namespace Tests\Feature\Mobility;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * T-B19 (b), who may be named as the successor of a critical role (contract C3 of the BE-3 / FE-2 contract, 24 Dec 2026).
 *
 * `POST /api/mobility/successions` took `successor_user_id` as a bare integer: a person of ANOTHER organisation, a person who had left (deleted), and the person who already HOLDS the critical
 * role could all be named as its successor, and the slate then said that the holder is being groomed to replace themself. A successor is now a live person (`tbluser.deleted_at` empty) of the
 * caller's organisation (else 422 "The successor must be a person of your organisation.") who does not already hold the role (else 422 "A person who already holds this role cannot be named as
 * its successor."). "Holds the role" is what the rest of the application means by it (ResolvesEmployeeJobRole): the person's `jobtitle_id`, and only when that is empty the first role in their
 * `allocated_standards`. The duplicate rule (400) is unchanged; an update still changes readiness, the emergency flag and the status, and never the successor.
 *
 * Real requests over the real route table, as HR (the writes are `profile:admin,hr`).
 */
class ClosureBe3SuccessionTest extends TeamScopeWorldTestCase
{
    private const NOT_OF_YOUR_ORGANISATION = 'The successor must be a person of your organisation.';

    private const HOLDS_THE_ROLE = 'A person who already holds this role cannot be named as its successor.';

    private const THE_ROLE = 5;

    private const ANOTHER_ROLE = 6;

    private const ROLE_OF_THE_OTHER_ORGANISATION = 9;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        DB::table('s_user_jobrole')->insert([
            ['id' => self::THE_ROLE, 'sub_institute_id' => self::ORG, 'jobrole' => 'Head of Engineering', 'deleted_at' => null],
            ['id' => self::ANOTHER_ROLE, 'sub_institute_id' => self::ORG, 'jobrole' => 'Engineer', 'deleted_at' => null],
            ['id' => self::ROLE_OF_THE_OTHER_ORGANISATION, 'sub_institute_id' => self::OTHER_ORG, 'jobrole' => 'Role of the other organisation', 'deleted_at' => null],
        ]);
    }

    /** A person of organisation 6 with a role on the master row: both columns the application reads a role from. */
    private function personWithRole(string $name, ?int $jobtitleId, ?string $allocated): int
    {
        $id = $this->person($name, 17);
        DB::table('tbluser')->where('id', $id)->update(['jobtitle_id' => $jobtitleId, 'allocated_standards' => $allocated]);

        return $id;
    }

    /** @param array<string, mixed> $over */
    private function nominate(int $successor, array $over = [], ?int $caller = null): TestResponse
    {
        return $this->api($caller ?? $this->hema, 'POST', '/mobility/successions', $over + [
            'critical_jobrole_id' => self::THE_ROLE, 'successor_user_id' => $successor, 'readiness' => 'Ready Now', 'emergency_successor' => false, 'status' => 'Active',
        ]);
    }

    private function plans(): int
    {
        return DB::table('s_mobility_succession_plans')->count();
    }

    /* ------------------------------------------------------------------ who may be named */

    public function test_a_live_person_of_the_organisation_who_does_not_hold_the_role_is_named(): void
    {
        $successor = $this->personWithRole('Sam', null, null);

        $response = $this->nominate($successor);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertSame($successor, (int) $response->json('data.successor_user_id'));
        $this->assertSame(self::THE_ROLE, (int) $response->json('data.critical_jobrole_id'));
        $this->assertSame('Head of Engineering', $response->json('data.critical_jobrole_name'));
        $this->assertSame(1, $this->plans());
    }

    public function test_a_person_who_holds_another_role_is_named(): void
    {
        $byTitle = $this->personWithRole('Jess', self::ANOTHER_ROLE, null);
        $byAllocation = $this->personWithRole('Kim', null, (string) self::ANOTHER_ROLE);

        $this->assertSame(201, $this->nominate($byTitle)->getStatusCode());
        $this->assertSame(201, $this->nominate($byAllocation)->getStatusCode());
        $this->assertSame(2, $this->plans());
    }

    public function test_a_person_of_another_organisation_is_refused_in_the_sentence_and_nothing_is_written(): void
    {
        $response = $this->nominate($this->olga);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(self::NOT_OF_YOUR_ORGANISATION, $response->json('message'));
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(0, $this->plans());
    }

    public function test_a_person_who_has_left_is_refused_as_not_of_the_organisation(): void
    {
        $gone = $this->personWithRole('Gone', null, null);
        DB::table('tbluser')->where('id', $gone)->update(['deleted_at' => '2026-11-01 10:00:00']);

        $response = $this->nominate($gone);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(self::NOT_OF_YOUR_ORGANISATION, $response->json('message'));
        $this->assertSame(0, $this->plans());
    }

    public function test_a_number_that_is_nobody_is_refused_as_not_of_the_organisation(): void
    {
        $response = $this->nominate(987654);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(self::NOT_OF_YOUR_ORGANISATION, $response->json('message'));
        $this->assertSame(0, $this->plans());
    }

    /* ------------------------------------------------------------------ who holds the role */

    /** @return array<string, array{0: ?int, 1: ?string}> the jobtitle_id and the allocated_standards of a person who HOLDS role 5 */
    public static function whoHoldsTheRole(): array
    {
        return [
            'by the job title'                                  => [self::THE_ROLE, null],
            'by the job title, with a zero in the other column' => [self::THE_ROLE, '0'],
            'by the allocated role alone'                       => [null, (string) self::THE_ROLE],
            'by the allocated role alone (a zero job title)'    => [0, (string) self::THE_ROLE],
            'by the first of a list of allocated roles'         => [null, self::THE_ROLE . ',' . self::ANOTHER_ROLE],
            'by the job title, the allocation naming the same'  => [self::THE_ROLE, (string) self::THE_ROLE],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whoHoldsTheRole')]
    public function test_the_person_who_already_holds_the_role_is_refused_in_the_sentence_and_nothing_is_written(?int $jobtitleId, ?string $allocated): void
    {
        $holder = $this->personWithRole('Holly', $jobtitleId, $allocated);

        $response = $this->nominate($holder);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(self::HOLDS_THE_ROLE, $response->json('message'));
        $this->assertSame(0, $response->json('status'));
        $this->assertSame(0, $this->plans());
    }

    /** @return array<string, array{0: ?int, 1: ?string}> people who do NOT hold role 5, though it appears somewhere on their row */
    public static function whoDoesNotHoldTheRole(): array
    {
        return [
            'the job title is another role (it wins, as everywhere else)'         => [self::ANOTHER_ROLE, (string) self::THE_ROLE],
            'the role is only second in a list of allocated roles'                => [null, self::ANOTHER_ROLE . ',' . self::THE_ROLE],
            'the role only looks like it: 55 is not 5'                            => [null, '55'],
            'a text in the allocated column'                                      => [null, 'Head of Engineering'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whoDoesNotHoldTheRole')]
    public function test_a_person_who_does_not_hold_the_role_by_the_applications_own_reading_is_named(?int $jobtitleId, ?string $allocated): void
    {
        $person = $this->personWithRole('Pat', $jobtitleId, $allocated);

        $response = $this->nominate($person);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertSame(1, $this->plans());
    }

    public function test_the_holder_of_another_role_is_refused_only_for_the_role_they_hold(): void
    {
        $engineer = $this->personWithRole('Eli', self::ANOTHER_ROLE, null);

        $refused = $this->nominate($engineer, ['critical_jobrole_id' => self::ANOTHER_ROLE]);
        $named = $this->nominate($engineer, ['critical_jobrole_id' => self::THE_ROLE]);

        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(self::HOLDS_THE_ROLE, $refused->json('message'));
        $this->assertSame(201, $named->getStatusCode());
    }

    /* ------------------------------------------------------------------ what stays as it was */

    public function test_naming_the_same_successor_twice_still_answers_400(): void
    {
        $successor = $this->personWithRole('Sam', null, null);

        $this->assertSame(201, $this->nominate($successor)->getStatusCode());
        $again = $this->nominate($successor, ['readiness' => 'Ready in 1-2 Years']);

        $this->assertSame(400, $again->getStatusCode(), $again->getContent());
        $this->assertSame('This successor has already been nominated for this role', $again->json('message'));
        $this->assertSame(1, $this->plans());
    }

    public function test_the_same_person_may_be_the_successor_of_two_different_roles(): void
    {
        $successor = $this->personWithRole('Sam', null, null);

        $this->assertSame(201, $this->nominate($successor)->getStatusCode());
        $this->assertSame(201, $this->nominate($successor, ['critical_jobrole_id' => self::ANOTHER_ROLE])->getStatusCode());
    }

    public function test_the_other_refusals_of_the_create_are_unchanged(): void
    {
        $successor = $this->personWithRole('Sam', null, null);

        // a role that is not the organisation's: still not found, before the successor is looked at
        $foreignRole = $this->nominate($this->olga, ['critical_jobrole_id' => self::ROLE_OF_THE_OTHER_ORGANISATION]);
        $this->assertSame(404, $foreignRole->getStatusCode());
        $this->assertSame('Critical jobrole not found', $foreignRole->json('message'));

        // the shape of the request: a word where a number goes is the validator's 422, not ours
        $shape = $this->nominate($successor, ['readiness' => 'Next week']);
        $this->assertSame(422, $shape->getStatusCode());
        $this->assertNotSame(self::NOT_OF_YOUR_ORGANISATION, $shape->json('message'));

        // an Employee is refused at the gate
        $gate = $this->nominate($successor, [], $this->asha);
        $this->assertSame(403, $gate->getStatusCode());

        $this->assertSame(0, $this->plans());
    }

    public function test_an_update_changes_the_slate_entry_and_never_the_successor(): void
    {
        $successor = $this->personWithRole('Sam', null, null);
        $plan = (int) $this->nominate($successor)->json('data.id');

        $response = $this->api($this->hema, 'PUT', '/mobility/successions/' . $plan, [
            'readiness' => 'Ready in 2+ Years', 'status' => 'Inactive', 'successor_user_id' => $this->olga, 'critical_jobrole_id' => self::ANOTHER_ROLE,
        ]);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $stored = DB::table('s_mobility_succession_plans')->where('id', $plan)->first();
        $this->assertSame($successor, (int) $stored->successor_user_id, 'the successor is not changed by an update, whoever the body names');
        $this->assertSame(self::THE_ROLE, (int) $stored->critical_jobrole_id);
        $this->assertSame('Ready in 2+ Years', $stored->readiness);
        $this->assertSame('Inactive', $stored->status);
    }
}
