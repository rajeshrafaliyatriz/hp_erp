<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the candidate pack, the shortlist decision and the candidate report are tested in (Talent interviewer programme, wave 1, 26 Dec 2026): the assessment world
 * (BuildsTalentAssessmentWorld: organisations 6 and 7, a recruiter / HR / employee with real tokens, postings, applications, the job role library, templates and sittings) plus everything
 * ELSE a candidate's pack reads, built the way SHOW COLUMNS shows it on dev and live:
 *
 *   talent_job_applications        the profile columns, the recruiter and the person it points at, AND the five shortlist columns (the real migration of this slice runs)
 *   talent_interview_schedules     the date, the time, the panel, the interviewers (text) and the HR-private notes
 *   talent_evaluation_form         the scorecards (no author, no round: that is how the table is today)
 *   talent_offers                  the salary and the notes
 *   talent_screening_results       the AI's view of a CV;  talent_resume_screenings  a person's review of a CV
 *   competency_proficiency_levels  what each level of a competency looks like, as the organisation wrote it
 *   talent_application_tags        the tags HR puts on candidates
 *
 * A NEW file, because the existing kits are shared with other suites. In-memory sqlite, nothing sent, nothing reaching a language model.
 */
trait BuildsCandidatePackWorld
{
    use BuildsTalentAssessmentWorld;

    protected function buildPackWorld(): void
    {
        $this->buildAssessmentWorld();

        // the column the audit's actor labels look at (a person who works as a group administrator's delegate); live has it
        Schema::table('tbluser', fn ($t) => $t->unsignedBigInteger('group_home_user_id')->nullable());

        Schema::table('talent_job_applications', function ($t) {
            $t->string('education')->nullable();
            $t->text('skills')->nullable();
            $t->text('certifications')->nullable();
            $t->string('current_location')->nullable();
            $t->string('employment_type')->nullable();
            $t->decimal('expected_salary', 10, 2)->nullable();
            $t->string('resume_path')->nullable();
            $t->unsignedBigInteger('recruiter_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
        });

        // the migration of this slice, for real: the five columns
        (require base_path('database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php'))->up();

        Schema::table('talent_interview_schedules', function ($t) {
            $t->dateTime('interview_date')->nullable();
            $t->string('time')->nullable();
            $t->text('interviewer_id')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->string('location')->nullable();
            $t->text('additional_notes')->nullable();
        });

        Schema::table('talent_offers', function ($t) {
            $t->string('salary')->nullable();
            $t->text('notes')->nullable();
        });

        Schema::create('talent_evaluation_form', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->text('evaluation_criteria')->nullable();
            $t->text('recommendation')->nullable();
            $t->text('key_strengths')->nullable();
            $t->text('areas_of_concern')->nullable();
            $t->text('additional_comments')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->text('notes')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_screening_results', function ($t) {
            $t->id();
            $t->unsignedBigInteger('candidate_id');
            $t->unsignedInteger('competency_match')->default(0);
            $t->string('cultural_fit')->nullable();
            $t->string('predicted_success')->nullable();
            $t->unsignedInteger('overall_fit_score')->default(0);
            $t->unsignedInteger('ranking_score')->default(0);
            $t->longText('skill_gaps')->nullable();
            $t->longText('strengths')->nullable();
            $t->text('recommendation')->nullable();
            $t->longText('deepseek_analysis')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_resume_screenings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('application_id');
            $t->decimal('ai_score', 5, 2)->nullable();
            $t->text('keywords_matched')->nullable();
            $t->text('comments')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('competency_proficiency_levels', function ($t) {
            $t->id();
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('level');
            $t->text('descriptor')->nullable();
            $t->text('indicators')->nullable();
        });

        Schema::create('talent_application_tags', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->string('tag', 40);
            $t->timestamps();
        });
    }

    /**
     * An application at the Assessment stage on the default posting, with a profile; every column of the application the pack may read is set, so a leak of one would show.
     *
     * @param  array<string, mixed>  $over
     */
    protected function packApplication(array $over = [], string $status = 'Assessment', int $tenant = self::HS_T): int
    {
        return $this->hsApplication($status, $tenant, $over + [
            'first_name' => 'Meera', 'middle_name' => 'K', 'last_name' => 'Shah',
            'experience' => '4 years', 'education' => 'B.Com', 'skills' => 'Tally, Excel; GST filing|Reconciliation',
            'certifications' => 'CA Inter', 'current_location' => 'Pune', 'employment_type' => 'Full-Time',
            'applied_date' => '2026-12-10 09:30:00', 'resume_path' => 'https://files.invalid/resume_6_Meera.pdf',
        ]);
    }

    /** A sitting row of an application with a decided result, for the bands: `$score` of 20 against a pass mark of 10 (50 percent). */
    protected function gradedSitting(int $application, float $score, string $status = 'graded', ?bool $qualified = true, int $candidateId = 57, int $tenant = self::HS_T): int
    {
        $blueprint = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $tenant)->where('jobrole_id', self::R_ACCOUNTANT)->value('id')
            ?: $this->assessmentTemplate(self::R_ACCOUNTANT, [], $tenant);

        return (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => $tenant, 'application_id' => $application, 'candidate_id' => $candidateId, 'blueprint_id' => $blueprint,
            'status' => $status, 'score' => $score, 'max_score' => 20, 'percent' => round($score / 20 * 100, 2), 'qualified' => $qualified === null ? null : ($qualified ? 1 : 0),
            'token_hash' => hash('sha256', 'graded-' . $application . '-' . $score), 'token_used_at' => self::HS_NOW, 'invited_at' => self::HS_NOW,
            'submitted_at' => self::HS_NOW, 'graded_at' => $status === 'graded' ? self::HS_NOW : null, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    /** The recruiter of the world, as a person of the organisation. */
    protected function packPerson(string $first, string $last, int $profile = 22, int $tenant = self::HS_T): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first) . 'p' . $n, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . $n . '@staff.invalid',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }
}
