<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\BulkApplicationService;
use App\Services\Talent\BulkRecruitingSchema;
use App\Support\MailGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * One e-mail to many candidates (22 Dec 2026, bulk actions on candidates): the part of this slice that can reach a real person, so it is tested hardest.
 *
 * `sendEmail` is the real controller method with a real Sanctum token on in-memory sqlite. NOTHING HERE CAN SEND REAL MAIL (see BuildsBulkRecruitingWorld: the service in the
 * container records instead of sending, the master switch is forced off, the default mailer is `array`), and every address is a `.invalid` one.
 *
 * What is proved: a closed gate sends nothing and says so, and still logs every candidate; the message is merged per candidate from that candidate's row only, in a single
 * pass; a subject with a line break is refused; a failing send is "failed" with a generic reason and the exception text only in the log; the 50-candidate limit, duplicates
 * sent once, an invalid address is "not sent"; the counts match the list; one log row per candidate per batch; another organisation's candidate is never reached or revealed.
 */
class BulkEmailTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        $this->hr = $this->bwPerson('Hema', 19);
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $extra
     * @return array{0:int, 1:array<string, mixed>}
     */
    private function send(array $ids, string $subject = 'Hello', string $body = 'A message for you.', array $extra = []): array
    {
        return $this->asPerson($this->hr, 'sendEmail', ['application_ids' => $ids, 'subject' => $subject, 'body' => $body] + $extra);
    }

    /** @return list<string> the addresses the recorder was asked to send to */
    private function sentTo(): array
    {
        return array_column($this->mail->sent, 'address');
    }

    private function messageRows()
    {
        return DB::table('talent_candidate_messages')->orderBy('id')->get();
    }

    // ── the gate ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_closed_gate_sends_nothing_says_why_for_every_candidate_and_still_logs_each_one(): void
    {
        $a = $this->bwApplication(['first_name' => 'Asha', 'email' => 'asha@candidates.invalid']);
        $b = $this->bwApplication(['first_name' => 'Bina', 'email' => 'not-an-address']);
        $this->assertFalse(MailGate::allowedForTenant(self::ORG));

        [$status, $json] = $this->send([$a, $b], 'Hi {candidate_name}', 'Dear {candidate_name}, about {position}.');

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame([], $this->mail->sent, 'NOTHING was sent');
        $this->assertFalse($json['data']['mail_open']);
        $this->assertSame(['sent' => 0, 'not_sent' => 2, 'failed' => 0], $json['data']['counts']);
        $this->assertSame("Your organisation's e-mail is switched off, so nothing was sent.", $json['message']);

        $reason = MailGate::reasonForTenant(self::ORG);
        $this->assertNotEmpty($reason);
        foreach ($json['data']['results'] as $result) {
            $this->assertSame('not_sent', $result['result']);
            $this->assertSame($reason, $result['reason'], 'the gate\'s own reason, even for the candidate whose address is also wrong');
        }

        $rows = $this->messageRows();
        $this->assertCount(2, $rows, 'every candidate is logged although nothing was sent');
        $this->assertSame(['not_sent', 'not_sent'], $rows->pluck('result')->all());
        $this->assertSame([$reason, $reason], $rows->pluck('reason')->all());
        $this->assertSame('Hi Asha Person', $rows[0]->subject);
    }

    public function test_the_gate_belongs_to_the_organisation_opening_another_organisations_gate_does_not_open_ours(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate(self::OTHER_ORG);

        [, $json] = $this->send([$a]);

        $this->assertFalse($json['data']['mail_open']);
        $this->assertSame([], $this->mail->sent);
    }

    public function test_an_open_gate_sends_one_message_per_candidate_to_that_candidates_own_address(): void
    {
        $a = $this->bwApplication(['email' => 'one@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'two@candidates.invalid']);
        $this->bwOpenGate();

        [$status, $json] = $this->send([$a, $b], 'Subject line', 'Body text');

        $this->assertSame(200, $status);
        $this->assertTrue($json['data']['mail_open']);
        $this->assertSame(['sent' => 2, 'not_sent' => 0, 'failed' => 0], $json['data']['counts']);
        $this->assertSame('2 sent, 0 not sent, 0 failed.', $json['message']);
        $this->assertSame(['one@candidates.invalid', 'two@candidates.invalid'], $this->sentTo(), 'one at a time, each to its own address and no other');
        $this->assertSame(self::ORG, $this->mail->sent[0]['tenant']);
        $this->assertSame(['sent', 'sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame([null, null], array_column($json['data']['results'], 'reason'));
    }

    // ── merging ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_candidates_message_is_built_from_that_candidates_own_details_only(): void
    {
        $analyst = $this->bwPosting('Data Analyst');
        $designer = $this->bwPosting('Product Designer');
        $a = $this->bwApplication(['first_name' => 'Aaron', 'last_name' => 'Alpha', 'email' => 'aaron@candidates.invalid', 'job_id' => $analyst]);
        $b = $this->bwApplication(['first_name' => 'Bella', 'middle_name' => 'M', 'last_name' => 'Beta', 'email' => 'bella@candidates.invalid', 'job_id' => $designer]);
        $this->bwOpenGate();

        $this->send([$a, $b], 'About {position}, {candidate_name}', "Dear {candidate_name},\n\nWe liked your application for {position} at {company_name}.");

        [$first, $second] = $this->mail->sent;
        $this->assertSame('About Data Analyst, Aaron Alpha', $first['subject']);
        $this->assertSame("Dear Aaron Alpha,\n\nWe liked your application for Data Analyst at Acme Learning Pvt Ltd.", $first['body']);
        $this->assertSame('About Product Designer, Bella M Beta', $second['subject']);
        $this->assertSame("Dear Bella M Beta,\n\nWe liked your application for Product Designer at Acme Learning Pvt Ltd.", $second['body']);

        foreach ([$first, $second] as $i => $mail) {
            $other = $i === 0 ? ['Bella', 'Beta', 'Designer'] : ['Aaron', 'Alpha', 'Analyst'];
            foreach ($other as $word) {
                $this->assertStringNotContainsString($word, $mail['subject'] . $mail['body'], "message $i holds nothing of the other candidate");
            }
        }

        // the log holds exactly what was merged for each
        $rows = $this->messageRows();
        $this->assertSame([$first['body'], $second['body']], $rows->pluck('body')->all());
        $this->assertSame([$first['subject'], $second['subject']], $rows->pluck('subject')->all());
    }

    public function test_a_detail_value_that_looks_like_a_detail_is_not_expanded_again(): void
    {
        $a = $this->bwApplication(['first_name' => 'Dana', 'last_name' => '{company_name}', 'email' => 'dana@candidates.invalid']);
        $this->bwOpenGate();

        $this->send([$a], 'Hi {candidate_name}', 'Dear {candidate_name}, welcome to {company_name}.');

        $this->assertSame('Hi Dana {company_name}', $this->mail->sent[0]['subject']);
        $this->assertSame('Dear Dana {company_name}, welcome to Acme Learning Pvt Ltd.', $this->mail->sent[0]['body']);
    }

    public function test_a_name_with_a_line_break_cannot_add_a_line_to_the_subject(): void
    {
        $a = $this->bwApplication(['first_name' => "Asha\r\nBcc: boss@candidates.invalid", 'email' => 'asha@candidates.invalid']);
        $this->bwOpenGate();

        $this->send([$a], 'Hello {candidate_name}');

        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $this->mail->sent[0]['subject']);
        $this->assertSame('Hello Asha Bcc: boss@candidates.invalid Person', $this->mail->sent[0]['subject']);
    }

    public function test_the_text_is_passed_on_as_plain_text_without_any_change(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();

        $this->send([$a], 'Tom & Jerry <Ltd>', "<b>bold</b> & 'quotes'\n  indented");

        $this->assertSame('Tom & Jerry <Ltd>', $this->mail->sent[0]['subject']);
        $this->assertSame("<b>bold</b> & 'quotes'\n  indented", $this->mail->sent[0]['body']);
    }

    public function test_a_position_that_cannot_be_found_inside_the_organisation_leaves_that_candidate_unsent(): void
    {
        $theirPosting = $this->bwPosting('Their Secret Role', self::OTHER_ORG);
        $a = $this->bwApplication(['job_id' => $theirPosting, 'email' => 'a@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'b@candidates.invalid']);
        $this->bwOpenGate();

        [, $json] = $this->send([$a, $b], 'Hi', 'About {position}');

        $this->assertSame(['b@candidates.invalid'], $this->sentTo());
        $this->assertSame('not_sent', $json['data']['results'][0]['result']);
        $this->assertSame('This candidate has no position on record, so {position} cannot be filled in.', $json['data']['results'][0]['reason']);
        $this->assertStringNotContainsString('Their Secret Role', json_encode($json) . json_encode($this->messageRows()));
    }

    public function test_an_unknown_detail_refuses_the_whole_message_before_anything_is_sent_or_logged(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();

        [$status, $json] = $this->send([$a], 'Hi {candidate-name}', 'About {Position} and {x}, {candidate_name}');

        $this->assertSame(422, $status);
        $this->assertSame(0, $json['status']);
        $this->assertSame(['{candidate-name}', '{Position}', '{x}'], $json['data']['unknown_details']);
        $this->assertStringContainsString('{candidate-name}, {Position}, {x}', $json['message']);
        $this->assertSame([], $this->mail->sent);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    public function test_company_name_needs_a_company_name_on_record(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();
        DB::table('org_details')->where('sub_institute_id', self::ORG)->update(['legal_name' => '  ']);

        [$status, $json] = $this->send([$a], 'Hi', 'Welcome to {company_name}');
        $this->assertSame(422, $status);
        $this->assertStringContainsString('no company name', $json['message']);
        $this->assertSame([], $this->mail->sent);

        // a message that does not use it is fine
        [$status] = $this->send([$a], 'Hi', 'Welcome');
        $this->assertSame(200, $status);
    }

    // ── the subject is a mail header ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function subjectsWithLineBreaks(): array
    {
        return [
            'CR LF then a header' => ["Hello\r\nBcc: spy@candidates.invalid"],
            'LF only'             => ["Hello\nWorld"],
            'CR only'             => ["Hello\rWorld"],
            'a trailing LF'       => ["Hello\n"],
            'a NUL byte'          => ["Hello\0World"],
            'a tab'               => ["Hello\tWorld"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('subjectsWithLineBreaks')]
    public function test_a_subject_with_a_line_break_or_control_character_is_refused_and_nothing_is_sent_or_logged(string $subject): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();

        [$status, $json] = $this->send([$a], $subject);

        $this->assertSame(422, $status);
        $this->assertSame('The subject cannot contain line breaks.', $json['message']);
        $this->assertSame([], $this->mail->sent);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    // ── the limits ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_fifty_candidates_are_allowed_and_fifty_one_are_refused_before_anything_happens(): void
    {
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = $this->bwApplication();
        }

        [$status, $json] = $this->send($ids);
        $this->assertSame(422, $status);
        $this->assertSame('Choose at most 50 candidates at a time.', $json['message']);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));

        [$status, $json] = $this->send(array_slice($ids, 0, 50));
        $this->assertSame(200, $status);
        $this->assertCount(50, $json['data']['results']);
        $this->assertSame(50, $this->bwCount('talent_candidate_messages'));
    }

    public function test_a_candidate_named_more_than_once_is_sent_to_once_and_logged_once(): void
    {
        $a = $this->bwApplication(['email' => 'a@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'b@candidates.invalid']);
        $this->bwOpenGate();

        [, $json] = $this->send([$a, $a, $b, (string) $a]);

        $this->assertSame(['a@candidates.invalid', 'b@candidates.invalid'], $this->sentTo());
        $this->assertCount(2, $json['data']['results']);
        $this->assertSame(2, $this->bwCount('talent_candidate_messages'));
        $this->assertSame(['sent' => 2, 'not_sent' => 0, 'failed' => 0], $json['data']['counts']);
    }

    public function test_the_subject_and_message_have_length_limits(): void
    {
        $a = $this->bwApplication();

        foreach ([
            'a subject of 151 characters' => [[$a], str_repeat('s', 151), 'body', 'The subject can be at most 150 characters.'],
            'a message of 5001 characters' => [[$a], 'Hi', str_repeat('b', 5001), 'The message can be at most 5000 characters.'],
            'no subject' => [[$a], '', 'body', 'Write a subject.'],
            'a blank subject' => [[$a], '   ', 'body', 'Write a subject.'],
            'no message' => [[$a], 'Hi', '', 'Write a message.'],
            'a blank message' => [[$a], 'Hi', " \n ", 'Write a message.'],
            'no candidates' => [[], 'Hi', 'body', 'Choose at least one candidate.'],
            'a bad id' => [['x'], 'Hi', 'body', 'The list of candidates is not valid.'],
        ] as $label => [$ids, $subject, $body, $message]) {
            [$status, $json] = $this->send($ids, $subject, $body);

            $this->assertSame(422, $status, $label);
            $this->assertSame($message, $json['message'], $label);
        }
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));

        [$status] = $this->send([$a], str_repeat('s', 150), str_repeat('b', 5000));
        $this->assertSame(200, $status, 'the limits themselves are allowed');
    }

    // ── per candidate, honestly ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: ?string}> */
    public static function addressesThatAreNotAddresses(): array
    {
        return [
            'text'            => ['not-an-address'],
            'no domain'       => ['asha@'],
            'blank'           => [''],
            'nothing'         => [null],
            'two addresses'   => ['a@candidates.invalid, b@candidates.invalid'],
            'a line break'    => ["a@candidates.invalid\r\nBcc: b@candidates.invalid"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addressesThatAreNotAddresses')]
    public function test_a_candidate_without_a_valid_address_is_not_sent_to_and_the_others_still_are(?string $address): void
    {
        $bad = $this->bwApplication(['email' => $address]);
        $good = $this->bwApplication(['email' => 'good@candidates.invalid']);
        $this->bwOpenGate();

        [$status, $json] = $this->send([$bad, $good]);

        $this->assertSame(200, $status);
        $this->assertSame(['good@candidates.invalid'], $this->sentTo());
        $this->assertSame('not_sent', $json['data']['results'][0]['result']);
        $this->assertSame('No valid e-mail address.', $json['data']['results'][0]['reason']);
        $this->assertSame('sent', $json['data']['results'][1]['result']);
        $this->assertSame(['not_sent', 'sent'], $this->messageRows()->pluck('result')->all());
    }

    public function test_a_failing_send_is_failed_with_a_generic_reason_the_exception_text_goes_only_to_the_log_and_the_batch_goes_on(): void
    {
        Log::spy();
        $bad = $this->bwApplication(['email' => 'broken@candidates.invalid']);
        $good = $this->bwApplication(['email' => 'good@candidates.invalid']);
        $this->bwOpenGate();
        $this->mail->failFor = ['broken@candidates.invalid'];

        [$status, $json] = $this->send([$bad, $good]);

        $this->assertSame(200, $status);
        $this->assertSame(['failed', 'sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame('The mail server did not accept this message.', $json['data']['results'][0]['reason']);
        $this->assertSame(['sent' => 1, 'not_sent' => 0, 'failed' => 1], $json['data']['counts']);
        $this->assertSame(['good@candidates.invalid'], $this->sentTo());

        $everything = json_encode($json) . json_encode($this->messageRows());
        $this->assertStringNotContainsString('secret-mail-host', $everything, 'the exception text never reaches the browser or the log table');
        $this->assertStringNotContainsString('SMTP', $everything);

        Log::shouldHaveReceived('error')->withArgs(
            fn (string $message, array $context) => $message === 'talent.bulk_email.send_failed' && str_contains($context['message'], 'secret-mail-host')
        )->once();
        $this->assertSame(['failed', 'sent'], $this->messageRows()->pluck('result')->all(), 'the failed one is logged too');
    }

    public function test_a_send_the_safety_listener_cancelled_is_not_reported_as_sent(): void
    {
        $held = $this->bwApplication(['email' => 'held@candidates.invalid']);
        $this->bwOpenGate();
        $this->mail->holdFor = ['held@candidates.invalid'];

        [, $json] = $this->send([$held]);

        $this->assertSame('not_sent', $json['data']['results'][0]['result']);
        $this->assertSame('The message was held back by the e-mail safety rules.', $json['data']['results'][0]['reason']);
        $this->assertSame(['sent' => 0, 'not_sent' => 1, 'failed' => 0], $json['data']['counts']);
    }

    public function test_the_counts_always_match_the_list_of_results(): void
    {
        $ok1 = $this->bwApplication(['email' => 'ok1@candidates.invalid']);
        $ok2 = $this->bwApplication(['email' => 'ok2@candidates.invalid']);
        $noAddress = $this->bwApplication(['email' => null]);
        $broken = $this->bwApplication(['email' => 'broken@candidates.invalid']);
        $held = $this->bwApplication(['email' => 'held@candidates.invalid']);
        $theirs = $this->bwApplication(['email' => 'theirs@candidates.invalid'], self::OTHER_ORG);
        $this->bwOpenGate();
        $this->mail->failFor = ['broken@candidates.invalid'];
        $this->mail->holdFor = ['held@candidates.invalid'];

        [$status, $json] = $this->send([$ok1, $noAddress, $broken, $held, $theirs, 424242, $ok2]);

        $this->assertSame(200, $status);
        $results = $json['data']['results'];
        $this->assertCount(7, $results);
        $this->assertSame(['sent' => 2, 'not_sent' => 4, 'failed' => 1], $json['data']['counts']);
        foreach (['sent', 'not_sent', 'failed'] as $kind) {
            $this->assertSame(count(array_filter($results, fn ($r) => $r['result'] === $kind)), $json['data']['counts'][$kind], $kind);
        }
        $this->assertSame(array_sum($json['data']['counts']), count($results));
        $this->assertSame([$ok1, $noAddress, $broken, $held, $theirs, 424242, $ok2], array_column($results, 'application_id'), 'in the order asked for');
    }

    // ── whose candidates ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_candidate_is_never_mailed_never_named_and_never_logged(): void
    {
        $mine = $this->bwApplication(['email' => 'mine@candidates.invalid']);
        $theirs = $this->bwApplication(['first_name' => 'Zebulon', 'last_name' => 'Foreign', 'email' => 'zebulon@candidates.invalid'], self::OTHER_ORG);
        $deleted = $this->bwApplication(['first_name' => 'Deleted', 'email' => 'deleted@candidates.invalid', 'deleted_at' => self::NOW]);
        $this->bwOpenGate();
        $this->bwOpenGate(self::OTHER_ORG);
        $mineRow = DB::table('talent_job_applications')->where('id', $mine)->first();
        $mineName = $mineRow->first_name . ' ' . $mineRow->last_name;

        [$status, $json] = $this->send([$theirs, $mine, 31337, $deleted]);

        $this->assertSame(200, $status, 'one stale id never fails the whole request');
        $this->assertSame(['mine@candidates.invalid'], $this->sentTo());
        $this->assertSame(
            [
                ['application_id' => $theirs, 'name' => null, 'result' => 'not_sent', 'reason' => 'Candidate not found.'],
                ['application_id' => $mine, 'name' => $mineName, 'result' => 'sent', 'reason' => null],
                ['application_id' => 31337, 'name' => null, 'result' => 'not_sent', 'reason' => 'Candidate not found.'],
                ['application_id' => $deleted, 'name' => null, 'result' => 'not_sent', 'reason' => 'Candidate not found.'],
            ],
            $json['data']['results']
        );
        $this->assertStringNotContainsString('Zebulon', json_encode($json));
        $this->assertSame([$mine], $this->messageRows()->pluck('application_id')->map(fn ($id) => (int) $id)->all(), 'only the real candidate has a row');
        $this->assertSame(0, DB::table('talent_candidate_messages')->where('sub_institute_id', self::OTHER_ORG)->count());
    }

    // ── the log ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_row_per_candidate_per_batch_with_the_batch_id_the_actor_and_the_result(): void
    {
        $a = $this->bwApplication(['email' => 'a@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'b@candidates.invalid']);
        $c = $this->bwApplication(['email' => null]);
        $this->bwOpenGate();

        [, $first] = $this->send([$a, $b, $c], 'First', 'One', ['sent_by' => 999, 'sub_institute_id' => self::OTHER_ORG]);
        [, $second] = $this->send([$a], 'Second', 'Two');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $first['data']['batch_id']);
        $this->assertNotSame($first['data']['batch_id'], $second['data']['batch_id']);

        $rows = $this->messageRows();
        $this->assertCount(4, $rows);

        $batch1 = $rows->where('batch_id', $first['data']['batch_id'])->values();
        $this->assertCount(3, $batch1, 'one row per candidate');
        $this->assertSame([$a, $b, $c], $batch1->pluck('application_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(['sent', 'sent', 'not_sent'], $batch1->pluck('result')->all());
        $this->assertSame([null, null, 'No valid e-mail address.'], $batch1->pluck('reason')->all());
        $this->assertSame(['First', 'First', 'First'], $batch1->pluck('subject')->all());
        $this->assertSame(['One', 'One', 'One'], $batch1->pluck('body')->all());
        $this->assertSame([self::ORG, self::ORG, self::ORG], $batch1->pluck('sub_institute_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([$this->hr, $this->hr, $this->hr], $batch1->pluck('sent_by')->map(fn ($id) => (int) $id)->all(), 'the actor is the token\'s owner, not the request\'s');

        $this->assertCount(1, $rows->where('batch_id', $second['data']['batch_id']));
    }

    public function test_a_log_that_cannot_be_written_does_not_throw_away_the_answer_for_mail_that_was_sent(): void
    {
        $a = $this->bwApplication(['email' => 'a@candidates.invalid']);
        $this->bwOpenGate();
        DB::unprepared("CREATE TRIGGER no_log BEFORE INSERT ON talent_candidate_messages BEGIN SELECT RAISE(ABORT, 'disk full'); END;");
        Log::spy();

        [$status, $json] = $this->send([$a]);

        $this->assertSame(200, $status);
        $this->assertSame(['a@candidates.invalid'], $this->sentTo());
        $this->assertSame('sent', $json['data']['results'][0]['result']);
        $this->assertFalse($json['data']['logged']);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => $message === 'talent.bulk_email.log_failed')->once();
    }

    public function test_a_normal_batch_says_it_was_logged(): void
    {
        $a = $this->bwApplication();

        [, $json] = $this->send([$a]);

        $this->assertTrue($json['data']['logged']);
    }

    // ── the door ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_without_a_token_nothing_is_sent_or_logged(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();

        [$status] = $this->asPerson(null, 'sendEmail', ['application_ids' => [$a], 'subject' => 'Hi', 'body' => 'Body']);

        $this->assertSame(401, $status);
        $this->assertSame([], $this->mail->sent);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    public function test_before_the_database_update_the_answer_is_409_and_nothing_is_sent(): void
    {
        $a = $this->bwApplication();
        $this->bwOpenGate();
        Schema::dropIfExists('talent_candidate_messages');
        BulkRecruitingSchema::forget();

        [$status, $json] = $this->send([$a]);

        $this->assertSame(409, $status);
        $this->assertSame('This needs a database update that has not been applied yet.', $json['message']);
        $this->assertSame([], $this->mail->sent);
    }

    /**
     * The one test that uses the REAL deliver(): through MailSender, with the default mailer forced to `array` (messages kept in memory, no server is ever contacted).
     * Proves the e-mail is plain text, addressed to the one candidate, with the merged subject.
     */
    public function test_the_real_door_sends_plain_text_to_the_one_candidate_through_the_in_memory_mailer(): void
    {
        $this->app->instance(BulkApplicationService::class, new BulkApplicationService());
        $this->assertSame('array', config('mail.default'), 'this test must never reach a mail server');
        $this->bwOpenGate();
        $a = $this->bwApplication(['first_name' => 'Real', 'last_name' => 'Path', 'email' => 'real.path@candidates.invalid']);

        [$status, $json] = $this->send([$a], 'Hello {candidate_name}', "Dear {candidate_name},\n<b>plain</b>");

        $this->assertSame(200, $status);
        $this->assertSame(['sent' => 1, 'not_sent' => 0, 'failed' => 0], $json['data']['counts'], json_encode($json));

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages[0]->getOriginalMessage();
        $this->assertSame('Hello Real Path', $email->getSubject());
        $this->assertSame("Dear Real Path,\n<b>plain</b>", $email->getTextBody());
        $this->assertNull($email->getHtmlBody(), 'plain text only');
        $this->assertSame(['real.path@candidates.invalid'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getBcc());
        $this->assertSame([], $email->getCc());
    }
}
