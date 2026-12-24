<?php

namespace App\Http\Controllers\Api\Mobility\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Support\Performance\PerformanceTeam;
use App\Support\SubjectAuthority;

trait ResolvesMobilityContext
{
    use ResolvesApiIdentity;

    /**
     * Narrow a list to the caller unless they may see other people's records.
     *
     * S10: /mobility/applications, /transfers and /promotions each join
     * tbluser and return a named person's internal move, to any authenticated
     * employee in the tenant. They are SCOPED rather than gated because they
     * genuinely have a "mine" view - an employee has a real interest in their
     * own application and transfer history and none in a colleague's - so
     * refusing them outright would remove a legitimate view in order to close
     * an illegitimate one.
     *
     * An elevated caller is not narrowed, so the query HR runs is byte-identical
     * to the one it ran before this change.
     *
     * Contrast /successions and /pools, which are gated at the route: being on
     * a succession slate is information about you that you are not meant to
     * have, so there is no "mine" view to preserve.
     *
     * @param  string  $column  The owner column on this query's own table.
     * @return bool  True when the query was narrowed.
     */
    protected function scopeMobilityToSelf($query, array $context, string $column = 'user_id'): bool
    {
        // HR_ELEVATED: narrowing a list is a READ decision, and an auditor
        // reads the whole organisation. See SubjectAuthority's tier docblocks.
        if (SubjectAuthority::userSatisfies((int) ($context['user_id'] ?? 0), SubjectAuthority::HR_ELEVATED)) {
            return false;
        }

        $query->where($column, (int) ($context['user_id'] ?? 0));

        return true;
    }

    /**
     * The team of a reporting manager or a department head (themself included), for the lists and the single records that are narrowed to it; null for everybody else, whose reach is
     * not a team (HR, executives and auditors read the whole organisation; an ordinary employee has their own rows). 23 Dec 2026, the owner's "team nu": until that day the two
     * line-management roles reached the whole organisation here. See App\Support\Performance\PerformanceTeam.
     *
     * @return array<int, int>|null
     */
    protected function mobilityLineManagerTeam(array $context): ?array
    {
        $userId = (int) ($context['user_id'] ?? 0);

        return PerformanceTeam::isLineManager($userId)
            ? PerformanceTeam::teamOf($userId, (int) ($context['sub_institute_id'] ?? 0))
            : null;
    }

    /**
     * The hiring side of ONE job: who holds it now and how many others applied. HR, executives and auditors have it for every job; a reporting manager or a department head only
     * for the jobs that name them as the hiring manager; an ordinary employee for none.
     *
     * @param  object  $job  a job posting row or model (hiring_manager_id)
     */
    protected function mobilityMaySeeHiringSide(array $context, $job): bool
    {
        $userId = (int) ($context['user_id'] ?? 0);
        $memo = $context['memo'] ?? null;

        // who the caller is is asked ONCE for a call, not once per job of the page: each answer is a few queries (cold review of 24 Dec 2026, CR-7)
        if ($memo instanceof \ArrayObject && isset($memo['hiring-side'])) {
            $who = $memo['hiring-side'];
        } else {
            $who = ['ordinary' => $this->mobilityIsOrdinaryEmployee($context), 'line' => PerformanceTeam::isLineManager($userId)];

            if ($memo instanceof \ArrayObject) {
                $memo['hiring-side'] = $who;
            }
        }

        if ($who['ordinary']) {
            return false;
        }

        return !$who['line'] || (int) ($job->hiring_manager_id ?? 0) === $userId;
    }

    /**
     * An ordinary employee: neither a reader of the whole organisation (HR_ELEVATED) nor a people manager (PEOPLE_MANAGERS). They get open jobs and their own applications, not a
     * directory of colleagues and not who currently holds a job or how many others applied.
     */
    protected function mobilityIsOrdinaryEmployee(array $context): bool
    {
        $userId = (int) ($context['user_id'] ?? 0);

        return !SubjectAuthority::userSatisfies($userId, SubjectAuthority::HR_ELEVATED)
            && !SubjectAuthority::userSatisfies($userId, SubjectAuthority::PEOPLE_MANAGERS);
    }

    /**
     * @return array{sub_institute_id:int, user_id:int|null}|\Illuminate\Http\JsonResponse
     */
    protected function mobilityContext(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        return [
            'sub_institute_id' => $identity['sub_institute_id'],
            'user_id'          => $identity['user_id'],
            // what is worked out for the caller during THIS call, remembered here and nowhere else (see ResolvesPerformanceContext::performanceContext())
            'memo'             => new \ArrayObject(),
        ];
    }

    protected function mobilityPaging(Request $request, int $defaultPerPage = 10): array
    {
        $page = (int) ($request->input('page') ?: 1);
        $perPage = (int) ($request->input('per_page') ?: $defaultPerPage);

        return [
            'page'     => max(1, $page),
            'per_page' => min(200, max(5, $perPage)),
        ];
    }

    protected function mobilitySort(Request $request, array $allowed, string $default, string $defaultDir = 'desc'): array
    {
        $column = (string) $request->input('sort_by', $default);
        $direction = strtolower((string) $request->input('sort_dir', $defaultDir)) === 'asc' ? 'asc' : 'desc';

        return [
            in_array($column, $allowed, true) ? $column : $default,
            $direction,
        ];
    }

    protected function mobilityResponse($data, string $message = 'Success', int $code = 200, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 1,
            'message' => $message,
            'data'    => $data,
        ], $extra), $code);
    }

    protected function mobilityError(string $message, int $code = 400, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 0,
            'message' => $message,
        ], $extra), $code);
    }

    /**
     * Employee display bundle resolved from tbluser + hrms_departments + org_designation.
     */
    protected function mobilityDirectory(int $subInstituteId, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));

        if (empty($userIds)) {
            return [];
        }

        $users = DB::table('tbluser')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('id', $userIds)
            ->get([
                'id', 'first_name', 'last_name', 'user_name', 'employee_no', 'email', 'mobile',
                'department_id', 'image', 'city',
            ]);

        $departmentIds = $users->pluck('department_id')->filter()->unique()->values()->all();

        $departments = empty($departmentIds)
            ? collect()
            : DB::table('hrms_departments')->whereIn('id', $departmentIds)->pluck('department', 'id');

        $designations = DB::table('org_designation')
            ->where('sub_institute_id', $subInstituteId)
            ->whereIn('user_id', $userIds)
            ->pluck('designation', 'user_id');

        $directory = [];

        foreach ($users as $user) {
            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            $name = $name !== '' ? $name : ($user->user_name ?? 'Unknown');

            $directory[(int) $user->id] = [
                'id'            => (int) $user->id,
                'name'          => $name,
                'employee_no'   => $user->employee_no,
                'email'         => $user->email,
                'mobile'        => $user->mobile,
                'initials'      => $this->mobInitialsOf($name),
                'department_id' => $user->department_id ? (int) $user->department_id : null,
                'department'    => $user->department_id ? ($departments[$user->department_id] ?? null) : null,
                'designation'   => $designations[$user->id] ?? null,
                'location'      => $user->city,
                'image'         => $user->image,
            ];
        }

        return $directory;
    }

    protected function mobInitialsOf(?string $name): string
    {
        if (!$name) {
            return '--';
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first . $last) ?: '--';
    }
}
