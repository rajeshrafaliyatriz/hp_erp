<?php

namespace App\Console\Commands;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SUPPORT PROJECTS: READ-ONLY INTEGRITY CHECK (Docs/support-projects/CONTRACT.md section 3, DB-RULES 5).
 *
 * The new columns and the ticket link table have NO foreign keys (loose pointers, so a deploy never has to order its migrations around another module's rows). That is exactly why a
 * pointer can end up pointing at nothing, and this command is where such rows are found. It only SELECTs: it repairs nothing, and a second run says the same until a person fixes the rows.
 *
 *   php artisan support-projects:integrity                  every organisation
 *   php artisan support-projects:integrity --tenant=6       one organisation
 *   php artisan support-projects:integrity --json           the findings as JSON (for a script)
 *
 * What it lists (the code, in the first column, is what a script keys on):
 *   parent_missing, parent_other_tenant, parent_other_year, parent_not_standard, parent_is_child      a project's main project is not a usable one
 *   child_not_support                                                                                 a main project that has a parent (only a Support Project hangs under another)
 *   support_no_customer, customer_missing                                                             a Support Project with no customer organisation, or one that is gone / another organisation's
 *   ticket_link_ticket_missing, ticket_link_ticket_other_tenant, ticket_link_ticket_deleted           a ticket link whose ticket is not there, is another organisation's, or is deleted
 *   ticket_link_project_missing, ticket_link_project_other_tenant, ticket_link_project_not_support    a ticket link whose project is not there, another organisation's, or a main project
 *   ticket_link_customer_mismatch                                                                     a ticket of one customer linked to the project of another
 *   task_two_homes                                                                                    a task filed in a Support Project and in another project (CONTRACT D2)
 *   ticket_task_filed                                                                                 the task of a linked ticket filed in a project (CONTRACT D3: it must not be)
 *
 * Exit code 0 when nothing is wrong (and when Support Projects is not set up on this database yet: there is nothing to check), 1 when something is.
 */
class SupportProjectsIntegrity extends Command
{
    protected $signature = 'support-projects:integrity {--tenant= : only this organisation} {--json : print the findings as JSON} {--limit=200 : the most rows listed per kind of finding}';

    protected $description = 'Lists Support Project pointers that point at nothing (read-only)';

    /** @var list<array{code:string, tenant:int, subject:string, id:int, detail:string}> */
    private array $findings = [];

    private array $counts = [];

    private int $limit = 200;

    public function handle(): int
    {
        // A command object can be run more than once in one process (a test, a scheduler): every run starts from nothing.
        $this->findings = [];
        $this->counts = [];
        $this->limit = max(1, (int) $this->option('limit'));
        $tenant = $this->option('tenant') !== null && $this->option('tenant') !== '' ? (int) $this->option('tenant') : null;

        if (! SupportProjects::ready()) {
            $this->info('Support Projects is not set up on this database yet (the columns of migration 1 are not there). Nothing to check.');

            return self::SUCCESS;
        }

        $this->parents($tenant);
        $this->customers($tenant);
        if (SupportProjects::ticketsReady()) {
            $this->ticketLinks($tenant);
        }
        $this->twoHomes($tenant);
        $this->ticketTasks($tenant);

        if ($this->option('json')) {
            $this->line(json_encode(['ok' => $this->counts === [], 'counts' => $this->counts, 'findings' => $this->findings], JSON_UNESCAPED_SLASHES));
        } elseif ($this->findings === []) {
            $this->info('No problems found.');
        } else {
            foreach ($this->findings as $f) {
                $this->line(sprintf('%-34s tenant %-6d %-8s #%-8d %s', $f['code'], $f['tenant'], $f['subject'], $f['id'], $f['detail']));
            }
            $this->newLine();
            foreach ($this->counts as $code => $n) {
                $this->line(sprintf('%-34s %d', $code, $n) . ($n > $this->limit ? "  (first {$this->limit} listed)" : ''));
            }
            $this->error(array_sum($this->counts) . ' problem(s) found. Nothing was changed.');
        }

        return $this->counts === [] ? self::SUCCESS : self::FAILURE;
    }

    private function add(string $code, int $tenant, string $subject, int $id, string $detail): void
    {
        $this->counts[$code] = ($this->counts[$code] ?? 0) + 1;
        if ($this->counts[$code] <= $this->limit) {
            $this->findings[] = ['code' => $code, 'tenant' => $tenant, 'subject' => $subject, 'id' => $id, 'detail' => $detail];
        }
    }

    private function parents(?int $tenant): void
    {
        $rows = DB::table('task_management_projects as p')
            ->leftJoin('task_management_projects as par', 'par.id', '=', 'p.parent_project_id')
            ->whereNotNull('p.parent_project_id')
            ->when($tenant !== null, fn ($q) => $q->where('p.sub_institute_id', $tenant))
            ->orderBy('p.id')
            ->get(['p.id', 'p.sub_institute_id', 'p.syear', 'p.project_kind', 'p.parent_project_id', 'par.id as par_id', 'par.sub_institute_id as par_tenant', 'par.syear as par_year', 'par.project_kind as par_kind', 'par.parent_project_id as par_parent']);

        foreach ($rows as $r) {
            $t = (int) $r->sub_institute_id;
            if ($r->par_id === null) {
                $this->add('parent_missing', $t, 'project', (int) $r->id, "its main project #{$r->parent_project_id} does not exist");
            } elseif ((int) $r->par_tenant !== $t) {
                $this->add('parent_other_tenant', $t, 'project', (int) $r->id, "its main project #{$r->parent_project_id} belongs to organisation {$r->par_tenant}");
            } else {
                if ((string) $r->par_year !== (string) $r->syear) {
                    $this->add('parent_other_year', $t, 'project', (int) $r->id, "its main project #{$r->parent_project_id} is of school year {$r->par_year}, it is of {$r->syear}");
                }
                if (SupportProjects::kindOf((object) ['project_kind' => $r->par_kind]) !== SupportProjects::KIND_STANDARD) {
                    $this->add('parent_not_standard', $t, 'project', (int) $r->id, "its main project #{$r->parent_project_id} is itself a Support Project");
                }
                if ($r->par_parent !== null) {
                    $this->add('parent_is_child', $t, 'project', (int) $r->id, "its main project #{$r->parent_project_id} is itself under project #{$r->par_parent}");
                }
            }

            if (SupportProjects::kindOf($r) !== SupportProjects::KIND_SUPPORT) {
                $this->add('child_not_support', $t, 'project', (int) $r->id, 'a main project has a parent: only a Support Project hangs under another project');
            }
        }
    }

    private function customers(?int $tenant): void
    {
        $rows = DB::table('task_management_projects as p')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'p.crm_organization_id')
            ->where('p.project_kind', SupportProjects::KIND_SUPPORT)
            ->when($tenant !== null, fn ($q) => $q->where('p.sub_institute_id', $tenant))
            ->orderBy('p.id')
            ->get(['p.id', 'p.sub_institute_id', 'p.crm_organization_id', 'o.id as org_id', 'o.sub_institute_id as org_tenant', 'o.deleted_at as org_deleted']);

        foreach ($rows as $r) {
            $t = (int) $r->sub_institute_id;
            if ($r->crm_organization_id === null) {
                $this->add('support_no_customer', $t, 'project', (int) $r->id, 'a Support Project must belong to a customer organisation');
            } elseif ($r->org_id === null) {
                $this->add('customer_missing', $t, 'project', (int) $r->id, "its customer organisation #{$r->crm_organization_id} does not exist");
            } elseif ((int) $r->org_tenant !== $t) {
                $this->add('customer_missing', $t, 'project', (int) $r->id, "its customer organisation #{$r->crm_organization_id} belongs to organisation {$r->org_tenant}");
            } elseif ($r->org_deleted !== null) {
                $this->add('customer_missing', $t, 'project', (int) $r->id, "its customer organisation #{$r->crm_organization_id} is deleted");
            }
        }
    }

    private function ticketLinks(?int $tenant): void
    {
        $rows = DB::table('task_management_project_tickets as l')
            ->leftJoin('crm_tickets as k', 'k.id', '=', 'l.ticket_id')
            ->leftJoin('task_management_projects as p', 'p.id', '=', 'l.project_id')
            ->when($tenant !== null, fn ($q) => $q->where('l.sub_institute_id', $tenant))
            ->orderBy('l.id')
            ->get(['l.id', 'l.sub_institute_id', 'l.ticket_id', 'l.project_id', 'k.id as k_id', 'k.sub_institute_id as k_tenant', 'k.deleted_at as k_deleted', 'k.organization_id as k_org',
                'p.id as p_id', 'p.sub_institute_id as p_tenant', 'p.project_kind as p_kind', 'p.crm_organization_id as p_org']);

        foreach ($rows as $r) {
            $t = (int) $r->sub_institute_id;
            if ($r->k_id === null) {
                $this->add('ticket_link_ticket_missing', $t, 'link', (int) $r->id, "ticket #{$r->ticket_id} does not exist");
            } elseif ((int) $r->k_tenant !== $t) {
                $this->add('ticket_link_ticket_other_tenant', $t, 'link', (int) $r->id, "ticket #{$r->ticket_id} belongs to organisation {$r->k_tenant}");
            } elseif ($r->k_deleted !== null) {
                $this->add('ticket_link_ticket_deleted', $t, 'link', (int) $r->id, "ticket #{$r->ticket_id} is deleted");
            }

            if ($r->p_id === null) {
                $this->add('ticket_link_project_missing', $t, 'link', (int) $r->id, "project #{$r->project_id} does not exist");
            } elseif ((int) $r->p_tenant !== $t) {
                $this->add('ticket_link_project_other_tenant', $t, 'link', (int) $r->id, "project #{$r->project_id} belongs to organisation {$r->p_tenant}");
            } else {
                if (SupportProjects::kindOf((object) ['project_kind' => $r->p_kind]) !== SupportProjects::KIND_SUPPORT) {
                    $this->add('ticket_link_project_not_support', $t, 'link', (int) $r->id, "project #{$r->project_id} is a main project, not a Support Project");
                }
                if ($r->k_id !== null && $r->k_org !== null && $r->p_org !== null && (int) $r->k_org !== (int) $r->p_org) {
                    $this->add('ticket_link_customer_mismatch', $t, 'link', (int) $r->id, "ticket #{$r->ticket_id} is of customer #{$r->k_org}, project #{$r->project_id} is for customer #{$r->p_org}");
                }
            }
        }
    }

    /** A task filed in a Support Project AND in another project (CONTRACT D2). */
    private function twoHomes(?int $tenant): void
    {
        if (! Schema::hasTable('task_management_project_tasks')) {
            return;
        }

        $rows = DB::table('task_management_project_tasks as pt')
            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->where('p.project_kind', SupportProjects::KIND_SUPPORT)
            ->when($tenant !== null, fn ($q) => $q->where('p.sub_institute_id', $tenant))
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('task_management_project_tasks as other')->whereColumn('other.task_id', 'pt.task_id')->whereColumn('other.project_id', '<>', 'pt.project_id'))
            ->orderBy('pt.task_id')
            ->get(['pt.task_id', 'p.id as project_id', 'p.sub_institute_id']);

        foreach ($rows as $r) {
            $this->add('task_two_homes', (int) $r->sub_institute_id, 'task', (int) $r->task_id, "filed in Support Project #{$r->project_id} and in another project");
        }
    }

    /** The task of a ticket that is linked to a project must not itself be filed in a project (CONTRACT D3). */
    private function ticketTasks(?int $tenant): void
    {
        if (! SupportProjects::ticketsReady() || ! Schema::hasTable('task_links') || ! Schema::hasTable('task_management_project_tasks')) {
            return;
        }

        $rows = DB::table('task_management_project_tickets as l')
            ->join('task_links as tl', function ($join) {
                $join->on('tl.source_id', '=', 'l.ticket_id')->on('tl.sub_institute_id', '=', 'l.sub_institute_id')->where('tl.source_type', '=', 'ticket');
            })
            ->join('task_management_project_tasks as pt', 'pt.task_id', '=', 'tl.task_id')
            ->when($tenant !== null, fn ($q) => $q->where('l.sub_institute_id', $tenant))
            ->orderBy('tl.task_id')
            ->get(['l.sub_institute_id', 'l.ticket_id', 'tl.task_id', 'pt.project_id']);

        foreach ($rows as $r) {
            $this->add('ticket_task_filed', (int) $r->sub_institute_id, 'task', (int) $r->task_id, "the task of linked ticket #{$r->ticket_id} is filed in project #{$r->project_id}");
        }
    }
}
