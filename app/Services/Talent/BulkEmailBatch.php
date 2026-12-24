<?php

namespace App\Services\Talent;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a bulk e-mail batch remembers between requests (23 Dec 2026, cold review of the Recruitment screen): who it has been sent to, who it has not, and whether it is still going.
 *
 * ── WHY IT IS REMEMBERED ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A bulk e-mail used to be one request that sent up to 50 messages in a loop and answered at the end. A double click, or a retry after a time-out, sent every message again; and if
 * PHP stopped in the middle (`set_time_limit(300)`, a killed worker) nobody could tell who had been mailed. The screen now makes a `batch_id` (a UUID) once per dialog opening and
 * sends it with the request. The batch writes down what it has done after EVERY recipient, so:
 *   - a repeat of a finished batch gets the stored answer and sends nothing (`replayed`);
 *   - a repeat while the first is still going is refused (409);
 *   - a repeat after the first one died sends only the recipients that are not done, and never the one that was being handed to the mail server when it died (that one may have
 *     gone out: it is reported as "in doubt" and not sent again);
 *   - `GET .../bulk/email/{batch_id}` can say what was sent, failed and not tried so far.
 *
 * ── WHERE, AND WHY NOT A TABLE ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * In the cache, keyed by organisation AND batch id (so another organisation's request with the same id is a different batch and cannot see this one), for 24 hours: no migration, on
 * every store the application may use (database, file, redis; the array store in tests). Only `Cache::add` (the running mark: it succeeds for one caller) and `Cache::put` / `get` /
 * `forget` are used: no tags and no atomic locks, which not every store has. The durable record of what each candidate was sent is still `talent_candidate_messages`.
 *
 * ── THE RUNNING MARK ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A request takes the mark first (`claim`) and does everything else under it. The mark is renewed by every write of the record (`save`: once or twice per recipient), expires ALIVE_SECONDS after the last sign of
 * life, and is let go of when the request ends. A process that dies leaves the mark behind and it runs out: that is how a crash is told from "still going".
 *
 * ── THE STATE ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A plain array (it must survive any cache store and any later deploy):
 *   batch_id, fingerprint (what the request was: the same id with another message is not a repeat), status ('running' | 'finished'),
 *   ids (everybody asked for, in the order asked), names (id => name, null when there is no such candidate), results (one row per candidate with an outcome: application_id, name,
 *   result, reason), not_tried (the ids a stopped batch left alone; they are in `results` too), current (the id being handed to the mail server RIGHT NOW: written BEFORE the send),
 *   failed_in_a_row, addresses (sha1 of an address already tried in this batch => the name of the candidate it was tried for: the raw address is never kept), mail_open, logged.
 */
final class BulkEmailBatch
{
    /** How long a batch is remembered: long enough for a retry the next morning, short enough that the cache does not fill up with them. */
    public const KEEP_HOURS = 24;

    /** A batch counts as going while it showed a sign of life (a recipient answered) in the last this many seconds; a longer silence means the process is gone. */
    public const ALIVE_SECONDS = 180;

    /** This many failed sends in a row stop the batch: a mail server that refuses three messages in a row is not going to accept the other forty-seven. */
    public const STOP_AFTER_FAILURES = 3;

    public const NOT_TRIED = 'Not tried: the mail server did not accept ' . self::STOP_AFTER_FAILURES . ' messages in a row, so the rest of this batch was stopped.';

    public const IN_DOUBT = 'The system stopped while this message was being sent, so it may or may not have reached the candidate. It was not sent again.';

    private readonly string $holder;

    public function __construct(private readonly int $tenant, private readonly string $batchId)
    {
        $this->holder = (string) Str::uuid();
    }

    public function id(): string
    {
        return $this->batchId;
    }

    // ── where it is kept ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public static function stateKey(int $tenant, string $batchId): string
    {
        return 'talent:bulk-email:' . $tenant . ':' . strtolower($batchId);
    }

    public static function runKey(int $tenant, string $batchId): string
    {
        return self::stateKey($tenant, $batchId) . ':running';
    }

    /** @return array<string, mixed>|null */
    public static function load(int $tenant, string $batchId): ?array
    {
        $state = Cache::get(self::stateKey($tenant, $batchId));

        return is_array($state) && isset($state['ids'], $state['results']) ? $state : null;
    }

    /**
     * Writes the record, but only for the request that holds the batch; writing it is also the sign of life after every recipient (the mark is renewed). A request that was too slow
     * and lost the batch to another one must not write its own, older copy over that one's progress: the other request would then send to people twice. It is refused instead, and
     * what it had finished since its last write is not on the record (the request that took over finds the message it was sending marked "in doubt").
     *
     * @param  array<string, mixed>  $state
     *
     * @throws BulkBatchRefused when another request holds the batch now
     */
    public function save(array $state): void
    {
        if (! $this->holdsIt()) {
            throw BulkBatchRefused::takenOver();
        }

        Cache::put(self::stateKey($this->tenant, $this->batchId), $state, now()->addHours(self::KEEP_HOURS));
    }

    // ── the running mark ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Takes the mark. False when somebody else holds it (the batch is going). */
    public function claim(): bool
    {
        return Cache::add(self::runKey($this->tenant, $this->batchId), $this->holder, self::ALIVE_SECONDS);
    }

    /**
     * Is the mark still mine? Renews it (a sign of life), and takes it again when it ran out (a very slow send) and nobody else took it. False when another request holds it now:
     * this one must stop, or both would be sending. Every write of the record asks (save()), and a message is only ever handed over after the write that says it is about to be.
     */
    private function holdsIt(): bool
    {
        $key = self::runKey($this->tenant, $this->batchId);
        $holder = Cache::get($key);

        if ($holder === $this->holder) {
            Cache::put($key, $this->holder, self::ALIVE_SECONDS);

            return true;
        }

        return $holder === null && Cache::add($key, $this->holder, self::ALIVE_SECONDS);
    }

    /** Lets go of the mark, if it is still mine. A failure here is not worth losing the answer for: the mark runs out by itself. */
    public function release(): void
    {
        try {
            $key = self::runKey($this->tenant, $this->batchId);

            if (Cache::get($key) === $this->holder) {
                Cache::forget($key);
            }
        } catch (Throwable) {
            // runs out by itself
        }
    }

    public static function isGoing(int $tenant, string $batchId): bool
    {
        return Cache::has(self::runKey($tenant, $batchId));
    }

    // ── the state ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<int>  $ids
     * @param  array<int, string|null>  $names
     * @return array<string, mixed>
     */
    public static function fresh(string $batchId, string $fingerprint, array $ids, array $names, bool $mailOpen): array
    {
        return [
            'batch_id' => strtolower($batchId),
            'fingerprint' => $fingerprint,
            'status' => 'running',
            'ids' => $ids,
            'names' => $names,
            'results' => [],
            'not_tried' => [],
            'current' => null,
            'failed_in_a_row' => 0,
            'addresses' => [],
            'mail_open' => $mailOpen,
            'logged' => true,
        ];
    }

    /** The key two spellings of one address share ("Asha@x.com " and "asha@X.com"): lower case and trimmed, and hashed so that no address is kept in the cache. */
    public static function addressKey(string $address): string
    {
        return sha1(mb_strtolower(trim($address), 'UTF-8'));
    }

    /**
     * Writes down what became of one candidate, and that nobody is being sent to any more.
     *
     * @param  array<string, mixed>  $state
     */
    public static function settle(array &$state, int $id, string $result, ?string $reason): void
    {
        $state['results'][] = ['application_id' => $id, 'name' => $state['names'][$id] ?? null, 'result' => $result, 'reason' => $reason];
        $state['current'] = null;
    }

    /**
     * A batch that stopped while a message was being handed to the mail server does not know whether it went out. It is written down as failed, with the sentence that says so, and it
     * is NOT sent again: a message that may have been delivered twice is worse than one that was not delivered and says so. It does not count as a refusal by the mail server.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function settleInDoubt(array $state): array
    {
        $id = $state['current'] ?? null;

        if ($id !== null) {
            self::settle($state, (int) $id, 'failed', self::IN_DOUBT);
        }

        return $state;
    }

    /**
     * What the screen is told about a state: everything the e-mail endpoint has always answered (`batch_id`, `counts`, `mail_open`, `results`, `logged`), plus `replayed` (this is a
     * stored answer being repeated) and `not_attempted` (by name: the candidates a stopped batch left alone and, while a batch is still going or has died, the ones it has not reached).
     *
     * @param  array<string, mixed>  $state
     * @return array{batch_id:string, counts:array{sent:int, not_sent:int, failed:int}, mail_open:bool, results:list<array<string, mixed>>, logged:bool, replayed:bool, not_attempted:list<array{application_id:int, name:?string}>}
     */
    public static function present(array $state, bool $replayed): array
    {
        $byId = [];
        foreach ($state['results'] as $row) {
            $byId[(int) $row['application_id']] = $row;
        }

        $notTried = array_flip(array_map('intval', $state['not_tried']));
        $counts = ['sent' => 0, 'not_sent' => 0, 'failed' => 0];
        $results = [];
        $notAttempted = [];

        foreach ($state['ids'] as $id) {
            $id = (int) $id;

            if (isset($byId[$id])) {
                $results[] = $byId[$id];
                $counts[$byId[$id]['result']]++;
            }

            if (! isset($byId[$id]) || isset($notTried[$id])) {
                $notAttempted[] = ['application_id' => $id, 'name' => $state['names'][$id] ?? null];
            }
        }

        return [
            'batch_id' => $state['batch_id'],
            'counts' => $counts,
            // a batch that did send something found the gate open, whatever it says now
            'mail_open' => (bool) $state['mail_open'] || $counts['sent'] > 0,
            'results' => $results,
            'logged' => (bool) $state['logged'],
            'replayed' => $replayed,
            'not_attempted' => $notAttempted,
        ];
    }
}
