<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The Employee Directory AFTER the grade system was taken out (S1, 30 Dec 2026): nothing of a grade is offered, read or filtered by, and a screen that has not been reloaded yet and still sends one
 * (a grade on a create or an edit, a `grade` in the list's query) changes nothing and breaks nothing. Real requests over the real route table with real tokens, in the people of
 * BuildsRolePermissionsWorld (the world EmployeeRoleAssignmentTest uses).
 */
class EmployeeWithoutGradeTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        // what one person and the list read besides the people: the colleague-visibility choices, and three MySQL functions sqlite has not
        Schema::create('user_preferences', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->text('pref_value')->nullable();
            $t->timestamps();
        });
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('TIME_FORMAT', fn ($time, $format) => $time === null ? null : substr((string) $time, 0, 5), 2);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode((string) $sep, array_filter($parts, fn ($p) => $p !== null)), -1);
        $pdo->sqliteCreateFunction('SUBSTRING_INDEX', fn ($text, $delimiter, $count) => $text === null ? null : implode((string) $delimiter, array_slice(explode((string) $delimiter, (string) $text), 0, (int) $count)), 3);
    }

    public function test_a_grade_an_old_screen_still_sends_on_an_edit_changes_nothing_and_the_rest_of_the_edit_is_saved(): void
    {
        $this->asPerson('a1', 'PUT', '/api/employees-management/5', ['user_profile_id' => 805, 'grade' => 'g2'])->assertOk();

        $this->assertSame(805, (int) DB::table('tbluser')->where('id', 5)->value('user_profile_id'), 'the edit itself is saved');
    }

    public function test_a_grade_an_old_screen_still_sends_on_a_create_does_not_stop_the_person_being_made(): void
    {
        $before = DB::table('tbluser')->count();

        $response = $this->asPerson('a1', 'POST', '/api/employees-management', ['first_name' => 'Brand', 'last_name' => 'New', 'email' => 'brandnew-grade@example.test', 'user_profile_id' => 804, 'grade' => 'g2']);

        $this->assertContains($response->getStatusCode(), [200, 201], $response->getContent());
        $this->assertSame($before + 1, DB::table('tbluser')->count());
    }

    public function test_the_reference_data_and_one_person_carry_no_grade(): void
    {
        $reference = $this->asPerson('a1', 'GET', '/api/employees-management/reference-data')->assertOk()->json('data');
        foreach (['grades', 'grade_ladder', 'grade_list'] as $key) {
            $this->assertArrayNotHasKey($key, $reference, $key);
        }

        $person = $this->asPerson('a1', 'GET', '/api/employees-management/5')->assertOk()->json('data');
        foreach (['grade', 'grade_code'] as $key) {
            $this->assertArrayNotHasKey($key, $person, $key);
        }
    }

    public function test_the_list_ignores_a_grade_filter_an_old_screen_still_sends(): void
    {
        $all = $this->asPerson('a1', 'GET', '/api/employees-management')->assertOk()->json();

        foreach (['g1', '_none', 'nonsense'] as $word) {
            $filtered = $this->asPerson('a1', 'GET', '/api/employees-management?grade=' . $word)->assertOk()->json();

            $this->assertSame(array_column($all['data'], 'id'), array_column($filtered['data'], 'id'), "grade={$word} keeps everybody: there is no grade to filter by");
        }

        foreach (['grade', 'grade_code'] as $key) {
            $this->assertArrayNotHasKey($key, $all['data'][0], $key);
        }
        $this->assertArrayNotHasKey('grade_filter', $all['meta']);
    }
}
