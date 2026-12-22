<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Dispatch\Heartbeat;
use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The strip across the top of the Communication page (CONTRACT.md 9 and 9b item 10): is the delivery clock running, what the safety rule and the organisation's mode mean, how
 * many accounts are ready, and what happened to the last seven days of messages.
 *
 * The clock is read from its own pulse (`Heartbeat`), not assumed: nothing on any server proves that one runs until it writes a tick, so "never" and "stopped" are honest answers
 * and the sentence says what that means for messages that have to wait.
 */
final class OverviewService
{
    /** The seven counts the strip shows. A message that is being sent counts as waiting, and one that bounced back counts as failed (no way of sending reports a bounce today). */
    public const COUNTED = ['waiting', 'accepted', 'delivered', 'read', 'failed', 'not_sent', 'unknown'];

    public function __construct(private readonly AccountDirectory $accounts = new AccountDirectory(), private readonly Heartbeat $heartbeat = new Heartbeat())
    {
    }

    /**
     * @param  array{view: bool, add: bool, edit: bool, delete: bool}  $can
     * @return array<string, mixed>
     */
    public function build(int $tenant, string $zone, array $can): array
    {
        $rows = $this->accounts->rows($tenant, $zone);
        $ready = count(array_filter($rows, static fn (array $row): bool => $row['state'] === 'connected'));
        $floor = RulesService::floor();

        return [
            'clock' => $this->clock(),
            'floor' => ['state' => $floor['state'], 'why' => $floor['sentence'] . ' ' . $floor['why'], 'sentence' => $floor['sentence']],
            'mode' => RulesService::mode($tenant),
            'accounts' => ['connected' => $ready, 'needs_attention' => count($rows) - $ready],
            'messages_7d' => $this->lastSevenDays($tenant),
            'can' => $can,
        ];
    }

    /** @return array{state: string, last_tick_at: ?string, seconds_since: ?int, sentence: string} */
    public function clock(): array
    {
        $beat = $this->heartbeat->status();
        $ago = $beat['last_tick_at'] === null ? null : preg_replace('/ ago$/', '', (string) When::ago($beat['last_tick_at']));

        $sentence = match ($beat['state']) {
            'running' => "The delivery clock is running; it last ran {$ago} ago.",
            'late' => "The delivery clock is late: it last ran {$ago} ago. Waiting messages will be sent when it catches up.",
            'stopped' => "The delivery clock has stopped: it last ran {$ago} ago. Messages that have to wait will not be sent until it runs again.",
            default => 'The delivery clock has never run on this server. Messages that have to wait will not be sent until it does.',
        };

        return [
            'state' => $beat['state'],
            'last_tick_at' => $beat['last_tick_at'] === null ? null : (new \DateTimeImmutable($beat['last_tick_at'], new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'seconds_since' => $beat['seconds_since'],
            'sentence' => $sentence,
        ];
    }

    /** @return array<string, int> */
    private function lastSevenDays(int $tenant): array
    {
        $counts = array_fill_keys(self::COUNTED, 0);

        try {
            $rows = DB::table(Ledger::MESSAGE)
                ->where('sub_institute_id', $tenant)
                ->where('created_at', '>=', now('UTC')->subDays(7)->format('Y-m-d H:i:s'))
                ->groupBy('state')
                ->selectRaw('state, COUNT(*) as c')
                ->pluck('c', 'state');
        } catch (Throwable) {
            return $counts;
        }

        foreach ($rows as $state => $count) {
            $key = match ((string) $state) {
                'sending' => 'waiting',
                'bounced' => 'failed',
                default => (string) $state,
            };

            if (isset($counts[$key])) {
                $counts[$key] += (int) $count;
            }
        }

        return $counts;
    }
}
