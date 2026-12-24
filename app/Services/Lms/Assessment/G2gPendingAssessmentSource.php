<?php

namespace App\Services\Lms\Assessment;

use App\Domain\AI\Core\Contracts\ContentSource;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;

/**
 * Job roles that have competencies with KASBA items but no assessment test yet, for one tenant. Real rows only:
 * `s_user_jobrole` -> `jobrole_competency_map` -> `competency_kasba_item` (usable competencies only), minus roles that
 * already have a test (any status, so a draft someone is still reviewing is never duplicated).
 * Read-only: no AI, no writes.
 */
class G2gPendingAssessmentSource implements ContentSource
{
    public function pending(int $tenantId, int $limit): array
    {
        $limit = max(1, min(50, $limit));

        $rows = $this->roles($tenantId)
            ->orderByDesc('item_count')->orderBy('jr.id')
            ->limit($limit)
            ->get(['jr.id as jobrole_id', 'jr.jobrole as jobrole_name', DB::raw('COUNT(DISTINCT k.id) as item_count'), DB::raw('COUNT(DISTINCT m.competency_id) as competency_count')]);

        return $rows->map(static fn ($r) => [
            'jobrole_id' => (int) $r->jobrole_id,
            'jobrole_name' => (string) $r->jobrole_name,
            'item_count' => (int) $r->item_count,
            'competency_count' => (int) $r->competency_count,
        ])->all();
    }

    public function countPending(int $tenantId): int
    {
        return (int) DB::query()->fromSub($this->roles($tenantId)->select('jr.id'), 't')->count();
    }

    /** The grouped query shared by the list and the count. */
    private function roles(int $tenantId)
    {
        $q = DB::table('s_user_jobrole as jr')
            ->join('jobrole_competency_map as m', function ($j) use ($tenantId) {
                $j->on('m.jobrole_id', '=', 'jr.id')->where('m.sub_institute_id', '=', $tenantId);
            })
            ->join('competency_kasba_item as k', function ($j) use ($tenantId) {
                $j->on('k.competency_id', '=', 'm.competency_id')->where('k.sub_institute_id', '=', $tenantId);
            })
            ->where('jr.sub_institute_id', $tenantId)
            ->whereNotExists(function ($sub) use ($tenantId) {
                $sub->select(DB::raw(1))->from('competency_assessment_test as t')
                    ->whereColumn('t.jobrole_id', 'jr.id')
                    ->where('t.sub_institute_id', $tenantId)
                    ->whereNull('t.deleted_at');
            })
            ->groupBy('jr.id', 'jr.jobrole');

        return UsableCompetencies::scope($q, $tenantId, 'm.competency_id');
    }
}
