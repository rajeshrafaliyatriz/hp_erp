<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Policy\ScopeAuthority;
use App\Domain\Automation\Support\Tables;
use Illuminate\Support\Facades\DB;

/**
 * "May the owner STILL run this?", asked at every claim, before a single step.
 *
 * A workflow runs with its owner's access (CONTRACT.md section 8). Access changes: the owner may have left, moved department, or lost the module's right. The
 * run must not use access that is gone, so it is refused, recorded as `skipped` with the reason, and the workflow is paused and its owner and the
 * administrators told (Lifecycle::pause). The rule itself is ScopeAuthority's, the same class that decided whether the workflow could be made in the first
 * place, so the gate and the guard cannot disagree.
 */
final class RunAsGuard
{
    public function __construct(private readonly ScopeAuthority $authority = new ScopeAuthority())
    {
    }

    /**
     * A plain sentence when the owner may no longer run this workflow, else null.
     *
     * @param  int|null  $versionId  the version the RUN is pinned to; the workflow's current version when null
     */
    public function refusal(object $automation, ?int $versionId = null): ?string
    {
        return $this->authority->refusal(
            (int) $automation->sub_institute_id,
            (int) $automation->owner_user_id,
            (string) $automation->scope_type,
            (int) $automation->scope_ref,
            $this->modulesOf($versionId ?? (int) ($automation->current_version_id ?? 0)),
            'view',
        );
    }

    /**
     * The modules a definition uses, recorded in its `meta.modules` when it was published (never re-derived from today's registry: a run that started under one
     * definition is judged by that definition, not by what the registry offers now).
     *
     * @return list<string>
     */
    private function modulesOf(int $versionId): array
    {
        if ($versionId <= 0) {
            return [];
        }
        $definition = json_decode((string) DB::table(Tables::VERSION)->where('id', $versionId)->value('definition'), true);

        return array_values(array_filter((array) ($definition['meta']['modules'] ?? []), 'is_string'));
    }
}
