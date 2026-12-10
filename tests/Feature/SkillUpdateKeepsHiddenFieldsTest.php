<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\LibraryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Skill form shows only a name, a category and a description (FO5, decision DEC1: a Skill is one of the five KASBA kinds). The competency-type fields it used to show
 * are HIDDEN, never deleted - so a save from the trimmed form, which sends only what it shows, must leave every hidden column exactly as it was.
 *
 * Real data first (SELECT on dev, 5 Dec): tenant 6 holds 129 skills and 121 of them carry text in the hidden columns (related skills and tags as JSON text, an assessment method, certifications, an SOP
 * link, a task list ...). A trimmed form that blanked them on every save would have wiped 121 skills' details one edit at a time, with no error.
 *
 * What the server does with a key it is not sent (read in LibraryController::payload): nothing - the column is not in the UPDATE. This test pins it through the REAL update path
 * (`updateSkill`), reading the rows back through the controller's own list (what the screen reads). Only the login lookup and the activity log are replaced, by a subclass, because they need a
 * token and a user table. In-memory sqlite.
 */
class SkillUpdateKeepsHiddenFieldsTest extends TestCase
{
    private const T = 6102;
    private const OTHER = 6103;

    /** The shape of dev tenant 6, skill 2992 "Demand Analysis" (SELECT, 5 Dec); the three columns that are empty on tenant 6 are filled here because other organisations use them. */
    private const HIDDEN = [
        'department' => 'Development',
        'sub_department' => 'Backend',
        'status' => 'Active',
        'skill_status' => 'High-demand',
        'skill_code' => 'ICT-ACE-3002-1.1-1',
        'competency_type' => 'Skill',
        'skill_importance' => 'High',
        'proficiency_level' => '3',
        'related_skills' => '["Market Research", "Data Analysis", "Forecasting"]',
        'sub_skills' => 'Data Collection, Statistical Analysis, Trend Identification',
        'job_titles' => 'Business Analyst, Product Manager',
        'learning_resources' => 'Intro to demand planning (course 14)',
        'assesment_method' => 'Written tests, Case study analysis, Project evaluation',
        'certification_qualifications' => 'Certified Business Analysis Professional (CBAP)',
        'legal_compliance_relevance' => 'Demand analysis must comply with the Competition Act, 2002',
        'sop_practice_link' => 'https://www.iiba.org/standards-and-resources/babok/',
        'performance_metrics' => 'Accuracy of forecasts, Market share analysis, ROI on analysis',
        'common_errors_tips' => 'Inaccurate data sources, Ignoring regional market variations',
        'sme_contacts' => 'Market Research Analyst, Business Analyst',
        'bussiness_links' => 'https://en.wikipedia.org/wiki/Demand_analysis',
        'custom_tags' => '["Market Analysis", "Demand Forecasting"]',
        'skill_flow' => '1. Define the objective and scope of the analysis. 2. Identify the data.',
        'tasklist' => 'Collect market data, Analyze consumer trends, Generate demand forecasts',
        'experience_project' => 'Conducting market analysis for a new product launch',
        'skill_maps' => 'Maps onto the Business Analysis competency',
        'approve_status' => 'Approved',
    ];

    /** What the trimmed form shows: the name, the three category levels and the description. */
    private const VISIBLE = [
        'title' => 'Demand Analysis',
        'category' => 'Digital & Data Skills',
        'sub_category' => 'Data analytics',
        'micro_category' => 'Business and Project Management',
        'description' => 'Estimating how much of a product people will want.',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_users_skills', function ($t) {
            $t->bigIncrements('id');
            $t->string('title');
            foreach (array_keys(array_diff_key(self::VISIBLE + self::HIDDEN, ['title' => 1])) as $column) {
                $t->text($column)->nullable();
            }
            $t->unsignedInteger('department_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
            $t->dateTime('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('department');
            $t->dateTime('deleted_at')->nullable();
        });
        DB::table('hrms_departments')->insert(['id' => 7, 'sub_institute_id' => self::T, 'department' => 'Development']);
    }

    private function controller(): LibraryController
    {
        return new class extends LibraryController {
            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6102, 'user_id' => 1];
            }

            protected function logCompetencyActivity(
                int $subInstituteId, ?int $userId, string $action, string $description, ?string $subjectType = null,
                ?int $subjectId = null, ?string $subjectName = null, ?array $changes = null
            ): void {
            }
        };
    }

    private function seedSkill(int $id, int $tenant = self::T): void
    {
        DB::table('s_users_skills')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'department_id' => 7] + self::VISIBLE + self::HIDDEN);
    }

    /** One skill as the screen's own list returns it. */
    private function readBack(int $id): array
    {
        $body = $this->controller()->skills(Request::create('/x', 'GET', ['per_page' => 50]))->getData(true);

        foreach ($body['data'] as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }

        return [];
    }

    private function save(int $id, array $body)
    {
        return $this->controller()->updateSkill(Request::create('/x', 'PUT', $body), $id);
    }

    private function assertHiddenUnchanged(array $row, string $when): void
    {
        foreach (self::HIDDEN as $column => $value) {
            $this->assertSame($value, $row[$column], "{$column} changed {$when}");
        }
        $this->assertSame(7, (int) $row['department_id'], "department_id changed {$when}");
    }

    public function test_a_save_that_sends_only_the_visible_fields_leaves_every_hidden_column_as_it_was(): void
    {
        $this->seedSkill(2992);

        // The smallest real save: the name only.
        $this->assertSame(200, $this->save(2992, ['title' => 'Demand Analysis and Forecasting'])->getStatusCode());
        $row = $this->readBack(2992);
        $this->assertSame('Demand Analysis and Forecasting', $row['title']);
        $this->assertHiddenUnchanged($row, 'after a title-only save');

        // Everything the trimmed form shows, changed together.
        $visible = [
            'title' => 'Demand Analysis',
            'category' => 'Digital Skills',
            'sub_category' => 'Analytics',
            'micro_category' => 'Planning',
            'description' => 'Estimating demand.',
        ];
        $this->assertSame(200, $this->save(2992, $visible)->getStatusCode());
        $row = $this->readBack(2992);
        foreach ($visible as $column => $value) {
            $this->assertSame($value, $row[$column], "{$column} was not saved");
        }
        $this->assertHiddenUnchanged($row, 'after saving all five visible fields');
    }

    public function test_an_empty_value_that_is_sent_still_clears_that_one_column_and_only_that_one(): void
    {
        $this->seedSkill(2992);

        $this->assertSame(200, $this->save(2992, ['learning_resources' => ''])->getStatusCode());

        $row = $this->readBack(2992);
        $this->assertNull($row['learning_resources'], 'a key that is sent as empty is how another client clears a column');
        foreach (array_diff_key(self::HIDDEN, ['learning_resources' => 1]) as $column => $value) {
            $this->assertSame($value, $row[$column], "{$column} changed when only learning_resources was sent");
        }
        $this->assertSame(self::VISIBLE['title'], $row['title']);
    }

    public function test_the_hidden_fields_are_still_accepted_on_create_and_returned_on_read(): void
    {
        $body = ['title' => 'Forecasting'] + self::HIDDEN;
        unset($body['approve_status']); // not a writable column of the form's payload; the approval workflow sets it

        $created = $this->controller()->storeSkill(Request::create('/x', 'POST', $body));
        $this->assertSame(200, $created->getStatusCode());
        $id = (int) $created->getData(true)['data']['id'];

        $row = $this->readBack($id);
        foreach (array_diff_key(self::HIDDEN, ['approve_status' => 1]) as $column => $value) {
            $this->assertSame($value, $row[$column], "{$column} was not stored or not returned");
        }
        $this->assertSame(7, (int) $row['department_id'], 'the department name still resolves to its id');
    }

    public function test_another_organisations_skill_is_not_found_and_is_not_touched(): void
    {
        $this->seedSkill(3001, self::OTHER);

        $response = $this->save(3001, ['title' => 'Hijacked', 'learning_resources' => '']);

        $this->assertSame(404, $response->getStatusCode());
        $stored = (array) DB::table('s_users_skills')->where('id', 3001)->first();
        $this->assertSame(self::VISIBLE['title'], $stored['title']);
        $this->assertSame(self::HIDDEN['learning_resources'], $stored['learning_resources']);
    }
}
