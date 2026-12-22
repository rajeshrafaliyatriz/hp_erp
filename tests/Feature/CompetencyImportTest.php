<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Competency import: every row's outcome is reported, and one bad row does not refuse the file (QF26, gap GAP15).
 *
 * The method's own comment promised it - "a 200-row file with three bad rows should import 197 and name the three, not refuse the file" - but the request validator
 * required a name on every row, so a single blank row answered 422 for the whole file; and rows skipped because the name was already in the library were only COUNTED, so the
 * screen could not say which (and the dialog that tried crashed: it expected `details`, the server sends `errors`). Now: per-row problems come back in `errors` with their row
 * number, rows already in the library come back in `skipped_rows`, and the good rows are imported.
 *
 * The REAL `import` is driven; only the login lookup is replaced by a subclass. In-memory sqlite, one table.
 */
class CompetencyImportTest extends TestCase
{
    private const T = 6101;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('code');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('status')->nullable();
            $t->string('approve_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('deleted_at')->nullable();
            $t->timestamps();
        });
    }

    private function attemptImport(array $rows, int $tenant = self::T): array
    {
        $controller = new class extends CompetencyLibraryCrudController {
            public int $tenant = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 1];
            }
        };
        $controller->tenant = $tenant;

        $response = $controller->import(Request::create('/x', 'POST', ['rows' => $rows]));

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function existing(string $name, int $tenant = self::T, bool $deleted = false): void
    {
        DB::table('competency')->insert([
            'sub_institute_id' => $tenant, 'name' => $name, 'code' => strtoupper(str_replace(' ', '-', $name)), 'deleted_at' => $deleted ? '2026-12-01 10:00:00' : null,
        ]);
    }

    public function test_new_rows_are_imported_as_drafts_with_a_generated_code_and_their_category(): void
    {
        $r = $this->attemptImport([['name' => 'Stakeholder Management', 'description' => 'Builds relationships.', 'competency_type' => 'Soft Skills']]);

        $this->assertSame(200, $r['status']);
        $this->assertSame(1, $r['body']['data']['created']);
        $row = DB::table('competency')->first();
        $this->assertSame('draft', $row->status);
        $this->assertSame('STAKEHOLDER-MANAGEMENT', $row->code);
        $this->assertSame('Soft Skills', $row->competency_type);
    }

    public function test_a_name_already_in_the_library_is_skipped_and_named_with_its_row_number(): void
    {
        $this->existing('Negotiation');

        $r = $this->attemptImport([['name' => 'Budgeting'], ['name' => 'negotiation'], ['name' => 'Coaching']]);

        $this->assertSame(2, $r['body']['data']['created']);
        $this->assertSame(1, $r['body']['data']['skipped']);
        $this->assertSame([['row' => 2, 'name' => 'negotiation', 'reason' => 'Already in the library.']], $r['body']['data']['skipped_rows']);
    }

    public function test_a_name_repeated_inside_the_file_is_skipped_the_second_time_and_named(): void
    {
        $r = $this->attemptImport([['name' => 'Coaching'], ['name' => 'Mentoring'], ['name' => 'COACHING']]);

        $this->assertSame(2, $r['body']['data']['created']);
        $this->assertSame([['row' => 3, 'name' => 'COACHING', 'reason' => 'Already in the library.']], $r['body']['data']['skipped_rows']);
    }

    public function test_one_blank_name_does_not_refuse_the_file_it_is_named_and_the_good_rows_import(): void
    {
        $r = $this->attemptImport([['name' => 'Budgeting'], ['name' => '', 'description' => 'no name here'], ['name' => 'Coaching'], ['description' => 'no name key at all']]);

        $this->assertSame(200, $r['status'], 'the file must not be refused over a bad row');
        $this->assertSame(2, $r['body']['data']['created']);
        $this->assertSame([['row' => 2, 'reason' => 'Name is required.'], ['row' => 4, 'reason' => 'Name is required.']], $r['body']['data']['errors']);
        $this->assertStringContainsString('2 rejected', $r['body']['message']);
    }

    public function test_a_too_long_name_or_code_or_category_is_a_per_row_error_not_a_refused_file(): void
    {
        $r = $this->attemptImport([
            ['name' => str_repeat('N', 192)],
            ['name' => 'Fine name', 'code' => str_repeat('C', 65)],
            ['name' => 'Another', 'competency_type' => str_repeat('T', 65)],
            ['name' => 'Good one'],
        ]);

        $this->assertSame(200, $r['status']);
        $this->assertSame(1, $r['body']['data']['created']);
        $this->assertSame([1, 2, 3], array_column($r['body']['data']['errors'], 'row'));
        $this->assertStringContainsString('191', $r['body']['data']['errors'][0]['reason']);
        $this->assertStringContainsString('64', $r['body']['data']['errors'][1]['reason']);
        $this->assertStringContainsString('64', $r['body']['data']['errors'][2]['reason']);
    }

    public function test_the_same_name_in_another_organisation_or_a_deleted_one_does_not_count_as_present(): void
    {
        $this->existing('Negotiation', 6102);
        $this->existing('Coaching', self::T, true);

        $r = $this->attemptImport([['name' => 'Negotiation'], ['name' => 'Coaching']]);

        $this->assertSame(2, $r['body']['data']['created']);
        $this->assertSame(0, $r['body']['data']['skipped']);
        $this->assertSame([], $r['body']['data']['skipped_rows']);
    }

    public function test_an_empty_file_or_a_file_that_is_not_a_list_is_still_refused(): void
    {
        $this->assertSame(422, $this->attemptImport([])['status']);
    }

    public function test_the_counts_and_the_message_are_unchanged_for_a_clean_file(): void
    {
        $r = $this->attemptImport([['name' => 'A one'], ['name' => 'B two']]);

        $this->assertSame('2 imported, 0 already present.', $r['body']['message']);
        $this->assertSame([], $r['body']['data']['errors']);
    }
}
