<?php

namespace Tests\Feature\EmployeeRecord;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * The shared patches of the legacy people controller (CONTRACT 5.3), through the real routes: a person with no job role no longer breaks the edit and the show answers, and a token
 * caller opens only the people of the organisation of their token.
 */
class LegacyUserPatchTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();

        Schema::table('tbluser', function ($t) {
            $t->string('occupation')->nullable();
        });
        foreach (['subject' => ['subject_name'], 'tblcustom_fields' => [], 'tblfields_data' => [], 'student_document_type' => [], 'staff_document' => [], 's_users_skills' => ['title'], 's_skill_matrix' => []] as $table => $strings) {
            Schema::create($table, function ($t) use ($table, $strings) {
                $t->id();
                if ($table !== 'student_document_type') {
                    $t->unsignedBigInteger('sub_institute_id')->nullable();
                }
                $t->timestamp('deleted_at')->nullable();
                foreach ($strings as $column) {
                    $t->string($column)->nullable();
                }
                if ($table === 'tblcustom_fields') {
                    $t->string('table_name')->nullable();
                    $t->string('status')->nullable();
                    $t->string('user_type')->nullable();
                }
                if ($table === 'tblfields_data') {
                    $t->unsignedBigInteger('field_id')->nullable();
                    $t->string('display_text')->nullable();
                    $t->string('display_value')->nullable();
                }
                if ($table === 'student_document_type') {
                    $t->integer('status')->nullable();
                    $t->string('user_type')->nullable();
                    $t->string('document_type')->nullable();
                }
                if ($table === 'staff_document') {
                    $t->unsignedBigInteger('user_id')->nullable();
                    $t->unsignedBigInteger('document_type_id')->nullable();
                }
                if ($table === 's_users_skills') {
                    foreach (['category', 'sub_category', 'description'] as $c) {
                        $t->string($c)->nullable();
                    }
                }
                if ($table === 's_skill_matrix') {
                    $t->unsignedBigInteger('user_id')->nullable();
                    $t->unsignedBigInteger('skill_id')->nullable();
                }
            });
        }

        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->id();
            $t->string('jobrole')->nullable();
            $t->string('skill')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function api(string $who, string $uri, int $tenant = self::T): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->get($uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query(['type' => 'API', 'sub_institute_id' => $tenant, 'syear' => 2026, 'token' => $this->tokens[$who]]));
    }

    public function test_the_edit_answers_for_a_person_with_no_job_role(): void
    {
        $answer = $this->api('a1', '/user/add_user/4/edit')->assertOk();

        $this->assertNull($answer->json('usersJobroleComponent'));
        $this->assertSame([], $answer->json('jobroleSkills'));
    }

    public function test_the_edit_answers_for_a_person_whose_job_role_was_deleted(): void
    {
        DB::table('s_user_jobrole')->insert(['id' => 9, 'jobrole' => 'Gone', 'sub_institute_id' => self::T, 'deleted_at' => '2026-12-01 00:00:00']);
        DB::table('tbluser')->where('id', 4)->update(['allocated_standards' => '9']);

        $this->api('a1', '/user/add_user/4/edit')->assertOk()->assertJsonPath('usersJobroleComponent', null);
    }

    public function test_the_show_answers_for_a_person_with_no_job_role(): void
    {
        $answer = $this->api('a1', '/user/add_user/4')->assertOk();

        $this->assertSame(0, $answer->json('totalSkills'));
    }

    public function test_a_token_caller_cannot_open_a_person_of_another_organisation_by_naming_it(): void
    {
        foreach (['/user/add_user/12/edit', '/user/add_user/12'] as $uri) {
            $this->api('a1', $uri, self::OTHER)->assertStatus(403)->assertJsonPath('message', 'You can open only the people of your own organisation.');
        }
    }

    public function test_the_organisation_of_the_token_is_the_only_one_that_opens(): void
    {
        $this->api('a2', '/user/add_user/12/edit', self::OTHER)->assertOk();
        $this->api('a2', '/user/add_user/4/edit', self::OTHER)->assertOk()->assertJsonPath('status', '0');
    }
}
