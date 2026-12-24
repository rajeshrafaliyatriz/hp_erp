<?php

namespace Tests\Feature\EmployeeRecord;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE FOUR PROBES, FOR EVERY ROUTE OF THE EMPLOYEE RECORD (CONTRACT 3), generated from ONE list.
 *
 *   1. the person's own record, or the right caller on it    -> the success the route promises
 *   2. a person of ANOTHER organisation                      -> 404 "The person was not found." (never 403: a 403 would confirm the person exists), and nothing is written
 *   3. a caller who has no right to this person              -> 403 with one plain sentence, and nothing is written
 *   4. no token                                              -> 401 "Token not provided"
 *
 * A route that is added to the Employee record without a row in `routes()` fails `test_every_route_of_the_employee_record_has_a_row_in_the_list`, so a new route cannot go live unprobed.
 */
class FourProbesTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private const NOT_FOUND = 'The person was not found.';

    private const NO_ACCESS = "You do not have access to this person's record.";

    private const NO_WRITE = "You do not have permission to change this person's record.";

    private const NOT_YOURS = 'You do not have permission to perform this action.';

    /** Who may use a route: READ = whoever may read the person | OWNER = the person themselves, HR and administrators may write | HR = only profile admin and hr (the route's middleware) | OPEN = no person in the route */
    private const READ = 'read';

    private const OWNER = 'owner';

    private const HR = 'hr';

    private const OPEN = 'open';

    private const CONTACT = ['full_name' => 'Kamal Trivedi', 'relationship' => 'father', 'phone_country_code' => '+91', 'phone_number' => '9876500011'];

    private const RESPONSIBILITY = ['level' => 3, 'title' => 'Own the budget review', 'details' => 'Prepares the review.'];

    /**
     * Every route of the Employee record: [method, the URI as the router has it, who may, the success status, a valid body].
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: int, 4: array<string, mixed>}>
     */
    private static function routes(): array
    {
        return [
            'options' => ['GET', 'api/employee-record/options', self::OPEN, 200, []],
            'emergency contacts: list' => ['GET', 'api/employee-record/{id}/emergency-contacts', self::READ, 200, []],
            'emergency contacts: add' => ['POST', 'api/employee-record/{id}/emergency-contacts', self::OWNER, 201, self::CONTACT],
            'emergency contacts: change' => ['PUT', 'api/employee-record/{id}/emergency-contacts/{contactId}', self::OWNER, 200, self::CONTACT],
            'emergency contacts: remove' => ['DELETE', 'api/employee-record/{id}/emergency-contacts/{contactId}', self::OWNER, 200, []],
            'responsibility: read' => ['GET', 'api/employee-record/{id}/responsibility', self::READ, 200, []],
            'responsibility: set the level' => ['PUT', 'api/employee-record/{id}/level', self::HR, 200, ['level' => 3]],
            'responsibility: add' => ['POST', 'api/employee-record/{id}/responsibilities', self::HR, 201, self::RESPONSIBILITY],
            'responsibility: change' => ['PUT', 'api/employee-record/{id}/responsibilities/{rid}', self::HR, 200, ['level' => 4, 'title' => 'Lead the month-end close']],
            'responsibility: remove' => ['DELETE', 'api/employee-record/{id}/responsibilities/{rid}', self::HR, 200, []],
            'reporting' => ['GET', 'api/employee-record/{id}/reporting', self::READ, 200, []],
            'certificates' => ['GET', 'api/employee-record/{id}/certificates', self::READ, 200, []],
            'history' => ['GET', 'api/employee-record/{id}/history', self::READ, 200, []],
        ];
    }

    /** @return array<string, array<int, mixed>> every route */
    public static function everyRoute(): array
    {
        return self::routes();
    }

    /** @return array<string, array<int, mixed>> the routes that name a person */
    public static function personRoutes(): array
    {
        return array_filter(self::routes(), fn (array $route) => $route[2] !== self::OPEN);
    }

    /** The id of a contact and of a responsibility of ASHA, made by HR, so the routes that name one have a real one to aim at. */
    private int $contactId = 0;

    private int $responsibilityId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
        $this->buildAuditStore();

        $this->contactId = (int) $this->api('POST', '/api/employee-record/' . self::ASHA . '/emergency-contacts', self::HIRA, self::CONTACT)->assertStatus(201)->json('data.item.id');
        $this->responsibilityId = (int) $this->api('POST', '/api/employee-record/' . self::ASHA . '/responsibilities', self::HIRA, self::RESPONSIBILITY)->assertStatus(201)->json('data.item.id');
    }

    /** The URL of a route for a person (`{id}`; the other placeholder is the contact or the responsibility of ASHA). */
    private function url(string $uri, int|string $person): string
    {
        return '/' . str_replace(['{id}', '{contactId}', '{rid}'], [(string) $person, (string) $this->contactId, (string) $this->responsibilityId], $uri);
    }

    /** Everything a probe must not change, as text. */
    private function stored(): string
    {
        return json_encode([
            DB::table('employee_emergency_contacts')->orderBy('id')->get()->all(),
            DB::table('employee_responsibilities')->orderBy('id')->get()->all(),
            DB::table('tbluser')->orderBy('id')->pluck('subject_ids', 'id')->all(),
        ], JSON_THROW_ON_ERROR);
    }

    // ---- 1. the success ----------------------------------------------------------------------------------------------------------------------------------------------------

    #[DataProvider('everyRoute')]
    public function test_probe_1_the_right_caller_on_the_persons_own_record_gets_what_the_route_promises(string $method, string $uri, string $kind, int $ok, array $body): void
    {
        $caller = $kind === self::HR ? self::HIRA : self::ASHA;

        $response = $this->api($method, $this->url($uri, self::ASHA), $caller, $body)->assertStatus($ok);

        $this->assertSame(1, $response->json('status'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame('', $response->json('message'));
    }

    // ---- 2. another organisation -------------------------------------------------------------------------------------------------------------------------------------------

    #[DataProvider('personRoutes')]
    public function test_probe_2_a_person_of_another_organisation_is_not_found_for_every_caller_and_nothing_is_written(string $method, string $uri, string $kind, int $ok, array $body): void
    {
        $before = $this->stored();

        // An administrator and an HR manager of THIS organisation asking for a person of the other one ...
        foreach ([self::ADITI, self::HIRA] as $caller) {
            $this->api($method, $this->url($uri, self::CHIRAG), $caller, $body)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => self::NOT_FOUND]);
        }

        // ... the administrator of the OTHER organisation asking for a person of this one ...
        $this->api($method, $this->url($uri, self::ASHA), self::DEEPA, $body)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => self::NOT_FOUND]);

        // ... a plain employee of the other organisation reaching for somebody here: the route's own gate refuses a route only HR may use, and the person is not found for the rest ...
        $this->api($method, $this->url($uri, self::ASHA), self::CHIRAG, $body)->assertStatus($kind === self::HR ? 403 : 404)
            ->assertExactJson(['status' => 0, 'message' => $kind === self::HR ? self::NOT_YOURS : self::NOT_FOUND]);

        // ... and a number that is not a person at all.
        foreach (['0', '99999999', 'abc', '-1', '91101abc'] as $nobody) {
            $this->api($method, $this->url($uri, $nobody), self::ADITI, $body)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => self::NOT_FOUND]);
        }

        $this->assertSame($before, $this->stored());
    }

    // ---- 3. no right -------------------------------------------------------------------------------------------------------------------------------------------------------

    #[DataProvider('personRoutes')]
    public function test_probe_3_a_caller_with_no_right_to_this_person_is_refused_in_one_plain_sentence_and_nothing_is_written(string $method, string $uri, string $kind, int $ok, array $body): void
    {
        $before = $this->stored();

        if ($kind === self::HR) {
            // Only profile admin and hr: the route's own middleware answers, before the controller.
            foreach ([self::BHARAT, self::ASHA, self::MANAV, self::ARUN] as $caller) {
                $this->api($method, $this->url($uri, self::ASHA), $caller, $body)->assertStatus(403)->assertExactJson(['status' => 0, 'message' => self::NOT_YOURS]);
            }
        } else {
            // A colleague may not even read the record.
            $this->api($method, $this->url($uri, self::ASHA), self::BHARAT, $body)->assertStatus(403)->assertExactJson(['status' => 0, 'message' => self::NO_ACCESS]);
        }

        if ($kind === self::OWNER) {
            // A manager and an auditor may read the record, and may not change it.
            foreach ([self::MANAV, self::ARUN] as $caller) {
                $this->api($method, $this->url($uri, self::ASHA), $caller, $body)->assertStatus(403)->assertExactJson(['status' => 0, 'message' => self::NO_WRITE]);
            }

            // The person themselves may change only their OWN emergency contacts, not a colleague's.
            $this->api($method, $this->url($uri, self::BHARAT), self::ASHA, $body)->assertStatus(403)->assertExactJson(['status' => 0, 'message' => self::NO_ACCESS]);
        }

        $this->assertSame($before, $this->stored());
    }

    // ---- 4. no token -------------------------------------------------------------------------------------------------------------------------------------------------------

    #[DataProvider('everyRoute')]
    public function test_probe_4_no_token_is_401_and_nothing_is_written(string $method, string $uri, string $kind, int $ok, array $body): void
    {
        $before = $this->stored();

        $this->api($method, $this->url($uri, self::ASHA), null, $body)->assertStatus(401)->assertJsonPath('message', 'Token not provided');

        $this->flushHeaders();
        $this->withHeader('Authorization', 'Bearer not-a-token-at-all');
        $this->json($method, $this->url($uri, self::ASHA), $body)->assertStatus(401);

        $this->assertSame($before, $this->stored());
    }

    // ---- the list is the whole truth ---------------------------------------------------------------------------------------------------------------------------------------

    public function test_every_route_of_the_employee_record_has_a_row_in_the_list(): void
    {
        $registered = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/employee-record')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $registered[] = $method . ' ' . $route->uri();
                }
            }
        }

        $listed = array_map(fn (array $route) => $route[0] . ' ' . $route[1], array_values(self::routes()));

        sort($registered);
        sort($listed);

        $this->assertSame($listed, $registered, 'a route of the Employee record without a row in the probe list, or a row without a route');
    }

    public function test_every_route_asks_for_a_token_and_the_ones_only_hr_may_use_say_so(): void
    {
        $seen = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/employee-record')) {
                continue;
            }

            $seen++;
            $this->assertContains('api.token', $route->gatherMiddleware(), $route->uri());

            $row = collect(self::routes())->first(fn (array $r) => $r[1] === $route->uri() && in_array($r[0], $route->methods(), true));

            $this->assertNotNull($row, $route->uri());
            $this->assertSame($row[2] === self::HR, in_array('profile:admin,hr', $route->gatherMiddleware(), true), $route->uri() . ': the middleware matches the kind in the list');
        }

        $this->assertSame(count(self::routes()), $seen);
    }
}
