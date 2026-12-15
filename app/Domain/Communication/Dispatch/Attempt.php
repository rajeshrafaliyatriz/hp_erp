<?php

namespace App\Domain\Communication\Dispatch;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Account\ModuleMap;
use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Driver\DriverMessage;
use App\Domain\Communication\Driver\DriverRegistry;
use App\Domain\Communication\Driver\DriverResult;
use App\Domain\Communication\Resolve\Decision;
use App\Domain\Communication\Resolve\ResolveRequest;
use App\Domain\Communication\Resolve\Resolver;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Send\Gates;
use App\Domain\Communication\Send\WorldBuilder;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Templates;
use Illuminate\Support\Facades\DB;

/**
 * ONE attempt to send ONE stored message (CONTRACT.md section 8). The message is claimed, checked again, sent through its driver, and the outcome is recorded: used inline by
 * Communicator for an interactive send and by the dispatcher for everything that waited.
 *
 *  1. CLAIM. waiting -> sending in one compare-and-set statement (`UPDATE ... WHERE state = 'waiting'`, see Ledger::move), with a lease. Two workers can both look at a row; only one
 *     can win it, so a message is never taken twice. A call that loses, or finds the row not waiting or not yet due, answers null and touches nothing.
 *  2. RE-CHECK. The floor, the mode, the person's switches and the account are looked at AGAIN at send time (the message may have waited for hours, and a person may have switched it
 *     off, the organisation may have moved to watch-only, the account may have been disconnected). If it no longer may go, it ends `not_sent` with the reason, and nothing is sent.
 *  3. SEND, through the driver of the chosen account only.
 *  4. RECORD, in words the honest-states table allows: accepted (never delivered), failed, unknown (a timeout after the request: NEVER retried blindly), held. A failure that can get
 *     better (a dropped connection, a 5xx) goes back to waiting after 2, 10, then 60 minutes, for at most MessageState::MAX_ATTEMPTS tries in all; anything else stays failed.
 */
final class Attempt
{
    public function __construct(
        private readonly Ledger $ledger = new Ledger(),
        private readonly WorldBuilder $worlds = new WorldBuilder(),
        private readonly Resolver $resolver = new Resolver(),
        private readonly Templates $templates = new Templates(),
        private readonly DriverRegistry $drivers = new DriverRegistry(),
        private readonly AccountDirectory $accounts = new AccountDirectory(),
    ) {
    }

    /** @return array{state: string, sentence: string}|null null: not this call's to make (not waiting, not due, expired-and-closed elsewhere, or another worker claimed it first) */
    public function run(int $id, string $worker = 'inline'): ?array
    {
        $result = $this->attempt($id, $worker);

        // a message from a person's own account keeps no words once it has stopped waiting (see PersonalBody)
        if ($result !== null && $result['state'] !== MessageState::WAITING) {
            PersonalBody::forget($id);
        }

        return $result;
    }

    /** @return array{state: string, sentence: string}|null */
    private function attempt(int $id, string $worker): ?array
    {
        $row = DB::table(Ledger::MESSAGE)->where('id', $id)->first();
        $now = Ledger::nowUtc();

        if ($row === null || $row->state !== MessageState::WAITING || $row->source !== 'communicator') {
            return null;
        }

        if ($row->not_before !== null && (string) $row->not_before > $now) {
            return null;
        }

        if ($row->expires_at !== null && (string) $row->expires_at < $now) {
            return $this->close($id, MessageState::NOT_SENT, 'expired', 'This message waited too long to be sent and was not sent.');
        }

        $attempt = (int) $row->attempt + 1;
        $claimed = $this->ledger->move($id, MessageState::SENDING, 'dispatcher', [
            'claimed_by' => mb_substr($worker, 0, 80),
            // how long a claim lasts before the reaper may call the message `unknown` (config communication.dispatch.lease_seconds)
            'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + max(30, (int) config('communication.dispatch.lease_seconds', 300))),
            'attempt' => $attempt,
        ], null, "Attempt {$attempt}.");

        if (! $claimed) {
            return null;
        }

        $tenant = (int) $row->sub_institute_id;
        $channel = (string) $row->channel;
        $userId = $row->recipient_user_id !== null ? (int) $row->recipient_user_id : null;
        $address = (string) ($row->to_address ?? '');

        // ---- 2. the re-check ----------------------------------------------------------------------------------------------------------------------------
        $template = $this->templates->effective($tenant, (string) $row->type_key, $channel);
        $world = $this->worlds->build($tenant, $channel, $userId, $address, null, $id);
        $decision = $this->resolver->resolve($world, new ResolveRequest(
            (string) $row->type_key, $channel, $address, $userId, $row->requested_by !== null ? (int) $row->requested_by : null,
            ModuleMap::mailbox((string) $row->module), $row->account_key !== null ? (string) $row->account_key : null, true, Gates::compliance($channel, $template),
        ));

        if ($decision->outcome !== Decision::SEND) {
            return $this->close($id, MessageState::NOT_SENT, (string) $decision->code(), $decision->sentence());
        }

        if (($refusal = Gates::mailGateRefusal($world, $channel)) !== null) {
            return $this->close($id, MessageState::NOT_SENT, 'mail_gate_off', $refusal);
        }

        $accountKey = (string) $decision->accountKey;
        $driver = $this->drivers->for($accountKey);

        if ($driver === null) {
            return $this->close($id, MessageState::FAILED, 'no_driver', 'There is no way to send through this account yet.');
        }

        // ---- 3. send --------------------------------------------------------------------------------------------------------------------------------------
        $parent = $world->inheritFromParent ? $this->accounts->parentOf($tenant) : null;
        $result = $driver->send(new DriverMessage(
            $tenant, $accountKey, $channel, $address, $row->to_name !== null ? (string) $row->to_name : null,
            $row->subject !== null ? (string) $row->subject : null, (string) $row->body, ModuleMap::mailbox((string) $row->module), $parent,
        ));

        // ---- 4. record ------------------------------------------------------------------------------------------------------------------------------------
        return $this->record($id, $tenant, $accountKey, $attempt, $result);
    }

    /** @return array{state: string, sentence: string} */
    private function record(int $id, int $tenant, string $accountKey, int $attempt, DriverResult $result): array
    {
        $clear = ['claimed_by' => null, 'lease_expires_at' => null, 'account_key' => $accountKey];

        switch ($result->outcome) {
            case DriverResult::ACCEPTED:
                $this->ledger->move($id, MessageState::ACCEPTED, 'dispatcher', $clear + [
                    'provider_message_id' => $result->providerMessageId === null ? null : mb_substr($result->providerMessageId, 0, 191),
                    'sent_at' => Ledger::nowUtc(), 'reason_code' => null, 'reason' => null,
                ], null, 'The provider accepted it.');
                $this->ledger->health($tenant, $accountKey, true);

                return ['state' => MessageState::ACCEPTED, 'sentence' => 'The provider accepted it.'];

            case DriverResult::HELD:
                return $this->close($id, MessageState::NOT_SENT, 'floor_held', $result->sentence, $clear);

            case DriverResult::UNKNOWN:
                $this->ledger->health($tenant, $accountKey, false, $result->sentence);

                return $this->close($id, MessageState::UNKNOWN, 'no_answer', $result->sentence, $clear);

            default:
                $this->ledger->health($tenant, $accountKey, false, Redact::text($result->sentence));

                if ($result->retryable && $attempt < MessageState::MAX_ATTEMPTS) {
                    // minutes to wait before try 2, 3 and 4 (config communication.dispatch.backoff_minutes)
                    $minutes = max(1, (int) (((array) config('communication.dispatch.backoff_minutes', [2, 10, 60]))[$attempt - 1] ?? 60));
                    $this->ledger->move($id, MessageState::WAITING, 'dispatcher', $clear + [
                        'not_before' => gmdate('Y-m-d H:i:s', time() + $minutes * 60),
                        'reason_code' => 'retry_later', 'reason' => Redact::text($result->sentence),
                    ], null, Redact::text($result->sentence, 500));

                    return ['state' => MessageState::WAITING, 'sentence' => "It did not go this time and will be tried again in {$minutes} minutes. " . $result->sentence];
                }

                return $this->close($id, MessageState::FAILED, 'provider_rejected', $result->sentence, $clear);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{state: string, sentence: string}
     */
    private function close(int $id, string $state, string $code, string $sentence, array $extra = []): array
    {
        $this->ledger->move($id, $state, 'dispatcher', $extra + ['reason_code' => mb_substr($code, 0, 40), 'reason' => Redact::text($sentence)], null, Redact::text($sentence, 500));

        return ['state' => $state, 'sentence' => $sentence];
    }
}
