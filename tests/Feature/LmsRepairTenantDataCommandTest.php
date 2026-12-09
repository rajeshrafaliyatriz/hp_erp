<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D4: the repair of one organisation's wrong LMS rows. Dry run by default, tenant-scoped, marks rather than removes, reversible, repeatable.
 */
class LmsRepairTenantDataCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->string('subject_category')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('content_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('lms_content_progress', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('content_id');
            $t->string('status')->nullable();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->nullable();
            $t->integer('progress')->default(0);
            $t->string('approval_status')->default('approved');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('lms_certificates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->softDeletes();
        });
        Schema::create('course_competency_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id');
        });
        Schema::create('lms_course_completion_history', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedInteger('course_version')->nullable();
            $t->dateTime('completed_at');
            $t->string('source', 20);
            $t->unsignedBigInteger('certificate_id')->nullable();
            $t->dateTime('created_at')->nullable();
        });

        foreach ([6, 7] as $tenant) {
            $c = $tenant * 10; // course id base: 60 / 70
            DB::table('sub_std_map')->insert([
                ['id' => $c + 1, 'display_name' => 'Safety', 'subject_category' => null, 'status' => 1, 'sub_institute_id' => $tenant],
                ['id' => $c + 2, 'display_name' => 'Website card', 'subject_category' => 'Product Learning', 'status' => 1, 'sub_institute_id' => $tenant],
                ['id' => $c + 3, 'display_name' => 'Empty by mistake', 'subject_category' => null, 'status' => 1, 'sub_institute_id' => $tenant],
            ]);
            DB::table('content_master')->insert([
                ['id' => $c + 11, 'subject_id' => $c + 1, 'deleted_at' => null], ['id' => $c + 12, 'subject_id' => $c + 1, 'deleted_at' => null], ['id' => $c + 13, 'subject_id' => $c + 1, 'deleted_at' => now()],
            ]);
            // user a: one live lesson done, one DELETED lesson "done" -> R1 flags the deleted-lesson row only
            DB::table('lms_content_progress')->insert([
                ['user_id' => $c + 21, 'course_id' => $c + 1, 'content_id' => $c + 11, 'status' => 'completed'],
                ['user_id' => $c + 21, 'course_id' => $c + 1, 'content_id' => $c + 13, 'status' => 'completed'],
            ]);
            // user b: duplicate enrolments (enrolled + in-progress) -> R5 drops the enrolled one
            DB::table('lms_course_enroll')->insert([
                ['sub_institute_id' => $tenant, 'user_id' => $c + 22, 'course_id' => $c + 1, 'status' => 'enrolled', 'start_date' => '2026-12-01'],
                ['sub_institute_id' => $tenant, 'user_id' => $c + 22, 'course_id' => $c + 1, 'status' => 'in-progress', 'start_date' => '2026-12-01'],
            ]);
            // user c: assignment says Completed, enrolment says enrolled -> R4 re-derives Not Started / 0
            DB::table('lms_course_enroll')->insert(['sub_institute_id' => $tenant, 'user_id' => $c + 23, 'course_id' => $c + 1, 'status' => 'enrolled', 'start_date' => '2026-12-01']);
            DB::table('lms_assignments')->insert(['user_id' => $c + 23, 'course_id' => $c + 1, 'status' => 'Completed', 'progress' => 100, 'sub_institute_id' => $tenant]);
            // user d: completed enrolment with a certificate and no history row -> R7 adds one (assessment); assignment still Not Started -> R4 -> Completed
            DB::table('lms_course_enroll')->insert(['sub_institute_id' => $tenant, 'user_id' => $c + 24, 'course_id' => $c + 1, 'status' => 'completed', 'start_date' => '2026-11-01', 'end_date' => '2026-11-20']);
            DB::table('lms_certificates')->insert(['user_id' => $c + 24, 'course_id' => $c + 1]);
            DB::table('lms_assignments')->insert(['user_id' => $c + 24, 'course_id' => $c + 1, 'status' => 'Not Started', 'progress' => 0, 'sub_institute_id' => $tenant]);
            // user e: completed with no lesson done and no certificate -> R3 REPORT only
            DB::table('lms_course_enroll')->insert(['sub_institute_id' => $tenant, 'user_id' => $c + 25, 'course_id' => $c + 1, 'status' => 'completed', 'start_date' => '2026-11-01']);
        }

        $this->dir = sys_get_temp_dir() . '/lms-repair-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function snapshot(): string
    {
        return json_encode([
            DB::table('lms_content_progress')->orderBy('id')->get(), DB::table('lms_course_enroll')->orderBy('id')->get(),
            DB::table('lms_assignments')->orderBy('id')->get(), DB::table('lms_course_completion_history')->orderBy('id')->get(), DB::table('sub_std_map')->orderBy('id')->get(),
        ]);
    }

    private function run6(array $extra = []): int
    {
        return $this->artisan('lms:repair-tenant-data', ['--tenant' => '6', '--image-dir' => $this->dir] + $extra)->run();
    }

    public function test_it_needs_one_named_tenant(): void
    {
        $this->artisan('lms:repair-tenant-data', ['--image-dir' => $this->dir])->assertExitCode(1);
        $this->assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $before = $this->snapshot();

        $this->assertSame(0, $this->run6());

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], glob($this->dir . '/*') ?: []);
    }

    public function test_apply_repairs_the_named_tenant_and_nothing_else(): void
    {
        $other = json_encode([DB::table('lms_content_progress')->where('course_id', 71)->get(), DB::table('lms_course_enroll')->where('sub_institute_id', 7)->get(), DB::table('lms_assignments')->where('sub_institute_id', 7)->get()]);

        $this->assertSame(0, $this->run6(['--apply' => true]));

        // R1: only the row on the deleted lesson is soft-deleted
        $this->assertNotNull(DB::table('lms_content_progress')->where('course_id', 61)->where('content_id', 73)->value('deleted_at'));
        $this->assertNull(DB::table('lms_content_progress')->where('course_id', 61)->where('content_id', 71)->value('deleted_at'));
        // R5: the enrolled duplicate goes, the in-progress one stays
        $this->assertSame(1, DB::table('lms_course_enroll')->where('user_id', 82)->whereNull('deleted_at')->count());
        $this->assertSame('in-progress', DB::table('lms_course_enroll')->where('user_id', 82)->whereNull('deleted_at')->value('status'));
        // R4: assignment re-derived from the enrolment, both directions
        $this->assertSame(['Not Started', 0], [DB::table('lms_assignments')->where('user_id', 83)->value('status'), (int) DB::table('lms_assignments')->where('user_id', 83)->value('progress')]);
        $this->assertSame(['Completed', 100], [DB::table('lms_assignments')->where('user_id', 84)->value('status'), (int) DB::table('lms_assignments')->where('user_id', 84)->value('progress')]);
        // R7: one history row for each completed enrolment that had none; the one with a certificate is source assessment
        $this->assertSame('assessment', DB::table('lms_course_completion_history')->where('user_id', 84)->value('source'));
        $this->assertSame('override', DB::table('lms_course_completion_history')->where('user_id', 85)->value('source'));
        // reported, never changed: completed with nothing done stays completed; the empty ordinary course and the card stay published
        $this->assertSame('completed', DB::table('lms_course_enroll')->where('user_id', 85)->value('status'));
        $this->assertSame([1, 1, 1], DB::table('sub_std_map')->whereIn('id', [61, 62, 63])->orderBy('id')->pluck('status')->map(fn ($s) => (int) $s)->all());
        // the other organisation is byte-identical
        $this->assertSame($other, json_encode([DB::table('lms_content_progress')->where('course_id', 71)->get(), DB::table('lms_course_enroll')->where('sub_institute_id', 7)->get(), DB::table('lms_assignments')->where('sub_institute_id', 7)->get()]));
        $this->assertCount(1, glob($this->dir . '/before-image-*.json'));
        $this->assertCount(1, glob($this->dir . '/summary-*.json'));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->run6(['--apply' => true]);
        $after = $this->snapshot();

        $this->run6(['--apply' => true]);

        $this->assertSame($after, $this->snapshot());
    }

    public function test_the_rollback_restores_every_value_and_removes_the_history_rows(): void
    {
        $before = $this->snapshot();
        $this->run6(['--apply' => true]);
        $this->assertNotSame($before, $this->snapshot());
        $image = glob($this->dir . '/before-image-*.json')[0];

        $this->assertSame(0, $this->artisan('lms:repair-tenant-data', ['--rollback' => $image, '--apply' => true])->run());

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_report_lists_the_empty_ordinary_course_but_not_the_website_card(): void
    {
        $this->artisan('lms:repair-tenant-data', ['--tenant' => '6', '--image-dir' => $this->dir])
            ->expectsOutputToContain('Empty by mistake')
            ->doesntExpectOutputToContain('Website card')
            ->assertExitCode(0);
    }
}
