<?php

namespace App\Domain\Audit;

use App\Services\Events\EventRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One audit event being described. Build it with Audit::event('type') and finish with ->write().
 */
final class AuditEntry
{
    private int $tenant = 0;
    private ?int $actor = null;
    private ?string $actorKind = null;
    private ?string $actorLabel = null;
    private ?string $module = null;
    private ?int $actingFor = null;
    private ?string $entityType = null;
    private ?int $entityId = null;
    private ?string $subjectLabel = null;
    private ?int $subjectUser = null;
    private ?int $subjectDepartment = null;
    /** @var array<string,mixed> */
    private array $before = [];
    /** @var array<string,mixed> */
    private array $after = [];
    /** @var array<string,mixed> */
    private array $with = [];
    private ?string $idempotencyKey = null;
    private ?string $correlation = null;
    private ?string $causation = null;
    private string $outcome = 'success';
    private ?string $reason = null;
    private ?string $occurredAt = null;

    public function __construct(private readonly string $type)
    {
    }

    public function tenant(int $tenantId): self
    {
        $this->tenant = $tenantId;

        return $this;
    }

    /** The caller's resolved user id (NULL = the system). `$kind` only for non-people: workflow, schedule, import, api. */
    public function actor(?int $userId, ?string $kind = null): self
    {
        $this->actor = $userId;
        $this->actorKind = $kind;

        return $this;
    }

    /** The person trying has not signed in (a failed sign-in): they are not "the system" and not a known user. */
    public function anonymous(): self
    {
        $this->actor = null;
        $this->actorKind = 'anonymous';
        $this->actorLabel = 'Someone who was not signed in';

        return $this;
    }

    /** The module KEY (config('audit.modules')) when the type alone cannot say it: only for a generic type such as `http.change`. A catalogue entry normally decides this. */
    public function module(string $key): self
    {
        $this->module = $key;

        return $this;
    }

    public function actingFor(?int $userId): self
    {
        $this->actingFor = $userId;

        return $this;
    }

    /** The record the event is about. `$label` only when the registry cannot name it (config('audit.entity_refs') names the common ones). */
    public function subject(string $entityType, ?int $entityId, ?string $label = null): self
    {
        $this->entityType = $entityType;
        $this->entityId = $entityId;
        $this->subjectLabel = $label;

        return $this;
    }

    /** The PERSON the event is about (the "my activity" and the people-scope filter). */
    public function subjectUser(?int $userId): self
    {
        $this->subjectUser = $userId;

        return $this;
    }

    public function subjectDepartment(?int $departmentId): self
    {
        $this->subjectDepartment = $departmentId;

        return $this;
    }

    /**
     * The values before and after, field by field. Only the fields the catalogue declares for this type are compared; fields absent from BOTH arrays are ignored, and a
     * field you do not pass is never guessed.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    public function change(array $before, array $after): self
    {
        $this->before = $before;
        $this->after = $after;

        return $this;
    }

    /** Extra non-secret facts for the payload and the sentence ({with:KEY}). Secret-looking keys are dropped. */
    public function with(array $facts): self
    {
        $this->with = $facts;

        return $this;
    }

    /** One key per real action (an id the write already produced), never a timestamp: a key that is too coarse silently loses the second real action. */
    public function idempotency(string $key): self
    {
        $this->idempotencyKey = mb_substr($key, 0, 191);

        return $this;
    }

    public function correlation(?string $id, ?string $causation = null): self
    {
        $this->correlation = $id;
        $this->causation = $causation;

        return $this;
    }

    public function at(string $when): self
    {
        $this->occurredAt = $when;

        return $this;
    }

    /** Record that the action FAILED. Call it AFTER the transaction rolled back, or the row rolls back with it. */
    public function failed(string $reason): self
    {
        $this->outcome = 'failure';
        $this->reason = $reason;

        return $this;
    }

    /** Record that the action was REFUSED (no right, wrong tenant). Same rule: after the rollback. */
    public function denied(string $reason): self
    {
        $this->outcome = 'denied';
        $this->reason = $reason;

        return $this;
    }

    /**
     * Write it. Returns the event id, or 0 when the type fails open and the write failed (the event is then in the spool). A type that fails closed throws.
     */
    public function write(): int
    {
        if ($this->tenant <= 0) {
            throw new \InvalidArgumentException('An audit event requires a tenant: ' . $this->type);
        }

        $definition = AuditCatalogue::definition($this->type);

        if ($definition === null && config('audit.strict_catalogue', false)) {
            throw new \InvalidArgumentException('The audit type is not in the catalogue: ' . $this->type);
        }

        $entityType = $this->entityType ?? (string) ($definition['subject'] ?? 'event');
        $changes = ($this->before !== [] || $this->after !== [])
            ? ChangeSet::build($this->before, $this->after, (array) ($definition['fields'] ?? []), $this->tenant)
            : [];
        $with = ChangeSet::scrub($this->with);

        // The payload is the SELF-CONTAINED record: the child table and the columns are derived from it and can be rebuilt.
        $payload = ['v' => 1];

        if ($with !== []) {
            $payload['with'] = $with;
        }
        if ($changes !== []) {
            $payload['changes'] = array_map(function (array $change) {
                unset($change['position']);

                return $change;
            }, $changes);
        }
        if ($this->reason !== null) {
            $payload['reason'] = mb_substr($this->reason, 0, 500);
        }

        $facts = array_filter([
            'outcome' => $this->outcome,
            'module' => $this->module,
            'actor_kind' => $this->actorKind,
            'actor_label' => $this->actorLabel,
            'subject_label' => $this->subjectLabel,
            'subject_user_id' => $this->subjectUser,
            'subject_department_id' => $this->subjectDepartment,
        ], fn ($value) => $value !== null);

        $forSummary = $with + ($this->reason !== null ? ['reason' => $this->reason] : []);

        try {
            AuditFacts::stage($facts, $changes, $forSummary);

            try {
                return (int) app(EventRecorder::class)->record(
                    $this->type, $this->tenant, $entityType, $this->entityId, $this->actor, $payload, null,
                    $this->idempotencyKey, $this->correlation, $this->causation, $this->actingFor, $this->occurredAt
                );
            } catch (QueryException $e) {
                if ($this->idempotencyKey !== null && self::isDuplicate($e)) {
                    // The same action recorded twice is the SAME event, not an error that rolls the business write back.
                    return (int) DB::table('g2g_event')
                        ->where('sub_institute_id', $this->tenant)
                        ->where('idempotency_key', $this->idempotencyKey)
                        ->value('id');
                }

                throw $e;
            }
        } catch (\Throwable $e) {
            if (AuditCatalogue::failsClosed($this->type)) {
                throw $e;
            }

            // A database with no event store at all (an in-memory test database): nothing to write to, and nothing worth keeping in the spool.
            if (self::eventStoreIsAbsent($e)) {
                return 0;
            }

            AuditSpool::push([
                'type' => $this->type, 'tenant' => $this->tenant, 'entity_type' => $entityType, 'entity_id' => $this->entityId,
                'actor' => $this->actor, 'acting_for' => $this->actingFor, 'payload' => $payload, 'idempotency_key' => $this->idempotencyKey,
                'correlation' => $this->correlation, 'causation' => $this->causation,
                'occurred_at' => $this->occurredAt ?? now()->format('Y-m-d H:i:s.v'),
                'facts' => $facts, 'changes' => $changes, 'with' => $forSummary,
            ], $e);

            return 0;
        } finally {
            AuditFacts::clear();
        }
    }

    private static function eventStoreIsAbsent(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return $e instanceof QueryException && stripos($message, 'g2g_event') !== false
            && (stripos($message, 'no such table') !== false || stripos($message, "doesn't exist") !== false || stripos($message, 'base table or view not found') !== false);
    }

    private static function isDuplicate(QueryException $e): bool
    {
        $message = $e->getMessage();

        return (string) $e->getCode() === '23000' && (stripos($message, 'duplicate') !== false || stripos($message, 'unique constraint') !== false);
    }
}
