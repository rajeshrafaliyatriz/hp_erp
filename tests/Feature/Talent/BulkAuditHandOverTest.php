<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * What the three bulk routes tell the Audit log (23 Dec 2026, typed events of the Talent routes).
 *
 * The floor writes who did it and when, by itself; how many candidates, which recruiter and the subject line of an e-mail are facts only the controller knows, so it hands them over
 * with the request attribute `audit.floor.with` (`detail` is the phrase the catalogue sentences read). The floor's own side (the sentence, what is stored, the replay that writes nothing)
 * is pinned in tests/Unit/Audit/AuditTalentNewRoutesTest. What is pinned HERE is the controller's side: the phrase, the numbers, and above all what is NEVER handed over: a candidate,
 * a recipient, an address, a tag's name, the text of a message. The controller methods are the real ones, with real tokens, on in-memory sqlite; nothing can send a real mail
 * (see BuildsBulkRecruitingWorld).
 */
class BulkAuditHandOverTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    private int $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        $this->hr = $this->bwPerson('Hema', 19);
        $this->alice = $this->bwPerson('Alice', 22);
        $this->bwMember($this->alice, 'Recruiter');
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    private function handed(): string
    {
        return json_encode($this->bwHandedToAudit());
    }

    // ── the recruiter ──────────────────────────────────────────────────────────

    public function test_assigning_a_recruiter_hands_over_how_many_candidates_and_the_recruiters_name_and_nothing_else(): void
    {
        $a = $this->bwApplication(['first_name' => 'Asha', 'email' => 'asha@candidates.invalid']);
        $b = $this->bwApplication(['first_name' => 'Bina', 'email' => 'bina@candidates.invalid']);

        [$status] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a, $b], 'recruiter_id' => $this->alice]);

        $this->assertSame(200, $status);
        $handed = $this->bwHandedToAudit();
        $this->assertSame('(recruiter Alice Tester: 2 candidates)', $handed['detail']);
        $this->assertSame(['detail' => '(recruiter Alice Tester: 2 candidates)', 'candidates' => 2, 'skipped' => 0], $handed);
        $this->assertStringNotContainsString('Asha', $this->handed());
        $this->assertStringNotContainsString('candidates.invalid', $this->handed());
    }

    public function test_one_candidate_is_said_in_the_singular(): void
    {
        $a = $this->bwApplication();

        $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $this->alice]);

        $this->assertSame('(recruiter Alice Tester: 1 candidate)', $this->bwHandedToAudit()['detail']);
    }

    public function test_removing_the_recruiter_says_so_and_names_nobody(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();

        $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a, $b], 'recruiter_id' => null]);

        $this->assertSame('(recruiter removed: 2 candidates)', $this->bwHandedToAudit()['detail']);
        $this->assertStringNotContainsString('Alice', $this->handed());
    }

    public function test_a_candidate_of_another_organisation_is_counted_as_skipped_and_not_as_changed(): void
    {
        $mine = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);

        $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$mine, $theirs], 'recruiter_id' => $this->alice]);

        $handed = $this->bwHandedToAudit();
        $this->assertSame('(recruiter Alice Tester: 1 candidate)', $handed['detail']);
        $this->assertSame(1, $handed['candidates']);
        $this->assertSame(1, $handed['skipped'], 'the log shows that one of the ids asked for was not theirs to change');
        $this->assertNull($this->bwRecruiterOf($theirs));
    }

    public function test_a_refused_request_hands_over_nothing(): void
    {
        $stranger = $this->bwPerson('Sam', 22); // not on the hiring team, so not on the roster
        $a = $this->bwApplication();

        [$status] = $this->asPerson($this->hr, 'assignRecruiter', ['application_ids' => [$a], 'recruiter_id' => $stranger]);

        $this->assertSame(422, $status);
        $this->assertSame([], $this->bwHandedToAudit());
    }

    // ── the tags ───────────────────────────────────────────────────────────────

    public function test_changing_tags_hands_over_the_counts_and_never_a_tags_name_or_a_candidate(): void
    {
        $a = $this->bwApplication(['first_name' => 'Asha']);
        $b = $this->bwApplication(['first_name' => 'Bina']);
        $this->bwTag($a, 'Sentinel-Gamma');

        [$status] = $this->asPerson($this->hr, 'changeTags', ['application_ids' => [$a, $b], 'add' => ['Sentinel-Alpha', 'Sentinel-Beta'], 'remove' => ['Sentinel-Gamma']]);

        $this->assertSame(200, $status);
        $handed = $this->bwHandedToAudit();
        $this->assertSame('(2 candidates: adding 2 tags, removing 1 tag)', $handed['detail']);
        $this->assertSame(['detail' => '(2 candidates: adding 2 tags, removing 1 tag)', 'candidates' => 2, 'skipped' => 0], $handed);
        $this->assertStringNotContainsString('Sentinel', $this->handed());
        $this->assertStringNotContainsString('Asha', $this->handed());
    }

    public function test_only_adding_or_only_removing_reads_as_one_clause(): void
    {
        $a = $this->bwApplication();
        $this->bwTag($a, 'Old');

        $this->asPerson($this->hr, 'changeTags', ['application_ids' => [$a], 'add' => ['New']]);
        $this->assertSame('(1 candidate: adding 1 tag)', $this->bwHandedToAudit()['detail']);

        $this->asPerson($this->hr, 'changeTags', ['application_ids' => [$a], 'remove' => ['Old']]);
        $this->assertSame('(1 candidate: removing 1 tag)', $this->bwHandedToAudit()['detail']);
    }

    public function test_a_refused_tag_change_hands_over_nothing(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->asPerson($this->hr, 'changeTags', ['application_ids' => [$a]]);

        $this->assertSame(422, $status);
        $this->assertSame([], $this->bwHandedToAudit());
    }

    // ── the e-mail ─────────────────────────────────────────────────────────────

    public function test_an_e_mail_hands_over_the_subject_and_the_counts_and_never_the_message_a_name_or_an_address(): void
    {
        $this->bwOpenGate();
        $a = $this->bwApplication(['first_name' => 'Asha', 'email' => 'one@candidates.invalid']);
        $b = $this->bwApplication(['first_name' => 'Bina', 'email' => 'two@candidates.invalid']);

        [$status] = $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a, $b], 'subject' => 'Interview invitation', 'body' => 'SECRET-BODY-7788 for {candidate_name}']);

        $this->assertSame(200, $status);
        $this->assertCount(2, $this->mail->sent, 'the recorder, not a mailer, received them');
        $handed = $this->bwHandedToAudit();
        $this->assertSame('(subject "Interview invitation": 2 sent, 0 not sent, 0 failed)', $handed['detail']);
        $this->assertSame(['detail' => '(subject "Interview invitation": 2 sent, 0 not sent, 0 failed)', 'sent' => 2, 'not_sent' => 0, 'failed' => 0], $handed);
        foreach (['SECRET-BODY-7788', 'candidates.invalid', 'Asha', 'Bina'] as $never) {
            $this->assertStringNotContainsString($never, $this->handed());
        }
    }

    public function test_the_phrase_counts_what_was_not_sent_what_failed_and_what_was_never_tried(): void
    {
        $this->bwOpenGate();
        $ids = [];
        foreach (range(1, 6) as $i) {
            $ids[] = $this->bwApplication(['first_name' => 'Cand' . $i, 'email' => "c{$i}@candidates.invalid"]);
        }
        // three failures in a row stop the batch: the sixth is never tried (the same shape as BulkEmailBatchTest)
        $this->mail->failFor = ['c3@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'];

        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => $ids, 'subject' => 'Hello', 'body' => 'Hi']);

        $handed = $this->bwHandedToAudit();
        // the counts are the ones the screen shows: the candidate the batch never tried is one of the "not sent"; the phrase adds that the batch stopped early
        $this->assertSame('(subject "Hello": 2 sent, 1 not sent, 3 failed, stopped early with 1 not tried)', $handed['detail']);
        $this->assertSame([2, 1, 3], [$handed['sent'], $handed['not_sent'], $handed['failed']]);
        $this->assertStringNotContainsString('secret-mail-host', $this->handed(), 'the reason a send failed is the mail server\'s own words and stays out');
    }

    public function test_a_closed_gate_says_so_and_hands_no_counts(): void
    {
        $a = $this->bwApplication(['email' => 'one@candidates.invalid']);

        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a], 'subject' => 'Hello', 'body' => 'Hi']);

        $this->assertSame([], $this->mail->sent);
        $this->assertSame(['detail' => '(subject "Hello": nothing sent, the organisation\'s e-mail is switched off)'], $this->bwHandedToAudit());
    }

    public function test_an_address_typed_into_the_subject_is_left_out(): void
    {
        $this->bwOpenGate();
        $a = $this->bwApplication(['email' => 'one@candidates.invalid']);

        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a], 'subject' => 'Write to hr@company.invalid about {position}', 'body' => 'Hi']);

        $detail = $this->bwHandedToAudit()['detail'];
        $this->assertStringStartsWith('(subject "Write to (address left out) about {position}": 1 sent', $detail);
        $this->assertStringNotContainsString('company.invalid', $this->handed());
    }

    public function test_a_refused_e_mail_hands_over_nothing(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a], 'subject' => "Two\nlines", 'body' => 'Hi']);

        $this->assertSame(422, $status);
        $this->assertSame([], $this->bwHandedToAudit());
        $this->assertSame(0, DB::table('talent_candidate_messages')->count());
    }
}
