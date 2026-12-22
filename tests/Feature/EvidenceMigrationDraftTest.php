<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A step S1 (7 Dec 2026): the five DRAFT migrations of the common evidence path, run twice against the old shape of the tables on the in-memory database.
 *
 * What this proves: each migration adds exactly what its header says, a second run changes nothing, the certificate back-fill keys the ORIGINAL of each enrolment only (never a re-issue,
 * never a deleted row), and the unique keys really refuse a duplicate. What it does NOT prove: the MariaDB 10.1 side (information_schema existence checks and the DDL the schema builder
 * writes for MySQL) - the contract forbids running DDL on any real database, so the lead runs these on dev first.
 *
 * The files are found in the track's migration-draft folder, or in database/migrations once the lead has moved them.
 */
class EvidenceMigrationDraftTest extends TestCase
{
    use BuildsEvidenceWorld;

    /** @return object an anonymous migration with up() and down() */
    private function migration(string $name): object
    {
        foreach ([
            base_path('Docs/capability-intelligence/tracks/2026-12-05/EV-A-core/migration-draft/' . $name),
            database_path('migrations/' . $name),
        ] as $path) {
            if (is_file($path)) {
                return require $path;
            }
        }

        $this->fail('migration file not found: ' . $name);
    }

    private function columns(string $table): array
    {
        return Schema::getColumnListing($table);
    }

    private function indexNames(string $table): array
    {
        return array_map(fn ($row) => $row->name, DB::select('PRAGMA index_list(' . $table . ')'));
    }

    public function test_evidence_gets_its_columns_and_a_unique_fact_key_and_a_second_run_changes_nothing(): void
    {
        $this->buildEvidenceTable(false);
        DB::table('competency_evidence')->insert(['sub_institute_id' => 1, 'user_id' => 5, 'source_type' => 'task.rejected', 'source_id' => 9, 'competency_id' => null, 'direction' => 'negative']);

        $m = $this->migration('2027_01_10_091500_extend_competency_evidence.php');
        $m->up();
        $m->up();

        foreach (['course_id', 'task_id', 'verification', 'verified_by', 'verified_at', 'level_allowed', 'rule_key', 'applied_note'] as $column) {
            $this->assertContains($column, $this->columns('competency_evidence'), $column);
        }
        $this->assertContains('uq_ce_fact', $this->indexNames('competency_evidence'));
        $this->assertSame('system', DB::table('competency_evidence')->value('verification'), 'an old row reads as system');
        $this->assertSame(1, DB::table('competency_evidence')->count(), 'no data was changed');

        $fact = ['sub_institute_id' => 1, 'user_id' => 5, 'source_type' => 'lms_assessment', 'source_id' => 70, 'competency_id' => 3, 'direction' => 'positive'];
        DB::table('competency_evidence')->insert($fact);
        $this->expectException(QueryException::class);
        DB::table('competency_evidence')->insert($fact);
    }

    public function test_evidence_refuses_to_add_the_key_over_duplicate_facts(): void
    {
        $this->buildEvidenceTable(false);
        $fact = ['sub_institute_id' => 1, 'user_id' => 5, 'source_type' => 'lms_assessment', 'source_id' => 70, 'competency_id' => 3, 'direction' => 'positive'];
        DB::table('competency_evidence')->insert([$fact, $fact]);

        try {
            $this->migration('2027_01_10_091500_extend_competency_evidence.php')->up();
            $this->fail('the migration should refuse duplicate facts');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('duplicate facts', $e->getMessage());
        }

        $this->assertNotContains('uq_ce_fact', $this->indexNames('competency_evidence'));
        $this->assertSame(2, DB::table('competency_evidence')->count(), 'nothing was deleted to make room');
    }

    public function test_the_certificate_back_fill_keys_the_original_of_each_enrolment_only(): void
    {
        Schema::create('lms_certificates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('enrollment_id')->nullable();
            $t->string('certificate_number');
            $t->unsignedBigInteger('supersedes')->nullable();
            $t->unsignedBigInteger('superseded_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $row = fn (int $user, ?int $enrol, array $over = []) => array_merge(['user_id' => $user, 'course_id' => 1, 'enrollment_id' => $enrol, 'certificate_number' => 'CERT-' . uniqid(), 'supersedes' => null, 'deleted_at' => null, 'sub_institute_id' => 6], $over);
        DB::table('lms_certificates')->insert([
            $row(1, 10),                                                   // id 1: original of enrolment 10
            $row(1, 10, ['supersedes' => 1]),                              // id 2: its re-issue, same enrolment id
            $row(2, 11, ['deleted_at' => '2026-12-01 00:00:00']),          // id 3: deleted
            $row(3, 12),                                                   // id 4: original of enrolment 12
            $row(4, null),                                                 // id 5: no enrolment
            $row(5, 13),                                                   // id 6: first of two on enrolment 13 (legacy duplicate)
            $row(5, 13),                                                   // id 7: second
        ]);

        $m = $this->migration('2027_01_10_091600_add_origin_key_to_lms_certificates.php');
        $m->up();
        $first = DB::table('lms_certificates')->orderBy('id')->pluck('origin_key', 'id')->all();
        $m->up();
        $second = DB::table('lms_certificates')->orderBy('id')->pluck('origin_key', 'id')->all();

        $this->assertSame([1 => 'enrol:10', 2 => null, 3 => null, 4 => 'enrol:12', 5 => null, 6 => 'enrol:13', 7 => null], $first);
        $this->assertSame($first, $second, 'a second run changes nothing');
        $this->assertContains('uq_cert_origin', $this->indexNames('lms_certificates'));

        $this->expectException(QueryException::class);
        DB::table('lms_certificates')->insert($row(9, null, ['origin_key' => 'enrol:10']));
    }

    public function test_enrolments_get_the_awaiting_columns_and_the_new_tables_are_created_once(): void
    {
        Schema::create('lms_course_enroll', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->default('enrolled');
        });
        DB::table('lms_course_enroll')->insert(['user_id' => 1, 'course_id' => 2, 'status' => 'in-progress']);

        $m = $this->migration('2027_01_10_091700_add_awaiting_columns_to_lms_course_enroll.php');
        $m->up();
        $m->up();
        $this->assertContains('awaiting_assessment_since', $this->columns('lms_course_enroll'));
        $this->assertContains('assessment_ready_notified_at', $this->columns('lms_course_enroll'));
        $this->assertContains('idx_lce_awaiting', $this->indexNames('lms_course_enroll'));
        $this->assertNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));
        $this->assertSame('in-progress', DB::table('lms_course_enroll')->value('status'));

        foreach (['2027_01_10_091800_create_lms_course_alerts_table.php' => ['lms_course_alerts', 'uq_lca'], '2027_01_10_091900_create_task_competency_link_table.php' => ['task_competency_link', 'uq_tcl']] as $file => [$table, $unique]) {
            $this->migration($file)->up();
            DB::table($table)->count();
            $this->assertContains($unique, $this->indexNames($table));
            $this->migration($file)->up();
        }

        $link = ['sub_institute_id' => 6, 'task_id' => 1, 'competency_id' => 2];
        DB::table('task_competency_link')->insert($link);
        $this->expectException(QueryException::class);
        DB::table('task_competency_link')->insert($link);
    }
}
