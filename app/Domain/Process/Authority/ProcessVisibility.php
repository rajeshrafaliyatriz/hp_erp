<?php

namespace App\Domain\Process\Authority;

use Illuminate\Database\Query\Builder;

/**
 * Who may SEE a process or a run, as SQL: one rule, applied by every list AND by every lookup by id (the same reasoning as the Workflows Visibility class).
 *
 * WHY LOOKUPS BY ID USE IT TOO. If opening, editing or deleting a process looked it up without this rule and refused afterwards, a person who may not see an HR process would
 * get "forbidden" for it and "not found" for an id that does not exist, which tells them it exists. So every lookup applies this first: what a person cannot see is "not found"
 * whatever they try to do to it, and only what they can see can be "forbidden".
 *
 * THE RULE (CONTRACT.md section 6). Another organisation's rows are never visible. Inside the organisation:
 *
 *   an administrator, or a holder of the Process builder's own View     everything
 *   anyone else, through the rows they hold                              organisation-wide processes (any View passes), department processes (the Department Management
 *                                                                       row), and the processes of each module whose Platform Services row they hold
 *   a RUN, in addition, to the people in it                              the person who started it and anyone who holds one of its steps
 */
final class ProcessVisibility
{
    public function __construct(private readonly ProcessScopeAuthority $authority)
    {
    }

    /** Definitions: apply to a query over `department_processes` (alias `$alias`). */
    public function processes(Builder $q, Actor $actor, string $alias = 'p', bool $notDeleted = true): void
    {
        $q->where("$alias.sub_institute_id", $actor->tenantId);
        if ($notDeleted) {
            $q->whereNull("$alias.deleted_at");
        }

        $place = $this->place($actor, $alias);
        if ($place !== null) {
            $q->where($place);
        }
    }

    /** Runs: apply to a query over `department_process_runs` (alias `$alias`). The place columns are the run's own copies of its process's. */
    public function runs(Builder $q, Actor $actor, string $alias = 'r'): void
    {
        $q->where("$alias.sub_institute_id", $actor->tenantId);

        $place = $this->place($actor, $alias);
        if ($place === null) {
            return;
        }

        // The head of a department sees its runs whatever their role holds: they may act in a step's place and cancel a run there.
        $headed = $this->authority->headedDepartments($actor);

        $q->where(function ($w) use ($place, $actor, $alias, $headed) {
            $w->where($place)->orWhere(fn ($x) => $this->participant($x, $actor, $alias));
            if ($headed !== []) {
                $w->orWhere(fn ($x) => $x->where("$alias.scope_type", 'department')->whereIn("$alias.department_id", $headed));
            }
        });
    }

    /** Only the runs the person is in: they started it or hold one of its steps ("mine"). */
    public function mine(Builder $q, Actor $actor, string $alias = 'r'): void
    {
        $q->where("$alias.sub_institute_id", $actor->tenantId)->where(fn ($x) => $this->participant($x, $actor, $alias));
    }

    private function participant(Builder $x, Actor $actor, string $alias): void
    {
        $x->where("$alias.started_by", $actor->userId)->orWhereExists(function ($sub) use ($actor, $alias) {
            $sub->selectRaw('1')->from('department_process_run_steps as mine_rs')
                ->whereColumn('mine_rs.run_id', "$alias.id")->where('mine_rs.assignee_user_id', $actor->userId);
        });
    }

    /** The places the person may read, as a nested where; null when they may read every place. */
    private function place(Actor $actor, string $alias): ?\Closure
    {
        if ($this->authority->seesEverything($actor)) {
            return null;
        }

        $organization = $this->authority->anyView($actor);
        $departments = $this->authority->seesDepartments($actor);
        $modules = $this->authority->viewableModuleSlugs($actor);

        return function ($w) use ($alias, $organization, $departments, $modules) {
            if (! $organization && ! $departments && $modules === []) {
                $w->whereRaw('1 = 0');

                return;
            }
            if ($organization) {
                $w->orWhere("$alias.scope_type", 'organization');
            }
            if ($departments) {
                $w->orWhere("$alias.scope_type", 'department');
            }
            foreach ($modules as $slug) {
                // `crm` stands for `crm` and `crm/support`: a sub-key rides its first segment's row.
                $w->orWhere(fn ($x) => $x->where("$alias.scope_type", 'module')
                    ->where(fn ($y) => $y->where("$alias.module_key", $slug)->orWhere("$alias.module_key", 'like', $slug . '/%')));
            }
        };
    }
}
