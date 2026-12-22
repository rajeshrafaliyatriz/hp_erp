<?php

namespace App\Support\Competency;

use App\Services\Competency\CompetencyTaxonomy;
use Illuminate\Support\Facades\DB;

/**
 * WHERE THE WEIGHT OF EACH COMPETENCY GROUP AND THE "ROLE FIT USES WEIGHTS" SWITCH ARE KEPT, AND HOW A ROLE FIT IS HANDED ITS WEIGHTS (FO8, 7 Dec 2026).
 *
 * NO NEW TABLE. Both live in the module's existing key / value settings store (`s_competency_settings`), scope `group_weights`, for ONE organisation each:
 *
 *   the switch        scope_id NULL      key `role_fit_uses_weights`   '1' / '0'    OFF until an organisation turns it on, and OFF whenever it cannot be read
 *   a group's weight  scope_id = group   key `weight`                  '40', '12.5' the number somebody typed for that Competency Taxonomy group; no row = nothing typed
 *
 * The scope_id column is what the store was built for (a setting that belongs to one thing). A weight whose group has since been deleted is a row nothing reads (the group list comes from the
 * taxonomy, not from here), so a stale row is harmless. The weights in `s_competency_framework_weights` (per framework, per SKILL category) and the `weighting` scope are NOT read or written
 * here: they are the legacy screen's and nothing in the engine ever read them.
 *
 * EVERY READ HERE CANNOT THROW. A database without the settings table, without the taxonomy tables (live until the owner's go; MariaDB 10.1) or with anything unreadable answers "switch off,
 * no weights, taxonomy not available" - off is what the ranking has always done, so a failure to read can never change an answer. Nothing here uses Schema::hasTable (it has thrown on live):
 * the taxonomy asks information_schema through CompetencyTaxonomy::available().
 */
final class GroupWeightStore
{
    /** The module's existing key / value settings store. */
    public const STORE = 's_competency_settings';

    public const SCOPE = 'group_weights';

    public const ROLE_FIT_USES_WEIGHTS = 'role_fit_uses_weights';

    public const WEIGHT_KEY = 'weight';

    /** The one switch, with its default. OFF. */
    public const DEFAULTS = [
        self::ROLE_FIT_USES_WEIGHTS => false,
    ];

    public const LABELS = [
        self::ROLE_FIT_USES_WEIGHTS => 'Role fit uses these weights',
    ];

    public const HELP = [
        self::ROLE_FIT_USES_WEIGHTS => 'When on, the overall role fit is a weighted average of the competency groups. When off, every requirement counts the same, as it always has.',
    ];

    /** The audit verbs. */
    public const ACTION_WEIGHTS = 'updated_group_weights';

    public const ACTION_SWITCH = 'updated_role_fit_weights';

    // ------------------------------------------------------------------ the switch

    /** This organisation's switch. Never throws: anything unreadable is OFF. */
    public static function switchOn(int $tenant): bool
    {
        try {
            $value = DB::table(self::STORE)
                ->where('sub_institute_id', $tenant)
                ->where('scope', self::SCOPE)
                ->whereNull('scope_id')
                ->where('key', self::ROLE_FIT_USES_WEIGHTS)
                ->value('value');

            return $value !== null && filter_var($value, FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Write the switch (one row, updated in place). The caller opens the transaction around this and its audit row. */
    public static function saveSwitch(int $tenant, bool $on, ?int $userId): void
    {
        self::putRow($tenant, null, self::ROLE_FIT_USES_WEIGHTS, $on ? '1' : '0', $userId);
    }

    // ------------------------------------------------------------------ the typed weights

    /**
     * Every number typed for a group of this organisation. Never throws.
     *
     * @return array<int, float> group id => the number
     */
    public static function typedWeights(int $tenant): array
    {
        try {
            $rows = DB::table(self::STORE)
                ->where('sub_institute_id', $tenant)
                ->where('scope', self::SCOPE)
                ->whereNotNull('scope_id')
                ->where('key', self::WEIGHT_KEY)
                ->get(['scope_id', 'value']);
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $number = GroupWeights::number($row->value);
            if ($number !== null) {
                $out[(int) $row->scope_id] = $number;
            }
        }

        return $out;
    }

    /** Write (or, with null, remove) the number typed for one group. The caller opens the transaction and has checked that the group is this organisation's. */
    public static function saveWeight(int $tenant, int $groupId, ?float $weight, ?int $userId): void
    {
        if ($weight === null) {
            DB::table(self::STORE)
                ->where('sub_institute_id', $tenant)->where('scope', self::SCOPE)->where('scope_id', $groupId)->where('key', self::WEIGHT_KEY)
                ->delete();

            return;
        }

        $text = rtrim(rtrim(number_format(round($weight, GroupWeights::DECIMALS), GroupWeights::DECIMALS, '.', ''), '0'), '.');
        self::putRow($tenant, $groupId, self::WEIGHT_KEY, $text === '' ? '0' : $text, $userId);
    }

    /**
     * One settings row, updated in place or added (value as text, created_by / created_at on the first write, updated_by / updated_at on every write).
     *
     * WHY NOT ManagesCompetencySettings::saveCompetencySettings(): its insert path puts COALESCE(...) / NOW() inside VALUES, which only MySQL / MariaDB accepts, so it cannot run on the
     * in-memory test database - and "save it, read it back" is the one test this module never skips. The row it leaves is the same shape (EngineSwitches and PlanClosingSettings do the same).
     */
    private static function putRow(int $tenant, ?int $scopeId, string $key, string $value, ?int $userId): void
    {
        $query = DB::table(self::STORE)->where('sub_institute_id', $tenant)->where('scope', self::SCOPE)->where('key', $key);
        $scopeId === null ? $query->whereNull('scope_id') : $query->where('scope_id', $scopeId);
        $row = $query->lockForUpdate()->first(['id']);

        if ($row) {
            DB::table(self::STORE)->where('id', $row->id)->update(['value' => $value, 'updated_by' => $userId, 'updated_at' => now()]);

            return;
        }

        DB::table(self::STORE)->insert([
            'sub_institute_id' => $tenant, 'scope' => self::SCOPE, 'scope_id' => $scopeId, 'key' => $key, 'value' => $value,
            'created_by' => $userId, 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ------------------------------------------------------------------ the organisation's groups, with what each counts for

    /**
     * The organisation-wide picture the settings screen shows: its top groups, what was typed for each, and what each counts for (GroupWeights::shares over the groups, plus NOT_FILED while
     * some competency still has no group). `available` is false while the taxonomy tables are not there: then there are no groups and nothing to weigh.
     *
     * @return array{available: bool, groups: list<array{id: int, name: string, categories: int, competencies: int, typed: ?float, share: float}>, not_filed: ?array{competencies: int, share: float}, typed_total: float}
     */
    public static function overview(int $tenant): array
    {
        $none = ['available' => false, 'groups' => [], 'not_filed' => null, 'typed_total' => 0.0];

        try {
            if (! CompetencyTaxonomy::available()) {
                return $none;
            }
            $tree = CompetencyTaxonomy::tree($tenant);
            $unfiled = CompetencyTaxonomy::needsCategoryCount($tenant);
        } catch (\Throwable) {
            return $none;
        }

        $typed = array_intersect_key(self::typedWeights($tenant), array_flip(array_column($tree, 'id')));
        $buckets = array_column($tree, 'id');
        if ($unfiled > 0) {
            $buckets[] = GroupWeights::NOT_FILED;
        }
        $shares = GroupWeights::shares($buckets, $typed);

        $groups = [];
        foreach ($tree as $group) {
            $groups[] = [
                'id' => (int) $group['id'],
                'name' => (string) $group['name'],
                'categories' => count($group['categories']),
                'competencies' => (int) $group['competencies'],
                'typed' => $typed[(int) $group['id']] ?? null,
                'share' => (float) ($shares[(int) $group['id']] ?? 0.0),
            ];
        }

        return [
            'available' => true,
            'groups' => $groups,
            'not_filed' => $unfiled > 0 ? ['competencies' => $unfiled, 'share' => (float) ($shares[GroupWeights::NOT_FILED] ?? 0.0)] : null,
            'typed_total' => (float) array_sum($typed),
        ];
    }

    /**
     * What a role-fit ranking needs for ONE role: which bucket each of the role's competencies is in, what each bucket counts for, and the names to print.
     *
     * Null when the switch is OFF (the ranking then runs the code it has always run). `applied` is false when the switch is on but the groups cannot be read (the taxonomy is not there yet):
     * the ranking then also runs as it always has, and says why. The shares are the organisation-wide ones (`overview`); NOT_FILED takes part when the organisation has any unfiled competency
     * OR this role needs one, so a competency of the role is never left without a bucket.
     *
     * @param  list<int|string>  $competencyIds  the role's competencies
     * @param  array|null  $overview  a ready `overview()` (the preview asks for it once for every role)
     * @return array{applied: false, reason: string}|array{applied: true, bucket_of: array<int, int>, shares: array<int, float>, names: array<int, string>}|null
     */
    public static function weightingFor(int $tenant, array $competencyIds, ?array $overview = null, bool $ignoreSwitch = false): ?array
    {
        if (! $ignoreSwitch && ! self::switchOn($tenant)) {
            return null;
        }

        $overview ??= self::overview($tenant);
        if (! $overview['available']) {
            return ['applied' => false, 'reason' => 'The competency taxonomy is not set up on this database yet, so every requirement counts the same.'];
        }

        $ids = array_values(array_unique(array_map('intval', $competencyIds)));
        $filed = [];
        foreach (CompetencyTaxonomy::assignmentsFor($tenant, $ids) as $row) {
            $filed[(int) $row['competency_id']] = (int) $row['group_id'];
        }

        $groupIds = array_column($overview['groups'], 'id');
        $bucketOf = [];
        $needsNotFiled = $overview['not_filed'] !== null;
        foreach ($ids as $id) {
            // a competency filed under a group that is no longer in the tree counts as not filed (no foreign keys: a link can outlive its group)
            $bucket = isset($filed[$id]) && in_array($filed[$id], $groupIds, true) ? $filed[$id] : GroupWeights::NOT_FILED;
            $bucketOf[$id] = $bucket;
            $needsNotFiled = $needsNotFiled || $bucket === GroupWeights::NOT_FILED;
        }

        $typed = [];
        $names = [];
        foreach ($overview['groups'] as $group) {
            $names[$group['id']] = $group['name'];
            if ($group['typed'] !== null) {
                $typed[$group['id']] = $group['typed'];
            }
        }
        $buckets = $groupIds;
        if ($needsNotFiled) {
            $buckets[] = GroupWeights::NOT_FILED;
            $names[GroupWeights::NOT_FILED] = GroupWeights::NOT_FILED_LABEL;
        }

        return ['applied' => true, 'bucket_of' => $bucketOf, 'shares' => GroupWeights::shares($buckets, $typed), 'names' => $names];
    }
}
