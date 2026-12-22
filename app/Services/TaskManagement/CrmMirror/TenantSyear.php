<?php

namespace App\Services\TaskManagement\CrmMirror;

use Illuminate\Support\Facades\DB;

/**
 * The school year (`syear`) a task of this organisation must carry to appear in My Tasks: the organisation's own current academic year, never the calendar year.
 *
 * Measured on dev and live on 8 Dec 2026: tenant 6's academic year is "2025", and 5 tasks written with the calendar year "2026" never show in anybody's list. So this reads
 * `academic_year` and answers null (the caller then writes nothing) rather than guess a calendar year.
 *
 * The year whose dates contain today wins; failing that, the newest. Same choice as LeadActivity::currentSyear(), without its calendar-year last resort.
 */
final class TenantSyear
{
    public static function for(int $tenantId): ?string
    {
        try {
            $rows = DB::table('academic_year')->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->orderByDesc('syear')->get(['syear', 'start_date', 'end_date']);
        } catch (\Throwable) {
            return null;
        }

        $today = now()->toDateString();
        foreach ($rows as $row) {
            if ($row->start_date !== null && $row->end_date !== null && $row->start_date <= $today && $today <= $row->end_date) {
                return (string) $row->syear;
            }
        }

        $newest = $rows->isNotEmpty() ? trim((string) $rows->first()->syear) : '';

        return $newest !== '' ? $newest : null;
    }
}
