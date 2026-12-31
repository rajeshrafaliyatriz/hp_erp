<?php

namespace App\Console\Commands;

use App\Domain\MasterSetup\TenantClock;
use App\Models\auth\tbluserModel;
use App\Services\Attendance\ShiftSchema;
use App\Services\People\LeavingPolicy;
use App\Support\CurrentEmployee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ-ONLY CHECK THAT THE TWO DOORS HOLD (S2 / E, 30 Dec 2026): "is any sign-in still alive that the calendar says is dead?"
 *
 *   php artisan access:audit-leavers [--tenant=ID] [--ids]
 *
 * It reads the people and the sign-in tokens TABLE directly. It does not ask `ExitAccessService`, the service that writes the doors, so a mistake in the writer cannot hide from it. It
 * writes nothing, and prints counts and (with `--ids`) person ids only.
 *
 *   A  sign-ins alive for a person whose account is switched off or deleted (a group delegate is switched off on purpose and is left out),
 *   B  sign-ins alive for a person whose grace window after their last working day is over,
 *   C  (information only) people whose last working day has passed and whose grace window is over but whose account is still switched on, and exit cases still waiting for their first door.
 *
 * The exit code is 0 when A and B are both 0, and 1 otherwise, so a scheduler, a deploy check or the owner can use the answer as it is. C is what the daily job has still to do, and is not a failure.
 */
class AccessAuditLeaversCommand extends Command
{
    protected $signature = 'access:audit-leavers {--tenant= : only this organisation} {--ids : list the person ids}';

    protected $description = 'Read-only: report any sign-in still alive for a person whose login should be dead.';

    public function handle(): int
    {
        $only = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;
        $ids = (bool) $this->option('ids');
        $delegates = ShiftSchema::hasColumn('tbluser', 'group_home_user_id');

        $a = $this->switchedOffWithTokens($only, $delegates);
        $b = $this->pastGraceWithTokens($only);
        $accounts = $this->pastGraceStillOn($only);
        $waiting = $this->casesWaiting($only);

        $this->line('A  sign-ins alive for a person whose account is switched off or deleted: ' . $this->total($a));
        $this->detail($a, $ids);
        $this->line('B  sign-ins alive for a person whose grace window is over: ' . $this->total($b));
        $this->detail($b, $ids);
        $this->line('C  (information) people past their grace window whose account is still on: ' . count($accounts) . '; exit cases whose last working day has passed and whose first door is still open: ' . $waiting);

        $bad = $this->total($a) + $this->total($b);
        $this->info($bad === 0 ? 'All doors hold: no sign-in is alive that should be dead.' : "{$bad} sign-in(s) are alive that should be dead. Run exit:apply-access-doors (or press the buttons on the exit case).");

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<int, array{org: int, people: int, tokens: int, ids: list<int>}>
     */
    private function switchedOffWithTokens(?int $only, bool $delegates): array
    {
        $query = DB::table('personal_access_tokens as t')
            ->join('tbluser as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.tokenable_type', tbluserModel::class)
            ->where(fn ($q) => $q->where('u.status', '!=', 1)->orWhereNotNull('u.deleted_at'));
        if ($delegates) {
            $query->where(fn ($q) => $q->whereNull('u.group_home_user_id')->orWhere('u.group_home_user_id', 0));
        }
        if ($only !== null) {
            $query->where('u.sub_institute_id', $only);
        }

        return $this->grouped($query->get(['u.id as user_id', 'u.sub_institute_id as org']));
    }

    /**
     * @return array<int, array{org: int, people: int, tokens: int, ids: list<int>}>
     */
    private function pastGraceWithTokens(?int $only): array
    {
        if (! ShiftSchema::hasColumn('tbluser', 'terminated_date')) {
            return [];
        }

        $query = DB::table('personal_access_tokens as t')
            ->join('tbluser as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.tokenable_type', tbluserModel::class)
            ->where('u.status', 1)->whereNull('u.deleted_at')
            ->where('u.terminated_date', '>=', '1000-01-01')
            ->where('u.terminated_date', '<=', gmdate('Y-m-d', time() + 86400));
        if ($only !== null) {
            $query->where('u.sub_institute_id', $only);
        }

        $rows = $query->get(['u.id as user_id', 'u.sub_institute_id as org', 'u.terminated_date']);

        $dead = $rows->filter(function ($row): bool {
            $left = CurrentEmployee::leavingDate($row->terminated_date);

            return $left !== null && CurrentEmployee::doorOf(
                ['status' => 1, 'terminated_date' => $left],
                TenantClock::today((int) $row->org),
                LeavingPolicy::graceDays((int) $row->org, $left)
            ) === CurrentEmployee::LOGIN_CLOSED;
        });

        return $this->grouped($dead);
    }

    /** @return list<array{user_id: int, org: int}> people whose grace window is over and whose account is still on */
    private function pastGraceStillOn(?int $only): array
    {
        if (! ShiftSchema::hasColumn('tbluser', 'terminated_date')) {
            return [];
        }

        $query = DB::table('tbluser as u')->where('u.status', 1)->whereNull('u.deleted_at')
            ->where('u.terminated_date', '>=', '1000-01-01')->where('u.terminated_date', '<=', gmdate('Y-m-d', time() + 86400));
        if ($only !== null) {
            $query->where('u.sub_institute_id', $only);
        }

        $out = [];
        foreach ($query->get(['u.id', 'u.sub_institute_id', 'u.terminated_date']) as $row) {
            $left = CurrentEmployee::leavingDate($row->terminated_date);
            $org = (int) $row->sub_institute_id;
            if ($left !== null && CurrentEmployee::doorOf(['status' => 1, 'terminated_date' => $left], TenantClock::today($org), LeavingPolicy::graceDays($org, $left)) === CurrentEmployee::LOGIN_CLOSED) {
                $out[] = ['user_id' => (int) $row->id, 'org' => $org];
            }
        }

        return $out;
    }

    private function casesWaiting(?int $only): int
    {
        if (! ShiftSchema::hasTable('talent_offboarding_cases')) {
            return 0;
        }

        // before the migration of the access columns every exit case past its last working day is "waiting": there is nowhere yet to record that a door was closed
        $query = DB::table('talent_offboarding_cases')->whereNull('deleted_at')->whereNotNull('last_working_day')
            ->when(ShiftSchema::hasColumn('talent_offboarding_cases', 'access_closed_at'), fn ($q) => $q->whereNull('access_closed_at'))
            ->where('last_working_day', '<', gmdate('Y-m-d', time() + 86400))
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Withdrawn', 'withdrawn', 'cancelled']));
        if ($only !== null) {
            $query->where('sub_institute_id', $only);
        }

        return (int) $query->count();
    }

    /**
     * @param  iterable<object>  $rows  each with `user_id` and `org`
     * @return array<int, array{org: int, people: int, tokens: int, ids: list<int>}>
     */
    private function grouped(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $org = (int) $row->org;
            $out[$org] ??= ['org' => $org, 'people' => 0, 'tokens' => 0, 'ids' => []];
            $out[$org]['tokens']++;
            if (! in_array((int) $row->user_id, $out[$org]['ids'], true)) {
                $out[$org]['ids'][] = (int) $row->user_id;
                $out[$org]['people']++;
            }
        }
        ksort($out);

        return $out;
    }

    /** @param array<int, array{tokens: int}> $groups */
    private function total(array $groups): int
    {
        return array_sum(array_column($groups, 'tokens'));
    }

    /** @param array<int, array{org: int, people: int, tokens: int, ids: list<int>}> $groups */
    private function detail(array $groups, bool $ids): void
    {
        foreach ($groups as $group) {
            $this->line(sprintf('     org %d: %d person(s), %d sign-in(s)%s', $group['org'], $group['people'], $group['tokens'], $ids ? ' ids ' . implode(',', $group['ids']) : ''));
        }
    }
}
