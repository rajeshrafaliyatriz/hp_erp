<?php

namespace App\Services\Leave\Policy;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Leave\LeaveAnalyticsService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE ON / OFF OF THE LEAVE ENGINE FOR ONE ORGANISATION.
 *
 * The engine is a property of the ORGANISATION: two `tenant_setting` keys, `ms.leave.engine` (`on` | `off`) and `ms.leave.engine_from` (`Y-m-d`). This class is the only writer of them
 * (`TenantSettings::save` has an allow-list that does not hold them, deliberately: nothing else can flip the engine by accident).
 *
 * TURN ON, TODAY ONLY. The opening balance of everyone is TODAY's balance on the old screens, so a later date would lose the days taken in between. For every active person and every leave
 * type of THEIR policy an `opening` row is written to the ledger (`LeaveLedger`), once (`ref_key` = `turn-on:Y-m-d`). The opening is what the old screens show today (allocation less the
 * approved and pending days of the leave year), never negative (a person over their old allowance opens at 0; the excess is not carried as a debt), with ONE adjustment: leave already booked
 * for today or a later day is added back, because the engine counts a request from its own first day and would otherwise take those days off twice.
 *
 * HOW PEOPLE START (the opening mode, chosen by the administrator BEFORE confirming). `legacy`, "the days people have left now", is what the paragraph above describes. It is right for an
 * organisation whose old allocation is real, and wrong for one that never configured leave allocation: the old allocation is empty, "remaining" is 0, and a policy of 21 days a year would
 * leave everybody with nothing until the next leave year. `policy`, "the new rules, as if they had applied since the leave year began", opens each person at what the policy's own replay
 * from the first day of the current leave year gives (the same replay as the preview's `differences`: joiners share by their joining date, the cap as the rules say) less the leave they
 * already took in this leave year BEFORE today, never below 0. Leave dated today or later is not taken off in either mode: the engine counts it on the day it falls. The default is `policy`
 * when the organisation has no old allocation row for any leave type of the policy in the current leave year (nothing was ever configured), otherwise `legacy`. The opening is then FRESH
 * days of the current leave year in both modes; nothing else about the engine changes with the mode.
 *
 * TURN OFF, TODAY ONLY. While the engine is on, nothing is written to `hrms_leave_allocation`. At turn-off ONLY, the engine writes one employee-level row per person and leave type for the
 * current leave year, so that the old code shows what the engine showed: remaining = engine balance (less leave already booked for after today, which the old code takes off at once).
 * Only rows of this organisation, person, leave type and that year are touched; every other year is left alone. The ledger and every stamp are left untouched.
 *
 * WHAT THE OLD READER CAN SHOW. `LeaveAnalyticsService::entitlementByType` reads an employee-level row only for two leave types (code LTY009: added to the department grant, or replacing it
 * during probation; code LTY001: replacing it during probation only). For those two the row written here is chosen so that the old reader shows the right total (the department grant is
 * subtracted for LTY009). For every other leave type the old reader ignores employee rows altogether: the row is written (other readers use it) but the old Leave screens cannot show it
 * until that function honours an employee row for every leave type. `LeaveEngineSwitchTest` pins what is shown through the real `balancesForEmployee`.
 *
 * ASKING. `isOn` is asked on hot paths, so the two settings are remembered per process (for at most a minute, so a long-running worker cannot hold an old answer for ever); `turnOn` and
 * `turnOff` forget them, and tests call `flush()`. A database without the settings table has no engine to be on.
 */
final class LeaveEngineSwitch
{
    public const ENGINE_KEY = 'ms.leave.engine';

    public const FROM_KEY = 'ms.leave.engine_from';

    /** Rows shown in the preview tables; the totals are always given. */
    public const SHOWN = 50;

    /** How people start when the policy is turned on: the days they have left on the old screens, or the new rules applied since the leave year began. */
    public const MODE_LEGACY = 'legacy';

    public const MODE_POLICY = 'policy';

    /** @var list<array{id: string, label: string}> what the administrator is offered; the labels are the words the screen shows. */
    public const MODES = [
        ['id' => self::MODE_LEGACY, 'label' => 'The days people have left now'],
        ['id' => self::MODE_POLICY, 'label' => 'The new rules, as if they had applied since the leave year began'],
    ];

    /** A long-running process (a queue worker, the scheduler) must not hold an old answer for ever. */
    private const MEMO_SECONDS = 60;

    private const INSERT_CHUNK = 200;

    private const AREA = LeavePolicyArea::KEY;

    /** @var array<int, array{engine: string, from: ?string, today: ?string, at: float}> */
    private static array $memo = [];

    // ── asking ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the screen says: live (the engine is obeyed today) and from when.
     *
     * @return array{live: bool, from: ?string}
     */
    public static function state(int $tenant, string $today): array
    {
        $s = self::read($tenant);
        $on = $s['engine'] === 'on' && $s['from'] !== null;

        return ['live' => $on && $s['from'] <= $today, 'from' => $on ? $s['from'] : null];
    }

    /** Is the engine obeyed on `$asOf` (default: today in the organisation's timezone)? Memoised per process; see `flush()`. */
    public static function isOn(int $tenant, ?string $asOf = null): bool
    {
        $s = self::read($tenant);
        if ($s['engine'] !== 'on' || $s['from'] === null) {
            return false;
        }
        if ($asOf === null) {
            $asOf = self::$memo[$tenant]['today'] ??= TenantClock::today($tenant);
        }

        return $asOf >= $s['from'];
    }

    /** The day the engine was last turned on (kept after a turn-off, so the history of a ledger can be placed), or null when it never was. */
    public static function engineFrom(int $tenant): ?string
    {
        return self::read($tenant)['from'];
    }

    /** Forget every remembered answer (tests; the code that turns the engine on or off does it for itself). */
    public static function flush(): void
    {
        self::$memo = [];
    }

    // ── turning on ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What turning the engine on would do, shown BEFORE anyone confirms (the shape of `Area::turnOnPreview`).
     *
     * `blockers` are plain sentences and `ready` is true only when there are none. `notes` are warnings that do not stop it. `people` is the number of active people. `opening` is one row per person
     * and leave type of their policy, the first 50 in name order (`total_rows` says how many there are); `remaining` is the opening balance that is written when people start from the days they
     * have left now, `by_policy` the one that is written when they start from the new rules as if applied since the leave year began (see the class comment). `modes` are the two ways
     * to start, with the words to show, and `default_mode` the one to preselect. `differences` lists where the engine, replaying the proposed policy from the start of the current leave year
     * with an opening of nothing, gives a different entitlement to date than the old allocation shows (information for the administrator, never a blocker); at most 50, `total_differences`
     * says how many.
     *
     * @return array{ready: bool, blockers: list<string>, notes: list<string>, people: int, year: int, modes: list<array{id: string, label: string}>, default_mode: string, opening: list<array{person: string, leave_type: string, remaining: float, by_policy: float}>, total_rows: int, differences: list<array{person: string, leave_type: string, old: float, new: float, reason: string}>, total_differences: int}
     */
    public static function previewTurnOn(int $tenant, string $today): array
    {
        $plan = self::plan($tenant, $today);

        return [
            'ready' => $plan['blockers'] === [],
            'blockers' => $plan['blockers'],
            'notes' => $plan['notes'],
            'people' => $plan['people'],
            'year' => $plan['year'],
            'modes' => self::MODES,
            'default_mode' => $plan['default_mode'],
            'opening' => array_map(
                static fn (array $r): array => ['person' => $r['person'], 'leave_type' => $r['leave_type'], 'remaining' => $r['remaining'], 'by_policy' => $r['by_policy']],
                array_slice($plan['rows'], 0, self::SHOWN),
            ),
            'total_rows' => count($plan['rows']),
            'differences' => array_slice($plan['differences'], 0, self::SHOWN),
            'total_differences' => count($plan['differences']),
        ];
    }

    /**
     * Turn the engine on. Runs inside the caller's transaction. Refused (with the reason in words) unless the preview is ready and `$from` is today. Repeatable: asked again on the same day it
     * changes nothing, whatever the mode of the second ask (the ledger keeps one opening per person and leave type, the two settings are already what they would be set to).
     *
     * `$options['mode']` is how people start: `legacy` or `policy` (see the class comment). Anything else, or nothing, is the preview's `default_mode`; a wrong value is never an error.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws PolicyException
     */
    public static function turnOn(int $tenant, string $from, int $actorId, string $today, array $options = []): void
    {
        if ($from !== $today) {
            throw PolicyException::invalid("Turn it on today. The opening balance is today's balance, so a later date would lose the days taken in between.", ['from' => 'Choose today.']);
        }

        $state = self::read($tenant);
        if ($state['engine'] === 'on' && $state['from'] === $from) {
            return;
        }

        $plan = self::plan($tenant, $today);
        if ($plan['blockers'] !== []) {
            throw new PolicyException('not_ready', 'This cannot be turned on yet. ' . implode(' ', $plan['blockers']), ['blockers' => implode(' ', $plan['blockers'])]);
        }

        $mode = self::modeOf($options['mode'] ?? null, $plan['default_mode']);
        $byPolicy = $mode === self::MODE_POLICY;
        $items = array_map(static fn (array $r): array => [
            'user_id' => $r['user_id'],
            'leave_type_id' => $r['leave_type_id'],
            'effective_on' => $from,
            'hundredths' => $byPolicy ? $r['by_policy_hundredths'] : $r['hundredths'],
            'policy_version_id' => $r['version_id'],
            'note' => $byPolicy
                ? 'Opening balance when the leave policy was turned on: the new rules as if they had applied since the leave year began.'
                : 'Opening balance when the leave policy was turned on.',
        ], $plan['rows']);
        (new LeaveLedger())->appendMany($tenant, LeaveLedger::OPENING, 'turn-on:' . $from, $items, $actorId);

        self::write($tenant, self::ENGINE_KEY, 'on');
        self::write($tenant, self::FROM_KEY, $from);
        unset(self::$memo[$tenant]);
    }

    // ── turning off ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Turn the engine off: write the one-time allocation rows for the current leave year, then set the engine off. Runs inside the caller's transaction. Leaves the ledger and every stamp
     * untouched. Refused when `$from` is not today or the engine is not on.
     *
     * @throws PolicyException
     */
    public static function turnOff(int $tenant, string $from, int $actorId, string $today): void
    {
        if ($from !== $today) {
            throw PolicyException::invalid('Turn it off today. The old screens are given the balances as they are today.', ['from' => 'Choose today.']);
        }
        if (self::read($tenant)['engine'] !== 'on') {
            throw PolicyException::invalid('It is not turned on.');
        }

        $people = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->get(['id', 'department_id', 'probation_period_to']);
        $ids = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balances = (new LeaveBalance())->forMany($tenant, $ids, $today);

        // The engine is off from here: the old readers below really are the old readers.
        self::write($tenant, self::ENGINE_KEY, 'off');
        unset(self::$memo[$tenant]);

        $year = self::legacyYear($today);
        $analytics = new LeaveAnalyticsService();
        $consumed = $analytics->consumedByType($tenant, $year);
        $upcoming = self::booked($tenant, $year, $today, false);

        $types = [];
        foreach (DB::table('hrms_leave_types')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->get(['id', 'leave_type', 'leave_type_id']) as $t) {
            $types[(int) $t->id] = ['name' => (string) $t->leave_type, 'code' => (string) ($t->leave_type_id ?? '')];
        }

        $existing = [];   // "user:type" => ids of the person's rows of this year
        $department = [];  // [type][department] => value, the grants the old reader adds an employee row to
        foreach (DB::table('hrms_leave_allocation')->where('sub_institute_id', $tenant)->where('year', $year)->whereNull('deleted_at')->get(['id', 'employee_id', 'department_id', 'leave_type_id', 'value']) as $a) {
            if (empty($a->employee_id)) {
                $department[(int) $a->leave_type_id][(int) $a->department_id] = (float) $a->value;
            } else {
                $existing[(int) $a->employee_id . ':' . (int) $a->leave_type_id][] = (int) $a->id;
            }
        }

        $now = now()->format('Y-m-d H:i:s');
        $insert = [];
        foreach ($people as $person) {
            $userId = (int) $person->id;
            $onProbation = $person->probation_period_to !== null && substr((string) $person->probation_period_to, 0, 10) > $today;
            foreach ($balances[$userId]['leave_types'] ?? [] as $row) {
                $typeId = (int) $row['leave_type_id'];
                if (! isset($types[$typeId])) {
                    continue;
                }

                // What the old screens must show as the total: engine balance, plus everything the old code counts as used, less what is booked for after today.
                $target = max(0.0, round((float) $row['balance'] + (float) ($consumed[$types[$typeId]['name']][$userId] ?? 0) - (float) ($upcoming[$userId][$typeId] ?? 0), 2));
                $target = min($target, 9999.99);

                $value = $types[$typeId]['code'] === 'LTY009'
                    ? ($onProbation && $target > 0 ? $target : round($target - ($department[$typeId][(int) ($person->department_id ?? 0)] ?? 0.0), 2))
                    : $target;

                $key = $userId . ':' . $typeId;
                if (isset($existing[$key])) {
                    DB::table('hrms_leave_allocation')->whereIn('id', $existing[$key])->where('sub_institute_id', $tenant)->where('year', $year)
                        ->update(['value' => $value, 'updated_by' => $actorId, 'updated_at' => $now]);
                } else {
                    $insert[] = [
                        'employee_id' => $userId, 'department_id' => $person->department_id, 'leave_type_id' => $typeId, 'year' => $year, 'value' => $value,
                        'sub_institute_id' => $tenant, 'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
        }
        foreach (array_chunk($insert, self::INSERT_CHUNK) as $chunk) {
            DB::table('hrms_leave_allocation')->insert($chunk);
        }
    }

    // ── the plan of a turn-on ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Everything a turn-on does or would do, worked out once: the blockers and notes, the people, the opening of every person and leave type (both ways to start: `hundredths` / `remaining` from
     * the old allocation, `by_policy_hundredths` / `by_policy` from the policy's own replay), the mode to preselect, and where the engine differs from the old allocation. `rows` are in name
     * order and carry what `turnOn` writes.
     *
     * @return array{blockers: list<string>, notes: list<string>, people: int, year: int, default_mode: string, rows: list<array<string, mixed>>, differences: list<array<string, mixed>>}
     */
    private static function plan(int $tenant, string $today): array
    {
        LeaveCycle::check($today);
        $plan = ['blockers' => [], 'notes' => [], 'people' => 0, 'year' => self::legacyYear($today), 'default_mode' => self::MODE_LEGACY, 'rows' => [], 'differences' => []];

        $people = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->get(['id', 'first_name', 'last_name', 'joined_date']);
        $plan['people'] = $people->count();

        if (self::read($tenant)['engine'] === 'on') {
            $plan['blockers'][] = 'It is already on.';

            return $plan;
        }

        $store = new PolicyStore();
        $resolver = new Resolver($store, new DbSubjectFacts());
        $area = new LeavePolicyArea();

        $org = $resolver->organisationDefault($tenant, self::AREA, $today);
        if ($org === null) {
            $plan['blockers'][] = 'There is no leave policy for the whole organisation in force today. Save one first.';
        } elseif (((array) ($org->payload['leave_types'] ?? [])) === []) {
            $plan['blockers'][] = 'The leave policy has no leave type.';
        }

        // Every leave type any policy in force names (the organisation's, a department's, a person's ...).
        $named = [];
        foreach ($store->allInForce($tenant, self::AREA, $today) as $version) {
            if ($version->isSet()) {
                foreach (array_keys((array) ($version->payload['leave_types'] ?? [])) as $typeId) {
                    $named[(int) $typeId] = true;
                }
            }
        }
        $active = $area->leaveTypes($tenant);
        $missing = array_values(array_filter(array_keys($named), static fn (int $id): bool => ! isset($active[$id])));
        if ($missing !== []) {
            $known = DB::table('hrms_leave_types')->where('sub_institute_id', $tenant)->whereIn('id', $missing)->pluck('leave_type', 'id')->all();
            foreach ($missing as $typeId) {
                $plan['blockers'][] = isset($known[$typeId])
                    ? $known[$typeId] . ' is switched off or deleted but the leave policy still has a rule for it. Switch it on again, or save the policy without it.'
                    : "Leave type $typeId no longer exists but the leave policy still has a rule for it. Save the policy without it.";
            }
        }
        if ($plan['blockers'] !== []) {
            return $plan;
        }

        foreach ($active as $typeId => $name) {
            if (! isset($named[$typeId])) {
                $plan['notes'][] = $name . ' has no rule in the policy, so it keeps working as before.';
            }
        }

        // What the old screens show today, read through the old code itself.
        $year = $plan['year'];
        $analytics = new LeaveAnalyticsService();
        $entitlement = $analytics->entitlementByType($tenant, $year);
        $consumed = $analytics->consumedByType($tenant, $year);
        $booked = self::booked($tenant, $year, $today, true);

        // An organisation that never configured an allocation for any leave type of the policy is opened by the policy itself, otherwise by what the old screens show.
        $covered = array_values(array_filter(array_keys($named), static fn (int $id): bool => isset($active[$id])));
        $plan['default_mode'] = $covered !== [] && ! self::hasOldAllocation($tenant, $year, $covered) ? self::MODE_POLICY : self::MODE_LEGACY;

        $ids = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        $resolutions = $resolver->resolveMany($tenant, self::AREA, $ids, $today);
        // The leave the balance counts as taken, up to yesterday: the engine counts leave dated today or later itself, on the day it falls.
        $taken = (new LeaveBalance($resolver, $store))->takenUpTo($tenant, $ids, LeaveCycle::addDays($today, -1));

        $roster = [];
        foreach ($people as $p) {
            $roster[] = ['id' => (int) $p->id, 'name' => trim(((string) ($p->first_name ?? '')) . ' ' . ((string) ($p->last_name ?? ''))), 'joined' => self::realDate($p->joined_date ?? null)];
        }
        usort($roster, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        $notedBooked = false;
        foreach ($roster as $person) {
            $resolution = $resolutions[$person['id']] ?? null;
            if ($resolution === null || ! $resolution->hasPolicy()) {
                continue;
            }
            $payload = $resolution->version->payload ?? [];
            $fy = LeaveCycle::startMonthOf($payload);
            $yearStart = LeaveCycle::bounds($fy, $today)['start'];
            $typeIds = array_map('intval', array_keys((array) ($payload['leave_types'] ?? [])));
            sort($typeIds);

            foreach ($typeIds as $typeId) {
                if (! isset($active[$typeId])) {
                    continue;
                }
                $name = $active[$typeId];
                $rules = (array) $payload['leave_types'][$typeId];

                $total = (float) ($entitlement[$name][$person['id']] ?? 0);
                $used = (float) ($consumed[$name][$person['id']] ?? 0);
                $already = (float) ($booked[$person['id']][$typeId] ?? 0);
                $remaining = $total > 0 ? max(0.0, round($total - ($used - $already), 2)) : 0.0;
                if ($already > 0 && ! $notedBooked && $total > 0) {
                    $notedBooked = true;
                    $plan['notes'][] = 'Leave already booked for today or a later day is not taken off the opening balance: it is counted on the day it falls.';
                }

                // The policy replayed from the first day of the leave year with an opening of nothing: what it would have given by today. It serves the "differences" below and the second way to start.
                $join = $person['joined'] ?? LeaveCycle::addMonths($yearStart, -24);
                $start = $join < $yearStart ? ['date' => LeaveCycle::addDays($yearStart, -1), 'opening_hundredths' => 0] : null;
                $replay = LeaveAccrual::compute(AccrualPolicy::fromRules($rules), $join, null, [], $today, $fy, $start);
                $new = round($replay['entitlement_to_date'] / 100, 2);

                // What the person has already taken in this leave year before today, counted the way the balance counts it (a request on its first day; leave dated before joining on the joining day).
                $takenHundredths = 0;
                foreach ($taken[$person['id']][$typeId] ?? [] as $use) {
                    $date = $person['joined'] !== null && $use['date'] < $person['joined'] ? $person['joined'] : $use['date'];
                    if ($date >= $yearStart && $date < $today) {
                        $takenHundredths += $use['hundredths'];
                    }
                }
                $byPolicy = max(0, $replay['entitlement_to_date'] - $takenHundredths);

                $plan['rows'][] = [
                    'user_id' => $person['id'], 'leave_type_id' => $typeId, 'person' => $person['name'], 'leave_type' => $name,
                    'remaining' => $remaining, 'hundredths' => (int) round($remaining * 100), 'by_policy' => round($byPolicy / 100, 2), 'by_policy_hundredths' => $byPolicy,
                    'version_id' => $resolution->version->id,
                ];
                if (abs($new - round($total, 2)) > 0.004) {
                    $plan['differences'][] = [
                        'person' => $person['name'], 'leave_type' => $name, 'old' => round($total, 2), 'new' => $new,
                        'reason' => self::reason(round($total, 2), $new, $rules, $person['joined'], $yearStart),
                    ];
                }
            }
        }

        return $plan;
    }

    /** One plain sentence on why the policy's numbers differ from the old allocation. @param array<string, mixed> $rules */
    private static function reason(float $old, float $new, array $rules, ?string $joined, string $yearStart): string
    {
        $days = static fn (float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') . (abs($n - 1.0) < 1e-9 ? ' day' : ' days');

        if ($old <= 0) {
            return 'There is no allocation recorded today for this leave. The new policy gives ' . $days($new) . ' so far this year.';
        }
        if (($rules['arrives'] ?? '') === 'monthly') {
            return 'The new policy adds days every month: ' . $days($new) . ' so far this year. The old allocation shows ' . $days($old) . ' for the whole year.';
        }
        if ($joined !== null && $joined > $yearStart && ($rules['joiner_proration'] ?? 'none') !== 'none') {
            return 'This person joined during the leave year, so the new policy gives a share of the year: ' . $days($new) . '. The old allocation shows ' . $days($old) . '.';
        }

        return 'The new policy gives ' . $days($new) . ' for the year. The old allocation shows ' . $days($old) . '.';
    }

    // ── how people start ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The mode asked for when it is one of the two, else `$default`: a wrong value is never an error. */
    private static function modeOf(mixed $asked, string $default): string
    {
        return $asked === self::MODE_LEGACY || $asked === self::MODE_POLICY ? $asked : $default;
    }

    /**
     * Has the organisation ever configured an old allocation (a department grant or a person's own row, not deleted) for any of these leave types in this leave year of the old code? An
     * organisation that has none was never opened by the old screens, so "what is left" would be nothing for everybody.
     *
     * @param  list<int>  $typeIds
     */
    private static function hasOldAllocation(int $tenant, int $year, array $typeIds): bool
    {
        return DB::table('hrms_leave_allocation')->where('sub_institute_id', $tenant)->where('year', $year)->whereNull('deleted_at')->whereIn('leave_type_id', $typeIds)->exists();
    }

    // ── the old code's own year and bookings ──────────────────────────────────────────────────────────────────────────────────────

    /** The leave year of the old code that contains `$today`: the year it STARTS in, the year runs April to March (`ResolvesLeaveContext::normaliseLeaveYear`). */
    private static function legacyYear(string $today): int
    {
        $year = (int) substr($today, 0, 4);

        return (int) substr($today, 5, 2) >= 4 ? $year : $year - 1;
    }

    /**
     * The days the old code counts as used (approved and pending, the days `consumedByType` sums) for leave that starts on or after (`$inclusive`) or strictly after `$date`: the leave the
     * engine will count itself on the day it falls. Same window and same filter as `consumedByType`.
     *
     * @return array<int, array<int, float>>  [user id][leave type id] => days
     */
    private static function booked(int $tenant, int $year, string $date, bool $inclusive): array
    {
        [$from, $to] = (new LeaveAnalyticsService())->leaveYearBounds($year);

        $rows = DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
            ->where('hel.sub_institute_id', $tenant)
            ->whereNull('hel.deleted_at')
            ->where('u.status', 1)
            ->whereIn('hel.status', LeaveAnalyticsService::CONSUMING_STATUSES)
            ->where('hel.from_date', '>=', $from)
            ->where('hel.to_date', '<=', $to)
            ->where('hel.from_date', $inclusive ? '>=' : '>', $date)
            ->get(['hel.user_id', 'hel.leave_type_id', 'hel.chargeable_days']);

        $out = [];
        foreach ($rows as $row) {
            $user = (int) $row->user_id;
            $type = (int) $row->leave_type_id;
            $out[$user][$type] = round(($out[$user][$type] ?? 0) + (float) ($row->chargeable_days ?? 0), 2);
        }

        return $out;
    }

    // ── the two settings ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{engine: string, from: ?string, today: ?string, at: float} */
    private static function read(int $tenant): array
    {
        $now = microtime(true);
        $hit = self::$memo[$tenant] ?? null;
        if ($hit !== null && $now - $hit['at'] < self::MEMO_SECONDS) {
            return $hit;
        }

        try {
            $values = DB::table('tenant_setting')->where('sub_institute_id', $tenant)->whereIn('setting_key', [self::ENGINE_KEY, self::FROM_KEY])->get(['setting_key', 'setting_value'])
                ->pluck('setting_value', 'setting_key');
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'no such table') || (string) ($e->errorInfo[1] ?? '') === '1146') {
                return ['engine' => 'off', 'from' => null, 'today' => null, 'at' => $now];   // a database without the settings table has no engine to be on (not remembered)
            }
            throw $e;
        }

        $from = self::realDate($values[self::FROM_KEY] ?? null);

        return self::$memo[$tenant] = ['engine' => ($values[self::ENGINE_KEY] ?? 'off') === 'on' ? 'on' : 'off', 'from' => $from, 'today' => null, 'at' => $now];
    }

    /** The only write of these two keys. `tenant_setting` has a unique index on (sub_institute_id, setting_key). */
    private static function write(int $tenant, string $key, string $value): void
    {
        DB::table('tenant_setting')->updateOrInsert(
            ['sub_institute_id' => $tenant, 'setting_key' => $key],
            ['setting_value' => $value, 'updated_at' => now()->format('Y-m-d H:i:s')],
        );
    }

    private static function realDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = substr(trim((string) $value), 0, 10);

        return LeaveCycle::isDate($text) ? $text : null;
    }
}
