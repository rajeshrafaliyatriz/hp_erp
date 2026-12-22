<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveCycle;
use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveEngineWiring;
use App\Services\Leave\Policy\LeavePreview;
use App\Services\Leave\Policy\LeaveRules;
use Illuminate\Support\Facades\DB;

/**
 * HRMS > Leave policy: how many days of each leave type people get, when they arrive, what happens to the ones not used, what happens when they run out, and the rules of an application.
 *
 * ONE policy document per scope (the whole organisation, a department, an employee category, or one person), holding the rules of every leave type of the organisation. The rules a type
 * can have are listed once, in `settings()`, each with the code that reads it: the accrual function, the application rules, the cycle. Until those classes exist the area is invisible
 * (`Area::missingReaders`).
 *
 * Amounts are DAYS in the document (21, 2.5), at most two decimals; the engine turns them into exact hundredths. The leave year (`cycle_start_month`) is the organisation's financial year
 * and is a property of the whole document, not of a leave type.
 *
 * The meanings of the awkward cases (joiners, carry-over, debt, eligibility, exits) are fixed in `docs/platform-services/master-setup/_evidence/oracle/README.md` (A1-A11) and proven
 * against an independent Python calculator.
 */
final class LeavePolicyArea extends Area
{
    public const KEY = 'leave.policy';

    public const ARRIVES = ['yearly', 'monthly'];

    public const JOINER = ['none', 'by_month', 'by_day'];

    public const UNUSED = ['expire', 'carry_cap', 'keep_adding'];

    public const RUNS_OUT = ['block', 'unpaid_extra', 'allow_negative'];

    /** The order a leave type's rules are stored in (stable JSON, readable history). */
    private const RULE_KEYS = [
        'paid', 'arrives', 'amount', 'joiner_proration', 'eligibility_after_months', 'unused', 'carry_cap', 'max_balance', 'carry_expiry_months',
        'runs_out', 'negative_limit', 'min_days', 'max_days', 'notice_days', 'half_day', 'backdate_days',
    ];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'hrms';
    }

    public function title(): string
    {
        return 'Leave policy';
    }

    public function purpose(): string
    {
        return 'How many leave days people get, when they arrive, what happens to unused days, and the rules for applying.';
    }

    public function scopes(): array
    {
        return [Scope::ORGANISATION, Scope::DEPARTMENT, Scope::CATEGORY, Scope::EMPLOYEE];
    }

    /**
     * `LeaveEngineSwitch` is made only when the engine is wired into the real apply / approve / balance code. Until then this area is invisible: a screen that saves a policy nothing obeys
     * is exactly the "stored and never read" failure Master Setup exists to end.
     */
    public function requiredClasses(): array
    {
        // `LeaveEngineWiring` is made LAST, by the track that patches the real apply / approve / balance code, and a test proves each file it lists consults the switch.
        return [LeavePreview::class, LeaveEngineSwitch::class, LeaveEngineWiring::class];
    }

    public function liveState(int $tenant, string $today): ?array
    {
        return LeaveEngineSwitch::state($tenant, $today);
    }

    public function turnOnPreview(int $tenant, string $today): ?array
    {
        return LeaveEngineSwitch::previewTurnOn($tenant, $today);
    }

    public function turnOn(int $tenant, string $from, int $actorId, string $today, array $options = []): void
    {
        LeaveEngineSwitch::turnOn($tenant, $from, $actorId, $today, $options);
    }

    public function turnOff(int $tenant, string $from, int $actorId, string $today): void
    {
        LeaveEngineSwitch::turnOff($tenant, $from, $actorId, $today);
    }

    public function settings(): array
    {
        $accrue = LeaveAccrual::class . '::compute';
        $rules = LeaveRules::class . '::checkApplication';
        $split = LeaveRules::class . '::splitForRequest';
        $cash = LeaveEncashment::class . '::check';

        return array_merge([
            new SettingDef('cycle_start_month', 'Leave year starts in', 'month', [LeaveCycle::class . '::bounds'], null, 1, 12, 4),
            new SettingDef('paid', 'This leave is paid', 'flag', [$split], null, null, null, true),
            new SettingDef('arrives', 'Days arrive', 'choice', [$accrue], null, null, null, 'yearly', [
                ['value' => 'yearly', 'label' => 'Once a year'], ['value' => 'monthly', 'label' => 'Every month'],
            ]),
            new SettingDef('amount', 'Days each time', 'number', [$accrue], 'days', 0, 366, 21),
            new SettingDef('joiner_proration', 'People who join part-way', 'choice', [$accrue], null, null, null, 'none', [
                ['value' => 'none', 'label' => 'Full amount'], ['value' => 'by_month', 'label' => 'A share for the months left'], ['value' => 'by_day', 'label' => 'A share for the days left'],
            ]),
            new SettingDef('eligibility_after_months', 'Starts after', 'whole', [$accrue], 'months of service', 0, 60, 0),
            new SettingDef('unused', 'Unused days', 'choice', [$accrue], null, null, null, 'expire', [
                ['value' => 'expire', 'label' => 'Expire'], ['value' => 'carry_cap', 'label' => 'Carry over up to'], ['value' => 'keep_adding', 'label' => 'Keep adding up, to a maximum of'],
            ]),
            new SettingDef('carry_cap', 'Carry over up to', 'number', [$accrue], 'days', 0, 366, 0),
            new SettingDef('max_balance', 'Balance never above', 'number', [$accrue], 'days', 0, 1000, null),
            new SettingDef('carry_expiry_months', 'Carried days expire after', 'whole', [$accrue], 'months', 1, 12, null),
            new SettingDef('runs_out', 'When the days run out', 'choice', [$split], null, null, null, 'block', [
                ['value' => 'block', 'label' => 'Do not allow'], ['value' => 'unpaid_extra', 'label' => 'Extra days are unpaid'], ['value' => 'allow_negative', 'label' => 'Allow below zero'],
            ]),
            new SettingDef('negative_limit', 'May go below zero by', 'number', [$split], 'days', 0, 366, 0),
            new SettingDef('min_days', 'Shortest application', 'number', [$rules], 'days', 0.5, 366, null),
            new SettingDef('max_days', 'Longest application', 'number', [$rules], 'days', 0.5, 366, null),
            new SettingDef('notice_days', 'Apply at least', 'whole', [$rules], 'days ahead', 0, 365, 0),
            new SettingDef('half_day', 'Half days allowed', 'flag', [$rules], null, null, null, true),
            new SettingDef('backdate_days', 'May be applied after the leave, up to', 'whole', [$rules], 'days', 0, 365, 0),
        ], LeaveEncashment::wired() ? [
            new SettingDef('encash', 'Days can be cashed in', 'flag', [$cash], null, null, null, false),
            new SettingDef('encash_keep_days', 'Days a person must keep', 'number', [$cash], 'days', 0, 366, 0),
            new SettingDef('encash_max_days', 'Most days to cash in at a time', 'number', [$cash], 'days', 0.5, 366, null),
        ] : []);
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['cycle_start_month', 'leave_types']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the leave policy.';
        }

        $month = self::whole($payload['cycle_start_month'] ?? null, 1, 12);
        if ($month === null) {
            $errors['cycle_start_month'] = 'Choose the month the leave year starts in.';
        }

        $types = $payload['leave_types'] ?? null;
        $clean = [];
        if (! is_array($types) || $types === []) {
            $errors['leave_types'] = 'Choose at least one leave type.';
        } else {
            $known = $this->leaveTypes($tenant);
            ksort($types, SORT_NUMERIC);
            foreach ($types as $id => $rules) {
                $id = (string) $id;
                if (! ctype_digit($id) || ! isset($known[(int) $id])) {
                    $errors['leave_types.' . $id] = 'This leave type does not exist in your organisation.';
                    continue;
                }
                if (! is_array($rules)) {
                    $errors['leave_types.' . $id] = 'The rules of this leave type are missing.';
                    continue;
                }
                $result = $this->normaliseRules($rules, 'leave_types.' . $id . '.');
                if ($result['errors'] !== []) {
                    $errors = array_merge($errors, $result['errors']);
                    continue;
                }
                $clean[(string) (int) $id] = $result['rules'];
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['cycle_start_month' => $month, 'leave_types' => $clean];
    }

    /**
     * The rules of ONE leave type, cleaned. The cross-field rules are the ones the reference calculator fixed (oracle A6, A11): a monthly grant has no "share for the months left";
     * a policy that keeps adding up must say where it stops; a carry-over must say how much; "below zero" must say how far; an unpaid leave type has no balance to run out of.
     *
     * @param  array<string, mixed>  $in
     * @return array{rules: array<string, mixed>, errors: array<string, string>}
     */
    public function normaliseRules(array $in, string $prefix = ''): array
    {
        $e = [];
        $at = static fn (string $key): string => $prefix . $key;

        foreach (array_diff(array_keys($in), LeaveEncashment::wired() ? array_merge(self::RULE_KEYS, LeaveEncashment::KEYS) : self::RULE_KEYS) as $extra) {
            $e[$at((string) $extra)] = 'This is not a setting of a leave type.';
        }

        $paid = self::flag($in['paid'] ?? true);
        $arrives = self::choice($in['arrives'] ?? null, self::ARRIVES);
        if ($arrives === null) {
            $e[$at('arrives')] = 'Choose whether the days arrive once a year or every month.';
        }

        $amount = self::days($in['amount'] ?? null, $paid ? 0.01 : 0.0, $arrives === 'monthly' ? 31.0 : 366.0);
        if ($amount === null) {
            $e[$at('amount')] = $paid ? 'Enter how many days arrive each time (at least 0.01).' : 'Enter a number of days, or 0 if no days are given.';
        }

        $joiner = self::choice($in['joiner_proration'] ?? 'none', self::JOINER);
        if ($joiner === null) {
            $e[$at('joiner_proration')] = 'Choose how people who join part-way are treated.';
        } elseif ($joiner === 'by_month' && $arrives === 'monthly') {
            $e[$at('joiner_proration')] = 'A monthly grant has no "months left". Choose full amount, or a share for the days left.';
        }

        $eligible = self::whole($in['eligibility_after_months'] ?? 0, 0, 60);
        if ($eligible === null) {
            $e[$at('eligibility_after_months')] = 'Enter 0 to 60 months.';
        }

        $unused = self::choice($in['unused'] ?? 'expire', self::UNUSED);
        if ($unused === null) {
            $e[$at('unused')] = 'Choose what happens to unused days.';
        }

        $carryCap = self::days($in['carry_cap'] ?? 0, 0.0, 366.0);
        $maxBalance = ($in['max_balance'] ?? null) === null || ($in['max_balance'] ?? '') === '' ? null : self::days($in['max_balance'], 0.01, 1000.0);
        $expiry = ($in['carry_expiry_months'] ?? null) === null || ($in['carry_expiry_months'] ?? '') === '' ? null : self::whole($in['carry_expiry_months'], 1, 12);

        if ($unused === 'carry_cap') {
            if ($carryCap === null || $carryCap <= 0) {
                $e[$at('carry_cap')] = 'Enter how many days may carry over, or choose "Expire".';
            }
        } else {
            $carryCap = 0.0;
            if ($expiry !== null && $unused !== null) {
                $expiry = null;   // "carried days expire" only means something when days are carried
            }
        }
        if ($unused === 'keep_adding' && ($maxBalance === null || $maxBalance <= 0)) {
            $e[$at('max_balance')] = 'Enter the most a balance may reach.';
        }
        if (($in['max_balance'] ?? null) !== null && ($in['max_balance'] ?? '') !== '' && $maxBalance === null) {
            $e[$at('max_balance')] = 'Enter a number of days between 0.01 and 1000.';
        }
        if (($in['carry_expiry_months'] ?? null) !== null && ($in['carry_expiry_months'] ?? '') !== '' && $expiry === null && $unused === 'carry_cap') {
            $e[$at('carry_expiry_months')] = 'Enter 1 to 12 months.';
        }

        $runsOut = self::choice($in['runs_out'] ?? 'block', self::RUNS_OUT);
        $negative = self::days($in['negative_limit'] ?? 0, 0.0, 366.0);
        if ($runsOut === null) {
            $e[$at('runs_out')] = 'Choose what happens when the days run out.';
        }
        if (! $paid) {
            $runsOut = 'unpaid_extra';   // an unpaid leave type has no balance to run out of: every day is unpaid
            $negative = 0.0;
        } elseif ($runsOut === 'allow_negative') {
            if ($negative === null || $negative <= 0) {
                $e[$at('negative_limit')] = 'Enter how far below zero the balance may go.';
            }
        } else {
            $negative = 0.0;
        }

        $min = ($in['min_days'] ?? null) === null || ($in['min_days'] ?? '') === '' ? null : self::days($in['min_days'], 0.5, 366.0);
        $max = ($in['max_days'] ?? null) === null || ($in['max_days'] ?? '') === '' ? null : self::days($in['max_days'], 0.5, 366.0);
        if (($in['min_days'] ?? null) !== null && ($in['min_days'] ?? '') !== '' && $min === null) {
            $e[$at('min_days')] = 'Enter at least half a day.';
        }
        if (($in['max_days'] ?? null) !== null && ($in['max_days'] ?? '') !== '' && $max === null) {
            $e[$at('max_days')] = 'Enter at least half a day.';
        }
        if ($min !== null && $max !== null && $min > $max) {
            $e[$at('max_days')] = 'The longest application cannot be shorter than the shortest.';
        }

        $notice = self::whole($in['notice_days'] ?? 0, 0, 365);
        if ($notice === null) {
            $e[$at('notice_days')] = 'Enter 0 to 365 days.';
        }
        $backdate = self::whole($in['backdate_days'] ?? 0, 0, 365);
        if ($backdate === null) {
            $e[$at('backdate_days')] = 'Enter 0 to 365 days.';
        }

        // Cashing in days (only when everything behind it exists). An unpaid leave type has no days to cash in; the keep and the most mean nothing when it is off.
        $encash = LeaveEncashment::wired() && $paid && self::flag($in['encash'] ?? false);
        $keepDays = 0.0;
        $maxCash = null;
        if ($encash) {
            $keepDays = self::days($in['encash_keep_days'] ?? 0, 0.0, 366.0);
            if ($keepDays === null) {
                $e[$at('encash_keep_days')] = 'Enter how many days a person must keep, from 0 to 366.';
            }
            if (($in['encash_max_days'] ?? null) !== null && ($in['encash_max_days'] ?? '') !== '') {
                $maxCash = self::days($in['encash_max_days'], 0.5, 366.0);
                if ($maxCash === null) {
                    $e[$at('encash_max_days')] = 'Enter at least half a day, or leave it empty for no limit.';
                }
            }
        }

        if ($e !== []) {
            return ['rules' => [], 'errors' => $e];
        }

        $encashRules = $encash ? ['encash' => true, 'encash_keep_days' => $keepDays, 'encash_max_days' => $maxCash] : [];

        return ['rules' => [
            'paid' => $paid,
            'arrives' => $arrives,
            'amount' => $amount,
            'joiner_proration' => $joiner,
            'eligibility_after_months' => $eligible,
            'unused' => $unused,
            'carry_cap' => $carryCap,
            'max_balance' => $maxBalance,
            'carry_expiry_months' => $expiry,
            'runs_out' => $runsOut,
            'negative_limit' => $negative,
            'min_days' => $min,
            'max_days' => $max,
            'notice_days' => $notice,
            'half_day' => self::flag($in['half_day'] ?? true),
            'backdate_days' => $backdate,
        ] + $encashRules, 'errors' => []];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $names = $this->leaveTypes($tenant);
        $month = (int) ($payload['cycle_start_month'] ?? 4);
        $out = [];
        foreach ((array) ($payload['leave_types'] ?? []) as $id => $rules) {
            $parts = self::parts((array) $rules, $month);
            $out[] = [
                'key' => (string) $id,
                'label' => $names[(int) $id] ?? ('Leave type ' . $id),
                'sentence' => implode(' ', $parts),
                'short' => implode(' ', array_slice($parts, 0, 2)),
            ];
        }

        return $out;
    }

    /**
     * The rules of one leave type as short sentences, in the order a person thinks about them. The ONE grammar every screen reuses (list row, preview, save bar, history).
     *
     * @param  array<string, mixed>  $r  clean rules
     * @return list<string>
     */
    public static function parts(array $r, int $startMonth): array
    {
        $month = date('F', mktime(0, 0, 0, max(1, min(12, $startMonth)), 1, 2001));
        $amount = self::say((float) ($r['amount'] ?? 0));
        $monthly = ($r['arrives'] ?? 'yearly') === 'monthly';
        $paid = (bool) ($r['paid'] ?? true);
        $parts = [];

        if (! $paid) {
            $parts[] = (float) ($r['amount'] ?? 0) > 0
                ? ($monthly ? "$amount " . self::plural((float) $r['amount'], 'day') . ' on the 1st of each month, all unpaid.' : "$amount " . self::plural((float) $r['amount'], 'day') . " on 1 $month each year, all unpaid.")
                : 'Unpaid leave: every day taken is deducted from pay.';
        } else {
            $parts[] = $monthly ? "$amount " . self::plural((float) $r['amount'], 'day') . ' on the 1st of each month.' : "$amount " . self::plural((float) $r['amount'], 'day') . " on 1 $month each year.";
        }

        $joiner = $r['joiner_proration'] ?? 'none';
        if ($joiner === 'by_month') {
            $parts[] = 'Someone who joins part-way through the year gets a share for the months left.';
        } elseif ($joiner === 'by_day') {
            $parts[] = $monthly ? 'In the month someone joins they get a share for the days left.' : 'Someone who joins part-way through the year gets a share for the days left.';
        }

        $eligible = (int) ($r['eligibility_after_months'] ?? 0);
        if ($eligible > 0) {
            $parts[] = "Starts after $eligible " . self::plural($eligible, 'month') . ' of service.';
        }

        if ($paid || (float) ($r['amount'] ?? 0) > 0) {
            $unused = $r['unused'] ?? 'expire';
            if ($unused === 'carry_cap') {
                $expiry = $r['carry_expiry_months'] ?? null;
                $parts[] = 'Up to ' . self::say((float) $r['carry_cap']) . ' unused ' . self::plural((float) $r['carry_cap'], 'day') . ' carry over' . ($expiry ? " and expire after $expiry " . self::plural((int) $expiry, 'month') : '') . '.';
            } elseif ($unused === 'keep_adding') {
                $parts[] = 'Unused days keep adding up, to a maximum of ' . self::say((float) ($r['max_balance'] ?? 0)) . '.';
            } else {
                $parts[] = 'Unused days expire at the end of the year.';
            }
            if (($r['max_balance'] ?? null) !== null && $unused !== 'keep_adding') {
                $parts[] = 'The balance never goes above ' . self::say((float) $r['max_balance']) . '.';
            }

            $runsOut = $r['runs_out'] ?? 'block';
            if ($paid) {
                $parts[] = match ($runsOut) {
                    'unpaid_extra' => 'Days beyond the balance are unpaid.',
                    'allow_negative' => 'The balance may go down to -' . self::say((float) ($r['negative_limit'] ?? 0)) . ' days.',
                    default => 'When the days run out, leave cannot be applied for.',
                };
            }
        }

        $rules = [];
        $min = $r['min_days'] ?? null;
        $max = $r['max_days'] ?? null;
        if ($min !== null && $max !== null) {
            $rules[] = 'each application between ' . self::say((float) $min) . ' and ' . self::say((float) $max) . ' days';
        } elseif ($min !== null) {
            $rules[] = 'each application at least ' . self::say((float) $min) . ' ' . self::plural((float) $min, 'day');
        } elseif ($max !== null) {
            $rules[] = 'each application at most ' . self::say((float) $max) . ' ' . self::plural((float) $max, 'day');
        }
        if ((int) ($r['notice_days'] ?? 0) > 0) {
            $rules[] = 'apply at least ' . (int) $r['notice_days'] . ' ' . self::plural((int) $r['notice_days'], 'day') . ' ahead';
        }
        if (! ($r['half_day'] ?? true)) {
            $rules[] = 'no half days';
        }
        $back = (int) ($r['backdate_days'] ?? 0);
        $rules[] = $back > 0 ? "may be applied for up to $back " . self::plural($back, 'day') . ' after the leave' : 'past dates cannot be applied for';
        $parts[] = ucfirst(implode('; ', $rules)) . '.';

        if (! empty($r['encash'])) {
            $keep = (float) ($r['encash_keep_days'] ?? 0);
            $most = $r['encash_max_days'] ?? null;
            $parts[] = 'Days can be cashed in'
                . ($keep > 0 ? ': keep at least ' . self::say($keep) . ' ' . self::plural($keep, 'day') : '')
                . ($most !== null ? ($keep > 0 ? ', ' : ': ') . 'at most ' . self::say((float) $most) . ' ' . self::plural((float) $most, 'day') . ' at a time' : '')
                . '.';
        }

        return $parts;
    }

    public function preview(int $tenant, array $payload, array $subject): array
    {
        return (new LeavePreview())->forPerson($tenant, $payload, $subject);
    }

    /** Two examples, in the order people think of leave: it arrives once a year, or every month. Examples to start from, not a rule. */
    public function presets(): array
    {
        return [
            ['key' => 'yearly', 'label' => 'Once a year', 'hint' => 'Example: 21 days on the first day of the leave year; up to 5 unused days carry over.', 'rules' => [
                'paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'joiner_proration' => 'by_month', 'unused' => 'carry_cap', 'carry_cap' => 5, 'runs_out' => 'unpaid_extra',
            ]],
            ['key' => 'monthly', 'label' => 'Every month', 'hint' => 'Example: 2 days on the 1st of every month; unused days keep adding up to 24.', 'rules' => [
                'paid' => true, 'arrives' => 'monthly', 'amount' => 2, 'joiner_proration' => 'by_day', 'unused' => 'keep_adding', 'max_balance' => 24, 'runs_out' => 'block',
            ]],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function pickers(int $tenant): array
    {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = ['value' => $m, 'label' => date('F', mktime(0, 0, 0, $m, 1, 2001))];
        }

        $departments = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->orderBy('department')->get(['id', 'department'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'name' => (string) $d->department])->all();

        $categoryField = (new DbSubjectFacts())->categoryFieldId($tenant);
        $categories = [];
        if ($categoryField !== null) {
            $categories = DB::table('tblfields_data')->where('field_id', $categoryField)->orderBy('id')->get(['display_value', 'display_text'])
                ->map(fn ($o) => ['value' => (string) $o->display_value, 'label' => (string) $o->display_text])->all();
        }

        return [
            'months' => $months,
            'leave_types' => array_map(fn ($id, $name) => ['id' => (int) $id, 'name' => $name], array_keys($this->leaveTypes($tenant)), array_values($this->leaveTypes($tenant))),
            'departments' => $departments,
            'categories' => $categories,
            'category_field' => $categoryField !== null,
        ];
    }

    /** @return array<int, string> id => name of the organisation's active leave types */
    public function leaveTypes(int $tenant): array
    {
        return DB::table('hrms_leave_types')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', 1)->orderBy('sort_order')->orderBy('id')
            ->pluck('leave_type', 'id')->map(fn ($n) => (string) $n)->all();
    }

    // ── small, strict parsers (a value that is not clearly right is refused, never guessed) ───────────────────────────────────────

    private static function whole(mixed $v, int $min, int $max): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= $min && $n <= $max ? $n : null;
    }

    /** Days with at most two decimals, inside the bounds, or null. */
    private static function days(mixed $v, float $min, float $max): ?float
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || ! is_finite((float) $v)) {
            return null;
        }
        $n = round((float) $v, 2);
        if (abs($n - (float) $v) > 1e-9 || $n < $min || $n > $max) {
            return null;
        }

        return $n;
    }

    /** @param list<string> $allowed */
    private static function choice(mixed $v, array $allowed): ?string
    {
        return is_string($v) && in_array($v, $allowed, true) ? $v : null;
    }

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }

    private static function say(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    private static function plural(int|float $n, string $word): string
    {
        return abs((float) $n - 1.0) < 1e-9 ? $word : $word . 's';
    }
}
