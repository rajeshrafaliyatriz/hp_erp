<?php

namespace App\Services\Competency;

use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Support\Competency\UsableRatings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The one R3 overall-capability calculation and its monthly snapshot writer.
 *
 * Score = 100 * weighted attainment / total required weight. Self-only and
 * stale measurements receive 0.5 confidence; unmeasured receives 0. The
 * snapshot header and scalar child rows are deliberately MariaDB 10.1-safe.
 */
final class CapabilityScoreService
{
    use ResolvesEmployeeJobRole;

    private const SNAPSHOTS = 'competency_capability_score_snapshots';
    private const ITEMS = 'competency_capability_score_items';

    public function scoreFor(int $tenant, int $userId, ?Carbon $at = null): array
    {
        $none = ['score' => null, 'snapshot_month' => ($at ?? now())->copy()->startOfMonth()->toDateString(), 'items' => []];
        $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['id', 'jobtitle_id', 'allocated_standards']);
        if (!$user) return $none;
        $roleId = $this->resolveJobRoleId($user);
        if (!$roleId) return $none;

        $requirementsQuery = DB::table('jobrole_competency_map as m')
            ->join('competency as c', 'c.id', '=', 'm.competency_id')
            ->where('m.sub_institute_id', $tenant)->where('m.jobrole_id', $roleId)
            ->where('m.required_proficiency', '>', 0);
        if ($this->columnExists('competency', 'deleted_at')) $requirementsQuery->whereNull('c.deleted_at');
        $requirements = $requirementsQuery->get(['m.competency_id', 'm.required_proficiency', 'm.is_mandatory', 'c.name']);
        if ($requirements->isEmpty()) return $none;

        $ids = $requirements->pluck('competency_id')->map(fn ($id) => (int) $id)->all();
        $levels = app(ProficiencyService::class)->rollUp($tenant, $userId, $ids);
        $facts = $this->ratingFacts($tenant, $userId, $ids, $at ?? now());
        $weights = $this->weightsForRequirements($tenant, $requirements);
        $weighted = 0.0; $total = 0.0; $items = [];
        foreach ($requirements as $requirement) {
            $cid = (int) $requirement->competency_id;
            $required = (float) $requirement->required_proficiency;
            $level = $levels[$cid]['level'] ?? null;
            $attainment = $level === null ? 0.0 : min(max((float) $level / $required, 0.0), 1.0);
            $fact = $facts[$cid] ?? ['self_only' => false, 'stale' => false, 'newest' => null];
            $factor = ($fact['self_only'] || $fact['stale']) ? 0.5 : 1.0;
            $weight = (float) ($weights[$cid] ?? ((int) $requirement->is_mandatory ? 2 : 1));
            $weighted += $weight * $attainment * $factor;
            $total += $weight;
            $items[] = [
                'competency_id' => $cid, 'competency_name' => $requirement->name,
                'required_level' => (int) $required, 'measured_level' => $level === null ? null : round((float) $level, 2),
                'attainment' => round($attainment, 4), 'confidence_factor' => $factor, 'weight' => $weight,
                'state' => $level === null ? 'unmeasured' : ($fact['stale'] ? 'stale' : ($fact['self_only'] ? 'unverified' : ($level >= $required ? 'met' : 'gap'))),
                'newest_rated_at' => $fact['newest'],
            ];
        }
        $none['score'] = $total > 0 ? round(100 * $weighted / $total, 2) : null;
        $none['items'] = $items;
        return $none;
    }

    public function snapshotForRating(int $tenant, int $userId, ?Carbon $changedAt = null): array
    {
        if ($tenant <= 0 || $userId <= 0 || !$this->tablesExist()) return $this->scoreFor($tenant, $userId, $changedAt);
        $at = ($changedAt ?? now())->copy();
        $score = $this->scoreFor($tenant, $userId, $at);
        DB::transaction(function () use ($tenant, $userId, $at, $score): void {
            $month = $at->copy()->startOfMonth()->toDateString();
            $row = DB::table(self::SNAPSHOTS)->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('snapshot_month', $month)->first(['id']);
            $header = ['score' => $score['score'], 'measured_at' => $at->toDateTimeString(), 'updated_at' => now()];
            if ($row) {
                DB::table(self::SNAPSHOTS)->where('id', $row->id)->update($header);
                $snapshotId = (int) $row->id;
            } else {
                $snapshotId = (int) DB::table(self::SNAPSHOTS)->insertGetId($header + ['sub_institute_id' => $tenant, 'user_id' => $userId, 'snapshot_month' => $month, 'created_at' => now()]);
            }
            foreach ($score['items'] as $item) {
                DB::table(self::ITEMS)->updateOrInsert(
                    ['snapshot_id' => $snapshotId, 'competency_id' => $item['competency_id']],
                    ['sub_institute_id' => $tenant, 'required_level' => $item['required_level'], 'measured_level' => $item['measured_level'], 'attainment' => $item['attainment'], 'confidence_factor' => $item['confidence_factor'], 'weight' => $item['weight'], 'state' => $item['state'], 'updated_at' => now(), 'created_at' => now()]
                );
            }
        });
        return $score + ['snapshot_month' => $at->copy()->startOfMonth()->toDateString()];
    }

    public function snapshots(int $tenant, int $userId, int $limit = 24): array
    {
        if (!$this->tablesExist()) return [];
        return DB::table(self::SNAPSHOTS)->where('sub_institute_id', $tenant)->where('user_id', $userId)->orderByDesc('snapshot_month')->limit(max(1, $limit))->get()->map(fn ($row) => ['month' => $row->snapshot_month, 'score' => $row->score === null ? null : (float) $row->score, 'measured_at' => $row->measured_at])->all();
    }

    /**
     * The shared R3/R4 requirement weights. Accepts the query rows used by R3
     * as well as the arrays returned by the gap engine used by career paths.
     *
     * @param iterable<mixed> $requirements
     * @return array<int,float>
     */
    public function weightsForRequirements(int $tenant, iterable $requirements): array
    {
        $rows = [];
        foreach ($requirements as $requirement) {
            $rows[] = is_array($requirement) ? (object) $requirement : $requirement;
        }
        if ($rows === []) return [];

        $out = [];
        try {
            if (! $this->tableExists('s_competency_framework_weights') || ! $this->columnExists('competency', 'competency_type')) return $out;
            $ids = array_values(array_filter(array_map(fn ($row) => (int) ($row->competency_id ?? 0), $rows)));
            if ($ids === []) return $out;
            $categories = DB::table('competency')->where('sub_institute_id', $tenant)->whereIn('id', $ids)->pluck('competency_type', 'id');
            $rowsByCategory = DB::table('s_competency_framework_weights')->where('sub_institute_id', $tenant)->whereNull('framework_id')->whereNull('deleted_at')->get(['category', 'weight']);
            foreach ($categories as $id => $category) {
                foreach ($rowsByCategory as $row) {
                    if ((string) $row->category === (string) $category) {
                        $out[(int) $id] = (float) $row->weight;
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }
        return $out;
    }

    private function ratingFacts(int $tenant, int $userId, array $ids, Carbon $at): array
    {
        // UsableRatings: the one scope every reader of the rating table applies, so a rating marked as test data cannot make a competency look verified here while the engine ignores it.
        $rows = UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')->join('competency_kasba_item as i', 'i.id', '=', 'r.kasba_item_id')->where('r.sub_institute_id', $tenant)->where('r.user_id', $userId)->whereIn('i.competency_id', $ids)->get(['i.competency_id', 'r.assessor_id', 'r.source', 'r.rated_at']);
        $staleDays = (int) (app(EngineSwitches::class)->for($tenant)[EngineSwitches::STALE_DAYS] ?? 0);
        $out = [];
        foreach ($rows->groupBy('competency_id') as $cid => $group) {
            $newest = $group->max('rated_at');
            // The engine's own rule (EngineRules::isSelfRating), so the score and the gap engine can never disagree: a quiz result (assessor = the learner) and a library or automatic rating (no assessor) are verified; only a person's own claim is not.
            $verified = $group->contains(fn ($r) => !EngineRules::isSelfRating($r->source === null ? null : (string) $r->source, $r->assessor_id, $userId));
            $out[(int) $cid] = ['self_only' => !$verified, 'stale' => $staleDays > 0 && $newest !== null && Carbon::parse($newest)->addDays($staleDays)->lt($at), 'newest' => $newest];
        }
        return $out;
    }

    private function tablesExist(): bool { return $this->tableExists(self::SNAPSHOTS) && $this->tableExists(self::ITEMS); }
    private function tableExists(string $table): bool { try { return DB::connection()->getDriverName() === 'sqlite' ? DB::getSchemaBuilder()->hasTable($table) : DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== []; } catch (\Throwable) { return false; } }
    private function columnExists(string $table, string $column): bool { try { return DB::connection()->getDriverName() === 'sqlite' ? Schema::hasColumn($table, $column) : DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== []; } catch (\Throwable) { return false; } }
}
