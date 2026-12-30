<?php
/*
 * The mutants for the first-workflow proof (helper H2, 30 Dec 2026): one deliberate breakage at a time of the code that makes the "development plan is overdue" workflow, and of the
 * command that switches it on. fw_mutant_bootstrap.php defines the broken copy IN MEMORY before Composer can load the real class, so no file of the shared tree is ever changed.
 *
 * Each mutant: id, family, label, file (relative to the repo), either from + to (the text must occur EXACTLY once) or apply (a function that returns the broken source), and the
 * tests that must go red. `filter` narrows the run to the tests that cannot reach a real connection (see the live-guard family). Returns the list.
 */

$cmd = 'app/Console/Commands/AutomationsSwitchOnTemplate.php';
$tpl = 'app/Domain/Automation/Service/Templates.php';
$prov = 'app/Domain/Automation/Registry/Providers/CompetencyProvider.php';
$cmdTest = 'tests/Feature/Automation/SwitchOnTemplateCommandTest.php';
$wfTest = 'tests/Feature/Automation/PlanOverdueWorkflowTest.php';

$list = [];
$add = function (string $id, string $family, string $label, string $file, string|\Closure $from, string $to, array $tests, ?string $filter = null) use (&$list): void {
    $list[] = ['id' => $id, 'family' => $family, 'label' => $label, 'file' => $file, 'from' => $from instanceof \Closure ? null : $from, 'to' => $to, 'apply' => $from instanceof \Closure ? $from : null, 'tests' => $tests, 'filter' => $filter];
};

// ─── family A: the overdue filter of the first-run count (the command's own SQL, written from the rule's words) ────────────────────────────────────────────────────────────────────
$f = 'A overdue filter (first-run count)';
$add('A01', $f, 'due strictly before today -> before or on today', $cmd, <<<'X'
->whereDate('p.due_date', '<', $today)
X, <<<'X'
->whereDate('p.due_date', '<=', $today)
X, [$cmdTest]);
$add('A02', $f, 'window includes exactly 30 days ago -> excludes it', $cmd, <<<'X'
->whereDate('p.due_date', '>=', $oldest)
X, <<<'X'
->whereDate('p.due_date', '>', $oldest)
X, [$cmdTest]);
$add('A03', $f, 'window removed (every old plan counts)', $cmd, <<<'X'
->whereDate('p.due_date', '>=', $oldest)
X, <<<'X'
->whereDate('p.due_date', '>=', '1970-01-01')
X, [$cmdTest]);
$add('A04', $f, 'window 30 days -> 31 days', $cmd, <<<'X'
$oldest = now()->subDays(self::PLAN_WINDOW_DAYS)->toDateString();
X, <<<'X'
$oldest = now()->subDays(self::PLAN_WINDOW_DAYS + 1)->toDateString();
X, [$cmdTest]);
$add('A05', $f, 'window 30 days -> 29 days', $cmd, <<<'X'
$oldest = now()->subDays(self::PLAN_WINDOW_DAYS)->toDateString();
X, <<<'X'
$oldest = now()->subDays(self::PLAN_WINDOW_DAYS - 1)->toDateString();
X, [$cmdTest]);
$add('A06', $f, 'a finished plan (completed_at set) still counts', $cmd, <<<'X'
->whereNull('p.completed_at')
X, <<<'X'
->whereRaw('1 = 1')
X, [$cmdTest]);
$add('A07', $f, 'a rejected plan still counts', $cmd, <<<'X'
->whereRaw("COALESCE(p.approval_status, '') <> 'rejected'")
X, <<<'X'
->whereRaw('1 = 1')
X, [$cmdTest]);
$add('A08', $f, 'status "overdue" no longer open', $cmd, <<<'X'
['active', 'overdue'])
X, <<<'X'
['active'])
X, [$cmdTest]);
$add('A09', $f, 'a plan on hold counts as open', $cmd, <<<'X'
['active', 'overdue'])
X, <<<'X'
['active', 'overdue', 'on_hold'])
X, [$cmdTest]);
$add('A10', $f, 'a deleted plan still counts', $cmd, <<<'X'
->whereNull('p.deleted_at')
X, <<<'X'
->whereRaw('1 = 1')
X, [$cmdTest]);
$add('A11', $f, 'a person who is switched off still counts', $cmd, <<<'X'
->where('u.status', 1)->whereNull('u.deleted_at')
            ->orderBy('p.due_date')
X, <<<'X'
->orderBy('p.due_date')
X, [$cmdTest]);
$add('A12', $f, 'the organisation is not filtered', $cmd, <<<'X'
->where('p.sub_institute_id', $tenant)
X, <<<'X'
->where('p.sub_institute_id', '>', 0)
X, [$cmdTest]);
$add('A13', $f, 'a person of another organisation counts', $cmd, <<<'X'
->on('u.id', '=', 'p.user_id')->on('u.sub_institute_id', '=', 'p.sub_institute_id');
X, <<<'X'
->on('u.id', '=', 'p.user_id');
X, [$cmdTest]);
$add('A14', $f, 'plans announced before are counted again', $cmd, <<<'X'
! isset($announced[PlanOverdue::key($tenant, (int) $plan->id, (string) $plan->due_date)])
X, <<<'X'
true
X, [$cmdTest]);
$add('A15', $f, 'a manager who is switched off still counts as a manager', $cmd, <<<'X'
->where('m.status', '=', 1)->whereNull('m.deleted_at');
            })
            ->where('p.sub_institute_id', $tenant)
X, <<<'X'
;
            })
            ->where('p.sub_institute_id', $tenant)
X, [$cmdTest]);
$add('A16', $f, 'tasks counted over every fitting plan, not the new ones', $cmd, <<<'X'
$fresh->count() * $holders
X, <<<'X'
$plans->count() * $holders
X, [$cmdTest]);
$add('A17', $f, 'notices counted over every fitting plan, not the new ones', $cmd, <<<'X'
$withManager = $fresh->whereNotNull('manager_id')->count();
X, <<<'X'
$withManager = $plans->whereNotNull('manager_id')->count();
X, [$cmdTest]);
$add('A18', $f, 'people without a manager: a switched-off manager counts as a manager', $cmd, <<<'X'
sum(case when m.id is null then 1 else 0 end) as without_manager
X, <<<'X'
sum(case when m.id is null and u.reporting_manager_id is null then 1 else 0 end) as without_manager
X, [$cmdTest]);

// ─── family B: the template (who is told, who gets the task, when, in what words) ───────────────────────────────────────────────────────────────────────────────────────────────────
$f = 'B template';
$add('B01', $f, 'the manager step names the person themself', $tpl, <<<'X'
'to' => 'subject_manager', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, <<<'X'
'to' => 'subject', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, [$wfTest]);
$add('B02', $f, 'the manager step names the workflow owner', $tpl, <<<'X'
'to' => 'subject_manager', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, <<<'X'
'to' => 'owner', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, [$wfTest]);
$add('B03', $f, 'the manager step names the department head', $tpl, <<<'X'
'to' => 'subject_manager', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, <<<'X'
'to' => 'subject_department_head', 'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, [$wfTest]);
$add('B04', $f, 'the task goes to HR executives, not HR managers', $tpl, <<<'X'
'to' => 'role:hr_manager', 'title' => 'Follow up:
X, <<<'X'
'to' => 'role:hr_executive', 'title' => 'Follow up:
X, [$wfTest]);
$add('B05', $f, 'the task is due in 4 days, not 3', $tpl, <<<'X'
'due_in_days' => 3,
X, <<<'X'
'due_in_days' => 4,
X, [$wfTest]);
$add('B06', $f, 'the manager is told first, HR second', $tpl, function (string $src): string {
    $a = strpos($src, "['key' => 'follow_up'");
    $b = strpos($src, "['key' => 'tell_manager'");
    $aEnd = strpos($src, "\n", $a);
    $bEnd = strpos($src, "\n", $b);

    return substr($src, 0, $a) . substr($src, $b, $bEnd - $b) . substr($src, $aEnd, $b - $aEnd) . substr($src, $a, $aEnd - $a) . substr($src, $bEnd);
}, '', [$wfTest]);
$add('B07', $f, 'the workflow listens for another event', $tpl, <<<'X'
['kind' => 'event', 'event' => 'development_plan.overdue', 'subject' => 'any']
X, <<<'X'
['kind' => 'event', 'event' => 'certification.expiring', 'subject' => 'any']
X, [$wfTest]);
$add('B08', $f, 'the sentence promises 7 days, the sweep uses 30', $tpl, <<<'X'
fell due in the last 30 days.
X, <<<'X'
fell due in the last 7 days.
X, [$wfTest]);
$add('B09', $f, 'the priority is High, not Medium', $tpl, <<<'X'
'due_in_days' => 3, 'priority' => 'Medium'
X, <<<'X'
'due_in_days' => 3, 'priority' => 'High'
X, [$wfTest]);
$add('B10', $f, 'the notice body names a fact the plan does not carry', $tpl, <<<'X'
'This development plan was due on {{due_date_label}} and is not finished.
X, <<<'X'
'This development plan was due on {{due_date}} and is not finished.
X, [$wfTest]);
$add('B11', $f, 'the notice title names a word that is not a fact (a typo)', $tpl, <<<'X'
'title' => '{{subject_name}}: "{{plan_title}}" is overdue'
X, <<<'X'
'title' => '{{subject_name}}: "{{plan_name}}" is overdue'
X, [$wfTest]);
$add('B12', $f, 'the ready-made workflow is offered for a role, not the whole organisation', $tpl, <<<'X'
'scope_type' => 'tenant', 'module' => 'competency', 'name' => 'Follow up when a development plan is overdue',
X, <<<'X'
'scope_type' => 'role', 'module' => 'competency', 'name' => 'Follow up when a development plan is overdue',
X, [$wfTest]);

// ─── family P: the trigger the competency module offers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
$f = 'P trigger';
$add('P01', $f, 'the trigger names no person', $prov, <<<'X'
], 'user_id', 'A person\'s development plan is past its due date
X, <<<'X'
], null, 'A person\'s development plan is past its due date
X, [$wfTest]);
$add('P02', $f, 'the plan title is read from a key the sweep does not write', $prov, <<<'X'
new FieldDef('plan_title', 'The plan', 'string', [], 'plan_title'),
X, <<<'X'
new FieldDef('plan_title', 'The plan', 'string', [], 'title'),
X, [$wfTest]);
$add('P03', $f, 'days overdue offered as text, not a number', $prov, <<<'X'
new FieldDef('days_overdue', 'Days overdue', 'number', [], 'days_overdue'),
X, <<<'X'
new FieldDef('days_overdue', 'Days overdue', 'string', [], 'days_overdue'),
X, [$wfTest]);
$add('P04', $f, 'the trigger is labelled with the system name', $prov, <<<'X'
'development_plan.overdue', 'A development plan is overdue',
X, <<<'X'
'development_plan.overdue', 'development_plan.overdue',
X, [$wfTest]);
$add('P05', $f, 'the trigger belongs to another module', $prov, <<<'X'
'development_plan.overdue', 'A development plan is overdue', 'competency', [
X, <<<'X'
'development_plan.overdue', 'A development plan is overdue', 'hrms', [
X, [$wfTest]);

// ─── family C: "a re-run changes nothing" (the command's idempotency) ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
$f = 'C idempotency check';
$add('C01', $f, 'the check never finds a copy', $cmd, <<<'X'
->orderBy('id')->first(['id', 'name', 'status']);
X, <<<'X'
->whereRaw('1 = 0')->first(['id', 'name', 'status']);
X, [$cmdTest]);
$add('C02', $f, 'an archived copy blocks a new one', $cmd, <<<'X'
->where('status', '<>', Status::ARCHIVED)
X, <<<'X'
->whereRaw('1 = 1')
X, [$cmdTest]);
$add('C03', $f, 'another organisation\'s copy blocks this one', $cmd, <<<'X'
->where('sub_institute_id', $tenant)->where('template_key', $key)
X, <<<'X'
->where('template_key', $key)
X, [$cmdTest]);
$add('C04', $f, 'any workflow with a template key blocks, whichever template', $cmd, <<<'X'
->where('template_key', $key)
X, <<<'X'
->whereNotNull('template_key')
X, [$cmdTest]);
$add('C05', $f, 'a removed copy blocks a new one', $cmd, <<<'X'
->where('status', '<>', Status::ARCHIVED)->whereNull('deleted_at')
X, <<<'X'
->where('status', '<>', Status::ARCHIVED)
X, [$cmdTest]);
$add('C06', $f, 'no second look under the lock (the race)', $cmd, <<<'X'
$copy = $this->existingCopy($tenant, (string) $template['key']);
X, <<<'X'
$copy = null;
X, [$cmdTest]);
$add('C07', $f, 'no transaction around create and activate', $cmd, function (string $src): string {
    $open = 'DB::transaction(function () use ($service, $caller, $template, $definition, $tenant) {';
    $close = "            });\n        } catch (AutomationInvalid \$e) {";

    return str_replace([$open, $close], ['(function () use ($service, $caller, $template, $definition, $tenant) {', "            })();\n        } catch (AutomationInvalid \$e) {"], $src);
}, '', [$cmdTest]);
$add('C08', $f, 'the workflow is made but never switched on', $cmd, <<<'X'
$service->activate($caller, $made['id']);
X, <<<'X'
null;
X, [$cmdTest]);
$add('C09', $f, 'the template key is not recorded on the workflow', $cmd, <<<'X'
'template_key' => $template['key'], 'definition' => $definition,
X, <<<'X'
'definition' => $definition,
X, [$cmdTest]);
$add('C10', $f, 'a dry run is not the default (apply is always on)', $cmd, <<<'X'
$apply = (bool) $this->option('apply');
X, <<<'X'
$apply = true;
X, [$cmdTest], 'test_a_dry_run_writes_nothing');

// ─── family D: who may own the workflow, and which organisation exists ───────────────────────────────────────────────────────────────────────────────────────────────────────────
$f = 'D owner and organisation';
$add('D01', $f, 'any active person may own it (the role is not checked)', $cmd, <<<'X'
if ($owner === null || RoleKey::forUserId($ownerId) !== 'administrator') {
X, <<<'X'
if ($owner === null) {
X, [$cmdTest]);
$add('D02', $f, 'an administrator of another organisation may own it', $cmd, <<<'X'
DB::table('tbluser')->where('id', $ownerId)->where('sub_institute_id', $tenant)->where('status', 1)
X, <<<'X'
DB::table('tbluser')->where('id', $ownerId)->where('status', 1)
X, [$cmdTest]);
$add('D03', $f, 'a switched-off administrator may own it', $cmd, <<<'X'
->where('status', 1)->whereNull('deleted_at')->first(['id', 'first_name', 'last_name', 'user_profile_id'])
X, <<<'X'
->whereNull('deleted_at')->first(['id', 'first_name', 'last_name', 'user_profile_id'])
X, [$cmdTest]);
$add('D04', $f, 'a deleted administrator may own it', $cmd, <<<'X'
->where('status', 1)->whereNull('deleted_at')->first(['id', 'first_name', 'last_name', 'user_profile_id'])
X, <<<'X'
->where('status', 1)->first(['id', 'first_name', 'last_name', 'user_profile_id'])
X, [$cmdTest]);
$add('D05', $f, 'a removed organisation still exists', $cmd, <<<'X'
DB::table('school_setup')->where('id', $tenant)->whereNull('deleted_at')->first();
X, <<<'X'
DB::table('school_setup')->where('id', $tenant)->first();
X, [$cmdTest]);
$add('D06', $f, 'a template for one person can be switched on for everybody', $cmd, <<<'X'
if ($template['scope_type'] !== Status::SCOPE_TENANT) {
X, <<<'X'
if (false) {
X, [$cmdTest]);

// ─── family F: the live connection (only the name-only test is run: a broken guard must never reach a real connection) ───────────────────────────────────────────────────────────
$f = 'F live guard (name-only test)';
$pure = 'test_the_live_connection_is_decided_by_its_name_alone_and_only_with_apply';
$add('F01', $f, 'live is allowed without --apply', $cmd, <<<'X'
in_array(strtolower($name), self::LIVE_CONNECTIONS, true) && ! $apply
X, <<<'X'
in_array(strtolower($name), self::LIVE_CONNECTIONS, true) && false
X, [$cmdTest], $pure);
$add('F02', $f, 'db3 (the same database as live) is not treated as live', $cmd, <<<'X'
private const LIVE_CONNECTIONS = ['live', 'db3'];
X, <<<'X'
private const LIVE_CONNECTIONS = ['live'];
X, [$cmdTest], $pure);
$add('F03', $f, 'an unknown connection name is accepted', $cmd, <<<'X'
if (config('database.connections.' . $name) === null) {
X, <<<'X'
if (false) {
X, [$cmdTest], $pure);

// ─── family V: the validator refuses "the person it is about", their manager and their department head where no person starts the run (D8) ──────────────────────────────────────────
$val = 'app/Domain/Automation/Definition/DefinitionValidator.php';
$valTest = 'tests/Unit/Automation/DefinitionValidatorSubjectTargetsTest.php';
$approvalTest = 'tests/Unit/Automation/ApprovalValidatorTest.php';
$f = 'V validator (D8)';
$add('V01', $f, 'the three words are never refused for lack of a person', $val, <<<'X'
! $hasSubject && in_array($value
X, <<<'X'
false && in_array($value
X, [$valTest]);
$add('V02', $f, 'a personal workflow is not allowed "the person it is about" (the owner)', $val, <<<'X'
$ownerIsTheSubject = $scopeType === Status::SCOPE_PERSONAL;
X, <<<'X'
$ownerIsTheSubject = false;
X, [$valTest]);
$add('V03', $f, 'an event that names a person is treated as having none', $val, <<<'X'
return [$trigger, $facts, $def->module, $def->subjectPath !== null];
X, <<<'X'
return [$trigger, $facts, $def->module, false];
X, [$valTest]);
$add('V04', $f, 'an unknown event gets a second complaint about the person', $val, <<<'X'
return [$trigger, $builtins, null, true];
X, <<<'X'
return [$trigger, $builtins, null, false];
X, [$valTest]);
$add('V05', $f, 'an approval\'s decider is asked the question too', $val, <<<'X'
$type === 'approval' ? true : $hasSubject
X, <<<'X'
$hasSubject
X, [$valTest, $approvalTest]);
$add('V06', $f, 'the person it is about is left out of the refused words', $val, <<<'X'
['subject', 'subject_manager', 'subject_department_head'], true)) {
X, <<<'X'
['subject_manager', 'subject_department_head'], true)) {
X, [$valTest]);
$add('V07', $f, 'the sentence shows the system word, not the builder\'s own words', $val, <<<'X'
so "' . Summary::who($value) . '" has no one
X, <<<'X'
so "' . $value . '" has no one
X, [$valTest]);
$add('V08', $f, 'a button-started workflow is treated as having a person', $val, <<<'X'
return [['kind' => $kind], $builtins, null, $ownerIsTheSubject];
X, <<<'X'
return [['kind' => $kind], $builtins, null, true];
X, [$valTest]);
$add('V09', $f, 'a scheduled workflow is treated as having a person', $val, <<<'X'
return [['kind' => $kind, 'rule' => $rule], $builtins, null, $ownerIsTheSubject];
X, <<<'X'
return [['kind' => $kind, 'rule' => $rule], $builtins, null, true];
X, [$valTest]);

// ─── family P again (lead, 30 Dec): the decision that the template never pauses the workflow by itself ──────────────────────────────────────────────
$f = 'P template and trigger';
$add('P06', $f, 'the template loses its pause_after_failures 0 (the engine pauses it after five failed runs in a row)', $tpl, <<<'X'
'settings' => ['pause_after_failures' => 0],
X, <<<'X'
'settings' => [],
X, [$wfTest], 'test_(the_template_never_pauses|seven_people_with_no_manager)');

return $list;
