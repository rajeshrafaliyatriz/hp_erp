<?php

namespace Tests\Feature\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\Api\Competency\AiAssessmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTalentAssessmentWorld;
use Tests\TestCase;

/**
 * Recruitment > Candidate assessments > "New exam template": THE JOB ROLES COME FROM THE ORGANISATION'S OWN LIBRARY (Talent round 2, 25 Dec 2026).
 *
 * The picker (`GET /api/talent/assessment/jobroles`) used to read the GLOBAL skills catalogue (3,347 roles, no organisation column, the first 200) while saving a template checks the id against
 * the organisation's library `s_user_jobrole`. It now lists that library, scoped by the token, with what each role can be assessed on. Through the real routes and their middleware, with real
 * tokens, on hand-built roles (see BuildsTalentAssessmentWorld for the numbers).
 *
 * Also here, because they are the same screen's other half: a removed template of a role is revived by creating it again (the unique key ignores `deleted_at`), and the template list says what
 * each template stands on today.
 */
class TalentAssessmentRolesTest extends TestCase
{
    use BuildsTalentAssessmentWorld;

    private int $recruiter;

    private int $employee;

    private int $otherRecruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAssessmentWorld();

        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Eli', 17);
        $this->otherRecruiter = $this->hsPerson('Olga', 22, self::HS_T2);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} the status and the decoded answer of a request by a person, through the real route and its middleware */
    private function asPerson(?int $userId, string $method, string $uri, array $body = []): array
    {
        $headers = $userId === null ? [] : ['Authorization' => 'Bearer ' . $this->hsToken($userId)];
        $response = $this->withHeaders($headers)->json($method, $uri, $body);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    /** @return array<string, mixed> a valid template for a role */
    private function templateBody(int $roleId, array $over = []): array
    {
        return $over + [
            'jobrole_id' => $roleId, 'title' => 'Hiring exam', 'test_types' => ['domain_knowledge', 'aptitude'],
            'question_count' => 6, 'total_marks' => 30, 'qualification_marks' => 18, 'time_limit_minutes' => 45,
        ];
    }

    private function postings(): void
    {
        // two live postings on the Accountant (one of them closed), a deleted one, one with no role, and one of the other organisation
        $this->hsPosting('AP clerk', self::HS_T, ['jobrole_id' => self::R_ACCOUNTANT]);
        $this->hsPosting('Old AP clerk', self::HS_T, ['jobrole_id' => self::R_ACCOUNTANT, 'status' => 'Closed']);
        $this->hsPosting('Deleted AP clerk', self::HS_T, ['jobrole_id' => self::R_ACCOUNTANT, 'deleted_at' => self::HS_NOW]);
        $this->hsPosting('No role at all');
        $this->hsPosting('Other org posting', self::HS_T2, ['jobrole_id' => self::R_OTHER]);
    }

    // ── the picker ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_picker_lists_the_organisations_own_roles_and_what_each_can_be_assessed_on(): void
    {
        $this->postings();
        $this->assessmentTemplate(self::R_CLERK);

        [$status, $body] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles');

        $this->assertSame(200, $status, 'a recruiter is allowed: the route gate is unchanged');
        $this->assertSame(1, $body['status']);
        $this->assertSame(3, $body['total']);

        $rows = collect($body['data'])->keyBy('id');
        $this->assertSame([self::R_ACCOUNTANT, self::R_CLERK, self::R_GHOST], $rows->keys()->all(), 'the organisation\'s live roles, by name: no retired role, none of organisation 7');

        $this->assertSame([
            'id' => self::R_ACCOUNTANT, 'jobrole' => 'Accountant', 'department' => 'Finance', 'competency_count' => 2, 'catalogue_linked' => false,
            'strategy' => 'competency', 'open_postings' => 2, 'has_template' => false,
        ], $rows[self::R_ACCOUNTANT], 'two competencies mapped; two postings carry it (the deleted one and the one with no role are not counted, a closed one is: the match never reads status)');
        $this->assertSame([
            'id' => self::R_CLERK, 'jobrole' => 'Clerk', 'department' => 'Finance', 'competency_count' => 0, 'catalogue_linked' => true,
            'strategy' => 'catalogue', 'open_postings' => 0, 'has_template' => true,
        ], $rows[self::R_CLERK], 'nothing mapped, but linked to the skills catalogue: the catalogue path is open');
        $this->assertSame([
            'id' => self::R_GHOST, 'jobrole' => 'Ghost', 'department' => 'Operations', 'competency_count' => 0, 'catalogue_linked' => false,
            'strategy' => 'none', 'open_postings' => 0, 'has_template' => false,
        ], $rows[self::R_GHOST], 'neither: no exam can be written for it');
    }

    public function test_every_role_the_picker_offers_is_accepted_by_save_and_nothing_else_is(): void
    {
        $this->assessmentTemplate(self::R_CLERK);

        [, $roles] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles');

        foreach ($roles['data'] as $role) {
            [$status, $saved] = $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody($role['id']));

            if ($role['has_template']) {
                $this->assertSame(422, $status, 'the role that already has a template is told so, not refused as a stranger');
                $this->assertSame('duplicate_jobrole', $saved['reason']);
                $this->assertSame($role['id'], (int) DB::table('talent_assessment_blueprints')->where('id', $saved['data']['id'])->value('jobrole_id'), 'and is told WHICH template to edit');

                continue;
            }

            $this->assertSame(200, $status, $role['jobrole'] . ': ' . json_encode($saved));
        }

        // a role of another organisation and a retired one are not in the library, and are refused in the same words
        foreach ([self::R_OTHER, self::R_RETIRED, 987654] as $stranger) {
            [$status, $refused] = $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody($stranger));
            $this->assertSame(422, $status, 'role ' . $stranger);
            $this->assertStringContainsString('not in your organisation', $refused['message']);
        }

        $this->assertSame(0, DB::table('talent_assessment_blueprints')->where('sub_institute_id', self::HS_T2)->count());
    }

    public function test_another_organisations_recruiter_sees_only_their_own_roles(): void
    {
        [$status, $body] = $this->asPerson($this->otherRecruiter, 'GET', '/api/talent/assessment/jobroles');

        $this->assertSame(200, $status);
        $this->assertSame([self::R_OTHER], array_column($body['data'], 'id'));
        $this->assertNotContains('Accountant', array_column($body['data'], 'jobrole'));
    }

    public function test_the_route_gate_is_unchanged_an_employee_is_refused_and_nobody_without_a_token_is_let_in(): void
    {
        $this->assertSame(403, $this->asPerson($this->employee, 'GET', '/api/talent/assessment/jobroles')[0]);
        $this->assertContains($this->asPerson(null, 'GET', '/api/talent/assessment/jobroles')[0], [401, 403]);
    }

    public function test_the_search_looks_in_the_role_name_and_the_department_and_is_not_capped(): void
    {
        [, $byDepartment] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles', ['q' => 'fina']);
        $this->assertSame([self::R_ACCOUNTANT, self::R_CLERK], array_column($byDepartment['data'], 'id'));

        [, $byName] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles', ['q' => 'ghos']);
        $this->assertSame([self::R_GHOST], array_column($byName['data'], 'id'));

        [, $none] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles', ['q' => 'zzz']);
        $this->assertSame([], $none['data']);
        $this->assertSame(0, $none['total']);

        // no cap of 200: a library of 250 roles is listed whole
        $rows = [];
        for ($i = 0; $i < 250; $i++) {
            $rows[] = ['id' => 2000 + $i, 'sub_institute_id' => self::HS_T, 'jobrole' => sprintf('Bulk role %03d', $i), 'department' => 'Bulk', 'catalogue_jobrole_id' => null, 'deleted_at' => null];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('s_user_jobrole')->insert($chunk);
        }
        [, $all] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles');
        $this->assertSame(253, $all['total']);
        $this->assertCount(253, $all['data']);
    }

    public function test_the_competency_count_is_the_one_the_competency_modules_own_picker_shows_and_both_follow_an_archived_competency(): void
    {
        $picker = new class(self::HS_T) extends AiAssessmentController {
            public function __construct(private int $tenant)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 1];
            }
        };
        $pickerCounts = fn () => collect(json_decode((string) $picker->jobroles(Request::create('/competency/ai-assessment/jobroles', 'GET'))->getContent(), true)['data']['roles'])
            ->pluck('competency_count', 'id')->map(fn ($n) => (int) $n)->all();
        $talentCounts = fn () => collect($this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/jobroles')[1]['data'])->pluck('competency_count', 'id')->all();

        $this->assertSame($pickerCounts(), $talentCounts());
        $this->assertSame(2, $talentCounts()[self::R_ACCOUNTANT]);

        // FO11: an archived competency does not count - in either list
        DB::table('competency')->where('id', self::C_REPORTS)->update(['approve_status' => 'Cancelled']);
        $this->assertSame($pickerCounts(), $talentCounts());
        $this->assertSame(1, $talentCounts()[self::R_ACCOUNTANT]);
    }

    // ── the templates ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_removed_template_is_brought_back_by_creating_it_again_instead_of_failing_on_the_unique_key(): void
    {
        [, $first] = $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody(self::R_ACCOUNTANT));
        $id = $first['data']['id'];
        $author = DB::table('talent_assessment_blueprints')->where('id', $id)->value('created_by');

        $this->assertSame(200, $this->asPerson($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $id)[0]);
        $this->assertSame([], $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/blueprints')[1]['data'], 'a removed template is not listed');

        [$status, $again] = $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody(self::R_ACCOUNTANT, [
            'title' => 'Second try', 'question_count' => 8, 'total_marks' => 40, 'qualification_marks' => 25, 'is_active' => false,
        ]));

        $this->assertSame(200, $status, json_encode($again));
        $this->assertSame($id, $again['data']['id'], 'the same row: the role has one slot');
        $this->assertTrue($again['data']['revived']);

        $rows = DB::table('talent_assessment_blueprints')->where('sub_institute_id', self::HS_T)->where('jobrole_id', self::R_ACCOUNTANT)->get();
        $this->assertCount(1, $rows, 'one row for the role, deleted or not');
        $this->assertNull($rows[0]->deleted_at, 'revived');
        $this->assertSame('Second try', $rows[0]->title);
        $this->assertSame(8, (int) $rows[0]->question_count);
        $this->assertSame(40, (int) $rows[0]->total_marks);
        $this->assertSame(25, (int) $rows[0]->qualification_marks);
        $this->assertSame(0, (int) $rows[0]->is_active, 'the fields just sent are applied');
        $this->assertSame($author, $rows[0]->created_by, 'its author is kept');

        $listed = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/blueprints')[1]['data'];
        $this->assertSame([$id], array_column($listed, 'id'));
    }

    public function test_a_live_template_still_refuses_a_second_one_for_the_same_role(): void
    {
        $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody(self::R_ACCOUNTANT));
        [$status, $body] = $this->asPerson($this->recruiter, 'POST', '/api/talent/assessment/blueprints', $this->templateBody(self::R_ACCOUNTANT));

        $this->assertSame(422, $status);
        $this->assertSame('duplicate_jobrole', $body['reason']);
    }

    public function test_each_template_says_what_it_stands_on_today_and_how_many_postings_can_use_it(): void
    {
        $this->postings();
        foreach ([self::R_ACCOUNTANT, self::R_CLERK, self::R_GHOST] as $role) {
            $this->assessmentTemplate($role);
        }

        [$status, $body] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertSame(200, $status);

        $byRole = collect($body['data'])->keyBy('jobrole_id');
        $this->assertSame(['competency', 2, 2], [$byRole[self::R_ACCOUNTANT]['strategy_today'], $byRole[self::R_ACCOUNTANT]['competency_count'], $byRole[self::R_ACCOUNTANT]['open_postings']]);
        $this->assertSame(['catalogue', 0, 0], [$byRole[self::R_CLERK]['strategy_today'], $byRole[self::R_CLERK]['competency_count'], $byRole[self::R_CLERK]['open_postings']]);
        $this->assertSame(['none', 0, 0], [$byRole[self::R_GHOST]['strategy_today'], $byRole[self::R_GHOST]['competency_count'], $byRole[self::R_GHOST]['open_postings']]);

        // the answer follows the map on the day: unmap the Accountant and the same template now stands on the catalogue (or on nothing)
        DB::table('jobrole_competency_map')->where('jobrole_id', self::R_ACCOUNTANT)->delete();
        $after = collect($this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/blueprints')[1]['data'])->keyBy('jobrole_id');
        $this->assertSame('none', $after[self::R_ACCOUNTANT]['strategy_today']);
    }

    public function test_the_templates_list_answers_on_a_host_whose_jobrole_table_has_no_sector_column(): void
    {
        // On the live and the dev database `s_user_jobrole` has NO `sector` column (only `s_jobrole` does). The test world gave it one, which hid a 500 on the whole list: the screen read
        // "No exam templates yet" however many tests a role had (found in a real browser run on a copy of the dev database, 26 Dec 2026).
        $this->assessmentTemplate(self::R_ACCOUNTANT);
        Schema::table('s_user_jobrole', fn ($table) => $table->dropColumn('sector'));
        RecordSchema::flush();

        try {
            [$status, $body] = $this->asPerson($this->recruiter, 'GET', '/api/talent/assessment/blueprints');

            $this->assertSame(200, $status);
            $row = collect($body['data'])->firstWhere('jobrole_id', self::R_ACCOUNTANT);
            $this->assertNotNull($row, 'the template is listed');
            $this->assertNull($row['sector'], 'a host without the column answers null');
            $this->assertNotNull($row['jobrole'], 'the role name still comes through');
        } finally {
            RecordSchema::flush();
        }
    }
}
