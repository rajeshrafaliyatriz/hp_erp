<?php

namespace App\Console\Commands;

use App\Support\ColumnExists;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Takes the GTM Customer Success and GTM Monitoring leftovers out of the data, with a way back (25 Dec 2026; Docs/agentic-crm/briefs/CHAIN-B-removals.md; DB-RULES item 8).
 * Both screens left the workflow: an organization is the customer, and `scheduler:preflight` reports whether the clock and sending are ready. WRITTEN, NOT RUN by the track that wrote it:
 * the caller decides when, and runs it BEFORE the new backend is deployed (the agent registry stops hiding the agent row once the code no longer names it).
 *
 *   php artisan gtm:retire-gtm-screens                          DRY RUN (the default): prints every row it would delete and the refusals it would meet; only SELECT statements are sent
 *   php artisan gtm:retire-gtm-screens --apply                  saves the JSON before-image of every row it will delete FIRST, then deletes them in ONE transaction
 *   php artisan gtm:retire-gtm-screens --restore=<file>         puts the rows of a before-image back, with their own ids; refuses (and writes nothing) when one of those ids, addresses or slugs is taken
 *   --image-dir=<directory>                                     where the before-image is written (default storage/app/gtm-retire-gtm-screens)
 *   --connection=<name>                                         without it only the dev host (or the sqlite test database) is used; any other host must be named
 *
 * It handles four kinds of row, in this order, and prints a count for each:
 *   (a) rights         tblgroupwise_rights_g2g rows granted on the two menu rows below, and tblindividual_rights rows when that table holds any for them (reported either way)
 *   (b) menu rows      tblmenumaster_g2g rows whose `access_link` is exactly /gtm/customers or /gtm/monitoring (a row that still has children is refused)
 *   (c) the agent      the platform row of `gtm-customer-success` in agentic_agents (soft-deleted ones too) and every run of it in agentic_agent_runs; the `gtm.agent.run` audit rows stay (append-only)
 *   (d) for information only: how many rows gtm_renewals and gtm_health_snapshots hold. They are NOT touched here; their migration (2027_02_02_090000) drops them after the new backend is deployed.
 *
 * REFUSED, nothing written, exit 1 under --apply (the dry run prints the same lines and exits 0): a menu row with children; a saved workflow that still uses the removed events or agent
 * (gtm_workflows: a gtm.renewal.* trigger, gtm.customer.at_risk, or a run_agent action naming gtm-customer-success); a task link of source gtm_renewal; a custom-field definition or value on
 * gtm_renewals; a report of the module gtm.renewals (named, with its schedules and shares); a row of another Agentic AI table that hangs off the agent or its runs (configs, tool invocations,
 * workflow steps, messages, run tasks). Somebody's arrangement is not this command's to delete: the owner decides, then runs it again. A row with any other address, slug or tenant is never selected and
 * never deleted (the delete statements repeat the filters). A table a host does not have is skipped and said so. Idempotent: when no row matches there is nothing to do and no before-image is written.
 *
 * Exit code: 0 done or nothing to do, 1 the delete or the restore could not be completed (or was refused), 2 the command could not run (bad option, refused host, missing file or table).
 */
class GtmRetireGtmScreensCommand extends Command
{
    /** @var list<string> */
    public const LINKS = ['/gtm/customers', '/gtm/monitoring'];

    public const AGENT_SLUG = 'gtm-customer-success';

    /** @var list<string> the workflow triggers that belong to Customer Success */
    public const EVENTS = ['gtm.renewal.created', 'gtm.renewal.updated', 'gtm.renewal.status_changed', 'gtm.renewal.due_soon', 'gtm.customer.at_risk'];

    public const TASK_LINK_SOURCE = 'gtm_renewal';

    public const RECORD_TABLE = 'gtm_renewals';

    public const REPORT_MODULE = 'gtm.renewals';

    /** @var list<string> the two tables the drop migration removes later; counted here for the caller's information */
    public const DROPPED_LATER = ['gtm_renewals', 'gtm_health_snapshots'];

    /** table => columns that point at an agent id (or, for agentic_run_tasks, at a run id: see DEPENDENTS_OF_RUNS) */
    private const DEPENDENTS_OF_AGENT = [
        'agentic_agent_configs' => ['agent_id'],
        'agentic_tool_invocations' => ['agent_id'],
        'agentic_workflow_steps' => ['agent_id'],
        'agentic_workflow_step_runs' => ['agent_id'],
        'agentic_messages' => ['from_agent_id', 'to_agent_id'],
    ];

    private const DEPENDENTS_OF_RUNS = [
        'agentic_run_tasks' => 'run_id',
        'agentic_tool_invocations' => 'run_id',
    ];

    public const FORMAT = 'gtm-retire-gtm-screens-before-image/1';

    protected $signature = 'gtm:retire-gtm-screens
        {--apply : Delete the menu rows, their rights and the Customer Success agent with its runs (default: show what would be deleted)}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image (default storage/app/gtm-retire-gtm-screens)}
        {--restore= : A before-image file written by an --apply run: put its rows back}';

    protected $description = 'Dry run by default: remove the GTM Customer Success and Monitoring menu rows, their rights and the Customer Success agent. --apply saves a before-image first; --restore puts the rows back.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply');
        $restore = $this->option('restore');
        $restore = is_string($restore) && $restore !== '' ? $restore : null;
        if ($apply && $restore !== null) {
            $this->error('--apply and --restore are two different runs: do one, check, then the other.');

            return self::INVALID;
        }
        $db = DB::connection($explicit);
        $schema = Schema::connection($explicit);
        if (! $schema->hasTable('tblmenumaster_g2g') || ! $schema->hasTable('tblgroupwise_rights_g2g')) {
            $this->error('This connection has no tblmenumaster_g2g / tblgroupwise_rights_g2g. Nothing was done.');

            return self::INVALID;
        }

        $this->line('gtm:retire-gtm-screens - ' . ($restore !== null ? 'RESTORE of ' . $restore : ($apply ? 'APPLY' : 'DRY RUN (nothing is written)')) . ' on connection ' . ($explicit ?? config('database.default')));

        return $restore !== null ? $this->undo($db, $schema, $restore) : $this->retire($db, $schema, $apply);
    }

    // ------------------------------------------------------------------ dry run and apply

    private function retire($db, $schema, bool $apply): int
    {
        $hasIndividual = $schema->hasTable('tblindividual_rights');
        $hasAgents = $schema->hasTable('agentic_agents');
        $hasRuns = $schema->hasTable('agentic_agent_runs');

        $menu = $db->table('tblmenumaster_g2g')->whereIn('access_link', self::LINKS)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $ids = array_map(fn (array $r) => (int) $r['id'], $menu);
        $children = $ids === [] ? [] : $db->table('tblmenumaster_g2g')->whereIn('parent_id', $ids)->orderBy('id')->get(['id', 'menu_name', 'access_link', 'parent_id'])->all();
        $rights = $ids === [] ? [] : $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $individual = $ids === [] || ! $hasIndividual ? [] : $db->table('tblindividual_rights')->whereIn('menu_id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $agents = $hasAgents ? $db->table('agentic_agents')->whereNull('sub_institute_id')->where('slug', self::AGENT_SLUG)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all() : [];
        $agentIds = array_map(fn (array $r) => (int) $r['id'], $agents);
        $runs = $hasRuns && $agentIds !== [] ? $db->table('agentic_agent_runs')->whereIn('agent_id', $agentIds)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all() : [];
        $runIds = array_map(fn (array $r) => (int) $r['id'], $runs);

        foreach (['tblindividual_rights' => $hasIndividual, 'agentic_agents' => $hasAgents, 'agentic_agent_runs' => $hasRuns] as $table => $present) {
            if (! $present) {
                $this->line("  note: this connection has no {$table}; that part is skipped");
            }
        }
        foreach (self::DROPPED_LATER as $table) {
            if ($schema->hasTable($table)) {
                $this->line(sprintf('  information: %s holds %d row(s); it is dropped later by 2027_02_02_090000, not by this command', $table, $db->table($table)->count()));
            }
        }
        if ($ids === [] && $agents === []) {
            $this->line('Nothing to do: no menu row has the address ' . implode(' or ', self::LINKS) . ' and no platform agent has the slug ' . self::AGENT_SLUG . '.');

            return self::SUCCESS;
        }

        foreach ($menu as $r) {
            $this->line(sprintf('  menu row %d "%s" (parent %s, status %s, access_link %s)', $r['id'], $r['menu_name'] ?? '', $r['parent_id'] ?? '-', $r['status'] ?? '-', $r['access_link']));
        }
        foreach ($rights as $r) {
            $this->line(sprintf('  right %d on menu row %d: profile %s, organisation %s, view/add/edit/delete %s/%s/%s/%s', $r['id'], $r['menu_id'], $r['profile_id'] ?? '-', $r['sub_institute_id'] ?? '-',
                $r['can_view'] ?? '-', $r['can_add'] ?? '-', $r['can_edit'] ?? '-', $r['can_delete'] ?? '-'));
        }
        foreach ($individual as $r) {
            $this->line(sprintf('  individual right %d on menu row %d: user %s, profile %s, organisation %s', $r['id'], $r['menu_id'], $r['user_id'] ?? '-', $r['profile_id'] ?? '-', $r['sub_institute_id'] ?? '-'));
        }
        foreach ($agents as $r) {
            $this->line(sprintf('  agent %d "%s" (slug %s, status %s%s)', $r['id'], $r['name'] ?? '', $r['slug'], $r['status'] ?? '-', ($r['deleted_at'] ?? null) !== null ? ', soft-deleted' : ''));
        }
        foreach ($runs as $r) {
            $this->line(sprintf('  run %d of agent %d: %s, organisation %s, started %s', $r['id'], $r['agent_id'], $r['status'] ?? '-', $r['sub_institute_id'] ?? '-', $r['started_at'] ?? '-'));
        }
        $this->line(sprintf('  counts: %d menu row(s), %d right(s) (tblgroupwise_rights_g2g), %d individual right(s), %d agent row(s), %d run(s)', count($menu), count($rights), count($individual), count($agents), count($runs)));

        $refusals = $this->refusals($db, $schema, $children, $agentIds, $runIds);
        if ($refusals !== []) {
            foreach ($refusals as $line) {
                $this->line('  REFUSED: ' . $line);
            }
            $this->line($apply ? 'Nothing was written: deal with the rows named above (or move them), then run it again.' : 'Nothing was written. An --apply would be refused for the reasons above.');

            return $apply ? self::FAILURE : self::SUCCESS;
        }
        if (! $apply) {
            $this->line(sprintf('%d menu row(s), %d right(s), %d individual right(s), %d agent row(s) and %d run(s) would be deleted. Nothing was written. Add --apply to delete them (a before-image is saved first).',
                count($menu), count($rights), count($individual), count($agents), count($runs)));

            return self::SUCCESS;
        }

        $path = $this->folder() . '/retire-gtm-screens-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json';
        $image = ['format' => self::FORMAT, 'taken_at' => now()->toIso8601String(), 'links' => self::LINKS, 'agent_slug' => self::AGENT_SLUG,
            'menu' => $menu, 'rights' => $rights, 'individual_rights' => $individual, 'agents' => $agents, 'runs' => $runs];
        if (! $this->save($path, $image)) {
            $this->error("The before-image could not be saved to {$path}, so nothing was deleted.");

            return self::FAILURE;
        }
        $this->line(sprintf('Before-image of %d menu row(s), %d right(s), %d individual right(s), %d agent row(s) and %d run(s) saved to %s (undo with --restore=%s)',
            count($menu), count($rights), count($individual), count($agents), count($runs), $path, $path));

        try {
            $db->transaction(function () use ($db, $ids, $agentIds, $runIds, $hasIndividual): void {
                if ($hasIndividual && $ids !== []) {
                    $db->table('tblindividual_rights')->whereIn('menu_id', $ids)->delete();
                }
                $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->delete();
                // The addresses are repeated: whatever the ids say, a row with another address is never deleted.
                $db->table('tblmenumaster_g2g')->whereIn('id', $ids)->whereIn('access_link', self::LINKS)->delete();
                if ($runIds !== []) {
                    $db->table('agentic_agent_runs')->whereIn('id', $runIds)->whereIn('agent_id', $agentIds)->delete();
                }
                if ($agentIds !== []) {
                    $db->table('agentic_agents')->whereIn('id', $agentIds)->whereNull('sub_institute_id')->where('slug', self::AGENT_SLUG)->delete();
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was deleted)');

            return self::FAILURE;
        }
        $this->forgetMenuIds();
        $left = $db->table('tblmenumaster_g2g')->whereIn('access_link', self::LINKS)->count()
            + ($ids === [] ? 0 : $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $ids)->count())
            + ($hasAgents ? $db->table('agentic_agents')->whereNull('sub_institute_id')->where('slug', self::AGENT_SLUG)->count() : 0)
            + ($hasRuns && $agentIds !== [] ? $db->table('agentic_agent_runs')->whereIn('agent_id', $agentIds)->count() : 0);
        $this->line($left === 0 ? 'DONE: the menu rows, their rights, the agent and its runs are gone. Running it again changes nothing.' : "INCOMPLETE: {$left} row(s) are still there.");

        return $left === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Everything that still uses what this command removes: one line per row, naming it.
     *
     * @param  list<object>  $children
     * @param  list<int>  $agentIds
     * @param  list<int>  $runIds
     * @return list<string>
     */
    private function refusals($db, $schema, array $children, array $agentIds, array $runIds): array
    {
        $lines = [];
        foreach ($children as $c) {
            $lines[] = sprintf('menu row %d "%s" (%s) is a child of a row to delete; it would be orphaned', $c->id, $c->menu_name ?? '', $c->access_link ?? '');
        }

        if ($schema->hasTable('gtm_workflows')) {
            $workflows = $db->table('gtm_workflows')->where(fn ($q) => $q->whereIn('trigger_event', self::EVENTS)->orWhere('actions', 'like', '%' . self::AGENT_SLUG . '%'))->orderBy('id')->get(['id', 'name', 'status', 'trigger_event']);
            foreach ($workflows as $w) {
                $lines[] = sprintf('saved workflow %d "%s" (%s, trigger %s) still uses a removed event or the %s agent', $w->id, $w->name ?? '', $w->status ?? '-', $w->trigger_event ?? '-', self::AGENT_SLUG);
            }
        }
        if ($schema->hasTable('task_links')) {
            $n = $db->table('task_links')->where('source_type', self::TASK_LINK_SOURCE)->count();
            if ($n > 0) {
                $lines[] = sprintf('%d task link(s) of source %s still point at renewals', $n, self::TASK_LINK_SOURCE);
            }
        }
        if ($schema->hasTable('tblcustom_fields')) {
            foreach ($db->table('tblcustom_fields')->where('table_name', self::RECORD_TABLE)->orderBy('id')->get(['id', 'field_name', 'status', 'is_deleted']) as $f) {
                $lines[] = sprintf('custom field %d "%s" is defined on %s (status %s, deleted %s)', $f->id, $f->field_name ?? '', self::RECORD_TABLE, $f->status ?? '-', $f->is_deleted ?? '-');
            }
        }
        if ($schema->hasTable('g2g_custom_field_values')) {
            $n = $db->table('g2g_custom_field_values')->where('record_table', self::RECORD_TABLE)->count();
            if ($n > 0) {
                $lines[] = sprintf('%d custom-field value(s) are saved on %s records', $n, self::RECORD_TABLE);
            }
        }
        if ($schema->hasTable('reports')) {
            $reports = $db->table('reports')->where('primary_module', self::REPORT_MODULE)->orderBy('id')->get(['id', 'title']);
            $titles = [];
            foreach ($reports as $r) {
                $titles[(int) $r->id] = (string) ($r->title ?? '');
                $lines[] = sprintf('report %d "%s" is built on the module %s', $r->id, $r->title ?? '', self::REPORT_MODULE);
            }
            if ($titles !== []) {
                if ($schema->hasTable('report_schedules')) {
                    foreach ($db->table('report_schedules')->whereIn('report_id', array_keys($titles))->orderBy('id')->get() as $s) {
                        $lines[] = sprintf('report %d "%s" has a schedule (report_schedules row %d, %s, %s)', $s->report_id, $titles[(int) $s->report_id] ?? '', $s->id, $s->frequency ?? '-', ($s->is_active ?? 0) ? 'active' : 'switched off');
                    }
                }
                if ($schema->hasTable('report_shares')) {
                    foreach ($db->table('report_shares')->whereIn('report_id', array_keys($titles))->orderBy('id')->get() as $s) {
                        $lines[] = sprintf('report %d "%s" is shared (report_shares row %d, with user %s)', $s->report_id, $titles[(int) $s->report_id] ?? '', $s->id, $s->viewer_user_id ?? '-');
                    }
                }
            }
        }

        if ($agentIds !== []) {
            foreach (self::DEPENDENTS_OF_AGENT as $table => $columns) {
                if (! $schema->hasTable($table)) {
                    continue;
                }
                foreach ($columns as $column) {
                    if (! ColumnExists::has($table, $column, $db)) {
                        continue;
                    }
                    $n = $db->table($table)->whereIn($column, $agentIds)->count();
                    if ($n > 0) {
                        $lines[] = sprintf('%s holds %d row(s) whose %s is the Customer Success agent', $table, $n, $column);
                    }
                }
            }
        }
        if ($runIds !== []) {
            foreach (self::DEPENDENTS_OF_RUNS as $table => $column) {
                if ($schema->hasTable($table) && ColumnExists::has($table, $column, $db)) {
                    $n = $db->table($table)->whereIn($column, $runIds)->count();
                    if ($n > 0) {
                        $lines[] = sprintf('%s holds %d row(s) of the runs to delete (%s)', $table, $n, $column);
                    }
                }
            }
        }

        return $lines;
    }

    // ------------------------------------------------------------------ the way back

    private function undo($db, $schema, string $path): int
    {
        $image = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($image) || ($image['format'] ?? null) !== self::FORMAT || ! is_array($image['menu'] ?? null) || ! is_array($image['rights'] ?? null)
            || ! is_array($image['individual_rights'] ?? null) || ! is_array($image['agents'] ?? null) || ! is_array($image['runs'] ?? null)) {
            $this->error("{$path} is not a before-image written by this command.");

            return self::INVALID;
        }
        [$menu, $rights, $individual, $agents, $runs] = [$image['menu'], $image['rights'], $image['individual_rights'], $image['agents'], $image['runs']];
        foreach ($menu as $r) {
            if (! is_array($r) || ! in_array($r['access_link'] ?? null, self::LINKS, true)) {
                $this->error('REFUSED: the file holds a menu row with another address; this command restores only ' . implode(' and ', self::LINKS) . '. Nothing was restored.');

                return self::FAILURE;
            }
        }
        foreach ($agents as $r) {
            if (! is_array($r) || ($r['slug'] ?? null) !== self::AGENT_SLUG || ($r['sub_institute_id'] ?? null) !== null) {
                $this->error('REFUSED: the file holds an agent that is not the platform ' . self::AGENT_SLUG . '; this command restores only that one. Nothing was restored.');

                return self::FAILURE;
            }
        }
        $agentIds = array_map(fn (array $r) => (int) $r['id'], $agents);
        foreach ($runs as $r) {
            if (! is_array($r) || ! in_array((int) ($r['agent_id'] ?? 0), $agentIds, true)) {
                $this->error('REFUSED: the file holds a run that does not belong to the agent in it. Nothing was restored.');

                return self::FAILURE;
            }
        }
        $ids = array_map(fn (array $r) => (int) $r['id'], $menu);
        $rightIds = array_map(fn (array $r) => (int) $r['id'], $rights);
        $individualIds = array_map(fn (array $r) => (int) $r['id'], $individual);
        $runIds = array_map(fn (array $r) => (int) $r['id'], $runs);
        if (($individual !== [] && ! $schema->hasTable('tblindividual_rights')) || (($agents !== [] || $runs !== []) && (! $schema->hasTable('agentic_agents') || ! $schema->hasTable('agentic_agent_runs')))) {
            $this->error('This connection lacks a table the before-image needs (tblindividual_rights, agentic_agents or agentic_agent_runs). Nothing was restored.');

            return self::INVALID;
        }

        if ($ids === [] && $rightIds === [] && $individualIds === [] && $agentIds === [] && $runIds === []) {
            $this->line('Nothing to do: the before-image holds no row.');

            return self::SUCCESS;
        }

        // Already back, exactly as the image says: nothing to do, and nothing is written.
        $present = [
            $ids === [] ? 0 : $db->table('tblmenumaster_g2g')->whereIn('id', $ids)->whereIn('access_link', self::LINKS)->count(),
            $rightIds === [] ? 0 : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $rightIds)->count(),
            $individualIds === [] ? 0 : $db->table('tblindividual_rights')->whereIn('id', $individualIds)->count(),
            $agentIds === [] ? 0 : $db->table('agentic_agents')->whereIn('id', $agentIds)->whereNull('sub_institute_id')->where('slug', self::AGENT_SLUG)->count(),
            $runIds === [] ? 0 : $db->table('agentic_agent_runs')->whereIn('id', $runIds)->count(),
        ];
        if ($present === [count($ids), count($rightIds), count($individualIds), count($agentIds), count($runIds)]) {
            $this->line('Nothing to do: every row of the before-image is already there.');

            return self::SUCCESS;
        }

        $links = array_values(array_unique(array_column($menu, 'access_link')));
        $taken = [
            $ids === [] ? 0 : $db->table('tblmenumaster_g2g')->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('access_link', $links))->count(),
            $rightIds === [] ? 0 : $db->table('tblgroupwise_rights_g2g')->whereIn('id', $rightIds)->count(),
            $individualIds === [] ? 0 : $db->table('tblindividual_rights')->whereIn('id', $individualIds)->count(),
            $agentIds === [] ? 0 : $db->table('agentic_agents')->where(fn ($q) => $q->whereIn('id', $agentIds)->orWhere(fn ($p) => $p->whereNull('sub_institute_id')->where('slug', self::AGENT_SLUG)))->count(),
            $runIds === [] ? 0 : $db->table('agentic_agent_runs')->whereIn('id', $runIds)->count(),
        ];
        if (array_sum($taken) > 0) {
            $this->line(sprintf('REFUSED: %d menu row(s), %d right(s), %d individual right(s), %d agent row(s) and %d run(s) already hold these ids, addresses or slug; nothing was restored.', ...$taken));

            return self::FAILURE;
        }

        try {
            $db->transaction(function () use ($db, $menu, $rights, $individual, $agents, $runs): void {
                foreach ($menu as $r) {
                    $db->table('tblmenumaster_g2g')->insert($r);
                }
                foreach ($rights as $r) {
                    $db->table('tblgroupwise_rights_g2g')->insert($r);
                }
                foreach ($individual as $r) {
                    $db->table('tblindividual_rights')->insert($r);
                }
                foreach ($agents as $r) {
                    $db->table('agentic_agents')->insert($r);
                }
                foreach ($runs as $r) {
                    $db->table('agentic_agent_runs')->insert($r);
                }
            });
        } catch (\Throwable $e) {
            $this->line('FAILED: ' . $e->getMessage() . ' (the transaction was taken back; nothing was restored)');

            return self::FAILURE;
        }
        $this->forgetMenuIds();
        $this->line(sprintf('RESTORED: %d menu row(s), %d right(s), %d individual right(s), %d agent row(s) and %d run(s) put back with their own ids.', count($menu), count($rights), count($individual), count($agents), count($runs)));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ plumbing

    private function folder(): string
    {
        $given = $this->option('image-dir');

        return rtrim(is_string($given) && $given !== '' ? $given : storage_path('app/gtm-retire-gtm-screens'), '/\\');
    }

    /** MenuRight::idForAccessLink() remembers a menu id for five minutes: forget the two so a deleted or restored row is seen at once. */
    private function forgetMenuIds(): void
    {
        try {
            foreach (self::LINKS as $link) {
                Cache::forget('menu_id_for_link:' . $link);
            }
        } catch (\Throwable) {
            // a cache that cannot be reached only means the old id is remembered until it expires
        }
    }

    private function save(string $path, array $image): bool
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($path, json_encode($image, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false
            && json_decode((string) file_get_contents($path), true) === json_decode(json_encode($image), true);
    }
}
