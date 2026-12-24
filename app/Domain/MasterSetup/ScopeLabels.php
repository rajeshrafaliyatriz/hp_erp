<?php

namespace App\Domain\MasterSetup;

use App\Services\People\DesignationGrades;
use Illuminate\Support\Facades\DB;

/**
 * A level of a policy in the words a person knows: "everyone", "the Sales department", "grade G2", "Contract staff", "Priya Shah". Never an id. Every lookup carries the organisation, so a scope id
 * from another organisation is not found, and `exists()` is how the API refuses a department, a grade or an employee that is not this organisation's.
 */
final class ScopeLabels
{
    public function __construct(private readonly DbSubjectFacts $facts)
    {
    }

    /** Whether this scope id names something that really exists in THIS organisation. */
    public function exists(int $tenant, string $scopeType, string $scopeId): bool
    {
        return match ($scopeType) {
            Scope::ORGANISATION => $scopeId === '',
            Scope::DEPARTMENT => DB::table('hrms_departments')->where('sub_institute_id', $tenant)->where('id', (int) $scopeId)->whereNull('deleted_at')->exists(),
            Scope::EMPLOYEE => DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', (int) $scopeId)->exists(),
            Scope::CATEGORY => $this->categoryLabel($tenant, $scopeId) !== null,
            // a grade exists when its code is a step of the organisation's own grade list today: no list, no grade
            Scope::GRADE => $this->gradeLabel($tenant, $scopeId) !== null,
            default => false,
        };
    }

    /** "everyone", "the Sales department", "grade G2", "Contract staff" or a person's name. Falls back to a plain word if the thing has since been removed. */
    public function label(int $tenant, string $scopeType, string $scopeId): string
    {
        return match ($scopeType) {
            Scope::ORGANISATION => 'everyone',
            Scope::DEPARTMENT => 'the ' . (DB::table('hrms_departments')->where('sub_institute_id', $tenant)->where('id', (int) $scopeId)->value('department') ?? 'removed') . ' department',
            Scope::EMPLOYEE => $this->personName($tenant, (int) $scopeId) ?? 'a person who has left',
            Scope::CATEGORY => ($this->categoryLabel($tenant, $scopeId) ?? $scopeId) . ' staff',
            Scope::GRADE => 'grade ' . ($this->gradeLabel($tenant, $scopeId) ?? $scopeId),
            default => 'them',
        };
    }

    /** @return array<int, string> user id => full name, for the given people of this organisation */
    public function names(int $tenant, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $u) {
            $out[(int) $u->id] = trim($u->first_name . ' ' . $u->last_name);
        }

        return $out;
    }

    private function personName(int $tenant, int $userId): ?string
    {
        return $this->names($tenant, [$userId])[$userId] ?? null;
    }

    /** The grade words ("G2") of a grade code, or null if this organisation's grade list has no such step today. */
    private function gradeLabel(int $tenant, string $code): ?string
    {
        return $code === '' ? null : app(DesignationGrades::class)->gradeOfCode($tenant, $code);
    }

    /** The display text of a category value, or null if this organisation has no such category. */
    private function categoryLabel(int $tenant, string $value): ?string
    {
        $fieldId = $this->facts->categoryFieldId($tenant);
        if ($fieldId === null || $value === '') {
            return null;
        }

        $label = DB::table('tblfields_data')->where('field_id', $fieldId)->where('display_value', $value)->value('display_text');

        return $label !== null ? (string) $label : null;
    }
}
