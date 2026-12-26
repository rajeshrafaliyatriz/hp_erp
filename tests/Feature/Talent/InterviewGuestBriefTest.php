<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\TestCase;

/**
 * WHAT AN OUTSIDE GUEST IS SHOWN (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5): the guest's brief, proved with the REAL candidate pack and a sentinel scan.
 *
 * Every value a guest must never see is planted in the place it would come from (the candidate's e-mail, mobile and salary, the recruiter, HR's notes on the interview, another interviewer's
 * scorecard, another candidate, the stored public address of the resume, the guest's own e-mail and every other guest's) with a marker string, and the scan asserts that none of them is anywhere in
 * what the door sends.
 */
class InterviewGuestBriefTest extends TestCase
{
    use BuildsGuestInterviewWorld;

    private const PUBLIC_RESUME = 'https://store.example.test/public/hp_resume/resume_6_Aarav__Shah.pdf';

    /** What must not be anywhere in a guest's answer. */
    private const SENTINELS = [
        'SENTINEL-CANDIDATE-EMAIL', 'SENTINEL-CANDIDATE-MOBILE', '987654', 'SENTINEL-RECRUITER', 'SENTINEL-DECIDER', 'SENTINEL-VERDICT-REASON', 'SENTINEL-HR-NOTE', 'SENTINEL-SCHEDULE-FEEDBACK',
        'SENTINEL-CANCEL-REASON', 'SENTINEL-EARLIER-NOTE', 'SENTINEL-OTHER-INTERVIEW-NOTE', 'SENTINEL-OFFER-STATUS', '123456', 'SENTINEL-OTHER-INTERVIEWER-SCORECARD', 'SENTINEL-OTHER-STRENGTHS',
        'SENTINEL-EVALUATION-NOTES', 'SENTINEL-RECOMMENDATION', 'SENTINEL-OTHER-CANDIDATE', 'SENTINEL-OTHER-EMAIL', 'SENTINEL-OTHER-CANDIDATE-SCORECARD', 'SENTINEL-CULTURAL-FIT', 'SENTINEL-PREDICTED',
        'SENTINEL-AI-RECOMMENDATION', 'SENTINEL-INTERVIEWER-EMAIL', 'SENTINEL-INTERVIEWER-MOBILE', 'SENTINEL-COLLEAGUE-EMAIL', 'SENTINEL-COLLEAGUE-MOBILE', 'Zoltan', 'sentinel-guest-email',
        'sentinel-second-guest', 'sentinel-guest-secret', self::PUBLIC_RESUME, 'store.example.test', 'hp_resume', 'resume_6_Aarav', '4242', '4343', 'expected_salary', 'recruiter', 'consent', 'Selected',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    /** The real pack, on a host that has run the shortlist migration, and the tables the real pack reads. @return array{0: int, 1: int, 2: int} the interview, the application and the guest */
    private function realWorld(): array
    {
        $this->app->instance(CandidatePack::class, new CandidatePack());

        Schema::table('talent_job_applications', function ($t) {
            foreach (['shortlist_verdict' => 16, 'shortlist_source' => 8, 'shortlist_reason' => 500] as $column => $length) {
                $t->string($column, $length)->nullable();
            }
            $t->unsignedBigInteger('shortlist_by')->nullable();
            $t->dateTime('shortlist_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('status', 100)->nullable();
            $t->decimal('salary', 12, 2)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_screening_results', function ($t) {
            $t->id();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->text('strengths')->nullable();
            $t->text('skill_gaps')->nullable();
            $t->integer('competency_match')->nullable();
            $t->string('cultural_fit', 100)->nullable();
            $t->string('predicted_success', 100)->nullable();
            $t->integer('overall_fit_score')->nullable();
            $t->integer('ranking_score')->nullable();
            $t->text('recommendation')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $recruiter = $this->iwUser(['first_name' => 'Recruiter', 'last_name' => 'SENTINEL-RECRUITER']);
        $decider = $this->iwUser(['first_name' => 'Decider', 'last_name' => 'SENTINEL-DECIDER']);
        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'SENTINEL-INTERVIEWER-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-INTERVIEWER-MOBILE']);
        $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel', 'email' => 'SENTINEL-COLLEAGUE-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-COLLEAGUE-MOBILE']);

        $job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $app = $this->iwApplication($job, [
            'first_name' => 'Aarav', 'last_name' => 'Shah', 'email' => 'SENTINEL-CANDIDATE-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-CANDIDATE-MOBILE', 'expected_salary' => 987654.32,
            'resume_path' => self::PUBLIC_RESUME, 'recruiter_id' => $recruiter, 'experience' => '6 years', 'education' => 'M.Sc. Mathematics', 'skills' => 'Algebra, Calculus',
            'shortlist_verdict' => 'advance', 'shortlist_source' => 'person', 'shortlist_reason' => 'SENTINEL-VERDICT-REASON', 'shortlist_by' => $decider, 'shortlist_at' => now(),
        ]);
        $other = $this->iwApplication($job, ['first_name' => 'Zoltan', 'last_name' => 'SENTINEL-OTHER-CANDIDATE', 'email' => 'SENTINEL-OTHER-EMAIL@leak.example.test']);

        $interview = $this->ivInterview($app, [12, 15], ['round_no' => 2, 'additional_notes' => 'SENTINEL-HR-NOTE', 'feedback' => 'SENTINEL-SCHEDULE-FEEDBACK', 'cancel_reason' => 'SENTINEL-CANCEL-REASON', 'panel_id' => 5])->id;
        // the candidate's EARLIER interview (its status word is the hiring decision) and another candidate's interview
        $this->ivInterview($app, [15], ['round_no' => 1, 'status' => 'Selected', 'additional_notes' => 'SENTINEL-EARLIER-NOTE', 'panel_id' => 5], 30.0);
        $this->ivInterview($other, [15], ['round_no' => 1, 'additional_notes' => 'SENTINEL-OTHER-INTERVIEW-NOTE']);

        DB::table('talent_offers')->insert(['application_id' => $app, 'status' => 'SENTINEL-OFFER-STATUS', 'salary' => 123456.78, 'sub_institute_id' => self::ORG]);
        DB::table('talent_screening_results')->insert([
            'candidate_id' => $app, 'strengths' => json_encode(['Clear lesson plans']), 'skill_gaps' => json_encode(['No classroom technology']), 'competency_match' => 71, 'cultural_fit' => 'SENTINEL-CULTURAL-FIT',
            'predicted_success' => 'SENTINEL-PREDICTED', 'overall_fit_score' => 4242, 'ranking_score' => 4343, 'recommendation' => 'SENTINEL-AI-RECOMMENDATION', 'sub_institute_id' => self::ORG,
        ]);

        // another interviewer's SUBMITTED scorecard on this very interview, and the other candidate's
        $colleague = (int) DB::table('talent_interview_interviewers')->where('interview_id', $interview)->where('user_id', 15)->value('id');
        DB::table('talent_evaluation_form')->insert([
            'job_id' => $job, 'candidate_id' => $app, 'panel_id' => 5, 'interview_id' => $interview, 'participant_id' => $colleague, 'status' => 'submitted', 'submitted_at' => now(),
            'additional_comments' => 'SENTINEL-OTHER-INTERVIEWER-SCORECARD', 'key_strengths' => 'SENTINEL-OTHER-STRENGTHS', 'notes' => 'SENTINEL-EVALUATION-NOTES', 'recommendation' => 'yes',
            'evaluation_criteria' => json_encode([['key' => 'role_knowledge', 'name' => 'Role knowledge', 'level' => 5, 'required_level' => null, 'note' => 'SENTINEL-RECOMMENDATION']]), 'sub_institute_id' => self::ORG,
        ]);
        DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $other, 'panel_id' => 6, 'additional_comments' => 'SENTINEL-OTHER-CANDIDATE-SCORECARD', 'sub_institute_id' => self::ORG]);

        // this guest and another one (their e-mail addresses are HR's and stay HR's)
        $guest = $this->gwGuest($interview, ['name' => 'Dr. Rao', 'email' => 'sentinel-guest-email@leak.example.test']);
        $this->gwGuest($interview, ['name' => 'Prof. Second', 'email' => 'sentinel-second-guest@leak.example.test']);

        return [$interview, $app, (int) $guest->id];
    }

    public function test_an_employees_panel_lists_the_guests_who_are_on_it_by_name_and_nothing_more(): void
    {
        // an employee's panel used to leave the guests out, so "0 of 2 interviewers have submitted" sat under a panel of one (found in a real browser run, 26 Dec 2026)
        $interview = $this->gwInterview();
        $this->gwGuest($interview, ['name' => 'Dr. Rao', 'email' => 'sentinel-guest-email@leak.example.test']);
        $removed = $this->gwGuest($interview, ['name' => 'Prof. Gone', 'email' => 'sentinel-second-guest@leak.example.test']);
        DB::table('talent_interview_interviewers')->where('id', $removed->id)->update(['state' => 'removed']);

        $data = $this->ivBrief($interview, 12)->assertOk()->json('data');

        $this->assertSame([['Meera Shah', true], ['Dev Patel', false], ['Dr. Rao', false]], collect($data['interview']['panel'])->map(fn ($p) => [$p['name'], $p['is_me']])->all(), 'the employees, then the guest still on it; the removed one is not named');
        $this->assertStringNotContainsString('sentinel-guest-email', (string) json_encode($data), 'the guest\'s e-mail stays HR\'s');
        $this->assertStringNotContainsString('sentinel-second-guest', (string) json_encode($data));
    }

    public function test_nothing_a_guest_may_not_see_is_anywhere_in_what_the_door_sends_with_the_real_pack(): void
    {
        [$interview, , $guestId] = $this->realWorld();
        $guest = DB::table('talent_interview_interviewers')->where('id', $guestId)->first();
        $this->assertNotSame('', $guest->passcode_nonce);

        $open = $this->gwOpen($guest->access_id, $this->gwPasscode($guest))->assertOk();
        $session = $open->json('data.session');
        $data = $open->json('data');
        $pack = $data['brief']['candidate_pack'];

        // the real pack answered, for the interviewer audience, about THIS interview
        $this->assertSame('interviewer', $pack['audience']);
        $this->assertSame(['Aarav Shah', 'Mathematics Teacher', '6 years'], [$pack['application']['name'], $pack['application']['job_title'], $pack['application']['profile']['experience']]);
        $this->assertSame(['Clear lesson plans'], $pack['screening']['summary']['strengths']);
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview'], $pack['verdict'], 'the decision, but never its reason or its decider: not even to a guest who has filed');
        $this->assertSame(['has_file' => true], $pack['resume']);
        $this->assertSame($interview, $data['brief']['interview']['id']);
        $this->assertSame([['Meera Shah', false], ['Dev Patel', false], ['Dr. Rao', true], ['Prof. Second', false]], collect($data['brief']['interview']['panel'])->map(fn ($p) => [$p['name'], $p['is_me']])->all());
        $this->assertCount(1, $pack['interviews'], 'only THIS interview is listed: the candidate\'s earlier ones are not a guest\'s business');
        $this->assertSame([2, true], [$pack['interviews'][0]['interview_no'], $pack['interviews'][0]['is_mine']]);

        // THE SCAN, over the open answer, the brief answer, and again after the guest has filed their own scorecard
        $answers = [$open->getContent(), $this->gwPost('brief', ['session' => $session])->assertOk()->getContent()];
        $this->gwPost('scorecard/submit', ['session' => $session] + $this->ivCard())->assertOk();
        $answers[] = $this->gwPost('brief', ['session' => $session])->assertOk()->getContent();
        $this->assertSame('submitted', json_decode($answers[2], true)['data']['brief']['my_scorecard']['status']);

        foreach ($answers as $which => $json) {
            foreach (self::SENTINELS as $needle) {
                $this->assertStringNotContainsString($needle, $json, 'the answer ' . $which . ' must not contain ' . $needle);
            }

            foreach (['"email"', '"mobile"', '"offer"', '"scorecards"', '"history"', '"composite"', '"percent"', '"pass_percent"', '"answers"', '"by"', '"source"', '"decided_by"', '"decided_on"', '"guest_email"', '"passcode"', '"access_id"', '"nonce"'] as $key) {
                $this->assertStringNotContainsString($key, $json, $key . ' in answer ' . $which);
            }
        }

        // the others: a count, and never what they wrote, before AND after the guest's own scorecard is in
        $after = json_decode($answers[2], true)['data']['brief']['others'];
        $this->assertSame(['visible' => false, 'submitted' => 2, 'total' => 4], $after, 'the colleague\'s and the guest\'s own are in; nothing else is said');
    }

    public function test_the_resume_link_is_a_signed_address_made_from_the_application_row_and_never_the_stored_public_one(): void
    {
        [, , $guestId] = $this->realWorld();
        Storage::fake('digitalocean');
        Storage::disk('digitalocean')->put('public/hp_resume/resume_6_Aarav__Shah.pdf', 'pdf bytes');
        $guest = DB::table('talent_interview_interviewers')->where('id', $guestId)->first();
        $session = $this->gwSession($guest);

        $response = $this->gwPost('resume-link', ['session' => $session])->assertOk();
        $data = $response->json('data');

        $this->assertSame(['url', 'expires_at'], array_keys($data));
        $this->assertStringContainsString('public/hp_resume/resume_6_Aarav__Shah.pdf', $data['url']);
        $this->assertStringContainsString('expiration=', $data['url'], 'the store\'s signed address');
        $this->assertStringNotContainsString('store.example.test', $data['url'], 'never the stored public address');
        $this->assertNotSame(self::PUBLIC_RESUME, $data['url']);
        $this->assertEqualsWithDelta(5 * 60, now()->diffInSeconds(\Carbon\Carbon::parse($data['expires_at']), false), 5);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        // no session, no address
        $this->gwAssertRefused($this->gwPost('resume-link', []));
        // and a stored address that is not one this server wrote is never signed
        DB::table('talent_job_applications')->update(['resume_path' => 'https://elsewhere.example.test/files/cv.pdf']);
        $this->gwPost('resume-link', ['session' => $session])->assertStatus(404)->assertJsonPath('status', false);
    }

    public function test_the_brief_carries_the_meeting_link_and_the_instructions_but_never_hr_notes(): void
    {
        [$interview, , $guestId] = $this->realWorld();
        DB::table('talent_interview_schedules')->where('id', $interview)->update(['mode' => 'video', 'meeting_link' => 'https://meet.example.test/room-1', 'instructions' => 'Ask about classroom technology.']);
        $guest = DB::table('talent_interview_interviewers')->where('id', $guestId)->first();

        $facts = $this->gwPost('brief', ['session' => $this->gwSession($guest)])->assertOk()->json('data.brief.interview');

        $this->assertSame(['video', 'https://meet.example.test/room-1', 'Ask about classroom technology.', 'Room 2'], [$facts['mode'], $facts['meeting_link'], $facts['instructions'], $facts['location']]);
        $this->assertArrayNotHasKey('additional_notes', $facts);
    }

    public function test_a_guest_who_has_filed_is_still_told_only_how_many_have_and_the_blind_rule_never_opens_for_the_door(): void
    {
        [$interview, , $guestId] = $this->realWorld();
        $guest = DB::table('talent_interview_interviewers')->where('id', $guestId)->first();
        $session = $this->gwSession($guest);

        foreach (['always', 'after_own'] as $policy) {
            config(['talent_interviews.scorecard_visibility' => $policy]);
            $this->gwPost('scorecard/submit', ['session' => $session] + $this->ivCard())->assertOk();
            $others = $this->gwPost('brief', ['session' => $session])->assertOk()->json('data.brief.others');
            $this->assertFalse($others['visible'], 'policy ' . $policy . ': a guest never reads another interviewer\'s scorecard');
            $this->assertArrayNotHasKey('scorecards', $others);
        }

        $this->assertSame($interview, (int) $guest->interview_id);
    }
}
