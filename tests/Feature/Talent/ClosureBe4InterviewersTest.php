<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\interview_panel\talent_interviewpanelController;
use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * Interviewers who have left (closure run of 24 Dec 2026, track BE-4: the cold review's finding CR1-10).
 *
 * BE-1 made scheduling refuse an interviewer who is not a live person of the organisation. Three things were left:
 *   (a) the refusal named nobody ("Every interviewer must be a current person of this organisation."): it now names them, and says what to do;
 *   (b) the panel form's people picker listed people who were deleted but still had status 1 (7 of 27 panels on live already name a deleted person), so a panel could be built that could
 *       never be scheduled;
 *   (c) the form always sends the chosen panel's stored list, so an interview whose stored panel already names somebody who has left could not be edited at all, whatever field was changed:
 *       only the interviewers that are NEW to the interview are checked now.
 *
 * Real controllers, real tokens, on BE-1's world. A person of ANOTHER organisation is never named, whatever the request says.
 */
class ClosureBe4InterviewersTest extends TestCase
{
    use BuildsClosureBe1World;

    private const GENERIC = 'Every interviewer must be a current person of this organisation.';

    private int $job;

    private int $candidate;

    private int $gone;

    private int $alsoGone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->job = $this->posting();
        $this->candidate = $this->application($this->job, 'Shortlisted');
        $this->gone = $this->otPerson('Hema', 19);
        DB::table('tbluser')->where('id', $this->gone)->update(['deleted_at' => '2026-12-01 09:00:00', 'last_name' => 'Patel']);
        $this->alsoGone = $this->otPerson('Ravi', 19);
        DB::table('tbluser')->where('id', $this->alsoGone)->update(['deleted_at' => '2026-12-02 09:00:00', 'last_name' => 'Shah']);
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

    /** @return array<string, mixed> a valid interview as the form sends it */
    private function form(array $over = []): array
    {
        return $over + ['status' => 'Scheduled', 'interviewer_id' => [$this->hr], 'interview_date' => '2030-02-01', 'time' => '11:00', 'location' => 'Room 2'];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function create(array $over = []): array
    {
        return $this->send($this->schedules(), 'store', $this->hr, 'POST', $this->form(['job_id' => $this->job, 'applicant_id' => (string) $this->candidate] + $over));
    }

    /** @return array{0: int, 1: array<string, mixed>} the edit by id */
    private function edit(int $interview, array $over = []): array
    {
        return $this->send($this->schedules(), 'update', $this->hr, 'PUT', $this->form($over), [], (string) $interview);
    }

    /** @return array{0: int, 1: array<string, mixed>} the edit with the id in the body */
    private function editInBody(int $interview, array $over = []): array
    {
        return $this->send($this->schedules(), 'customUpdate', $this->hr, 'PUT', $this->form(['id' => $interview] + $over));
    }

    /** An interview whose STORED panel is the given text, the way the column holds it. */
    private function interviewWithPanel(mixed $stored): int
    {
        return $this->interview($this->job, $this->candidate, ['interviewer_id' => is_string($stored) ? $stored : json_encode($stored)]);
    }

    private function names(string $list): string
    {
        return 'These interviewers are no longer in your organisation: ' . $list . '. Remove them from the panel or the list.';
    }

    // ── (a) the refusal names the people ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_refusal_names_a_person_who_has_left_and_says_what_to_do(): void
    {
        [$code, $json] = $this->create(['interviewer_id' => [$this->hr, $this->gone]]);

        $this->assertSame(422, $code);
        $this->assertSame(0, $json['status']);
        $this->assertSame($this->names('Hema Patel (#' . $this->gone . ')'), $json['message']);
        $this->assertSame(0, DB::table('talent_interview_schedules')->count(), 'nothing was scheduled');
    }

    public function test_the_refusal_names_everybody_who_is_in_the_way_in_the_order_they_were_sent_once_each(): void
    {
        [$code, $json] = $this->create(['interviewer_id' => [$this->alsoGone, $this->hr, $this->gone, $this->alsoGone, 99999]]);

        $this->assertSame(422, $code);
        $this->assertSame($this->names('Ravi Shah (#' . $this->alsoGone . '), Hema Patel (#' . $this->gone . '), person #99999'), $json['message']);
    }

    public function test_a_person_of_another_organisation_is_never_named(): void
    {
        DB::table('tbluser')->where('id', $this->outsider)->update(['first_name' => 'OTHER-ORG-SENTINEL', 'last_name' => 'Stranger']);

        foreach (['create' => fn () => $this->create(['interviewer_id' => [$this->hr, $this->outsider]]),
            'edit' => fn () => $this->edit($this->interviewWithPanel([$this->hr]), ['interviewer_id' => [$this->hr, $this->outsider]]),
            'edit in body' => fn () => $this->editInBody($this->interviewWithPanel([$this->hr]), ['interviewer_id' => [$this->outsider]])] as $site => $call) {
            [$code, $json] = $call();

            $this->assertSame(422, $code, $site);
            $this->assertSame($this->names('person #' . $this->outsider), $json['message'], $site);
            $this->assertStringNotContainsString('SENTINEL', (string) json_encode($json), $site);
        }
    }

    public function test_a_person_who_has_left_and_an_id_that_is_nobody_are_told_apart_in_the_same_sentence(): void
    {
        [, $json] = $this->create(['interviewer_id' => [$this->gone, 424242]]);

        $this->assertSame($this->names('Hema Patel (#' . $this->gone . '), person #424242'), $json['message']);
    }

    public function test_a_person_who_has_left_and_has_no_name_is_called_by_number(): void
    {
        DB::table('tbluser')->where('id', $this->gone)->update(['first_name' => null, 'last_name' => null]);

        [, $json] = $this->create(['interviewer_id' => [$this->gone]]);

        $this->assertSame($this->names('person #' . $this->gone), $json['message']);
    }

    public function test_an_entry_that_is_not_a_person_number_keeps_the_general_sentence(): void
    {
        foreach ([[0], [-3], ['abc'], [[1, 2]], [true], [1.5], [' 2 '], ['+2'], [$this->hr, 'abc', $this->gone]] as $panel) {
            [$code, $json] = $this->create(['interviewer_id' => $panel]);

            $this->assertSame(422, $code, json_encode($panel));
            $this->assertSame(self::GENERIC, $json['message'], json_encode($panel));
        }
    }

    public function test_a_panel_of_people_who_are_all_here_is_accepted(): void
    {
        [$code, $json] = $this->create(['interviewer_id' => [$this->hr, $this->recruiter, (string) $this->employee]]);

        $this->assertSame(200, $code, json_encode($json));
    }

    // ── (c) an edit that does not touch the interviewers is not refused for the sake of somebody who has left ───────────────────

    public function test_an_interview_whose_panel_names_somebody_who_has_left_can_be_edited_when_the_list_is_sent_unchanged(): void
    {
        $interview = $this->interviewWithPanel([$this->hr, $this->gone]);

        [$code, $json] = $this->edit($interview, ['interviewer_id' => [$this->hr, $this->gone], 'location' => 'Room 9']);
        [$codeInBody, $jsonInBody] = $this->editInBody($interview, ['interviewer_id' => [$this->hr, $this->gone], 'location' => 'Room 7']);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame(200, $codeInBody, json_encode($jsonInBody));
        $this->assertSame('Room 7', $this->row('talent_interview_schedules', $interview)->location);
        $this->assertSame([$this->hr, $this->gone], array_map('intval', json_decode($this->row('talent_interview_schedules', $interview)->interviewer_id, true)), 'the stored panel is as it was');
    }

    public function test_the_unchanged_list_passes_whatever_spelling_it_arrives_in_and_whatever_spelling_is_stored(): void
    {
        $asJson = $this->interviewWithPanel('["' . $this->hr . '","' . $this->gone . '"]');   // an older form stored the ids as text
        $asComma = $this->interviewWithPanel($this->hr . ',' . $this->gone);                  // and an older one as a comma list

        foreach ([$asJson, $asComma] as $interview) {
            foreach ([[(string) $this->hr, (string) $this->gone], json_encode([$this->gone, $this->hr]), $this->hr . ',' . $this->gone] as $sent) {
                $this->assertSame(200, $this->edit($interview, ['interviewer_id' => $sent, 'location' => 'Hall'])[0], 'stored ' . $this->row('talent_interview_schedules', $interview)->interviewer_id . ' / sent ' . json_encode($sent));
                $this->assertSame(200, $this->editInBody($interview, ['interviewer_id' => $sent, 'location' => 'Hall 2'])[0]);
            }
        }
    }

    public function test_taking_the_person_who_has_left_off_the_panel_is_accepted(): void
    {
        $interview = $this->interviewWithPanel([$this->hr, $this->gone]);

        $this->assertSame(200, $this->edit($interview, ['interviewer_id' => [$this->hr]])[0]);
        $this->assertSame([$this->hr], array_map('intval', json_decode($this->row('talent_interview_schedules', $interview)->interviewer_id, true)));
    }

    public function test_adding_somebody_new_to_a_panel_that_has_a_departed_person_checks_only_the_new_one(): void
    {
        $interview = $this->interviewWithPanel([$this->hr, $this->gone]);

        $this->assertSame(200, $this->edit($interview, ['interviewer_id' => [$this->hr, $this->gone, $this->recruiter]])[0], 'a live person is added: fine');

        [$code, $json] = $this->edit($interview, ['interviewer_id' => [$this->hr, $this->gone, $this->alsoGone]]);
        $this->assertSame(422, $code, 'a person who has left is added: refused');
        $this->assertSame($this->names('Ravi Shah (#' . $this->alsoGone . ')'), $json['message'], 'and only the NEW one is named, not the one the interview already had');

        [$code, $json] = $this->editInBody($interview, ['interviewer_id' => [$this->hr, $this->outsider]]);
        $this->assertSame(422, $code, 'a person of another organisation is added: refused');
        $this->assertSame($this->names('person #' . $this->outsider), $json['message']);
    }

    public function test_a_refused_edit_changes_nothing(): void
    {
        $interview = $this->interviewWithPanel([$this->hr, $this->gone]);
        $before = (array) $this->row('talent_interview_schedules', $interview);

        $this->edit($interview, ['interviewer_id' => [$this->hr, $this->alsoGone], 'location' => 'Elsewhere']);
        $this->editInBody($interview, ['interviewer_id' => [$this->hr, 99999], 'location' => 'Elsewhere']);

        $this->assertSame($before, (array) $this->row('talent_interview_schedules', $interview));
    }

    // ── (b) the people picker ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<int> the ids the panel form's people picker lists */
    private function picker(): array
    {
        Schema::table('tbluser', function ($t) {
            $t->string('allocated_standards')->nullable();
        });
        Schema::table('s_user_jobrole', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->id();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)), -1);

        [$code, $json] = $this->send(app(talent_interviewpanelController::class), 'getInterviewers', $this->hr, 'GET');
        $this->assertSame(200, $code, json_encode($json));

        $ids = array_map(fn ($row) => (int) $row['id'], $json['data']);
        sort($ids);

        return $ids;
    }

    public function test_the_people_picker_lists_people_who_are_here_and_enabled_and_nobody_else(): void
    {
        $disabled = $this->otPerson('Dev', 19);
        DB::table('tbluser')->where('id', $disabled)->update(['status' => 0]);

        $ids = $this->picker();

        $this->assertSame([$this->admin, $this->hr, $this->hrTwo, $this->recruiter, $this->employee], $ids, 'not the two who have left (deleted, status still 1), not the disabled one, not the other organisation\'s person');
        $this->assertNotContains($this->gone, $ids);
        $this->assertNotContains($this->alsoGone, $ids);
        $this->assertNotContains($disabled, $ids);
        $this->assertNotContains($this->outsider, $ids);
    }
}
