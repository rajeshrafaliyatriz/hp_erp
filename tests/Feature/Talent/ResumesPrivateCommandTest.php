<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Events\ResumeFiler;
use App\Services\Talent\ResumeStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsResumeWorld;
use Tests\Support\CreatesEventStore;
use Tests\Support\RecordingResumeDisk;
use Tests\TestCase;

/**
 * `php artisan talent:resumes-private --tenant=<id> [--apply] [--limit=200]` (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026), on the in-memory database and a faked store that remembers visibility.
 *
 * EXPECTED, written before the assertions:
 *   refuses     no `--tenant`, `all`, a word, 0, `--apply` with `--dry-run`, a limit outside 1 to 5000: exit 2, ONE line, and the store was not asked for anything
 *   dry run     the default: nothing is written to the store (no `setVisibility`, no `delete`), no audit line, and the counts say what WOULD happen
 *   apply       every file of the organisation that is not private becomes private; counts private_now / already_private / missing (the application numbers listed) / skipped (not one of ours)
 *               / duplicate (two applications, one file); another organisation's files are untouched; NOTHING is moved, deleted or repointed (the stored address stays)
 *   idempotent  a second run changes nothing and asks nothing that writes
 *   limit       a run changes at most `--limit` files, says where it stopped, and the next run carries on from there
 *   output      counts and application numbers only: no name, no address, no file name
 *   after       HR's signed link and the interviewer's still work on a private object, and the copy made when a candidate is hired (ResumeFiler) still reads it
 */
class ResumesPrivateCommandTest extends TestCase
{
    use BuildsResumeWorld;
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();

        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} the exit code and everything the command printed */
    private function run_(array $options = ['--tenant' => '6']): array
    {
        $code = Artisan::call('talent:resumes-private', $options);

        return [$code, Artisan::output()];
    }

    private function stored(int $application): string
    {
        return (string) DB::table('talent_job_applications')->where('id', $application)->value('resume_path');
    }

    /** Four public files of organisation 6, one already private, one that is not in the store, one that is not ours, one shared, one of organisation 7. @return array<string, int> */
    private function world(): array
    {
        $a = $this->rwApplication([], 'Assessment', 'resume_6_Meera__Shah_a0000001.pdf');
        $b = $this->rwApplication([], 'Assessment', 'resume_6_Aarav__Shah_a0000002.pdf');
        $c = $this->rwApplication([], 'Assessment', 'resume_6_Zoe__Khan_a0000003.docx');
        $private = $this->rwApplication([], 'Assessment', 'resume_6_Isha__Rao_a0000004.pdf');
        $this->store->setVisibility('public/hp_resume/resume_6_Isha__Rao_a0000004.pdf', 'private');
        $missing = $this->rwApplication(['resume_path' => RecordingResumeDisk::addressOf('public/hp_resume/resume_6_Not__There_a0000005.pdf')], 'Assessment', null);
        $foreign = $this->rwApplication(['resume_path' => 'https://elsewhere.example.test/files/cv.pdf'], 'Assessment', null);
        $shared = $this->rwApplication(['resume_path' => $this->stored($a)], 'Assessment', null);
        $other = $this->rwApplication([], 'Assessment', 'resume_7_Other__Org_a0000006.pdf', self::HS_T2);
        $none = $this->rwApplication(['resume_path' => null], 'Assessment', null);
        $this->store->calls = [];   // what the world itself asked of the store is not what the command asks

        return compact('a', 'b', 'c', 'private', 'missing', 'foreign', 'shared', 'other', 'none');
    }

    // ---- refusals ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_it_refuses_a_missing_or_wrong_option_in_one_line_and_asks_the_store_for_nothing(): void
    {
        $this->world();

        foreach ([[], ['--tenant' => ''], ['--tenant' => 'all'], ['--tenant' => 'ALL'], ['--tenant' => 'six'], ['--tenant' => '0'], ['--tenant' => '-6'], ['--tenant' => '6', '--limit' => '0'],
            ['--tenant' => '6', '--limit' => '5001'], ['--tenant' => '6', '--limit' => 'many'], ['--tenant' => '6', '--apply' => true, '--dry-run' => true]] as $options) {
            [$code, $output] = $this->run_($options);

            $this->assertSame(Command::INVALID, $code, json_encode($options));
            $this->assertSame(1, count(array_filter(explode("\n", trim($output)))), json_encode($options) . ': one line, ' . $output);
        }

        $this->assertSame([], $this->store->calls, 'the store was asked nothing');
    }

    public function test_a_host_without_the_applications_says_so_in_one_sentence_and_changes_nothing(): void
    {
        Schema::drop('talent_job_applications');

        [$code, $output] = $this->run_();

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('nothing to do', $output);
        $this->assertSame([], $this->store->calls);
    }

    // ---- a dry run ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_is_the_default_and_writes_nothing_but_says_what_it_would(): void
    {
        $this->world();
        $before = $this->store->visibilities;

        [$code, $output] = $this->run_();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString('(private_now): 3', $output);
        $this->assertStringContainsString('(already_private): 1', $output);
        $this->assertStringContainsString('(missing): 1', $output);
        $this->assertStringContainsString('(skipped): 1', $output);
        $this->assertStringContainsString('(duplicate): 1', $output);
        $this->assertStringContainsString('would be made private', $output);

        $this->assertSame([], $this->store->writes(), 'a dry run asks the store for nothing that writes');
        $this->assertSame($before, $this->store->visibilities);
        $this->assertSame(0, DB::table('g2g_event')->count(), 'and writes no audit line');

        // saying --dry-run out loud is the same
        $this->store->calls = [];
        [, $again] = $this->run_(['--tenant' => '6', '--dry-run' => true]);
        $this->assertStringContainsString('DRY RUN', $again);
        $this->assertSame([], $this->store->writes());
    }

    // ---- --apply ----------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_apply_makes_every_public_file_of_the_organisation_private_and_moves_deletes_and_repoints_nothing(): void
    {
        $w = $this->world();
        $addresses = DB::table('talent_job_applications')->orderBy('id')->pluck('resume_path', 'id')->all();
        $objects = collect($this->store->allFiles('public/hp_resume'))->sort()->values()->all();

        [$code, $output] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code, $output);
        $this->assertStringContainsString('WRITING to', $output);
        $this->assertStringContainsString('(private_now): 3', $output);
        $this->assertStringContainsString('(already_private): 1', $output);
        $this->assertStringContainsString('(missing): 1; application numbers: ' . $w['missing'], $output);
        $this->assertStringContainsString('(skipped): 1', $output);
        $this->assertStringContainsString('(duplicate): 1', $output);
        $this->assertStringContainsString('(failed): 0', $output);

        foreach (['resume_6_Meera__Shah_a0000001.pdf', 'resume_6_Aarav__Shah_a0000002.pdf', 'resume_6_Zoe__Khan_a0000003.docx', 'resume_6_Isha__Rao_a0000004.pdf'] as $name) {
            $this->assertSame('private', $this->store->visibilities['public/hp_resume/' . $name], $name);
        }
        $this->assertSame('public', $this->store->getVisibility('public/hp_resume/resume_7_Other__Org_a0000006.pdf'), 'another organisation\'s file is not touched');

        // nothing moved, deleted or repointed
        $this->assertSame($addresses, DB::table('talent_job_applications')->orderBy('id')->pluck('resume_path', 'id')->all(), 'the stored address stays: HR\'s screens use the signed link');
        $this->assertSame($objects, collect($this->store->allFiles('public/hp_resume'))->sort()->values()->all(), 'every object is where it was');
        $this->assertSame([], array_filter($this->store->calls, fn (array $call): bool => $call[0] === 'delete'));
        foreach ($this->store->writes() as $write) {
            $this->assertSame('setVisibility', $write[0]);
            $this->assertSame('private', $write[2], 'the only write is "private"');
        }
    }

    public function test_apply_writes_one_typed_line_with_counts_only(): void
    {
        $this->world();

        $this->run_(['--tenant' => '6', '--apply' => true]);

        $lines = DB::table('g2g_event')->where('type', 'recruitment.resumes_made_private')->get();
        $this->assertCount(1, $lines, 'one line for the run');
        $this->assertSame(6, (int) $lines[0]->sub_institute_id);

        $payload = json_decode((string) $lines[0]->payload, true);
        $this->assertSame(3, $payload['with']['private_now']);
        $this->assertSame(1, $payload['with']['already_private']);

        $everything = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        foreach (['Meera', 'Shah', 'resume_6', 'store.example.test', 'hp_resume'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, $secret);
        }

        // a run that changes nothing writes no line
        DB::table('g2g_event')->delete();
        $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_second_run_changes_nothing_and_asks_nothing_that_writes(): void
    {
        $this->world();
        $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->store->calls = [];

        [$code, $output] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('(private_now): 0', $output);
        $this->assertStringContainsString('(already_private): 4', $output);
        $this->assertSame([], $this->store->writes(), 'a file that is private already costs a look and nothing more');
    }

    public function test_the_limit_caps_what_one_run_changes_and_the_next_run_carries_on_from_there(): void
    {
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->rwApplication([], 'Assessment', 'resume_6_Person' . $n . '__Name_b000000' . $n . '.pdf');
        }

        [, $first] = $this->run_(['--tenant' => '6', '--apply' => true, '--limit' => '2']);

        $this->assertStringContainsString('(private_now): 2', $first);
        $this->assertStringContainsString('stopped at application ' . $ids[2] . ' because the limit of 2 files was reached', $first);
        $this->assertSame(2, count(array_filter($this->store->visibilities, fn (string $v): bool => $v === 'private')));

        [, $second] = $this->run_(['--tenant' => '6', '--apply' => true, '--limit' => '2']);
        $this->assertStringContainsString('(private_now): 2', $second);
        $this->assertStringContainsString('(already_private): 2', $second);

        [, $third] = $this->run_(['--tenant' => '6', '--apply' => true, '--limit' => '2']);
        $this->assertStringContainsString('(private_now): 1', $third);
        $this->assertStringNotContainsString('stopped at', $third);
        $this->assertSame(5, count(array_filter($this->store->visibilities, fn (string $v): bool => $v === 'private')));

        // the dry run applies the same limit to what it WOULD change
        $fresh = $this->rwApplication([], 'Assessment', 'resume_6_Late__Comer_b0000009.pdf');
        $this->assertNotSame(0, $fresh);
        [, $dry] = $this->run_(['--tenant' => '6', '--limit' => '1']);
        $this->assertStringContainsString('(private_now): 1', $dry);
    }

    public function test_a_store_that_refuses_one_file_is_counted_and_listed_and_the_rest_are_done(): void
    {
        $a = $this->rwApplication([], 'Assessment', 'resume_6_Meera__Shah_c0000001.pdf');
        $b = $this->rwApplication([], 'Assessment', 'resume_6_Aarav__Shah_c0000002.pdf');
        $this->store->refuse = ['setVisibility' => ['public/hp_resume/resume_6_Meera__Shah_c0000001.pdf']];

        [$code, $output] = $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame(Command::FAILURE, $code, 'a failure is an exit code a script can see');
        $this->assertStringContainsString('(failed): 1; application numbers: ' . $a, $output);
        $this->assertStringContainsString('(private_now): 1', $output);
        $this->assertSame('private', $this->store->visibilities['public/hp_resume/resume_6_Aarav__Shah_c0000002.pdf']);
        $this->assertNotSame($b, $a);
        $this->assertSame(
            'public',
            $this->store->getVisibility('public/hp_resume/resume_6_Meera__Shah_c0000001.pdf'),
            'the refused one stays public and the next run tries it again'
        );
    }

    public function test_the_output_is_counts_and_application_numbers_only(): void
    {
        $this->world();

        foreach ([['--tenant' => '6'], ['--tenant' => '6', '--apply' => true]] as $options) {
            [, $output] = $this->run_($options);

            foreach (['Meera', 'Shah', 'Aarav', 'Zoe', 'Khan', 'Isha', 'resume_6', 'hp_resume', 'store.example.test', 'https', '.pdf', '.docx', '@'] as $secret) {
                $this->assertStringNotContainsString($secret, $output, $secret);
            }
        }
    }

    // ---- afterwards -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_hrs_signed_link_and_the_interviewers_still_open_a_private_file_and_the_stored_address_is_unchanged(): void
    {
        $w = $this->world();
        $stored = $this->stored($w['a']);

        $this->run_(['--tenant' => '6', '--apply' => true]);

        $this->assertSame($stored, $this->stored($w['a']));
        $link = (new ResumeStore())->signedUrl($stored);
        $this->assertNotNull($link, 'the signed address is made from the key: visibility does not stop the server signing');
        $this->assertStringContainsString('resume_6_Meera__Shah_a0000001.pdf', $link['url']);
    }

    public function test_a_private_resume_is_still_copied_into_the_document_library_when_the_candidate_is_hired(): void
    {
        Schema::create('g2g_event_delivery', function ($t) {
            $t->id();
            $t->unsignedBigInteger('event_id');
            $t->string('consumer');
            $t->string('status', 20)->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
        });
        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title')->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('checksum_sha256', 64)->nullable();
            $t->string('storage_path', 500)->nullable();
            $t->unsignedInteger('current_version')->default(1);
            $t->string('category')->nullable();
            $t->string('document_type')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->string('visibility')->nullable();
            $t->string('processing_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        // the ledger row the real table already has by the time a reactor runs (an INSERT cannot say `attempts + 1` on sqlite, an UPDATE can)
        DB::table('g2g_event_delivery')->insert(['event_id' => 501, 'consumer' => ResumeFiler::CONSUMER, 'status' => 'pending', 'attempts' => 0]);
        $application = $this->rwApplication([], 'Hired', 'resume_6_Meera__Shah_d0000001.pdf');
        $offer = (int) DB::table('talent_offers')->insertGetId(['sub_institute_id' => self::HS_T, 'job_id' => 1, 'application_id' => $application, 'position' => 'Accountant', 'status' => 'sent']);
        $key = 'public/hp_resume/resume_6_Meera__Shah_d0000001.pdf';
        $this->store->put($key, 'THE-RESUME-BYTES');
        $this->run_(['--tenant' => '6', '--apply' => true]);
        $this->assertSame('private', $this->store->getVisibility($key), 'the premise: the file is private');
        $this->store->calls = [];

        (new ResumeFiler())->dispatch((object) ['id' => 501, 'type' => 'employee.hired', 'sub_institute_id' => self::HS_T, 'entity_id' => 77, 'payload' => json_encode(['offer_id' => $offer])]);

        $this->assertSame('done', DB::table('g2g_event_delivery')->where('event_id', 501)->value('status'), (string) DB::table('g2g_event_delivery')->where('event_id', 501)->value('last_error'));
        $row = DB::table('document_library')->where('owner_id', 77)->first();
        $this->assertNotNull($row, 'the hire has the resume among their documents');
        $this->assertSame('resume', $row->document_type);
        $this->assertSame('private', $row->visibility);
        $this->assertSame('THE-RESUME-BYTES', $this->store->get($row->storage_path), 'the copy has the bytes of the private original');
        $this->assertSame('private', $this->store->getVisibility($key), 'and the original is as private as it was');
    }
}
