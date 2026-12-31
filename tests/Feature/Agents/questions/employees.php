<?php

return ['as' => [7, 'administrator'], 'ask' => [
    ['How many employees are there, department wise?', 'employee_list', ['group_by' => 'department']], ['Department wise employee count', 'employee_list', ['group_by' => 'department']], ['ketla karmachari che', 'employee_list'], ['કેટલા કર્મચારી છે?', 'employee_list'], ['show all employees', 'employee_list'], ['badha employees ni yadi aapo', 'employee_list'],
    ['job role wise employees', 'employee_list', ['group_by' => 'designation']], ['role wise staff', 'employee_list', ['group_by' => 'role']], ['inactive employees', 'employee_list', ['status' => 'inactive']], ['Who joined this month?', 'employee_list', ['period' => 'this_month']], ['who joined in 2026', 'employee_list', ['from_date' => '2026-01-01', 'to_date' => '2026-12-31']], ['aa varshe kon joda ya', 'employee_list|employee_profile|(model)'],
    ['Show my profile', 'employee_profile', ['person' => '@me']], ['mari details batavo', 'employee_profile', ['person' => '@me']], ['show @name details', 'employee_profile', ['person' => '@name']], ['who is @name', 'employee_profile', ['person' => '@name']], ['mobile number of @name', 'employee_profile', ['person' => '@name']], ['@name no mobile number', 'employee_profile', ['person' => '@name']], ['@name ni mahiti aapo', 'employee_profile', ['person' => '@name']], ['@name', 'employee_profile', ['person' => '@name']],
    ['who is the manager of @name', 'employee_profile', ['person' => '@name']], ['who does @name report to', 'employee_profile', ['person' => '@name']], ['who reports to @name', 'employee_list'], ['my team', 'employee_list', ['team' => 1]], ['maro manager kon che', 'employee_profile', ['person' => '@me']],
    ['which department has the most employees', 'employee_list', ['group_by' => 'department']], ['did anyone join last month', 'employee_list', ['period' => 'last_month']],
    ['I need the list of all employees who joined this year', 'employee_list', ['period' => 'all_year', 'person' => null]], ['hu badha employee ni list jova mangu chhu', 'employee_list', ['person' => null]], ['accounts team ma kon che', 'employee_list', ['department' => 'Accounts & Finance', 'team' => null]], ['IT team ma kon kon che', 'employee_list', ['department' => 'IT & Computers']],
    ['HR department ma kon kon che', 'employee_list', ['role' => 'HR']], ['team ma kon che', 'employee_list', ['team' => 1]], ['mari birthday kyare che', 'employee_profile', ['person' => '@me']], ['whose birthday is this month', 'employee_list'],
    ['mari shift kai che', 'employee_profile', ['person' => '@me']], ['what is the shift of @name', 'employee_profile', ['person' => '@name']],
], 'model' => [
    ['which teachers are new here', 'employee_list'], ['who sits in the accounts section', 'employee_list'],
]];
