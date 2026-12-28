<?php

namespace Tests\Support;

use App\Services\Talent\ResumeStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the resume files, HR's signed link, the make-private command, the erasure and the retention command are tested in (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026).
 *
 * It is the candidate-pack world (BuildsCandidatePackWorld: organisations 6 and 7, an administrator, HR, a recruiter and an employee with real tokens, postings, applications with a profile,
 * the assessment tables, scorecards, offers) plus what only these tests need:
 *
 *   talent_candidates                    the person kept once for all their applications, as its migration made it
 *   talent_candidate_competency_scores   the real migration (and the two sitting columns it adds)
 *   RecordingResumeDisk                  the `digitalocean` disk, which remembers the visibility of every object (a faked local disk cannot say it on every machine)
 *   erased_at                            the REAL migration `2027_02_04_150000` of this slice, run when the test asks (`rwMigrateErasure()`): a test of a host that has NOT run it simply does not ask
 *
 * A NEW file, because the existing kits are shared with other suites. In-memory sqlite, nothing sent, nothing reaching a real bucket or a model. The clock is the one of the hiring-stages world
 * (frozen at HS_NOW), so every "closed N months ago" in a test is read off by hand.
 */
trait BuildsResumeWorld
{
    use BuildsCandidatePackWorld;

    protected RecordingResumeDisk $store;

    protected function buildResumeWorld(): void
    {
        $this->buildPackWorld();

        // the per-competency rows and the two sitting columns (`fit_percent`, `strategy`): the real migration
        (require base_path('database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php'))->up();

        // the person, as 2026_09_03_130000_create_talent_candidates made it
        Schema::create('talent_candidates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50)->nullable();
            $t->string('email', 255);
            $t->char('email_key', 64);
            $t->string('first_name', 100)->nullable();
            $t->string('middle_name', 100)->nullable();
            $t->string('last_name', 100)->nullable();
            $t->string('mobile', 20)->nullable();
            $t->string('current_location', 255)->nullable();
            $t->string('experience', 100)->nullable();
            $t->string('education', 255)->nullable();
            $t->decimal('expected_salary', 12, 2)->nullable();
            $t->text('skills')->nullable();
            $t->text('certifications')->nullable();
            $t->string('resume_path', 500)->nullable();
            $t->boolean('consent_to_retain')->default(0);
            $t->dateTime('consent_at')->nullable();
            $t->string('source', 30)->default('careers');
            $t->unsignedInteger('applications_count')->default(0);
            $t->dateTime('last_applied_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['sub_institute_id', 'email_key'], 'tcand_tenant_email_unique');
        });

        Schema::table('talent_job_applications', function ($t) {
            $t->string('work_mode')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });

        $this->store = RecordingResumeDisk::install();
    }

    /** Run the real migration of the erasure marker (the column `erased_at`). */
    protected function rwMigrateErasure(): void
    {
        (require base_path('database/migrations/2027_02_04_150000_add_erasure_marker_to_talent_job_applications.php'))->up();
    }

    /**
     * Put a resume object in the store (public, as every old upload is) and answer the address an application would hold for it.
     */
    protected function rwObject(string $name, string $contents = 'resume bytes'): string
    {
        $this->store->put(ResumeStore::FOLDER . $name, $contents);

        return RecordingResumeDisk::addressOf(ResumeStore::FOLDER . $name);
    }

    /** An uploaded file, as a browser sends it. */
    protected function rwUpload(string $name = 'cv.pdf', string $mime = 'application/pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 20, $mime);
    }

    /** A person of `talent_candidates`. @param array<string, mixed> $over */
    protected function rwPerson(array $over = [], int $tenant = self::HS_T): int
    {
        static $n = 0;
        $n++;

        $email = $over['email'] ?? ('person' . $n . '@candidates.invalid');

        return (int) DB::table('talent_candidates')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'syear' => '2026', 'email' => $email, 'email_key' => hash('sha256', mb_strtolower($email)),
            'first_name' => 'Meera', 'middle_name' => 'K', 'last_name' => 'Shah', 'mobile' => '9898989898', 'current_location' => 'Pune', 'experience' => '4 years',
            'education' => 'B.Com', 'expected_salary' => 600000, 'skills' => 'Tally', 'certifications' => 'CA Inter', 'resume_path' => null,
            'consent_to_retain' => 0, 'source' => 'careers', 'applications_count' => 1, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /**
     * An application with a name, contact details, a profile and a resume in the store, at a stage on a posting. Every personal field is set, so an erasure that missed one would show.
     *
     * @param  array<string, mixed>  $over
     */
    protected function rwApplication(array $over = [], string $status = 'Rejected', ?string $resume = 'resume_6_Meera__Shah_a1b2c3d4.pdf', int $tenant = self::HS_T): int
    {
        $address = $resume === null ? null : $this->rwObject($resume);

        return $this->packApplication($over + [
            'email' => 'meera.shah@candidates.invalid', 'mobile' => '9898989898', 'expected_salary' => 600000, 'resume_path' => $address,
            'shortlist_verdict' => 'hold', 'shortlist_source' => 'person', 'shortlist_reason' => 'Meera Shah is strong in Tally',
        ], $status, $tenant);
    }

    /** A posting that closed `$months` months before the frozen clock (its last change), with an apply-by date a month before that. @param array<string, mixed> $over */
    protected function rwClosedPosting(int $months, array $over = [], int $tenant = self::HS_T): int
    {
        $closed = \Carbon\Carbon::parse(self::HS_NOW)->subMonthsNoOverflow($months);

        return $this->hsPosting('Closed role', $tenant, $over + [
            'status' => 'Closed', 'deadline' => $closed->copy()->subMonth()->toDateString(), 'created_at' => $closed->copy()->subMonths(2)->toDateTimeString(), 'updated_at' => $closed->toDateTimeString(),
        ]);
    }

    /** A real sitting of an application with typed answers, per-competency rows and a decided percent: the thing an erasure empties and keeps. @return array{application: int, test: int, attempt: int, sitting: int} */
    protected function rwSitting(int $application, int $candidateId = 57, int $tenant = self::HS_T): array
    {
        $test = (int) DB::table('competency_assessment_test')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Accountant - hiring assessment', 'status' => 'published',
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $question = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => $tenant, 'test_id' => $test, 'format' => 'short_answer', 'question_text' => 'Question 1', 'max_score' => 5, 'sort_order' => 1,
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $attempt = (int) DB::table('competency_assessment_attempt')->insertGetId([
            'sub_institute_id' => $tenant, 'test_id' => $test, 'user_id' => $candidateId, 'subject_type' => 'candidate', 'started_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW,
            'status' => 'submitted', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        foreach ([[$question, 'ANSWER-TEXT-OF-THE-CANDIDATE', 4], [$question + 1000, 'ANOTHER-ANSWER-OF-THE-CANDIDATE', 3]] as [$questionId, $text, $score]) {
            DB::table('competency_assessment_response')->insert([
                'sub_institute_id' => $tenant, 'test_id' => $test, 'question_id' => $questionId, 'user_id' => $candidateId, 'subject_type' => 'candidate', 'answer_text' => $text,
                'score' => $score, 'scored_by' => 'manual', 'ai_feedback' => 'FEEDBACK-ABOUT-THE-CANDIDATE', 'answered_at' => self::HS_NOW, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        $sitting = (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => $tenant, 'application_id' => $application, 'candidate_id' => $candidateId, 'test_id' => $test, 'attempt_id' => $attempt, 'status' => 'graded',
            'score' => 7, 'max_score' => 10, 'percent' => 70, 'qualified' => 1, 'token_hash' => hash('sha256', 'rw-' . $application), 'token_used_at' => self::HS_NOW,
            'invited_at' => self::HS_NOW, 'submitted_at' => self::HS_NOW, 'graded_at' => self::HS_NOW, 'strategy' => 'competency', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        DB::table('talent_candidate_competency_scores')->insert([
            'sub_institute_id' => $tenant, 'candidate_assessment_id' => $sitting, 'application_id' => $application, 'competency_id' => self::C_LEDGER, 'competency_name' => 'General Ledger',
            'required_level' => 4, 'is_mandatory' => 1, 'score_percent' => 70, 'level' => 3, 'measured_items' => 2, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return ['application' => $application, 'test' => $test, 'attempt' => $attempt, 'sitting' => $sitting];
    }

    /** A submitted scorecard of an application, free text in every place a person types. @param array<string, mixed> $over */
    protected function rwScorecard(int $application, array $over = [], int $tenant = self::HS_T): int
    {
        return (int) DB::table('talent_evaluation_form')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'candidate_id' => $application, 'job_id' => 1, 'recommendation' => 'yes', 'status' => 'Completed',
            'key_strengths' => 'STRENGTH-TEXT', 'areas_of_concern' => 'CONCERN-TEXT', 'additional_comments' => 'COMMENT-TEXT', 'notes' => 'NOTE-TEXT',
            'evaluation_criteria' => json_encode([
                ['key' => 'c501', 'name' => 'General Ledger', 'level' => 4, 'required_level' => 4, 'note' => 'CRITERION-NOTE-ONE'],
                ['key' => 'c502', 'name' => 'Financial Reporting', 'level' => 3, 'required_level' => 3, 'note' => 'CRITERION-NOTE-TWO'],
            ]),
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /** Every value of every personal column of an application, as one string: what a test searches for a leaked word. */
    protected function rwDump(string $table, int $id): string
    {
        return json_encode(DB::table($table)->where('id', $id)->first(), JSON_UNESCAPED_UNICODE) ?: '';
    }
}
