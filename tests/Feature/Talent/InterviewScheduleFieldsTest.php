<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * HOW AN INTERVIEW IS HELD, AND WHO IS ON IT (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4): the schedule form's three new fields (`mode`, `meeting_link`, `instructions`), the
 * `location` that was allowed 255 characters by a column that holds 50, and `participants[]` on the Interviews list.
 *
 * The real controller with real tokens on the closure test world; the wave 2 migrations are the REAL files, run where a test wants a host that has them.
 */
class InterviewScheduleFieldsTest extends TestCase
{
    use BuildsClosureBe1World;

    private int $job;

    private int $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        $this->job = $this->posting();
        $this->candidate = $this->application($this->job, 'Shortlisted');
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    private function migrate(): void
    {
        foreach (['2027_02_04_110000_create_talent_interview_interviewers', '2027_02_04_120000_add_scorecard_and_meeting_columns'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    private function controller(): talent_interviewschedulescontroller
    {
        return app(talent_interviewschedulescontroller::class);
    }

    /** @param array<string, mixed> $over @return array<string, mixed> the body the schedule form sends */
    private function form(array $over = []): array
    {
        return $over + [
            'job_id' => $this->job, 'applicant_id' => (string) $this->candidate, 'interview_date' => '2031-05-01', 'time' => '11:00', 'duration' => 45, 'location' => 'Room 2',
            'interviewer_id' => [$this->employee, $this->recruiter], 'status' => 'Scheduled',
        ];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function store(array $over = []): array
    {
        return $this->send($this->controller(), 'store', $this->hr, 'POST', $this->form($over));
    }

    private function row(string $table, int $id): ?object
    {
        return DB::table($table)->where('id', $id)->first();
    }

    public function test_a_new_interview_carries_how_it_is_held_where_to_join_and_what_the_panel_is_told(): void
    {
        $this->migrate();

        [$code, $json] = $this->store(['mode' => 'video', 'meeting_link' => ' https://meet.example.test/room-42?pwd=abc ', 'instructions' => "Ask about ICT.\nBring the rubric.", 'additional_notes' => 'HR ONLY: pay talk']);

        $this->assertSame(200, $code, json_encode($json));
        $id = (int) $json['data']['id'];
        $row = $this->row('talent_interview_schedules', $id);
        $this->assertSame(['video', 'https://meet.example.test/room-42?pwd=abc', "Ask about ICT.\nBring the rubric."], [$row->mode, $row->meeting_link, $row->instructions], 'trimmed, whole: a link is no longer cut at 50 characters');
        $this->assertSame('video', $json['data']['mode']);
        $this->assertSame('HR ONLY: pay talk', $row->additional_notes, 'HR\'s own notes are a different field and stay HR\'s');

        // the write-through ran: a row for each person on the panel
        $this->assertSame(2, DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('state', 'active')->count());
    }

    public function test_an_edit_that_does_not_send_them_keeps_them_one_that_sends_them_changes_them_and_an_empty_one_clears_them(): void
    {
        $this->migrate();
        $id = (int) $this->store(['mode' => 'video', 'meeting_link' => 'https://meet.example.test/a', 'instructions' => 'First'])[1]['data']['id'];

        $this->assertSame(200, $this->send($this->controller(), 'update', $this->hr, 'PUT', $this->form(['location' => 'Room 9']), [], (string) $id)[0]);
        $kept = $this->row('talent_interview_schedules', $id);
        $this->assertSame(['video', 'https://meet.example.test/a', 'First', 'Room 9'], [$kept->mode, $kept->meeting_link, $kept->instructions, $kept->location]);

        $this->assertSame(200, $this->send($this->controller(), 'update', $this->hr, 'PUT', $this->form(['mode' => 'phone', 'meeting_link' => 'http://meet.example.test/b', 'instructions' => 'Second']), [], (string) $id)[0]);
        $changed = $this->row('talent_interview_schedules', $id);
        $this->assertSame(['phone', 'http://meet.example.test/b', 'Second'], [$changed->mode, $changed->meeting_link, $changed->instructions]);

        $this->assertSame(200, $this->send($this->controller(), 'customUpdate', $this->hr, 'PUT', $this->form(['id' => $id, 'meeting_link' => '', 'instructions' => '   ', 'mode' => 'in_person']))[0]);
        $cleared = $this->row('talent_interview_schedules', $id);
        $this->assertSame(['in_person', null, null], [$cleared->mode, $cleared->meeting_link, $cleared->instructions], 'sent empty means cleared');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badValues(): array
    {
        return [
            'a mode that is not one of the three' => [['mode' => 'zoom'], 'Choose how the interview is held: in person, by video or by phone.'],
            'a link that is not a web address' => [['meeting_link' => 'ftp://files.example.test/room'], 'The meeting link must be a web address that starts with http:// or https://.'],
            'a script as a link' => [['meeting_link' => 'javascript:alert(1)'], 'The meeting link must be a web address that starts with http:// or https://.'],
            'a link with a space in it' => [['meeting_link' => 'https://meet.example.test/a b'], 'The meeting link must be a web address that starts with http:// or https://.'],
            'a link of 501 characters' => [['meeting_link' => 'https://meet.example.test/' . str_repeat('a', 475)], 'The meeting link can be at most 500 characters.'],
            'instructions of 4001 characters' => [['instructions' => str_repeat('i', 4001)], 'The instructions for the panel can be at most 4000 characters.'],
        ];
    }

    /** @dataProvider badValues */
    #[\PHPUnit\Framework\Attributes\DataProvider('badValues')]
    public function test_a_value_that_is_not_allowed_is_refused_in_plain_words_on_every_host(array $over, string $sentence): void
    {
        foreach ([true, false] as $migrated) {
            if ($migrated) {
                $this->migrate();
            }

            [$code, $json] = $this->store($over);

            $this->assertSame(422, $code, json_encode($json));
            $this->assertSame($sentence, $json['message']);
            $this->assertSame(0, DB::table('talent_interview_schedules')->count());
        }
    }

    public function test_the_place_is_at_most_fifty_characters_because_that_is_what_the_column_holds(): void
    {
        $this->migrate();

        [$code, $json] = $this->store(['location' => str_repeat('p', 51)]);
        $this->assertSame(422, $code);
        $this->assertStringContainsString('50', (string) $json['message']);

        $this->assertSame(200, $this->store(['location' => str_repeat('p', 50)])[0]);
        // and the edits say the same
        $id = (int) DB::table('talent_interview_schedules')->value('id');
        $this->assertSame(422, $this->send($this->controller(), 'update', $this->hr, 'PUT', $this->form(['location' => str_repeat('p', 51)]), [], (string) $id)[0]);
        $this->assertSame(422, $this->send($this->controller(), 'customUpdate', $this->hr, 'PUT', $this->form(['id' => $id, 'location' => str_repeat('p', 51)]))[0]);
    }

    public function test_a_host_that_has_not_run_the_migration_takes_the_form_as_before_and_saves_none_of_the_three(): void
    {
        [$code, $json] = $this->store(['mode' => 'video', 'meeting_link' => 'https://meet.example.test/a', 'instructions' => 'Ask about ICT']);

        $this->assertSame(200, $code, json_encode($json));
        $id = (int) $json['data']['id'];
        $this->assertSame(0, count(array_intersect(['mode', 'meeting_link', 'instructions'], array_keys((array) $this->row('talent_interview_schedules', $id)))));
        $this->assertSame(200, $this->send($this->controller(), 'update', $this->hr, 'PUT', $this->form(['mode' => 'phone']), [], (string) $id)[0]);
        $this->assertSame(200, $this->send($this->controller(), 'customUpdate', $this->hr, 'PUT', $this->form(['id' => $id, 'instructions' => 'x']))[0]);
        $this->assertSame(0, DB::table('talent_interview_schedules')->where('id', '!=', $id)->count());
    }

    public function test_the_interviews_list_says_who_is_on_each_interview_and_where_they_stand(): void
    {
        $this->migrate();
        $id = (int) $this->store()[1]['data']['id'];
        DB::table('talent_interview_schedules')->where('id', $id)->update(['interview_date' => '2020-01-10', 'time' => '09:00', 'duration' => 30]);   // long over
        DB::table('talent_interview_interviewers')->where('interview_id', $id)->where('user_id', $this->recruiter)->update(['state' => 'waived']);

        [$code, $json] = $this->send($this->controller(), 'index', $this->hr, 'GET');

        $this->assertSame(200, $code);
        $row = collect($json['data'])->firstWhere('id', $id);
        $this->assertSame(['Eli Tester', 'Rita Tester'], array_column($row['participants'], 'name'));
        $this->assertSame(['employee', 'employee'], array_column($row['participants'], 'kind'));
        $this->assertSame(['pending', 'waived'], array_column($row['participants'], 'feedback_state'));
        $this->assertSame([true, false], array_column($row['participants'], 'overdue'));
        $this->assertSame(['id', 'name', 'kind', 'feedback_state', 'overdue'], array_keys($row['participants'][0]));
    }

    public function test_the_interviews_list_names_the_candidate_of_each_interview(): void
    {
        // The list used to send only the application's id, so every row of the Interviews tab read "Candidate" (found in a real browser run, 26 Dec 2026).
        $id = (int) $this->store()[1]['data']['id'];
        $other = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $this->job, 'first_name' => 'Kiran', 'middle_name' => 'R', 'last_name' => 'Shah', 'mobile' => '9000000000', 'status' => 'Pending Review', 'sub_institute_id' => self::ORG,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $unnamed = $this->store(['applicant_id' => (string) $other])[1]['data']['id'] ?? null;
        DB::table('talent_job_applications')->where('id', $other)->update(['first_name' => null, 'middle_name' => null, 'last_name' => null]);

        [$code, $json] = $this->send($this->controller(), 'index', $this->hr, 'GET');

        $this->assertSame(200, $code);
        $rows = collect($json['data']);
        $this->assertSame('Meera Joshi', $rows->firstWhere('id', $id)['candidate_name']);
        $this->assertNull($rows->firstWhere('id', (int) $unnamed)['candidate_name'], 'a row with no name stays null and the screen says "Candidate" as it always did');
    }

    public function test_an_older_host_sends_the_list_exactly_as_before_with_no_participants_at_all(): void
    {
        $id = (int) $this->store()[1]['data']['id'];

        [$code, $json] = $this->send($this->controller(), 'index', $this->hr, 'GET');

        $this->assertSame(200, $code);
        $this->assertArrayNotHasKey('participants', collect($json['data'])->firstWhere('id', $id));
    }

    public function test_cancelling_reads_the_start_on_the_organisations_clock_and_keeps_the_people_on_the_roster(): void
    {
        $this->migrate();
        $id = (int) $this->store()[1]['data']['id'];

        [$code, $json] = $this->send($this->controller(), 'cancel', $this->hr, 'POST', ['reason' => 'The candidate withdrew'], [], (string) $id);

        $this->assertSame(200, $code, json_encode($json));
        $this->assertSame('Cancelled', $this->row('talent_interview_schedules', $id)->status);
        $this->assertSame(2, DB::table('talent_interview_interviewers')->where('interview_id', $id)->count(), 'nobody is deleted: a row may carry a scorecard');
    }
}
