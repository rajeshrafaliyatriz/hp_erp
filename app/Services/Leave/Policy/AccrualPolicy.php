<?php

namespace App\Services\Leave\Policy;

use InvalidArgumentException;

/**
 * The rules of ONE leave type as the accrual function reads them, in exact whole numbers: every amount is in HUNDREDTHS of a day (21 days = 2100). No floating point ever enters the
 * arithmetic, so two computers, two PHP versions or two screens cannot disagree by a rounding crumb.
 *
 * Two doors in: `fromRules` (a cleaned `LeavePolicyArea` rules array, amounts in days) and `fromOracle` (the policy object of the reference calculator's test cases, amounts already in
 * hundredths). The constructor refuses a combination the written specification does not define, exactly as the reference calculator does, so a bad policy fails loudly here instead of
 * producing a number.
 */
final readonly class AccrualPolicy
{
    public const ARRIVES = ['yearly', 'monthly'];

    public const JOINER = ['none', 'by_month', 'by_day'];

    public const UNUSED = ['expire', 'carry_cap', 'keep_adding'];

    public const RUNS_OUT = ['block', 'unpaid_extra', 'allow_negative'];

    /**
     * @param  string  $arrives  yearly | monthly
     * @param  int  $amountHundredths  days that arrive each time
     * @param  string  $joinerProration  none | by_month (yearly only) | by_day
     * @param  string  $unused  expire | carry_cap | keep_adding (what happens to the days left at the end of the leave year)
     * @param  int  $carryCapHundredths  the most that carries over when `$unused` is carry_cap
     * @param  int|null  $maxBalanceHundredths  the balance never goes above this after a grant (null = no ceiling)
     * @param  int|null  $carryExpiryMonths  carried-in days expire at the end of this many months (1..12, counting the month the year starts in as the first); null = they do not
     * @param  string  $runsOut  block | unpaid_extra | allow_negative
     * @param  int  $negativeLimitHundredths  how far below zero the balance may go when `$runsOut` is allow_negative
     * @param  int  $eligibilityAfterMonths  whole months of service before grants start (a skipped grant is never back-filled)
     * @param  bool  $paid  false = every day taken is unpaid
     */
    public function __construct(
        public string $arrives,
        public int $amountHundredths,
        public string $joinerProration,
        public string $unused,
        public int $carryCapHundredths,
        public ?int $maxBalanceHundredths,
        public ?int $carryExpiryMonths,
        public string $runsOut,
        public int $negativeLimitHundredths,
        public int $eligibilityAfterMonths,
        public bool $paid,
    ) {
        if (! in_array($arrives, self::ARRIVES, true)) {
            throw new InvalidArgumentException('arrives must be yearly or monthly.');
        }
        if ($amountHundredths < 0) {
            throw new InvalidArgumentException('The amount cannot be negative.');
        }
        if (! in_array($joinerProration, self::JOINER, true)) {
            throw new InvalidArgumentException('joiner_proration must be none, by_month or by_day.');
        }
        if ($arrives === 'monthly' && $joinerProration === 'by_month') {
            throw new InvalidArgumentException('A share for the months left is defined for yearly grants only.');
        }
        if (! in_array($unused, self::UNUSED, true)) {
            throw new InvalidArgumentException('unused must be expire, carry_cap or keep_adding.');
        }
        if ($unused === 'carry_cap' && $carryCapHundredths < 0) {
            throw new InvalidArgumentException('The carry-over cap cannot be negative.');
        }
        if ($maxBalanceHundredths !== null && $maxBalanceHundredths < 0) {
            throw new InvalidArgumentException('The balance ceiling cannot be negative.');
        }
        if ($carryExpiryMonths !== null && ($carryExpiryMonths < 1 || $carryExpiryMonths > 12)) {
            throw new InvalidArgumentException('Carried days can expire after 1 to 12 months.');
        }
        if (! in_array($runsOut, self::RUNS_OUT, true)) {
            throw new InvalidArgumentException('runs_out must be block, unpaid_extra or allow_negative.');
        }
        if ($negativeLimitHundredths < 0) {
            throw new InvalidArgumentException('The negative limit cannot be negative.');
        }
        if ($eligibilityAfterMonths < 0) {
            throw new InvalidArgumentException('The months of service before grants start cannot be negative.');
        }
    }

    /**
     * From the cleaned rules of one leave type (`LeavePolicyArea::normaliseRules()['rules']`): amounts are DAYS with at most two decimals and become exact hundredths.
     *
     * @param  array<string, mixed>  $cleanRules
     */
    public static function fromRules(array $cleanRules): self
    {
        $hundredths = static fn (mixed $days): int => (int) round(((float) $days) * 100);
        $optional = static fn (mixed $days): ?int => $days === null || $days === '' ? null : $hundredths($days);
        $months = $cleanRules['carry_expiry_months'] ?? null;

        return new self(
            arrives: (string) ($cleanRules['arrives'] ?? ''),
            amountHundredths: $hundredths($cleanRules['amount'] ?? 0),
            joinerProration: (string) ($cleanRules['joiner_proration'] ?? 'none'),
            unused: (string) ($cleanRules['unused'] ?? 'expire'),
            carryCapHundredths: $hundredths($cleanRules['carry_cap'] ?? 0),
            maxBalanceHundredths: $optional($cleanRules['max_balance'] ?? null),
            carryExpiryMonths: $months === null || $months === '' ? null : (int) $months,
            runsOut: (string) ($cleanRules['runs_out'] ?? 'block'),
            negativeLimitHundredths: $hundredths($cleanRules['negative_limit'] ?? 0),
            eligibilityAfterMonths: (int) ($cleanRules['eligibility_after_months'] ?? 0),
            paid: (bool) ($cleanRules['paid'] ?? true),
        );
    }

    /**
     * From the `policy` object of a reference-calculator case (`ms_oracle_cases.json`): amounts are already hundredths; extra keys (`yearly_grant_on`, `monthly_grant_on`) are ignored
     * because the only grant dates defined are the cycle start and the 1st of the month.
     *
     * @param  array<string, mixed>  $policy
     */
    public static function fromOracle(array $policy): self
    {
        $maxBalance = $policy['max_balance_hundredths'] ?? null;
        $expiry = $policy['carry_expiry_months'] ?? null;

        return new self(
            arrives: (string) ($policy['arrives'] ?? ''),
            amountHundredths: (int) ($policy['amount_hundredths'] ?? 0),
            joinerProration: (string) ($policy['joiner_proration'] ?? 'none'),
            unused: (string) ($policy['unused'] ?? ''),
            carryCapHundredths: (int) ($policy['carry_cap_hundredths'] ?? 0),
            maxBalanceHundredths: $maxBalance === null ? null : (int) $maxBalance,
            carryExpiryMonths: $expiry === null ? null : (int) $expiry,
            runsOut: (string) ($policy['runs_out'] ?? ''),
            negativeLimitHundredths: (int) ($policy['negative_limit_hundredths'] ?? 0),
            eligibilityAfterMonths: (int) ($policy['eligibility_after_months'] ?? 0),
            paid: (bool) ($policy['paid'] ?? true),
        );
    }
}
