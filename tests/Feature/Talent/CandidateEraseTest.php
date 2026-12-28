<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\CandidateEraser;
use App\Services\Talent\CandidatePack;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsResumeWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * `php artisan talent:candidate-erase {application} --tenant=<id> [--apply] [--reason=]` and `App\Services\Talent\CandidateEraser` (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026), on a
 * BUILT world, with assertions on the rows and on the faked store.
 *
 * EXPECTED, written before the assertions:
 *   dry run    the default: every table and the store are byte for byte as they were, no audit line; the counts say what would be erased
 *   (a)        the application's name (first name becomes "Erased"), e-mail, mobile, location, salary, education, experience, skills, certifications, resume address and the shortlist reason are
 *              empty, `erased_at` is set; the posting, the dates, the stage and the decision stay, so the funnel counts are the same
 *   (b)        the resume object is deleted from the store, and only that one; kept when another row points at it; an address that is not one of ours is never deleted from
 *   (c)        the candidate's typed answers and per-competency rows are deleted, for this candidate's sittings and subject `candidate` only (an employee with the same number, another candidate,
 *              another organisation are untouched); the sitting keeps its percent and its attempt
 *   (d)        the free text of the candidate's scorecards is empty, the note inside each criterion too; the levels, the names and the recommendation stay; other scorecards are untouched
 *   (e)        the person's record is neutralised and soft-deleted when this was their last application that is not erased; kept (and the other applications named) while another remains
 *   (f)        ONE typed line `recruitment.candidate_erased` with the application's number, the reason and counts; no name, no address, no file name; the ledger's older lines are untouched
 *   refuses    Hired, Completed, Offered (any capitals), an application with an offer on record, another organisation's, a missing one, one erased already: one sentence, nothing changed
 *   order      a store that refuses to delete the file leaves the database as it was; the next run finishes
 *   output     counts and numbers only; the reason is not echoed
 */
class CandidateEraseTest extends TestCase
{
    use BuildsResumeWorld;
    use CreatesEventStore;

    private const KEY = 'public/hp_resume/resume_6_Meera__Shah_e0000001.pdf';

    private const NAMES = ['Meera', 'Shah', 'meera.shah', '9898989898', 'Pune', 'B.Com', 'Tally', 'CA Inter', '4 years', 'resume_6', 'hp_resume', 'store.example.test', 'strong in'];

    /** the tables an erasure may touch, for byte-for-byte comparisons */
    private const TABLES = ['talent_job_applications', 'talent_candidates', 'talent_candidate_assessments', 'talent_candidate_competency_scores', 'competency_assessment_attempt',
        'competency_assessment_response', 'talent_evaluation_form', 'talent_offers', 'g2g_event'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();
        $this->rwMigrateErasure();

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

    /**
     * Candidate A (erasable), with a person, a sitting with answers and scores, two scorecards, an older audit line carrying the name; candidate B of the same organisation and candidate F of
     * another, with the SAME engine numbers, each with their own of everything, and an employee's answer row with A's number.
     *
     * @return array<string, int>
     */
    private function world(): array
    {
        $person = $this->rwPerson(['resume_path' => $this->rwObject('resume_6_Meera__Shah_e0000001.pdf')]);
        $a = $this->rwApplication(['candidate_id' => $person], 'Rejected', 'resume_6_Meera__Shah_e0000001.pdf');
        $sittingA = $this->rwSitting($a, 57);
        $this->rwScorecard($a);
        $this->rwScorecard($a, ['recommendation' => 'no']);

        DB::table('competency_assessment_response')->insert([
            'sub_institute_id' => self::HS_T, 'test_id' => $sittingA['test'], 'question_id' => 1, 'user_id' => 57, 'subject_type' => 'employee', 'answer_text' => 'EMPLOYEE-ANSWER',
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        Audit::event('recruitment.application_created')->tenant(self::HS_T)->actor(1)->subject('job_application', $a, 'Meera Shah')->write();

        $otherPerson = $this->rwPerson(['first_name' => 'Aarav', 'last_name' => 'Rao', 'email' => 'aarav@candidates.invalid']);
        $b = $this->rwApplication(['first_name' => 'Aarav', 'last_name' => 'Rao', 'email' => 'aarav@candidates.invalid', 'candidate_id' => $otherPerson], 'Rejected', 'resume_6_Aarav__Rao_e0000002.pdf');
        $this->rwSitting($b, 58);
        $this->rwScorecard($b);

        $f = $this->rwApplication(['first_name' => 'Fiona', 'last_name' => 'Foreign'], 'Rejected', 'resume_7_Fiona__Foreign_e0000003.pdf', self::HS_T2);
        $this->rwSitting($f, 57, self::HS_T2);
        $this->rwScorecard($f, [], self::HS_T2);

        $this->store->calls = [];

        return ['person' => $person, 'a' => $a, 'b' => $b, 'f' => $f, 'otherPerson' => $otherPerson] + ['test' => $sittingA['test'], 'sitting' => $sittingA['sitting']];
    }

    /** @return array{0: int, 1: string} */
    private function erase(int $application, array $options = []): array
    {
        $code = Artisan::call('talent:candidate-erase', ['application' => (string) $application, '--tenant' => '6'] + $options);

        return [$code, Artisan::output()];
    }

    private function snapshot(array $tables = self::TABLES): string
    {
        $out = [];

        foreach ($tables as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return (string) json_encode($out);
    }

    private function row(string $table, int $id): array
    {
        return (array) DB::table($table)->where('id', $id)->first();
    }

    // ---- the command's own options ----------------------------------------------------------------------------------------------------------------------------------

    public function test_it_refuses_a_missing_or_wrong_option_in_one_line_and_changes_nothing(): void
    {
        $w = $this->world();
        $before = $this->snapshot();

        foreach ([
            [['application' => 'abc', '--tenant' => '6']], [['application' => '0', '--tenant' => '6']], [['application' => (string) $w['a']]], [['application' => (string) $w['a'], '--tenant' => 'all']],
            [['application' => (string) $w['a'], '--tenant' => '0']], [['application' => (string) $w['a'], '--tenant' => '6', '--apply' => true, '--dry-run' => true]],
        ] as [$arguments]) {
            $code = Artisan::call('talent:candidate-erase', $arguments);

            $this->assertSame(Command::INVALID, $code, json_encode($arguments));
            $this->assertCount(1, array_filter(explode("\n", trim(Artisan::output()))), json_encode($arguments));
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->store->calls, 'the store was asked nothing');
    }

    // ---- a dry run ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_is_the_default_changes_nothing_anywhere_and_says_what_it_would_erase(): void
    {
        $w = $this->world();
        $before = $this->snapshot();

        [$code, $output] = $this->erase($w['a']);

        $this->assertSame(Command::SUCCESS, $code, $output);
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString('would be deleted: 1', $output);
        $this->assertStringContainsString('typed test answers that would be deleted: 2', $output);
        $this->assertStringContainsString('per-competency rows of the tests that would be deleted: 1', $output);
        $this->assertStringContainsString('interview scorecards whose free text would be emptied: 2', $output);
        $this->assertStringContainsString('the person\'s own record would be erased: 1', $output);
        $this->assertStringContainsString('Dry run: nothing was changed', $output);

        $this->assertSame($before, $this->snapshot(), 'every table is byte for byte as it was');
        $this->assertSame([], $this->store->writes(), 'nothing was deleted from the store');
        $this->assertTrue($this->store->exists(self::KEY));

        [, $again] = $this->erase($w['a'], ['--dry-run' => true]);
        $this->assertStringContainsString('DRY RUN', $again);
        $this->assertSame($before, $this->snapshot());
    }

    // ---- --apply: what goes and what stays --------------------------------------------------------------------------------------------------------------------------

    public function test_apply_empties_the_applications_personal_fields_and_keeps_the_posting_the_dates_the_stage_and_the_decision(): void
    {
        $w = $this->world();
        $before = $this->row('talent_job_applications', $w['a']);
        $funnel = DB::table('talent_job_applications')->select('status', DB::raw('count(*) as n'))->groupBy('status')->orderBy('status')->get()->all();

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);
        $this->assertSame(Command::SUCCESS, $code, $output);

        $after = $this->row('talent_job_applications', $w['a']);

        $this->assertSame('Erased', $after['first_name']);
        foreach (['middle_name', 'last_name', 'email', 'mobile', 'current_location', 'expected_salary', 'education', 'experience', 'skills', 'certifications', 'resume_path', 'shortlist_reason'] as $column) {
            $this->assertNull($after[$column], $column);
        }
        $this->assertNotNull($after['erased_at']);

        // what stays
        foreach (['id', 'job_id', 'candidate_id', 'status', 'applied_date', 'sub_institute_id', 'employment_type', 'shortlist_verdict', 'shortlist_source', 'created_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column . ' stays');
        }
        $this->assertSame('Rejected', $after['status']);
        $this->assertSame('hold', $after['shortlist_verdict']);

        $dump = $this->rwDump('talent_job_applications', $w['a']);
        foreach (self::NAMES as $name) {
            $this->assertStringNotContainsString($name, $dump, $name);
        }

        $this->assertEquals($funnel, DB::table('talent_job_applications')->select('status', DB::raw('count(*) as n'))->groupBy('status')->orderBy('status')->get()->all(), 'the funnel counts are the same');
    }

    /**
     * FOUND BY THE LEAD'S REVIEW on a real MariaDB (28 Dec 2026): dev's `talent_job_applications` has `last_name` and `email` NOT NULL (`SHOW COLUMNS`), the baseline migration this test world is built
     * from has them nullable, and the first version set them to NULL: a strict server refused, AFTER the resume file was deleted. The columns are made NOT NULL here, as dev has them.
     */
    public function test_on_a_host_where_the_last_name_and_the_email_are_not_null_the_erasure_empties_them_to_empty_strings_and_still_works(): void
    {
        DB::table('talent_job_applications')->whereNull('last_name')->update(['last_name' => '']);
        DB::table('talent_job_applications')->whereNull('email')->update(['email' => '']);
        Schema::table('talent_job_applications', function ($t) {
            $t->string('last_name', 100)->nullable(false)->change();
            $t->string('email', 255)->nullable(false)->change();
        });

        $w = $this->world();

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);
        $this->assertSame(Command::SUCCESS, $code, $output);

        $after = $this->row('talent_job_applications', $w['a']);

        $this->assertSame('Erased', $after['first_name']);
        $this->assertSame('', $after['last_name'], 'NOT NULL: the blank of its type');
        $this->assertSame('', $after['email'], 'NOT NULL: the blank of its type');
        foreach (['middle_name', 'mobile', 'current_location', 'expected_salary', 'education', 'experience', 'skills', 'certifications', 'resume_path', 'shortlist_reason'] as $column) {
            $this->assertNull($after[$column], $column . ' allows NULL, so it is NULL');
        }
        $this->assertNotNull($after['erased_at']);
        $this->assertFalse($this->store->exists(self::KEY), 'the file went with it');

        $dump = $this->rwDump('talent_job_applications', $w['a']);
        foreach (self::NAMES as $name) {
            $this->assertStringNotContainsString($name, $dump, $name);
        }

        // the person's record still goes the same way
        $this->assertNotNull($this->row('talent_candidates', $w['person'])['deleted_at']);
    }

    public function test_apply_deletes_that_candidates_resume_object_and_only_that_one(): void
    {
        $w = $this->world();

        $this->erase($w['a'], ['--apply' => true]);

        $this->assertFalse($this->store->exists(self::KEY));
        $this->assertTrue($this->store->exists('public/hp_resume/resume_6_Aarav__Rao_e0000002.pdf'), 'the other candidate\'s file');
        $this->assertTrue($this->store->exists('public/hp_resume/resume_7_Fiona__Foreign_e0000003.pdf'), 'another organisation\'s file');
        $this->assertSame([['delete', self::KEY]], $this->store->writes(), 'one delete, of one key');
    }

    public function test_apply_deletes_the_typed_answers_and_per_competency_rows_of_that_candidates_sittings_and_nobody_elses(): void
    {
        $w = $this->world();
        $sittingBefore = $this->row('talent_candidate_assessments', $w['sitting']);
        $attemptBefore = (string) json_encode(DB::table('competency_assessment_attempt')->orderBy('id')->get());
        $others = fn () => (string) json_encode([
            DB::table('competency_assessment_response')->where('user_id', '!=', 57)->orWhere('subject_type', '!=', 'candidate')->orWhere('sub_institute_id', '!=', self::HS_T)->orderBy('id')->get(),
            DB::table('talent_candidate_competency_scores')->where('candidate_assessment_id', '!=', $w['sitting'])->orderBy('id')->get(),
        ]);
        $othersBefore = $others();

        $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(0, DB::table('competency_assessment_response')->where('sub_institute_id', self::HS_T)->where('user_id', 57)->where('subject_type', 'candidate')->count(), 'A\'s answers are gone');
        $this->assertSame(0, DB::table('talent_candidate_competency_scores')->where('candidate_assessment_id', $w['sitting'])->count());
        $this->assertSame($othersBefore, $others(), 'an employee with the same number, another candidate and another organisation keep theirs');
        $this->assertSame(1, DB::table('competency_assessment_response')->where('answer_text', 'EMPLOYEE-ANSWER')->count());

        // a number without a person: the sitting keeps its marks, its percent and its attempt
        $this->assertSame($sittingBefore, $this->row('talent_candidate_assessments', $w['sitting']));
        $this->assertSame($attemptBefore, (string) json_encode(DB::table('competency_assessment_attempt')->orderBy('id')->get()));
        $this->assertEquals(70, $this->row('talent_candidate_assessments', $w['sitting'])['percent']);
    }

    public function test_apply_empties_the_free_text_of_the_scorecards_and_keeps_the_ratings_and_the_recommendation(): void
    {
        $w = $this->world();
        $theirs = (string) json_encode(DB::table('talent_evaluation_form')->where('candidate_id', '!=', $w['a'])->orderBy('id')->get());

        $this->erase($w['a'], ['--apply' => true]);

        $cards = DB::table('talent_evaluation_form')->where('candidate_id', $w['a'])->orderBy('id')->get();
        $this->assertCount(2, $cards);

        foreach ($cards as $card) {
            foreach (['key_strengths', 'areas_of_concern', 'additional_comments', 'notes'] as $column) {
                $this->assertSame('', $card->{$column}, $column);
            }
            $criteria = json_decode($card->evaluation_criteria, true);
            $this->assertCount(2, $criteria);
            $this->assertSame(['General Ledger', 'Financial Reporting'], array_column($criteria, 'name'));
            $this->assertSame([4, 3], array_column($criteria, 'level'), 'the ratings stay');
            $this->assertSame([4, 3], array_column($criteria, 'required_level'));
            $this->assertSame(['', ''], array_column($criteria, 'note'), 'the note of each criterion is emptied');
            $this->assertStringNotContainsString('CRITERION-NOTE', $card->evaluation_criteria);
        }
        $this->assertSame(['yes', 'no'], $cards->pluck('recommendation')->all(), 'the recommendation stays');
        $this->assertSame($theirs, (string) json_encode(DB::table('talent_evaluation_form')->where('candidate_id', '!=', $w['a'])->orderBy('id')->get()), 'other candidates\' scorecards are untouched');
    }

    public function test_apply_neutralises_the_person_when_this_was_their_last_application_and_leaves_other_people_alone(): void
    {
        $w = $this->world();
        $other = $this->row('talent_candidates', $w['otherPerson']);

        [, $output] = $this->erase($w['a'], ['--apply' => true]);

        $person = $this->row('talent_candidates', $w['person']);
        $this->assertSame('Erased', $person['first_name']);
        $this->assertSame('', $person['email']);
        $this->assertSame(hash('sha256', 'erased:' . $w['person']), $person['email_key'], 'a key nobody can reproduce from an address');
        foreach (['middle_name', 'last_name', 'mobile', 'current_location', 'experience', 'education', 'expected_salary', 'skills', 'certifications', 'resume_path', 'consent_at'] as $column) {
            $this->assertNull($person[$column], $column);
        }
        $this->assertEquals(0, $person['consent_to_retain'], 'consent is withdrawn');
        $this->assertNotNull($person['deleted_at']);
        $this->assertSame($other, $this->row('talent_candidates', $w['otherPerson']), 'another person is untouched');
        $this->assertStringContainsString('the person\'s own record erased: 1', $output);

        foreach (self::NAMES as $name) {
            $this->assertStringNotContainsString($name, $this->rwDump('talent_candidates', $w['person']), $name);
        }

        // the same person applying again is a stranger again: their old address finds nobody
        $this->assertSame(0, DB::table('talent_candidates')->where('email_key', hash('sha256', 'meera@candidates.invalid'))->count());
    }

    public function test_a_person_with_another_application_that_is_not_erased_is_kept_and_the_other_application_is_named(): void
    {
        $w = $this->world();
        $second = $this->rwApplication(['candidate_id' => $w['person']], 'Pending Review', 'resume_6_Meera__Shah_e0000009.pdf');
        $person = $this->row('talent_candidates', $w['person']);

        [, $output] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame($person, $this->row('talent_candidates', $w['person']), 'the record is kept while another application needs it');
        $this->assertStringContainsString('kept because the person has other applications that are not erased: 1', $output);
        $this->assertStringContainsString('other applications (erase each if the request covers them all): ' . $second, $output);

        // erasing the other one finishes the person
        [, $last] = $this->erase($second, ['--apply' => true]);
        $this->assertStringContainsString('the person\'s own record erased: 1', $last);
        $this->assertSame('Erased', $this->row('talent_candidates', $w['person'])['first_name']);
    }

    public function test_apply_writes_one_typed_line_with_the_application_the_reason_and_counts_and_no_name(): void
    {
        $w = $this->world();
        $older = (string) json_encode(DB::table('g2g_event')->orderBy('id')->get());
        $this->assertStringContainsString('Meera Shah', $older, 'the premise: an older line of the append-only ledger carries the name');

        [, $output] = $this->erase($w['a'], ['--apply' => true, '--reason' => 'asked by the candidate']);

        $lines = DB::table('g2g_event')->where('type', CandidateEraser::AUDIT_TYPE)->get();
        $this->assertCount(1, $lines);
        $this->assertSame('recruitment.candidate_erased', $lines[0]->type);
        $this->assertSame(self::HS_T, (int) $lines[0]->sub_institute_id);
        $this->assertSame('job_application', $lines[0]->entity_type);
        $this->assertSame($w['a'], (int) $lines[0]->entity_id);
        $this->assertNull($lines[0]->actor_id, 'the command\'s own actor is the system');

        $with = json_decode((string) $lines[0]->payload, true)['with'];
        $this->assertSame($w['a'], $with['application_id']);
        $this->assertSame('asked by the candidate', $with['reason']);
        $this->assertSame('command', $with['via']);
        $this->assertSame(['resume_deleted' => 1, 'answers' => 2, 'scores' => 1, 'scorecards' => 2, 'person' => 1], array_intersect_key($with, array_flip(['resume_deleted', 'answers', 'scores', 'scorecards', 'person'])));
        $this->assertStringContainsString('application ' . $w['a'], $with['detail']);

        $newLine = (string) json_encode($lines);
        foreach (self::NAMES as $name) {
            $this->assertStringNotContainsString($name, $newLine, 'the new line holds no ' . $name);
        }
        $this->assertStringNotContainsString('asked by the candidate', $output, 'the reason is not echoed');

        // THE LEDGER IS APPEND-ONLY: the older line is byte for byte what it was
        $this->assertSame($older, (string) json_encode(DB::table('g2g_event')->where('type', 'recruitment.application_created')->orderBy('id')->get()));
        $this->assertSame(2, DB::table('g2g_event')->count());
    }

    public function test_the_reason_is_cleaned_and_cut_to_200_characters(): void
    {
        $w = $this->world();

        $this->erase($w['a'], ['--apply' => true, '--reason' => "line one\nline two\t" . str_repeat('x', 400)]);

        $reason = json_decode((string) DB::table('g2g_event')->where('type', CandidateEraser::AUDIT_TYPE)->value('payload'), true)['with']['reason'];
        $this->assertSame(200, mb_strlen($reason));
        $this->assertStringStartsWith('line one line two ', $reason);
        $this->assertSame(0, preg_match('/[\x00-\x1F]/', $reason));
    }

    public function test_the_output_is_counts_and_numbers_only(): void
    {
        $w = $this->world();

        foreach ([[], ['--apply' => true]] as $options) {
            [, $output] = $this->erase($w['a'], $options);

            foreach (array_merge(self::NAMES, ['https', '.pdf', '@', 'e0000001']) as $secret) {
                $this->assertStringNotContainsString($secret, $output, $secret);
            }
        }
    }

    // ---- what it refuses --------------------------------------------------------------------------------------------------------------------------------------------

    public function test_it_refuses_an_application_that_is_hired_completed_or_offered_in_any_capitals_and_changes_nothing(): void
    {
        $w = $this->world();

        foreach (['Hired', 'Completed', 'Offered', 'HIRED', 'offered', ' completed '] as $stage) {
            DB::table('talent_job_applications')->where('id', $w['a'])->update(['status' => $stage]);
            $before = $this->snapshot();

            [$code, $output] = $this->erase($w['a'], ['--apply' => true]);

            $this->assertSame(Command::FAILURE, $code, $stage);
            $lines = array_values(array_filter(explode("\n", trim($output))));
            $this->assertCount(2, $lines, $stage . ': the header and ONE sentence. ' . $output);
            $this->assertStringStartsWith('WRITING to', $lines[0]);
            $this->assertStringContainsString('not a hiring record any more', $lines[1], $stage);
            $this->assertSame($before, $this->snapshot(), $stage . ': nothing changed');
        }

        $this->assertSame([], $this->store->writes());
        $this->assertTrue($this->store->exists(self::KEY));
    }

    public function test_it_refuses_an_application_with_an_offer_on_record_whatever_its_stage(): void
    {
        $w = $this->world();
        DB::table('talent_offers')->insert(['sub_institute_id' => self::HS_T, 'job_id' => 1, 'application_id' => $w['a'], 'position' => 'Accountant', 'status' => 'rejected']);
        $before = $this->snapshot();

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('has an offer on record', $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->store->writes());
    }

    public function test_another_organisations_application_and_a_missing_one_are_the_same_refusal_and_nothing_changes(): void
    {
        $w = $this->world();
        $before = $this->snapshot();

        foreach ([[$w['f'], '6'], [$w['a'], '7'], [987654, '6']] as [$application, $tenant]) {
            $code = Artisan::call('talent:candidate-erase', ['application' => (string) $application, '--tenant' => $tenant, '--apply' => true]);

            $this->assertSame(Command::FAILURE, $code);
            $this->assertStringContainsString('There is no such application in this organisation.', Artisan::output());
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->store->writes());
    }

    public function test_an_application_erased_already_is_refused_and_writes_no_second_line(): void
    {
        $w = $this->world();
        $this->erase($w['a'], ['--apply' => true]);
        $state = $this->snapshot();

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('This application was erased already.', $output);
        $this->assertSame($state, $this->snapshot(), 'a second run changes nothing, and writes no second audit line');
        $this->assertSame(1, DB::table('g2g_event')->where('type', CandidateEraser::AUDIT_TYPE)->count());
    }

    public function test_an_application_that_was_deleted_by_hand_can_still_be_erased_because_its_data_is_still_there(): void
    {
        $w = $this->world();
        DB::table('talent_job_applications')->where('id', $w['a'])->update(['deleted_at' => self::HS_NOW]);

        [$code] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertSame('Erased', $this->row('talent_job_applications', $w['a'])['first_name']);
        $this->assertNotNull($this->row('talent_job_applications', $w['a'])['erased_at']);
    }

    // ---- the resume file: the safe orders ---------------------------------------------------------------------------------------------------------------------------

    public function test_a_file_that_another_row_still_points_at_is_kept_and_counted_as_shared(): void
    {
        $w = $this->world();
        $sharer = $this->rwApplication(['resume_path' => $this->rwObject('resume_6_Meera__Shah_e0000001.pdf')], 'Pending Review', null);

        [, $output] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertTrue($this->store->exists(self::KEY), 'the other candidate\'s file is not deleted because this candidate left');
        $this->assertSame([], $this->store->writes());
        $this->assertStringContainsString('kept because another row points at it: 1', $output);
        $this->assertNull($this->row('talent_job_applications', $w['a'])['resume_path'], 'this application no longer points at it');
        $this->assertNotNull($this->row('talent_job_applications', $sharer)['resume_path']);
    }

    public function test_a_store_that_refuses_to_delete_the_file_leaves_the_database_as_it_was_and_the_next_run_finishes(): void
    {
        $w = $this->world();
        $before = $this->snapshot();
        $this->store->refuse = ['delete' => [self::KEY]];

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString('could not be deleted from the store, so nothing was changed', $output);
        $this->assertSame($before, $this->snapshot(), 'the file goes first, and nothing else was touched');
        $this->assertStringNotContainsString('Meera', $output);

        $this->store->refuse = [];
        [$again] = $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame(Command::SUCCESS, $again);
        $this->assertFalse($this->store->exists(self::KEY));
        $this->assertNotNull($this->row('talent_job_applications', $w['a'])['erased_at']);
    }

    public function test_a_file_that_is_not_in_the_store_is_counted_and_the_rest_is_erased_and_an_address_that_is_not_ours_is_never_deleted_from(): void
    {
        $w = $this->world();
        $this->store->delete(self::KEY);
        $this->store->calls = [];

        [$code, $output] = $this->erase($w['a'], ['--apply' => true]);
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('not in the store: 1', $output);
        $this->assertSame([], $this->store->writes(), 'nothing to delete');
        $this->assertNotNull($this->row('talent_job_applications', $w['a'])['erased_at']);

        $foreign = $this->rwApplication(['resume_path' => 'https://elsewhere.example.test/files/cv.pdf'], 'Rejected', null);
        $none = $this->rwApplication(['resume_path' => null], 'Rejected', null);
        [, $notOurs] = $this->erase($foreign, ['--apply' => true]);
        [, $noFile] = $this->erase($none, ['--apply' => true]);

        $this->assertStringContainsString('address not one of ours: 1', $notOurs);
        $this->assertStringContainsString('no resume on file: 1', $noFile);
        $this->assertSame([], $this->store->writes(), 'nothing was deleted from a place this server does not own');
    }

    // ---- afterwards -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_candidate_report_still_builds_for_an_erased_application_with_no_name_and_no_file(): void
    {
        $w = $this->world();
        $this->erase($w['a'], ['--apply' => true]);

        $pack = app(CandidatePack::class)->for($w['a'], self::HS_T, CandidatePack::HR);

        $this->assertIsArray($pack);
        $this->assertFalse($pack['resume']['has_file']);
        $this->assertStringContainsString('Erased', (string) $pack['application']['name']);
        $this->assertStringNotContainsString('Meera', (string) json_encode($pack));
    }

    public function test_another_organisations_rows_are_untouched(): void
    {
        $w = $this->world();
        $tables = ['talent_job_applications', 'talent_candidates', 'talent_candidate_assessments', 'talent_candidate_competency_scores', 'competency_assessment_response', 'talent_evaluation_form'];
        $mine = fn () => (string) json_encode(array_map(fn (string $t) => DB::table($t)->where('sub_institute_id', self::HS_T2)->orderBy('id')->get()->all(), $tables));
        $before = $mine();

        $this->erase($w['a'], ['--apply' => true]);

        $this->assertSame($before, $mine());
        $this->assertTrue($this->store->exists('public/hp_resume/resume_7_Fiona__Foreign_e0000003.pdf'));
    }
}
