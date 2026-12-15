"""Mutation proof for the Workflows and Schedules back end.

A test suite that is green proves nothing until it is shown to go RED when a safeguard is taken away. This puts each safeguard of the engine back to the
dangerous state it exists to prevent, one at a time, and requires the tests to fail. It always restores every file byte for byte, and proves it.

    python Docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_backend.py [ID ID ...]      (no ids: all of them)

How it stays safe in a tree other people are working in:
  - it holds the SAME lock directory the PHPUnit wrapper uses (D:\\g2g-wpa1-work\\phpunit.lock) for the whole of "break the file, run the tests, put the file
    back", so nobody else's test run can ever see a deliberately broken file;
  - the original bytes of every file are kept in memory and written back in a `finally`, and again at exit; each restore is checked against the SHA-256 taken
    before the first change;
  - it refuses to start if the baseline (no mutation) is not green, so a red run always means "the mutation was caught".

Verdicts:  CAUGHT (the targeted tests failed),  CAUGHT-BY-FULL-SUITE (only the whole automation suite noticed: the targeted list is too short),  SURVIVED
(nothing noticed: a test is missing or the mutant is equivalent, and the report says which it believes),  INVALID (the mutation did not apply or did not
parse: it proves nothing and is fixed, never counted).
"""
import atexit
import datetime
import hashlib
import json
import os
import re
import subprocess
import sys
import time

ROOT = r'C:\Users\MILAN\Downloads\hp_erp'
PHP = r'C:\xampp\php\php.exe'
LOCK = r'D:\g2g-wpa1-work\phpunit.lock'
OUT = os.path.join(ROOT, 'Docs', 'platform-services', 'workflows-schedules', '_evidence', 'mutation')
FULL = ['tests/Unit/Automation', 'tests/Feature/Automation']

D = 'app/Domain/Automation/'
SM, EI, RE, RF, RP, LC, PR, TK, HB = (D + 'Engine/' + n + '.php' for n in ('ScheduleMaterializer', 'EventIntake', 'RunExecutor', 'RunFactory', 'Reaper', 'Lifecycle', 'Pruner', 'Tick', 'Heartbeat'))
TR, IP = D + 'Support/TargetResolver.php', D + 'Support/InternalPath.php'
DV = D + 'Definition/DefinitionValidator.php'
CP, LP = D + 'Registry/Providers/CoreProvider.php', D + 'Registry/Providers/LmsProvider.php'
VI, SA = D + 'Policy/Visibility.php', D + 'Policy/ScopeAuthority.php'
AS = D + 'Service/AutomationService.php'
AC = 'app/Http/Controllers/Platform/AutomationController.php'
AQ = D + 'Service/AutomationQuery.php'
WC = 'app/Http/Controllers/Platform/WorkflowController.php'   # the OLD approval chains' controller (WS-025)
AP, AI = D + 'Approval/ApprovalSteps.php', D + 'Approval/ApprovalInbox.php'   # Stage B, S1: the approval step (run side) and the inbox (person side)
ROUTES = 'routes/platform.php'
AE, REG = 'app/Services/Platform/ApprovalEngine.php', 'app/Services/Platform/PlatformRegistry.php'   # the OLD approval engine and its registry (WS-021, automatic decisions)
ARC = 'app/Http/Controllers/Platform/AutomationRunController.php'
RT = 'routes/platform.php'

T_SM = ['tests/Feature/Automation/ScheduleMaterializerTest.php', 'tests/Feature/Automation/TickTest.php']
T_EI = ['tests/Feature/Automation/EventIntakeTest.php', 'tests/Feature/Automation/ModuleProvidersTest.php']
T_RE = ['tests/Feature/Automation/RunEngineTest.php', 'tests/Feature/Automation/CoreStepsTest.php']
T_RUN = ['tests/Feature/Automation/RunEngineTest.php']
T_TICK = ['tests/Feature/Automation/TickTest.php', 'tests/Feature/Automation/RunEngineTest.php']
T_TR = ['tests/Feature/Automation/TargetsAndAuthorityTest.php', 'tests/Feature/Automation/CoreStepsTest.php']
T_DV = ['tests/Unit/Automation/DefinitionValidatorTest.php', 'tests/Feature/Automation/CoreStepsTest.php']
T_CS = ['tests/Feature/Automation/CoreStepsTest.php']
T_MP = ['tests/Feature/Automation/ModuleProvidersTest.php']
T_API = ['tests/Feature/Automation/AutomationApiTest.php', 'tests/Feature/Automation/TargetsAndAuthorityTest.php']
T_WS25 = ['tests/Feature/Platform/Ws025ChainWriteGateTest.php']
T_WS21 = ['tests/Feature/Platform/Ws021ChainVoidedTest.php', 'tests/Feature/Platform/OfferedEscalationActionsTest.php']
T_APPROVAL = ['tests/Feature/Automation/ApprovalStepTest.php', 'tests/Feature/Automation/ApprovalInboxApiTest.php', 'tests/Unit/Automation/ApprovalValidatorTest.php', 'tests/Feature/Automation/AutomationRouteGateTest.php']

# (id, what is put back to its dangerous state, file, [(exact text, replacement)], targeted tests)
DA, LA, DP = D + 'Approval/DomainApprovals.php', D + 'Approval/LeaveDecisionAuthority.php', D + 'Approval/DomainApprovalPoints.php'   # Stage B, S6: the older engines' items in the inbox
T_OLDER = ['tests/Feature/Automation/ApprovalInboxOlderItemsTest.php', 'tests/Feature/Automation/ApprovalInboxApiTest.php']
T_GATE = ['tests/Feature/Automation/DomainApprovalsTest.php']

MUTATIONS = [
    # ── the schedule clock ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('SM-1', 'a slot a few minutes late is no longer "on time"', SM, [("private const ON_TIME_SECONDS = 300;", "private const ON_TIME_SECONDS = 0;")], T_SM),
    ('SM-2', 'a late slot is fired however late (the grace period is ignored)', SM, [("} elseif ($policy === 'fire_once' && $lateSeconds <= $graceSeconds) {", "} elseif ($policy === 'fire_once') {")], T_SM),
    ('SM-3', 'a run still going no longer makes the next slot skip', SM, [("if ($overlap === 'skip' && (clone $open)->exists()) {", "if (false) {")], T_SM),
    ('SM-4', 'the dedupe key of a slot is no longer the slot (a repeat tick doubles the run)', SM, [("$key = 's:' . $slot->format('YmdHis');", "$key = 's:' . uniqid();")], T_SM),
    ('SM-5', 'the schedule never moves on after firing', SM, [("DB::table(Tables::SCHEDULE)->where('id', $schedule->id)->where('next_fire_at', $schedule->next_fire_at)->update($update);", "DB::table(Tables::SCHEDULE)->where('id', -1)->update($update);")], T_SM),
    ('SM-6', 'a catch-up burst is not limited per tick', SM, [("$toFire = array_slice($slots, 0, $perTick);", "$toFire = $slots;")], T_SM),
    ('SM-7', 'a finished once-schedule stays on the due list', SM, [("$update['active'] = 0;", "$update['active'] = 1;")], T_SM),
    ('SM-8', 'a workflow that was switched off keeps firing', SM, [("if ($automation === null || $automation->status !== Status::ACTIVE || $automation->deleted_at !== null || empty($automation->current_version_id)) {", "if ($automation === null) {")], T_SM),
    ('SM-9', 'a missed slot is no longer recorded as missed', SM, [("$this->recordMissed($automation, $schedule, $missed, $count >= 1000 ? null : $count);", "// not recorded")], T_SM),
    # ── events becoming runs ────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('EI-1', 'an event from before the workflow was switched on is acted on (back-fill)', EI, [("if ((string) $automation->activated_at > (string) $event->occurred_at) {", "if (false) {")], T_EI),
    ('EI-2', 'one organisation\'s event starts another organisation\'s workflow', EI, [("if ($automation->trigger_event !== $event->type || (int) $automation->sub_institute_id !== (int) $event->sub_institute_id) {", "if ($automation->trigger_event !== $event->type) {")], T_EI),
    ('EI-3', 'the delivery ledger is not written (the same event is read again for ever)', EI, [("DB::table(Tables::DELIVERY)->insertOrIgnore([", "$notWritten = ([")], T_EI),
    ('EI-4', 'a person named in an event need not belong to the organisation', EI, [("return DB::table('tbluser')->where('id', (int) $id)->where('sub_institute_id', (int) $event->sub_institute_id)->exists() ? (int) $id : null;", "return (int) $id;")], T_EI),
    ('EI-5', 'a personal workflow hears events about anyone', EI, [("Status::SCOPE_PERSONAL => $subject !== null && $subject === $ref,", "Status::SCOPE_PERSONAL => true,")], T_EI),
    ('EI-6', 'a paused workflow still hears events', EI, [("$automations = DB::table(Tables::AUTOMATION)->where('status', Status::ACTIVE)->where('trigger_kind', Status::TRIGGER_EVENT)", "$automations = DB::table(Tables::AUTOMATION)->where('trigger_kind', Status::TRIGGER_EVENT)")], T_EI),
    # ── running ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('RE-1', 'a run can be claimed by two workers (the compare-and-set result is ignored)', RE, [("return $claimed === 1 ? DB::table(Tables::RUN)->where('id', $runId)->first() : null;", "return DB::table(Tables::RUN)->where('id', $runId)->first();")], T_RE),
    ('RE-2', 'the owner\'s right is no longer checked when a run starts', RE, [("$refusal = $this->guard->refusal($automation, (int) $run->version_id);", "$refusal = null;")], T_RE),
    ('RE-3', 'a step that already succeeded runs again after a crash', RE, [("if (in_array($row->status, [Status::STEP_SUCCEEDED, Status::STEP_SKIPPED], true)) {", "if (false) {")], T_RE),
    ('RE-4', 'a run cancelled by a person keeps going', RE, [("if (! $this->stillMine($run)) {", "if (false) {")], T_RE),
    ('RE-5', 'a step\'s own condition is ignored', RE, [("if (! $this->conditions->passes((array) ($step['when'] ?? []), $facts)) {", "if (false) {")], T_RE),
    ('RE-6', 'a waiting run is picked up before its wake-up time', RE, [("                ->orWhere(fn ($q) => $q->where('status', Status::RUN_WAITING)->where('wake_at', '<=', $nowStr));\n        })->update([", "                ->orWhere(fn ($q) => $q->where('status', Status::RUN_WAITING));\n        })->update([")], T_RE),
    ('RE-7', 'the {{words}} in a step are not filled in', RE, [("$params[$key] = Template::render($value, $facts);", "$params[$key] = $value;")], T_RE),
    ('RF-1', 'a repeated dedupe key makes a second run (plain insert, not insert-or-ignore)', RF, [("$inserted = DB::table(Tables::RUN)->insertOrIgnore([", "$inserted = DB::table(Tables::RUN)->insert([")], T_RUN),
    ('RF-2', 'the daily limit per workflow is gone', RF, [("$limit = $this->limitReached((int) $automation->sub_institute_id, (int) $automation->id, $now);", "$limit = null;")], T_RUN),
    ('RP-1', 'the reaper kills a long run whose worker is alive (the lease is ignored)', RP, [
        ("$expired = DB::table(Tables::RUN)->where('status', Status::RUN_RUNNING)->where('lease_expires_at', '<', $nowStr)->orderBy('id')", "$expired = DB::table(Tables::RUN)->where('status', Status::RUN_RUNNING)->orderBy('id')"),
        ("$still = fn () => DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_RUNNING)->where('lease_expires_at', '<', $nowStr);", "$still = fn () => DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_RUNNING);"),
    ], T_RUN),
    ('RP-2', 'a run whose worker keeps dying is requeued for ever', RP, [("if ((int) $run->reaped + 1 >= $max) {", "if (false) {")], T_RUN),
    ('LC-1', 'a workflow never pauses itself after repeated failures', LC, [("if (count($last) < $limit || count(array_unique($last)) !== 1 || $last[0] !== Status::RUN_FAILED) {", "if (true) {")], T_RUN),
    ('LC-2', 'a streak of SUCCESSES pauses a workflow', LC, [("if (count($last) < $limit || count(array_unique($last)) !== 1 || $last[0] !== Status::RUN_FAILED) {", "if (count($last) < $limit || count(array_unique($last)) !== 1) {")], T_RUN),
    # ── the clock's own housekeeping ────────────────────────────────────────────────────────────────────────────────────────────────────
    ('PR-1', 'a run still waiting is deleted when it is old', PR, [("$ids = DB::table(Tables::RUN)->whereIn('status', Status::RUN_TERMINAL)->where('created_at', '<', $cutoff)", "$ids = DB::table(Tables::RUN)->where('created_at', '<', $cutoff)")], T_TICK),
    ('TK-1', 'pruning runs on every tick instead of once an hour', TK, [("if (Cache::add('automation:pruned:' . $started->format('YmdH'), 1, 3600)) {", "if (true) {")], T_TICK),
    ('TK-2', 'one broken phase stops the whole clock', TK, [("$errors[] = $name . ': ' . mb_substr($e->getMessage(), 0, 160);", "throw $e;")], T_TICK),
    ('TK-3', 'the clock never writes its pulse', TK, [("Heartbeat::record($started, $summary['ms'], $summary, $errors === [] ? null : implode('; ', $errors));", "// no pulse")], T_TICK),
    ('HB-1', 'a stopped clock is reported as merely late', HB, [(": ($seconds <= (int) config('automation.health.late_seconds', 300) ? 'late' : 'stopped');", ": 'late';")], T_TICK),
    # ── who a step reaches ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('TR-1', 'a disabled person is told and given tasks', TR, [("->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->whereIn('id', $ids)", "->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $ids)")], T_TR),
    ('TR-2', 'a person of another organisation is reached', TR, [("->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->whereIn('id', $ids)", "->where('status', 1)->whereNull('deleted_at')->whereIn('id', $ids)")], T_TR),
    ('TR-3', 'a scope may use any "who" word (a department head reaches another department)', TR, [("return $word !== null && in_array($word, self::SHAPE[$scopeType] ?? [], true) && self::paramValid($to);", "return $word !== null && self::paramValid($to);")], T_TR),
    # ── what may be saved ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('DV-1', '"catch up" together with "skip overlapping runs" is accepted', DV, [("if ($misfire === 'catch_up' && $overlap === 'skip') {", "if (false) {")], T_DV),
    ('DV-2', 'a team workflow may change shared records', DV, [("if ($action->affects === 'records' && $scopeType !== Status::SCOPE_ROLE && $scopeType !== Status::SCOPE_TENANT) {", "if (false) {")], T_DV),
    ('DV-3', 'a {{word}} nobody can supply is accepted', DV, [("if (! in_array($key, $placeholders, true)) {", "if (false) {")], T_DV),
    ('DV-4', 'a personal workflow may use another module\'s step', DV, [("if ($scopeType === Status::SCOPE_PERSONAL && $action->module !== 'platform') {", "if (false) {")], T_DV),
    ('DV-5', 'a wait can last for ever', DV, [("if ((int) $amount * self::WAIT_UNITS[$unit] > self::WAIT_MAX_MINUTES) {", "if (false) {")], T_DV),
    ('DV-6', 'an event about no one is offered to personal, team and department workflows', DV, [("if ($aboutAPerson && $def->subjectPath === null) {", "if (false) {")], T_DV),
    ('IP-1', 'a protocol-relative notice link (//elsewhere) is accepted', IP, [("&& ! str_starts_with($path, '//')", "&& true")], T_DV),
    ('IP-2', 'a backslash notice link (/\\elsewhere) is accepted', IP, [(r"&& ! str_contains($path, '\\')", "&& true")], T_DV),
    ('IP-3', 'a notice link to another site is accepted', IP, [("&& ! str_contains($path, '://')", "&& true")], T_DV),
    # ── what the steps do ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('CP-1', 'a retried notice is written twice (plain insert, not insert-or-ignore)', CP, [("DB::table('g2g_notification')->insertOrIgnore([", "DB::table('g2g_notification')->insert([")], T_CS),
    ('CP-2', 'everyone gets the same task key (only the first person gets a task)', CP, [("idempotencyKey: sha1($c->idempotencyKey . ':' . $userId),", "idempotencyKey: sha1($c->idempotencyKey),")], T_CS),
    ('CP-3', 'a notice link that leaves the product is accepted at run time', CP, [("if ($link !== '' && ! InternalPath::valid($link)) {", "if (false) {")], T_CS),
    ('LP-1', 'a course that does not exist is reported as done', LP, [("if ($on === 0) {", "if (false) {")], T_MP),
    # ── who may see and do what ─────────────────────────────────────────────────────────────────────────────────────────────────────────
    ('VI-1', 'another organisation\'s workflows are visible', VI, [('$q->where("$alias.sub_institute_id", $by->tenantId);', '// tenant filter removed')], T_API),
    ('VI-2', 'a colleague sees every personal workflow', VI, [('$w->where("$alias.owner_user_id", $by->userId)', "$w->whereRaw('1 = 1')")], T_API),
    ('SA-1', 'anyone may own a team workflow', SA, [("return in_array($role, self::MANAGER_ROLES, true) ? null : 'Only a manager, an HR role or an administrator may own a team workflow.';", "return null;")], T_API),
    ('AC-1', 'a workflow you cannot see answers "forbidden" and so confirms it exists', AC, [("return $this->failure($e->getMessage(), 404);", "return $this->failure($e->getMessage(), 403);")], T_API),
    ('RT-1', 'editing, switching on, running and pausing need only the view right', RT, [("Route::middleware($workflowGate('edit'))->group(function () {", "Route::middleware($workflowGate('view'))->group(function () {")], T_API),
    ('RT-2', 'archiving needs only the view right', RT, [("Route::middleware($workflowGate('delete'))->group(function () {", "Route::middleware($workflowGate('view'))->group(function () {")], T_API),
    ('RT-3', 'creating needs only the view right', RT, [("Route::middleware($workflowGate('add'))->group(function () {", "Route::middleware($workflowGate('view'))->group(function () {")], T_API),
    ('AS-1', 'a workflow that is not switched on can be run', AS, [("throw new AutomationConflict('Switch the workflow on before running it.');", "// allowed")], T_API),
    ('AS-2', 'a double click on Run makes two runs (the idempotency key is ignored)', AS, [("$key = 'm:' . ($clean !== '' ? mb_substr($clean, 0, 64) : (string) Str::uuid());", "$key = 'm:' . (string) Str::uuid();")], T_API),
    # ── what the screens asked for on 14 Dec (added 15 Dec) ───────────────────────────────────────────
    ('QR-1', 'the runs list ignores the module filter', AQ, [("if (isset($filters['module']) && $filters['module'] !== '') {", "if (false) {")], T_API),
    ('QR-2', 'the page of runs no longer names the zone of the organisation', AQ, [("'has_more' => $page * $limit < $total, 'zone' => $zone, 'now'", "'has_more' => $page * $limit < $total, 'now'")], T_API),
    ('QR-3', 'a row no longer says whom its scope points at', AQ, [("'scope_ref' => (int) $a->scope_ref,", "'scope_ref_removed' => (int) $a->scope_ref,")], T_API),
    ('QR-4', 'the runs controller drops the module word before it reaches the query', ARC, [("'automation_id', 'module', 'status'", "'automation_id', 'status'")], T_API),
    # ── what the three reviewers of the screens found (15 Dec) ────────────────────────────────────────
    ('QR-5', 'a run offers "Cancel" to a person who may not cancel it', AQ, [("$row['can_cancel'] = $row['can_cancel'] && $may['cancel'];", "$row['can_cancel'] = $row['can_cancel'];")], T_API),
    ('QR-6', 'a run offers "Try again" to a person who may not retry it', AQ, [("$row['can_retry'] = $row['can_retry'] && $may['retry'];", "$row['can_retry'] = $row['can_retry'];")], T_API),
    ('QR-7', 'a switched-off workflow still offers "Try again" on its failed runs', AS, [("'retry' => $may('retry') && $automation->status === Status::ACTIVE]", "'retry' => $may('retry')]")], T_API),
    ('QR-8', 'a waiting step says when it wakes in UTC again', D + 'Service/RunPresenter.php', [("$result = $row->status === Status::STEP_WAITING && $row->next_attempt_at", "$result = false && $row->next_attempt_at")], T_API),
    ('QR-9', 'the clock health shows server names and raw error text to everyone', AQ, [("if (! $by->isAdministrator()) {\n            $status['hosts']", "if (false) {\n            $status['hosts']")], T_API),
    ('QR-10', 'the preview no longer says a schedule has no time left in the future', AS, [("&& ! $this->hasRuleError($problems) && $nextRuns === []) {", "&& ! $this->hasRuleError($problems) && false) {")], T_API),
    ('QR-11', 'a queued run says "clock tick" again', D + 'Service/RunPresenter.php', [("'It will start within a minute.'", "'It will start at the next clock tick.'")], T_API),
    ('QR-13', 'the list of system jobs no longer carries the server time', 'app/Http/Controllers/Platform/SchedulerController.php', [("$payload['now'] = gmdate(", "$payload['now_removed'] = gmdate(")], ['tests/Feature/Platform/Ws012RunNowTest.php']),
    ('QR-14', 'the clock health no longer names the zone of the organisation', AQ, [("$status['zone'] = (new RunPresenter", "$status['zone_removed'] = (new RunPresenter")], T_API),
    ('QR-15', 'a role is said with the wrong article again ("a employee", "a HR manager")', D + 'Definition/Summary.php', [("return (preg_match('/^(HR|[aeiou])/', $words) === 1 ? 'an ' : 'a ') . $words;", "return 'a ' . $words;")], ['tests/Unit/Automation/SummaryWordsTest.php']),
    ('QR-16', 'HR is written in lower case again ("an hr manager")', D + 'Definition/Summary.php', [("'HR', str_replace('_', ' ', $roleKey)", "'hr', str_replace('_', ' ', $roleKey)")], ['tests/Unit/Automation/SummaryWordsTest.php']),
    ('QR-12', 'the page of runs no longer carries the server time', AQ, [("'zone' => $zone, 'now' => $this->serverNow()]", "'zone' => $zone]")], T_API),
    # WS-025, the write gate of the old approval chains (owner's word 15 Dec: strict). One break per verb, one per question the gate asks.
    ('QR-17', 'adding a chain no longer asks for the Add right (the old view-only hole)', WC, [("if (($refusal = $this->refusedWrite($request, $scope, $flowKey, 'add')) !== null) {", "if (false && ($refusal = $this->refusedWrite($request, $scope, $flowKey, 'add')) !== null) {")], T_WS25),
    ('QR-18', 'changing a chain asks only for the View right', WC, [("$this->refusedWrite($request, $scope, $row->flow_key, 'edit')", "$this->refusedWrite($request, $scope, $row->flow_key, 'view')")], T_WS25),
    ('QR-19', 'removing a chain asks only for the View right', WC, [("$this->refusedWrite($request, $scope, $row->flow_key, 'delete')", "$this->refusedWrite($request, $scope, $row->flow_key, 'view')")], T_WS25),
    ('QR-20', 'the module the person says they are in is no longer compared with the approval point\'s own', WC, [("if ($actingIn !== '' && $actingIn !== $module) {", "if (false) {")], T_WS25),
    ('QR-21', 'the right is read from another module\'s row (Sales & Marketing, which every administrator holds in full) instead of the point\'s own', WC, [("MenuRight::idForAccessLink('/platform-services/workflow?module=' . $module)", "MenuRight::idForAccessLink('/platform-services/workflow?module=crm')")], T_WS25),
    ('QR-22', 'a refused write answers 200 instead of 403', WC, [("right on Platform Services for {$label}.\", 403);", "right on Platform Services for {$label}.\", 200);")], T_WS25),
    # Stage B, S1: the approval step and the inbox. Where two layers protect the same thing (the organisation filter on the question AND on its run, the status check AND
    # the engine's compare-and-set), BOTH are broken in one mutant: one alone would be hidden by the other (the lesson of WS-025 and of RT-1).
    ('QR-23', 'two approval steps of one run collide: the question is filed under the RUN, not under its own step', AP, [("'subject_id' => (int) $step->id,", "'subject_id' => $c->runId,")], T_APPROVAL),
    ('QR-24', 'a rejection lets the workflow carry on', AP, [("return ['state' => 'stopped', 'text' => ($row->status === 'sent_back'", "return ['state' => 'approved', 'text' => ($row->status === 'sent_back'")], T_APPROVAL),
    ('QR-25', 'a question nobody has answered yet counts as approved', AP, [("                return $this->waiting($c, $row);\n            case 'approved':", "                return ['state' => 'approved', 'text' => 'x', 'wake' => null];\n            case 'approved':")], T_APPROVAL),
    ('QR-26', 'every look at the question tells the people asked again', AP, [("$key = 'automation:approval:' . $kind . ':' . $c->idempotencyKey;", "$key = 'automation:approval:' . $kind . ':' . $c->idempotencyKey . uniqid();")], T_APPROVAL),
    ('QR-27', 'the notice goes to the wrong role, not the people asked', AP, [("$c->people('role:' . $row->approver_role)", "$c->people('role:employee')")], T_APPROVAL),
    ('QR-28', 'cancelling or archiving no longer withdraws the open question', AP, [("->where('step_type', 'approval')->pluck('id')->all();", "->where('step_type', 'approval_x')->pluck('id')->all();")], T_APPROVAL),
    ('QR-29', 'a reminder the old sweep stamped is never turned into a notice', AP, [("if ($row->reminded_at !== null) {", "if (false) {")], T_APPROVAL),
    ('QR-30', 'a question asked without a reminder still gets a clock', AP, [("'on_breach' => $hours > 0 ? 'remind' : 'none',", "'on_breach' => 'remind',")], T_APPROVAL),
    ('QR-31', 'anybody of the organisation may answer: the per-question authority is gone', AI, [("if ($row === null || $run === null || ! $this->engine()->roleMayDecide((array) $row, $by->role, $by->userId)) {", "if ($row === null || $run === null) {")], T_APPROVAL),
    ('QR-32', 'another organisation\'s administrator may answer: the organisation filter is gone on the question AND on its run', AI, [("DB::table(ApprovalSteps::TABLE)->where('id', $id)->where('sub_institute_id', $by->tenantId)", "DB::table(ApprovalSteps::TABLE)->where('id', $id)"), ("->where('id', $step->run_id)->where('sub_institute_id', $by->tenantId)->first();", "->where('id', $step->run_id)->first();")], T_APPROVAL),
    ('QR-33', 'the inbox shows another organisation\'s questions (the filter is gone on both tables)', AI, [("            ->where('a.sub_institute_id', $by->tenantId)\n            ->where('r.sub_institute_id', $by->tenantId)\n", "")], T_APPROVAL),
    ('QR-34', 'the inbox keeps showing questions that were already answered', AI, [("            ->where('a.status', 'pending')\n", "")], T_APPROVAL),
    ('QR-35', 'the inbox shows the questions of runs that are no longer waiting', AI, [("            ->where('r.status', Status::RUN_WAITING)\n            ->orderBy", "            ->orderBy")], T_APPROVAL),
    ('QR-36', 'an answer does not wake the run: it waits for its next look', AI, [("->update(['wake_at' => $now, 'updated_at' => $now]);", "->update(['updated_at' => $now]);")], T_APPROVAL),
    ('QR-37', 'a second answer overwrites the first: the status check AND the engine\'s conflict answer are both gone', AI, [("if ($row->status !== 'pending' || $run->status !== Status::RUN_WAITING) {", "if ($run->status !== Status::RUN_WAITING) {"), ("if (! empty($result['conflict'])) {", "if (false) {")], T_APPROVAL),
    ('QR-38', 'a rejection never needs the reason the question asked for', AI, [("if ($decision === 'rejected' && ! empty($row->require_comment)", "if (false && ! empty($row->require_comment)")], T_APPROVAL),
    ('QR-39', 'any word is accepted as an answer', AI, [("if (! in_array($decision, ['approved', 'rejected'], true)) {", "if (false) {")], T_APPROVAL),
    ('QR-40', 'a "no" is run as a failure, so five rejections would pause the workflow', RE, [("if ($outcome === 'stopped') {", "if (false) {")], T_APPROVAL),
    ('QR-41', 'a group or the owner can be named as the one who decides', DV, [("! ApprovalSteps::deciderAllowed($params['to'])", "false")], T_APPROVAL),
    ('QR-42', 'answering needs only the view right (the door is weakened to the old WS-025 hole)', ROUTES, [("platformright:/platform-services/my-approvals,edit", "platformright:/platform-services/my-approvals,view")], T_APPROVAL),
    # WS-021 (the owner left the decision to the engineer, 15 Dec 2026): an unreadable chain is gated by ONE administrator step, never passed through. One mutant per way out.
    ('QR-43', 'a chain whose steps cannot be read passes the record through ungated again', AE, [("'The chain\\'s steps could not be read.');\n\n            return $this->administratorCheck($chain);", "'The chain\\'s steps could not be read.');\n\n            return [];")], T_WS21),
    ('QR-44', 'a chain with no steps passes the record through ungated again', AE, [("'The chain has no steps.');\n\n            return $this->administratorCheck($chain);", "'The chain has no steps.');\n\n            return [];")], T_WS21),
    ('QR-45', 'a chain with a step nobody can honour passes the record through ungated again', AE, [("(string) $translated['reason']);\n\n            return $this->administratorCheck($chain);", "(string) $translated['reason']);\n\n            return [];")], T_WS21),
    ('QR-46', 'the stand-in step is asked of an HR manager instead of an administrator', AE, [("'workflow_id' => (int) $chain->id,\n            'approver_role' => 'administrator',", "'workflow_id' => (int) $chain->id,\n            'approver_role' => 'hr_manager',")], T_WS21),
    ('QR-47', 'the stand-in step carries a clock (it would be reminded or escalated like an ordinary step)', AE, [("'sla_hours' => 0,\n            'on_breach' => 'none',\n            'require_comment' => false,\n            'source' => 'platform',\n            'workflow_id' => (int) $chain->id,", "'sla_hours' => 24,\n            'on_breach' => 'escalate',\n            'require_comment' => false,\n            'source' => 'platform',\n            'workflow_id' => (int) $chain->id,")], T_WS21),
    ('QR-48', 'the screen offers the automatic approve and reject again while their switch is off', REG, [("return ApprovalEngine::autoDecisionsEnabled() ? $all : array_diff_key($all, array_flip(['auto_approve', 'auto_reject']));", "return $all;")], T_WS21),
    ('QR-49', 'the screen hides the automatic approve and reject even when an operator has switched them on', REG, [("return ApprovalEngine::autoDecisionsEnabled() ? $all : array_diff_key(", "return false ? $all : array_diff_key(")], T_WS21),
    # Stage B, S6: the older engines' pending items in "My approvals" (read only), and the leave module's gate on the two points decided through it.
    ('QR-50', 'the older items are no longer limited to the places the questions left: the page can hold more than 200', AI, [("self::LIMIT - count($items)", "self::LIMIT")], T_OLDER),
    ('QR-51', 'the page is cut oldest-first over BOTH sources, so a pile of old leave steps pushes the workflow question off', AI,
     [("self::LIMIT - count($items)", "self::LIMIT"), (r"return ['items' => $items, 'total' => count($items), 'zone' => $zone, 'now' => gmdate('Y-m-d\TH:i:s\Z'), 'older_unavailable' => $olderUnavailable];",
                                                       r"$items = array_slice($items, 0, self::LIMIT); return ['items' => $items, 'total' => count($items), 'zone' => $zone, 'now' => gmdate('Y-m-d\TH:i:s\Z'), 'older_unavailable' => $olderUnavailable];")], T_OLDER),
    ('QR-52', 'the two sources are not put in one order: oldest-waiting first is gone', AI, [("[$a['asked_at']['utc'] ?? '9999', $a['key']] <=> [$b['asked_at']['utc'] ?? '9999', $b['key']]", "0")], T_OLDER),
    ('QR-53', 'a failure of the older engines takes the whole inbox down (the questions that can be answered are lost too)', AI, [("return [[], true];", "throw $e;")], T_OLDER),
    ('QR-54', 'when the older engines cannot be read the page does not say so (a partial list looks complete)', AI, [("return [[], true];", "return [[], false];")], T_OLDER),
    ('QR-55', 'the failure to read the older engines is not logged', AI, [("Log::warning('automation.inbox_older_unavailable', ['tenant' => $by->tenantId, 'error' => mb_substr($e->getMessage(), 0, 200)]);", "")], T_OLDER),
    ('QR-56', 'a workflow question no longer says it can be answered here (no Approve and Reject on the screen)', AI, [("'can_answer' => true,", "'can_answer' => false,")], T_OLDER),
    ('QR-57', 'a workflow question\'s key is no longer its own: it can be mistaken for an older item with the same number', AI, [("'key' => 'wf:' . (int) $row->id,", "'key' => 'point:' . (int) $row->id,")], T_OLDER),
    ('QR-58', 'a role without approve_leave is shown leave and attendance requests the leave screen would refuse', DA, [("if (! $authority->mayDecide() || ($person !== null && ! $authority->covers($person))) {", "if ($person !== null && ! $authority->covers($person)) {")], T_GATE),
    ('QR-59', 'a Team or Department role is shown requests of people outside its scope', DA, [("if (! $authority->mayDecide() || ($person !== null && ! $authority->covers($person))) {", "if (! $authority->mayDecide()) {")], T_GATE),
    ('QR-60', 'a request whose person cannot be read vanishes (scope is judged on a person nobody could name)', DA, [("($person !== null && ! $authority->covers($person))", "(! $authority->covers((int) $person))")], T_GATE),
    ('QR-61', 'a person is shown their own leave or attendance request, which the screen refuses', DA, [("if ($person === $by->userId) {", "if (false) {")], T_GATE),
    ('QR-62', 'the leave gate is asked of every point, so an offer or a task is hidden by the leave matrix', DA, [("if (DomainApprovalPoints::usesLeaveGate($flow)) {", "if (true) {")], T_GATE),
    ('QR-63', 'attendance corrections are no longer decided through the leave gate', DP, [("private const LEAVE_GATE = [self::LEAVE, 'hrms.attendance.regularisation'];", "private const LEAVE_GATE = [self::LEAVE];")], T_GATE),
    ('QR-64', 'the scope of a role means nothing: every person is covered', LA, [("return $this->covered === null || in_array($subjectUserId, $this->covered, true);", "return true;")], T_GATE),
    ('QR-65', 'the right to decide means nothing: every role may', LA, [("return $this->leaveCan($this->context(), 'approve_leave');", "return true;")], T_GATE),
    ('QR-66', 'the wrong right is asked of the leave matrix', LA, [("return $this->leaveCan($this->context(), 'approve_leave');", "return $this->leaveCan($this->context(), 'view_reports');")], T_GATE),
    ('QR-67', 'the builder is not told which words may decide, so its picker offers choices the server refuses', CP, [("new ParamDef('to', 'Who decides', 'target', true, ApprovalSteps::DECIDER_WORDS,", "new ParamDef('to', 'Who decides', 'target', true, [],")], T_APPROVAL),
    ('QR-68', 'the validator accepts a word the registry never offered to decide (a group or the owner)', AP, [("return in_array($word, self::DECIDER_WORDS, true);", "return true;")], T_APPROVAL),
]


def sha(b):
    return hashlib.sha256(b).hexdigest()


def read(path):
    with open(os.path.join(ROOT, path), 'rb') as f:
        return f.read()


def write(path, data):
    with open(os.path.join(ROOT, path), 'wb') as f:
        f.write(data)


ORIGINAL = {}   # path -> (bytes, sha256), taken before the first change


def restore_all():
    for path, (data, digest) in ORIGINAL.items():
        if sha(read(path)) != digest:
            write(path, data)


atexit.register(restore_all)


class Lock:
    """The directory lock the PHPUnit wrapper (D:/g2g-wpa1-work/phpunit-lock.sh) uses: whoever holds it is the only one running PHPUnit in this tree."""

    def __enter__(self):
        for _ in range(720):
            try:
                os.mkdir(LOCK)
                return self
            except FileExistsError:
                try:
                    if time.time() - os.path.getmtime(LOCK) > 1200:   # a stale lock, as the wrapper treats it
                        os.rmdir(LOCK)
                except OSError:
                    pass
                time.sleep(5)
        raise RuntimeError('could not get the PHPUnit lock in an hour')

    def __exit__(self, *exc):
        try:
            os.rmdir(LOCK)
        except OSError:
            pass


def phpunit(tests, timeout=900):
    started = time.time()
    try:
        done = subprocess.run([PHP, 'vendor/phpunit/phpunit/phpunit', '--colors=never', '--no-progress', *tests], cwd=ROOT, capture_output=True, text=True, timeout=timeout)
        code, out = done.returncode, (done.stdout or '') + (done.stderr or '')
    except subprocess.TimeoutExpired as e:
        code, out = 'timeout', (e.stdout.decode() if isinstance(e.stdout, bytes) else (e.stdout or ''))
    failed = re.findall(r'^\d+\) (\S+::\S+)', out, flags=re.M)
    summary = re.findall(r'^(OK \(.*\)|Tests: .*)$', out, flags=re.M)
    return {'code': code, 'failed': sorted(set(failed)), 'summary': summary[-1] if summary else '', 'seconds': round(time.time() - started, 1), 'broken_php': bool(re.search(r'Parse error|syntax error|Fatal error', out))}


def apply(path, edits):
    original = ORIGINAL[path][0].decode('utf-8')
    text = original
    for old, new in edits:
        n = text.count(old)
        if n != 1:
            return None, 'the text to break was found %d times (needs exactly 1): %r' % (n, old[:90])
        text = text.replace(old, new)
    return text.encode('utf-8'), None


def main():
    wanted = set(sys.argv[1:])
    chosen = [m for m in MUTATIONS if not wanted or m[0] in wanted]
    for _, _, path, _, _ in chosen:
        if path not in ORIGINAL:
            data = read(path)
            ORIGINAL[path] = (data, sha(data))
    results = []
    with Lock():
        base = phpunit(FULL)
        print('BASELINE (no mutation): code=%s  %s  (%ss)' % (base['code'], base['summary'], base['seconds']), flush=True)
        if base['code'] != 0:
            print('The baseline is not green: nothing below would mean anything. Stopping.')
            return 2
    for mid, what, path, edits, tests in chosen:
        data, problem = apply(path, edits)
        if problem:
            results.append({'id': mid, 'what': what, 'file': path, 'verdict': 'INVALID', 'detail': problem})
            print('%-5s INVALID   %s: %s' % (mid, what, problem), flush=True)
            continue
        with Lock():
            try:
                write(path, data)
                first = phpunit(tests)
                verdict, caught_by, seconds = None, first['failed'], first['seconds']
                if first['broken_php'] and not first['failed']:
                    verdict = 'INVALID'
                elif first['code'] != 0:
                    verdict = 'CAUGHT'
                else:
                    second = phpunit(FULL)
                    seconds += second['seconds']
                    if second['broken_php'] and not second['failed']:
                        verdict = 'INVALID'
                    elif second['code'] != 0:
                        verdict, caught_by = 'CAUGHT-BY-FULL-SUITE', second['failed']
                    else:
                        verdict, caught_by = 'SURVIVED', []
            finally:
                write(path, ORIGINAL[path][0])
            back = sha(read(path)) == ORIGINAL[path][1]
        results.append({'id': mid, 'what': what, 'file': path, 'verdict': verdict, 'caught_by': caught_by[:6], 'tests_run': tests, 'seconds': round(seconds, 1), 'restored_identical': back})
        print('%-5s %-20s %-70s %s%s' % (mid, verdict, what[:70], (', '.join(c.split('::')[-1][:48] for c in caught_by[:2])), '' if back else '   !!! FILE NOT RESTORED'), flush=True)

    # the proof that nothing was left behind
    still_changed = [p for p, (d, h) in ORIGINAL.items() if sha(read(p)) != h]
    summary = {v: sum(1 for r in results if r['verdict'] == v) for v in ('CAUGHT', 'CAUGHT-BY-FULL-SUITE', 'SURVIVED', 'INVALID')}
    stamp = datetime.date.today().strftime('%Y%m%d')
    os.makedirs(OUT, exist_ok=True)
    with open(os.path.join(OUT, 'results-%s.json' % stamp), 'w', encoding='utf-8') as f:
        json.dump({'baseline': base, 'summary': summary, 'files_changed_after_run': still_changed, 'results': results}, f, indent=2)
    lines = ['MUTATION PROOF - Workflows and Schedules back end   %s' % datetime.datetime.now().strftime('%Y-%m-%d %H:%M'), 'baseline (no mutation): %s' % base['summary'], '']
    for r in results:
        lines.append('%-5s %-20s %s' % (r['id'], r['verdict'], r['what']))
        if r['verdict'] in ('CAUGHT', 'CAUGHT-BY-FULL-SUITE'):
            lines.append('        by: ' + '; '.join(c.split('::')[-1] for c in r['caught_by'][:3]))
        elif r['verdict'] == 'INVALID':
            lines.append('        ' + r['detail'])
    lines += ['', 'TOTAL: %s' % ', '.join('%s %d' % (k, v) for k, v in summary.items()), 'files still different from before the run: %s' % (still_changed or 'none (every file restored byte for byte)')]
    with open(os.path.join(OUT, 'results-%s.txt' % stamp), 'w', encoding='utf-8') as f:
        f.write('\n'.join(lines) + '\n')
    print('\n' + '\n'.join(lines[-3:]))
    return 0 if not still_changed and summary['SURVIVED'] == 0 and summary['INVALID'] == 0 else 1


if __name__ == '__main__':
    sys.exit(main())
