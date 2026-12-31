<?php

namespace App\Support\Agents;

/** Expense claims and advances, as the Expense screens of the ERP show them. Read only. */
final class ExpenseTools extends Module
{
    public const KEY = 'expenses';

    public const TITLE = 'Expenses';

    public const ABOUT = 'Expense claims and advances: what was claimed, waiting for approval, approved but not yet paid and paid, by employee or month.';

    public const LIKE = 'has my travel money come';

    public const RECORDS = 'expense claims or advances';

    public const GLOSSARY = ', kharch = expense, peshgi = advance';

    protected const ASIDE = 'come|came|credited|received|money|travel(?:l?ing)?|allowance';

    public const WORDS = 'travel(?:l?ing)? (?:money|allowance)|expenses?(?![a-z])|claims?(?![a-z])|reimburs\w*|advances?(?![a-z])|kharch\w*|ખર્ચ[\p{L}\p{M}]*|પેશગી|ક્લેમ|એડવાન્સ';

    public const LABELS = ['expense_list' => 'Expense claims', 'advance_list' => 'Advances'];

    public const PAGES = [
        '/module/hrit-solutions/expense-management/expense-approvals' => 'Expense Approvals', '/module/hrit-solutions/expense-management/expense-dashboard' => 'Expense Dashboard',
        '/module/hrit-solutions/expense-management/unpaid-expense-claims' => 'Unpaid Expense Claims', '/module/hrit-solutions/expense-management/advance-summary' => 'Advance Summary',
    ];

    protected const ASKS = [
        'advance_list' => 'advances?|peshgi|પેશગી|એડવાન્સ',
        'expense_list' => 'travel(?:l?ing)? (?:money|allowance)|expenses?|claims?|reimburs\w*|kharch\w*|ખર્ચ|ક્લેમ',
    ];

    // "unpaid" and "not paid" are read before "paid"
    protected const STATES = [
        'approved' => 'approved(?: but| and| pan)? (?:is |are )?(?:still )?(?:unpaid|not (?:yet )?paid)|unpaid|not (?:yet )?paid|to be paid|payment (?:pending|baki)|approved|manjur(?: thay\w*)?|મંજૂર|મંજુર',
        'submitted' => 'pending|waiting(?: for approval)?|submitted|to (?:be )?approved?|not (?:yet )?approved|baki|બાકી',
        'paid' => 'paid|chukv\w*|ચૂકવ\p{L}*\p{M}*',
        'rejected' => 'rejected|namanjur\w*|નામંજૂર',
        'draft' => 'draft',
    ];

    private const SHOWN = ['draft' => 'Draft', 'requested' => 'Waiting for approval', 'submitted' => 'Waiting for approval', 'approved' => 'Approved, not paid', 'paid' => 'Paid', 'claimed' => 'Settled', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];

    public static function definitions(): array
    {
        $filters = self::searchField() + ['status' => ['type' => 'string', 'enum' => ['submitted', 'approved', 'paid', 'rejected', 'draft']], 'group_by' => ['type' => 'string', 'enum' => ['employee', 'status', 'month']]] + self::periodFields();

        return [
            self::tool('expense_list', 'Expense claims of the user, of one employee or of everybody: amount, title, status.', $filters),
            self::tool('advance_list', 'Money advances of the user, of one employee or of everybody.', $filters),
        ];
    }

    public static function guidance(): array
    {
        return ['Claims, reimbursements or expenses: expense_list. Advances: advance_list.'];
    }

    public static function agents(Scope $scope): array
    {
        return [['name' => 'Expense Desk', 'role' => self::others($scope) ? 'Claims and advances' : 'Your claims', 'blurb' => 'Shows what was claimed, what waits for approval and what is still to be paid.',
            'can' => self::others($scope) ? ['Claims waiting for approval', 'Approved but not paid', 'Claims of one employee', 'Advances'] : ['Your claims and their status', 'Your advances'],
            'prompts' => self::others($scope) ? ['Pending expense claims', 'Which claims are approved but not paid?', 'Show my expense claims'] : ['Show my expense claims', 'Show my advances']]];
    }

    public static function chips(Scope $scope): array
    {
        return [['label' => 'My expenses', 'text' => 'Show my expense claims']];
    }

    protected function expenseList(array $args, string $question): array
    {
        return $this->money('expenses/claims', $args, $question, ['one' => 'claim', 'amount' => 'total_amount', 'no' => 'claim_no', 'what' => 'title', 'date' => 'submitted_at']);
    }

    protected function advanceList(array $args, string $question): array
    {
        if (($args['status'] ?? '') === 'submitted') {
            $args['status'] = 'requested'; // an advance that waits is "requested"
        }

        return $this->money('expenses/advances', $args, $question, ['one' => 'advance', 'amount' => 'advance_amount', 'no' => 'advance_no', 'what' => 'purpose', 'date' => 'requested_at']);
    }

    private function money(string $path, array $args, string $question, array $is): array
    {
        $others = self::others($this->scope);
        $person = isset($args['person']) ? $this->who($args, false) : null;
        if ($person && ! $this->isMe($person) && ! $others) {
            return $this->ownOnly();
        }
        $mine = $this->isMe($person) || ! $others;
        // the ERP's own screens: "my claims", or what comes to this login to decide
        [$status, $body] = $this->scope->get($path, ['scope' => $mine ? 'mine' : 'approvals']);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $cut = count($rows) >= 500;
        $all = $this->scope->is('admin', 'hr', 'executive', 'auditor');
        $labels = [$mine ? $this->t('your own', 'તમારા પોતાના') : ($person ? $person['name'] : ($all ? $this->t('everybody', 'બધા') : $this->t('sent to you', 'તમારી પાસે આવેલા')))];
        if ($person && ! $mine) {
            $rows = array_filter($rows, fn ($r) => (int) $r['employee_id'] === $person['id']);
        }
        if (isset($args['status'])) {
            $rows = array_filter($rows, fn ($r) => $r['status'] === $args['status']);
            $labels[] = self::SHOWN[$args['status']] ?? $args['status'];
        }
        $dated = fn ($r) => substr((string) ($r[$is['date']] ?: ($r['created_at'] ?? '')), 0, 10);
        [$from, $to, $label] = $this->period($args, '');
        if ($from || $to) {
            $rows = array_filter($rows, fn ($r) => $dated($r) !== '' && (! $from || $dated($r) >= $from) && (! $to || $dated($r) <= $to));
            $labels[] = $label;
        }
        $rows = array_values($rows);
        $n = count($rows);
        $one = $is['one'];
        $note = ($cut ? $this->t(' Only the latest 500 are read.', ' છેલ્લા 500 જ વંચાય છે.') : '') . ($mine && ! $others ? $this->onlyMine($question, ! $n) : '');
        if (! $n) {
            return $this->reply($labels, "No {$one} matches this.".$note, 'આવું કંઈ મળ્યું નથી.'.$note);
        }
        // money of different currencies is never added together
        $money = function (array $some) use ($is): string {
            $per = [];
            foreach ($some as $r) {
                $per[(string) ($r['currency'] ?? '')] = ($per[(string) ($r['currency'] ?? '')] ?? 0) + (float) $r[$is['amount']];
            }

            return implode(' + ', array_map(fn ($c, $v) => trim(($c === 'INR' ? '₹' : $c.' ').number_format($v, 2)), array_keys($per), $per));
        };
        $by = [];
        $key = match ($args['group_by'] ?? '') {
            'employee' => fn ($r) => (string) $r['employee_name'],
            'month' => fn ($r) => $dated($r) === '' ? 'No date' : date('Y-m', strtotime($dated($r))),
            default => fn ($r) => self::SHOWN[$r['status']] ?? ucfirst((string) $r['status']),
        };
        foreach ($rows as $r) {
            $by[$key($r)][] = $r;
        }
        ($args['group_by'] ?? '') === 'month' ? krsort($by) : uasort($by, fn ($a, $b) => count($b) <=> count($a));
        $title = ['employee' => 'employee', 'month' => 'month'][$args['group_by'] ?? ''] ?? 'status';
        $groups = array_map(fn ($name, $some) => ['name' => $title === 'month' && $name !== 'No date' ? date('F Y', strtotime($name.'-01')) : $name, 'n' => count($some), 'amount' => $money($some)], array_keys($by), $by);
        $columns = ['No.' => $is['no']] + ($mine || $person ? [] : ['Employee' => 'employee_name']) + [ucfirst($is['what']) => $is['what'], 'Amount' => fn ($r) => $money([$r]), 'Date' => fn ($r) => self::day($dated($r)), 'Status' => fn ($r) => self::SHOWN[$r['status']] ?? $r['status']];
        $total = $money($rows);

        return $this->reply($labels,
            '**'.self::many($n, $one).'**, '.$total.'.'.$note.$this->shown($n),
            "**{$n} {$one}**, {$total}.".$note.$this->shown($n), [
                count($groups) > 1 || isset($args['group_by']) ? self::table(ucfirst($one).'s by '.$title, [ucfirst($title) => 'name', ucfirst($one).'s' => 'n', 'Amount' => 'amount'], $groups) : null,
                self::table(ucfirst($one).'s', $columns, $rows)]);
    }
}
