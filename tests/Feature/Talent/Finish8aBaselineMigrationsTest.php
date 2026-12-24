<?php

namespace Tests\Feature\Talent;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D12 of the finish run (24 Dec 2026): the five BASELINE migrations of the legacy talent tables (`talent_job_postings`, `talent_job_applications`, `talent_interview_panel`,
 * `talent_interview_schedules`, `talent_evaluation_form`), run for real on in-memory sqlite.
 *
 * What is proved:
 *   - on an EMPTY database each one creates its table, with exactly the columns and the named indexes it promises; running it again changes nothing and loses no row; its down() does nothing;
 *   - on a database that ALREADY HAS the table (made differently, with a row in it) each one does nothing at all and does not fail: the table, its columns and its row are exactly as they were;
 *   - the file names sort before the first migration that needs the tables (`2025_12_27_120317_require_legacy_talent_interview_tables`, which refuses to go on without two of them), and NO
 *     other migration of the repository that touches them sorts before the first baseline;
 *   - a baseline leaves out every column a LATER migration adds (some of them add it without asking whether it is there, which would end a fresh installation in "duplicate column"; the
 *     guarded ones add an index with their column) and keeps every column a later migration needs to find: each claim is anchored in the text of the later file, so a change to that file
 *     is noticed here;
 *   - what MariaDB 10.1 cannot take (JSON, generated columns, foreign keys) is not in these files, every index is named, and no index name is one another migration already uses.
 *
 * What is NOT proved here, and cannot be on sqlite: the whole chain (these five, then the later migrations that alter the tables with raw MySQL statements) on an empty MariaDB. That needs one
 * run of `php artisan migrate` on a scratch MariaDB schema (see the report of track BE-8a).
 */
class Finish8aBaselineMigrationsTest extends TestCase
{
    /** table => [file, columns in order, named indexes] */
    private const BASELINES = [
        'talent_job_postings' => [
            '2025_12_27_120000_create_baseline_talent_job_postings_table.php',
            ['id', 'title', 'department_id', 'location', 'employment_type', 'experience', 'education', 'priority_level', 'positions', 'min_salary', 'max_salary', 'deadline', 'skills',
                'certifications', 'benefits', 'description', 'status', 'sub_institute_id', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at'],
            ['tjp_department_idx', 'tjp_tenant_idx'],
        ],
        'talent_job_applications' => [
            '2025_12_27_120001_create_baseline_talent_job_applications_table.php',
            ['id', 'job_id', 'first_name', 'middle_name', 'last_name', 'email', 'mobile', 'current_location', 'employment_type', 'experience', 'education', 'expected_salary', 'skills',
                'certifications', 'resume_path', 'applied_date', 'status', 'sub_institute_id', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at'],
            ['tapp_job_idx'],
        ],
        'talent_interview_panel' => [
            '2025_12_27_120002_create_baseline_talent_interview_panel_table.php',
            ['id', 'sub_institute_id', 'panel_name', 'target_positions', 'description', 'available_interviewers', 'status', 'created_at', 'updated_at', 'deleted_at'],
            ['tip_tenant_idx'],
        ],
        'talent_interview_schedules' => [
            '2025_12_27_120003_create_baseline_talent_interview_schedules_table.php',
            ['id', 'job_id', 'applicant_id', 'round_no', 'interview_date', 'interviewer_id', 'status', 'rating', 'feedback', 'time', 'location', 'duration', 'additional_notes',
                'sub_institute_id', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at'],
            ['tis_job_idx', 'tis_applicant_idx', 'tis_tenant_idx'],
        ],
        'talent_evaluation_form' => [
            '2025_12_27_120004_create_baseline_talent_evaluation_form_table.php',
            ['id', 'job_id', 'candidate_id', 'panel_id', 'evaluation_criteria', 'recommendation', 'key_strengths', 'areas_of_concern', 'additional_comments', 'created_at', 'updated_at', 'deleted_at'],
            ['tef_job_idx', 'tef_candidate_idx'],
        ],
    ];

    /**
     * Columns a LATER migration adds, which the baseline must therefore not hold: table => [later file => columns]. The first group adds without asking (a baseline holding the column would end
     * in "duplicate column"); the second group asks first, but adds an index with its column, which a baseline holding the column would skip.
     */
    private const ADDED_LATER = [
        'talent_job_postings' => [
            '2026_09_29_160000_add_requested_by_to_talent_job_postings.php' => ['requested_by'],
            '2026_09_04_110000_create_candidate_assessment_tables.php' => ['jobrole_id'],
            '2026_09_07_160000_add_work_mode_to_job_postings.php' => ['work_mode'],
            '2026_09_07_140000_add_start_date_to_job_postings.php' => ['start_date'],
            '2026_12_21_100000_add_hiring_manager_to_talent_job_postings.php' => ['hiring_manager_id'],
            '2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php' => ['designation_id', 'grade_id'],
        ],
        'talent_job_applications' => [
            '2026_09_03_130000_create_talent_candidates.php' => ['candidate_id'],
            '2026_09_07_180000_add_work_mode_to_job_applications.php' => ['work_mode'],
            '2026_12_22_120000_add_bulk_recruiting_tables.php' => ['recruiter_id'],
        ],
        'talent_interview_schedules' => [
            '2025_12_27_120318_add_panel_id_to_talent_interview_schedules_table.php' => ['panel_id'],
        ],
        'talent_evaluation_form' => [
            '2026_01_01_070946_add_sub_institute_id_to_talent_evaluation_form_table.php' => ['sub_institute_id'],
            '2026_01_13_073907_add_notes_and_status_to_talent_evaluation_form_table.php' => ['notes', 'status'],
        ],
    ];

    /** Columns a later migration needs to FIND (it drops, changes or reads them): table => [later file => columns]. */
    private const NEEDED_LATER = [
        'talent_evaluation_form' => [
            '2025_12_29_102324_change_evaluation_criteria_to_json_in_talent_evaluation_form_table.php' => ['evaluation_criteria'],
            '2026_01_01_071045_change_columns_to_text_in_talent_evaluation_form_table.php' => ['recommendation', 'key_strengths', 'areas_of_concern', 'additional_comments'],
        ],
        'talent_interview_schedules' => [
            '2025_12_31_064328_change_interviewer_id_to_json_in_talent_interview_schedules_table.php' => ['interviewer_id'],
        ],
        'talent_job_applications' => [
            '2026_09_03_150000_add_tenant_status_index_to_talent_job_applications.php' => ['sub_institute_id', 'status'],
        ],
    ];

    private function migrationFile(string $file): string
    {
        return base_path('database/migrations/' . $file);
    }

    private function migration(string $table): Migration
    {
        return require $this->migrationFile(self::BASELINES[$table][0]);
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return array_map(static fn ($c) => $c['name'], Schema::getColumns($table));
    }

    /** @return list<string> */
    private function indexNamesOf(string $table): array
    {
        return array_map(static fn ($i) => $i['name'], Schema::getIndexes($table));
    }

    /** The code of a migration file without its comments. */
    private function codeOf(string $file): string
    {
        $source = (string) file_get_contents($this->migrationFile($file));

        return (string) preg_replace('~/\*.*?\*/~s', '', $source);
    }

    /**
     * One row that every baseline accepts, by the columns it really has (the evaluation form has no organisation column: a later migration adds it).
     *
     * @return array<string, mixed>
     */
    private function aRow(string $table): array
    {
        return match ($table) {
            'talent_job_postings' => ['title' => 'Accountant'],
            'talent_evaluation_form' => ['job_id' => 1],
            default => ['sub_institute_id' => 6],
        };
    }

    /** @return array<string, array{0: string}> */
    public static function tables(): array
    {
        return array_map(static fn (string $table) => [$table], array_combine(array_keys(self::BASELINES), array_keys(self::BASELINES)));
    }

    // ── an empty database ───────────────────────────────────────────────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function test_on_an_empty_database_the_migration_creates_the_table_with_its_columns_and_named_indexes(string $table): void
    {
        [, $columns, $indexes] = self::BASELINES[$table];
        $this->assertFalse(Schema::hasTable($table));

        $this->migration($table)->up();

        $this->assertTrue(Schema::hasTable($table));
        $this->assertSame($columns, $this->columnsOf($table));
        foreach ($indexes as $index) {
            $this->assertContains($index, $this->indexNamesOf($table));
        }

        $byName = collect(Schema::getColumns($table))->keyBy('name');
        $this->assertTrue($byName['deleted_at']['nullable'], 'a soft delete');
        foreach (array_diff($columns, ['id']) as $column) {
            // nothing the code writes is refused: every column but the key is nullable, except the one title the posting form says is required
            if ($table === 'talent_job_postings' && $column === 'title') {
                $this->assertFalse($byName[$column]['nullable'], 'the title is the one required column of a requisition');
            } else {
                $this->assertTrue($byName[$column]['nullable'], $table . '.' . $column . ' is nullable');
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function test_running_it_again_changes_nothing_and_loses_no_row(string $table): void
    {
        $migration = $this->migration($table);
        $migration->up();
        DB::table($table)->insert($this->aRow($table));

        $migration->up();
        $migration->up();

        $this->assertSame(self::BASELINES[$table][1], $this->columnsOf($table));
        $this->assertSame(1, DB::table($table)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function test_down_does_nothing(string $table): void
    {
        $migration = $this->migration($table);
        $migration->up();
        DB::table($table)->insert($this->aRow($table));

        $migration->down();
        $migration->down();

        $this->assertTrue(Schema::hasTable($table), 'a rollback never drops a table that may hold requisitions, applications, interviews');
        $this->assertSame(1, DB::table($table)->count());
    }

    // ── a database that already has the table ───────────────────────────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('tables')]
    public function test_a_database_that_already_has_the_table_is_left_exactly_as_it_is(string $table): void
    {
        Schema::create($table, function ($t) {
            $t->id();
            $t->string('legacy_only')->nullable();
        });
        DB::table($table)->insert(['legacy_only' => 'keep me']);

        $this->migration($table)->up();

        $this->assertSame(['id', 'legacy_only'], $this->columnsOf($table), 'not one column added');
        $this->assertSame([], array_values(array_diff($this->indexNamesOf($table), ['primary'])), 'not one index added');
        $this->assertSame(['keep me'], DB::table($table)->pluck('legacy_only')->all());
    }

    public function test_all_five_on_an_empty_database_in_the_order_of_their_names_leave_the_two_tables_the_first_legacy_check_asks_for(): void
    {
        $files = array_column(self::BASELINES, 0);
        $sorted = $files;
        sort($sorted);
        $this->assertSame($files, $sorted, 'listed in the order the migrator runs them');

        foreach (array_keys(self::BASELINES) as $table) {
            $this->migration($table)->up();
        }

        // what `2025_12_27_120317_require_legacy_talent_interview_tables` insists on (it asks information_schema, which sqlite has not, so its list is read from its text)
        $required = (string) file_get_contents($this->migrationFile('2025_12_27_120317_require_legacy_talent_interview_tables.php'));
        foreach (['talent_interview_panel', 'talent_interview_schedules'] as $table) {
            $this->assertStringContainsString("'" . $table . "'", $required);
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    // ── the order on a fresh installation ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_baselines_sort_before_the_first_migration_that_needs_the_tables_and_nothing_else_touching_them_sorts_before_them(): void
    {
        $first = min(array_column(self::BASELINES, 0));
        $mine = array_column(self::BASELINES, 0);
        $tables = array_keys(self::BASELINES);

        $this->assertLessThan(0, strcmp(max($mine), '2025_12_27_120317_require_legacy_talent_interview_tables.php'), 'every baseline runs before the check that refuses to go on without the tables');
        $this->assertGreaterThan(0, strcmp($first, '2025_12_27_115728_add_domain_and_source_fields_to_lms_question_master_table.php'), 'and after the last migration that does not touch them');

        $earlier = [];
        foreach (glob(base_path('database/migrations/*.php')) ?: [] as $path) {
            $name = basename($path);
            if (in_array($name, $mine, true) || strcmp($name, $first) >= 0) {
                continue;
            }
            $source = (string) file_get_contents($path);
            foreach ($tables as $table) {
                if (str_contains($source, $table)) {
                    $earlier[] = $name . ' (' . $table . ')';
                }
            }
        }

        $this->assertSame([], $earlier, 'a migration that touches one of the five tables sorts before the baselines: its date must now be the baselines\' ceiling');
    }

    // ── a fresh installation: what the later migrations add, and what they need to find ─────────────────────────────────────────

    public function test_a_baseline_holds_no_column_a_later_migration_adds_and_every_claim_is_anchored_in_that_migration(): void
    {
        foreach (self::ADDED_LATER as $table => $later) {
            $this->migration($table)->up();
            $columns = $this->columnsOf($table);

            foreach ($later as $file => $added) {
                $this->assertFileExists($this->migrationFile($file));
                $source = $this->codeOf($file);
                foreach ($added as $column) {
                    $this->assertStringContainsString("'" . $column . "'", $source, $file . ' no longer mentions ' . $column . ': the claim of this test is out of date');
                    $this->assertNotContains($column, $columns, $table . ' must not hold ' . $column . ' (added by ' . $file . ')');
                }
            }
        }
    }

    public function test_a_baseline_holds_every_column_a_later_migration_needs_to_find_and_every_claim_is_anchored(): void
    {
        foreach (self::NEEDED_LATER as $table => $later) {
            $this->migration($table)->up();
            $columns = $this->columnsOf($table);

            foreach ($later as $file => $needed) {
                $this->assertFileExists($this->migrationFile($file));
                $source = $this->codeOf($file);
                foreach ($needed as $column) {
                    $this->assertStringContainsString($column, $source, $file . ' no longer mentions ' . $column . ': the claim of this test is out of date');
                    $this->assertContains($column, $columns, $table . ' must hold ' . $column . ' (read by ' . $file . ')');
                }
            }
        }
    }

    public function test_the_legacy_shapes_the_later_migrations_change(): void
    {
        foreach (array_keys(self::BASELINES) as $table) {
            $this->migration($table)->up();
        }

        // the requisition's status is the ENUM before `Requested` (2026_09_29_160000 widens it); the application's is the ENUM `2026_09_03_110000` widens to VARCHAR(30)
        $code = $this->codeOf(self::BASELINES['talent_job_postings'][0]);
        $this->assertStringContainsString("['Active', 'Draft', 'Closed', 'Inactive']", $code);
        $this->assertStringNotContainsString("'Requested'", $code);
        $applications = $this->codeOf(self::BASELINES['talent_job_applications'][0]);
        $this->assertStringContainsString("'Pending Review', 'Under Review', 'Shortlisted', 'Interview Scheduled', 'Rejected', 'Hired', 'Completed'", $applications);
        $this->assertStringContainsString("2026_09_03_110000_widen_talent_application_status_to_varchar", (string) file_get_contents($this->migrationFile(self::BASELINES['talent_job_applications'][0])));
        // the interviewer is the legacy text before `2025_12_31_064328` turns it into a list; the criteria are the legacy VARCHAR(50) `2025_12_29_102324` drops and adds again
        $this->assertStringContainsString("string('interviewer_id', 255)", $this->codeOf(self::BASELINES['talent_interview_schedules'][0]));
        $this->assertStringContainsString("string('evaluation_criteria', 50)", $this->codeOf(self::BASELINES['talent_evaluation_form'][0]));
        // `id` is BIGINT UNSIGNED (the foreign key `2025_12_27_120318` adds from the schedule's panel_id needs it)
        $this->assertStringContainsString('$table->id();', $this->codeOf(self::BASELINES['talent_interview_panel'][0]));
    }

    // ── MariaDB 10.1, and the names ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_files_ask_for_nothing_mariadb_10_1_cannot_take_and_name_every_index(): void
    {
        $files = array_merge(array_column(self::BASELINES, 0), [
            '2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php',
            '2027_01_29_130100_add_is_critical_to_s_user_jobrole.php',
        ]);

        $names = [];
        foreach ($files as $file) {
            $code = $this->codeOf($file);

            foreach (['->json(', '->jsonb(', '->generatedAs(', '->storedAs(', '->virtualAs(', '->foreign(', '->change(', 'Schema::hasColumn(', 'dropIfExists'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $code, $file . ' uses ' . $forbidden);
            }

            // every `->index(` carries a name, short enough for any host
            preg_match_all('~->index\(([^;]*?)\);~', $code, $matches);
            foreach ($matches[1] as $arguments) {
                $this->assertMatchesRegularExpression("~^'[a-z_]+', '([a-z_]{4,30})'$~", trim($arguments), $file . ': an index must be named: ' . $arguments);
                preg_match("~'([a-z_]{4,30})'$~", trim($arguments), $name);
                $names[$name[1]][] = $file;
            }
        }

        foreach ($names as $name => $in) {
            $this->assertCount(1, $in, 'the index name ' . $name . ' is used twice');

            // and no other migration of the repository already creates an index of that name
            foreach (glob(base_path('database/migrations/*.php')) ?: [] as $path) {
                if (in_array(basename($path), $files, true)) {
                    continue;
                }
                $this->assertStringNotContainsString("'" . $name . "'", (string) file_get_contents($path), 'the index name ' . $name . ' is taken by ' . basename($path));
            }
        }
        $this->assertCount(9, $names, 'the nine indexes of the five baselines');
    }

    public function test_the_two_alter_migrations_guard_with_column_exists_and_not_with_schema_has_column(): void
    {
        foreach (['2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php', '2027_01_29_130100_add_is_critical_to_s_user_jobrole.php'] as $file) {
            $this->assertStringContainsString('ColumnExists::has(', $this->codeOf($file));
        }
    }
}
