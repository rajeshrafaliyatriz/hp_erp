<?php

namespace App\Services\Leave\Policy;

use App\Domain\MasterSetup\PolicyException;
use Illuminate\Support\Facades\DB;

/**
 * What a leave policy does to one person, for the Master Setup preview. It reads the person and their leave, then asks `LeaveAccrual::compute` (the SAME function the leave module will
 * use) for every number: nothing here re-implements the arithmetic, so the preview cannot disagree with the result.
 *
 * WHO. With no `user_id`, a TYPICAL person: someone who joined on the first day of the leave year containing `as_of` (or, when a rule makes new joiners wait some months, that many months
 * before it, so the rule does not leave the example empty) and has taken no leave. This is what turning the policy on for the first time really gives such a person: the new rules as if they
 * had applied since the leave year began, with nothing carried in from before. With a `user_id`, that person of this
 * organisation (another organisation's person is `PolicyException::notFound`): the joining date is `tbluser.joined_date` (the only joining-date column the table has; `join_year` is a
 * year label, and `created_at` is when the row was made). That column is sparse (14 of 299 live people have it) and may hold MariaDB's zero date, so a missing or invalid date falls
 * back to the typical joining date and says so (`person.joined` is null). The person is treated as still employed: the exit and relieving dates are not
 * read.
 *
 * THEIR LEAVE. Every `approved` and `pending` request of the person in this organisation that is not deleted (`deleted_at` null); `approved_lwp` (the unpaid part of a split) is not
 * counted, it never drew on a balance. Each request's `chargeable_days` is assigned to its `from_date` as ONE day of usage. This is an APPROXIMATION for the preview only (a request
 * that runs across the end of a leave year, or across the months of the series, is charged wholly to the day it starts); the leave module itself will count each day. A row with no
 * stored `chargeable_days` counts its calendar days. A request that starts before the joining date is charged on the joining date. Future approved leave counts from its own date, so
 * the later months of the series show it.
 *
 * WHAT COMES BACK (all amounts in DAYS with two decimals; `balance` may be negative = a debt):
 *   as_of, leave_year {start, end}, person {id, name, joined} | null, typical,
 *   leave_types: a list, in leave type id order, of
 *     id, name, entitlement_to_date, used, balance                         (the leave year containing as_of, to the close of as_of)
 *     next_grant {date, days} | null                                       (the next day days arrive after as_of, looking to the end of the next leave year)
 *     year_end {carry_days, expire_days}                                   (what the year-end rule does on the last day of this leave year, if nothing else changes: carry_days is
 *                                                                           the balance carried in, negative for a debt; expire_days is what is lost)
 *     series                                                               (12 items {month: 'Y-m', balance}: the balance at the close of the last day of each month of this leave year,
 *                                                                           the year-end rule included in the last month)
 */
final class LeavePreview
{
    /**
     * @param  array<string, mixed>  $cleanPayload  a cleaned `LeavePolicyArea` payload (`cycle_start_month`, `leave_types`)
     * @param  array<string, mixed>  $subject  `['user_id' => ?int, 'as_of' => 'Y-m-d']`
     * @return array<string, mixed>
     */
    public function forPerson(int $tenant, array $cleanPayload, array $subject): array
    {
        $asOf = LeaveCycle::check((string) ($subject['as_of'] ?? ''));
        $fy = LeaveCycle::startMonthOf($cleanPayload);
        $year = LeaveCycle::bounds($fy, $asOf);

        $typicalJoin = $year['start'];
        $userId = (int) ($subject['user_id'] ?? 0);
        $person = null;
        $join = $typicalJoin;
        $joinKnown = false;
        $leave = [];

        if ($userId > 0) {
            $row = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', $userId)->first(['id', 'first_name', 'last_name', 'joined_date']);
            if ($row === null) {
                throw PolicyException::notFound('That person was not found.');
            }
            $joined = self::realDate($row->joined_date ?? null);
            $person = [
                'id' => (int) $row->id,
                'name' => trim(((string) ($row->first_name ?? '')) . ' ' . ((string) ($row->last_name ?? ''))),
                'joined' => $joined,
            ];
            if ($joined !== null) {
                $join = $joined;
                $joinKnown = true;
            }
            $leave = $this->leaveOf($tenant, $userId, $join);
        }

        $rulesByType = [];
        foreach ((array) ($cleanPayload['leave_types'] ?? []) as $id => $rules) {
            if (is_array($rules)) {
                $rulesByType[(int) $id] = $rules;
            }
        }
        ksort($rulesByType);
        $names = $rulesByType === [] ? [] : DB::table('hrms_leave_types')->where('sub_institute_id', $tenant)->whereIn('id', array_keys($rulesByType))->pluck('leave_type', 'id')->all();

        $types = [];
        foreach ($rulesByType as $id => $rules) {
            $policy = AccrualPolicy::fromRules($rules);
            // A typical person has already served the months this type makes a joiner wait; a real person joined when they joined.
            $typeJoin = $joinKnown ? $join : LeaveCycle::addMonths($join, -$policy->eligibilityAfterMonths);
            $types[] = $this->forType($id, (string) ($names[$id] ?? ('Leave type ' . $id)), $policy, $typeJoin, $leave[$id] ?? [], $asOf, $fy, $year);
        }

        return [
            'as_of' => $asOf,
            'leave_year' => $year,
            'person' => $person,
            'typical' => $userId <= 0,
            'leave_types' => $types,
        ];
    }

    /**
     * @param  list<array{date: string, hundredths: int}>  $usage
     * @param  array{start: string, end: string}  $year
     * @return array<string, mixed>
     */
    private function forType(int $id, string $name, AccrualPolicy $policy, string $join, array $usage, string $asOf, int $fy, array $year): array
    {
        $now = LeaveAccrual::compute($policy, $join, null, $usage, $asOf, $fy);

        // The month-end balances; the last one is the last day of the leave year, which is also where the year-end rule shows.
        $series = [];
        $atYearEnd = $now;
        for ($i = 0; $i < 12; $i++) {
            $monthStart = LeaveCycle::addMonths($year['start'], $i);
            $atYearEnd = LeaveAccrual::compute($policy, $join, null, $usage, LeaveCycle::endOfMonth($monthStart), $fy);
            $series[] = ['month' => substr($monthStart, 0, 7), 'balance' => self::days($atYearEnd['balance'])];
        }
        // $atYearEnd is now the engine's answer at the close of the last day of the leave year.

        $expireDays = 0;
        foreach ($atYearEnd['expire_events'] as $event) {
            if ($event['reason'] === 'cycle_end' && $event['date'] === $year['end']) {
                $expireDays += $event['hundredths'];
            }
        }

        return [
            'id' => $id,
            'name' => $name,
            'entitlement_to_date' => self::days($now['entitlement_to_date']),
            'used' => self::days($now['used']),
            'balance' => self::days($now['balance']),
            'next_grant' => $this->nextGrant($policy, $join, $usage, $asOf, $fy, $year, $atYearEnd),
            'year_end' => ['carry_days' => self::days($atYearEnd['balance']), 'expire_days' => self::days($expireDays)],
            'series' => $series,
        ];
    }

    /**
     * The first grant after `$asOf`: in the rest of this leave year, else in the next one. Null when none arrives (no days, an exhausted ceiling, or an eligibility period that has not ended).
     *
     * @param  list<array{date: string, hundredths: int}>  $usage
     * @param  array{start: string, end: string}  $year
     * @param  array<string, mixed>  $atYearEnd  the engine's answer at the last day of this leave year
     * @return array{date: string, days: float}|null
     */
    private function nextGrant(AccrualPolicy $policy, string $join, array $usage, string $asOf, int $fy, array $year, array $atYearEnd): ?array
    {
        foreach ($atYearEnd['grant_events'] as $event) {
            if ($event['date'] > $asOf) {
                return ['date' => $event['date'], 'days' => self::days($event['hundredths'])];
            }
        }
        $next = LeaveAccrual::compute($policy, $join, null, $usage, LeaveCycle::bounds($fy, LeaveCycle::addDays($year['end'], 1))['end'], $fy);
        foreach ($next['grant_events'] as $event) {
            if ($event['date'] > $asOf) {
                return ['date' => $event['date'], 'days' => self::days($event['hundredths'])];
            }
        }

        return null;
    }

    /**
     * The person's approved and pending leave, as usage per leave type id (one entry per request, dated its first day).
     *
     * @return array<int, list<array{date: string, hundredths: int}>>
     */
    private function leaveOf(int $tenant, int $userId, string $join): array
    {
        $rows = DB::table('hrms_emp_leaves')
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['approved', 'pending'])
            ->orderBy('from_date')
            ->orderBy('id')
            ->get(['leave_type_id', 'from_date', 'to_date', 'chargeable_days']);

        $out = [];
        foreach ($rows as $row) {
            $from = self::realDate($row->from_date ?? null);
            if ($from === null) {
                continue;
            }
            if ($row->chargeable_days !== null && $row->chargeable_days !== '') {
                $days = (float) $row->chargeable_days;
            } else {
                $to = self::realDate($row->to_date ?? null);
                $days = $to !== null && $to >= $from ? (float) (LeaveCycle::daysBetween($from, $to) + 1) : 0.0;
            }
            $hundredths = (int) round($days * 100);
            if ($hundredths <= 0) {
                continue;
            }
            $out[(int) $row->leave_type_id][] = ['date' => max($from, $join), 'hundredths' => $hundredths];
        }

        return $out;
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
