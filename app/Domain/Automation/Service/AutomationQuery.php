<?php

namespace App\Domain\Automation\Service;

use App\Domain\Automation\Engine\Heartbeat;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Policy\Visibility;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Support\Utc;
use App\Domain\Automation\Time\ScheduleCalculator;
use App\Domain\Automation\Time\ScheduleRule;
use App\Support\RoleKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a person may SEE of the workflows: lists, one workflow, runs, the clock's health, and what the builder needs to offer.
 *
 * ── WHO SEES WHAT (CONTRACT.md section 8) ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * An administrator sees every workflow of the organisation. Anyone else sees: the ones they own; team workflows of the team they manage; department workflows
 * of a department they head (an HR role sees every department's); and organisation-wide or role workflows of a module they hold the right for. Another
 * organisation's workflows are never visible and an id from another organisation is "not found", never "forbidden". The same rule filters the run history, so a
 * run is visible exactly when its workflow is.
 *
 * Reading never writes anything and never needs the clock to be alive.
 */
final class AutomationQuery
{
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly AutomationService $service,
        private readonly ScheduleCalculator $calculator = new ScheduleCalculator(),
    ) {
    }

    // ─── workflows ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $filters  module, scope, status, trigger, q, mine, page, limit
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, has_more: bool}
     */
    public function list(Caller $by, array $filters = []): array
    {
        $q = DB::table(Tables::AUTOMATION . ' as a');
        $this->visible($q, $by, 'a');

        foreach (['module' => 'a.module', 'scope' => 'a.scope_type', 'status' => 'a.status', 'trigger' => 'a.trigger_kind'] as $filter => $column) {
            if (isset($filters[$filter]) && $filters[$filter] !== '') {
                $q->where($column, (string) $filters[$filter]);
            }
        }
        if (! empty($filters['mine'])) {
            $q->where('a.owner_user_id', $by->userId);
        }
        if (isset($filters['q']) && trim((string) $filters['q']) !== '') {
            $q->where('a.name', 'like', '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filters['q'])) . '%');
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $total = (clone $q)->count();
        $rows = $q->orderByRaw("CASE a.status WHEN 'active' THEN 0 WHEN 'paused' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END")->orderByDesc('a.id')
            ->forPage($page, $limit)->get(['a.*']);

        return ['rows' => $this->rows($rows->all(), $by), 'total' => $total, 'page' => $page, 'per_page' => $limit, 'has_more' => $page * $limit < $total];
    }

    /** @return array<string, mixed> */
    public function show(Caller $by, int $id): array
    {
        $q = DB::table(Tables::AUTOMATION . ' as a')->where('a.id', $id);
        $this->visible($q, $by, 'a');
        $automation = $q->first(['a.*']);
        if ($automation === null) {
            throw new AutomationNotFound('There is no such workflow.');
        }

        $row = $this->rows([$automation], $by)[0];
        $definition = $this->definitionOf($automation);
        $zone = (new RunPresenter($this->registry))->zone($by->tenantId);

        $schedule = DB::table(Tables::SCHEDULE)->where('automation_id', $id)->where('sub_institute_id', $by->tenantId)->first();
        $nextRuns = [];
        if ($schedule !== null && $automation->status === Status::ACTIVE) {
            try {
                $rule = ScheduleRule::fromArray((array) json_decode((string) $schedule->rule, true));
                foreach ($this->calculator->upcoming($rule, Utc::now(), 5) as $at) {
                    $local = $at->setTimezone($rule->tz);
                    $nextRuns[] = ['utc' => $at->format('Y-m-d\TH:i:s\Z'), 'label' => $local->format('D j M Y, g:i A') . ' (' . $rule->tz . ')'];
                }
            } catch (Throwable) {
                $nextRuns = [];
            }
        }

        $versions = DB::table(Tables::VERSION)->where('automation_id', $id)->where('sub_institute_id', $by->tenantId)->orderByDesc('version_no')->limit(50)->get(['id', 'version_no', 'summary', 'published_by', 'published_at']);
        $people = $this->names($versions->pluck('published_by')->all());

        return $row + [
            'definition' => $definition,
            'is_draft' => $automation->status === Status::DRAFT,
            'timezone' => $schedule->timezone ?? $zone,
            'schedule' => $schedule === null ? null : [
                'next_fire_at' => $this->iso($schedule->next_fire_at), 'last_fire_at' => $this->iso($schedule->last_fire_at), 'fired_count' => (int) $schedule->fired_count,
                'overlap' => $schedule->overlap_policy, 'misfire' => $schedule->misfire_policy, 'misfire_grace_min' => (int) $schedule->misfire_grace_min, 'finished' => (int) $schedule->active === 0 && $schedule->next_fire_at === null && $automation->status === Status::ACTIVE,
            ],
            'next_runs' => $nextRuns,
            'versions' => $versions->map(fn ($v) => ['version' => (int) $v->version_no, 'summary' => $v->summary, 'by' => $people[(int) $v->published_by] ?? null, 'at' => $this->iso($v->published_at)])->all(),
            'problems' => $automation->status === Status::DRAFT ? $this->problemsOf($definition, $automation) : [],
            'paused_reason' => $automation->paused_reason,
        ];
    }

    // ─── runs ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $filters  automation_id, status, from, to, page, limit
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, has_more: bool}
     */
    public function runs(Caller $by, array $filters = []): array
    {
        $q = DB::table(Tables::RUN . ' as r')->join(Tables::AUTOMATION . ' as a', 'a.id', '=', 'r.automation_id');
        $this->visible($q, $by, 'a', false);
        $q->where('r.sub_institute_id', $by->tenantId);

        if (! empty($filters['automation_id'])) {
            $q->where('r.automation_id', (int) $filters['automation_id']);
        }
        if (! empty($filters['status'])) {
            $q->where('r.status', (string) $filters['status']);
        }
        if (! empty($filters['from'])) {
            $q->where('r.created_at', '>=', Utc::str(Utc::parse((string) $filters['from']) ?? Utc::now()->subDays(30)));
        }
        if (! empty($filters['to'])) {
            $q->where('r.created_at', '<=', Utc::str(Utc::parse((string) $filters['to']) ?? Utc::now()));
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 25)));
        $total = (clone $q)->count();
        $runs = $q->orderByDesc('r.id')->forPage($page, $limit)->get(['r.*', 'a.name as a_name', 'a.module as a_module', 'a.trigger_event as a_event']);

        $presenter = new RunPresenter($this->registry);
        $zone = $presenter->zone($by->tenantId);
        $rows = $runs->map(function ($run) use ($presenter, $zone) {
            $automation = (object) ['id' => $run->automation_id, 'name' => $run->a_name, 'module' => $run->a_module, 'trigger_event' => $run->a_event];

            return $presenter->present($run, $automation, $zone);
        })->all();

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $limit, 'has_more' => $page * $limit < $total];
    }

    /** @return array<string, mixed> */
    public function run(Caller $by, int $runId): array
    {
        $q = DB::table(Tables::RUN . ' as r')->join(Tables::AUTOMATION . ' as a', 'a.id', '=', 'r.automation_id')->where('r.id', $runId)->where('r.sub_institute_id', $by->tenantId);
        $this->visible($q, $by, 'a', false);
        $run = $q->first(['r.*', 'a.name as a_name', 'a.module as a_module', 'a.trigger_event as a_event']);
        if ($run === null) {
            throw new AutomationNotFound('There is no such run.');
        }

        $presenter = new RunPresenter($this->registry);

        return $presenter->present($run, (object) ['id' => $run->automation_id, 'name' => $run->a_name, 'module' => $run->a_module, 'trigger_event' => $run->a_event], $presenter->zone($by->tenantId), true);
    }

    // ─── clock and catalogue ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function health(Caller $by): array
    {
        $now = Utc::now();
        $status = Heartbeat::status($now, $by->tenantId);
        $status['message'] = match ($status['status']) {
            'running' => 'The clock is running.',
            'late' => 'The clock is running late. Workflows may start a few minutes after their time.',
            'stopped' => 'The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.',
            default => 'The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server.',
        };

        return $status;
    }

    /** What the builder offers. @return array<string, mixed> */
    public function registry(Caller $by): array
    {
        $catalogue = $this->registry->catalogue();
        $zone = (new RunPresenter($this->registry))->zone($by->tenantId);

        return $catalogue + [
            'scopes' => array_map(static fn (string $s) => ['key' => $s, 'targets' => array_keys(TargetResolver::wordsFor($s))], Status::SCOPES),
            'timezone' => $zone,
            'zones' => $this->zones($zone),
            'templates' => array_map(static fn (array $t) => $t, (new Templates($this->registry))->all($zone)),
            'limits' => ['max_steps' => (int) config('automation.limits.max_steps'), 'max_people_per_step' => (int) config('automation.limits.max_people_per_step')],
            'roles' => RoleKey::ALL,
        ];
    }

    // ─── internals ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The one visibility rule, shared with every action (see Visibility). */
    private function visible(Builder $q, Caller $by, string $alias, bool $notDeleted = true): void
    {
        Visibility::apply($q, $by, $alias, $notDeleted);
    }

    /**
     * The list rows, with everything a row needs fetched in a few queries for the whole page (never one query per row).
     *
     * @param  list<object>  $automations
     * @return list<array<string, mixed>>
     */
    private function rows(array $automations, Caller $by): array
    {
        if ($automations === []) {
            return [];
        }
        $ids = array_map(static fn ($a) => (int) $a->id, $automations);
        $presenter = new RunPresenter($this->registry);
        $zone = $presenter->zone($by->tenantId);

        $owners = $this->names(array_map(static fn ($a) => (int) $a->owner_user_id, $automations));
        $departments = DB::table('hrms_departments')->whereIn('id', array_map(static fn ($a) => (int) $a->scope_ref, array_filter($automations, static fn ($a) => $a->scope_type === Status::SCOPE_DEPARTMENT)))->pluck('department', 'id')->all();
        $profiles = DB::table('tbluserprofilemaster')->whereIn('id', array_map(static fn ($a) => (int) $a->scope_ref, array_filter($automations, static fn ($a) => $a->scope_type === Status::SCOPE_ROLE)))->pluck('name', 'id')->all();

        $versionIds = array_values(array_filter(array_map(static fn ($a) => (int) $a->current_version_id, $automations)));
        $versions = $versionIds === [] ? collect() : DB::table(Tables::VERSION)->whereIn('id', $versionIds)->get(['id', 'summary', 'definition'])->keyBy('id');

        $lastIds = DB::table(Tables::RUN)->selectRaw('MAX(id) as id')->whereIn('automation_id', $ids)->groupBy('automation_id')->pluck('id')->all();
        $last = $lastIds === [] ? collect() : DB::table(Tables::RUN)->whereIn('id', $lastIds)->get(['id', 'automation_id', 'status', 'created_at', 'finished_at'])->keyBy('automation_id');

        $since = Utc::str(Utc::now()->subDays(7));
        $counts = DB::table(Tables::RUN)->whereIn('automation_id', $ids)->where('created_at', '>=', $since)->selectRaw('automation_id, status, COUNT(*) as n')->groupBy('automation_id', 'status')->get();
        $week = [];
        foreach ($counts as $c) {
            $week[(int) $c->automation_id][(string) $c->status] = (int) $c->n;
        }

        $schedules = DB::table(Tables::SCHEDULE)->whereIn('automation_id', $ids)->get(['automation_id', 'next_fire_at', 'timezone'])->keyBy('automation_id');

        $out = [];
        $memo = [];
        foreach ($automations as $a) {
            $version = $versions->get((int) $a->current_version_id);
            $source = $version !== null ? (array) json_decode((string) $version->definition, true) : (array) json_decode((string) $a->draft_definition, true);
            $modules = array_values(array_filter((array) ($source['meta']['modules'] ?? []), 'is_string'));
            $lastRun = $last->get((int) $a->id);
            $w = $week[(int) $a->id] ?? [];
            $next = $schedules->get((int) $a->id);
            $failedLast = $lastRun !== null && $lastRun->status === Status::RUN_FAILED;

            $out[] = [
                'id' => (int) $a->id,
                'name' => (string) $a->name,
                'description' => $a->description,
                'module' => (string) $a->module,
                'modules' => $modules,
                'scope_type' => (string) $a->scope_type,
                'scope_label' => $this->scopeLabel($a, $owners, $departments, $profiles),
                'owner' => ['id' => (int) $a->owner_user_id, 'name' => $owners[(int) $a->owner_user_id] ?? null],
                'status' => (string) $a->status,
                'trigger_kind' => (string) $a->trigger_kind,
                'sentence' => (string) ($version->summary ?? ($source['meta']['summary'] ?? '')),
                'last_run' => $lastRun === null ? null : ['id' => (int) $lastRun->id, 'status' => (string) $lastRun->status, 'status_label' => RunPresenter::STATUS_LABEL[$lastRun->status] ?? $lastRun->status, 'at' => $this->iso($lastRun->finished_at ?? $lastRun->created_at)],
                'next_run_at' => $next !== null && $a->status === Status::ACTIVE ? $this->iso($next->next_fire_at) : null,
                'runs_7d' => ['done' => $w[Status::RUN_SUCCEEDED] ?? 0, 'failed' => $w[Status::RUN_FAILED] ?? 0, 'other' => array_sum($w) - ($w[Status::RUN_SUCCEEDED] ?? 0) - ($w[Status::RUN_FAILED] ?? 0)],
                'needs_attention' => $a->status === Status::PAUSED || $failedLast,
                'paused_reason' => $a->paused_reason,
                'can' => $this->service->abilities($by, $a, $modules, $memo),
                'zone' => $next->timezone ?? $zone,
            ];
        }

        return $out;
    }

    /** @param  array<int, string>  $owners  @param  array<int, string>  $departments  @param  array<int, string>  $profiles */
    private function scopeLabel(object $a, array $owners, array $departments, array $profiles): string
    {
        return match ($a->scope_type) {
            Status::SCOPE_PERSONAL => 'Just ' . ((int) $a->owner_user_id === (int) $a->scope_ref ? 'the owner' : 'one person'),
            Status::SCOPE_TEAM => ($owners[(int) $a->scope_ref] ?? 'A manager') . '\'s team',
            Status::SCOPE_DEPARTMENT => 'Department: ' . ($departments[(int) $a->scope_ref] ?? 'removed'),
            Status::SCOPE_ROLE => 'Role: ' . ($profiles[(int) $a->scope_ref] ?? 'removed'),
            default => 'Whole organisation',
        };
    }

    /** @return array<string, mixed> the workflow's definition: the published one, or the draft being worked on */
    private function definitionOf(object $a): array
    {
        $source = $a->current_version_id ? DB::table(Tables::VERSION)->where('id', $a->current_version_id)->value('definition') : $a->draft_definition;
        $definition = (array) json_decode((string) $source, true);
        unset($definition['meta']['modules']);

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, string>
     */
    private function problemsOf(array $definition, object $a): array
    {
        $checked = (new \App\Domain\Automation\Definition\DefinitionValidator($this->registry))->validate($definition, (string) $a->scope_type, (new RunPresenter($this->registry))->zone((int) $a->sub_institute_id));

        return $checked['errors'];
    }

    /** @param  list<mixed>  $ids @return array<int, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('tbluser')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))])->all();
    }

    private function iso(?string $literal): ?string
    {
        return Utc::parse($literal)?->format('Y-m-d\TH:i:s\Z');
    }

    /** The zones a person can choose from: the organisation's own first, then the ones this product's users live in. @return list<string> */
    private function zones(string $own): array
    {
        $common = ['Asia/Kolkata', 'Asia/Dubai', 'Asia/Singapore', 'Asia/Kathmandu', 'Asia/Karachi', 'Asia/Dhaka', 'Asia/Colombo', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Chicago', 'America/Los_Angeles', 'Australia/Sydney', 'Pacific/Auckland', 'UTC'];

        return array_values(array_unique(array_merge([$own], $common)));
    }
}
