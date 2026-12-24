<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\candidate\candidateController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * D7 of the finish run (24 Dec 2026): a read-only filter "consent not recorded" on the recruitment candidate lists, and the count of them in the summary.
 *
 * Consent is the candidate's own yes on the careers form (`talent_candidates.consent_to_retain`, `consent_at`); the 216 candidates that existed before the table did were never asked, and one who
 * ticked nothing looks the same, so the only honest words are "recorded" and "not recorded". Nothing is ever written, defaulted, assumed or sent: this file proves the lists only read.
 *
 * Both lists that show candidates take it: `GET /api/candidate` (the candidate board: each row also carries `consent_status`) and `GET /api/job-applications` (the table: its rows stay exactly as they
 * were, it gains the filter and the summary). The world is the one of the bulk actions (two organisations, real Sanctum tokens, in-memory sqlite, no mail can leave).
 */
class Finish8bConsentFilterTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    /** @var array<string, int> the applications of the world by name */
    private array $apps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        // sqlite has no CONCAT, which the candidate board names people with (MariaDB's behaviour is what the endpoint is written for)
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));

        Schema::table('talent_job_applications', function ($t) {
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->dateTime('applied_date')->nullable();
        });
        Schema::create('talent_candidates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50)->nullable();
            $t->string('email', 255)->nullable();
            $t->boolean('consent_to_retain')->default(0);
            $t->dateTime('consent_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_interview_schedules', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('applicant_id')->nullable();
            $t->unsignedInteger('round_no')->nullable();
            $t->string('interview_date')->nullable();
            $t->string('time')->nullable();
            $t->string('rating')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->string('status')->nullable();
        });
        Schema::create('talent_interview_panel', function ($t) {
            $t->bigIncrements('id');
            $t->string('panel_name')->nullable();
        });

        $this->hr = $this->bwPerson('Hema', 19);

        $consented = $this->candidate(true);
        $silent = $this->candidate(false);
        $otherOrgConsented = $this->candidate(true, self::OTHER_ORG);
        $deletedConsented = $this->candidate(true);
        DB::table('talent_candidates')->where('id', $deletedConsented)->update(['deleted_at' => '2026-12-01 10:00:00']);

        $this->apps = [
            'recorded'        => $this->bwApplication(['candidate_id' => $consented]),
            'silent'          => $this->bwApplication(['candidate_id' => $silent]),
            'silent_again'    => $this->bwApplication(['candidate_id' => $silent]),   // the same person's second application
            'legacy'          => $this->bwApplication(),                               // no candidate row at all (the three legacy ones)
            'foreign'         => $this->bwApplication(['candidate_id' => $otherOrgConsented]),   // damaged data: points at ANOTHER organisation's consenting candidate
            'deleted'         => $this->bwApplication(['candidate_id' => $deletedConsented]),
            'other_org'       => $this->bwApplication([], self::OTHER_ORG),
        ];
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    private function candidate(bool $consent, int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('talent_candidates')->insertGetId([
            'sub_institute_id' => $tenant, 'syear' => '2026', 'email' => 'person' . $n . '@candidates.invalid', 'consent_to_retain' => $consent ? 1 : 0,
            'consent_at' => $consent ? '2026-11-01 09:00:00' : null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @param array<string, mixed> $query @return array{0:int, 1:array<string, mixed>} */
    private function board(array $query = [], ?int $as = null): array
    {
        $request = Request::create('/api/candidate', 'GET', $query + ['type' => 'API', 'token' => $this->bwToken($as ?? $this->hr)]);
        $request->headers->set('Accept', 'application/json');
        $response = app(candidateController::class)->getCandidate($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** @param array<string, mixed> $query @return array{0:int, 1:array<string, mixed>} */
    private function table(array $query = [], ?int $as = null): array
    {
        $request = Request::create('/api/job-applications', 'GET', $query + ['type' => 'API', 'token' => $this->bwToken($as ?? $this->hr), 'sub_institute_id' => self::ORG]);
        $request->headers->set('Accept', 'application/json');
        $response = app(talent_jobapplicationcontroller::class)->index($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** @param array<int, array<string, mixed>> $rows @return list<int> the application ids of a board's rows, ascending */
    private function boardIds(array $rows): array
    {
        $ids = array_map(fn (array $row) => (int) $row['candidate_id'], $rows);   // the board's `candidate_id` IS the application id
        sort($ids);

        return $ids;
    }

    /** @param array<int, array<string, mixed>> $rows @return list<int> */
    private function tableIds(array $rows): array
    {
        $ids = array_map(fn (array $row) => (int) $row['id'], $rows);
        sort($ids);

        return $ids;
    }

    /** @param list<string> $names @return list<int> */
    private function ids(array $names): array
    {
        $ids = array_map(fn (string $name) => $this->apps[$name], $names);
        sort($ids);

        return $ids;
    }

    private const NOT_RECORDED = ['silent', 'silent_again', 'legacy', 'foreign', 'deleted'];

    // ── the candidate board ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_row_of_the_board_says_whether_consent_is_on_file(): void
    {
        [$status, $json] = $this->board();

        $this->assertSame(200, $status);
        $byId = [];
        foreach ($json['data'] as $row) {
            $byId[(int) $row['candidate_id']] = $row['consent_status'];
        }

        $this->assertSame('recorded', $byId[$this->apps['recorded']]);
        foreach (self::NOT_RECORDED as $name) {
            $this->assertSame('not_recorded', $byId[$this->apps[$name]], $name . ': no yes on file (no candidate row, another organisation\'s row and a deleted row are no consent)');
        }
        $this->assertArrayNotHasKey($this->apps['other_org'], $byId, 'another organisation\'s application is not listed');
    }

    public function test_the_filter_keeps_only_the_asked_state_and_without_it_everything_is_listed(): void
    {
        $all = $this->ids(['recorded', ...self::NOT_RECORDED]);

        [, $none] = $this->board();
        [, $blank] = $this->board(['consent' => '']);
        [, $notRecorded] = $this->board(['consent' => 'not_recorded']);
        [, $recorded] = $this->board(['consent' => 'recorded']);

        $this->assertSame($all, $this->boardIds($none['data']));
        $this->assertSame($all, $this->boardIds($blank['data']), 'an empty value is no filter');
        $this->assertSame($this->ids(self::NOT_RECORDED), $this->boardIds($notRecorded['data']));
        $this->assertSame($this->ids(['recorded']), $this->boardIds($recorded['data']));
    }

    public function test_the_summary_counts_the_whole_list_and_does_not_move_with_the_filter(): void
    {
        $expected = ['total' => 6, 'consent_not_recorded_count' => 5, 'consent_recorded_count' => 1, 'consent_not_recorded_people' => 4];

        foreach ([[], ['consent' => 'not_recorded'], ['consent' => 'recorded']] as $query) {
            [, $json] = $this->board($query);
            $this->assertSame($expected, $json['summary'], json_encode($query));
        }

        // "people": the silent candidate's two applications are one person; the legacy, the foreign and the deleted-candidate applications have no usable person row, one each
        [, $json] = $this->board(['consent' => 'not_recorded']);
        $this->assertSame($json['summary']['consent_not_recorded_count'], count($json['data']), 'the count is exactly what the filter returns');
    }

    public function test_a_value_that_is_not_a_filter_is_a_plain_422(): void
    {
        foreach (['yes', 'NOT_RECORDED', 'all', ['not_recorded']] as $value) {
            [$status, $json] = $this->board(['consent' => $value]);

            $this->assertSame(422, $status, json_encode($value));
            $this->assertFalse($json['status']);
            $this->assertStringContainsString('not_recorded', $json['message']);
            $this->assertArrayNotHasKey('data', $json);
        }
    }

    public function test_reading_the_lists_writes_nothing_and_sends_nothing(): void
    {
        $candidates = DB::table('talent_candidates')->orderBy('id')->get()->toJson();
        $applications = DB::table('talent_job_applications')->orderBy('id')->get()->toJson();

        $this->board(['consent' => 'not_recorded']);
        $this->board(['consent' => 'recorded']);
        $this->table(['consent' => 'not_recorded']);
        $this->table();

        $this->assertSame($candidates, DB::table('talent_candidates')->orderBy('id')->get()->toJson(), 'no consent was recorded, defaulted or changed');
        $this->assertSame($applications, DB::table('talent_job_applications')->orderBy('id')->get()->toJson());
        $this->assertSame([], $this->mail->sent, 'nobody is written to');
        $this->assertSame(0, DB::table('talent_candidates')->where('consent_to_retain', 1)->whereNull('consent_at')->count());
    }

    public function test_a_host_without_the_candidates_table_lists_everybody_as_not_recorded_and_does_not_break(): void
    {
        Schema::drop('talent_candidates');

        [$status, $json] = $this->board(['consent' => 'not_recorded']);

        $this->assertSame(200, $status);
        $this->assertSame($this->ids(['recorded', ...self::NOT_RECORDED]), $this->boardIds($json['data']), 'with no table there is no yes anywhere');
        $this->assertSame(0, $json['summary']['consent_recorded_count']);
        $this->assertSame(6, $json['summary']['consent_not_recorded_count']);

        [, $recorded] = $this->board(['consent' => 'recorded']);
        $this->assertSame([], $recorded['data']);
    }

    public function test_the_other_organisations_hr_sees_only_its_own_list(): void
    {
        $otherHr = $this->bwPerson('OtherHr', 19, self::OTHER_ORG);

        [, $json] = $this->board([], $otherHr);

        $this->assertSame([$this->apps['other_org']], $this->boardIds($json['data']));
        $this->assertSame(1, $json['summary']['total']);
        $this->assertSame(0, $json['summary']['consent_recorded_count'], 'this organisation\'s candidate rows never count for the other');
    }

    // ── the applications table ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_applications_table_gets_the_filter_and_the_summary_and_its_rows_stay_exactly_as_they_were(): void
    {
        [$status, $plain] = $this->table();
        $this->assertSame(200, $status);
        $this->assertSame($this->ids(['recorded', ...self::NOT_RECORDED]), $this->tableIds($plain['data']));
        foreach ($plain['data'] as $row) {
            $this->assertArrayNotHasKey('consent_status', $row, 'the rows of this list are pinned as they were');
        }
        $this->assertSame(['total' => 6, 'consent_not_recorded_count' => 5, 'consent_recorded_count' => 1, 'consent_not_recorded_people' => 4], $plain['summary']);
        $this->assertSame(['Pending Review', 'Under Review', 'Shortlisted', 'Assessment', 'Interview Scheduled', 'Offered', 'Hired', 'Rejected', 'Completed'], $plain['options']['statuses'], 'the rest of the answer is as before');

        [, $notRecorded] = $this->table(['consent' => 'not_recorded']);
        [, $recorded] = $this->table(['consent' => 'recorded']);
        $this->assertSame($this->ids(self::NOT_RECORDED), $this->tableIds($notRecorded['data']));
        $this->assertSame($this->ids(['recorded']), $this->tableIds($recorded['data']));
        $this->assertSame($plain['summary'], $notRecorded['summary'], 'the figures do not move with the filter');
        $this->assertSame($plain['summary'], $recorded['summary']);

        [$bad, $json] = $this->table(['consent' => 'maybe']);
        $this->assertSame(422, $bad);
        $this->assertSame(0, $json['status']);
    }
}
