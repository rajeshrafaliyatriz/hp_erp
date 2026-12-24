<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * D6 of the finish run (24 Dec 2026): what a person was HIRED on, read by HR and by nobody else (`GET /api/employees-management/{id}/hire-terms`).
 *
 * Real requests over the real route table with real tokens, in the in-memory world of the team rule (people of every role, two organisations). What is proved: the gate is the one of the salary
 * screens (administrator and HR yes; an employee, the person it is about, a reporting manager, a department head, an auditor and an executive 403 with the amount nowhere in the body; no token 401);
 * the person is looked up inside the caller's own organisation (another organisation's employee and a number that is nobody are the same 404); the answer carries the employment type, designation,
 * grade and CTC and whether payroll already has a salary structure for the person; it is marked no-store; a person who was not hired through an offer reads null for the CTC; and a host that has not
 * applied the two migrations still answers (the missing parts read null).
 */
class Finish8bHireTermsEndpointTest extends TeamScopeWorldTestCase
{
    private const AMOUNT = 912345;

    private int $hired;

    private int $notHired;

    protected function setUp(): void
    {
        parent::setUp();

        // the people lists of the world keep a designation only; the real table also has the grade (`level`) and soft deletes
        Schema::table('org_designation', function ($t) {
            $t->string('level')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        if (! Schema::hasTable('employee_salary_structures')) {
            Schema::create('employee_salary_structures', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('employee_id');
                $t->text('employee_salary_data')->nullable();
                $t->string('year', 4);
                $t->unsignedBigInteger('sub_institute_id');
                $t->timestamps();
                $t->softDeletes();
            });
        }

        $this->hired = $this->person('Hired', 17, self::ORG, self::LEGAL);
        $this->notHired = $this->person('Veteran', 17, self::ORG, self::LEGAL);
    }

    private function migrate(): void
    {
        (require base_path('database/migrations/2027_01_29_140000_add_employment_type_to_tbluser.php'))->up();
        (require base_path('database/migrations/2027_01_29_140100_create_hrms_employee_ctc_table.php'))->up();
    }

    /** The person as a hire leaves them: a type, a designation and grade, and a CTC row of the accepted offer. */
    private function hire(?int $person = null, ?string $ctcText = null, mixed $amount = self::AMOUNT): void
    {
        $person ??= $this->hired;
        DB::table('tbluser')->where('id', $person)->update(['employment_type' => 'Full-Time']);
        DB::table('org_designation')->insert(['sub_institute_id' => self::ORG, 'user_id' => $person, 'designation' => 'Executive', 'level' => 'G2']);
        DB::table('hrms_employee_ctc')->insert([
            'sub_institute_id' => self::ORG, 'employee_id' => $person, 'ctc' => $amount, 'ctc_text' => $ctcText ?? (string) self::AMOUNT, 'currency' => 'INR', 'period' => 'year',
            'effective_from' => '2026-12-15', 'source_offer_id' => $this->nextOffer++, 'created_at' => '2026-12-14 10:00:00', 'updated_at' => '2026-12-14 10:00:00',
        ]);
    }

    /** The offer id of the next hire: the first of a test is 77, and each offer is the source of one row only (the table's unique key). */
    private int $nextOffer = 77;

    private function terms(int $caller, ?int $of = null): TestResponse
    {
        return $this->api($caller, 'GET', '/employees-management/' . ($of ?? $this->hired) . '/hire-terms');
    }

    public function test_the_route_is_gated_like_the_salary_screens_and_only_reads(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/employees-management/{id}/hire-terms');

        $this->assertNotNull($route);
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('profile:admin,hr', $route->gatherMiddleware());
    }

    public function test_hr_and_the_administrator_read_what_the_person_was_hired_on(): void
    {
        $this->migrate();
        $this->hire();

        foreach ([$this->hema, $this->adam] as $caller) {
            $response = $this->terms($caller);

            $this->assertSame(200, $response->getStatusCode(), $response->getContent());
            $this->assertSame(1, $response->json('status'));
            $this->assertSame($this->hired, $response->json('data.employee_id'));
            $this->assertSame('Full-Time', $response->json('data.employment_type'));
            $this->assertSame('Executive', $response->json('data.designation'));
            $this->assertSame('G2', $response->json('data.grade'));
            $this->assertSame(self::AMOUNT, (int) $response->json('data.ctc.amount'));
            $this->assertSame((string) self::AMOUNT, $response->json('data.ctc.text'));
            $this->assertSame('INR', $response->json('data.ctc.currency'));
            $this->assertSame('year', $response->json('data.ctc.period'));
            $this->assertSame('2026-12-15', $response->json('data.ctc.effective_from'));
            $this->assertSame(77, $response->json('data.ctc.offer_id'));
            $this->assertSame(['exists' => false, 'latest_year' => null], $response->json('data.salary_structure'), 'payroll has no structure for the person yet: that is what HR still has to set up');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_the_answer_says_when_payroll_already_has_a_structure_and_never_shows_pay_heads(): void
    {
        $this->migrate();
        $this->hire();
        DB::table('employee_salary_structures')->insert([
            ['employee_id' => $this->hired, 'employee_salary_data' => '{"1":123456}', 'year' => '2025', 'sub_institute_id' => self::ORG, 'deleted_at' => null],
            ['employee_id' => $this->hired, 'employee_salary_data' => '{"1":654321}', 'year' => '2026', 'sub_institute_id' => self::ORG, 'deleted_at' => null],
            ['employee_id' => $this->hired, 'employee_salary_data' => '{"1":111111}', 'year' => '2030', 'sub_institute_id' => self::ORG, 'deleted_at' => '2026-12-01 10:00:00'],
        ]);

        $response = $this->terms($this->hema);

        $this->assertSame(['exists' => true, 'latest_year' => 2026], $response->json('data.salary_structure'), 'a deleted structure does not count');
        $this->assertStringNotContainsString('123456', $response->getContent());
        $this->assertStringNotContainsString('654321', $response->getContent(), 'the pay heads are payroll\'s: this answer never repeats them');
    }

    public function test_nobody_but_administrators_and_hr_may_read_it_not_even_the_person_it_is_about(): void
    {
        $this->migrate();
        $this->hire();

        foreach ([
            'the person it is about' => $this->hired, 'another employee' => $this->asha, 'a reporting manager' => $this->meera, 'a department head' => $this->dhruv,
            'an auditor' => $this->arun, 'an executive' => $this->xavier,
        ] as $who => $caller) {
            $response = $this->terms($caller);

            $this->assertSame(403, $response->getStatusCode(), $who);
            $this->assertStringNotContainsString((string) self::AMOUNT, $response->getContent(), $who);
        }

        $noToken = $this->getJson('/api/employees-management/' . $this->hired . '/hire-terms');
        $this->assertSame(401, $noToken->getStatusCode());
        $this->assertStringNotContainsString((string) self::AMOUNT, $noToken->getContent());
    }

    public function test_a_person_of_another_organisation_a_deleted_one_and_nobody_are_the_same_404(): void
    {
        $this->migrate();
        $this->hire();
        $this->hire($this->olga);   // a hire of the OTHER organisation (its CTC row says organisation 6 on purpose: damaged data must not leak either)
        $gone = $this->person('Gone', 17, self::ORG, self::LEGAL);
        $this->hire($gone);
        DB::table('tbluser')->where('id', $gone)->update(['deleted_at' => '2026-12-01 10:00:00']);

        $bodies = [];
        foreach ([$this->olga, $gone, 999999] as $id) {
            $response = $this->terms($this->hema, $id);
            $this->assertSame(404, $response->getStatusCode(), 'person ' . $id);
            $bodies[] = $response->getContent();
        }

        $this->assertSame([$bodies[0]], array_values(array_unique($bodies)), 'the three cases cannot be told apart');
        $this->assertStringNotContainsString((string) self::AMOUNT, implode('', $bodies));
    }

    public function test_the_hr_of_another_organisation_cannot_read_this_ones_hire(): void
    {
        $this->migrate();
        $this->hire();
        $otherHr = $this->person('OtherHr', 20, self::OTHER_ORG);

        $response = $this->terms($otherHr);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString((string) self::AMOUNT, $response->getContent());
    }

    public function test_a_person_who_was_not_hired_through_an_offer_reads_null_where_nothing_was_recorded(): void
    {
        $this->migrate();
        $this->hire();

        $response = $this->terms($this->hema, $this->notHired);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->json('data.employment_type'));
        $this->assertNull($response->json('data.designation'));
        $this->assertNull($response->json('data.grade'));
        $this->assertNull($response->json('data.ctc'));
    }

    public function test_an_offer_with_words_instead_of_a_number_shows_the_words_and_no_amount(): void
    {
        $this->migrate();
        $this->hire($this->hired, '6-8 LPA', null);

        $response = $this->terms($this->hema);

        $this->assertNull($response->json('data.ctc.amount'));
        $this->assertSame('6-8 LPA', $response->json('data.ctc.text'));
    }

    public function test_a_host_that_has_not_applied_the_migrations_still_answers(): void
    {
        // no migration: no tbluser.employment_type and no hrms_employee_ctc
        $response = $this->terms($this->hema);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertNull($response->json('data.employment_type'));
        $this->assertNull($response->json('data.ctc'));
        $this->assertSame(['exists' => false, 'latest_year' => null], $response->json('data.salary_structure'));
    }

    public function test_nothing_can_be_written_through_the_route(): void
    {
        $this->migrate();
        $this->hire();

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->api($this->hema, $method, '/employees-management/' . $this->hired . '/hire-terms', ['ctc' => 1]);
            $this->assertContains($response->getStatusCode(), [404, 405], $method . ' is not a route');
        }
        $this->assertSame(self::AMOUNT, (int) DB::table('hrms_employee_ctc')->value('ctc'));
    }
}
