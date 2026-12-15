<?php

namespace App\Domain\Communication\Resolve;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The resolver's answer: what to do with the message, through which account, not before when, and the whole trace of why (CONTRACT.md section 5).
 *
 *  - `send`     it may go (immediately, or at `notBefore` when quiet hours defer it);
 *  - `capture`  the organisation is in observe mode: record it, send nothing;
 *  - `hold`     the test-only list (the floor, or a sandbox organisation) keeps it back: record it, send nothing;
 *  - `refuse`   a rule says no (a bad address, a switch, a cap, no account ...): it is never sent.
 *
 * `floor` and `mode` are the values the resolver ACTED on (an unreadable setting is shown as the safe reading it was given), so the stored decision never claims a
 * looser setting than the one that applied.
 */
final class Decision
{
    public const SEND = 'send';

    public const CAPTURE = 'capture';

    public const HOLD = 'hold';

    public const REFUSE = 'refuse';

    /** The trace lines that say where a message that may go will go; sentence() prefers them to any other passed line. */
    private const OUTCOME_CODES = ['mode_ok', 'inapp_delivered'];

    /** @param  list<Reason>  $reasons */
    public function __construct(
        public readonly string $outcome,
        public readonly ?string $accountKey,
        public readonly ?DateTimeImmutable $notBefore,
        public readonly array $reasons,
        public readonly string $floor,
        public readonly string $mode,
    ) {
    }

    /**
     * The line that decided. When a line stopped the message, the LAST such line (the resolver stops at the first refusal, so there is one). When nothing stopped it,
     * the first line that says where it goes, or the last line of the trace if none does.
     */
    public function deciding(): ?Reason
    {
        $stopped = null;
        $goes = null;
        foreach ($this->reasons as $reason) {
            if (! $reason->passed) {
                $stopped = $reason;
            } elseif ($goes === null && in_array($reason->code, self::OUTCOME_CODES, true)) {
                $goes = $reason;
            }
        }

        return $stopped ?? $goes ?? ($this->reasons === [] ? null : $this->reasons[array_key_last($this->reasons)]);
    }

    /** The decision in one plain sentence ('' only for a decision with no trace at all). */
    public function sentence(): string
    {
        return $this->deciding()?->sentence ?? '';
    }

    /** The code of the deciding line: what the ledger stores as the reason code. */
    public function code(): ?string
    {
        return $this->deciding()?->code;
    }

    /** @return array{outcome: string, account_key: ?string, not_before: ?string, reasons: list<array{step: string, code: string, sentence: string, passed: bool}>, floor: string, mode: string, sentence: string, code: ?string} */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome,
            'account_key' => $this->accountKey,
            'not_before' => $this->notBefore?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'reasons' => array_map(static fn (Reason $reason): array => $reason->toArray(), $this->reasons),
            'floor' => $this->floor,
            'mode' => $this->mode,
            'sentence' => $this->sentence(),
            'code' => $this->code(),
        ];
    }
}
