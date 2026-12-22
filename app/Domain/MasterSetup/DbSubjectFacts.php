<?php

namespace App\Domain\MasterSetup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The real source of a person's department (`tbluser.department_id`) and employee category (the answer to the Field settings field whose key is `employee_category`, defined on the
 * employee record). A category exists only for an organisation that has made that field: with no field, nobody has a category and the category level is simply never used.
 *
 * A person from another organisation is never returned: every query carries the organisation.
 */
final class DbSubjectFacts implements SubjectFacts
{
    /** The immutable key Field settings gives the "Employee category" field (the owner's decision of 21 Dec 2026). */
    public const CATEGORY_FIELD_KEY = 'employee_category';

    private const EMPLOYEE_TABLE = 'tbluser';

    /** @var array<int, int|false> */
    private array $categoryField = [];

    public function many(int $tenant, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($tenant <= 0 || $ids === []) {
            return [];
        }

        $people = DB::table(self::EMPLOYEE_TABLE)->where('sub_institute_id', $tenant)->whereIn('id', $ids)->pluck('department_id', 'id');

        $answers = [];
        $fieldId = $this->categoryFieldId($tenant);
        if ($fieldId !== null && $people->isNotEmpty() && self::hasTable('g2g_custom_field_values')) {
            $answers = DB::table('g2g_custom_field_values')
                ->where('sub_institute_id', $tenant)
                ->where('field_id', $fieldId)
                ->where('record_table', self::EMPLOYEE_TABLE)
                ->whereIn('record_id', $people->keys()->all())
                ->pluck('value', 'record_id')
                ->all();
        }

        $out = [];
        foreach ($people as $id => $department) {
            $category = isset($answers[$id]) ? trim((string) $answers[$id]) : '';
            $out[(int) $id] = [
                'department' => $department !== null && (int) $department > 0 ? (int) $department : null,
                'category' => $category !== '' ? $category : null,
            ];
        }

        return $out;
    }

    /** The id of this organisation's "Employee category" field: its own, or one the platform offers and the organisation has not switched off. Null when there is none. */
    public function categoryFieldId(int $tenant): ?int
    {
        if (array_key_exists($tenant, $this->categoryField)) {
            return $this->categoryField[$tenant] === false ? null : $this->categoryField[$tenant];
        }

        $found = false;
        if (self::hasTable('tblcustom_fields')) {
            $candidates = DB::table('tblcustom_fields')
                ->where('table_name', self::EMPLOYEE_TABLE)
                ->where('field_name', self::CATEGORY_FIELD_KEY)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($tenant) {
                    $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id');
                })
                ->orderByRaw('sub_institute_id IS NULL')   // the organisation's own field before an offered one
                ->get(['id', 'sub_institute_id']);

            foreach ($candidates as $candidate) {
                $offered = $candidate->sub_institute_id === null;
                if ($offered && self::hasTable('g2g_field_org_state')) {
                    $enabled = DB::table('g2g_field_org_state')->where('field_id', $candidate->id)->where('sub_institute_id', $tenant)->value('enabled');
                    if ($enabled !== null && (int) $enabled === 0) {
                        continue;
                    }
                }
                $found = (int) $candidate->id;
                break;
            }
        }

        $this->categoryField[$tenant] = $found;

        return $found === false ? null : $found;
    }

    /** information_schema directly (Schema::hasTable() has thrown on live's MariaDB 10.1 in earlier sessions' notes); sqlite, the PHPUnit database, has none. */
    private static function hasTable(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
}
