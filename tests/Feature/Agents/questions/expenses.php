<?php

return ['as' => [6, 'administrator'], 'ask' => [
    ['Show my expense claims', 'expense_list'], ['my expenses', 'expense_list'], ['pending expense claims', 'expense_list', ['status' => 'submitted']], ['claims waiting for approval', 'expense_list', ['status' => 'submitted']],
    ['which claims are approved but not paid', 'expense_list', ['status' => 'approved']], ['unpaid expense claims', 'expense_list', ['status' => 'approved']], ['paid claims', 'expense_list', ['status' => 'paid']], ['rejected claims', 'expense_list', ['status' => 'rejected']],
    ['expense claims of this month', 'expense_list', ['period' => 'this_month']], ['employee wise expenses', 'expense_list', ['group_by' => 'employee']], ['month wise expense claims', 'expense_list', ['group_by' => 'month']], ['reimbursement list', 'expense_list'],
    ['mara kharch na claim batavo', 'expense_list'], ['baki expense claims', 'expense_list', ['status' => 'submitted']], ['ખર્ચ ના ક્લેમ બતાવો', 'expense_list'],
    ['show advances', 'advance_list'], ['my advances', 'advance_list'], ['pending advances', 'advance_list'], ['advances paid this year', 'advance_list', ['status' => 'paid']], ['મારા એડવાન્સ', 'advance_list'],
], 'model' => [
    ['has my travel money come', 'expense_list'], ['what is still to be reimbursed to people', 'expense_list'], ['how much did @name claim this year', 'expense_list'], ['money taken before the trip, who still has it', 'advance_list'],
]];
