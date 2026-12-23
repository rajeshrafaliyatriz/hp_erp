<?php

namespace ColdReview;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

class ColdBulkEmailRepeatTest extends TestCase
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

    public function test_the_same_batch_posted_twice_mails_every_candidate_twice(): void
    {
        $a = $this->bwApplication(['email' => 'one@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'two@candidates.invalid']);
        $this->bwOpenGate();

        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a, $b], 'subject' => 'Interview', 'body' => 'Please come on Monday.']);
        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a, $b], 'subject' => 'Interview', 'body' => 'Please come on Monday.']);

        $sent = array_column($this->mail->sent, 'address');
        fwrite(STDERR, "\nSENT = " . json_encode($sent) . "  rows=" . DB::table('talent_candidate_messages')->count() . "\n");
        $this->assertSame(['one@candidates.invalid', 'two@candidates.invalid'], $sent, 'a retried/double-clicked batch must not mail the same candidate twice');
    }

    public function test_one_person_with_two_applications_gets_two_identical_mails(): void
    {
        $a = $this->bwApplication(['email' => 'same@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'SAME@candidates.invalid ']);
        $this->bwOpenGate();

        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a, $b], 'subject' => 'Hello', 'body' => 'Dear {candidate_name}']);

        $sent = array_column($this->mail->sent, 'address');
        fwrite(STDERR, "\nSENT (same person, two rows) = " . json_encode($sent) . "\n");
        $this->assertCount(1, $sent, 'one person, one mail');
    }

    public function test_rejected_and_hired_candidates_are_mailed_like_anyone_else(): void
    {
        $a = $this->bwApplication(['email' => 'rej@candidates.invalid', 'status' => 'Rejected']);
        $this->bwOpenGate();
        $this->asPerson($this->hr, 'sendEmail', ['application_ids' => [$a], 'subject' => 'We would like to invite you', 'body' => 'Join us']);
        $this->assertSame([], array_column($this->mail->sent, 'address'), 'a rejected candidate is not part of a normal bulk message');
    }
}
