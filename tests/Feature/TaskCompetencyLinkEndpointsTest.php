<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TaskManagement\TaskCompetencyLinkController;
use App\Services\Competency\TaskEvidenceRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C (7 Dec 2026): the endpoints on the task form that link a task to competencies (several, each with an optional level of 1 to 4) and copy the duty's competencies - through the
 * REAL controller with REAL Sanctum tokens. Every save is read back from the table AND through the list endpoint.
 *
 * The identities: 28 administrator, 29 reporting manager, 31 HR manager, 40 the assignee, 41 the assigner (and creator), 42 an outsider, all in organisation ET; 901 an administrator of EO.
 * Who may read: the assignee, the assigner, the creator and the elevated roles. Who may WRITE: the assigner, the creator and the elevated roles - never the assignee, because the link decides
 * what counts as evidence of them.
 *
 * Which KIND of check: feature tests, the controller called directly. The route middleware (`task.permission:task.update`) is the lead's to add and test (REQUESTS in HANDOFF).
 */
class TaskCompetencyLinkEndpointsTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsTaskEvidenceWorld;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildLmsIdentity();
        $this->buildTaskWorld();
        $this->buildTaskIdentities();
        $this->evCompetency(5, 'Report writing', [1, 1]);
        $this->evCompetency(6, 'Planning', [1]);
        $this->evCompetency(7, 'Retired skill', [1], self::ET, \App\Support\Competency\CompetencyArchive::MARKER);
        $this->evCompetency(55, 'Elsewhere', [1], self::EO);
        foreach ([28, 29, 31, 40, 41, 42, 901] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
        $this->tkTask(101, 40, self::ET, 'IN-PROGRESS');   // assigned to 40 by 41
    }

    private function req(int $as, string $method, string $uri, array $params = []): Request
    {
        $request = Request::create($uri, $method, array_merge(['syear' => '2026'], $params));
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$as]);

        return $request;
    }

    private function controller(): TaskCompetencyLinkController
    {
        return app(TaskCompetencyLinkController::class);
    }

    private function show(int $as, int $task = 101): array
    {
        $response = $this->controller()->index($this->req($as, 'GET', '/x'), $task);

        return ['code' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    private function save(int $as, array $competencies, int $task = 101): array
    {
        $response = $this->controller()->save($this->req($as, 'PUT', '/x', ['competencies' => $competencies]), $task);

        return ['code' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)];
    }

    private function activeLinks(int $task = 101, int $tenant = self::ET): array
    {
        return DB::table('task_competency_link')->where('sub_institute_id', $tenant)->where('task_id', $task)->whereNull('deleted_at')->orderBy('competency_id')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->competency_id => $r->level === null ? null : (int) $r->level])->all();
    }

    public function test_the_assigner_links_two_competencies_and_the_list_reads_them_back_with_names(): void
    {
        $answer = $this->save(41, [['competency_id' => 5, 'level' => 3], ['competency_id' => 6, 'level' => null]]);

        $this->assertSame(200, $answer['code']);
        $this->assertSame([5 => 3, 6 => null], $this->activeLinks(), 'the rows are there');
        $this->assertSame('manual', DB::table('task_competency_link')->where('competency_id', 5)->value('origin'));
        $this->assertSame(41, (int) DB::table('task_competency_link')->where('competency_id', 5)->value('created_by'), 'who linked it comes from the token');

        $list = $this->show(41);
        $this->assertSame(200, $list['code']);
        $names = array_column($list['body']['data']['links'], 'name', 'competency_id');
        $this->assertSame([5 => 'Report writing', 6 => 'Planning'], $names);
        $this->assertSame(3, $list['body']['data']['links'][0]['level']);
        $this->assertNull($list['body']['data']['links'][1]['level']);
        $this->assertTrue($list['body']['data']['can_edit']);
        $this->assertSame(4, $list['body']['data']['max_level']);
    }

    public function test_the_picker_offers_this_organisations_usable_competencies_not_yet_linked_and_only_to_people_who_can_edit(): void
    {
        $this->tkLink(101, 6, 2);

        $mine = $this->show(41)['body']['data']['available'];

        $this->assertSame([5], array_column($mine, 'id'), 'not 6 (linked), not 7 (archived), not 55 (another organisation)');
        $this->assertSame('Report writing', $mine[0]['name']);
        $this->assertSame([], $this->show(40)['body']['data']['available'], 'the assignee only reads');
    }

    public function test_saving_is_a_sync_what_is_not_sent_back_is_removed_softly_and_kept_on_file(): void
    {
        $this->save(41, [['competency_id' => 5, 'level' => 3], ['competency_id' => 6, 'level' => 2]]);

        $answer = $this->save(41, [['competency_id' => 5, 'level' => 4]]);

        $this->assertSame(200, $answer['code']);
        $this->assertSame([5 => 4], $this->activeLinks(), 'level changed, the other one removed');
        $this->assertSame(2, DB::table('task_competency_link')->where('task_id', 101)->count(), 'the removed row is kept, not deleted');
        $this->assertNotNull(DB::table('task_competency_link')->where('competency_id', 6)->value('deleted_at'));

        // sending the removed one back puts it back as a person's own link
        $this->save(41, [['competency_id' => 5, 'level' => 4], ['competency_id' => 6, 'level' => 1]]);
        $this->assertSame([5 => 4, 6 => 1], $this->activeLinks());
        $this->assertSame(2, DB::table('task_competency_link')->where('task_id', 101)->count(), 'one row per task and competency');
    }

    public function test_a_level_of_five_or_zero_or_text_is_refused_and_nothing_is_written(): void
    {
        foreach ([5, 0, 'high', 2.5] as $bad) {
            $answer = $this->save(41, [['competency_id' => 6, 'level' => 2], ['competency_id' => 5, 'level' => $bad]]);

            $this->assertSame(422, $answer['code'], 'level ' . json_encode($bad));
            $this->assertSame([], $this->activeLinks(), 'all or nothing: the good row was not saved either');
        }
        $this->assertStringContainsString('Level 5', $this->save(41, [['competency_id' => 5, 'level' => 5]])['body']['message']);
    }

    public function test_a_competency_of_another_organisation_or_an_unknown_or_an_archived_one_is_refused(): void
    {
        $this->assertSame(422, $this->save(41, [['competency_id' => 55, 'level' => 3]])['code'], 'another organisation\'s competency');
        $this->assertSame(422, $this->save(41, [['competency_id' => 999, 'level' => 3]])['code'], 'unknown');
        $archived = $this->save(41, [['competency_id' => 7, 'level' => 3]]);
        $this->assertSame(422, $archived['code'], 'archived');
        $this->assertStringContainsString('archived', $archived['body']['message']);
        $this->assertSame([], $this->activeLinks());
    }

    public function test_an_existing_link_to_a_competency_archived_since_survives_a_save_that_did_not_touch_it(): void
    {
        $this->tkLink(101, 7, 2);

        $answer = $this->save(41, [['competency_id' => 7, 'level' => 2], ['competency_id' => 5, 'level' => 3]]);

        $this->assertSame(200, $answer['code']);
        $this->assertSame([5 => 3, 7 => 2], $this->activeLinks());
    }

    public function test_who_may_read_and_who_may_write(): void
    {
        $this->tkLink(101, 5, 3);

        // read: the assignee, the assigner and the elevated roles; not an outsider
        foreach ([40, 41, 28, 29, 31] as $reader) {
            $this->assertSame(200, $this->show($reader)['code'], 'reader ' . $reader);
        }
        $this->assertSame(403, $this->show(42)['code']);
        $this->assertFalse($this->show(40)['body']['data']['can_edit'], 'the assignee sees but cannot edit');
        $this->assertTrue($this->show(29)['body']['data']['can_edit']);

        // write: the assigner and the elevated roles; never the assignee, never an outsider
        $this->assertSame(403, $this->save(40, [['competency_id' => 6, 'level' => 4]])['code'], 'the assignee cannot choose what counts as evidence of themselves');
        $this->assertSame(403, $this->save(42, [['competency_id' => 6, 'level' => 4]])['code']);
        $this->assertSame([5 => 3], $this->activeLinks(), 'nothing changed');
        foreach ([29, 31, 28] as $writer) {
            $this->assertSame(200, $this->save($writer, [['competency_id' => 5, 'level' => 3]])['code'], 'writer ' . $writer);
        }
    }

    public function test_another_organisations_task_id_is_a_404_and_its_administrator_is_a_404_here(): void
    {
        $this->tkTask(201, 902, self::EO, 'IN-PROGRESS');

        $this->assertSame(404, $this->show(28, 201)['code'], 'my administrator asking for their task');
        $this->assertSame(404, $this->save(28, [['competency_id' => 5, 'level' => 3]], 201)['code']);
        $this->assertSame(404, $this->show(901, 101)['code'], 'their administrator asking for mine');
        $this->assertSame(404, $this->save(901, [['competency_id' => 55, 'level' => 3]], 101)['code']);
        $this->assertSame(0, DB::table('task_competency_link')->count());
    }

    public function test_a_missing_token_is_asked_to_sign_in_and_a_missing_syear_is_refused(): void
    {
        $this->assertSame(401, $this->controller()->index(Request::create('/x', 'GET', ['syear' => '2026']), 101)->getStatusCode());
        $this->assertSame(422, $this->controller()->index(tap(Request::create('/x', 'GET'), fn ($r) => $r->headers->set('Authorization', 'Bearer ' . $this->tokens[41])), 101)->getStatusCode());
    }

    public function test_linking_a_task_that_is_already_completed_and_approved_records_its_evidence_and_unlinking_withdraws_it(): void
    {
        $this->tkTask(102, 40, self::ET, 'COMPLETED');
        $this->tkApprovalEvent(102, 40, 29, 'task.approved', '2026-12-05 10:00:00');

        $this->save(41, [['competency_id' => 5, 'level' => 3]], 102);

        $row = $this->tkEvidence(40)->first();
        $this->assertNotNull($row, 'the task finished before it was linked, and the link brings its evidence in');
        $this->assertSame('verified', $row->verification);
        $this->assertSame(29, (int) $row->verified_by, 'verified by the approver of the approval event');

        $this->save(41, [], 102);
        $this->assertSame('withdrawn', $this->tkEvidence(40)->first()->verification, 'taking the link off withdraws the evidence; the row is kept');
    }

    public function test_a_failure_of_the_evidence_recorder_does_not_stop_a_link_being_saved(): void
    {
        $this->mock(TaskEvidenceRecorder::class, function ($mock) {
            $mock->shouldReceive('afterLinksChanged')->andThrow(new \RuntimeException('evidence store down'));
        });

        $this->assertSame(200, $this->save(41, [['competency_id' => 5, 'level' => 3]])['code']);
        $this->assertSame([5 => 3], $this->activeLinks());
    }

    /* ── the duty ──────────────────────────────────────────────────────────── */

    private function duty(int $id, int $tenant = self::ET, ?int $catalogue = null): void
    {
        DB::table('s_user_jobrole_task')->insert(['id' => $id, 'jobrole' => 'Analyst', 'task' => 'Write the monthly report', 'sub_institute_id' => $tenant, 'catalogue_task_id' => $catalogue]);
    }

    private function dutyMap(int $competency, ?int $own = null, ?int $catalogue = null, int $tenant = self::ET): void
    {
        DB::table('jobrole_task_competency_map')->insert(['sub_institute_id' => $tenant, 'user_jobrole_task_id' => $own, 'jobrole_task_id' => $catalogue, 'competency_id' => $competency]);
    }

    public function test_the_duty_copy_adds_the_duty_competencies_with_origin_duty_and_no_level_and_is_idempotent(): void
    {
        $this->duty(900);
        $this->dutyMap(5, 900);
        $this->dutyMap(6, 900);
        DB::table('task')->where('id', 101)->update(['jobrole_task_id' => 900]);

        $list = $this->show(41);
        $this->assertEqualsCanonicalizing([5, 6], array_column($list['body']['data']['suggestions'], 'competency_id'), 'offered (by name), not yet linked');

        $response = $this->controller()->fromDuty($this->req(41, 'POST', '/x'), 101);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([5 => null, 6 => null], $this->activeLinks());
        $this->assertSame(['duty', 'duty'], DB::table('task_competency_link')->orderBy('competency_id')->pluck('origin')->all());
        $this->assertSame([], $this->show(41)['body']['data']['suggestions']);

        $this->controller()->fromDuty($this->req(41, 'POST', '/x'), 101);
        $this->assertSame(2, DB::table('task_competency_link')->count(), 'a second copy adds nothing');
    }

    public function test_the_duty_copy_never_resurrects_a_link_somebody_removed_nor_changes_a_level(): void
    {
        $this->duty(900);
        $this->dutyMap(5, 900);
        $this->dutyMap(6, 900);
        DB::table('task')->where('id', 101)->update(['jobrole_task_id' => 900]);
        $this->tkLink(101, 5, 4, self::ET, 'manual');                          // a person's own link at level 4
        $this->tkLink(101, 6, null, self::ET, 'duty', '2026-12-02 09:00:00');  // removed on purpose

        $this->controller()->fromDuty($this->req(41, 'POST', '/x'), 101);

        $this->assertSame([5 => 4], $this->activeLinks(), 'level 4 kept, the removed link stays removed');
        $this->assertSame([], $this->show(41)['body']['data']['suggestions'], 'a removed link is not offered again either');
    }

    public function test_a_duty_bridged_to_the_catalogue_uses_the_catalogue_mapping_of_this_organisation_only(): void
    {
        $this->duty(900, self::ET, 5000);
        $this->dutyMap(6, null, 5000);                       // keyed on the catalogue task, this organisation
        $this->dutyMap(55, null, 5000, self::EO);            // the SAME catalogue key in another organisation
        DB::table('task')->where('id', 101)->update(['jobrole_task_id' => 900]);

        $this->controller()->fromDuty($this->req(41, 'POST', '/x'), 101);

        $this->assertSame([6 => null], $this->activeLinks());
        $this->assertSame(0, DB::table('task_competency_link')->where('sub_institute_id', self::EO)->count());
    }

    public function test_a_task_whose_duty_id_is_only_another_organisations_duty_gets_nothing(): void
    {
        // the two task id spaces: 901 exists as a duty of the OTHER organisation only
        $this->duty(901, self::EO);
        $this->dutyMap(55, 901, null, self::EO);
        DB::table('task')->where('id', 101)->update(['jobrole_task_id' => 901]);

        $this->controller()->fromDuty($this->req(41, 'POST', '/x'), 101);

        $this->assertSame([], $this->activeLinks());
        $this->assertSame(0, DB::table('task_competency_link')->count());
    }

    public function test_the_duty_copy_is_for_the_assigner_and_elevated_roles_only(): void
    {
        $this->duty(900);
        $this->dutyMap(5, 900);
        DB::table('task')->where('id', 101)->update(['jobrole_task_id' => 900]);

        $this->assertSame(403, $this->controller()->fromDuty($this->req(40, 'POST', '/x'), 101)->getStatusCode());
        $this->assertSame(403, $this->controller()->fromDuty($this->req(42, 'POST', '/x'), 101)->getStatusCode());
        $this->assertSame(404, $this->controller()->fromDuty($this->req(901, 'POST', '/x'), 101)->getStatusCode());
        $this->assertSame(0, DB::table('task_competency_link')->count());
    }
}
