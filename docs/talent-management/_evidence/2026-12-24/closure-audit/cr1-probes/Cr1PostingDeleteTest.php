<?php

namespace Cr1Probes;

use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Services\TalentAcquisitionService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * CR1-2: after the (now working) delete of a requisition, readers that do not filter `deleted_at` still count it.
 * CR1-3: the "has hires" test is read BEFORE the transaction and not locked: a candidate who accepts in between is hired behind a deleted requisition.
 *
 * Run: php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage      (from D:\dev\push-review-be)
 */
class Cr1PostingDeleteTest extends TestCase
{
    use BuildsClosureBe1World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function destroy(?int $person, int $posting): array
    {
        return $this->send(app(talent_jobpostingcontroller::class), 'destroy', $person, 'DELETE', [], [], (string) $posting);
    }

    public function test_cr1_2_the_talent_acquisition_kpis_still_count_a_requisition_that_was_deleted(): void
    {
        $job = $this->posting(['title' => 'Accountant', 'status' => 'active', 'deadline' => '2030-01-01']);
        $application = $this->application($job, 'Pending Review');
        $other = $this->posting(['title' => 'Analyst', 'status' => 'active', 'deadline' => '2030-01-01']);
        $this->application($other, 'Rejected');

        $before = app(TalentAcquisitionService::class)->getKpiMetrics(self::ORG);
        [$status, $json] = $this->destroy($this->hr, $job);
        $after = app(TalentAcquisitionService::class)->getKpiMetrics(self::ORG);

        fwrite(STDERR, "\n[CR1-2] delete answered $status " . json_encode($json) . "\n[CR1-2] KPIs before: " . json_encode($before) . "\n[CR1-2] KPIs after : " . json_encode($after) . "\n");
        fwrite(STDERR, '[CR1-2] posting deleted_at=' . var_export($this->row('talent_job_postings', $job)->deleted_at, true) . ' application deleted_at=' . var_export($this->row('talent_job_applications', $application)->deleted_at, true) . "\n");

        $this->assertSame(200, $status);
        // What a person expects after deleting one of two open requisitions: one open position and one candidate left.
        $this->assertSame(1, $after['open_positions'], 'the deleted requisition is still counted as an open position');
    }

    /**
     * CR1-2 (the visible half): the Requisitions tab of the Recruitment centre reads POST /talent-acquisition/requisitions
     * (CandidateDropoffController::getRequisitions), which asks for the organisation and a status and never for deleted_at.
     */
    public function test_cr1_2_the_requisitions_list_still_shows_a_requisition_that_was_deleted(): void
    {
        // MySQL's DATEDIFF and CURDATE, which the list's own SQL uses (the same trick BE-1's world plays for CONCAT_WS)
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CURDATE', fn () => date('Y-m-d'), 0);
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) floor((strtotime((string) $a) - strtotime(substr((string) $b, 0, 10))) / 86400), 2);

        $job = $this->posting(['title' => 'Accountant', 'status' => 'Active']);
        $this->application($job, 'Pending Review');
        $other = $this->posting(['title' => 'Analyst', 'status' => 'Active']);

        $list = fn () => $this->send(app(\App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController::class), 'getRequisitions', $this->hr, 'POST', ['page' => 1, 'limit' => 50]);

        [$beforeStatus, $before] = $list();
        [$deleteStatus] = $this->destroy($this->hr, $job);
        [$afterStatus, $after] = $list();

        $titles = fn (array $body) => array_map(fn ($r) => $r['title'], (array) ($body['data'] ?? $body['records'] ?? $body['requisitions'] ?? []));
        fwrite(STDERR, "\n[CR1-2b] list before delete (HTTP $beforeStatus): " . json_encode($titles($before))
            . "\n[CR1-2b] delete answered $deleteStatus"
            . "\n[CR1-2b] list after delete (HTTP $afterStatus): " . json_encode($titles($after))
            . "\n[CR1-2b] keys of the answer: " . json_encode(array_keys($after)) . "\n");

        $this->assertSame(200, $deleteStatus);
        $this->assertNotContains('Accountant', $titles($after), 'the deleted requisition is still listed');
    }

    public function test_cr1_3_a_candidate_who_accepts_between_the_hires_check_and_the_claim_is_hired_behind_a_deleted_requisition(): void
    {
        $job = $this->posting(['title' => 'Accountant', 'status' => 'active']);
        $application = $this->application($job, 'Offered');
        $offer = $this->offer($job, $application, 'sent');
        $fired = false;

        // The candidate's acceptance lands right after the "has this requisition hired anybody?" reads and just before the delete's own first write (the claim of the posting row).
        // Written straight to the connection, the way BE-1's own race test does it.
        DB::beforeExecuting(function (string $query) use ($offer, $application, &$fired) {
            if (!$fired && str_starts_with($query, 'update "talent_job_postings"')) {
                $fired = true;
                DB::connection()->getPdo()->exec(
                    "insert into talent_offer_acceptances (sub_institute_id, offer_id, application_id, decision, accepted_employee_id) values (" . self::ORG . ", $offer, $application, 'accepted', 700)"
                );
                DB::connection()->getPdo()->exec("update talent_job_applications set status = 'Hired' where id = $application");
            }
        });

        [$status, $json] = $this->destroy($this->hr, $job);

        fwrite(STDERR, "\n[CR1-3] delete answered $status " . json_encode($json) . "\n");
        fwrite(STDERR, '[CR1-3] posting deleted_at=' . var_export($this->row('talent_job_postings', $job)->deleted_at, true)
            . ' application status=' . $this->statusOf('talent_job_applications', $application) . ' deleted_at=' . var_export($this->row('talent_job_applications', $application)->deleted_at, true)
            . ' offer status=' . $this->statusOf('talent_offers', $offer)
            . ' accepted answers=' . DB::table('talent_offer_acceptances')->where('decision', 'accepted')->count() . "\n");

        $this->assertTrue($fired, 'the race was staged');
        // The rule the delete claims: a requisition that has hired somebody is never deleted.
        $this->assertSame(422, $status, 'the delete should have been refused: somebody accepted before it wrote anything');
    }
}
