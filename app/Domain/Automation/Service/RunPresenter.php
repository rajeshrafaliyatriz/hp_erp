<?php

namespace App\Domain\Automation\Service;

use App\Domain\Automation\Definition\Summary;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Services\Organization\TenantSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A run, in the words of the person reading it: why it ran, what it did, what went wrong, and what happens next.
 *
 * Nothing technical leaves this class: no claim, lease, attempt counter, idempotency key or dedupe key. Times are shown in the organisation's own zone, named,
 * and also given as UTC for any screen that wants to format them itself. The same shape serves the list (without steps) and the detail (with them).
 */
final class RunPresenter
{
    public const STATUS_LABEL = [
        Status::RUN_QUEUED => 'Waiting to start', Status::RUN_RUNNING => 'Running', Status::RUN_WAITING => 'Waiting', Status::RUN_SUCCEEDED => 'Done',
        Status::RUN_FAILED => 'Failed', Status::RUN_CANCELLED => 'Cancelled', Status::RUN_SKIPPED => 'Skipped', Status::RUN_MISSED => 'Missed',
    ];

    private const STEP_LABEL = [
        Status::STEP_PENDING => 'Not started', Status::STEP_RUNNING => 'Running', Status::STEP_WAITING => 'Waiting', Status::STEP_SUCCEEDED => 'Done',
        Status::STEP_FAILED => 'Failed', Status::STEP_SKIPPED => 'Skipped', Status::STEP_RETRY_WAIT => 'Will try again', Status::STEP_CANCELLED => 'Cancelled',
    ];

    public function __construct(private readonly ProviderRegistry $registry)
    {
    }

    /** @return string the organisation's zone name, for showing times */
    public function zone(int $tenant): string
    {
        return (string) (app(TenantSettings::class)->get($tenant, 'org.timezone') ?: config('automation.schedule.fallback_timezone', 'Asia/Kolkata'));
    }

    /**
     * @param  object  $run  a g2g_automation_run row
     * @param  bool  $withSteps  the detail view; the list leaves them out
     * @return array<string, mixed>
     */
    public function present(object $run, ?object $automation, string $zone, bool $withSteps = false): array
    {
        $names = $this->names([(int) ($run->subject_user_id ?? 0), (int) ($run->requested_by ?? 0)]);

        $out = [
            'id' => (int) $run->id,
            'automation' => $automation === null ? null : ['id' => (int) $automation->id, 'name' => (string) $automation->name, 'module' => (string) $automation->module],
            'status' => (string) $run->status,
            'status_label' => self::STATUS_LABEL[$run->status] ?? ucfirst((string) $run->status),
            'trigger_kind' => (string) $run->trigger_kind,
            'why' => $this->why($run, $automation, $zone, $names),
            'subject' => ($run->subject_user_id ?? null) ? ($names[(int) $run->subject_user_id] ?? null) : null,
            'created_at' => $this->time($run->created_at, $zone),
            'scheduled_for' => $this->time($run->scheduled_for, $zone),
            'started_at' => $this->time($run->started_at, $zone),
            'finished_at' => $this->time($run->finished_at, $zone),
            'duration_seconds' => $run->started_at && $run->finished_at ? max(0, Utc::parse($run->finished_at)->getTimestamp() - Utc::parse($run->started_at)->getTimestamp()) : null,
            'summary' => $run->summary,
            'reason' => $run->reason,
            'records_affected' => (int) $run->records_affected,
            'next' => $this->next($run, $zone),
            'can_cancel' => in_array($run->status, Status::RUN_OPEN, true),
            'can_retry' => $run->status === Status::RUN_FAILED && (int) $run->manual_retries < (int) config('automation.limits.max_manual_retries', 5),
        ];

        if ($withSteps) {
            $out['steps'] = $this->steps($run, $zone);
        }

        return $out;
    }

    /** @param  array<int, string>  $names */
    private function why(object $run, ?object $automation, string $zone, array $names): string
    {
        return match ((string) $run->trigger_kind) {
            Status::TRIGGER_SCHEDULE => 'It was due ' . ($run->scheduled_for ? 'at ' . $this->label($run->scheduled_for, $zone) : 'on its schedule') . '.',
            Status::TRIGGER_EVENT => $this->eventWhy($run, $automation),
            default => ($names[(int) ($run->requested_by ?? 0)] ?? 'Someone') . ' pressed Run.',
        };
    }

    private function eventWhy(object $run, ?object $automation): string
    {
        $type = $automation?->trigger_event;
        $def = $type ? $this->registry->trigger((string) $type) : null;

        return ($def === null ? 'Something happened' : $def->label) . ($run->subject_user_id ? ', and it was about ' . ($this->names([(int) $run->subject_user_id])[(int) $run->subject_user_id] ?? 'a person') : '') . '.';
    }

    /** What happens next, if anything: only for a run that is still going. */
    private function next(object $run, string $zone): ?string
    {
        if ($run->status === Status::RUN_WAITING && DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_type', 'approval')->where('status', Status::STEP_WAITING)->exists()) {
            // The wake time of an approval step is only how often it looks again: what the run waits for is an answer.
            return 'It is waiting for a decision. It carries on as soon as someone answers.';
        }
        if ($run->status === Status::RUN_WAITING && $run->wake_at) {
            return 'It will carry on at ' . $this->label($run->wake_at, $zone) . '.';
        }
        if ($run->status === Status::RUN_QUEUED) {
            return $run->not_before ? 'It will start at ' . $this->label($run->not_before, $zone) . '.' : 'It will start within a minute.';
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function steps(object $run, string $zone): array
    {
        $version = DB::table(Tables::VERSION)->where('id', $run->version_id)->value('definition');
        $definition = (array) json_decode((string) $version, true);
        $byKey = [];
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            $byKey[(string) ($step['key'] ?? '')] = $step;
        }

        $rows = DB::table(Tables::STEP)->where('run_id', $run->id)->orderBy('position')->get();
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $seen[$row->step_key] = true;
            $step = $byKey[$row->step_key] ?? ['type' => $row->step_type, 'params' => []];
            // A step that is asleep says when it wakes in the organisation's own zone: the stored text names UTC, which is for the engine, not for a person.
            $result = $row->status === Status::STEP_WAITING && $row->next_attempt_at && $row->step_type !== 'approval'
                ? 'Waiting until ' . $this->label($row->next_attempt_at, $zone) . '.'
                : $row->result;
            $out[] = [
                'key' => $row->step_key,
                'sentence' => ucfirst($this->sentence($step)),
                'status' => $row->status,
                'status_label' => self::STEP_LABEL[$row->status] ?? ucfirst((string) $row->status),
                'result' => $result,
                'error' => $row->error,
                'records_affected' => (int) $row->records_affected,
                'next_attempt_at' => $this->time($row->next_attempt_at, $zone),
                'started_at' => $this->time($row->started_at, $zone),
                'finished_at' => $this->time($row->finished_at, $zone),
            ];
        }
        // Steps the run never reached are listed too, so the person sees the whole workflow, not only the part that happened.
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            if (! isset($seen[(string) ($step['key'] ?? '')])) {
                $out[] = [
                    'key' => $step['key'] ?? '', 'sentence' => ucfirst($this->sentence($step)), 'status' => Status::STEP_PENDING, 'status_label' => 'Not started',
                    'result' => null, 'error' => null, 'records_affected' => 0, 'next_attempt_at' => null, 'started_at' => null, 'finished_at' => null,
                ];
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $step */
    private function sentence(array $step): string
    {
        $text = Summary::sentence(['trigger' => ['kind' => 'manual'], 'steps' => [$step]], $this->registry);

        // "When someone presses Run, tell you." -> "tell you"
        return (string) preg_replace('/^When someone presses Run, /', '', rtrim($text, '.'));
    }

    /** @param  list<int>  $ids @return array<int, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));
        if ($ids === []) {
            return [];
        }

        return DB::table('tbluser')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))])->all();
    }

    /** @return array{utc: string, local: string, label: string}|null */
    private function time(?string $literal, string $zone): ?array
    {
        $at = Utc::parse($literal);
        if ($at === null) {
            return null;
        }

        return ['utc' => $at->format('Y-m-d\TH:i:s\Z'), 'local' => $this->local($at, $zone)->format('Y-m-d\TH:i:sP'), 'label' => $this->label($literal, $zone)];
    }

    private function label(?string $literal, string $zone): string
    {
        $at = Utc::parse($literal);

        return $at === null ? '' : $this->local($at, $zone)->format('D j M Y, g:i A') . ' (' . $zone . ')';
    }

    private function local(CarbonImmutable $at, string $zone): CarbonImmutable
    {
        try {
            return $at->setTimezone($zone);
        } catch (Throwable) {
            return $at;
        }
    }
}
