<?php

namespace App\Domain\Automation\Service;

use App\Domain\Automation\Approval\ApprovalSteps;
use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Definition\Summary;
use App\Domain\Automation\Engine\Lifecycle;
use App\Domain\Automation\Engine\RunFactory;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Policy\ScopeAuthority;
use App\Domain\Automation\Policy\Visibility;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Support\Utc;
use App\Domain\Automation\Time\ScheduleCalculator;
use App\Domain\Automation\Time\ScheduleRule;
use App\Services\Organization\TenantSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything a person can DO to a workflow: make it, change it, switch it on and off, run it, stop a run, try a run again.
 *
 * ── THE RULES THIS CLASS HOLDS ──────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   • A DRAFT MAY BE UNFINISHED. Saving a draft stores whatever the person has so far and answers with the problems it sees; nothing is refused for being
 *     incomplete. Switching a workflow ON (activate) and changing a LIVE one both demand a definition with no problems at all.
 *   • A LIVE CHANGE IS A NEW VERSION. Publishing writes an immutable version row; a run that already started keeps the version it started with.
 *   • EVERY ACTION ASKS ScopeAuthority, for the person doing it, with the right matching the verb (add, edit, delete). A personal workflow is its owner's: an
 *     administrator may pause, resume or archive it (governance) but not edit what it says or run it.
 *   • SWITCHING ON NEVER BACK-FILLS. Activating or resuming stamps `activated_at` = now (an event workflow ignores everything before it) and computes the
 *     schedule's `next_fire_at` from now (a schedule never fires for a slot in the past).
 *   • ANOTHER ORGANISATION'S ID IS "NOT FOUND", never "forbidden": the answer must not confirm that it exists.
 */
final class AutomationService
{
    /** What a schedule with no time left in the future is told, by the preview and by the switch-on alike. */
    private const NO_FUTURE_TIME = 'This schedule has no time left in the future, so it would never run.';

    private const RIGHT = ['create' => 'add', 'update' => 'edit', 'activate' => 'edit', 'pause' => 'edit', 'resume' => 'edit', 'run' => 'edit', 'cancel' => 'edit', 'retry' => 'edit', 'archive' => 'delete', 'view' => 'view'];

    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly ?DefinitionValidator $validator = null,
        private readonly ScopeAuthority $authority = new ScopeAuthority(),
        private readonly ScheduleCalculator $calculator = new ScheduleCalculator(),
        private readonly RunFactory $runs = new RunFactory(),
    ) {
    }

    private function validator(): DefinitionValidator
    {
        return $this->validator ?? new DefinitionValidator($this->registry);
    }

    /**
     * Keep the definition validator pure; database-owned LMS references are checked here, where the caller tenant is known.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, string>  $errors
     */
    private function validateCourseReferences(array $definition, int $tenant, array &$errors): void
    {
        $known = [];
        foreach (array_values((array) ($definition['steps'] ?? [])) as $index => $step) {
            if (! is_array($step) || ($step['type'] ?? null) !== 'lms.enrol') {
                continue;
            }

            $path = 'steps.' . $index . '.params.course_id';
            if (array_key_exists($path, $errors)) {
                continue;
            }

            $courseId = $step['params']['course_id'] ?? null;
            if (! is_int($courseId) || $courseId < 1) {
                continue;
            }

            $known[$courseId] ??= DB::table('sub_std_map')
                ->where('id', $courseId)
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->exists();

            if (! $known[$courseId]) {
                $errors[$path] = 'That course does not exist in this organisation. Pick a course from the list.';
            }
        }
    }

    // ─── make and change ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Create a DRAFT. Only the name and the kind of workflow are required; the definition may be unfinished.
     *
     * @param  array<string, mixed>  $input  name, description, module, scope_type, scope_ref, definition, template_key
     * @return array{id: int, problems: array<string, string>}
     */
    public function create(Caller $by, array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $problems = [];
        if ($name === '' || mb_strlen($name) > (int) config('automation.limits.max_name_length', 160)) {
            $problems['name'] = 'Give the workflow a name of up to ' . (int) config('automation.limits.max_name_length', 160) . ' characters.';
        }
        $scopeType = (string) ($input['scope_type'] ?? Status::SCOPE_TENANT);
        if (! in_array($scopeType, Status::SCOPES, true)) {
            $problems['scope_type'] = 'Choose who this workflow is for.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 500) {
            $problems['description'] = 'The description can be at most 500 characters.';
        }
        if ($problems !== []) {
            throw new AutomationInvalid($problems);
        }

        $scopeRef = $this->scopeRef($by, $scopeType, (int) ($input['scope_ref'] ?? 0));
        $checked = $this->validator()->validate((array) ($input['definition'] ?? []), $scopeType, $this->zone($by->tenantId));
        $this->validateCourseReferences($checked['definition'], $by->tenantId, $checked['errors']);
        $module = $this->moduleFor((string) ($input['module'] ?? ''), $checked['modules'], $scopeType);
        $this->assertModuleFits($module, $checked['modules']);
        $recorded = $this->rightModules($module, $checked['modules']);

        $refusal = $this->authority->refusal($by->tenantId, $by->userId, $scopeType, $scopeRef, $recorded, self::RIGHT['create']);
        if ($refusal !== null) {
            throw new AutomationForbidden($refusal);
        }

        $now = Utc::now();
        $definition = $this->withMeta($checked['definition'], $recorded);
        $id = (int) DB::table(Tables::AUTOMATION)->insertGetId([
            'sub_institute_id' => $by->tenantId,
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'module' => $module,
            'scope_type' => $scopeType,
            'scope_ref' => $scopeRef,
            'owner_user_id' => $by->userId,
            'status' => Status::DRAFT,
            'trigger_kind' => (string) ($definition['trigger']['kind'] ?? Status::TRIGGER_MANUAL) ?: Status::TRIGGER_MANUAL,
            'trigger_event' => $definition['trigger']['event'] ?? null,
            'draft_definition' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'template_key' => isset($input['template_key']) ? mb_substr((string) $input['template_key'], 0, 64) : null,
            'created_by' => $by->userId,
            'updated_by' => $by->userId,
            'created_at' => Utc::str($now),
            'updated_at' => Utc::str($now),
        ]);

        Audit::record('automation.created', $by->tenantId, $id, $by->userId, ['name' => $name, 'scope' => $scopeType], 'automation:created:' . $id);

        return ['id' => $id, 'problems' => $checked['errors']];
    }

    /**
     * Change a workflow. A draft is simply re-saved (problems reported, nothing refused). A live or paused one is PUBLISHED as a new version, which needs a
     * definition with no problems; its schedule row follows the new rule.
     *
     * @param  array<string, mixed>  $input  name, description, definition
     * @return array{id: int, problems: array<string, string>, version: ?int}
     */
    public function update(Caller $by, int $id, array $input): array
    {
        $automation = $this->owned($by, $id);
        $this->mayDo($by, $automation, 'update');

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $automation->name;
        if ($name === '' || mb_strlen($name) > (int) config('automation.limits.max_name_length', 160)) {
            throw new AutomationInvalid(['name' => 'Give the workflow a name of up to ' . (int) config('automation.limits.max_name_length', 160) . ' characters.']);
        }
        $description = array_key_exists('description', $input) ? trim((string) $input['description']) : (string) $automation->description;
        if (mb_strlen($description) > 500) {
            throw new AutomationInvalid(['description' => 'The description can be at most 500 characters.']);
        }

        $now = Utc::now();
        $base = ['name' => $name, 'description' => $description === '' ? null : $description, 'updated_by' => $by->userId, 'updated_at' => Utc::str($now)];

        if (! array_key_exists('definition', $input)) {
            DB::table(Tables::AUTOMATION)->where('id', $id)->update($base);

            return ['id' => $id, 'problems' => [], 'version' => null];
        }

        $checked = $this->validator()->validate((array) $input['definition'], (string) $automation->scope_type, $this->zone($by->tenantId));
        $this->validateCourseReferences($checked['definition'], $by->tenantId, $checked['errors']);
        $this->assertModuleFits((string) $automation->module, $checked['modules']);
        $recorded = $this->rightModules((string) $automation->module, $checked['modules']);
        $definition = $this->withMeta($checked['definition'], $recorded);
        $columns = [
            'trigger_kind' => (string) ($definition['trigger']['kind'] ?? '') ?: Status::TRIGGER_MANUAL,
            'trigger_event' => $definition['trigger']['event'] ?? null,
        ];

        if ($automation->status === Status::DRAFT) {
            $refusal = $this->authority->refusal($by->tenantId, $by->userId, (string) $automation->scope_type, (int) $automation->scope_ref, $recorded, self::RIGHT['update']);
            if ($refusal !== null) {
                throw new AutomationForbidden($refusal);
            }
            DB::table(Tables::AUTOMATION)->where('id', $id)->update($base + $columns + ['draft_definition' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);

            return ['id' => $id, 'problems' => $checked['errors'], 'version' => null];
        }

        // Live or paused: a new version, and only if it is whole.
        if ($checked['errors'] !== []) {
            throw new AutomationInvalid($checked['errors']);
        }
        $refusal = $this->authority->refusal($by->tenantId, $by->userId, (string) $automation->scope_type, (int) $automation->scope_ref, $recorded, self::RIGHT['update']);
        if ($refusal !== null) {
            throw new AutomationForbidden($refusal);
        }

        $eventChanged = ($definition['trigger']['kind'] ?? '') === Status::TRIGGER_EVENT && ($definition['trigger']['event'] ?? null) !== $automation->trigger_event;
        $versionNo = DB::transaction(function () use ($automation, $id, $definition, $base, $columns, $by, $now, $eventChanged) {
            $versionNo = $this->publishVersion($automation, $definition, $by->userId, $now);
            DB::table(Tables::AUTOMATION)->where('id', $id)->update($base + $columns + ($eventChanged ? ['activated_at' => Utc::ms($now)] : []));
            $this->syncSchedule((object) ((array) $automation + $columns + ['id' => $id]), $definition, $automation->status === Status::ACTIVE, $now);

            return $versionNo;
        });

        Audit::record('automation.published', $by->tenantId, $id, $by->userId, ['name' => $name, 'version' => $versionNo], 'automation:published:' . $id . ':' . $versionNo);

        return ['id' => $id, 'problems' => [], 'version' => $versionNo];
    }

    // ─── on and off ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Switch a DRAFT on: publish version 1 and start listening or ticking from NOW. Needs a definition with no problems. @return array{id: int, status: string} */
    public function activate(Caller $by, int $id): array
    {
        $automation = $this->owned($by, $id);
        if ($automation->status !== Status::DRAFT) {
            throw new AutomationConflict($automation->status === Status::ACTIVE ? 'This workflow is already on.' : 'Use "Start again" for a paused workflow.');
        }
        $this->mayDo($by, $automation, 'activate');

        $stored = json_decode((string) $automation->draft_definition, true);
        $checked = $this->validator()->validate((array) ($stored ?? []), (string) $automation->scope_type, $this->zone($by->tenantId));
        $this->validateCourseReferences($checked['definition'], $by->tenantId, $checked['errors']);
        if ($checked['errors'] !== []) {
            throw new AutomationInvalid($checked['errors'], 'This workflow is not finished yet.');
        }
        $this->assertModuleFits((string) $automation->module, $checked['modules']);
        $recorded = $this->rightModules((string) $automation->module, $checked['modules']);
        $refusal = $this->authority->refusal($by->tenantId, $by->userId, (string) $automation->scope_type, (int) $automation->scope_ref, $recorded, self::RIGHT['activate']);
        if ($refusal !== null) {
            throw new AutomationForbidden($refusal);
        }

        $definition = $this->withMeta($checked['definition'], $recorded);
        $now = Utc::now();

        DB::transaction(function () use ($automation, $id, $definition, $by, $now) {
            $this->publishVersion($automation, $definition, $by->userId, $now);
            DB::table(Tables::AUTOMATION)->where('id', $id)->update([
                'status' => Status::ACTIVE, 'activated_at' => Utc::ms($now), 'paused_reason' => null, 'draft_definition' => null,
                'trigger_kind' => $definition['trigger']['kind'], 'trigger_event' => $definition['trigger']['event'] ?? null,
                'updated_by' => $by->userId, 'updated_at' => Utc::str($now),
            ]);
            $this->syncSchedule(DB::table(Tables::AUTOMATION)->where('id', $id)->first(), $definition, true, $now);
        });

        Audit::record('automation.activated', $by->tenantId, $id, $by->userId, ['name' => $automation->name], 'automation:activated:' . $id . ':' . $now->format('YmdHis'));

        return ['id' => $id, 'status' => Status::ACTIVE];
    }

    /** @return array{id: int, status: string} */
    public function pause(Caller $by, int $id): array
    {
        $automation = $this->owned($by, $id);
        $this->mayDo($by, $automation, 'pause');
        if ($automation->status !== Status::ACTIVE) {
            throw new AutomationConflict('Only a workflow that is on can be paused.');
        }

        Lifecycle::pause($automation, 'Paused by hand.', $by->userId, false);

        return ['id' => $id, 'status' => Status::PAUSED];
    }

    /**
     * Start a paused workflow again. It does NOT catch up on what it missed while paused: events from the pause are never acted on and the schedule's next time is
     * computed from now.
     *
     * @return array{id: int, status: string}
     */
    public function resume(Caller $by, int $id): array
    {
        $automation = $this->owned($by, $id);
        if ($automation->status !== Status::PAUSED) {
            throw new AutomationConflict('Only a paused workflow can be started again.');
        }
        $this->mayDo($by, $automation, 'resume');

        $version = DB::table(Tables::VERSION)->where('id', $automation->current_version_id)->first();
        $definition = (array) json_decode((string) ($version->definition ?? '[]'), true);
        $now = Utc::now();

        DB::transaction(function () use ($automation, $id, $definition, $by, $now) {
            DB::table(Tables::AUTOMATION)->where('id', $id)->update(['status' => Status::ACTIVE, 'paused_reason' => null, 'activated_at' => Utc::ms($now), 'updated_by' => $by->userId, 'updated_at' => Utc::str($now)]);
            $this->syncSchedule(DB::table(Tables::AUTOMATION)->where('id', $id)->first(), $definition, true, $now);
        });

        Audit::record('automation.resumed', $by->tenantId, $id, $by->userId, ['name' => $automation->name], 'automation:resumed:' . $id . ':' . $now->format('YmdHis'));

        return ['id' => $id, 'status' => Status::ACTIVE];
    }

    /** Archive: soft-delete. The history stays; nothing runs again. */
    public function archive(Caller $by, int $id): void
    {
        $automation = $this->owned($by, $id);
        $this->mayDo($by, $automation, 'archive');

        $now = Utc::now();
        DB::table(Tables::AUTOMATION)->where('id', $id)->update(['status' => Status::ARCHIVED, 'deleted_at' => Utc::str($now), 'updated_by' => $by->userId, 'updated_at' => Utc::str($now)]);
        DB::table(Tables::SCHEDULE)->where('automation_id', $id)->update(['active' => 0, 'updated_at' => Utc::str($now)]);
        // Anything still waiting for the clock is cancelled: an archived workflow must not run again. A question one of those runs put to a person is withdrawn with it.
        ApprovalSteps::withdrawForRuns(DB::table(Tables::RUN)->where('automation_id', $id)->whereIn('status', [Status::RUN_QUEUED, Status::RUN_WAITING])->pluck('id')->map(fn ($i) => (int) $i)->all());
        DB::table(Tables::RUN)->where('automation_id', $id)->whereIn('status', [Status::RUN_QUEUED, Status::RUN_WAITING])
            ->update(['status' => Status::RUN_CANCELLED, 'reason' => 'The workflow was archived.', 'finished_at' => Utc::ms($now), 'updated_at' => Utc::str($now)]);

        Audit::record('automation.archived', $by->tenantId, $id, $by->userId, ['name' => $automation->name], 'automation:archived:' . $id);
    }

    // ─── runs ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Run a workflow by hand. Safe to repeat: the same `$idempotencyKey` (the screen sends one per click) is the same run, so a double click or a retried request
     * starts it once. A manual run is never "late" and ignores the schedule's overlap rule.
     *
     * @return array{run_id: int, created: bool, status: string}
     */
    public function runNow(Caller $by, int $id, ?string $idempotencyKey = null): array
    {
        $automation = $this->owned($by, $id);
        $this->mayDo($by, $automation, 'run');
        if ($automation->status !== Status::ACTIVE) {
            throw new AutomationConflict('Switch the workflow on before running it.');
        }
        if (! in_array($automation->trigger_kind, [Status::TRIGGER_MANUAL, Status::TRIGGER_SCHEDULE], true)) {
            throw new AutomationConflict('A workflow that starts when something happens cannot be run by hand. Use "Try it" to see what it would do.');
        }

        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $idempotencyKey) ?? '';
        $key = 'm:' . ($clean !== '' ? mb_substr($clean, 0, 64) : (string) Str::uuid());

        $made = $this->runs->create($automation, (int) $automation->current_version_id, $key, [
            'trigger_kind' => Status::TRIGGER_MANUAL,
            'requested_by' => $by->userId,
            'subject_user_id' => $automation->scope_type === Status::SCOPE_PERSONAL ? (int) $automation->owner_user_id : null,
            'facts' => [],
        ]);
        if ($made['created']) {
            Audit::record('automation.run_started', $by->tenantId, $id, $by->userId, ['run_id' => $made['id'], 'by' => 'hand'], 'automation:run_started:' . $made['id'], 'automation_run', $made['id']);
        }

        return ['run_id' => (int) $made['id'], 'created' => $made['created'], 'status' => $made['status']];
    }

    /** Stop a run that has not finished. A run that already finished cannot be cancelled. @return array{run_id: int, status: string} */
    public function cancelRun(Caller $by, int $runId): array
    {
        [$run, $automation] = $this->ownedRun($by, $runId);
        $this->mayDo($by, $automation, 'cancel');

        $now = Utc::now();
        $changed = DB::table(Tables::RUN)->where('id', $runId)->whereIn('status', Status::RUN_OPEN)->update([
            'status' => Status::RUN_CANCELLED, 'reason' => 'Cancelled by hand.', 'finished_at' => Utc::ms($now), 'claimed_by' => null, 'lease_expires_at' => null, 'updated_at' => Utc::str($now),
        ]);
        if ($changed === 0) {
            throw new AutomationConflict('This run has already finished.');
        }
        DB::table(Tables::STEP)->where('run_id', $runId)->whereIn('status', [Status::STEP_PENDING, Status::STEP_WAITING, Status::STEP_RETRY_WAIT, Status::STEP_RUNNING])
            ->update(['status' => Status::STEP_CANCELLED, 'finished_at' => Utc::ms($now)]);
        ApprovalSteps::withdrawForRuns([(int) $runId]);

        return ['run_id' => (int) $run->id, 'status' => Status::RUN_CANCELLED];
    }

    /**
     * Try a FAILED run again, from the step that failed (the steps that succeeded are not repeated). At most `max_manual_retries` times by hand.
     *
     * @return array{run_id: int, status: string}
     */
    public function retryRun(Caller $by, int $runId): array
    {
        [$run, $automation] = $this->ownedRun($by, $runId);
        $this->mayDo($by, $automation, 'retry');
        if ($run->status !== Status::RUN_FAILED) {
            throw new AutomationConflict('Only a run that failed can be tried again.');
        }
        if ($automation->status !== Status::ACTIVE) {
            throw new AutomationConflict('Switch the workflow on before trying this run again.');
        }
        if ((int) $run->manual_retries >= (int) config('automation.limits.max_manual_retries', 5)) {
            throw new AutomationConflict('This run has been tried again ' . (int) $run->manual_retries . ' times already. Fix the cause first.');
        }

        $now = Utc::now();
        $changed = DB::table(Tables::RUN)->where('id', $runId)->where('status', Status::RUN_FAILED)->update([
            'status' => Status::RUN_QUEUED, 'reason' => null, 'finished_at' => null, 'not_before' => null, 'wake_at' => null, 'claimed_by' => null, 'lease_expires_at' => null,
            'reaped' => 0, 'manual_retries' => DB::raw('manual_retries + 1'), 'updated_at' => Utc::str($now),
        ]);
        if ($changed === 0) {
            throw new AutomationConflict('This run was changed by someone else a moment ago.');
        }
        DB::table(Tables::STEP)->where('run_id', $runId)->where('status', Status::STEP_FAILED)->update(['status' => Status::STEP_PENDING, 'attempt' => 0, 'error' => null, 'finished_at' => null]);

        return ['run_id' => (int) $run->id, 'status' => Status::RUN_QUEUED];
    }

    // ─── preview (writes nothing) ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What this workflow would be and do, without saving or running anything: the problems, the sentence, the next five times in the schedule's own zone, and for
     * each step how many people it would reach right now.
     *
     * @param  array<string, mixed>  $input  scope_type, scope_ref, definition, sample_user_id (optional: the person an event would be about)
     * @return array<string, mixed>
     */
    public function preview(Caller $by, array $input): array
    {
        $scopeType = (string) ($input['scope_type'] ?? Status::SCOPE_TENANT);
        if (! in_array($scopeType, Status::SCOPES, true)) {
            throw new AutomationInvalid(['scope_type' => 'Choose who this workflow is for.']);
        }
        $scopeRef = $this->scopeRef($by, $scopeType, (int) ($input['scope_ref'] ?? 0));
        $checked = $this->validator()->validate((array) ($input['definition'] ?? []), $scopeType, $this->zone($by->tenantId));
        $this->validateCourseReferences($checked['definition'], $by->tenantId, $checked['errors']);
        $definition = $checked['definition'];
        $now = Utc::now();

        $nextRuns = [];
        if (($definition['trigger']['kind'] ?? '') === Status::TRIGGER_SCHEDULE && ! $this->hasRuleError($checked['errors'])) {
            $rule = ScheduleRule::fromArray((array) $definition['trigger']['rule']);
            foreach ($this->calculator->upcoming($rule, $now, 5) as $at) {
                $local = $at->setTimezone($rule->tz);
                $nextRuns[] = ['utc' => $at->format('Y-m-d\TH:i:s\Z'), 'local' => $local->format('Y-m-d\TH:i:sP'), 'label' => $local->format('D j M Y, g:i A') . ' (' . $rule->tz . ')'];
            }
        }

        $subject = $scopeType === Status::SCOPE_PERSONAL ? $by->userId : (isset($input['sample_user_id']) ? (int) $input['sample_user_id'] : null);
        $resolver = new TargetResolver((int) config('automation.limits.max_people_per_step', 500));
        $steps = [];
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            $row = ['key' => $step['key'] ?? '', 'type' => $step['type'] ?? '', 'sentence' => '', 'reaches' => null, 'note' => null];
            $row['sentence'] = Summary::sentence(['trigger' => ['kind' => 'manual'], 'steps' => [$step]], $this->registry);
            $to = $step['params']['to'] ?? null;
            if (is_string($to) && TargetResolver::isShapeAllowed($to, $scopeType)) {
                try {
                    $row['reaches'] = count($resolver->resolve($to, $by->tenantId, $by->userId, $subject, $scopeType, $scopeRef));
                } catch (ActionRefused $e) {
                    $row['note'] = $e->getMessage();
                }
            }
            $steps[] = $row;
        }

        // The refusal the switch-on would make, said now: a schedule whose every time has passed (a once-only reminder dated earlier today) is complete in every other way.
        $problems = $checked['errors'];
        if (($definition['trigger']['kind'] ?? '') === Status::TRIGGER_SCHEDULE && ! $this->hasRuleError($problems) && $nextRuns === []) {
            $problems['trigger.rule'] = self::NO_FUTURE_TIME;
        }

        return [
            'problems' => $problems,
            'sentence' => Summary::sentence($definition, $this->registry),
            'next_runs' => $nextRuns,
            'steps' => $steps,
            'modules' => $checked['modules'],
        ];
    }

    // ─── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, string>  $errors */
    private function hasRuleError(array $errors): bool
    {
        foreach (array_keys($errors) as $key) {
            if (str_starts_with((string) $key, 'trigger.rule')) {
                return true;
            }
        }

        return false;
    }

    /** The organisation's own zone, from its settings (Asia/Kolkata unless it chose another). */
    private function zone(int $tenant): string
    {
        return (string) (app(TenantSettings::class)->get($tenant, 'org.timezone') ?: config('automation.schedule.fallback_timezone', 'Asia/Kolkata'));
    }

    /** Who a workflow of this scope is about: the owner for personal; the manager for team (an administrator may name another); as given for department and role. */
    private function scopeRef(Caller $by, string $scopeType, int $given): int
    {
        return match ($scopeType) {
            Status::SCOPE_PERSONAL => $by->userId,
            Status::SCOPE_TEAM => $given > 0 && $by->isAdministrator() ? $given : $by->userId,
            Status::SCOPE_DEPARTMENT, Status::SCOPE_ROLE => $given > 0 ? $given : throw new AutomationInvalid(['scope_ref' => $scopeType === Status::SCOPE_ROLE ? 'Choose the role.' : 'Choose the department.']),
            default => 0,
        };
    }

    /**
     * The module attribute: the one the person chose when it fits, else the module the steps use, else `platform` (several modules, or none). A personal
     * workflow is always `platform`: it only reminds its owner or gives them tasks, whichever screen it was started from.
     *
     * @param  list<string>  $used
     */
    private function moduleFor(string $chosen, array $used, string $scopeType): string
    {
        if ($scopeType === Status::SCOPE_PERSONAL || count($used) > 1) {
            return 'platform';
        }
        if (count($used) === 1) {
            return $used[0];
        }

        return in_array($chosen, Status::MODULES, true) ? $chosen : 'platform';
    }

    /**
     * A workflow filed under one module may not use another module's steps: it must be filed as "several modules" (`platform`), which needs the right for each.
     *
     * @param  list<string>  $used
     */
    private function assertModuleFits(string $module, array $used): void
    {
        $others = array_values(array_diff($used, [$module]));
        if ($module !== 'platform' && $others !== []) {
            throw new AutomationInvalid(['module' => 'This workflow uses steps of ' . implode(' and ', $others) . ', so it has to be filed under "Several modules", not under ' . $module . '.']);
        }
    }

    /**
     * The modules whose right is needed: those the steps use, and, for a workflow filed under a module with no module step, that module too.
     *
     * @param  list<string>  $used
     * @return list<string>
     */
    private function rightModules(string $module, array $used): array
    {
        return array_values(array_unique(array_merge($used, $module !== 'platform' ? [$module] : [])));
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $modules
     * @return array<string, mixed>
     */
    private function withMeta(array $definition, array $modules): array
    {
        $definition['meta'] = ['modules' => $modules, 'summary' => Summary::sentence($definition, $this->registry)];

        return $definition;
    }

    /**
     * The workflow, if this person may SEE it. What they cannot see is "not found", whatever they try to do to it: answering "forbidden" would confirm that it
     * exists. Only a workflow they can see can then be refused (403) for lack of the right to change it.
     */
    private function owned(Caller $by, int $id): object
    {
        $q = DB::table(Tables::AUTOMATION . ' as a')->where('a.id', $id);
        Visibility::apply($q, $by, 'a');
        $row = $q->first(['a.*']);
        if ($row === null) {
            throw new AutomationNotFound('There is no such workflow.');
        }

        return $row;
    }

    /** @return array{0: object, 1: object} the run and its workflow, the workflow being one this person may see (archived ones included: their history stays readable) */
    private function ownedRun(Caller $by, int $runId): array
    {
        $q = DB::table(Tables::RUN . ' as r')->join(Tables::AUTOMATION . ' as a', 'a.id', '=', 'r.automation_id')->where('r.id', $runId)->where('r.sub_institute_id', $by->tenantId);
        Visibility::apply($q, $by, 'a', false);
        $run = $q->first(['r.*']);
        $automation = $run === null ? null : DB::table(Tables::AUTOMATION)->where('id', $run->automation_id)->first();
        if ($run === null || $automation === null) {
            throw new AutomationNotFound('There is no such run.');
        }

        return [$run, $automation];
    }

    /**
     * May this person do this to this workflow? A personal workflow is its owner's alone to edit or run; an administrator may only pause, resume or archive it.
     * Everything else asks ScopeAuthority, with the modules the workflow uses and the right that matches the verb.
     */
    private function mayDo(Caller $by, object $automation, string $action, ?array $modules = null): void
    {
        if ($automation->scope_type === Status::SCOPE_PERSONAL && (int) $automation->owner_user_id !== $by->userId) {
            // Somebody else's personal workflow: an administrator may switch it off or remove it (governance), nobody may change what it says or run it.
            if ($by->isAdministrator() && in_array($action, ['pause', 'resume', 'archive'], true)) {
                return;
            }
            throw new AutomationForbidden('This is somebody else\'s personal workflow.');
        }

        $refusal = $this->authority->refusal(
            $by->tenantId, $by->userId, (string) $automation->scope_type, (int) $automation->scope_ref,
            $modules ?? $this->modulesRecorded($automation), self::RIGHT[$action] ?? 'edit',
        );
        if ($refusal !== null) {
            throw new AutomationForbidden($refusal);
        }
    }

    /**
     * What this person may do to this workflow right now, for the buttons: the same checks the actions themselves make (so a button is never offered that the
     * server would refuse), without throwing.
     *
     * @return array{edit: bool, run: bool, pause: bool, archive: bool}
     */
    public function abilities(Caller $by, object $automation, ?array $modules = null, array &$memo = []): array
    {
        $modules ??= $this->modulesRecorded($automation);
        $may = $this->askedOnce($by, $automation, $modules, $memo);

        return [
            'edit' => $may('update'),
            'run' => $may('run') && $automation->status === Status::ACTIVE && in_array($automation->trigger_kind, [Status::TRIGGER_MANUAL, Status::TRIGGER_SCHEDULE], true),
            'pause' => $may($automation->status === Status::PAUSED ? 'resume' : 'pause') && in_array($automation->status, [Status::ACTIVE, Status::PAUSED], true),
            'archive' => $may('archive') && $automation->status !== Status::ARCHIVED,
        ];
    }

    /**
     * What this person may do to the RUNS of this workflow right now, for the buttons on a run (cancel, try again): the checks `cancelRun()` and `retryRun()` make, without
     * throwing. Whether a particular run is open or failed is the run's own business (RunPresenter); this is the person's right, plus, for trying again, that the workflow
     * is switched on (a switched-off workflow answers 409).
     *
     * @return array{cancel: bool, retry: bool}
     */
    public function runAbilities(Caller $by, object $automation, ?array $modules = null, array &$memo = []): array
    {
        $modules ??= $this->modulesRecorded($automation);
        $may = $this->askedOnce($by, $automation, $modules, $memo);

        return ['cancel' => $may('cancel'), 'retry' => $may('retry') && $automation->status === Status::ACTIVE];
    }

    /**
     * "May this person do this to this workflow?" as a function that asks `mayDo()` and remembers the answer. The answer depends only on the workflow's scope, whose it is
     * and the modules it uses, so a page of workflows (or of runs) of the same kind is asked once, not once per row.
     *
     * @param  list<string>  $modules
     * @param  array<string, bool>  $memo
     */
    private function askedOnce(Caller $by, object $automation, array $modules, array &$memo): \Closure
    {
        $key = implode('|', [$automation->scope_type, $automation->scope_ref, $automation->owner_user_id === $by->userId ? 'mine' : 'other', implode(',', $modules)]);

        return function (string $action) use ($by, $automation, $modules, &$memo, $key): bool {
            $slot = $key . '|' . $action;
            if (! array_key_exists($slot, $memo)) {
                try {
                    $this->mayDo($by, $automation, $action, $modules);
                    $memo[$slot] = true;
                } catch (AutomationForbidden) {
                    $memo[$slot] = false;
                }
            }

            return $memo[$slot];
        };
    }

    /** @return list<string> */
    private function modulesRecorded(object $automation): array
    {
        $source = $automation->current_version_id
            ? DB::table(Tables::VERSION)->where('id', $automation->current_version_id)->value('definition')
            : $automation->draft_definition;
        $meta = (array) ((array) json_decode((string) $source, true))['meta'] ?? [];

        return array_values(array_filter((array) ($meta['modules'] ?? []), 'is_string'));
    }

    /**
     * Write the next immutable version of a workflow. Called inside the caller's transaction. @param  array<string, mixed>  $definition
     */
    private function publishVersion(object $automation, array $definition, int $by, \Carbon\CarbonImmutable $now): int
    {
        $next = (int) DB::table(Tables::VERSION)->where('sub_institute_id', $automation->sub_institute_id)->where('automation_id', $automation->id)->max('version_no') + 1;
        $versionId = (int) DB::table(Tables::VERSION)->insertGetId([
            'sub_institute_id' => $automation->sub_institute_id,
            'automation_id' => $automation->id,
            'version_no' => $next,
            'definition' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'summary' => mb_substr((string) ($definition['meta']['summary'] ?? ''), 0, 500),
            'published_by' => $by,
            'published_at' => Utc::ms($now),
        ]);
        DB::table(Tables::AUTOMATION)->where('id', $automation->id)->update(['current_version_id' => $versionId]);

        return $next;
    }

    /**
     * Make the schedule row say what the definition says. For a schedule workflow: the rule, its zone and policies, and `next_fire_at` computed from NOW; for
     * anything else (or a paused workflow) the row is switched off. A schedule with no time left is refused, so a workflow cannot be switched on that will never run.
     *
     * @param  array<string, mixed>  $definition
     */
    private function syncSchedule(object $automation, array $definition, bool $on, \Carbon\CarbonImmutable $now): void
    {
        $trigger = (array) ($definition['trigger'] ?? []);
        if (($trigger['kind'] ?? '') !== Status::TRIGGER_SCHEDULE) {
            DB::table(Tables::SCHEDULE)->where('automation_id', $automation->id)->where('sub_institute_id', $automation->sub_institute_id)->update(['active' => 0, 'next_fire_at' => null, 'updated_at' => Utc::str($now)]);

            return;
        }

        $rule = ScheduleRule::fromArray((array) $trigger['rule']);
        $next = $on ? $this->calculator->next($rule, $now) : null;
        if ($on && $next === null) {
            throw new AutomationInvalid(['trigger.rule' => self::NO_FUTURE_TIME]);
        }

        $settings = (array) ($definition['settings'] ?? []);
        $row = [
            'rule' => json_encode($rule->toArray(), JSON_UNESCAPED_SLASHES),
            'timezone' => $rule->tz,
            'next_fire_at' => $next === null ? null : Utc::str($next),
            'end_at' => null,
            'overlap_policy' => (string) ($settings['overlap'] ?? 'skip'),
            'misfire_policy' => (string) ($settings['misfire'] ?? 'fire_once'),
            'misfire_grace_min' => (int) ($settings['misfire_grace_min'] ?? 60),
            'active' => $on ? 1 : 0,
            'updated_at' => Utc::str($now),
        ];

        $exists = DB::table(Tables::SCHEDULE)->where('automation_id', $automation->id)->where('sub_institute_id', $automation->sub_institute_id)->exists();
        if ($exists) {
            DB::table(Tables::SCHEDULE)->where('automation_id', $automation->id)->where('sub_institute_id', $automation->sub_institute_id)->update($row);
        } else {
            DB::table(Tables::SCHEDULE)->insert($row + ['sub_institute_id' => $automation->sub_institute_id, 'automation_id' => $automation->id, 'fired_count' => 0, 'created_at' => Utc::str($now)]);
        }
    }
}
