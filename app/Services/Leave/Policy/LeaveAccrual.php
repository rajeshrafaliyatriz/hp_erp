<?php

namespace App\Services\Leave\Policy;

use InvalidArgumentException;

/**
 * THE leave accrual function. Pure: the same inputs always give the same answer, nothing is read from or written to anywhere, and every number is an integer count of HUNDREDTHS of a
 * day. The preview, the engine and the tests all call this one function.
 *
 * It computes the ledger of ONE leave type for ONE employee record, as of close of business on `$asOf` (oracle A2: a grant, a day's usage and an end-of-day event dated `$asOf` are all
 * included). The meaning of every awkward case is fixed in `docs/platform-services/master-setup/_evidence/oracle/README.md` (A1-A11) and proven against an independent Python calculator
 * (`ms_oracle.py`); the oracle walks the calendar one day at a time, this function visits only the days on which something can happen (a grant, a day of usage, the expiry of carried
 * days, the last day of the leave year) in exactly the same order inside a day, so it reaches the same answer in a few hundred steps instead of thousands.
 *
 * Inside one day, in this order:
 *  1. START OF DAY: a grant that falls due (a joiner's first grant on the join date; the first day of the leave year when it arrives yearly; the 1st of the month when it arrives monthly)
 *     is issued if the person has not exited (date before the exit date), has completed `eligibility_after_months` whole months of service on that day (a skipped grant is never
 *     back-filled), and, with a balance ceiling, only as much as fits under it (the part that does not fit is not granted; a fully clipped grant is not an event).
 *  2. DURING THE DAY: the day's usage is taken, carried-in days first, then this year's days; whatever neither can cover becomes debt (a negative balance). Usage is NOT checked against
 *     the balance here: whether a request may be made is `LeaveRules`.
 *  3. END OF DAY: (a) carried-in days still unused on their expiry day expire; (b) on the last day of the leave year the year-end rule runs: a debt is carried in full (never forgiven);
 *     otherwise nothing / up to the cap / everything carries, and the rest expires.
 *
 * Exit stops GRANTS only (nothing on or after the exit date, no pro-rata of the exit); expiry and the year-end rule keep running on the record (oracle A7).
 *
 * `$usage` is a list of `['date' => 'Y-m-d', 'hundredths' => int]` (approved days taken; several entries on one date are added). Usage dated before the join date is refused; usage dated
 * after `$asOf` is ignored. `$fyStartMonth` (1..12) is the month the leave year starts in (the organisation's financial year).
 *
 * A POLICY TIMELINE. The first argument is either one `AccrualPolicy` (the policy for the whole employment: a timeline with one entry from the join date) or a list of
 * `['from' => 'Y-m-d', 'policy' => AccrualPolicy]` in strictly increasing `from` order (a policy change). Every EVENT uses the policy in force on ITS OWN DATE, so a change never rewrites
 * what already happened (the rule of the owner: a policy change must never rewrite history):
 *  - a grant due on day D uses the policy in force on D: its amount, how it arrives, the joiner's share, the months of service it needs, the balance ceiling it is clipped to;
 *  - the year-end rule on the last day of a leave year uses the policy in force on THAT day (expire / carry up to the cap / keep adding);
 *  - the carried-in days of a year expire after the months set by the policy in force on the FIRST day of that year (the day they were carried in);
 *  - the policy in force on D is the entry with the latest `from` that is on or before D; before the first entry's `from` the first entry applies (the earliest known policy governs
 *    the days before it was recorded). A policy effective on a date is in force on that date itself.
 * Changing HOW DAYS ARRIVE in the middle of a leave year: grants already made stay exactly as they were; from the day the new policy is in force the new pattern applies. Yearly to
 * monthly: monthly grants start on the first 1st of a month that is on or after the change (a change effective 1 Oct grants on 1 Oct, a change effective 15 Oct grants on 1 Nov), and
 * nothing is made up for the months before. Monthly to yearly: nothing arrives until the next first day of a leave year. Nothing already granted is ever taken back or topped up;
 * a lower ceiling only stops later grants (it does not reduce a balance already above it, oracle A9).
 *
 * AN ENGINE START WITH AN OPENING BALANCE (`$start = ['date' => 'Y-m-d', 'opening_hundredths' => int]`), for an organisation that turns the engine on part-way through a year. The
 * ledger begins ON the start date, not the join date: nothing before it is walked or granted, and usage dated before it is ignored (but, as always, usage before the join date is
 * refused). The opening balance is FRESH days of the leave year that contains the start date (not carried-in days), so the year-end rule treats them like any days of that year; a
 * negative opening is a debt. The opening already includes everything granted for the year it opens in, so NO grant is issued on or before the start date: the first grant is the next
 * one due after it (the next 1st for monthly, the next first day of a leave year for yearly; a grant dated the start date itself is not issued even when the start date is a 1st). The
 * months of service a grant needs are still counted from the JOIN date. The start date cannot be before the join date. An `$asOf` before the start date has no ledger: all zeros.
 * With a start the result also carries `opening` (the opening balance when `$asOf` is in the leave year of the start date, else 0) and the identity is
 * `balance = carried_in + opening + entitlement_to_date - expired_so_far - used`.
 */
final class LeaveAccrual
{
    /**
     * Returns the leave year containing `$asOf`: `carried_in` is signed (negative = a debt brought in), and
     * `balance = carried_in + entitlement_to_date - expired_so_far - used` (plus `opening` when a `$start` is given). Event lists are chronological and hold only amounts above zero.
     *
     * @param  AccrualPolicy|list<array{from: string, policy: AccrualPolicy}>  $policy  one policy, or a timeline of them
     * @param  list<array{date: string, hundredths: int}>  $usage
     * @param  array{date: string, opening_hundredths: int}|null  $start  begin the ledger on this date with this opening balance
     * @return array{cycle_start: string, cycle_end: string, entitlement_to_date: int, carried_in: int, expired_so_far: int, used: int, balance: int, grant_events: list<array{date: string, hundredths: int}>, expire_events: list<array{date: string, hundredths: int, reason: string}>, opening?: int}
     */
    public static function compute(AccrualPolicy|array $policy, string $joinDate, ?string $exitDate, array $usage, string $asOf, int $fyStartMonth, ?array $start = null): array
    {
        $join = LeaveCycle::check($joinDate);
        $asOf = LeaveCycle::check($asOf);
        $exit = $exitDate === null ? null : LeaveCycle::check($exitDate);
        if ($exit !== null && $exit <= $join) {
            throw new InvalidArgumentException('The exit date must be after the join date.');
        }
        $timeline = self::timeline($policy, $join);

        $startDate = null;
        $opening = 0;
        if ($start !== null) {
            $startDate = LeaveCycle::check((string) ($start['date'] ?? ''));
            $opening = $start['opening_hundredths'] ?? null;
            if (! is_int($opening)) {
                throw new InvalidArgumentException('The opening balance must be a whole number of hundredths.');
            }
            if ($startDate < $join) {
                throw new InvalidArgumentException("The start date $startDate is before the join date $join.");
            }
        }
        $begin = $startDate ?? $join;   // the first day of the ledger

        $byDate = [];
        foreach ($usage as $entry) {
            $date = (string) ($entry['date'] ?? '');
            if (! LeaveCycle::isDate($date)) {
                throw new InvalidArgumentException("'$date' is not a date (expected YYYY-MM-DD).");
            }
            $hundredths = $entry['hundredths'] ?? null;
            if (! is_int($hundredths) || $hundredths < 0) {
                throw new InvalidArgumentException('Each day of usage must be a whole number of hundredths, zero or more.');
            }
            if ($date < $join) {
                throw new InvalidArgumentException("Usage dated $date is before the join date $join.");
            }
            $byDate[$date] = ($byDate[$date] ?? 0) + $hundredths;
        }
        ksort($byDate, SORT_STRING);

        $asOfCycle = LeaveCycle::bounds($fyStartMonth, $asOf);
        $cs = $asOfCycle['start'];
        $beginCycle = LeaveCycle::bounds($fyStartMonth, $begin);
        if ($asOf < $begin) {
            $zero = [
                'cycle_start' => $cs, 'cycle_end' => $asOfCycle['end'],
                'entitlement_to_date' => 0, 'carried_in' => 0, 'expired_so_far' => 0, 'used' => 0, 'balance' => 0,
                'grant_events' => [], 'expire_events' => [],
            ];

            return $start === null ? $zero : $zero + ['opening' => 0];
        }

        $single = count($timeline) === 1 ? $timeline[0]['policy'] : null;
        $anyMonthly = false;
        foreach ($timeline as $entry) {
            $anyMonthly = $anyMonthly || $entry['policy']->arrives === 'monthly';
        }
        // "Has completed N whole months of service on this day" (oracle A5) is true exactly from the day N months after the join date (clamped to the end of a shorter month): the
        // largest k with addMonths(join, k) <= day is at least N if and only if addMonths(join, N) <= day. The property test checks this against LeaveCycle::monthsCompleted.
        $eligibleFrom = [];

        // The ledger: carried-in days, this year's days, and debt (never carried > 0 and debt > 0 at once after a year end).
        $carried = 0;
        $fresh = $startDate !== null ? max($opening, 0) : 0;
        $debt = $startDate !== null ? max(-$opening, 0) : 0;
        $carriedExpiry = null;
        $grants = [];
        $expires = [];

        $carriedInByCycle = [$beginCycle['start'] => 0];

        $usageDates = array_keys($byDate);
        $usageCount = count($usageDates);
        $usageAt = 0;

        $startYear = (int) substr($beginCycle['start'], 0, 4);
        $months = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'];
        while (true) {
            $year = sprintf('%04d', $startYear);
            $nextYear = sprintf('%04d', $startYear + 1);
            $cycleStart = $year . '-' . $months[$fyStartMonth - 1] . '-01';
            if ($cycleStart > $asOf) {
                break;
            }
            $cycleEnd = LeaveCycle::bounds($fyStartMonth, $cycleStart)['end'];
            $nextStart = $nextYear . '-' . $months[$fyStartMonth - 1] . '-01';

            // The days of this leave year on which something can happen.
            $days = [$cycleEnd => true];
            if ($join >= $cycleStart && $join <= $cycleEnd) {
                $days[$join] = true;
            }
            if ($anyMonthly) {
                for ($i = 0; $i < 12; $i++) {
                    $m0 = $fyStartMonth - 1 + $i;   // the 1st of each of the 12 months of the leave year
                    $first = ($m0 < 12 ? $year : $nextYear) . '-' . $months[$m0 % 12] . '-01';
                    if ($first >= $begin) {
                        $days[$first] = true;
                    }
                }
            } elseif ($cycleStart >= $begin) {
                $days[$cycleStart] = true;
            }
            while ($usageAt < $usageCount && $usageDates[$usageAt] <= $cycleEnd) {
                $days[$usageDates[$usageAt]] = true;
                $usageAt++;
            }
            if ($carriedExpiry !== null && $carriedExpiry >= $cycleStart && $carriedExpiry <= $cycleEnd) {
                $days[$carriedExpiry] = true;
            }
            ksort($days, SORT_STRING);

            foreach (array_keys($days) as $day) {
                if ($day > $asOf) {
                    break;
                }
                if ($day < $begin) {
                    continue;   // before the ledger began (a join-date or usage day ahead of the engine start)
                }
                $p = $single ?? self::policyAt($timeline, $day);

                // 1. start of day: a grant. With an engine start, nothing is granted on or before the start date (the opening balance includes it).
                $due = $startDate !== null && $day <= $startDate ? null : self::grantDue($p, $join, $day, $cycleStart, $cycleEnd);
                if ($due !== null && ($exit === null || $day < $exit)) {
                    $needs = $p->eligibilityAfterMonths;
                    $eligibleFrom[$needs] ??= LeaveCycle::addMonths($join, $needs);
                    if ($day >= $eligibleFrom[$needs]) {
                        $granted = $due;
                        if ($p->maxBalanceHundredths !== null) {
                            $granted = min($due, max(0, $p->maxBalanceHundredths - ($carried + $fresh - $debt)));
                        }
                        if ($granted > 0) {
                            $net = $fresh - $debt + $granted;   // a grant first pays off a debt
                            $fresh = max($net, 0);
                            $debt = max(-$net, 0);
                            $grants[] = ['date' => $day, 'hundredths' => $granted];
                        }
                    }
                }

                // 2. during the day: usage, carried-in days first.
                if (isset($byDate[$day])) {
                    $left = $byDate[$day];
                    $take = min($carried, $left);
                    $carried -= $take;
                    $left -= $take;
                    $take = min($fresh, $left);
                    $fresh -= $take;
                    $left -= $take;
                    $debt += $left;
                }

                // 3a. end of day: carried-in days that are still unused on their last day expire.
                if ($carriedExpiry === $day) {
                    if ($carried > 0) {
                        $expires[] = ['date' => $day, 'hundredths' => $carried, 'reason' => 'carry_expiry'];
                    }
                    $carried = 0;
                    $carriedExpiry = null;
                }

                // 3b. end of day: the year-end rule on the last day of the leave year (the policy in force on that day).
                if ($day === $cycleEnd) {
                    $total = $carried + $fresh - $debt;
                    if ($total <= 0) {
                        $carry = $total;                       // a debt is never forgiven
                    } elseif ($p->unused === 'expire') {
                        $carry = 0;
                    } elseif ($p->unused === 'carry_cap') {
                        $carry = min($total, $p->carryCapHundredths);
                    } else {
                        $carry = $total;                       // keep_adding
                    }
                    if ($total - $carry > 0) {
                        $expires[] = ['date' => $day, 'hundredths' => $total - $carry, 'reason' => 'cycle_end'];
                    }
                    $carried = max($carry, 0);
                    $debt = max(-$carry, 0);
                    $fresh = 0;
                    $carriedExpiry = null;
                    $carriedInByCycle[$nextStart] = $carry;
                    // The carried days expire after the months of the policy in force on the day they are carried in (the first day of the new leave year).
                    $expiryMonths = ($single ?? self::policyAt($timeline, $nextStart))->carryExpiryMonths;
                    if ($carried > 0 && $expiryMonths !== null) {
                        // The last day of the Nth calendar month counting the month the new year starts in as the first (April + 3 months -> 30 June).
                        $carriedExpiry = LeaveCycle::addDays(LeaveCycle::addMonths($nextStart, $expiryMonths), -1);
                    }
                }
            }

            $startYear++;
        }

        $entitlement = 0;
        $grantEvents = [];
        foreach ($grants as $g) {
            if ($g['date'] >= $cs && $g['date'] <= $asOf) {
                $entitlement += $g['hundredths'];
                $grantEvents[] = $g;
            }
        }
        $expired = 0;
        $expireEvents = [];
        foreach ($expires as $e) {
            if ($e['date'] >= $cs && $e['date'] <= $asOf) {
                $expired += $e['hundredths'];
                $expireEvents[] = $e;
            }
        }
        $used = 0;
        foreach ($byDate as $date => $hundredths) {
            if ($date >= $cs && $date >= $begin && $date <= $asOf) {
                $used += $hundredths;
            }
        }

        $result = [
            'cycle_start' => $cs,
            'cycle_end' => $asOfCycle['end'],
            'entitlement_to_date' => $entitlement,
            'carried_in' => $carriedInByCycle[$cs] ?? 0,
            'expired_so_far' => $expired,
            'used' => $used,
            'balance' => $carried + $fresh - $debt,
            'grant_events' => $grantEvents,
            'expire_events' => $expireEvents,
        ];

        return $start === null ? $result : $result + ['opening' => $cs === $beginCycle['start'] ? $opening : 0];
    }

    /**
     * The timeline as a list of `['from', 'policy']`; a single policy is a timeline of one entry from the join date.
     *
     * @param  AccrualPolicy|list<array{from: string, policy: AccrualPolicy}>  $policy
     * @return list<array{from: string, policy: AccrualPolicy}>
     */
    private static function timeline(AccrualPolicy|array $policy, string $join): array
    {
        if ($policy instanceof AccrualPolicy) {
            return [['from' => $join, 'policy' => $policy]];
        }
        if ($policy === [] || ! array_is_list($policy)) {
            throw new InvalidArgumentException('A policy timeline is a list of entries with at least one.');
        }

        $out = [];
        $previous = null;
        foreach ($policy as $entry) {
            if (! is_array($entry) || ! ($entry['policy'] ?? null) instanceof AccrualPolicy) {
                throw new InvalidArgumentException("Each policy timeline entry needs a 'policy' (an AccrualPolicy) and a 'from' date.");
            }
            $from = LeaveCycle::check((string) ($entry['from'] ?? ''));
            if ($previous !== null && $from <= $previous) {
                throw new InvalidArgumentException('The entries of a policy timeline must be in strictly increasing date order.');
            }
            $out[] = ['from' => $from, 'policy' => $entry['policy']];
            $previous = $from;
        }

        return $out;
    }

    /**
     * The policy in force on `$day`: the entry with the latest `from` on or before it; before the first entry, the first.
     *
     * @param  list<array{from: string, policy: AccrualPolicy}>  $timeline
     */
    private static function policyAt(array $timeline, string $day): AccrualPolicy
    {
        $found = $timeline[0]['policy'];
        foreach ($timeline as $entry) {
            if ($entry['from'] > $day) {
                break;
            }
            $found = $entry['policy'];
        }

        return $found;
    }

    /** The amount due on `$day` before the eligibility, exit and ceiling checks, or null when no grant falls on that day. */
    private static function grantDue(AccrualPolicy $policy, string $join, string $day, string $cycleStart, string $cycleEnd): ?int
    {
        if ($day === $join) {
            return self::firstGrant($policy, $join, $cycleStart, $cycleEnd);
        }
        if ($policy->arrives === 'yearly') {
            return $day === $cycleStart ? $policy->amountHundredths : null;
        }

        return substr($day, 8, 2) === '01' ? $policy->amountHundredths : null;
    }

    /**
     * The grant dated the join date, with the joiner's share applied. A yearly joiner on the first day of the leave year, or a monthly joiner on the 1st, gets the full amount; so does
     * anyone when the policy gives joiners the full amount. Otherwise: by_month counts the join month whole (Jun..Mar = 10 of 12); by_day counts the join date to the end of the period
     * inclusive over the days of the leave year (365 / 366) or of the month. Rounded half up, in integers.
     */
    private static function firstGrant(AccrualPolicy $policy, string $join, string $cycleStart, string $cycleEnd): int
    {
        $amount = $policy->amountHundredths;
        $proration = $policy->joinerProration;

        if ($policy->arrives === 'yearly') {
            if ($join === $cycleStart || $proration === 'none') {
                return $amount;
            }
            if ($proration === 'by_month') {
                $months = ((int) substr($cycleEnd, 0, 4) * 12 + (int) substr($cycleEnd, 5, 2)) - ((int) substr($join, 0, 4) * 12 + (int) substr($join, 5, 2)) + 1;

                return self::halfUp($amount, $months, 12);
            }

            return self::halfUp($amount, LeaveCycle::daysBetween($join, $cycleEnd) + 1, LeaveCycle::daysBetween($cycleStart, $cycleEnd) + 1);
        }

        $joinDay = (int) substr($join, 8, 2);
        if ($joinDay === 1 || $proration === 'none') {
            return $amount;
        }
        $daysInMonth = LeaveCycle::daysInMonth((int) substr($join, 0, 4), (int) substr($join, 5, 2));

        return self::halfUp($amount, $daysInMonth - $joinDay + 1, $daysInMonth);
    }

    /** round-half-up of `$amount * $numerator / $denominator` in whole-number arithmetic (150 x 1/12 = 12.5 -> 13). */
    private static function halfUp(int $amount, int $numerator, int $denominator): int
    {
        return intdiv(2 * $amount * $numerator + $denominator, 2 * $denominator);
    }
}
