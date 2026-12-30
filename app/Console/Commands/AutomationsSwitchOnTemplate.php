<?php

namespace App\Console\Commands;

use App\Domain\Automation\Definition\Summary;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\AutomationInvalid;
use App\Domain\Automation\Service\AutomationService;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\TargetResolver;
use App\Services\Organization\TenantSettings;
use App\Support\Competency\PlanOverdue;
use App\Support\RoleKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Switches a ready-made workflow on for ONE organisation, the way an administrator does from the Workflows screen (make it from the template, then switch it on), for the hosts
 * where nobody can click: the live pilot, and the proof on dev. A DRY RUN unless --apply is given.
 *
 *   php artisan automations:switch-on-template competency.plan_overdue_follow_up --tenant=6 --owner=123            (dry run: says what would happen, writes nothing)
 *   php artisan automations:switch-on-template competency.plan_overdue_follow_up --tenant=6 --owner=123 --apply
 *
 * ── WHAT IT DOES, AND WHY IT GOES THROUGH THE SERVICE ───────────────────────────────────────────────────────────────────────────────────
 *
 * `--apply` calls the same AutomationService the API calls: `create()` with the template's own definition and its key (so the list can say "started from a ready-made one"),
 * then `activate()`. Nothing is inserted by hand, so the workflow gets the same checks as a clicked one (the definition is validated, the owner must be allowed to own it, a
 * version is published, `activated_at` is stamped). Both calls run in ONE transaction: a switch-on that fails half way leaves nothing behind, not a draft nobody asked for.
 *
 * ── ONLY ONE COPY, AND RUNNING IT AGAIN CHANGES NOTHING ─────────────────────────────────────────────────────────────────────────────────
 *
 * An organisation already has the workflow when a workflow with this template key exists there that is not archived. Then nothing is written and the exit code is 0, whatever its
 * status (a paused or draft copy is somebody's choice; the command says so and leaves it). The check is made again INSIDE the transaction, after taking a lock on the
 * organisation's own row, so two people running --apply at the same moment still make one workflow, not two.
 *
 * ── THE OWNER ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A workflow runs with its owner's access (CONTRACT.md section 8), so `--owner` must be an active administrator OF THAT ORGANISATION: switched on (`tbluser.status` is 1 or 0,
 * never the word 'active'), not deleted, and an administrator by RoleKey (never by a raw role_key column: 30 of 42 live profiles have none).
 *
 * ── THE DRY RUN'S FIRST-RUN COUNT ───────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Switching on never replays history: the workflow only hears events recorded AFTER it is on. For `competency.plan_overdue_follow_up` those events come from the morning sweep
 * (`competency:scan-overdue-plans --within-days=30`), so the number that matters before anybody says "go" is how many plans the NEXT sweep will announce, because each one tells a
 * manager and gives HR a task. It is counted here with SQL written from the rule's text in PlanOverdue's docblock (open: status active or overdue and no `completed_at`; not rejected
 * at approval; due strictly before today; and, from the sweep's own docblock, a person who is an active member of the plan's organisation), and NOT with PlanOverdue::isOverdue, so
 * a mistake in that method shows up as two numbers that disagree. The 30 days are the sweep's window: if routes/console.php changes it, change PLAN_WINDOW_DAYS with it.
 *
 * ── THE LIVE DATABASE ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Without --database the command uses the default connection (on the live server that IS the live database; on a developer machine it is dev). From another machine the live
 * connection is only used when `--database=live` and `--apply` are given together, so a dry run can never be pointed at it by a typo; the dry run for live is run on the live server.
 */
class AutomationsSwitchOnTemplate extends Command
{
    /** How far back the daily sweep looks: `competency:scan-overdue-plans --within-days=30` in routes/console.php (and the command's own default). */
    private const PLAN_WINDOW_DAYS = 30;

    /** One sweep examines at most this many plans, oldest first (its `--limit` default). */
    private const PLAN_SWEEP_LIMIT = 1000;

    /** The two connection names that read the live database's settings (config/database.php: `live` and `db3` both use DB3_*). */
    private const LIVE_CONNECTIONS = ['live', 'db3'];

    protected $signature = 'automations:switch-on-template
        {template : The ready-made workflow, for example competency.plan_overdue_follow_up}
        {--tenant= : The organisation (sub_institute_id) to switch it on for}
        {--owner= : The user id of an active administrator of that organisation, who will own the workflow}
        {--database= : Connection name; the default connection when omitted. The live connection is only used together with --apply}
        {--apply : Make the workflow and switch it on (default: say what would happen and write nothing)}';

    protected $description = 'Switch a ready-made workflow on for one organisation (create it from its template, then activate it). Dry run unless --apply; running it again changes nothing.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $request = $this->request($apply);
        if ($request === null) {
            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        try {
            if ($request['database'] !== null) {
                DB::setDefaultConnection($request['database']);
            }

            return $this->switchOnForOrganisation($request, $apply);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /**
     * A plain sentence when this connection may not be used for this run, else null. It looks at the NAME only (never opens a connection), so it can be checked without a database.
     */
    public static function connectionRefusal(?string $name, bool $apply): ?string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }
        if (config('database.connections.' . $name) === null) {
            return "There is no database connection called '{$name}'.";
        }
        if (in_array(strtolower($name), self::LIVE_CONNECTIONS, true) && ! $apply) {
            return "The live database is only used together with --apply, so a dry run cannot be pointed at it from here. Run the dry run on the live server itself, without --database.";
        }

        return null;
    }

    /**
     * What was asked for, checked without touching the database. Null after the reason was printed.
     *
     * @return array{template: string, tenant: int, owner: int, database: string|null}|null
     */
    private function request(bool $apply): ?array
    {
        $template = trim((string) $this->argument('template'));
        if ($template === '') {
            $this->refuse('Say which ready-made workflow to switch on, for example competency.plan_overdue_follow_up.');

            return null;
        }
        foreach (['tenant' => 'the organisation', 'owner' => 'the administrator who will own the workflow'] as $option => $what) {
            $value = $this->option($option);
            if (! is_string($value) || ! ctype_digit($value) || (int) $value <= 0) {
                $this->refuse("--{$option} must be the id of {$what} (a whole number above 0). Nothing was done.");

                return null;
            }
        }

        $database = trim((string) $this->option('database'));
        $refusal = self::connectionRefusal($database, $apply);
        if ($refusal !== null) {
            $this->refuse($refusal);

            return null;
        }

        return ['template' => $template, 'tenant' => (int) $this->option('tenant'), 'owner' => (int) $this->option('owner'), 'database' => $database === '' ? null : $database];
    }

    /** @param  array{template: string, tenant: int, owner: int, database: string|null}  $request */
    private function switchOnForOrganisation(array $request, bool $apply): int
    {
        ['template' => $key, 'tenant' => $tenant, 'owner' => $ownerId] = $request;

        $this->line(($apply ? 'APPLY' : 'DRY RUN') . ' on connection ' . DB::getDefaultConnection() . ' (database ' . DB::connection()->getDatabaseName() . ')'
            . ($apply ? '.' : ': nothing is written. Add --apply to switch it on.'));

        $organisation = DB::table('school_setup')->where('id', $tenant)->whereNull('deleted_at')->first();
        if ($organisation === null) {
            return $this->refuse("There is no organisation {$tenant} in this database, so nothing was switched on. Check the number in the organisation list.");
        }

        $registry = ProviderRegistry::shared();
        $zone = $this->zone($tenant);
        $templates = new Templates($registry);
        $template = $templates->find($key, $zone);
        if ($template === null) {
            $offered = array_values(array_map(static fn (array $t) => $t['key'], array_filter($templates->all($zone), static fn (array $t) => $t['scope_type'] === Status::SCOPE_TENANT)));

            return $this->refuse("There is no ready-made workflow called '{$key}' here. For a whole organisation you can use: " . ($offered === [] ? '(none)' : implode(', ', $offered)) . '.');
        }
        if ($template['scope_type'] !== Status::SCOPE_TENANT) {
            return $this->refuse("'{$key}' is for one person, one team or one department, not for a whole organisation, so it is started from the Workflows screen and not here.");
        }

        $owner = DB::table('tbluser')->where('id', $ownerId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->first(['id', 'first_name', 'last_name', 'user_profile_id']);
        if ($owner === null || RoleKey::forUserId($ownerId) !== 'administrator') {
            return $this->refuse("User {$ownerId} is not an active administrator of organisation {$tenant}, so they cannot own the workflow. Give --owner the id of an administrator of that organisation who is switched on.");
        }
        $caller = new Caller($ownerId, $tenant, (int) $owner->user_profile_id, 'administrator');
        $service = new AutomationService($registry);
        $definition = (array) $template['definition'];

        $name = trim((string) ($organisation->SchoolName ?? ''));
        $this->newLine();
        $this->line(sprintf('Organisation   %d%s', $tenant, $name === '' ? '' : ' (' . $name . ')'));
        $this->line(sprintf('Ready-made     %s: "%s"', $key, $template['title']));
        $this->line(sprintf('Owner          user %d, %s (an active administrator of this organisation)', $ownerId, trim(trim((string) $owner->first_name) . ' ' . trim((string) $owner->last_name))));
        $this->line('It does        ' . Summary::sentence($definition, $registry));
        $this->line('Who it reaches');
        foreach (array_values((array) ($definition['steps'] ?? [])) as $i => $step) {
            $this->line(sprintf('  %d. %s', $i + 1, $this->stepLine((array) $step, $registry, $tenant)));
        }

        $copy = $this->existingCopy($tenant, $key);
        $this->line('Already there  ' . ($copy === null ? 'no copy exists in this organisation' : $this->copyLine($copy)));

        foreach ($this->firstRun($key, $definition, $tenant) as $line) {
            $this->line($line);
        }

        // What the switch-on would refuse, said now (the same check `activate()` makes), so a dry run that looks fine is one that can be applied.
        $problems = $service->preview($caller, ['scope_type' => Status::SCOPE_TENANT, 'definition' => $definition])['problems'];
        if ($problems !== []) {
            foreach ($problems as $field => $sentence) {
                $this->error("Cannot be switched on ({$field}): {$sentence}");
            }

            return self::FAILURE;
        }

        if ($copy !== null) {
            $this->newLine();
            $this->info(($apply ? 'Already there: nothing was written.' : 'Dry run: a copy is already there, so --apply would write nothing.') . ' Running it again changes nothing.');

            return self::SUCCESS;
        }
        if (! $apply) {
            $this->newLine();
            $this->info('Dry run: nothing was written. Run again with --apply to switch it on.');

            return self::SUCCESS;
        }

        return $this->make($service, $caller, $template, $definition, $tenant);
    }

    /**
     * Make the workflow and switch it on, in one transaction. The organisation's own row is locked first and the "is it already there?" question is asked again under that lock,
     * so two --apply runs at the same moment make one workflow.
     *
     * @param  array<string, mixed>  $template
     * @param  array<string, mixed>  $definition
     */
    private function make(AutomationService $service, Caller $caller, array $template, array $definition, int $tenant): int
    {
        try {
            $result = DB::transaction(function () use ($service, $caller, $template, $definition, $tenant) {
                DB::table('school_setup')->where('id', $tenant)->lockForUpdate()->first();
                $copy = $this->existingCopy($tenant, (string) $template['key']);
                if ($copy !== null) {
                    return ['copy' => $copy];
                }

                $made = $service->create($caller, [
                    'name' => $template['name'], 'scope_type' => $template['scope_type'], 'module' => $template['module'], 'template_key' => $template['key'], 'definition' => $definition,
                ]);
                if ($made['problems'] !== []) {
                    throw new AutomationInvalid($made['problems'], 'This ready-made workflow is not complete in this organisation.');
                }
                $service->activate($caller, $made['id']);

                return ['id' => (int) $made['id']];
            });
        } catch (AutomationInvalid $e) {
            foreach ($e->errors() as $field => $sentence) {
                $this->error("Not switched on ({$field}): {$sentence}");
            }
            $this->error($e->getMessage() . ' Nothing was made.');

            return self::FAILURE;
        } catch (Throwable $e) {
            report($e);
            $this->error('The workflow could not be switched on, and nothing was made. The problem has been recorded: ' . mb_substr($e->getMessage(), 0, 160));

            return self::FAILURE;
        }

        $this->newLine();
        if (isset($result['copy'])) {
            $this->info('Already there: ' . $this->copyLine($result['copy']) . '. Nothing was written. Running it again changes nothing.');

            return self::SUCCESS;
        }

        // Read back from the table, not from what the service said it did.
        $row = DB::table(Tables::AUTOMATION)->where('id', $result['id'])->first();
        $versions = DB::table(Tables::VERSION)->where('automation_id', $result['id'])->count();
        $this->info(sprintf('Switched on: workflow #%d, "%s", owner user %d, since %s UTC.', $row->id, $row->name, $row->owner_user_id, substr((string) $row->activated_at, 0, 19)));
        $this->line(sprintf('Read back: status %s, %d published version%s, listens for %s, belongs to organisation %d.', $row->status, $versions, $versions === 1 ? '' : 's', $row->trigger_event ?? $row->trigger_kind, $row->sub_institute_id));
        $this->info('Done. Running it again changes nothing.');

        return self::SUCCESS;
    }

    /**
     * The copy of this template that is in the organisation and not archived (a draft or paused one counts: somebody chose that state), or null. Protected so a test can make
     * "somebody else switched it on between my look and my lock" happen at the exact moment, which two real processes could only do by luck.
     */
    protected function existingCopy(int $tenant, string $key): ?object
    {
        return DB::table(Tables::AUTOMATION)->where('sub_institute_id', $tenant)->where('template_key', $key)->where('status', '<>', Status::ARCHIVED)->whereNull('deleted_at')
            ->orderBy('id')->first(['id', 'name', 'status']);
    }

    private function copyLine(object $copy): string
    {
        return match ($copy->status) {
            Status::ACTIVE => "a copy is already switched on (workflow #{$copy->id})",
            Status::PAUSED => "a copy exists but is paused (workflow #{$copy->id}); it is left as it is, start it again from the Workflows screen",
            default => "a copy exists but is only a draft (workflow #{$copy->id}); it is left as it is, finish and switch it on from the Workflows screen",
        };
    }

    /** One step in plain words, and how many people it reaches in this organisation today (or why that cannot be said before a run). */
    private function stepLine(array $step, ProviderRegistry $registry, int $tenant): string
    {
        $action = $registry->action((string) ($step['type'] ?? ''));
        $label = $action === null ? (string) ($step['type'] ?? '') : $action->label;
        $to = (string) ($step['params']['to'] ?? '');
        if ($to === '') {
            return $label . '.';
        }

        return $label . ': ' . Summary::who($to) . '. ' . $this->reach($to, $tenant);
    }

    private function reach(string $to, int $tenant): string
    {
        if (str_starts_with($to, 'role:')) {
            $holders = count((new TargetResolver())->peopleWithRole($tenant, substr($to, 5)));

            return $holders === 0
                ? 'NOBODY holds that role in this organisation today, so every run would stop at this step: give the role to someone first.'
                : $holders . ($holders === 1 ? ' person holds' : ' people hold') . ' that role today.';
        }
        if ($to === 'subject_manager') {
            [$total, $without] = $this->peopleWithoutManager($tenant);

            return "It depends on the person. {$without} of {$total} active people have no reporting manager recorded"
                . ($without > 0 ? ', and for them this step stops the run with a plain sentence.' : '.');
        }

        return 'Who exactly depends on the run.';
    }

    /**
     * How many active people the organisation has, and how many of them have no reporting manager who is an active member of it (the people `subject_manager` cannot reach).
     *
     * @return array{0: int, 1: int}
     */
    private function peopleWithoutManager(int $tenant): array
    {
        $row = DB::table('tbluser as u')
            ->leftJoin('tbluser as m', function ($join) {
                $join->on('m.id', '=', 'u.reporting_manager_id')->on('m.sub_institute_id', '=', 'u.sub_institute_id')->where('m.status', '=', 1)->whereNull('m.deleted_at');
            })
            ->where('u.sub_institute_id', $tenant)->where('u.status', 1)->whereNull('u.deleted_at')
            ->selectRaw('count(*) as total, sum(case when m.id is null then 1 else 0 end) as without_manager')->first();

        return [(int) ($row->total ?? 0), (int) ($row->without_manager ?? 0)];
    }

    // ─── the first run ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What happens when this workflow is switched on, as lines for the dry run.
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private function firstRun(string $key, array $definition, int $tenant): array
    {
        if ($key === 'competency.plan_overdue_follow_up') {
            return $this->planOverdueFirstRun($definition, $tenant);
        }

        $kind = $definition['trigger']['kind'] ?? '';

        return ['First run      ' . ($kind === Status::TRIGGER_EVENT
            ? 'nothing from the past: it reacts only to what happens after it is switched on.'
            : ($kind === Status::TRIGGER_SCHEDULE ? 'at its next scheduled time, not for any time that has already passed.' : 'only when somebody presses Run.'))];
    }

    /**
     * The morning sweep's next catch, counted without PlanOverdue::isOverdue (see the class docblock): the plans that fit the rule today, how many of them the sweep has announced
     * already (it never announces a plan and due date twice), and so how many the next sweep would announce, how many of those have a manager to tell, and how many tasks that makes.
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private function planOverdueFirstRun(array $definition, int $tenant): array
    {
        $today = now()->toDateString();
        $oldest = now()->subDays(self::PLAN_WINDOW_DAYS)->toDateString();

        $plans = DB::table('s_competency_development_plans as p')
            ->join('tbluser as u', function ($join) {
                $join->on('u.id', '=', 'p.user_id')->on('u.sub_institute_id', '=', 'p.sub_institute_id');
            })
            ->leftJoin('tbluser as m', function ($join) {
                $join->on('m.id', '=', 'u.reporting_manager_id')->on('m.sub_institute_id', '=', 'u.sub_institute_id')->where('m.status', '=', 1)->whereNull('m.deleted_at');
            })
            ->where('p.sub_institute_id', $tenant)
            ->whereNull('p.deleted_at')
            ->whereNull('p.completed_at')
            ->whereIn(DB::raw("LOWER(COALESCE(p.status, ''))"), ['active', 'overdue'])
            ->whereRaw("COALESCE(p.approval_status, '') <> 'rejected'")
            ->whereDate('p.due_date', '<', $today)
            ->whereDate('p.due_date', '>=', $oldest)
            ->where('u.status', 1)->whereNull('u.deleted_at')
            ->orderBy('p.due_date')->orderBy('p.id')
            ->get(['p.id', 'p.due_date', 'm.id as manager_id']);

        $keys = [];
        foreach ($plans as $plan) {
            $keys[PlanOverdue::key($tenant, (int) $plan->id, (string) $plan->due_date)] = (int) $plan->id;
        }
        $announced = [];
        foreach (array_chunk(array_keys($keys), 400) as $chunk) {
            foreach (DB::table('g2g_event')->where('sub_institute_id', $tenant)->whereIn('idempotency_key', $chunk)->pluck('idempotency_key') as $known) {
                $announced[(string) $known] = true;
            }
        }
        $fresh = $plans->filter(fn ($plan) => ! isset($announced[PlanOverdue::key($tenant, (int) $plan->id, (string) $plan->due_date)]))->values();
        $withManager = $fresh->whereNotNull('manager_id')->count();
        $without = $fresh->count() - $withManager;

        $holders = null;
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            $to = (string) ($step['params']['to'] ?? '');
            if (($step['type'] ?? '') === 'create_task' && str_starts_with($to, 'role:')) {
                $holders = count((new TargetResolver())->peopleWithRole($tenant, substr($to, 5)));
            }
        }

        $lines = [
            sprintf('First run      the morning sweep looks only at plans that fell due in the last %d days, and tells about each plan once.', self::PLAN_WINDOW_DAYS),
            sprintf('  plans that fit the rule today         %d', $plans->count()),
            sprintf('  told about before (never again)       %d', $plans->count() - $fresh->count()),
            sprintf('  plans the next sweep would announce   %d', $fresh->count()),
            sprintf('    person has a manager to tell        %d (%d notice%s)', $withManager, $withManager, $withManager === 1 ? '' : 's'),
            sprintf('    no manager recorded                 %d (the run is shown as failed, with a plain sentence; the HR task is still made)', $without),
        ];
        if ($holders !== null) {
            $lines[] = $holders === 0
                ? '  follow-up tasks                       0: nobody holds the HR manager role here, so each of these runs would stop at its first step'
                : sprintf('  follow-up tasks                       %d (%d plan%s x %d HR manager%s)', $fresh->count() * $holders, $fresh->count(), $fresh->count() === 1 ? '' : 's', $holders, $holders === 1 ? '' : 's');
        }
        if ($fresh->count() > 0 && $fresh->count() <= 25) {
            $lines[] = '  plan ids                              ' . $fresh->pluck('id')->implode(', ');
        }
        if ($plans->count() > self::PLAN_SWEEP_LIMIT) {
            $lines[] = sprintf('  (one sweep examines at most %d plans, oldest first; the rest wait for the next morning)', self::PLAN_SWEEP_LIMIT);
        }
        $lines[] = '  (counted as of this moment: the sweep runs at 07:00 India time, so a plan that falls due before then is added, and a plan that passes the 30 days is dropped)';

        return $lines;
    }

    // ─── small things ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The organisation's own time zone, as the builder offers it (Asia/Kolkata unless it chose another). */
    private function zone(int $tenant): string
    {
        try {
            $zone = (string) app(TenantSettings::class)->get($tenant, 'org.timezone');
        } catch (Throwable) {
            $zone = '';
        }

        return $zone !== '' ? $zone : (string) config('automation.schedule.fallback_timezone', 'Asia/Kolkata');
    }

    /** Says why, in a sentence, and answers "this was not done as asked". */
    private function refuse(string $message): int
    {
        $this->error($message);

        return self::INVALID;
    }
}
