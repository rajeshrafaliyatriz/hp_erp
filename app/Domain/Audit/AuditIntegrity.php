<?php

namespace App\Domain\Audit;

use Illuminate\Support\Facades\DB;

/**
 * TAMPER-EVIDENT, NOT TAMPER-PROOF.
 *
 * `seal()` takes the next run of events that are old enough to be settled (a transaction that is still open could commit a lower id later), computes a SHA-256 digest of
 * their exact stored form (with their field changes), and writes a seal: an HMAC over that digest chained to the previous seal, with a key held in the environment and
 * never in the database. `verify()` recomputes every seal. Changing, adding or deleting a sealed row, or rewriting a seal without the key, makes verify fail.
 *
 * What it does NOT do, said plainly: it cannot see a row deleted from the tail that was never sealed, and somebody holding both the database AND the key can rewrite every
 * seal. Holding the newest seal where the application cannot write is an owner step (docs/platform-services/audit-log/00-PROGRESS.md section 8). Sealing is not part of the
 * write path: no lock, and no scheduler needed for correctness (the health panel shows how many events are not yet sealed).
 */
final class AuditIntegrity
{
    /** An event younger than this is not sealed yet: its transaction may still be open. */
    public const SETTLE_MINUTES = 5;

    private const ROW_COLUMNS = [
        'id', 'event_uuid', 'type', 'sub_institute_id', 'entity_type', 'entity_id', 'actor_id', 'acting_for_id', 'payload', 'metadata', 'correlation_id', 'causation_id',
        'idempotency_key', 'occurred_at', 'recorded_at',
    ];

    /**
     * @return array{sealed: bool, from?: int, to?: int, count?: int, message: string}
     */
    public static function seal(?int $batch = null): array
    {
        $key = self::key();
        $batch ??= (int) config('audit.seal.batch', 1000);
        $last = DB::table('g2g_audit_seal')->orderByDesc('id')->first();
        $from = $last ? (int) $last->to_event_id + 1 : 1;
        $cutoff = now()->subMinutes(self::SETTLE_MINUTES)->format('Y-m-d H:i:s.v');

        $events = DB::table('g2g_event')->where('id', '>=', $from)->orderBy('id')->limit($batch)->get();
        $take = [];

        foreach ($events as $event) {
            if ((string) $event->recorded_at > $cutoff) {
                break; // everything after the first unsettled row waits: a lower id must never join a seal later
            }

            $take[] = $event;
        }

        if ($take === []) {
            return ['sealed' => false, 'message' => 'Nothing to seal: no settled events after the last seal.'];
        }

        $to = (int) end($take)->id;
        $digest = self::digest($take);
        $prev = $last ? (string) $last->seal : '';
        $seal = self::mac($key, $prev, $from, $to, count($take), $digest);

        DB::table('g2g_audit_seal')->insert([
            'sub_institute_id' => 0,
            'from_event_id' => $from,
            'to_event_id' => $to,
            'event_count' => count($take),
            'digest' => $digest,
            'seal' => $seal,
            'prev_seal' => $last ? $prev : null,
            'created_at' => now()->format('Y-m-d H:i:s.v'),
        ]);

        return ['sealed' => true, 'from' => $from, 'to' => $to, 'count' => count($take), 'message' => 'Sealed events ' . $from . ' to ' . $to . ' (' . count($take) . ').'];
    }

    /**
     * @return array{ok: bool, checked: int, problems: list<string>, unsealed: int}
     */
    public static function verify(): array
    {
        $key = self::key();
        $problems = [];
        $checked = 0;
        $prevSeal = '';
        $expectedFrom = 1;

        foreach (DB::table('g2g_audit_seal')->orderBy('id')->get() as $seal) {
            $checked++;
            $label = 'seal ' . $seal->id . ' (events ' . $seal->from_event_id . '-' . $seal->to_event_id . ')';

            if ((int) $seal->from_event_id !== $expectedFrom) {
                $problems[] = $label . ': does not start where the previous seal ended (expected event ' . $expectedFrom . ').';
            }
            if ((string) ($seal->prev_seal ?? '') !== $prevSeal) {
                $problems[] = $label . ': the chain to the previous seal is broken.';
            }

            $events = DB::table('g2g_event')->whereBetween('id', [(int) $seal->from_event_id, (int) $seal->to_event_id])->orderBy('id')->get()->all();

            if (count($events) !== (int) $seal->event_count) {
                $problems[] = $label . ': ' . count($events) . ' events are stored, ' . $seal->event_count . ' were sealed (an event was added or removed).';
            }
            if (self::digest($events) !== (string) $seal->digest) {
                $problems[] = $label . ': the events no longer match their digest (an event or a field change was altered).';
            }
            if (! hash_equals(self::mac($key, $prevSeal, (int) $seal->from_event_id, (int) $seal->to_event_id, (int) $seal->event_count, (string) $seal->digest), (string) $seal->seal)) {
                $problems[] = $label . ': the seal itself does not match (it was rewritten, or the key is not the one used).';
            }

            $prevSeal = (string) $seal->seal;
            $expectedFrom = (int) $seal->to_event_id + 1;
        }

        $unsealed = (int) DB::table('g2g_event')->where('id', '>=', $expectedFrom)->count();

        return ['ok' => $problems === [], 'checked' => $checked, 'problems' => $problems, 'unsealed' => $unsealed];
    }

    /** What the health panel shows. Empty values when the seal table is not on this host. */
    public static function summary(?int $tenantId = null): array
    {
        try {
            $last = DB::table('g2g_audit_seal')->orderByDesc('id')->first();
            $from = $last ? (int) $last->to_event_id + 1 : 1;
            $verify = is_file(self::verifyFile()) ? json_decode((string) file_get_contents(self::verifyFile()), true) : null;

            // A seal covers every organisation's events, but a person sees only their own organisation's count: a platform-wide number is not theirs to read.
            $unsealed = DB::table('g2g_event')->where('id', '>=', $from);

            if ($tenantId !== null) {
                $unsealed->where('sub_institute_id', $tenantId);
            }

            return [
                'unsealed' => (int) $unsealed->count(),
                'last_seal_at' => $last ? \Carbon\Carbon::parse((string) $last->created_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z') : null,
                'last_verify' => is_array($verify) ? ['at' => $verify['at'] ?? null, 'ok' => (bool) ($verify['ok'] ?? false)] : null,
            ];
        } catch (\Throwable) {
            return ['unsealed' => null, 'last_seal_at' => null, 'last_verify' => null];
        }
    }

    public static function verifyFile(): string
    {
        return storage_path('app/audit-verify.json');
    }

    /** SHA-256 over the canonical form of each event and its field changes, in id order. */
    public static function digest(array $events): string
    {
        $context = hash_init('sha256');
        $changes = [];

        if ($events !== [] && AuditSchema::hasChangeTable()) {
            foreach (DB::table('g2g_audit_change')->whereIn('event_id', array_map(fn ($e) => (int) $e->id, $events))->orderBy('event_id')->orderBy('position')->get() as $c) {
                $changes[(int) $c->event_id][] = [$c->position, $c->field_key, $c->field_label, $c->value_type, $c->change_kind, $c->classification, $c->old_raw, $c->new_raw, $c->old_display, $c->new_display];
            }
        }

        foreach ($events as $event) {
            $row = [];

            foreach (array_merge(self::ROW_COLUMNS, AuditSchema::FACT_COLUMNS) as $column) {
                $row[] = isset($event->{$column}) ? (string) $event->{$column} : null; // a column this host lacks is NULL, as it is on an old row
            }

            hash_update($context, json_encode([$row, $changes[(int) $event->id] ?? []], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        }

        return hash_final($context);
    }

    private static function mac(string $key, string $prevSeal, int $from, int $to, int $count, string $digest): string
    {
        return hash_hmac('sha256', implode('|', [$prevSeal, $from, $to, $count, $digest]), $key);
    }

    private static function key(): string
    {
        $key = (string) config('audit.seal.hmac_key', '');

        if ($key === '') {
            throw new \RuntimeException('AUDIT_HMAC_KEY is not set. The key must live in the environment, never in the database.');
        }

        return $key;
    }
}
