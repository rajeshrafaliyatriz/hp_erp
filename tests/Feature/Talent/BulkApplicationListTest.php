<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Services\Talent\BulkRecruitingSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * The application list (`talent_jobapplicationcontroller::index`, GET /api/job-applications) with the bulk actions' two extra fields per row (22 Dec 2026): `recruiter_name`
 * and `tags`, found with two queries for the whole list and scoped to the caller's organisation, and absent (the list exactly as before) while the migration that creates
 * them has not been applied on a host.
 */
class BulkApplicationListTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    private function world(bool $applyMigration = true): void
    {
        $this->buildBulkRecruitingWorld($applyMigration);
        $this->hr = $this->bwPerson('Hema', 19);
    }

    /** @return array{0:int, 1:array<string, mixed>} */
    private function list(?int $asPerson = null): array
    {
        $request = Request::create('/api/job-applications', 'GET', [
            'type' => 'API', 'token' => $this->bwToken($asPerson ?? $this->hr), 'sub_institute_id' => self::ORG,
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(talent_jobapplicationcontroller::class)->index($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** @param array<string, mixed> $data @return array<int, array<string, mixed>> rows by id */
    private function rows(array $data): array
    {
        $byId = [];
        foreach ($data['data'] as $row) {
            $byId[$row['id']] = $row;
        }

        return $byId;
    }

    public function test_each_row_carries_its_recruiters_name_and_its_tags(): void
    {
        $this->world();
        $alice = $this->bwPerson('Alice', 22);
        $withBoth = $this->bwApplication();
        $plain = $this->bwApplication();
        DB::table('talent_job_applications')->where('id', $withBoth)->update(['recruiter_id' => $alice]);
        $this->bwTag($withBoth, 'Java');
        $this->bwTag($withBoth, 'Priority');

        [$status, $json] = $this->list();
        $rows = $this->rows($json);

        $this->assertSame(200, $status);
        $this->assertSame($alice, $rows[$withBoth]['recruiter_id']);
        $this->assertSame('Alice Tester', $rows[$withBoth]['recruiter_name']);
        $this->assertSame(['Java', 'Priority'], $rows[$withBoth]['tags']);
        $this->assertNull($rows[$plain]['recruiter_id']);
        $this->assertNull($rows[$plain]['recruiter_name']);
        $this->assertSame([], $rows[$plain]['tags']);
        $this->assertSame(['Pending Review', 'Under Review', 'Shortlisted', 'Assessment', 'Interview Scheduled', 'Offered', 'Hired', 'Rejected', 'Completed'], $json['options']['statuses'], 'the rest of the answer is as before');
    }

    public function test_the_tag_and_the_name_lookups_are_scoped_to_the_callers_organisation(): void
    {
        $this->world();
        $mine = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);
        $stranger = $this->bwPerson('Stranger', 22, self::OTHER_ORG);

        // damaged data on purpose: another organisation's tag row that points at MY application, and a recruiter id that is somebody in ANOTHER organisation
        $this->bwTag($mine, 'Leaked tag', self::OTHER_ORG);
        $this->bwTag($mine, 'Mine');
        $this->bwTag($theirs, 'Theirs', self::OTHER_ORG);
        DB::table('talent_job_applications')->where('id', $mine)->update(['recruiter_id' => $stranger]);

        [, $json] = $this->list();
        $rows = $this->rows($json);

        $this->assertSame([$mine], array_keys($rows), 'another organisation\'s application is not listed');
        $this->assertSame(['Mine'], $rows[$mine]['tags']);
        $this->assertNull($rows[$mine]['recruiter_name'], 'a name from another organisation is never shown');
        $this->assertStringNotContainsString('Stranger', json_encode($json));
        $this->assertStringNotContainsString('Leaked', json_encode($json));
        $this->assertStringNotContainsString('Theirs', json_encode($json));
    }

    public function test_two_extra_queries_serve_the_whole_list_however_long_it_is(): void
    {
        $this->world();
        $alice = $this->bwPerson('Alice', 22);
        $make = function (int $n) use ($alice) {
            for ($i = 0; $i < $n; $i++) {
                $id = $this->bwApplication();
                DB::table('talent_job_applications')->where('id', $id)->update(['recruiter_id' => $alice]);
                $this->bwTag($id, 'T' . $i);
            }
        };

        $count = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->list();
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return [count($log), count(array_filter($log, fn ($q) => str_contains($q, 'talent_application_tags')))];
        };

        $make(2);
        $this->list(); // the first call also asks whether the migration has been applied (remembered afterwards)
        [$few, $tagQueriesFew] = $count();
        $make(30);
        [$many, $tagQueriesMany] = $count();

        $this->assertSame($few, $many, 'the number of queries does not grow with the number of rows');
        $this->assertSame(1, $tagQueriesFew);
        $this->assertSame(1, $tagQueriesMany);
    }

    public function test_before_the_migration_the_list_is_exactly_what_it_was_with_no_new_fields_and_no_error(): void
    {
        $this->world(applyMigration: false);
        $a = $this->bwApplication();

        [$status, $json] = $this->list();
        $row = $this->rows($json)[$a];

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('tags', $row);
        $this->assertArrayNotHasKey('recruiter_name', $row);
        $this->assertArrayNotHasKey('recruiter_id', $row);
        $this->assertSame(['id', 'job_id', 'first_name', 'middle_name', 'last_name', 'email', 'status', 'sub_institute_id', 'created_by', 'updated_by', 'created_at', 'updated_at', 'deleted_at'], array_keys($row));
    }

    public function test_when_only_the_column_exists_the_name_is_added_and_the_tags_are_left_out(): void
    {
        $this->world();
        $alice = $this->bwPerson('Alice', 22);
        $a = $this->bwApplication();
        DB::table('talent_job_applications')->where('id', $a)->update(['recruiter_id' => $alice]);
        Schema::drop('talent_application_tags');
        BulkRecruitingSchema::forget();

        [$status, $json] = $this->list();
        $row = $this->rows($json)[$a];

        $this->assertSame(200, $status);
        $this->assertSame('Alice Tester', $row['recruiter_name']);
        $this->assertArrayNotHasKey('tags', $row);
    }

    public function test_a_failure_in_the_new_lookups_never_breaks_the_list(): void
    {
        $this->world();
        $a = $this->bwApplication();
        // a tag table that exists but is not the one the migration makes (no `tag` column): reading it throws
        Schema::drop('talent_application_tags');
        Schema::create('talent_application_tags', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
        });
        BulkRecruitingSchema::forget();

        [$status, $json] = $this->list();

        $this->assertSame(200, $status);
        $this->assertSame([$a], array_keys($this->rows($json)));
    }

    public function test_an_empty_list_is_still_an_empty_list(): void
    {
        $this->world();

        [$status, $json] = $this->list();

        $this->assertSame(200, $status);
        $this->assertSame([], $json['data']);
    }
}
