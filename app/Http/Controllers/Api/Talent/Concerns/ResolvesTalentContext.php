<?php

namespace App\Http\Controllers\Api\Talent\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;

/**
 * Shared request context, filters, paging and response envelope for the Talent
 * Management API (onboarding, mobility & succession, offboarding, dashboard).
 *
 * Mirrors ResolvesPerformanceContext exactly: every endpoint under
 * /api/talent/* is token authenticated (Sanctum personal access token passed as
 * `token`) and tenant scoped by sub_institute_id, the same contract as
 * /api/performance/*, /api/competency/* and /api/leave/*.
 *
 * IMPORTANT - the `user_id` trap, inherited from the Performance module. On
 * every call `user_id` is the CONTEXT ACTOR (whoever pressed the button), never
 * the subject. A controller writing an owner column must take the subject from
 * an explicit field (employee_id, owner_id, ...) - writing the raw request
 * `user_id` into an owner column silently reassigns the record to the actor.
 */
trait ResolvesTalentContext
{
    use ResolvesApiIdentity;

    /**
     * @return array{sub_institute_id:int, user_id:int|null}|\Illuminate\Http\JsonResponse
     */
    protected function talentContext(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        return [
            'sub_institute_id' => $identity['sub_institute_id'],
            'user_id'          => $identity['user_id'],
        ];
    }

    /** Treat 'all', '0' and empty string as "no filter". */
    protected function activeTalentFilter($value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            $value = array_values(array_filter(
                $value,
                fn ($item) => $item !== null && $item !== '' && $item !== '0' && $item !== 'all'
            ));

            return empty($value) ? null : implode(',', $value);
        }

        $value = trim((string) $value);

        return ($value === '' || $value === '0' || strtolower($value) === 'all') ? null : $value;
    }

    /** Whitelisted sorting - never interpolate a client string into ORDER BY. */
    protected function talentSort(Request $request, array $allowed, string $default, string $defaultDir = 'desc'): array
    {
        $column = (string) $request->input('sort_by', $default);
        $direction = strtolower((string) $request->input('sort_dir', $defaultDir)) === 'asc' ? 'asc' : 'desc';

        return [
            in_array($column, $allowed, true) ? $column : $default,
            $direction,
        ];
    }

    /** The {status,message,data} envelope every other module in this API returns. */
    protected function talentResponse($data, string $message = 'Success', int $code = 200, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 1,
            'message' => $message,
            'data'    => $data,
        ], $extra), $code);
    }

    protected function talentError(string $message, int $code = 400, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => 0,
            'message' => $message,
        ], $extra), $code);
    }

    /**
     * Next sequential reference for a case / job code, per tenant and year.
     *
     * Derived from the highest existing suffix rather than a row count, so a
     * deleted row cannot cause a duplicate code.
     */
    protected function nextTalentCode(string $table, string $column, string $prefix, int $subInstituteId): string
    {
        $year = now()->format('Y');
        $stem = $prefix . '-' . $year . '-';

        $last = DB::table($table)
            ->where('sub_institute_id', $subInstituteId)
            ->where($column, 'like', $stem . '%')
            ->orderByDesc($column)
            ->value($column);

        $next = $last ? ((int) substr((string) $last, strlen($stem))) + 1 : 1;

        return $stem . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** Human label for a hyphenated enum: 'notice-period' -> 'Notice Period'. */
    protected function talentLabel(?string $value): ?string
    {
        return $value ? ucwords(str_replace(['-', '_'], ' ', $value)) : null;
    }
}
