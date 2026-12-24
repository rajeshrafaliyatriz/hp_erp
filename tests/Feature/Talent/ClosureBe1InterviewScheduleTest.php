<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Scheduling an interview (T-C13, T-C14 and T-C20, 24 Dec 2026), through the controller as the routes call it.
 *
 *   - Who made a change is the token's owner, never the request body: `updated_by` was taken from `user_id` on both edit paths while `created_by` already was not.
 *   - Every interviewer on a panel is a live person of the caller's own organisation: `interviewer_id` was only required to be an array, stored as typed.
 *   - A rejected candidate is not scheduled: refused when the interview is created, and now also when an interview is moved onto the calendar or edited to stay there. Closing
 *     an interview out (Completed, Rejected ...) is not scheduling and is still allowed, or the interviews of a rejected candidate could never be cleared.
 */
class ClosureBe1InterviewScheduleTest extends TestCase
{
    use BuildsClosureBe1World;

    private const PANEL_REFUSAL = 'Every interviewer must be a current person of this organisation.';

    private const PANEL_NAMES = 'These interviewers are no longer in your organisation: ';   // BE-4 (CR1-10): the refusal names the people; the whole sentences are pinned in ClosureBe4InterviewersTest

    private const REJECTED_REFUSAL = 'An interview cannot be scheduled for a rejected candidate.';

    private int $job;

    private int $candidate;

    private int $gone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->job = $this->posting();
        $this->candidate = $this->application($this->job, 'Shortlisted');
        $this->gone = $this->otPerson('Gone', 19);
        DB::table('tbluser')->where('id', $this->gone)->update(['deleted_at' => '2026-12-01 09:00:00']);
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    private function schedules(): talent_interviewschedulescontroller
    {
        return app(talent_interviewschedulescontroller::class);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> a valid interview as the form sends it */
    private function form(array $over = []): array
    {
        return $over + ['status' => 'Scheduled', 'interviewer_id' => [$this->hr, $this->recruiter], 'interview_date' => '2030-02-01', 'time' => '11:00', 'location' => 'Room 2'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function create(array $over = [], ?int $person = null, ?int $candidate = null): array
    {
        return $this->send($this->schedules(), 'store', $person ?? $this->hr, 'POST', $this->form(['job_id' => $this->job, 'applicant_id' => (string) ($candidate ?? $this->candidate)] + $over));
    }

    /** @return array{0: int, 1: array<string, mixed>} the edit by id (PUT /interview-schedules/{id}) */
    private function edit(int $interview, array $over = [], ?int $person = null): array
    {
        return $this->send($this->schedules(), 'update', $person ?? $this->hr, 'PUT', $this->form($over), [], (string) $interview);
    }

    /** @return array{0: int, 1: array<string, mixed>} the edit with the id in the body (PUT /interview-schedules) */
    private function editInBody(int $interview, array $over = [], ?int $person = null): array
    {
        return $this->send($this->schedules(), 'customUpdate', $person ?? $this->hr, 'PUT', $this->form(['id' => $interview] + $over));
    }

    // ── who made the change ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_who_made_the_change_is_the_token_owner_whatever_the_body_says(): void
    {
        [$code, $json] = $this->create(['user_id' => $this->admin]);
        $this->assertSame(200, $code, json_encode($json));
        $interview = (int) $json['data']['id'];
        $this->assertSame($this->hr, (int) $this->row('talent_interview_schedules', $interview)->created_by, 'created by the token owner');

        $this->assertSame(200, $this->edit($interview, ['user_id' => $this->admin])[0]);
        $this->assertSame($this->hr, (int) $this->row('talent_interview_schedules', $interview)->updated_by, 'updated by the token owner (PUT /interview-schedules/{id})');

        $this->assertSame(200, $this->editInBody($interview, ['user_id' => $this->admin], $this->recruiter)[0]);
        $this->assertSame($this->recruiter, (int) $this->row('talent_interview_schedules', $interview)->updated_by, 'updated by the token owner (PUT /interview-schedules)');
    }

    // ── the panel ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed}> every way a panel can name somebody who is not a live person of this organisation */
    public static function badPanels(): array
    {
        return [
            'a person of another organisation' => ['outsider'],
            'a person who was deleted' => ['gone'],
            'an id that is nobody' => [99999],
            'zero' => [0],
            'a negative number' => [-3],
            'a word' => ['abc'],
            'a list inside the list' => [[1, 2]],
            'a yes' => [true],
            'a number with a fraction' => [1.5],
            'a number with spaces around it' => [' 2 '],
            'a signed number' => ['+2'],
        ];
    }

    /** The bad entry, with the real ids of this test's world swapped in. */
    private function resolved(mixed $entry): mixed
    {
        return match ($entry) {
            'outsider' => $this->outsider,
            'gone' => $this->gone,
            default => $entry,
        };
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badPanels')]
    public function test_a_panel_that_names_anybody_but_live_people_of_this_organisation_is_refused_everywhere(mixed $entry): void
    {
        $bad = $this->resolved($entry);
        $existing = $this->interview($this->job, $this->candidate);
        $before = DB::table('talent_interview_schedules')->get()->map(fn ($row) => (array) $row)->all();

        foreach (['create' => fn () => $this->create(['interviewer_id' => [$this->hr, $bad]]),
            'edit' => fn () => $this->edit($existing, ['interviewer_id' => [$this->hr, $bad]]),
            'edit in body' => fn () => $this->editInBody($existing, ['interviewer_id' => [$bad]])] as $site => $call) {
            [$code, $json] = $call();

            $this->assertSame(422, $code, $site . ' ' . json_encode($json));
            $this->assertSame(0, $json['status'], $site);
            $this->assertTrue($json['message'] === self::PANEL_REFUSAL || str_starts_with($json['message'], self::PANEL_NAMES), $site . ': ' . $json['message']);
        }

        $this->assertSame($before, DB::table('talent_interview_schedules')->get()->map(fn ($row) => (array) $row)->all(), 'nothing was written');
    }

    public function test_a_panel_of_live_people_of_this_organisation_is_accepted_in_every_spelling_the_form_has_used(): void
    {
        $existing = $this->interview($this->job, $this->candidate);

        foreach ([[$this->hr], [$this->hr, $this->hrTwo, $this->recruiter, $this->employee], [(string) $this->hr, $this->hr], json_encode([$this->hr, $this->recruiter]), $this->hr . ',' . $this->recruiter] as $panel) {
            $this->assertSame(200, $this->create(['interviewer_id' => $panel])[0], 'create ' . json_encode($panel));
            $this->assertSame(200, $this->edit($existing, ['interviewer_id' => $panel])[0], 'edit ' . json_encode($panel));
            $this->assertSame(200, $this->editInBody($existing, ['interviewer_id' => $panel])[0], 'edit in body ' . json_encode($panel));
        }

        $this->assertSame([$this->hr, $this->recruiter], array_map('intval', json_decode($this->row('talent_interview_schedules', $existing)->interviewer_id, true)), 'the panel is stored as a list of ids');
    }

    // ── a rejected candidate is not scheduled ───────────────────────────────────────────────────────────────────────────────────

    public function test_an_interview_cannot_be_created_for_a_rejected_candidate_or_one_with_an_offer_and_the_others_move_to_interview_scheduled(): void
    {
        foreach (['Rejected', 'Offered', 'Hired'] as $status) {
            $application = $this->application($this->job, $status);

            [$code, $json] = $this->create([], null, $application);

            $this->assertSame(422, $code, $status);
            $this->assertSame($status === 'Rejected' ? self::REJECTED_REFUSAL : 'An interview cannot be scheduled after an offer has been sent or the candidate has been hired.', $json['message'], $status);
            $this->assertSame($status, $this->statusOf('talent_job_applications', $application));
        }
        $this->assertSame(0, DB::table('talent_interview_schedules')->count(), 'nothing was scheduled');

        $this->assertSame(200, $this->create()[0]);
        $this->assertSame('Interview Scheduled', $this->statusOf('talent_job_applications', $this->candidate), 'scheduling moves the candidate on by itself');

        $later = $this->application($this->job, 'Completed');
        $this->assertSame(200, $this->create([], null, $later)[0], 'a second round for somebody already past the interview stage is fine');
        $this->assertSame('Completed', $this->statusOf('talent_job_applications', $later), 'and does not pull them back');
    }

    public function test_a_rejected_candidates_interview_cannot_be_put_on_the_calendar_by_either_edit(): void
    {
        $rejected = $this->application($this->job, 'Rejected', ['first_name' => 'Rhea']);
        $interview = $this->interview($this->job, $rejected, ['status' => 'Completed']);
        $before = (array) $this->row('talent_interview_schedules', $interview);

        foreach (['Scheduled', 'active'] as $status) {
            foreach (['edit' => $this->edit($interview, ['status' => $status]), 'edit in body' => $this->editInBody($interview, ['status' => $status])] as $site => [$code, $json]) {
                $this->assertSame(422, $code, "$site to $status");
                $this->assertSame(self::REJECTED_REFUSAL, $json['message'], "$site to $status");
            }
        }
        $this->assertSame($before, (array) $this->row('talent_interview_schedules', $interview), 'nothing was written');

        // moving an interview of somebody else onto a rejected candidate is scheduling too
        $other = $this->interview($this->job, $this->candidate);
        [$code, $json] = $this->edit($other, ['applicant_id' => (string) $rejected]);
        $this->assertSame(422, $code);
        $this->assertSame(self::REJECTED_REFUSAL, $json['message']);
        $this->assertSame((string) $this->candidate, $this->row('talent_interview_schedules', $other)->applicant_id);
    }

    public function test_a_rejected_candidates_interview_can_still_be_closed_out_and_other_candidates_edit_as_before(): void
    {
        $rejected = $this->application($this->job, 'Rejected', ['first_name' => 'Rhea']);
        $open = $this->interview($this->job, $rejected, ['status' => 'Scheduled']);

        $this->assertSame(200, $this->edit($open, ['status' => 'Completed'])[0]);
        $this->assertSame('Completed', $this->statusOf('talent_interview_schedules', $open));
        $this->assertSame(200, $this->editInBody($open, ['status' => 'Rejected'])[0]);
        $this->assertSame('Rejected', $this->statusOf('talent_interview_schedules', $open));

        $live = $this->interview($this->job, $this->candidate);
        $this->assertSame(200, $this->edit($live, ['status' => 'Scheduled', 'location' => 'Room 9'])[0]);
        $this->assertSame(200, $this->editInBody($live, ['status' => 'Scheduled', 'location' => 'Room 7'])[0]);
        $this->assertSame('Room 7', $this->row('talent_interview_schedules', $live)->location);
    }
}
