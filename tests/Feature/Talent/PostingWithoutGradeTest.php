<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_jobpostingcontroller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Job postings (requisitions) AFTER the grade system was taken out (S1, 30 Dec 2026): a requisition no longer names a designation or a grade of the organisation's ladder, and a screen that has not
 * been reloaded yet and still sends one (`designation_id`, `grade_id`) is simply not listened to. The real controller in the recruitment world of BE-1 (in-memory sqlite, real tokens), whose
 * `talent_job_postings` has neither column, as a host that ran the drop migration has none.
 */
class PostingWithoutGradeTest extends TestCase
{
    use BuildsClosureBe1World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** @param array<string, mixed> $body @return array{0: int, 1: array<string, mixed>} */
    private function store(array $body = []): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'store', $this->hr, 'POST', $body + ['title' => 'Accountant']);
    }

    /** @param array<string, mixed> $body @return array{0: int, 1: array<string, mixed>} */
    private function update(int $id, array $body): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'update', $this->hr, 'PUT', $body, [], (string) $id);
    }

    public function test_the_world_has_neither_ladder_column(): void
    {
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'designation_id'));
        $this->assertFalse(Schema::hasColumn('talent_job_postings', 'grade_id'));
    }

    public function test_a_requisition_is_created_and_answered_without_a_designation_or_a_grade(): void
    {
        [$status, $json] = $this->store();

        $this->assertSame(200, $status, json_encode($json));
        foreach (['designation_id', 'grade_id', 'designation_name', 'grade_name'] as $key) {
            $this->assertArrayNotHasKey($key, $json['data'], $key);
        }
        $this->assertSame('Accountant', DB::table('talent_job_postings')->where('id', (int) $json['data']['id'])->value('title'));
    }

    public function test_the_codes_an_old_screen_still_posts_are_not_listened_to_and_do_not_break_a_save(): void
    {
        [$status, $json] = $this->store(['designation_id' => 'g2', 'grade_id' => 'g2']);

        $this->assertSame(200, $status, json_encode($json));
        $id = (int) $json['data']['id'];
        $this->assertArrayNotHasKey('grade_id', (array) DB::table('talent_job_postings')->where('id', $id)->first());

        [$edited, $answer] = $this->update($id, ['title' => 'Senior Accountant', 'designation_id' => 'g1', 'grade_id' => '']);

        $this->assertSame(200, $edited, json_encode($answer));
        $this->assertSame('Senior Accountant', DB::table('talent_job_postings')->where('id', $id)->value('title'), 'the rest of the edit is saved');
    }

    public function test_the_list_carries_no_designation_or_grade_and_no_ladder_for_the_form(): void
    {
        $this->posting(['title' => 'Analyst']);

        [$status, $json] = $this->send(app(talent_jobpostingcontroller::class), 'index', $this->hr, 'GET');

        $this->assertSame(200, $status, json_encode($json));
        $this->assertArrayNotHasKey('grade_ladder', $json);
        $this->assertNotEmpty($json['data']);
        foreach (['designation_id', 'grade_id', 'designation_name', 'grade_name'] as $key) {
            $this->assertArrayNotHasKey($key, $json['data'][0], $key);
        }
    }
}
