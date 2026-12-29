<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\BulkRecruitingSchema;
use App\Services\Talent\CandidatePack;
use App\Services\Talent\ShortlistVerdict;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE SHORTLIST DECISION (Talent interviewer programme, wave 1, 26 Dec 2026): `ShortlistVerdict::decide()`.
 *
 * What must hold, each proved on the in-memory database with the real audit tables and the real stage mover:
 *   - a decision writes the five columns, a NULL decision clears all five, the same decision again changes nothing and writes nothing;
 *   - ONLY `advance`, and ONLY on an application at the Assessment stage, moves it (to Interview Scheduled, through advanceTo, with its own stage line); `hold` and `decline` never move
 *     anybody and never reject anybody;
 *   - one audit line per change, written with the change, and it says THAT a reason changed and never what it said;
 *   - a missing, deleted or other organisation's application is one answer (not_found) and writes nothing; a host without the columns answers not_ready and writes nothing.
 */
class ShortlistVerdictTest extends TestCase
{
    use BuildsCandidatePackWorld;
    use CreatesEventStore;

    private const REASON = 'REASON-TEXT-MARKER-4d7';

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPackWorld();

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

        $this->hr = $this->hsPerson('Hari', 19);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function decide(int $application, ?string $decision, ?string $reason = null, ?int $actor = null, string $source = 'person', int $tenant = self::HS_T): array
    {
        return app(ShortlistVerdict::class)->decide($application, $tenant, $decision, $reason, $actor ?? $this->hr, $source);
    }

    private function row(int $id): object
    {
        return DB::table('talent_job_applications')->where('id', $id)->first();
    }

    /** @return list<object> the shortlist events, oldest first */
    private function decisionEvents(): array
    {
        return DB::table('g2g_event')->where('type', 'recruitment.shortlist_decided')->orderBy('id')->get()->all();
    }

    /** @return array<string, object> the change rows of an event by field */
    private function changes(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->orderBy('position')->get()->keyBy('field_key')->all();
    }

    // ── a decision, and clearing it ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_decision_writes_the_five_columns_and_the_pack_reads_them_back(): void
    {
        $application = $this->packApplication([], 'Shortlisted');

        $result = $this->decide($application, 'hold', '  Wait for the second test  ');

        $this->assertTrue($result['ok']);
        $this->assertNull($result['code']);
        $this->assertTrue($result['changed']);
        $this->assertFalse($result['moved']);
        $this->assertSame('Shortlisted', $result['stage']);
        $this->assertSame('Hold was recorded. Their stage was not changed.', $result['message']);
        $this->assertSame(['value' => 'hold', 'label' => 'Hold', 'reason' => 'Wait for the second test', 'source' => 'person', 'by' => 'Hari Tester', 'at' => '2026-12-23 10:00:00'], $result['verdict']);

        $row = $this->row($application);
        $this->assertSame('hold', $row->shortlist_verdict);
        $this->assertSame('person', $row->shortlist_source);
        $this->assertSame($this->hr, (int) $row->shortlist_by);
        $this->assertSame('2026-12-23 10:00:00', $row->shortlist_at);
        $this->assertSame('Wait for the second test', $row->shortlist_reason);
        $this->assertSame($this->hr, (int) $row->updated_by);

        $pack = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR, $this->hr);
        $this->assertSame('hold', $pack['verdict']['value']);
        $this->assertSame('Hari Tester', $pack['verdict']['by']);
    }

    public function test_a_person_can_change_a_decision_to_any_other_and_it_is_the_new_one_that_is_stored(): void
    {
        $application = $this->packApplication([], 'Shortlisted');
        $other = $this->hsPerson('Rita', 22);

        $this->decide($application, 'decline', 'Not a fit');
        $result = $this->decide($application, 'hold', 'Second thoughts', $other);

        $this->assertTrue($result['changed']);
        $row = $this->row($application);
        $this->assertSame('hold', $row->shortlist_verdict);
        $this->assertSame($other, (int) $row->shortlist_by, 'the person who decided last');
        $this->assertSame('Second thoughts', $row->shortlist_reason);
        $this->assertSame('Shortlisted', $row->status, 'a change of mind about the decision moves nobody');
    }

    public function test_a_null_decision_clears_all_five_columns_and_the_reason_with_it(): void
    {
        $application = $this->packApplication([], 'Shortlisted');
        $this->decide($application, 'decline', self::REASON);

        $result = $this->decide($application, null, 'a reason that has no decision to belong to');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['changed']);
        $this->assertSame('The decision was cleared. There is no decision yet.', $result['message']);
        $this->assertSame(['value' => null, 'label' => 'No decision yet', 'reason' => null, 'source' => null, 'by' => null, 'at' => null], $result['verdict']);
        $row = $this->row($application);
        foreach (ShortlistVerdict::COLUMNS as $column) {
            $this->assertNull($row->{$column}, $column . ' is cleared');
        }
    }

    public function test_saying_the_same_thing_again_changes_nothing_and_writes_no_second_line(): void
    {
        $application = $this->packApplication([], 'Shortlisted');
        $other = $this->hsPerson('Rita', 22);
        $this->decide($application, 'hold', 'Wait');
        $first = $this->row($application);

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-24 12:00:00', 'UTC'));
        $again = $this->decide($application, 'hold', 'Wait', $other);

        $this->assertTrue($again['ok']);
        $this->assertFalse($again['changed']);
        $this->assertSame('Hold is already recorded.', $again['message']);
        $this->assertSame($first->shortlist_by, $this->row($application)->shortlist_by, 'the person who decided first is still the one on record');
        $this->assertSame($first->shortlist_at, $this->row($application)->shortlist_at);
        $this->assertCount(1, $this->decisionEvents());

        $cleared = $this->decide($this->packApplication([], 'Shortlisted'), null);
        $this->assertFalse($cleared['changed'], 'there was no decision to clear');
        $this->assertSame('There was no decision to clear.', $cleared['message']);
        $this->assertCount(1, $this->decisionEvents(), 'and clearing nothing writes nothing');
    }

    // ── what moves the application, and what never does ──────────────────────────────────────────────────────────────────────────

    public function test_advance_moves_an_application_waiting_at_assessment_to_interview_scheduled_and_the_move_has_its_own_line(): void
    {
        $application = $this->packApplication([], 'Assessment');

        $result = $this->decide($application, 'advance', 'Passed with distinction');

        $this->assertTrue($result['moved']);
        $this->assertSame('Interview Scheduled', $result['stage']);
        $this->assertSame('Move to interview was recorded and the candidate moved to Interview Scheduled.', $result['message']);
        $this->assertSame('Interview Scheduled', $this->row($application)->status);
        $this->assertSame('advance', $this->row($application)->shortlist_verdict);

        $this->assertSame(1, DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->where('entity_id', $application)->count(), 'advanceTo recorded the stage change; nothing else did');
        $payload = json_decode((string) DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->value('payload'), true);
        $this->assertSame('Assessment', $payload['with']['from_stage'] ?? null);
        $this->assertSame('Interview Scheduled', $payload['with']['to_stage'] ?? null);
    }

    public function test_advance_leaves_every_other_stage_where_it_is(): void
    {
        foreach (['Pending Review', 'Under Review', 'Shortlisted', 'Interview Scheduled', 'Offered', 'Hired', 'Completed', 'Rejected'] as $status) {
            $application = $this->packApplication([], $status);

            $result = $this->decide($application, 'advance');

            $this->assertTrue($result['ok'], $status);
            $this->assertFalse($result['moved'], $status);
            $this->assertSame($status, $this->row($application)->status, $status . ': not moved, not rejected, not pulled back');
            $this->assertSame('advance', $this->row($application)->shortlist_verdict, $status . ': the decision is still recorded');
        }

        $this->assertSame(0, DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->count());
    }

    public function test_hold_and_decline_never_move_an_application_and_never_reject_anybody(): void
    {
        foreach (['hold', 'decline'] as $decision) {
            foreach (['Assessment', 'Shortlisted', 'Interview Scheduled'] as $status) {
                $application = $this->packApplication([], $status);

                $result = $this->decide($application, $decision, 'whatever the reason');

                $this->assertTrue($result['ok']);
                $this->assertFalse($result['moved'], $decision . ' at ' . $status);
                $this->assertSame($status, $this->row($application)->status, $decision . ' at ' . $status . ': the board place is untouched (Reject stays a button on the board)');
            }
        }

        $this->assertSame(0, DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->count());
        $this->assertSame(0, DB::table('talent_job_applications')->where('status', 'Rejected')->count());
    }

    public function test_clearing_a_decision_never_moves_an_application_back(): void
    {
        $application = $this->packApplication([], 'Assessment');
        $this->decide($application, 'advance');
        $this->assertSame('Interview Scheduled', $this->row($application)->status);

        $this->decide($application, null);

        $this->assertSame('Interview Scheduled', $this->row($application)->status, 'the stage mover only goes forward and nothing undoes it');
        $this->assertNull($this->row($application)->shortlist_verdict);
    }

    public function test_advance_again_on_an_application_put_back_in_assessment_moves_it_though_the_decision_did_not_change(): void
    {
        $application = $this->packApplication([], 'Assessment');
        $this->decide($application, 'advance');
        DB::table('talent_job_applications')->where('id', $application)->update(['status' => 'Assessment']);   // somebody dragged the card back

        $again = $this->decide($application, 'advance');

        $this->assertFalse($again['changed']);
        $this->assertTrue($again['moved'], 'the person asked for it again: the stage follows');
        $this->assertSame('Interview Scheduled', $this->row($application)->status);
    }

    // ── the audit line ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_line_per_change_with_the_words_of_the_decision_and_never_the_reason(): void
    {
        $application = $this->packApplication(['first_name' => 'Meera', 'last_name' => 'Shah'], 'Shortlisted');

        $this->decide($application, 'hold', self::REASON);
        $this->decide($application, 'decline', 'A different ' . self::REASON);

        $events = $this->decisionEvents();
        $this->assertCount(2, $events);

        $first = $events[0];
        $this->assertSame('recruitment', $first->module);
        $this->assertSame('Applications', $first->sub_module);
        $this->assertSame('business', $first->tier);
        $this->assertSame('job_application', $first->entity_type);
        $this->assertSame($application, (int) $first->entity_id);
        $this->assertSame(self::HS_T, (int) $first->sub_institute_id);
        $this->assertSame($this->hr, (int) $first->actor_id);
        $this->assertSame('success', $first->outcome);
        $this->assertSame('Hari Tester recorded the shortlist decision for Meera Shah', $first->summary);

        $changes = $this->changes((int) $first->id);
        $this->assertSame(['shortlist_verdict', 'shortlist_reason'], array_keys($changes));
        $this->assertNull($changes['shortlist_verdict']->old_display, 'there was no decision before');
        $this->assertSame('Hold', $changes['shortlist_verdict']->new_display);
        $this->assertSame('added', $changes['shortlist_reason']->change_kind);
        $this->assertNull($changes['shortlist_reason']->new_raw, 'THAT a reason was given, never what it said');
        $this->assertNull($changes['shortlist_reason']->new_display);

        $second = $this->changes((int) $events[1]->id);
        $this->assertSame('Hold', $second['shortlist_verdict']->old_display);
        $this->assertSame('Do not move forward', $second['shortlist_verdict']->new_display);
        $this->assertSame('changed', $second['shortlist_reason']->change_kind);
        $this->assertSame('user', $first->actor_kind);

        // the reason is a judgement about a person: the log says THAT it changed
        $stored = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        $this->assertStringNotContainsString(self::REASON, $stored);
        $this->assertStringContainsString('Reason', $stored);
    }

    public function test_an_advance_that_moved_the_candidate_says_so_in_its_line(): void
    {
        $application = $this->packApplication([], 'Assessment');

        $this->decide($application, 'advance');

        $payload = json_decode((string) $this->decisionEvents()[0]->payload, true);
        $this->assertSame('Interview Scheduled', $payload['with']['stage'] ?? null);
        $this->assertSame('person', $payload['with']['source'] ?? null);
    }

    public function test_the_rule_may_only_advance_and_is_recorded_as_the_system_not_as_a_person(): void
    {
        $application = $this->packApplication([], 'Assessment');

        $refused = $this->decide($application, 'hold', null, 0, 'rule');
        $this->assertFalse($refused['ok']);
        $this->assertSame('invalid', $refused['code']);

        $result = $this->decide($application, 'advance', null, 0, 'rule');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['moved']);
        $row = $this->row($application);
        $this->assertSame('rule', $row->shortlist_source);
        $this->assertNull($row->shortlist_by, 'no person decided');
        $event = $this->decisionEvents()[0];
        $this->assertNull($event->actor_id);
        $this->assertSame('workflow', $event->actor_kind);
        $this->assertNull($result['verdict']['by']);
    }

    // ── what is refused ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_word_that_is_not_a_decision_a_long_reason_and_an_unknown_source_are_refused_and_write_nothing(): void
    {
        $application = $this->packApplication([], 'Assessment');

        foreach (['maybe', '', 'shortlisted', 'reject'] as $word) {
            $result = $this->decide($application, $word);
            $this->assertFalse($result['ok'], '"' . $word . '"');
            $this->assertSame('invalid', $result['code']);
        }

        $long = $this->decide($application, 'hold', str_repeat('x', 501));
        $this->assertSame('invalid', $long['code']);
        $this->assertSame('The reason can be at most 500 characters.', $long['message']);

        $exactly = $this->decide($application, 'hold', str_repeat('y', 500));
        $this->assertTrue($exactly['ok'], '500 characters is the limit and fits');

        $this->assertSame('invalid', $this->decide($application, 'advance', null, null, 'robot')['code']);
        $this->assertSame('Assessment', $this->row($application)->status);
        $this->assertCount(1, $this->decisionEvents(), 'only the one that fitted');
    }

    public function test_a_decision_is_always_with_the_right_case_and_spaces_tolerated(): void
    {
        $application = $this->packApplication([], 'Shortlisted');

        $this->assertTrue($this->decide($application, '  HOLD ')['ok']);
        $this->assertSame('hold', $this->row($application)->shortlist_verdict);
    }

    public function test_a_missing_deleted_or_other_organisations_application_is_one_answer_and_writes_nothing(): void
    {
        $mine = $this->packApplication([], 'Assessment');
        $theirs = $this->packApplication([], 'Assessment', self::HS_T2);
        $gone = $this->packApplication([], 'Assessment');
        DB::table('talent_job_applications')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);

        $answers = [
            $this->decide(987654, 'advance'),
            $this->decide($theirs, 'advance'),
            $this->decide($mine, 'advance', null, null, 'person', self::HS_T2),
            $this->decide($gone, 'advance'),
        ];

        foreach ($answers as $answer) {
            $this->assertFalse($answer['ok']);
            $this->assertSame('not_found', $answer['code']);
            $this->assertSame('Application not found.', $answer['message']);
        }

        $this->assertNull($this->row($theirs)->shortlist_verdict);
        $this->assertSame('Assessment', $this->row($theirs)->status);
        $this->assertNull($this->row($mine)->shortlist_verdict);
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_host_without_the_columns_says_so_plainly_and_writes_nothing(): void
    {
        $application = $this->packApplication([], 'Assessment');
        (require base_path('database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php'))->down();

        $result = $this->decide($application, 'advance');

        $this->assertFalse($result['ok']);
        $this->assertSame('not_ready', $result['code']);
        $this->assertSame(BulkRecruitingSchema::NOT_READY_MESSAGE, $result['message']);
        $this->assertSame('This needs a database update that has not been applied yet.', $result['message']);
        $this->assertSame('Assessment', $this->row($application)->status, 'nothing moved');
        $this->assertSame(0, DB::table('g2g_event')->count());
        $this->assertFalse(ShortlistVerdict::available());
    }

    public function test_the_words_are_the_contracts_words_and_nobody_is_told_with_an_exclamation_mark(): void
    {
        $this->assertSame(['advance' => 'Move to interview', 'hold' => 'Hold', 'decline' => 'Do not move forward'], ShortlistVerdict::LABELS);
        $this->assertSame('No decision yet', ShortlistVerdict::PENDING_LABEL);
        $this->assertSame('No decision yet', ShortlistVerdict::label(null));
        $this->assertSame('No decision yet', ShortlistVerdict::label('shortlisted'));

        foreach ([['advance', true], ['advance', false], ['hold', true], [null, true], [null, false]] as [$decision]) {
            $application = $this->packApplication([], 'Assessment');
            $message = $this->decide($application, $decision)['message'];
            $this->assertStringNotContainsString('!', $message);
        }
    }
}
