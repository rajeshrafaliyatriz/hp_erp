<?php

namespace App\Domain\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE MOMENT AN EVENT IS WRITTEN IS THE ONLY MOMENT ITS WORDS ARE TRUE.
 *
 * `EventRecorder::record()` calls forInsert() on EVERY event, so each of the ~115 existing writers gets, with no change of its own: the actor's name as it is today, the
 * record's name as it is today, the module, the tier, the real person behind a delegate, one readable sentence, and the request's address and browser. A writer that wants
 * more (the before and after of each field) uses `Audit::event(...)`, which stages those facts here.
 *
 * It NEVER throws and never blocks a record: any failure returns "no facts" and the event is written exactly as it was before this system existed. On a host whose
 * migration has not run it returns "no facts" without a single query beyond one cached information_schema read.
 */
final class AuditEnrichment
{
    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed>|null $metadata
     * @return array{columns: array<string,mixed>, changes: list<array<string,mixed>>}  `columns` are overrides to merge into the g2g_event insert
     */
    public static function forInsert(
        string $type,
        int $tenant,
        string $entityType,
        ?int $entityId,
        ?int $actorId,
        ?int $actingForId,
        array $payload,
        ?array $metadata,
        ?string $correlationId
    ): array {
        $staged = AuditFacts::take(); // always consumed, so a stale stage can never leak into the next event
        $none = ['columns' => [], 'changes' => []];
        AuditContext::markRecorded();

        try {
            $present = AuditSchema::factColumns();

            if ($present === []) {
                return $none;
            }

            $s = (array) ($staged['facts'] ?? []);
            $changes = (array) ($staged['changes'] ?? []);
            $with = (array) ($staged['with'] ?? []);
            $definition = AuditCatalogue::definition($type);
            $columns = [];

            // The real person behind a delegate: the caller may say so, else the delegate's own row does.
            $home = $actingForId ?? ($actorId !== null ? LabelRegistry::homeUserOf($actorId) : null);

            if ($actingForId === null && $home !== null) {
                $columns['acting_for_id'] = $home;
            }

            $kind = (string) ($s['actor_kind'] ?? ($actorId === null ? 'system' : ($home !== null ? 'delegate' : 'user')));
            $actorLabel = $s['actor_label'] ?? ($actorId !== null ? LabelRegistry::user($actorId) : self::systemLabel());
            $actingLabel = $home !== null ? LabelRegistry::user($home) : null;
            $subjectLabel = $s['subject_label'] ?? self::subjectLabel($entityType, $entityId, $tenant);
            $subjectUser = $s['subject_user_id'] ?? (in_array($entityType, (array) config('audit.person_entities', []), true) ? $entityId : null);

            // In a branch the sentence names the human, not the synthetic account they work as.
            $speaker = $kind === 'delegate' && $actingLabel !== null ? $actingLabel . ' (group administrator)' : ($actorLabel ?? 'The system');
            // A writer that never heard of the audit log staged no `with`: its payload's plain values (secrets scrubbed) are what a sentence like "{with:reason}" reads.
            $sentenceWith = $with + ChangeSet::scrub(array_filter($payload, fn ($value) => is_scalar($value)));
            $summary = $s['summary'] ?? self::summary($definition, $type, $speaker, $actingLabel, $subjectLabel, $changes, $sentenceWith, $payload);
            $complete = $changes !== [] || ($definition['changes'] ?? null) === false;

            $facts = [
                'module' => $s['module'] ?? AuditCatalogue::moduleFor($type),
                'sub_module' => $s['sub_module'] ?? ($definition['sub_module'] ?? null),
                'tier' => $s['tier'] ?? AuditCatalogue::tierFor($type),
                'outcome' => $s['outcome'] ?? ($definition['outcome'] ?? 'success'),
                'actor_kind' => $kind,
                'actor_label' => self::cut($actorLabel, 160),
                'acting_for_label' => self::cut($actingLabel, 160),
                'subject_label' => self::cut($subjectLabel, 255),
                'subject_user_id' => $subjectUser,
                'subject_department_id' => $s['subject_department_id'] ?? null,
                'summary' => self::cut($summary, 500),
                'data_quality' => $s['data_quality'] ?? ($complete ? 'full' : 'partial'),
            ];

            foreach ($facts as $column => $value) {
                if (in_array($column, $present, true)) {
                    $columns[$column] = $value;
                }
            }

            // The request's own facts go in the metadata the table already has for them; what the caller put there stays.
            $meta = $metadata ?? [];

            if (! isset($meta['ctx'])) {
                $context = AuditContext::capture();

                if ($context !== []) {
                    $meta['ctx'] = $context;
                    $columns['metadata'] = json_encode($meta);
                }
            }

            if ($correlationId === null) {
                $columns['correlation_id'] = AuditContext::requestId();
            }

            return ['columns' => $columns, 'changes' => $changes];
        } catch (\Throwable $e) {
            Log::debug('Audit enrichment skipped: ' . $e->getMessage());

            return $none;
        }
    }

    /** After the event row exists: its per-field changes, in the same transaction. A failure here loses nothing (the payload carries them too). */
    public static function afterInsert(int $eventId, int $tenant, array $audit): void
    {
        $changes = (array) ($audit['changes'] ?? []);

        if ($changes === [] || $eventId <= 0 || ! AuditSchema::hasChangeTable()) {
            return;
        }

        try {
            $now = now()->format('Y-m-d H:i:s.v');
            $rows = array_map(fn (array $change) => $change + [
                'sub_institute_id' => $tenant,
                'event_id' => $eventId,
                'created_at' => $now,
            ], $changes);

            DB::table('g2g_audit_change')->insert($rows);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function subjectLabel(string $entityType, ?int $entityId, int $tenant): ?string
    {
        $ref = ((array) config('audit.entity_refs', []))[$entityType] ?? null;

        return $ref !== null && $entityId !== null ? LabelRegistry::reference((string) $ref, $entityId, $tenant) : null;
    }

    private static function systemLabel(): string
    {
        $command = AuditContext::command();

        return $command === null ? 'System' : 'System (' . $command . ')';
    }

    private static function cut(?string $text, int $max): ?string
    {
        return $text === null ? null : mb_substr($text, 0, $max);
    }

    /**
     * @param array<string,mixed>|null $definition
     * @param list<array<string,mixed>> $changes
     * @param array<string,mixed> $with
     * @param array<string,mixed> $payload
     */
    private static function summary(?array $definition, string $type, string $speaker, ?string $actingFor, ?string $subject, array $changes, array $with, array $payload): string
    {
        if (isset($definition['summary_payload']) && is_callable($definition['summary_payload'])) {
            $stored = (string) json_encode($payload);
            $text = (string) call_user_func($definition['summary_payload'], $stored);

            if ($text !== '' && $text !== $stored) {
                return $speaker . ' ' . lcfirst($text);
            }
        }

        $label = AuditCatalogue::label($type);

        if (isset($definition['summary']) && is_string($definition['summary'])) {
            return SummaryRenderer::render($definition['summary'], [
                'actor' => $speaker, 'acting_for' => $actingFor, 'subject' => $subject, 'label' => $label, 'changes' => $changes, 'with' => $with,
            ]);
        }

        return $label . ($subject !== null && $subject !== '' ? ': ' . $subject : '') . '. By ' . $speaker . '.';
    }
}
