<?php

namespace App\Services\Leave\Policy;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Services\Leave\LeaveAnalyticsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE BALANCE FACADE: what every screen and every rule asks when it wants to know "how many days of this leave does this person have". One answer for an organisation whose engine is on.
 *
 * RECOMPUTED ON READ. Nothing about grants is stored. A person's balance on a date is `LeaveAccrual::compute(timeline, joinDate, exitDate, usage, asOf, fyStartMonth, start)` where
 *   - `timeline` is the policy in force for THIS person on each date (the person's own, their department's, their category's or the organisation's, `Resolver`), so a policy changed in
 *     October leaves April to September exactly as they were;
 *   - `start` is where the engine began for this person: the date and amount of their latest `opening` ledger row (`LeaveLedger`);
 *   - `usage` is their leave.
 *
 * USAGE. The person's non-deleted `hrms_emp_leaves` rows of the leave type that are `approved` (the paid part) or `pending` (reserved). `approved_lwp` (the unpaid part of a split),
 * `rejected`, `cancelled`, `sent_back` and rows with `deleted_at` never reduce a balance. A request is a single decision, so its `chargeable_days` is assigned to its `from_date`: a request
 * that runs across the end of a leave year is charged wholly to the year it starts in. That is an APPROXIMATION and it is the documented one (LeavePreview makes the same). A row with NULL
 * `chargeable_days` falls back to `LeaveAnalyticsService::requestDays`. A balance is "as of the close of `asOf`": leave dated AFTER `asOf` is not in it yet (it reserves days only from
 * its own date); ask for a balance as of the leave's first day to know what that request would leave.
 *
 * WHEN THE PERSON HAS NO OPENING for a leave type: (1) someone who joined on or after the first day the type had a rule starts from their joining date, the ordinary way; (2) anyone else
 * (a person who was inactive at turn-on and came back, or a leave type added to the policy later) starts on the day before the type's first rule with an opening of nothing: days are never
 * granted for a time before the policy existed. An opening dated before the person's joining date (a person who had not joined at turn-on) is not used.
 *
 * JOINING AND EXIT DATE. The joining date is `tbluser.joined_date` (the only joining-date column the table has; a missing or zero date falls back to the typical person, two years before
 * the start of the first leave year the ledger covers, as in `LeavePreview`). The exit date is `tbluser.relieving_date`, used only when the person is no longer active (`status` is not 1)
 * and only when it is a real date after the joining date; an active person has none.
 *
 * WHICH LEAVE TYPES. Only the leave types that have a rule in the policy in force for the person on `asOf` and that are active and not deleted in the organisation. A leave type with no
 * rule is NOT in the result: the caller keeps using the old numbers for it.
 *
 * FAST. `forMany` answers a whole organisation with a constant number of queries: one read of the people, one of their leave, one of their openings, one of the leave type names, one of the
 * dates a policy starts, and two or three per date a policy starts on (`Resolver::resolveMany`), however many people there are. `forUser` is `forMany` for one person: there is one code path.
 *
 * `Resolver::timeline` builds the same timeline for one person, but each of its dates costs queries per person; `forMany` builds it for everyone at once from `Resolver::resolveMany` with
 * the same rule, and `LeaveBalanceTest` proves the two agree.
 */
final class LeaveBalance
{
    private const AREA = LeavePolicyArea::KEY;

    /** People per query: far below every driver's bound-parameter limit. */
    private const CHUNK = 500;

    private PolicyStore $store;

    private Resolver $resolver;

    private LeaveLedger $ledger;

    private ?LeaveAnalyticsService $analytics = null;

    public function __construct(?Resolver $resolver = null, ?PolicyStore $store = null, ?LeaveLedger $ledger = null)
    {
        $this->store = $store ?? new PolicyStore();
        $this->resolver = $resolver ?? new Resolver($this->store, new DbSubjectFacts());
        $this->ledger = $ledger ?? new LeaveLedger();
    }

    // ── the facade ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One person's balances as of the close of `$asOf`. All amounts are DAYS with two decimals; `balance` may be negative (a debt).
     *
     * `balance = opening + carried_in + entitlement_to_date - expired_so_far - used - pending`, all for the leave year that contains `$asOf`. `used` is the approved days, `pending` the days
     * of requests still waiting for a decision (reserved); both are already taken off `balance`. `opening` is the opening balance when the ledger began inside this leave year, else 0.
     *
     * @return array{as_of: string, leave_year: array{start: string, end: string}, policy: array{source: string, version: ?int, version_id: ?int}, leave_types: list<array{leave_type_id: int, leave_type: string, entitlement_to_date: float, carried_in: float, expired_so_far: float, opening: float, used: float, pending: float, balance: float}>}
     */
    public function forUser(int $tenant, int $userId, string $asOf): array
    {
        return $this->forMany($tenant, [$userId], $asOf)[$userId] ?? $this->none(LeaveCycle::check($asOf));
    }

    /**
     * Many people at once, in a constant number of queries. A person who is not in this organisation, or whose policy is `none`, gets an empty `leave_types`.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<string, mixed>>  keyed by user id, each the shape of `forUser`
     */
    public function forMany(int $tenant, array $userIds, string $asOf): array
    {
        $asOf = LeaveCycle::check($asOf);
        $ids = self::ids($userIds);
        if ($tenant <= 0 || $ids === []) {
            return [];
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->none($asOf);
        }

        $people = $this->people($tenant, $ids);
        $present = array_keys($people);
        if ($present === []) {
            return $out;
        }

        $timelines = $this->timelines($tenant, $present, $asOf);
        $names = $this->typeNames($tenant);
        $openings = $this->ledger->openingsFor($tenant, $present);
        $usage = $this->usage($tenant, $present, $asOf);
        $policies = [];

        foreach ($present as $id) {
            $timeline = $timelines[$id];
            $final = $timeline[count($timeline) - 1];
            $version = $final['version'];
            if ($version === null) {
                continue;   // no policy for this person: the module keeps its old numbers
            }

            $payload = $version->payload ?? [];
            $fy = LeaveCycle::startMonthOf($payload);
            $cycle = LeaveCycle::bounds($fy, $asOf);
            $typeIds = array_map('intval', array_keys((array) ($payload['leave_types'] ?? [])));
            sort($typeIds);

            $rows = [];
            foreach ($typeIds as $typeId) {
                if (! isset($names[$typeId])) {
                    continue;   // deleted or switched off since the policy was saved
                }

                $entries = [];
                foreach ($timeline as $entry) {
                    $rules = $entry['version']?->payload['leave_types'][$typeId] ?? null;
                    if ($entry['version'] !== null && is_array($rules)) {
                        $key = $entry['version']->id . ':' . $typeId;
                        $policies[$key] ??= AccrualPolicy::fromRules($rules);
                        $entries[] = ['from' => $entry['from'], 'policy' => $policies[$key]];
                    }
                }
                if ($entries === []) {
                    continue;
                }

                $rows[] = $this->one($typeId, $names[$typeId], $entries, $people[$id], $openings[$id][$typeId] ?? null, $usage[$id][$typeId] ?? [], $asOf, $fy, $cycle);
            }

            $out[$id] = [
                'as_of' => $asOf,
                'leave_year' => $cycle,
                'policy' => ['source' => $final['source'], 'version' => $version->versionNo, 'version_id' => $version->id],
                'leave_types' => $rows,
            ];
        }

        return $out;
    }

    /**
     * The leave the balance counts as taken (approved and pending, the very rows `forMany` reads, charged to each request's first day) dated on or before `$asOf`, per person and leave
     * type, oldest first. `LeaveEngineSwitch` asks it for the days already taken before the day it is turned on, so the opening it works out takes off exactly what the balance would.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<int, list<array{date: string, hundredths: int, status: string}>>>  [user id][leave type id] => usage
     */
    public function takenUpTo(int $tenant, array $userIds, string $asOf): array
    {
        $ids = self::ids($userIds);

        return $tenant <= 0 || $ids === [] ? [] : $this->usage($tenant, $ids, LeaveCycle::check($asOf));
    }

    // ── the shapes the old balance code returns ──────────────────────────────────────────────────────────────────────────────────

    /**
     * The shape of `LeaveAnalyticsService::entitlementByType`: `[leave type name][user id] => days`, for the active people of the organisation (optionally one department / one person).
     * For the engine "entitlement" is what the person can use in the leave year so far: the opening balance, plus carried-in days, plus every grant to `$asOf`, less what has expired, so
     * that `total - used` is exactly the balance.
     *
     * Pass what the old function returned as `$legacy`: the engine's numbers REPLACE it for the leave types the person's policy has a rule for and everything else stays as it was. (The old
     * function calls this, so this class never calls it back: no loop.) Without `$legacy` only the engine's leave types are returned.
     *
     * `$year` is the year the leave year STARTS in, as the old code means it; `$asOf` (default: today in the organisation's timezone, kept inside that leave year) is the date the balance is as of.
     *
     * @param  array<string, array<int, float>>  $legacy
     * @return array<string, array<int, float>>
     */
    public function entitlementShape(int $tenant, int $year, ?int $departmentId = null, ?int $employeeId = null, array $legacy = [], ?string $asOf = null): array
    {
        foreach ($this->yearBalances($tenant, $year, $departmentId, $employeeId, $asOf) as $userId => $balances) {
            foreach ($balances['leave_types'] as $row) {
                $legacy[$row['leave_type']][$userId] = self::totalOf($row);
            }
        }

        return $legacy;
    }

    /**
     * The shape of `LeaveAnalyticsService::consumedByType`: `[leave type name][user id] => days`. For the engine, consumed is what reduces the balance: the approved days plus the pending
     * (reserved) days of the leave year up to `$asOf`. The "Leave Without Pay" bucket is not the engine's: it stays as `$legacy` has it. See `entitlementShape` for `$legacy` and `$asOf`.
     *
     * @param  array<string, array<int, float>>  $legacy
     * @return array<string, array<int, float>>
     */
    public function consumedShape(int $tenant, int $year, ?int $departmentId = null, ?int $employeeId = null, array $legacy = [], ?string $asOf = null): array
    {
        $all = $this->yearBalances($tenant, $year, $departmentId, $employeeId, $asOf);
        $booked = $this->bookedAfter($tenant, $all);

        foreach ($all as $userId => $balances) {
            foreach ($balances['leave_types'] as $row) {
                // Leave booked for a later day of the leave year reduces what is left the moment it is approved or requested, as the old screens always showed it.
                $days = round($row['used'] + $row['pending'] + ($booked[$userId][(int) $row['leave_type_id']] ?? 0.0), 2);
                if ($days > 0 || isset($legacy[$row['leave_type']][$userId])) {
                    $legacy[$row['leave_type']][$userId] = $days;
                }
            }
        }

        return $legacy;
    }

    /**
     * The shape of `LeaveAnalyticsService::balancesForEmployee`: `['leave_types' => list<{leave_type, total, used, remaining}>, 'overall' => {total, used, remaining}]`, one row per leave type,
     * sorted by name. The engine's rows REPLACE the old rows of the same leave type; every other row of `$legacy` stays. `remaining` is `total - used` as the old code computes it (and 0
     * where there is no entitlement), so for an engine leave type it is the balance.
     *
     * @param  array{leave_types?: list<array<string, mixed>>, overall?: array<string, float>}  $legacy
     * @return array{leave_types: list<array<string, mixed>>, overall: array<string, float>}
     */
    public function balancesShape(int $tenant, int $year, int $employeeId, array $legacy = [], ?string $asOf = null): array
    {
        $rows = [];
        foreach ($legacy['leave_types'] ?? [] as $row) {
            $rows[(string) $row['leave_type']] = $row;
        }

        $all = $this->yearBalances($tenant, $year, null, $employeeId, $asOf);
        $booked = $this->bookedAfter($tenant, $all);

        foreach ($all[$employeeId]['leave_types'] ?? [] as $row) {
            $total = self::totalOf($row);
            // Leave booked for a later day of the leave year is already gone from what is left (see consumedShape).
            $used = round($row['used'] + $row['pending'] + ($booked[$employeeId][(int) $row['leave_type_id']] ?? 0.0), 2);
            $rows[$row['leave_type']] = [
                'leave_type' => $row['leave_type'],
                'total' => round($total, 2),
                'used' => round($used, 2),
                // LWP has no entitlement, so it can never show a remaining balance (the old rule, kept).
                'remaining' => $total > 0 ? round($total - $used, 2) : 0.0,
            ];
        }

        $names = array_keys($rows);
        sort($names);

        $ordered = [];
        $overallTotal = $overallUsed = 0.0;
        foreach ($names as $name) {
            $ordered[] = $rows[$name];
            $overallTotal += (float) $rows[$name]['total'];
            $overallUsed += (float) $rows[$name]['used'];
        }

        return [
            'leave_types' => $ordered,
            'overall' => [
                'total' => round($overallTotal, 2),
                'used' => round($overallUsed, 2),
                'remaining' => round(max($overallTotal - $overallUsed, 0), 2),
            ],
        ];
    }

    // ── one leave type of one person ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<array{from: string, policy: AccrualPolicy}>  $entries
     * @param  array{joined: ?string, exit: ?string}  $person
     * @param  array{date: string, hundredths: int}|null  $opening
     * @param  list<array{date: string, hundredths: int, status: string}>  $usage
     * @param  array{start: string, end: string}  $cycle
     * @return array<string, mixed>
     */
    private function one(int $typeId, string $name, array $entries, array $person, ?array $opening, array $usage, string $asOf, int $fy, array $cycle): array
    {
        $joined = $person['joined'];
        $first = $entries[0]['from'];

        if ($opening !== null && ($joined === null || $opening['date'] >= $joined)) {
            $start = ['date' => $opening['date'], 'opening_hundredths' => $opening['hundredths']];
            $anchor = $opening['date'];
        } elseif ($joined !== null && $joined >= $first) {
            $start = null;   // joined after the rules began: the ordinary ledger from the joining date
            $anchor = $joined;
        } else {
            $anchor = LeaveCycle::addDays($first, -1);   // nothing before the policy existed; a grant dated the first day is still granted
            $start = ['date' => $anchor, 'opening_hundredths' => 0];
        }

        $join = $joined ?? LeaveCycle::addMonths(LeaveCycle::bounds($fy, $anchor)['start'], -24);
        $exit = $person['exit'] !== null && $person['exit'] > $join ? $person['exit'] : null;
        $begin = $start['date'] ?? $join;

        $forCompute = [];
        $pending = 0;
        foreach ($usage as $u) {
            $date = max($u['date'], $join);   // leave dated before joining is charged on the joining date (as the preview does)
            if ($date > $asOf) {
                continue;
            }
            $forCompute[] = ['date' => $date, 'hundredths' => $u['hundredths']];
            if ($u['status'] === 'pending' && $date >= $cycle['start'] && $date >= $begin) {
                $pending += $u['hundredths'];
            }
        }

        $r = LeaveAccrual::compute($entries, $join, $exit, $forCompute, $asOf, $fy, $start);

        return [
            'leave_type_id' => $typeId,
            'leave_type' => $name,
            'entitlement_to_date' => self::days($r['entitlement_to_date']),
            'carried_in' => self::days($r['carried_in']),
            'expired_so_far' => self::days($r['expired_so_far']),
            'opening' => self::days($r['opening'] ?? 0),
            'used' => self::days($r['used'] - $pending),
            'pending' => self::days($pending),
            'balance' => self::days($r['balance']),
        ];
    }

    // ── reading the world, in a constant number of queries ──────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<int>  $ids
     * @return array<int, array{joined: ?string, exit: ?string}>  keyed by user id; only the people of this organisation
     */
    private function people(int $tenant, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'status', 'joined_date', 'relieving_date']);
            foreach ($rows as $row) {
                $out[(int) $row->id] = [
                    'joined' => self::realDate($row->joined_date ?? null),
                    'exit' => (int) ($row->status ?? 1) === 1 ? null : self::realDate($row->relieving_date ?? null),
                ];
            }
        }

        return $out;
    }

    /**
     * Each person's policy timeline over `[the day the engine began, asOf]`, the same rule as `Resolver::timeline` (an entry only where the person's own policy changes), for everyone at
     * once: one `resolveMany` per date on which any policy starts, not one per person.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{from: string, version: ?Version, source: string}>>
     */
    private function timelines(int $tenant, array $ids, string $asOf): array
    {
        $engineFrom = LeaveEngineSwitch::engineFrom($tenant);
        if ($engineFrom === null) {
            $org = $this->store->inForce($tenant, self::AREA, Scope::ORGANISATION, '', $asOf);
            $engineFrom = LeaveCycle::bounds(LeaveCycle::startMonthOf($org?->payload ?? []), $asOf)['start'];
        }
        $from = min($engineFrom, $asOf);

        $dates = array_merge([$from], $this->store->startDates($tenant, self::AREA, $from, $asOf));
        $resolved = [];
        foreach ($dates as $date) {
            $resolved[$date] = $this->resolver->resolveMany($tenant, self::AREA, $ids, $date);
        }

        $out = [];
        foreach ($ids as $id) {
            $list = [];
            $previous = null;
            foreach ($dates as $date) {
                $resolution = $resolved[$date][$id] ?? null;
                $key = $resolution?->version?->id;
                if ($list !== [] && $key === $previous) {
                    continue;
                }
                $previous = $key;
                $list[] = ['from' => $date, 'version' => $resolution !== null && $resolution->hasPolicy() ? $resolution->version : null, 'source' => $resolution?->source ?? 'none'];
            }
            $out[$id] = $list;
        }

        return $out;
    }

    /** @return array<int, string> id => name of the organisation's active, undeleted leave types */
    private function typeNames(int $tenant): array
    {
        return DB::table('hrms_leave_types')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->pluck('leave_type', 'id')
            ->map(fn ($n) => (string) $n)->all();
    }

    /**
     * Every approved and pending request of the people that starts on or before `$asOf`, as usage per person and leave type, oldest first.
     *
     * @param  list<int>  $ids
     * @return array<int, array<int, list<array{date: string, hundredths: int, status: string}>>>
     */
    private function usage(int $tenant, array $ids, string $asOf): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $rows = DB::table('hrms_emp_leaves')
                ->where('sub_institute_id', $tenant)
                ->whereIn('user_id', $chunk)
                ->whereNull('deleted_at')
                ->whereIn('status', ['approved', 'pending'])
                ->where('from_date', '<=', $asOf)
                ->orderBy('from_date')
                ->orderBy('id')
                ->get(['user_id', 'leave_type_id', 'from_date', 'to_date', 'day_type', 'chargeable_days', 'status']);

            foreach ($rows as $row) {
                $date = self::realDate($row->from_date ?? null);
                if ($date === null) {
                    continue;
                }
                $hundredths = (int) round($this->daysOf($row) * 100);
                if ($hundredths <= 0) {
                    continue;
                }
                $out[(int) $row->user_id][(int) $row->leave_type_id][] = ['date' => $date, 'hundredths' => $hundredths, 'status' => (string) $row->status];
            }
        }

        // Days cashed in are used days: the approved ones (the ledger's `encash` rows) and the requests still waiting (they reserve their days, like a pending leave request).
        foreach ($this->encashedUsage($tenant, $ids, $asOf) as $userId => $types) {
            foreach ($types as $typeId => $entries) {
                foreach ($entries as $entry) {
                    $out[$userId][$typeId][] = $entry;
                }
                usort($out[$userId][$typeId], static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
            }
        }

        return $out;
    }

    /**
     * Cashed-in days as usage: `encash` ledger rows (written once, when a request is approved; negative in the ledger) dated on or before `$asOf`, and the `pending` requests (dated the day they
     * were made). A rejected or cancelled request leaves nothing behind.
     *
     * @param  list<int>  $ids
     * @return array<int, array<int, list<array{date: string, hundredths: int, status: string}>>>
     */
    private function encashedUsage(int $tenant, array $ids, string $asOf): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->ledger->encashedUpTo($tenant, $chunk, $asOf) as $row) {
                $date = self::realDate($row['date']);
                if ($date !== null) {
                    $out[$row['user_id']][$row['leave_type_id']][] = ['date' => $date, 'hundredths' => $row['hundredths'], 'status' => 'approved'];
                }
            }

            if (! self::tableExists('hrms_leave_encashment')) {
                continue;
            }
            $pending = DB::table('hrms_leave_encashment')
                ->where('sub_institute_id', $tenant)
                ->whereIn('user_id', $chunk)
                ->where('status', 'pending')
                ->get(['user_id', 'leave_type_id', 'hundredths', 'created_at']);
            foreach ($pending as $row) {
                $date = self::realDate(substr((string) $row->created_at, 0, 10));
                $days = (int) $row->hundredths;
                if ($date !== null && $days > 0 && $date <= $asOf) {
                    $out[(int) $row->user_id][(int) $row->leave_type_id][] = ['date' => $date, 'hundredths' => $days, 'status' => 'pending'];
                }
            }
        }

        return $out;
    }

    /** information_schema directly (Schema::hasTable() throws on live's MariaDB 10.1); sqlite, the PHPUnit database, has none. Asked once per process. */
    private static function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);   // a test creates and drops tables as it goes: not remembered
        }

        static $known = [];
        if (! array_key_exists($table, $known)) {
            $known[$table] = DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        }

        return $known[$table];
    }

    /** The days a request costs: what was stored when it was applied for, else what the old code works out from its dates. */
    private function daysOf(object $row): float
    {
        return $row->chargeable_days !== null && $row->chargeable_days !== ''
            ? (float) $row->chargeable_days
            : $this->analytics()->requestDays((string) $row->from_date, $row->to_date !== null ? (string) $row->to_date : null, $row->day_type);
    }

    /**
     * Approved and pending leave that STARTS after each person's `as_of` day and inside their own leave year, in days, per person and leave type. The engine's balance is as of a day, so
     * these are the days the screens must take off as well: a leave booked for March is already not available in December.
     *
     * @param  array<int, array<string, mixed>>  $balances  the result of `forMany`
     * @return array<int, array<int, float>>  [user id][leave type id] => days
     */
    private function bookedAfter(int $tenant, array $balances): array
    {
        $people = [];
        $earliest = null;
        $latest = null;
        foreach ($balances as $userId => $balance) {
            if (($balance['leave_types'] ?? []) === []) {
                continue;
            }
            $people[(int) $userId] = [(string) $balance['as_of'], (string) $balance['leave_year']['end']];
            $earliest = $earliest === null ? $balance['as_of'] : min($earliest, $balance['as_of']);
            $latest = $latest === null ? $balance['leave_year']['end'] : max($latest, $balance['leave_year']['end']);
        }
        if ($people === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk(array_keys($people), self::CHUNK) as $chunk) {
            $rows = DB::table('hrms_emp_leaves')
                ->where('sub_institute_id', $tenant)
                ->whereIn('user_id', $chunk)
                ->whereNull('deleted_at')
                ->whereIn('status', ['approved', 'pending'])
                ->where('from_date', '>', $earliest)
                ->where('from_date', '<=', $latest)
                ->get(['user_id', 'leave_type_id', 'from_date', 'to_date', 'day_type', 'chargeable_days']);

            foreach ($rows as $row) {
                $date = self::realDate($row->from_date ?? null);
                [$asOf, $end] = $people[(int) $row->user_id];
                if ($date === null || $date <= $asOf || $date > $end) {
                    continue;
                }
                $out[(int) $row->user_id][(int) $row->leave_type_id] = ($out[(int) $row->user_id][(int) $row->leave_type_id] ?? 0.0) + $this->daysOf($row);
            }
        }

        return $out;
    }

    /**
     * The balances of the active people for a leave year of the old code (`$year` is where it starts), as of `$asOf` or today.
     *
     * @return array<int, array<string, mixed>>
     */
    private function yearBalances(int $tenant, int $year, ?int $departmentId, ?int $employeeId, ?string $asOf): array
    {
        if ($tenant <= 0 || $year < 1900 || $year > 2200) {
            return [];
        }

        $ids = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        if ($asOf === null) {
            $today = TenantClock::today($tenant);
            $org = $this->resolver->organisationDefault($tenant, self::AREA, $today);
            $fy = LeaveCycle::startMonthOf($org?->payload ?? []);
            $window = LeaveCycle::bounds($fy, sprintf('%04d-%02d-01', $year, $fy));
            $asOf = min(max($today, $window['start']), $window['end']);
        }

        return $this->forMany($tenant, $ids, $asOf);
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> the answer for a person with no policy (or not in the organisation) */
    private function none(string $asOf): array
    {
        return [
            'as_of' => $asOf,
            'leave_year' => LeaveCycle::bounds(LeaveCycle::DEFAULT_START_MONTH, $asOf),
            'policy' => ['source' => 'none', 'version' => null, 'version_id' => null],
            'leave_types' => [],
        ];
    }

    /** What a person can use in the leave year to date: the identity `total - used - pending = balance`. @param array<string, mixed> $row */
    private static function totalOf(array $row): float
    {
        return round($row['opening'] + $row['carried_in'] + $row['entitlement_to_date'] - $row['expired_so_far'], 2);
    }

    private function analytics(): LeaveAnalyticsService
    {
        return $this->analytics ??= new LeaveAnalyticsService();
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /** A real `YYYY-MM-DD` date from a date or date-time column, or null (empty, MariaDB's zero date, garbage). */
    private static function realDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = substr(trim((string) $value), 0, 10);

        return LeaveCycle::isDate($text) ? $text : null;
    }

    private static function days(int $hundredths): float
    {
        return round($hundredths / 100, 2);
    }
}
