<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\BulkApplicationController;
use App\Http\Middleware\ThrottleByTokenOwner;
use App\Services\Talent\BulkApplicationService;
use App\Services\Talent\BulkEmailBatch;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * A bulk e-mail that can be repeated, resumed and checked (23 Dec 2026, cold review of the Recruitment screen).
 *
 * Before, the same POST twice mailed every candidate twice (a double click, a retry after a time-out), two applications with one address mailed one person twice, and if PHP stopped in
 * the middle of the loop nobody could tell who had been mailed. The batch now carries a `batch_id` (a UUID the screen makes once per dialog opening), the progress of the batch is kept
 * in the cache for 24 hours and updated after every recipient, a repeat of a finished batch returns the stored result and sends nothing, a repeat of an interrupted one sends only the
 * recipients that are not done, and `GET /api/talent/applications/bulk/email/{batch_id}` says what was sent, failed and not tried so far.
 *
 * The real controller methods and the real service run on in-memory sqlite and the array cache; NOTHING HERE CAN SEND REAL MAIL (see BuildsBulkRecruitingWorld: the service in the
 * container is replaced by a recording subclass, the master switch is off, the mailer is `array`) and every address is a `.invalid` one. The recorder here also keeps every attempt and
 * can run a closure the moment a message is handed to the "mail server", which is how "while the first is still running" and "the process died here" are played out for real.
 * The last sections are the rules inside one batch: one e-mail per address, a stop after three failures in a row, and the rejected candidates who are mailed like anyone else.
 */
class BulkEmailBatchTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    /** @var list<string> files to remove after a test that uses the file cache store */
    private array $cacheFolders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();
        $this->hr = $this->bwPerson('Hema', 19);

        // the recording service of the world, with an attempt list and a closure that runs when a message is handed to the "mail server"
        $this->mail = $this->app->instance(BulkApplicationService::class, new class extends BulkApplicationService
        {
            /** @var list<array{tenant:int, address:string, subject:string, body:string}> */
            public array $sent = [];

            /** @var list<string> every address the "mail server" was asked to send to, whatever came of it */
            public array $attempts = [];

            /** @var list<string> */
            public array $failFor = [];

            /** @var list<string> */
            public array $holdFor = [];

            public ?\Closure $whileSending = null;

            protected function deliver(int $tenant, string $address, string $subject, string $body): bool
            {
                $this->attempts[] = $address;

                if ($this->whileSending !== null) {
                    ($this->whileSending)($address);
                }

                if (in_array($address, $this->failFor, true)) {
                    throw new \RuntimeException('SMTP refused ' . $address . ' at secret-mail-host.internal:587');
                }

                if (in_array($address, $this->holdFor, true)) {
                    return false;
                }

                $this->sent[] = ['tenant' => $tenant, 'address' => $address, 'subject' => $subject, 'body' => $body];

                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->cacheFolders as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($folder);
        }

        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    /** @return list<int> $count applications named Cand1 Person, Cand2 Person ..., with the addresses c1@candidates.invalid, c2@... */
    private function candidates(int $count, string $prefix = 'c', int $tenant = self::ORG): array
    {
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $this->bwApplication(['first_name' => 'Cand' . $i, 'last_name' => 'Person', 'email' => $prefix . $i . '@candidates.invalid'], $tenant);
        }

        return $ids;
    }

    /**
     * @param  list<int>  $ids
     * @return array{0:int, 1:array<string, mixed>}
     */
    private function send(array $ids, mixed $batchId = null, string $subject = 'Hello', string $body = 'A message for you.', ?int $person = null): array
    {
        return $this->asPerson($person ?? $this->hr, 'sendEmail', ['application_ids' => $ids, 'subject' => $subject, 'body' => $body] + ($batchId === null ? [] : ['batch_id' => $batchId]));
    }

    /** GET talent/applications/bulk/email/{batch_id}. @return array{0:int, 1:array<string, mixed>} */
    private function check(string $batchId, bool $signedIn = true, ?int $person = null): array
    {
        $request = Request::create('/api/talent/applications/bulk/email/' . $batchId, 'GET');
        $request->headers->set('Accept', 'application/json');

        if ($signedIn) {
            $request->headers->set('Authorization', 'Bearer ' . $this->bwToken($person ?? $this->hr));
        }

        $response = app(BulkApplicationController::class)->emailBatch($request, $batchId);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    private function uuid(): string
    {
        return (string) Str::uuid();
    }

    /** @return list<string> */
    private function sentTo(): array
    {
        return array_column($this->mail->sent, 'address');
    }

    private function logRows(?string $batchId = null)
    {
        $query = DB::table('talent_candidate_messages')->orderBy('id');

        return ($batchId === null ? $query : $query->where('batch_id', $batchId))->get();
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addSeconds($seconds));
    }

    /* ------------------------------------------------------------------ *
     * A repeat of a finished batch
     * ------------------------------------------------------------------ */

    public function test_the_same_batch_posted_twice_mails_every_candidate_once_and_the_second_answer_is_the_first_marked_replayed(): void
    {
        [$a, $b] = $this->candidates(2);
        $this->bwOpenGate();
        $batch = $this->uuid();

        [$status1, $first] = $this->send([$a, $b], $batch, 'Interview', 'Please come on Monday.');
        [$status2, $second] = $this->send([$a, $b], $batch, 'Interview', 'Please come on Monday.');

        $this->assertSame([200, 200], [$status1, $status2]);
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo(), 'a retried or double-clicked batch must not mail the same candidate twice');
        $this->assertCount(2, $this->logRows(), 'and it is not logged twice');

        $this->assertFalse($first['data']['replayed']);
        $this->assertTrue($second['data']['replayed']);
        $this->assertSame($batch, $first['data']['batch_id']);
        $this->assertSame($batch, $second['data']['batch_id']);
        foreach (['counts', 'results', 'mail_open', 'logged', 'not_attempted'] as $field) {
            $this->assertSame($first['data'][$field], $second['data'][$field], "the stored result: $field");
        }
        $this->assertSame(['sent' => 2, 'not_sent' => 0, 'failed' => 0], $second['data']['counts']);
        $this->assertSame('This batch had already been processed, so nothing was sent again. 2 sent, 0 not sent, 0 failed.', $second['message']);
        $this->assertSame('2 sent, 0 not sent, 0 failed.', $first['message'], 'the first answer reads as it always did');
    }

    public function test_the_answer_keeps_every_field_it_had_and_gains_replayed_and_not_attempted(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();

        [, $json] = $this->send([$a]);

        $this->assertSame(['batch_id', 'counts', 'mail_open', 'results', 'logged', 'replayed', 'not_attempted'], array_keys($json['data']));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $json['data']['batch_id'], 'without one of its own the server makes the id');
        $this->assertFalse($json['data']['replayed']);
        $this->assertSame([], $json['data']['not_attempted']);
        $this->assertSame(['application_id', 'name', 'result', 'reason'], array_keys($json['data']['results'][0]));
    }

    public function test_a_batch_without_an_id_of_its_own_can_still_be_checked_afterwards(): void
    {
        [$a, $b] = $this->candidates(2);
        $this->bwOpenGate();

        [, $sent] = $this->send([$a, $b]);
        [$status, $checked] = $this->check($sent['data']['batch_id']);

        $this->assertSame(200, $status);
        $this->assertSame($sent['data']['results'], $checked['data']['results']);
    }

    public function test_two_requests_without_a_batch_id_are_two_batches_and_mail_twice(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();

        [, $first] = $this->send([$a]);
        [, $second] = $this->send([$a]);

        $this->assertNotSame($first['data']['batch_id'], $second['data']['batch_id']);
        $this->assertSame(['c1@candidates.invalid', 'c1@candidates.invalid'], $this->sentTo(), 'no batch id, no promise: this is how every caller worked before');
        $this->assertFalse($second['data']['replayed']);
    }

    public function test_a_batch_id_that_is_not_a_uuid_is_refused_before_anything_is_sent(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();

        foreach (['not-a-uuid', '12345', str_repeat('a', 36), ['x']] as $junk) {
            [$status, $json] = $this->send([$a], $junk);

            $this->assertSame(422, $status, json_encode($junk));
            $this->assertSame('The batch reference is not valid. Please close this window and try again.', $json['message']);
        }

        $this->assertSame([], $this->mail->sent);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    public function test_an_id_in_capitals_is_the_same_batch_as_the_same_id_in_small_letters(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();
        $batch = $this->uuid();

        $this->send([$a], strtoupper($batch));
        [, $again] = $this->send([$a], $batch);

        $this->assertSame(['c1@candidates.invalid'], $this->sentTo());
        $this->assertTrue($again['data']['replayed']);
        $this->assertSame($batch, $again['data']['batch_id'], 'one spelling, lower case');
    }

    public function test_a_batch_belongs_to_the_organisation_that_made_it(): void
    {
        [$mine] = $this->candidates(1);
        [$theirs] = $this->candidates(1, 'o', self::OTHER_ORG);
        $this->bwOpenGate();
        $this->bwOpenGate(self::OTHER_ORG);
        $outsider = $this->bwPerson('Omar', 19, self::OTHER_ORG);
        $batch = $this->uuid();

        $this->send([$mine], $batch);
        [$status, $theirAnswer] = $this->send([$theirs], $batch, 'Hello', 'A message for you.', $outsider);

        $this->assertSame(200, $status);
        $this->assertFalse($theirAnswer['data']['replayed'], 'the other organisation\'s batch with the same id is its own, not a replay of ours');
        $this->assertSame(['c1@candidates.invalid', 'o1@candidates.invalid'], $this->sentTo());
        $this->assertSame(404, $this->check($batch, true, $this->bwPerson('Nobody', 19, 8))[0], 'a third organisation finds neither');
    }

    /* ------------------------------------------------------------------ *
     * A repeat that is not the same request, and one that arrives too early
     * ------------------------------------------------------------------ */

    public function test_the_same_id_with_a_different_message_or_list_is_refused_and_nothing_is_sent(): void
    {
        [$a, $b] = $this->candidates(2);
        $this->bwOpenGate();
        $batch = $this->uuid();
        $this->send([$a], $batch, 'Hello', 'A message for you.');
        $before = $this->mail->sent;

        foreach ([
            'another list'    => [[$a, $b], 'Hello', 'A message for you.'],
            'another subject' => [[$a], 'Hello again', 'A message for you.'],
            'another message' => [[$a], 'Hello', 'A different message.'],
        ] as $label => [$ids, $subject, $body]) {
            [$status, $json] = $this->send($ids, $batch, $subject, $body);

            $this->assertSame(409, $status, $label);
            $this->assertSame(0, $json['status']);
            $this->assertSame('This batch reference was already used for a different message or a different list of candidates. Please close this window and start again.', $json['message'], $label);
        }

        $this->assertSame($before, $this->mail->sent, 'a changed request is not sent under the old id, and not replayed as if it were the old one');
    }

    public function test_a_repeat_while_the_first_is_still_running_is_a_409_and_sends_nothing(): void
    {
        $ids = $this->candidates(3);
        $this->bwOpenGate();
        $batch = $this->uuid();

        $during = null;
        $fired = false;
        $this->mail->whileSending = function (string $address) use (&$during, &$fired, $ids, $batch) {
            if ($address === 'c2@candidates.invalid' && ! $fired) {
                $fired = true;
                $during = $this->send($ids, $batch);
            }
        };

        [$status, $first] = $this->send($ids, $batch);

        $this->assertNotNull($during, 'the second request arrived while the first was sending to the second candidate');
        $this->assertSame(409, $during[0]);
        $this->assertSame(0, $during[1]['status']);
        $this->assertSame('This batch is still being sent. Please wait for it to finish, then check what was sent.', $during[1]['message']);
        $this->assertSame(200, $status);
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid'], $this->sentTo(), 'each candidate once');
        $this->assertSame(['sent' => 3, 'not_sent' => 0, 'failed' => 0], $first['data']['counts']);
        $this->assertCount(3, $this->logRows());

        $this->mail->whileSending = null;
        [, $later] = $this->send($ids, $batch);
        $this->assertTrue($later['data']['replayed'], 'once the first has finished a repeat is a replay, not a 409');
    }

    /* ------------------------------------------------------------------ *
     * A repeat after a crash
     * ------------------------------------------------------------------ */

    /**
     * Plays a crash: the batch runs to the end, then the world is put back the way it was at one moment of the run (what the cache held, what the "mail server" had been given, what
     * the log held), and the running mark is left behind the way a dead process leaves it. Returns the batch id.
     *
     * @param  callable(string, \Closure): void  $takeSnapshotWhen  given the batch id and a closure that takes the snapshot, arranges for the closure to run at the right moment
     */
    private function crashDuring(array $ids, callable $takeSnapshotWhen): string
    {
        $batch = $this->uuid();
        $snapshot = null;

        $take = function () use (&$snapshot, $batch) {
            $snapshot ??= [
                'state' => Cache::get(BulkEmailBatch::stateKey(self::ORG, $batch)),
                'sent' => $this->mail->sent,
                'attempts' => $this->mail->attempts,
                'rows' => DB::table('talent_candidate_messages')->count(),
            ];
        };
        $takeSnapshotWhen($batch, $take);

        $this->send($ids, $batch);
        $this->assertNotNull($snapshot, 'the moment of the crash was reached');

        // everything after that moment never happened
        Cache::put(BulkEmailBatch::stateKey(self::ORG, $batch), $snapshot['state'], now()->addDay());
        Cache::put(BulkEmailBatch::runKey(self::ORG, $batch), 'a-process-that-died', BulkEmailBatch::ALIVE_SECONDS);
        $this->mail->sent = $snapshot['sent'];
        $this->mail->attempts = $snapshot['attempts'];
        DB::table('talent_candidate_messages')->where('id', '>', $snapshot['rows'])->delete();
        $this->mail->whileSending = null;

        return $batch;
    }

    public function test_a_repeat_after_a_crash_sends_only_the_recipients_not_yet_done_and_never_the_one_that_was_in_flight(): void
    {
        $ids = $this->candidates(5);
        $this->bwOpenGate();

        // the process died while the third message was being handed to the mail server
        $batch = $this->crashDuring($ids, function (string $batch, \Closure $take) {
            $this->mail->whileSending = function (string $address) use ($take) {
                if ($address === 'c3@candidates.invalid') {
                    $take();
                }
            };
        });
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo());

        [$status, $json] = $this->send($ids, $batch);
        $this->assertSame(409, $status, 'the dead process\'s mark has not expired yet: the batch may still be running');

        $this->later(BulkEmailBatch::ALIVE_SECONDS + 1);
        [$status, $json] = $this->send($ids, $batch);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame(
            ['c1@candidates.invalid', 'c2@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'],
            $this->sentTo(),
            'the first two were done, the third was in flight and may have gone out, so only the fourth and fifth are sent now'
        );
        $this->assertFalse($json['data']['replayed'], 'this request sent something');
        $this->assertSame(['sent', 'sent', 'failed', 'sent', 'sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame(
            'The system stopped while this message was being sent, so it may or may not have reached the candidate. It was not sent again.',
            $json['data']['results'][2]['reason']
        );
        $this->assertSame(['sent' => 4, 'not_sent' => 0, 'failed' => 1], $json['data']['counts']);
        $this->assertSame($ids, array_column($json['data']['results'], 'application_id'), 'in the order asked for');

        $rows = $this->logRows($batch);
        $this->assertSame($ids, $rows->pluck('application_id')->map(fn ($id) => (int) $id)->all(), 'one log row per candidate, none twice');
        $this->assertSame(['sent', 'sent', 'failed', 'sent', 'sent'], $rows->pluck('result')->all());

        [, $again] = $this->send($ids, $batch);
        $this->assertTrue($again['data']['replayed'], 'and now the batch is finished');
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'], $this->sentTo());
    }

    public function test_a_batch_that_stopped_between_two_recipients_goes_on_with_the_next_one(): void
    {
        $ids = $this->candidates(5);
        $this->bwOpenGate();

        // the process died after the second candidate had been answered and logged and before the third had been started
        $batch = $this->crashDuring($ids, function (string $batch, \Closure $take) {
            $logged = 0;
            DB::listen(function ($query) use (&$logged, $take) {
                if (str_contains($query->sql, 'insert into "talent_candidate_messages"') && ++$logged === 2) {
                    $take();
                }
            });
        });
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo());

        $this->later(BulkEmailBatch::ALIVE_SECONDS + 1);
        [$status, $json] = $this->send($ids, $batch);

        $this->assertSame(200, $status, json_encode($json));
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'], $this->sentTo(), 'nobody twice, nobody missed');
        $this->assertSame(['sent', 'sent', 'sent', 'sent', 'sent'], array_column($json['data']['results'], 'result'), 'no one was in flight, so nobody is in doubt');
        $this->assertSame(5, $this->logRows($batch)->count());
    }

    public function test_the_running_mark_is_kept_alive_by_every_recipient_so_a_slow_batch_is_never_taken_over(): void
    {
        $ids = $this->candidates(3);
        $this->bwOpenGate();
        $batch = $this->uuid();

        $during = null;
        $fired = false;
        $this->mail->whileSending = function (string $address) use (&$during, &$fired, $ids, $batch) {
            // the first send takes longer than half of the time a silent batch is allowed, and the second takes it past a whole one counted from the start of the batch:
            // the mark of the first request has outlived its first lifetime unless it was renewed after the first recipient
            $this->later(intdiv(BulkEmailBatch::ALIVE_SECONDS * ['c1@candidates.invalid' => 3, 'c2@candidates.invalid' => 6, 'c3@candidates.invalid' => 6][$address], 5));

            if ($address === 'c2@candidates.invalid' && ! $fired) {
                $fired = true;
                $during = $this->send($ids, $batch);
            }
        };

        $this->send($ids, $batch);

        $this->assertSame(409, $during[0], 'the first batch showed a sign of life after every recipient, so it was still the one running');
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid'], $this->sentTo(), 'and nobody was mailed twice');
    }

    public function test_a_request_that_finds_another_one_holding_the_batch_stops_instead_of_sending_too(): void
    {
        $ids = $this->candidates(4);
        $this->bwOpenGate();
        $batch = $this->uuid();

        // while the second message is being sent, another request takes the batch over (this one was too slow, its mark ran out and the other one claimed it)
        $this->mail->whileSending = function (string $address) use ($batch) {
            if ($address === 'c2@candidates.invalid') {
                Cache::put(BulkEmailBatch::runKey(self::ORG, $batch), 'the-request-that-took-over', BulkEmailBatch::ALIVE_SECONDS);
            }
        };

        [$status, $json] = $this->send($ids, $batch);

        $this->assertSame(409, $status);
        $this->assertSame('Another request took over this batch, so this one stopped. Please check what was sent.', $json['message']);
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo(), 'it stopped before the third: two requests must never be sending to one list');
        $this->assertSame('the-request-that-took-over', Cache::get(BulkEmailBatch::runKey(self::ORG, $batch)), 'and it left the other request\'s mark alone');

        // what it had finished before it noticed is on the record; the message that was in flight when it lost the batch is not written over the new holder's record (the new
        // holder will find it marked in doubt and will not send it again)
        [, $checked] = $this->check($batch);
        $this->assertSame('running', $checked['data']['state'], 'the other request holds it');
        $this->assertSame(['Cand1 Person'], array_column($checked['data']['results'], 'name'));
        $this->assertSame(['Cand2 Person', 'Cand3 Person', 'Cand4 Person'], array_column($checked['data']['not_attempted'], 'name'));
    }

    public function test_a_mark_that_ran_out_during_a_slow_send_is_taken_again_when_nobody_else_took_it(): void
    {
        $ids = $this->candidates(3);
        $this->bwOpenGate();
        $batch = $this->uuid();

        $this->mail->whileSending = function (string $address) use ($batch) {
            if ($address === 'c2@candidates.invalid') {
                Cache::forget(BulkEmailBatch::runKey(self::ORG, $batch));
            }
        };

        [$status, $json] = $this->send($ids, $batch);

        $this->assertSame(200, $status);
        $this->assertSame(['sent' => 3, 'not_sent' => 0, 'failed' => 0], $json['data']['counts']);
        $this->assertFalse(Cache::has(BulkEmailBatch::runKey(self::ORG, $batch)), 'and it let go of the mark at the end');
    }

    public function test_when_the_progress_cannot_be_saved_nothing_is_sent(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();
        $sentence = 'The progress of this batch could not be saved, so nothing was sent. Please try again in a moment.';

        // the cache is down
        Cache::shouldReceive('add')->once()->andThrow(new \RuntimeException('cache is down'));
        [$status, $json] = $this->send([$a], $this->uuid());
        $this->assertSame(503, $status);
        $this->assertSame(['status' => 0, 'message' => $sentence, 'data' => null], $json);
    }

    public function test_when_the_first_write_of_the_progress_fails_nothing_is_sent_either(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();

        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('put')->once()->andThrow(new \RuntimeException('cache is full'));
        [$status, $json] = $this->send([$a], $this->uuid());

        $this->assertSame(503, $status);
        $this->assertSame('The progress of this batch could not be saved, so nothing was sent. Please try again in a moment.', $json['message']);
        $this->assertSame([], $this->mail->attempts, 'nothing was handed to the mail server');
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    public function test_a_request_that_loses_the_batch_before_its_first_write_is_a_409_and_sends_nothing(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();
        $batch = $this->uuid();

        // the mark is taken (this request claimed it) and by the time the first write comes another request holds it
        Cache::shouldReceive('add')->andReturn(true);
        Cache::shouldReceive('get')->with(BulkEmailBatch::stateKey(self::ORG, $batch))->andReturn(null);
        Cache::shouldReceive('get')->with(BulkEmailBatch::runKey(self::ORG, $batch))->andReturn('another-request');
        Cache::shouldReceive('put')->never();

        [$status, $json] = $this->send([$a], $batch);

        $this->assertSame(409, $status);
        $this->assertSame('Another request took over this batch, so this one stopped. Please check what was sent.', $json['message']);
        $this->assertSame([], $this->mail->attempts);
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    /* ------------------------------------------------------------------ *
     * The route lines of the BE-B report (routes/api.php is the lead's), on test addresses
     * ------------------------------------------------------------------ */

    public function test_the_check_route_line_is_behind_the_recruiting_tier_and_takes_only_a_uuid(): void
    {
        Route::middleware('profile:admin,hr,recruiter')->group(function () {
            Route::get('_beb/talent/applications/bulk/email/{batch_id}', [BulkApplicationController::class, 'emailBatch'])->whereUuid('batch_id');
        });
        [$a] = $this->candidates(1);
        $this->bwOpenGate();
        $batch = $this->uuid();
        $this->send([$a], $batch);
        $employee = $this->bwPerson('Eli', 17);
        $recruiter = $this->bwPerson('Rita', 22);
        $strangersRecruiter = $this->bwPerson('Omar', 22, self::OTHER_ORG);

        $get = fn (?int $person, string $id) => $this->withHeaders($person === null ? [] : ['Authorization' => 'Bearer ' . $this->bwToken($person)])->getJson('/_beb/talent/applications/bulk/email/' . $id);

        $this->assertSame(401, $get(null, $batch)->getStatusCode());
        $this->assertSame(403, $get($employee, $batch)->getStatusCode(), 'an Employee may not read who a recruiter mailed');
        $this->assertSame(200, $get($recruiter, $batch)->getStatusCode());
        $this->assertSame('finished', $get($recruiter, $batch)->json('data.state'));
        $this->assertSame(404, $get($recruiter, $this->uuid())->getStatusCode());
        $this->assertSame(404, $get($recruiter, 'not-a-uuid')->getStatusCode(), 'the router itself refuses it');
        $this->assertSame(404, $get($strangersRecruiter, $batch)->getStatusCode(), 'another organisation\'s recruiter finds nothing of ours');
    }

    public function test_the_email_route_line_limits_each_person_to_six_batches_a_minute_whatever_the_address(): void
    {
        Route::middleware('profile:admin,hr,recruiter')->group(function () {
            Route::post('_beb/talent/applications/bulk/email', [BulkApplicationController::class, 'sendEmail'])->middleware(ThrottleByTokenOwner::class . ':bulk-email,6,1');
        });
        $rita = $this->bwToken($this->bwPerson('Rita', 22));
        $hema = $this->bwToken($this->hr);

        // a body that fails validation: cheap, and it still counts
        $post = fn (string $token, string $address) => $this->withHeader('Authorization', 'Bearer ' . $token)->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson('/_beb/talent/applications/bulk/email', ['application_ids' => []]);

        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5', '10.0.0.6'] as $address) {
            $this->assertSame(422, $post($rita, $address)->getStatusCode(), $address);
        }

        $seventh = $post($rita, '10.0.0.7');
        $this->assertSame(429, $seventh->getStatusCode(), 'six a minute for one person, from wherever they come');
        $this->assertSame(0, $seventh->json('status'));
        $this->assertSame(422, $post($hema, '10.0.0.1')->getStatusCode(), 'a colleague at an address Rita used is not counted with her');
    }

    public function test_a_double_click_through_the_email_route_line_mails_every_candidate_once(): void
    {
        Route::middleware('profile:admin,hr,recruiter')->group(function () {
            Route::post('_beb/talent/applications/bulk/email', [BulkApplicationController::class, 'sendEmail'])->middleware(ThrottleByTokenOwner::class . ':bulk-email,6,1');
        });
        [$a, $b] = $this->candidates(2);
        $this->bwOpenGate();
        $batch = $this->uuid();
        $token = $this->bwToken($this->hr);

        $post = fn () => $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/_beb/talent/applications/bulk/email', ['application_ids' => [$a, $b], 'subject' => 'Interview', 'body' => 'Please come on Monday.', 'batch_id' => $batch]);

        $first = $post();
        $second = $post();

        $this->assertSame([200, 200], [$first->getStatusCode(), $second->getStatusCode()]);
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo(), 'through the gate, the limit and the controller: each candidate once');
        $this->assertFalse($first->json('data.replayed'));
        $this->assertTrue($second->json('data.replayed'));
        $this->assertSame($first->json('data.results'), $second->json('data.results'));
        $this->assertSame($batch, $second->json('data.batch_id'));
    }

    /* ------------------------------------------------------------------ *
     * Checking a batch
     * ------------------------------------------------------------------ */

    public function test_the_check_says_what_was_sent_failed_and_not_tried_by_name(): void
    {
        $ids = $this->candidates(6);
        $this->bwOpenGate();
        $this->mail->failFor = ['c3@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'];
        $batch = $this->uuid();
        $this->send($ids, $batch);

        [$status, $json] = $this->check($batch);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $data = $json['data'];
        $this->assertSame('finished', $data['state']);
        $this->assertSame($batch, $data['batch_id']);
        $this->assertFalse($data['replayed']);
        $this->assertSame(['sent' => 2, 'not_sent' => 1, 'failed' => 3], $data['counts']);
        $this->assertSame(
            [['Cand1 Person', 'sent'], ['Cand2 Person', 'sent'], ['Cand3 Person', 'failed'], ['Cand4 Person', 'failed'], ['Cand5 Person', 'failed'], ['Cand6 Person', 'not_sent']],
            array_map(fn (array $row) => [$row['name'], $row['result']], $data['results'])
        );
        $this->assertSame([['application_id' => $ids[5], 'name' => 'Cand6 Person']], $data['not_attempted'], 'the stopped batch never tried the last one');
    }

    public function test_the_check_of_a_batch_that_is_running_says_so_and_names_what_is_done_and_what_is_waiting(): void
    {
        $ids = $this->candidates(3);
        $this->bwOpenGate();
        $batch = $this->uuid();

        $during = null;
        $this->mail->whileSending = function (string $address) use (&$during, $batch) {
            if ($address === 'c2@candidates.invalid' && $during === null) {
                $during = $this->check($batch);
            }
        };
        $this->send($ids, $batch);

        $this->assertSame(200, $during[0]);
        $this->assertSame('running', $during[1]['data']['state']);
        $this->assertSame(['sent' => 1, 'not_sent' => 0, 'failed' => 0], $during[1]['data']['counts']);
        $this->assertSame(['Cand1 Person'], array_column($during[1]['data']['results'], 'name'));
        $this->assertSame(['Cand2 Person', 'Cand3 Person'], array_column($during[1]['data']['not_attempted'], 'name'), 'not attempted so far: the one being sent now and the one waiting');
    }

    public function test_the_check_of_a_batch_that_died_says_interrupted_and_names_the_one_in_doubt(): void
    {
        $ids = $this->candidates(4);
        $this->bwOpenGate();
        $batch = $this->crashDuring($ids, function (string $batch, \Closure $take) {
            $this->mail->whileSending = function (string $address) use ($take) {
                if ($address === 'c3@candidates.invalid') {
                    $take();
                }
            };
        });

        $this->later(BulkEmailBatch::ALIVE_SECONDS + 1);
        [$status, $json] = $this->check($batch);

        $this->assertSame(200, $status);
        $this->assertSame('interrupted', $json['data']['state']);
        $this->assertSame(['sent' => 2, 'not_sent' => 0, 'failed' => 1], $json['data']['counts']);
        $this->assertSame(['Cand1 Person', 'Cand2 Person', 'Cand3 Person'], array_column($json['data']['results'], 'name'));
        $this->assertSame('failed', $json['data']['results'][2]['result'], 'the message that was in flight when it stopped may or may not have gone out');
        $this->assertSame(['Cand4 Person'], array_column($json['data']['not_attempted'], 'name'));
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid'], $this->sentTo(), 'looking changes nothing');
    }

    public function test_the_check_answers_404_for_a_batch_that_is_unknown_expired_or_not_ours_and_401_without_a_token(): void
    {
        [$a] = $this->candidates(1);
        $this->bwOpenGate();
        $batch = $this->uuid();
        $this->send([$a], $batch);

        [$status, $json] = $this->check($this->uuid());
        $this->assertSame(404, $status);
        $this->assertSame(['status' => 0, 'message' => 'No batch with this reference was found. A batch is kept for 24 hours.', 'data' => null], $json);

        $this->assertSame(404, $this->check('not-a-uuid')[0]);

        $this->assertSame(401, $this->check($batch, false)[0]);

        $this->later(24 * 3600 + 60);
        $this->assertSame(404, $this->check($batch)[0], 'a batch is kept for 24 hours');
    }

    /* ------------------------------------------------------------------ *
     * Every cache store
     * ------------------------------------------------------------------ */

    /** @return array<string, array{0: string}> */
    public static function cacheStores(): array
    {
        return ['array (the tests)' => ['array'], 'file' => ['file'], 'database (the default of this application)' => ['database']];
    }

    private function useCacheStore(string $store): void
    {
        if ($store === 'file') {
            $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'beb-cache-' . bin2hex(random_bytes(4));
            mkdir($folder);
            $this->cacheFolders[] = $folder;
            config(['cache.stores.file.path' => $folder, 'cache.stores.file.lock_path' => $folder]);
        }

        if ($store === 'database') {
            (require base_path('database/migrations/0001_01_01_000001_create_cache_table.php'))->up();
        }

        config(['cache.default' => $store]);
    }

    #[DataProvider('cacheStores')]
    public function test_the_batch_works_the_same_on_every_cache_store_the_application_may_use(string $store): void
    {
        $this->useCacheStore($store);
        $ids = $this->candidates(3);
        $this->bwOpenGate();
        $batch = $this->uuid();

        // while the first is running the mark is exclusive on this store, and the repeat is refused
        $during = null;
        $fired = false;
        $this->mail->whileSending = function (string $address) use (&$during, &$fired, $ids, $batch) {
            if ($address === 'c2@candidates.invalid' && ! $fired) {
                $fired = true;
                $during = $this->send($ids, $batch);
            }
        };
        [, $first] = $this->send($ids, $batch);
        $this->mail->whileSending = null;

        $this->assertSame(409, $during[0], $store);
        $this->assertSame(['sent' => 3, 'not_sent' => 0, 'failed' => 0], $first['data']['counts'], $store);

        // a repeat of the finished batch is the stored result
        [, $second] = $this->send($ids, $batch);
        $this->assertTrue($second['data']['replayed'], $store);
        $this->assertSame($first['data']['results'], $second['data']['results'], $store);
        $this->assertSame(3, count($this->sentTo()), $store);

        // the check reads it back, and it is kept for 24 hours and not longer
        $this->assertSame('finished', $this->check($batch)[1]['data']['state'], $store);
        $this->later(24 * 3600 + 60);
        $this->assertSame(404, $this->check($batch)[0], $store);
    }

    /* ------------------------------------------------------------------ *
     * One e-mail per address
     * ------------------------------------------------------------------ */

    public function test_one_person_with_two_applications_is_mailed_once_and_the_other_row_says_why(): void
    {
        $a = $this->bwApplication(['first_name' => 'Sana', 'last_name' => 'Rao', 'email' => 'same@candidates.invalid']);
        $b = $this->bwApplication(['first_name' => 'Sana', 'last_name' => 'Rao (second job)', 'email' => ' SAME@Candidates.invalid ']);
        $this->bwOpenGate();

        [, $json] = $this->send([$a, $b], null, 'Hello', 'Dear {candidate_name}');

        $this->assertSame(['same@candidates.invalid'], $this->sentTo(), 'one person, one mail, whatever the capitals and the spaces');
        $this->assertSame('Dear Sana Rao', $this->mail->sent[0]['body'], 'the first application is the one that is mailed');
        $this->assertSame(['sent', 'not_sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame('Same address as Sana Rao, already in this batch.', $json['data']['results'][1]['reason']);
        $this->assertSame(['sent' => 1, 'not_sent' => 1, 'failed' => 0], $json['data']['counts']);
        $this->assertSame([], $json['data']['not_attempted'], 'a duplicate is not a candidate the batch gave up on');
        $this->assertSame(['sent', 'not_sent'], $this->logRows()->pluck('result')->all(), 'and it is logged like every other candidate');
        $this->assertSame('Same address as Sana Rao, already in this batch.', $this->logRows()[1]->reason);
    }

    public function test_the_same_address_in_two_different_batches_is_mailed_in_each(): void
    {
        $a = $this->bwApplication(['email' => 'same@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'same@candidates.invalid']);
        $this->bwOpenGate();

        $this->send([$a]);
        $this->send([$b]);

        $this->assertSame(['same@candidates.invalid', 'same@candidates.invalid'], $this->sentTo(), 'the rule is one e-mail per address in a BATCH');
    }

    public function test_an_address_that_was_tried_and_failed_is_not_tried_again_for_the_same_person_in_the_batch(): void
    {
        $a = $this->bwApplication(['first_name' => 'Sana', 'last_name' => 'Rao', 'email' => 'same@candidates.invalid']);
        $b = $this->bwApplication(['first_name' => 'Sana', 'last_name' => 'Rao 2', 'email' => 'same@candidates.invalid']);
        $this->bwOpenGate();
        $this->mail->failFor = ['same@candidates.invalid'];

        [, $json] = $this->send([$a, $b]);

        $this->assertSame(['same@candidates.invalid'], $this->mail->attempts, 'one attempt: the second row is the same address');
        $this->assertSame(['failed', 'not_sent'], array_column($json['data']['results'], 'result'));
    }

    public function test_an_address_nobody_was_mailed_at_is_not_a_duplicate(): void
    {
        $a = $this->bwApplication(['first_name' => 'Sana', 'email' => 'same@candidates.invalid', 'job_id' => 424242]);
        $b = $this->bwApplication(['first_name' => 'Sana', 'last_name' => 'Rao 2', 'email' => 'same@candidates.invalid']);
        $this->bwOpenGate();

        [, $json] = $this->send([$a, $b], null, 'About {position}', 'Hello');

        $this->assertSame(['not_sent', 'sent'], array_column($json['data']['results'], 'result'), 'the first row had no position, so nothing was sent for it and the second row is the one that goes out');
        $this->assertSame('This candidate has no position on record, so {position} cannot be filled in.', $json['data']['results'][0]['reason']);
        $this->assertSame(['same@candidates.invalid'], $this->sentTo());
    }

    public function test_candidates_without_a_usable_address_are_not_duplicates_of_each_other(): void
    {
        $ids = [
            $this->bwApplication(['email' => null]),
            $this->bwApplication(['email' => '']),
            $this->bwApplication(['email' => 'not-an-address']),
            $this->bwApplication(['email' => 'not-an-address']),
        ];
        $this->bwOpenGate();

        [, $json] = $this->send($ids);

        $this->assertSame(array_fill(0, 4, 'No valid e-mail address.'), array_column($json['data']['results'], 'reason'));
    }

    public function test_a_closed_gate_still_says_the_gates_reason_for_a_duplicate(): void
    {
        $a = $this->bwApplication(['email' => 'same@candidates.invalid']);
        $b = $this->bwApplication(['email' => 'same@candidates.invalid']);

        [, $json] = $this->send([$a, $b]);

        $this->assertSame([], $this->mail->sent);
        $reason = \App\Support\MailGate::reasonForTenant(self::ORG);
        $this->assertSame([$reason, $reason], array_column($json['data']['results'], 'reason'), 'the gate is checked first: nothing is sent, and every candidate is told why');
    }

    /* ------------------------------------------------------------------ *
     * Stopping when the mail server keeps refusing
     * ------------------------------------------------------------------ */

    public function test_three_failures_in_a_row_stop_the_batch_and_the_rest_are_not_tried(): void
    {
        $ids = $this->candidates(6);
        $this->bwOpenGate();
        $this->mail->failFor = ['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid'];

        [$status, $json] = $this->send($ids);

        $this->assertSame(200, $status);
        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid'], $this->mail->attempts, 'the mail server was asked three times, not six');
        $this->assertSame(['failed', 'failed', 'failed', 'not_sent', 'not_sent', 'not_sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame(
            array_fill(0, 3, 'Not tried: the mail server did not accept 3 messages in a row, so the rest of this batch was stopped.'),
            array_column(array_slice($json['data']['results'], 3), 'reason')
        );
        $this->assertSame(['sent' => 0, 'not_sent' => 3, 'failed' => 3], $json['data']['counts']);
        $this->assertSame(
            [['application_id' => $ids[3], 'name' => 'Cand4 Person'], ['application_id' => $ids[4], 'name' => 'Cand5 Person'], ['application_id' => $ids[5], 'name' => 'Cand6 Person']],
            $json['data']['not_attempted']
        );
        $this->assertSame('0 sent, 3 not sent, 3 failed. Sending stopped after 3 failed sends in a row, so 3 candidates were not tried.', $json['message']);
        $this->assertSame(['failed', 'failed', 'failed', 'not_sent', 'not_sent', 'not_sent'], $this->logRows()->pluck('result')->all(), 'every candidate is logged, the ones not tried too');
    }

    public function test_a_repeat_of_a_stopped_batch_does_not_try_the_rest_and_a_new_batch_can(): void
    {
        $ids = $this->candidates(5);
        $this->bwOpenGate();
        $this->mail->failFor = ['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid'];
        $batch = $this->uuid();
        $this->send($ids, $batch);
        $attempts = $this->mail->attempts;

        [, $again] = $this->send($ids, $batch);
        $this->assertTrue($again['data']['replayed']);
        $this->assertSame($attempts, $this->mail->attempts, 'the stored result is returned and nobody is tried');

        $this->mail->failFor = [];
        [, $fresh] = $this->send($ids);
        $this->assertSame(['sent' => 5, 'not_sent' => 0, 'failed' => 0], $fresh['data']['counts'], 'a new batch is a new try');
    }

    public function test_a_success_in_between_starts_the_count_again(): void
    {
        $ids = $this->candidates(6);
        $this->bwOpenGate();
        $this->mail->failFor = ['c1@candidates.invalid', 'c2@candidates.invalid', 'c4@candidates.invalid', 'c5@candidates.invalid'];

        [, $json] = $this->send($ids);

        $this->assertSame(array_map(fn (int $i) => 'c' . $i . '@candidates.invalid', range(1, 6)), $this->mail->attempts, 'two, one that went through, two more, one more: never three in a row');
        $this->assertSame(['failed', 'failed', 'sent', 'failed', 'failed', 'sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame([], $json['data']['not_attempted']);
    }

    public function test_candidates_that_were_never_tried_neither_count_as_failures_nor_reset_the_count(): void
    {
        $a = $this->bwApplication(['email' => 'a@candidates.invalid']);
        $noAddress1 = $this->bwApplication(['email' => null]);
        $b = $this->bwApplication(['email' => 'b@candidates.invalid']);
        $noAddress2 = $this->bwApplication(['email' => null]);
        $c = $this->bwApplication(['email' => 'c@candidates.invalid']);
        $d = $this->bwApplication(['email' => 'd@candidates.invalid']);
        $this->bwOpenGate();
        $this->mail->failFor = ['a@candidates.invalid', 'b@candidates.invalid', 'c@candidates.invalid'];

        [, $json] = $this->send([$a, $noAddress1, $b, $noAddress2, $c, $d]);

        $this->assertSame(['a@candidates.invalid', 'b@candidates.invalid', 'c@candidates.invalid'], $this->mail->attempts, 'three failed sends in a row, whatever sat between them');
        $this->assertSame(['failed', 'not_sent', 'failed', 'not_sent', 'failed', 'not_sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame('No valid e-mail address.', $json['data']['results'][1]['reason'], 'the one without an address says so, not that it was not tried');
        $this->assertSame([$d], array_column($json['data']['not_attempted'], 'application_id'));
    }

    public function test_a_message_held_back_by_the_safety_rules_is_not_a_failure_of_the_mail_server(): void
    {
        $ids = $this->candidates(5);
        $this->bwOpenGate();
        $this->mail->holdFor = ['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid', 'c4@candidates.invalid'];

        [, $json] = $this->send($ids);

        $this->assertCount(5, $this->mail->attempts, 'nobody was left untried');
        $this->assertSame(['not_sent', 'not_sent', 'not_sent', 'not_sent', 'sent'], array_column($json['data']['results'], 'result'));
        $this->assertSame([], $json['data']['not_attempted']);
    }

    public function test_the_count_of_failures_survives_a_crash_and_the_message_in_doubt_is_not_one_of_them(): void
    {
        $ids = $this->candidates(6);
        $this->bwOpenGate();
        $this->mail->failFor = ['c1@candidates.invalid', 'c2@candidates.invalid'];

        // the process died while the third message was being handed over: two failures are behind it, and the third is in doubt
        $batch = $this->crashDuring($ids, function (string $batch, \Closure $take) {
            $this->mail->whileSending = function (string $address) use ($take) {
                if ($address === 'c3@candidates.invalid') {
                    $take();
                }
            };
        });

        $this->mail->failFor = ['c4@candidates.invalid'];
        $this->later(BulkEmailBatch::ALIVE_SECONDS + 1);
        [, $json] = $this->send($ids, $batch);

        $this->assertSame(['c1@candidates.invalid', 'c2@candidates.invalid', 'c3@candidates.invalid', 'c4@candidates.invalid'], $this->mail->attempts, 'the fourth is tried: the one in doubt is not a refusal by the server');
        $this->assertSame(['failed', 'failed', 'failed', 'failed', 'not_sent', 'not_sent'], array_column($json['data']['results'], 'result'), 'the two failures before the crash and the fourth make three in a row: the rest is not tried');
        $this->assertSame([$ids[4], $ids[5]], array_column($json['data']['not_attempted'], 'application_id'));
    }

    /* ------------------------------------------------------------------ *
     * Who is mailed
     * ------------------------------------------------------------------ */

    public function test_a_rejected_or_hired_candidate_is_mailed_like_anyone_else(): void
    {
        $rejected = $this->bwApplication(['email' => 'rej@candidates.invalid', 'status' => 'Rejected']);
        $hired = $this->bwApplication(['email' => 'hired@candidates.invalid', 'status' => 'Hired']);
        $this->bwOpenGate();

        [, $json] = $this->send([$rejected, $hired], null, 'Thank you for applying', 'An answer for you.');

        $this->assertSame(['rej@candidates.invalid', 'hired@candidates.invalid'], $this->sentTo(), 'a rejection mail is a legitimate use of a bulk e-mail: nobody is left out because of their status');
        $this->assertSame(['sent' => 2, 'not_sent' => 0, 'failed' => 0], $json['data']['counts']);
    }
}
