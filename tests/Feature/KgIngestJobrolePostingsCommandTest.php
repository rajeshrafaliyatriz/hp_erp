<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * kg:ingest-jobrole-postings against s_user_jobrole / s_jobrole / s_jobrole_skills /
 * s_jobrole_task.
 *
 * These are old, heavily-FK'd legacy tables (to school_setup, tbluser, hrms_departments —
 * see their real migrations under database/migrations/2025_06_1*). Unlike
 * g2g_ingestion_sources (a new table with no legacy baggage, which
 * KgIngestConnectorSourcesCommandTest builds by requiring its real migrations directly),
 * pulling in that whole FK chain just to test this command's mapping logic would mean
 * standing up school_setup/tbluser/hrms_departments too. Schema::create with exactly the
 * live-confirmed columns this command actually reads (verified via `SHOW COLUMNS FROM
 * s_user_jobrole` etc. against the real dev host) and no FK constraints is deliberately
 * lighter weight and is what is unit-tested here: the mapping, not the legacy schema.
 */
class KgIngestJobrolePostingsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('s_user_jobrole', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('jobrole', 191)->nullable();
            $table->text('description')->nullable();
            $table->string('job_level', 191)->nullable();
            $table->mediumText('location')->nullable();
            $table->mediumText('salary_range')->nullable();
            $table->mediumText('company_information')->nullable();
            $table->mediumText('responsibilities')->nullable();
            $table->mediumText('benefits')->nullable();
            $table->mediumText('keyword_tags')->nullable();
            $table->unsignedBigInteger('catalogue_jobrole_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('s_jobrole', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('sector', 191)->nullable();
            $table->string('track', 191)->nullable();
            $table->string('jobrole', 191)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('s_jobrole_skills', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('sector', 50)->nullable();
            $table->string('track', 50)->nullable();
            $table->string('jobrole', 191)->nullable();
            $table->string('skill', 191)->nullable();
            $table->timestamps();
        });

        Schema::create('s_jobrole_task', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('sector', 50)->nullable();
            $table->string('track', 50)->nullable();
            $table->string('jobrole', 191)->nullable();
            $table->string('task', 191)->nullable();
            $table->timestamps();
        });
    }

    public function test_dry_run_maps_a_row_with_a_resolved_catalogue_link_including_skills_and_tasks(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $catalogueId = DB::table('s_jobrole')->insertGetId([
            'sector' => 'Accountancy',
            'track' => 'Assurance',
            'jobrole' => 'Audit Associate',
            'description' => 'Performs audit work under supervision.',
        ]);
        DB::table('s_jobrole_skills')->insert([
            ['sector' => 'Accountancy', 'track' => 'Assurance', 'jobrole' => 'Audit Associate', 'skill' => 'Accounting Standards'],
            ['sector' => 'Accountancy', 'track' => 'Assurance', 'jobrole' => 'Audit Associate', 'skill' => 'Taxation Laws'],
        ]);
        DB::table('s_jobrole_task')->insert([
            ['sector' => 'Accountancy', 'track' => 'Assurance', 'jobrole' => 'Audit Associate', 'task' => 'Execute engagement tasks'],
        ]);

        $rowId = DB::table('s_user_jobrole')->insertGetId([
            'jobrole' => 'Audit Associate',
            'job_level' => 'Junior',
            'location' => 'Remote',
            'salary_range' => '10-12 LPA',
            'company_information' => 'A mid-size audit firm.',
            'keyword_tags' => 'finance,audit',
            'catalogue_jobrole_id' => $catalogueId,
            'sub_institute_id' => 1,
        ]);

        $exitCode = Artisan::call('kg:ingest-jobrole-postings', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        Http::assertNothingSent();

        $this->assertStringContainsString('"document_id": "' . $rowId . '"', $output);
        $this->assertStringContainsString('"title": "Audit Associate"', $output);
        $this->assertStringContainsString('"document_type": "Role"', $output);
        $this->assertStringContainsString('A mid-size audit firm.', $output);
        $this->assertStringContainsString('Catalogue role description: Performs audit work under supervision.', $output);
        $this->assertStringContainsString('Key skills: Accounting Standards, Taxation Laws', $output);
        $this->assertStringContainsString('Key tasks: Execute engagement tasks', $output);
        $this->assertStringContainsString('Accounting Standards', $output);
        $this->assertStringContainsString('"summary": "Level: Junior | Location: Remote | Salary: 10-12 LPA"', $output);
        $this->assertStringContainsString('"dedup_key": "s_user_jobrole:' . $rowId . '"', $output);
        $this->assertStringContainsString('processed=1 succeeded=0 failed=0', $output);
    }

    public function test_dry_run_maps_a_row_with_no_catalogue_link_without_fabricating_one(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $rowId = DB::table('s_user_jobrole')->insertGetId([
            'jobrole' => 'Tenant-Authored Role',
            'responsibilities' => 'Owns the tenant-specific process.',
            'catalogue_jobrole_id' => null,
            'sub_institute_id' => 2,
        ]);

        $exitCode = Artisan::call('kg:ingest-jobrole-postings', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"document_id": "' . $rowId . '"', $output);
        $this->assertStringContainsString('"title": "Tenant-Authored Role"', $output);
        $this->assertStringContainsString('"content": "Owns the tenant-specific process."', $output);
        $this->assertStringNotContainsString('Catalogue role description', $output);
        $this->assertStringContainsString('"summary": null', $output);
        $this->assertStringContainsString('"tags": []', $output);
    }

    public function test_tenant_filter_only_processes_rows_for_that_sub_institute(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        DB::table('s_user_jobrole')->insert([
            ['jobrole' => 'Role A', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['jobrole' => 'Role B', 'sub_institute_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('kg:ingest-jobrole-postings --dry-run --tenant=2')
            ->expectsOutputToContain('processed=1 succeeded=0 failed=0')
            ->assertSuccessful();
    }

    public function test_without_configuration_a_real_run_refuses_rather_than_silently_doing_nothing(): void
    {
        config(['cross_product.jwt_secret' => '', 'cross_product.eb_base_url' => '']);
        DB::table('s_user_jobrole')->insert([
            'jobrole' => 'Role A', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('kg:ingest-jobrole-postings')->assertFailed();
    }

    public function test_a_real_run_posts_each_row_to_eb_and_a_per_row_failure_does_not_abort_the_batch(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::preventStrayRequests();

        DB::table('s_user_jobrole')->insert([
            ['jobrole' => 'Role A', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['jobrole' => 'Role B', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['status' => 'processed'], 200)
                : Http::response(['error' => 'empty_payload'], 422);
        });

        $this->artisan('kg:ingest-jobrole-postings')
            ->expectsOutputToContain('processed=2 succeeded=1 failed=1')
            ->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://eb.example.test/api/v1/graph/1/ingest/document');
    }
}
