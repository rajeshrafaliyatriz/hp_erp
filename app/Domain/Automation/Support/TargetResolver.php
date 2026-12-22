<?php

namespace App\Domain\Automation\Support;

use App\Domain\Automation\Registry\ActionRefused;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * Turns "who" in a workflow step into real people, and refuses anyone outside the workflow's scope.
 *
 * ── THE WORDS A STEP MAY USE (`to`) ─────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   owner                      the person who owns the workflow
 *   subject                    the person the run is about (the person an event names; for a personal workflow, the owner)
 *   subject_manager            that person's reporting manager (tbluser.reporting_manager_id)
 *   subject_department_head    the head of that person's department (hrms_departments.head_user_id)
 *   team                       the owner's direct reports (team scope)
 *   department                 everyone in the workflow's department (department scope)
 *   user:<id>                  one named person
 *   role:<role_key>            everyone who holds that role (a RoleKey: employee, hr_manager, administrator ...)
 *
 * ── WHY EVERY ANSWER IS FILTERED BY SCOPE ───────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A department head's workflow must not tell, or give a task to, people of another department. Which words a scope may use is checked when the workflow is
 * SAVED (isShapeAllowed) and the people are checked again when it RUNS (resolve), because people move: a person named by `user:<id>` may have left the
 * department since.
 *
 * Only active people count (tbluser.status = 1 and not deleted: the status column is 1/0, never the word 'active'). Roles are compared through RoleKey and
 * never through a raw role_key column: 30 of 42 profiles on live have a NULL role_key and only RoleKey's legacy-name fallback recognises them.
 */
final class TargetResolver
{
    private const SHAPE = [
        'personal' => ['owner', 'subject'],
        'team' => ['owner', 'subject', 'team', 'user'],
        'department' => ['owner', 'subject', 'subject_manager', 'subject_department_head', 'department', 'user'],
        'role' => ['owner', 'subject', 'subject_manager', 'subject_department_head', 'user', 'role'],
        'tenant' => ['owner', 'subject', 'subject_manager', 'subject_department_head', 'user', 'role'],
    ];

    public function __construct(private readonly int $maxPeople = 500)
    {
    }

    /** The `to` words as a screen offers them for a scope, with the one parameter they need (null when none). @return array<string, ?string> */
    public static function wordsFor(string $scopeType): array
    {
        $labels = [
            'owner' => null, 'subject' => null, 'subject_manager' => null, 'subject_department_head' => null,
            'team' => null, 'department' => null, 'user' => 'user id', 'role' => 'role key',
        ];

        return array_intersect_key($labels, array_flip(self::SHAPE[$scopeType] ?? []));
    }

    /** Is this `to` value a legal shape for the scope? (Whether the people exist and are inside the scope is checked at run time.) */
    public static function isShapeAllowed(string $to, string $scopeType): bool
    {
        $word = self::word($to);

        return $word !== null && in_array($word, self::SHAPE[$scopeType] ?? [], true) && self::paramValid($to);
    }

    /**
     * @return list<int> active people, unique, in the scope
     *
     * @throws ActionRefused when nobody matches, when the person is not in the scope, or when the step would reach more than the limit
     */
    public function resolve(string $to, int $tenant, int $ownerId, ?int $subjectId, string $scopeType, int $scopeRef): array
    {
        if (! self::isShapeAllowed($to, $scopeType)) {
            throw new ActionRefused('This step names "' . $to . '", which a ' . $scopeType . ' workflow is not allowed to use.');
        }

        $word = (string) self::word($to);
        $param = self::param($to);

        $ids = match ($word) {
            'owner' => [$ownerId],
            'subject' => $subjectId === null
                ? throw new ActionRefused('This workflow is not about one particular person, so "the person it is about" has no meaning here.')
                : [$subjectId],
            'subject_manager' => $this->subjectManager($tenant, $subjectId),
            'subject_department_head' => $this->subjectDepartmentHead($tenant, $subjectId),
            'team' => $this->column($tenant, 'reporting_manager_id', $scopeRef),
            'department' => $this->departmentPeople($tenant, $scopeRef),
            'user' => [(int) $param],
            'role' => $this->holdersOf($tenant, (string) $param),
            default => [],
        };

        $ids = $this->activeInTenant($tenant, $ids);

        if ($word === 'user') {
            $ids = $this->insideScope($ids, $tenant, $ownerId, $scopeType, $scopeRef);
        }
        // Words that already come out of the scope's own data (team, department) need no second look; the personal words are only ever the owner.
        if ($scopeType === Status::SCOPE_PERSONAL) {
            $ids = array_values(array_intersect($ids, [$ownerId]));
        }

        if ($ids === []) {
            throw new ActionRefused($this->nobodyMessage($word, $param));
        }
        if (count($ids) > $this->maxPeople) {
            throw new ActionRefused('This step would reach ' . count($ids) . ' people. A single step may reach at most ' . $this->maxPeople . '.');
        }

        return $ids;
    }

    // ─── the words ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function word(string $to): ?string
    {
        $word = str_contains($to, ':') ? explode(':', $to, 2)[0] : $to;

        return in_array($word, ['owner', 'subject', 'subject_manager', 'subject_department_head', 'team', 'department', 'user', 'role'], true) ? $word : null;
    }

    private static function param(string $to): ?string
    {
        return str_contains($to, ':') ? explode(':', $to, 2)[1] : null;
    }

    private static function paramValid(string $to): bool
    {
        $word = self::word($to);
        $param = self::param($to);

        return match ($word) {
            'user' => $param !== null && ctype_digit($param) && (int) $param > 0,
            'role' => $param !== null && in_array($param, RoleKey::ALL, true),
            default => $param === null,
        };
    }

    private function nobodyMessage(string $word, ?string $param): string
    {
        return match ($word) {
            'subject_manager' => 'That person has no reporting manager recorded, so there is no one to reach.',
            'subject_department_head' => 'That person\'s department has no head recorded, so there is no one to reach.',
            'team' => 'Nobody reports to the owner of this workflow.',
            'department' => 'There is nobody in this department.',
            'user' => 'The person this step names is not an active member of this organisation, or is outside this workflow\'s reach.',
            'role' => 'Nobody holds the role "' . $param . '" in this organisation.',
            default => 'There is nobody to reach: the person is not an active member of this organisation.',
        };
    }

    // ─── the data ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<int> */
    private function subjectManager(int $tenant, ?int $subjectId): array
    {
        if ($subjectId === null) {
            throw new ActionRefused('This workflow is not about one particular person, so "their manager" has no meaning here.');
        }
        $manager = DB::table('tbluser')->where('id', $subjectId)->where('sub_institute_id', $tenant)->value('reporting_manager_id');

        return $manager ? [(int) $manager] : [];
    }

    /** @return list<int> */
    private function subjectDepartmentHead(int $tenant, ?int $subjectId): array
    {
        if ($subjectId === null) {
            throw new ActionRefused('This workflow is not about one particular person, so "their department head" has no meaning here.');
        }
        $department = DB::table('tbluser')->where('id', $subjectId)->where('sub_institute_id', $tenant)->value('department_id');
        if (! $department) {
            return [];
        }
        $head = DB::table('hrms_departments')->where('id', $department)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->value('head_user_id');

        return $head ? [(int) $head] : [];
    }

    /** @return list<int> */
    private function column(int $tenant, string $column, int $value): array
    {
        if ($value <= 0) {
            return [];
        }

        return array_map('intval', DB::table('tbluser')->where('sub_institute_id', $tenant)->where($column, $value)->pluck('id')->all());
    }

    /**
     * Active people of an organisation who hold a role (used by the engine itself, for example to tell the administrators that a workflow paused).
     *
     * @return list<int>
     */
    public function peopleWithRole(int $tenant, string $roleKey): array
    {
        return $this->activeInTenant($tenant, $this->holdersOf($tenant, $roleKey));
    }

    /**
     * People who hold a role. The profile list of ONE organisation is short (tens), and the comparison goes through RoleKey so a profile with no role_key is
     * still recognised by its legacy name.
     *
     * @return list<int>
     */
    private function holdersOf(int $tenant, string $roleKey): array
    {
        $profiles = DB::table('tbluserprofilemaster')->where(function ($q) use ($tenant) {
            $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id');
        })->pluck('id')->all();

        $matching = array_values(array_filter($profiles, static fn ($id) => RoleKey::forProfileId((int) $id) === $roleKey));
        if ($matching === []) {
            return [];
        }

        return array_map('intval', DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('user_profile_id', $matching)->pluck('id')->all());
    }

    /**
     * Active, not deleted, and of this organisation. tbluser.status is 1 or 0 (never the word 'active': `= 'active'` silently returns the disabled people).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function activeInTenant(int $tenant, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return array_map('intval', DB::table('tbluser')
            ->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->whereIn('id', $ids)->orderBy('id')->pluck('id')->all());
    }

    /**
     * A named person must lie inside the scope: the owner themself (personal), the owner or a direct report (team), a member or the head of the department,
     * anyone in the organisation (role and tenant).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function insideScope(array $ids, int $tenant, int $ownerId, string $scopeType, int $scopeRef): array
    {
        return match ($scopeType) {
            Status::SCOPE_PERSONAL => array_values(array_intersect($ids, [$ownerId])),
            Status::SCOPE_TEAM => array_values(array_intersect($ids, array_merge([$scopeRef ?: $ownerId], $this->column($tenant, 'reporting_manager_id', $scopeRef ?: $ownerId)))),
            Status::SCOPE_DEPARTMENT => array_values(array_intersect($ids, $this->departmentPeople($tenant, $scopeRef))),
            default => $ids,
        };
    }

    /** @return list<int> members of the department plus its head */
    private function departmentPeople(int $tenant, int $departmentId): array
    {
        $members = $this->column($tenant, 'department_id', $departmentId);
        $head = DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->value('head_user_id');

        return $head ? array_values(array_unique(array_merge($members, [(int) $head]))) : $members;
    }
}
