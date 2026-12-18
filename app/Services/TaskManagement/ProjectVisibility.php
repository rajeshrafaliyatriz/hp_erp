<?php

namespace App\Services\TaskManagement;

use App\Support\MenuRight;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * WHO MAY SEE A SUPPORT PROJECT in the generic Task Management readers (Docs/support-projects/CONTRACT.md D12).
 *
 * A STANDARD project is visible to the whole organisation, exactly as before: nothing here touches it. A SUPPORT project is an implementation for one customer, so it is visible to:
 *   - the people who run it: its creator, its manager, its sponsor, a member of its team;
 *   - a holder of the VIEW right on Support -> Support Projects (the menu row `/module/crm/support/projects`, per profile, in Role and Permissions);
 *   - a TASK_PRIVILEGED person (the tier Task Management already uses for "every person's work").
 * Everyone else gets the answer they would get for a project that does not exist: not found, an empty list, no option. No role name, no department name and no department id appears here:
 * authority is read from SubjectAuthority, from the menu rights and from the project's own people.
 *
 * ONE HELPER, APPLIED AT EVERY READER THAT TAKES OR RETURNS A PROJECT (the "list stricter than detail" trap: a list that hides what its detail still opens, or the other way round, is
 * a leak in one of the two). The readers that use it are named in the work log; a reader that is added later must use it too.
 *
 * While the migration that adds `project_kind` has not run on a host, every project is STANDARD and nothing is filtered (SupportProjects::ready()).
 *
 * The viewer's facts (is she privileged? does she hold the view right?) cost a query or two and are asked at most once per instance, and only when the answer is needed: a viewer who
 * runs the project never costs the rights lookup.
 */
final class ProjectVisibility
{
    private ?bool $privileged = null;

    private ?int $profileId = null;

    /** @var array<string,bool> */
    private array $rights = [];

    /** @var (callable():bool)|null a caller that resolves several view rights in one query hands the answer for THIS row over here */
    private $viewResolver = null;

    public function __construct(private readonly int $userId, private readonly int $tenantId)
    {
    }

    public static function for(int $userId, int $tenantId): self
    {
        return new self($userId, $tenantId);
    }

    /**
     * The same, for a caller that has already read the viewer's profile row (the Gantt feed reads the user and the profile in one query): nothing is asked of the database again for
     * "is she privileged?" or "which profile holds her rights?".
     */
    public static function withProfile(int $userId, int $tenantId, ?int $profileId, ?string $roleKey): self
    {
        $visibility = new self($userId, $tenantId);
        $visibility->profileId = $profileId !== null && $profileId > 0 ? $profileId : 0;
        $visibility->privileged = SubjectAuthority::roleSatisfies($roleKey, SubjectAuthority::TASK_PRIVILEGED);

        return $visibility;
    }

    public function userId(): int
    {
        return $this->userId;
    }

    /** May this viewer see EVERY Support Project of the organisation (a privileged person, or a holder of the view right)? */
    public function seesAll(): bool
    {
        return $this->isPrivileged() || $this->holdsViewRight();
    }

    public function isPrivileged(): bool
    {
        return $this->privileged ??= SubjectAuthority::userSatisfies($this->userId, SubjectAuthority::TASK_PRIVILEGED);
    }

    /** Does the viewer's profile hold VIEW on the Support Projects menu row? (MenuRight::can is the one place the precedence of rights is written.) */
    public function holdsViewRight(): bool
    {
        return $this->holds('view');
    }

    /**
     * Let the caller answer "does she hold VIEW on the Support Projects row?" itself (the Gantt feed resolves it for two menu rows with one query). Only the view right is asked this way.
     *
     * @param  callable():bool  $resolver
     */
    public function viewRightFrom(callable $resolver): self
    {
        $this->viewResolver = $resolver;

        return $this;
    }

    /** Does the viewer's profile hold this verb (view | add | edit | delete) on the Support Projects menu row? Asked once per verb. */
    public function holds(string $verb): bool
    {
        if (array_key_exists($verb, $this->rights)) {
            return $this->rights[$verb];
        }

        if ($verb === 'view' && $this->viewResolver !== null) {
            return $this->rights[$verb] = (bool) ($this->viewResolver)();
        }

        $menuId = MenuRight::idForAccessLink(SupportProjects::MENU_LINK);
        $profileId = $this->profileId ?? (int) DB::table('tbluser')->where('id', $this->userId)->value('user_profile_id');

        return $this->rights[$verb] = $menuId !== null && $profileId > 0 && MenuRight::can($profileId, (int) $menuId, $this->tenantId, $verb);
    }

    /**
     * One project row (it must carry id, created_by, manager_id, sponsor_id and, once the migration has run, project_kind).
     */
    public function canSee(?object $project): bool
    {
        if ($project === null) {
            return false;
        }

        // A row that was selected without its kind must not be taken for a STANDARD one: that would be a leak waiting for the next careless query. Ask.
        if (SupportProjects::ready() && ! property_exists($project, 'project_kind') && isset($project->id)) {
            $project = clone $project;
            $project->project_kind = DB::table('task_management_projects')->where('id', $project->id)->value('project_kind');
        }

        if (! SupportProjects::isSupport($project)) {
            return true;
        }

        $user = $this->userId;
        if ($user > 0 && ((int) ($project->created_by ?? 0) === $user || (int) ($project->manager_id ?? 0) === $user || (int) ($project->sponsor_id ?? 0) === $user)) {
            return true;
        }

        if ($user > 0 && DB::table('task_management_project_members')->where('project_id', $project->id)->where('user_id', $user)->exists()) {
            return true;
        }

        return $this->seesAll();
    }

    /**
     * The same rule for a project id, read through the organisation and the school year (an id of another organisation is "not found", never "forbidden").
     */
    public function canSeeId(int $projectId, string $syear): bool
    {
        if ($projectId <= 0) {
            return false;
        }

        $columns = ['id', 'created_by', 'manager_id', 'sponsor_id'];
        if (SupportProjects::ready()) {
            $columns[] = 'project_kind';
        }

        return $this->canSee(DB::table('task_management_projects')
            ->where('id', $projectId)->where('sub_institute_id', $this->tenantId)->where('syear', $syear)
            ->first($columns));
    }

    /**
     * Narrow a query that has the projects table under $alias to the rows this viewer may see. Nothing is added for a viewer who sees everything, nor while every project is STANDARD.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public function whereVisible($query, string $alias = 'p'): void
    {
        $sql = $this->visibleSql($alias);
        if ($sql !== null) {
            $query->whereRaw($sql[0], $sql[1]);
        }
    }

    /**
     * The condition as SQL, for a place that builds its own WHERE (a join condition, a UNION branch). null = no condition is needed.
     *
     * @return array{0: string, 1: list<int>}|null
     */
    public function visibleSql(string $alias = 'p'): ?array
    {
        if (! SupportProjects::ready() || $this->seesAll()) {
            return null;
        }

        $u = $this->userId;

        return [
            "(COALESCE({$alias}.project_kind, 'STANDARD') <> 'SUPPORT'"
            . " OR {$alias}.created_by = ? OR {$alias}.manager_id = ? OR {$alias}.sponsor_id = ?"
            . " OR EXISTS (SELECT 1 FROM task_management_project_members pvm WHERE pvm.project_id = {$alias}.id AND pvm.user_id = ?))",
            [$u, $u, $u, $u],
        ];
    }

    /**
     * Narrow a query to the rows that do NOT point at a Support Project this viewer may not see. For readers that carry a project id of their own (a dependency, a milestone, a
     * workstream link) rather than the projects table: `$projectIdColumns` are the qualified columns that can hold the id ('d.project_id', 'project.id'). A NULL column never matches.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  list<string>  $projectIdColumns
     */
    public function whereNoneHidden($query, array $projectIdColumns): void
    {
        $sql = $this->visibleSql('hp');
        if ($sql === null || $projectIdColumns === []) {
            return;
        }

        $query->whereRaw('NOT EXISTS (SELECT 1 FROM task_management_projects hp WHERE hp.id IN (' . implode(', ', $projectIdColumns) . ') AND NOT ' . $sql[0] . ')', $sql[1]);
    }

    /**
     * Keep only the visible ones of a list of project rows (for code that already has the rows in memory).
     *
     * @param  iterable<object>  $projects
     * @return list<object>
     */
    public function filter(iterable $projects): array
    {
        $out = [];
        foreach ($projects as $project) {
            if ($this->canSee($project)) {
                $out[] = $project;
            }
        }

        return $out;
    }
}
