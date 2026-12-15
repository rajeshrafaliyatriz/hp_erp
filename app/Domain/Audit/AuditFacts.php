<?php

namespace App\Domain\Audit;

/**
 * THE FACTS WAITING FOR THE NEXT EVENT.
 *
 * `EventRecorder::record()` has a public signature that other classes extend (a test double overrides it), so it cannot grow a parameter. `Audit::event(...)->write()`
 * therefore STAGES what it knows (the module, the labels, the summary, the field changes) here, calls `record()` as every other caller does, and `record()` takes the
 * staged facts out in the same breath. Whatever was not staged is derived by AuditEnrichment, so even a caller that has never heard of the audit log gets a readable row.
 *
 * Single-threaded per request, always cleared in a `finally`: nothing can leak into the next event.
 */
final class AuditFacts
{
    /** @var array{facts: array<string,mixed>, changes: list<array<string,mixed>>, with: array<string,mixed>}|null */
    private static ?array $staged = null;

    /**
     * @param array<string,mixed> $facts   fact column => value (module, tier, subject_label, summary, ...)
     * @param list<array<string,mixed>> $changes  rows built by ChangeSet::build()
     * @param array<string,mixed> $with    extra non-secret facts that belong in the payload
     */
    public static function stage(array $facts, array $changes = [], array $with = []): void
    {
        self::$staged = ['facts' => $facts, 'changes' => $changes, 'with' => $with];
    }

    /** @return array{facts: array<string,mixed>, changes: list<array<string,mixed>>, with: array<string,mixed>}|null  and forgets them */
    public static function take(): ?array
    {
        $staged = self::$staged;
        self::$staged = null;

        return $staged;
    }

    public static function clear(): void
    {
        self::$staged = null;
    }

    public static function pending(): bool
    {
        return self::$staged !== null;
    }
}
