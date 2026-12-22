<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Condition\ConditionEvaluator;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\TriggerDef;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turns recorded events into runs of the workflows that listen for them.
 *
 * ── HOW IT SHARES THE EVENT STORE WITHOUT DISTURBING IT ─────────────────────────────────────────────────────────────────────────────────
 *
 * It is one more CONSUMER, named `automation_runner`, on the delivery ledger every other consumer already uses (`g2g_event_delivery`, UNIQUE(event_id, consumer)).
 * It reads, oldest first and bounded by the tick's batch, the events this consumer has not ledgered, but only events of a type some ACTIVE workflow listens for,
 * and only events that happened AFTER the oldest of those workflows was activated (no back-fill: switching a workflow on never replays history). It never
 * touches another consumer's rows, never edits an event, and is not part of `events:react`, so a held or broken reactor cannot stop it.
 *
 * ── EXACTLY ONCE, IN THE ORDER THAT SURVIVES A CRASH ────────────────────────────────────────────────────────────────────────────────────
 *
 * For each event and each workflow it matches, the run is inserted FIRST under `e:<event id>` (UNIQUE(sub_institute_id, automation_id, dedupe_key) absorbs a
 * repeat), and the ledger row is written AFTER. A crash between the two simply makes the next tick read the same event again and have the unique key refuse the
 * duplicate runs; nothing is lost and nothing is doubled.
 *
 * ── WHO AN EVENT IS ABOUT ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The trigger names, in the payload, the PERSON the event is about (its `subjectPath`). Personal, team and department workflows are about people and only match
 * events about their own people; a role workflow matches events about people holding that role; a whole-organisation workflow matches every event of its type.
 */
final class EventIntake
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly RunFactory $runs = new RunFactory(),
        private readonly ConditionEvaluator $conditions = new ConditionEvaluator(),
    ) {
    }

    public static function consumer(): string
    {
        return (string) config('automation.consumer', 'automation_runner');
    }

    /** @return array{events: int, matched: int, runs: int} */
    public function run(CarbonImmutable $now, int $limit, ?int $tenant = null): array
    {
        $stats = ['events' => 0, 'matched' => 0, 'runs' => 0];

        $automations = DB::table(Tables::AUTOMATION)->where('status', Status::ACTIVE)->where('trigger_kind', Status::TRIGGER_EVENT)->whereNull('deleted_at')
            ->whereNotNull('trigger_event')->whereNotNull('activated_at')->when($tenant, fn ($q) => $q->where('sub_institute_id', $tenant))->get();
        if ($automations->isEmpty()) {
            return $stats;
        }

        $types = $automations->pluck('trigger_event')->unique()->values()->all();
        $since = (string) $automations->min('activated_at');
        $consumer = self::consumer();

        $events = DB::table('g2g_event as e')
            ->leftJoin(Tables::DELIVERY . ' as d', function ($join) use ($consumer) {
                $join->on('d.event_id', '=', 'e.id')->where('d.consumer', '=', $consumer);
            })
            ->whereNull('d.id')->whereIn('e.type', $types)->where('e.occurred_at', '>=', $since)
            ->when($tenant, fn ($q) => $q->where('e.sub_institute_id', $tenant))
            ->orderBy('e.occurred_at')->orderBy('e.id')->limit(max(1, $limit))->get(['e.*']);

        foreach ($events as $event) {
            $stats['events']++;
            $made = 0;
            foreach ($automations as $automation) {
                if ($automation->trigger_event !== $event->type || (int) $automation->sub_institute_id !== (int) $event->sub_institute_id) {
                    continue;
                }
                // Never act on an event that happened before this workflow was switched on (or while it was paused: activation is re-stamped on resume).
                if ((string) $automation->activated_at > (string) $event->occurred_at) {
                    continue;
                }
                $stats['matched']++;
                $made += $this->forAutomation($automation, $event);
            }
            $stats['runs'] += $made;

            DB::table(Tables::DELIVERY)->insertOrIgnore([
                'event_id' => (int) $event->id, 'consumer' => $consumer, 'status' => $made > 0 ? 'done' : 'skipped', 'attempts' => 1, 'completed_at' => Utc::str($now),
            ]);
        }

        return $stats;
    }

    /** @return int how many runs this event created for this workflow (0 or 1) */
    private function forAutomation(object $automation, object $event): int
    {
        $trigger = $this->registry->trigger((string) $event->type);
        $version = DB::table(Tables::VERSION)->where('id', $automation->current_version_id)->first();
        if ($trigger === null || $version === null) {
            return 0;
        }
        $definition = json_decode((string) $version->definition, true) ?: [];
        $payload = json_decode((string) $event->payload, true);
        $payload = is_array($payload) ? $payload : [];

        $subject = $this->subjectOf($trigger, $payload, $event);
        if (! $this->scopeMatches($automation, $subject)) {
            return 0;
        }
        if (($definition['trigger']['subject'] ?? 'any') === 'self' && $subject !== (int) $automation->owner_user_id) {
            return 0;
        }

        $facts = $this->factsOf($trigger, $payload, $event);
        if (! $this->conditions->passes((array) ($definition['conditions'] ?? []), $facts)) {
            return 0;
        }

        $made = $this->runs->create($automation, (int) $version->id, 'e:' . $event->id, [
            'trigger_kind' => Status::TRIGGER_EVENT, 'event_id' => (int) $event->id, 'subject_user_id' => $subject, 'facts' => $facts,
        ]);

        return $made['created'] ? 1 : 0;
    }

    /** The person the event is about, if the trigger names one and that person belongs to the event's organisation. */
    private function subjectOf(TriggerDef $trigger, array $payload, object $event): ?int
    {
        if ($trigger->subjectPath === null) {
            return null;
        }
        $id = $trigger->subjectPath === 'entity_id' ? $event->entity_id : data_get($payload, $trigger->subjectPath);
        if (! is_numeric($id) || (int) $id <= 0) {
            return null;
        }

        return DB::table('tbluser')->where('id', (int) $id)->where('sub_institute_id', (int) $event->sub_institute_id)->exists() ? (int) $id : null;
    }

    private function scopeMatches(object $automation, ?int $subject): bool
    {
        $ref = (int) $automation->scope_ref;

        return match ($automation->scope_type) {
            Status::SCOPE_TENANT => true,
            Status::SCOPE_PERSONAL => $subject !== null && $subject === $ref,
            Status::SCOPE_TEAM => $subject !== null && (int) DB::table('tbluser')->where('id', $subject)->value('reporting_manager_id') === $ref,
            Status::SCOPE_DEPARTMENT => $subject !== null && (int) DB::table('tbluser')->where('id', $subject)->value('department_id') === $ref,
            // A role workflow is about the people who hold the role; an event with no person has nobody to compare, and a role workflow may still listen to it.
            Status::SCOPE_ROLE => $subject === null || (int) DB::table('tbluser')->where('id', $subject)->value('user_profile_id') === $ref,
            default => false,
        };
    }

    /**
     * The facts a condition or a `{{word}}` may name: only what the trigger DECLARES (never the whole payload), scalars only, and capped so the run's context stays
     * small by construction. A field marked `internal` is handed to the run too, because a step reads it (the Talent step reads the accepted offer of a hire), but the
     * validator never lets a person's condition or `{{word}}` name it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function factsOf(TriggerDef $trigger, array $payload, object $event): array
    {
        $facts = ['event_type' => (string) $event->type, 'occurred_at' => (string) $event->occurred_at];
        foreach ($trigger->fields as $field) {
            $value = data_get($payload, $field->path ?? $field->key);
            if (is_scalar($value)) {
                $facts[$field->key] = is_string($value) ? mb_substr($value, 0, 500) : $value;
            }
        }

        return $facts;
    }
}
