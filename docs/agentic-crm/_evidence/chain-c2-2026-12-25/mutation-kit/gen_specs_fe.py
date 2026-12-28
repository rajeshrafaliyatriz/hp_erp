import json

R = "C:/Users/MILAN/Downloads/g2gv0"
BK = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/3e74afa1-f290-4cab-8754-5a548eebbe41/scratchpad/c2/mut-fe"
MODAL = "components/domain/task/create-task-modal.tsx"
LIBR = "lib/task/create-repeat.ts"
LIBT = "lib/task/task-template.ts"
BAR = "components/domain/task/task-template-bar.tsx"


def m(name, file, find, replace, expect, count=1):
    return {"name": name, "file": file, "find": find, "replace": replace, "expect": expect, "count": count}


def spec(test, muts):
    return {"repo": R, "test": test, "env": {"TZ": "Asia/Kolkata"}, "backup_dir": BK, "mutations": muts}


REPEAT_ON = "const repeatOn = !isEdit && !datesLocked && repeatMode && repeatBlock === ''"
HAS_PLACE = "hasPlaceOrPeople: Boolean(department || jobRole || assignees.length || observerId),"
BT = "`"

w7 = [
    m("w7-repeat-on-by-interval", MODAL, REPEAT_ON, "const repeatOn = !isEdit && !datesLocked && repeatDays !== '1' && repeatBlock === ''", ["does not let the autofill switch Repeat on", "keeps whether it repeats apart"]),
    m("w7-autofill-switches-repeat-on", MODAL, "      setDueDate(generated.repeat_until_date ?? dueDate)", "      setRepeatMode(true); setDueDate(generated.repeat_until_date ?? dueDate)", ["does not let the autofill switch Repeat on", "keeps whether it repeats apart"]),
    m("w7-create-sends-due-date-when-repeating", LIBR, "? { repeatDays: String(intervalOf(opts.repeatDays)), dueDate: opts.startDate }", "? { repeatDays: String(intervalOf(opts.repeatDays)), dueDate: opts.dueDate }", ["makes each task on its START date", "sends the interval and the START date"]),
    m("w7-create-sends-interval-when-not-repeating", LIBR, ": { repeatDays: '1', dueDate: opts.dueDate }", ": { repeatDays: opts.repeatDays, dueDate: opts.dueDate }", ["does not let the autofill switch Repeat on", "sends one day and the due date"]),
    m("w7-rule-until-wrong", LIBR, "return { frequency: 'daily', interval: intervalOf(opts.repeatDays), until: opts.until }", "return { frequency: 'daily', interval: intervalOf(opts.repeatDays), until: '' }", ["makes each task on its START date", "sends the interval and the START date"]),
    m("w7-rule-interval-ignored", LIBR, "return { frequency: 'daily', interval: intervalOf(opts.repeatDays), until: opts.until }", "return { frequency: 'daily', interval: 1, until: opts.until }", ["makes each task on its START date", "sends the interval and the START date"]),
    m("w7-series-never-made", MODAL, "const series = repeatOn && createdIds.length ? await makeSeries(createdIds, rule) : null", "const series = null", ["makes each task on its START date"]),
    m("w7-retry-recreates-the-tasks", MODAL, "    if (pendingRepeat.current) { await retryRepeat(); return }\n", "", ["keeps the window open when a repeat is refused"]),
    m("w7-retry-tries-all-ids", MODAL, "pendingRepeat.current = { ids: series.failed, rule, message, failure, created: series.created, total: ids.length }", "pendingRepeat.current = { ids, rule, message, failure, created: series.created, total: ids.length }", ["keeps the window open when a repeat is refused"]),
    m("w7-refusal-treated-as-success", MODAL, "    if (series.failed.length) {\n      const failure = repeatFailureSentence(", "    if (false) {\n      const failure = repeatFailureSentence(", ["keeps the window open when a repeat is refused", "tells the screen behind"]),
    m("w7-close-does-not-report-a-refused-repeat", MODAL, "    if (unresolvedRepeat) onCreated?.(" + BT + "${unresolvedRepeat.message} ${unresolvedRepeat.failure}" + BT + ", { linkFailed: true })\n", "", ["tells the screen behind"]),
    m("w7-blocker-ignored", MODAL, REPEAT_ON, "const repeatOn = !isEdit && !datesLocked && repeatMode", ["does not offer Repeat with a project", "keeps whether it repeats apart"]),
    m("w7-select-stays-enabled-when-blocked", MODAL, "            disabled={repeatBlock !== ''}", "            disabled={false}", ["does not offer Repeat with a project"]),
    m("w7-label-always-repeat-until", MODAL, "label={isEdit || !repeatOn ? 'Due date *' : 'Repeat until *'}", "label={isEdit ? 'Due date *' : 'Repeat until *'}", ["makes one task and calls no recurrence", "says \"Repeat until\" while it repeats", "does not let the autofill switch Repeat on"]),
    m("w7-too-short-gate-off", MODAL, "|| !observerId || repeatTooShort) {", "|| !observerId) {", ["asks for a later date"]),
    m("w7-too-short-sentence-off", MODAL, "    else if (v.repeatTooShort) missing.dueDate = REPEAT_TOO_SHORT\n", "", ["asks for a later date"]),
    m("w7-horizon-sentence-off", LIBR, "return opts.beyondHorizon && created > 0 ? " + BT + "${made} The rest are made automatically as their dates come within ${HORIZON_DAYS} days." + BT + " : made", "return made", ["says how many upcoming tasks were made", "says that the rest of a long series follows"]),
    m("w7-repeat-offered-when-editing", MODAL, "      {!isEdit && (\n        <Field label=\"Repeat\" span={4}>", "      {true && (\n        <Field label=\"Repeat\" span={4}>", ["has no Repeat when a task is edited"]),
    m("w7-reset-keeps-repeat", MODAL, "    pendingRepeat.current = null; setRepeatMode(false)", "    pendingRepeat.current = null", ["turns repeating off with the form"]),
    m("w7-replay-note-off", MODAL, "const missed = assignees.length > ids.length ? " + BT + " ${repeatMissedSome(assignees.length, ids.length)}" + BT + " : ''", "const missed = ''", ["says it when a replayed create names only one"]),
    m("w7-no-id-silent", MODAL, "if (series === null) { onCreated?.(" + BT + "${message} ${REPEAT_NO_ID}" + BT + ", { linkFailed: true }); close(); return }", "if (series === null) { onCreated?.(message); close(); return }", ["says so when the server does not name the task"]),
    m("w7-refusal-stops-the-rest", LIBR, "      failed.push(id)\n", "      failed.push(id)\n      break\n", ["does not stop at a refusal"]),
    m("w7-created-not-added-up", LIBR, "created += (await setRule(id, rule)).created", "created += 0", ["gives every task the rule", "makes each task on its START date"]),
    m("w7-interval-not-clamped", LIBR, "Math.min(number, MAX_INTERVAL)", "number", ["reads the interval as a whole number"]),
    m("w7-success-text-counts-tasks", MODAL, "upcomingText(series.created, {", "upcomingText(ids.length, {", ["makes each task on its START date", "says that the rest of a long series follows"]),
    m("w7-create-ignores-the-fields-rule", MODAL, "const send = createFields({ repeatOn, repeatDays, startDate, dueDate })", "const send = { repeatDays, dueDate }", ["makes one task and calls no recurrence", "does not let the autofill switch Repeat on", "makes each task on its START date"]),
]

w9 = [
    m("w9-apply-writes-assignees", MODAL, "    setTitleSource('custom'); setSelectedTaskId(''); setTaskSearch(''); setTaskDropdownOpen(false)", "    setTitleSource('custom'); setSelectedTaskId(''); setTaskSearch(''); setTaskDropdownOpen(false); setAssignees([])", ["never changes who the task is for"]),
    m("w9-place-guard-off", MODAL, HAS_PLACE, "hasPlaceOrPeople: false,", ["never changes who the task is for", "leaves the observer alone"]),
    m("w9-place-guard-forgets-the-observer", MODAL, HAS_PLACE, "hasPlaceOrPeople: Boolean(department || jobRole || assignees.length),", ["leaves the observer alone"]),
    m("w9-payload-carries-the-word-not-the-key", MODAL, "    title, description, priority, kra, kpa, observation, departmentId, jobRoleId: jobRole,", "    title, description, priority: (priorityChoiceList.find((choice) => choice.name === priority)?.label ?? priority), kra, kpa, observation, departmentId, jobRoleId: jobRole,", ["saves what is on the form as a template"]),
    {"name": "w9-payload-carries-a-person", "file": MODAL, "edits": [
        {"find": "  const templatePayload = (): TemplatePayload => buildTemplatePayload({", "replace": "  const templatePayload = (): TemplatePayload => ({ ...({ assignee_ids: assignees } as object), ...buildTemplatePayload({"},
        {"find": "    repeatDays: repeatOn ? intervalOf(repeatDays) : null, dueDate, today: new Date(),\n  })", "replace": "    repeatDays: repeatOn ? intervalOf(repeatDays) : null, dueDate, today: new Date(),\n  }) } as TemplatePayload)"}],
     "expect": ["saves what is on the form as a template"]},
    m("w9-delete-offered-to-everybody", BAR, "{canDelete && picked && !confirming && (", "{picked && !confirming && (", ["does not offer Delete to somebody the server says may not", "shows the delete control on the server's word"]),
    m("w9-delete-without-asking", BAR, "onClick={() => setConfirming(true)}", "onClick={() => void remove()}", ["offers Delete only when the server says the viewer may"]),
    m("w9-delete-offered-on-a-guess", BAR, "setCanDelete(response.data?.can_delete === true)", "setCanDelete(true)", ["does not offer Delete to somebody the server says may not", "shows the delete control on the server's word"]),
    m("w9-bar-offered-when-editing", MODAL, "      {!isEdit && (\n        <TaskTemplateBar", "      {true && (\n        <TaskTemplateBar", ["is part of a new assignment only", "shows the bar on a new assignment only"]),
    m("w9-name-not-asked-for", BAR, "const problem = templateNameProblem(name)", "const problem = ''", ["does not offer Save as template until the form has a title"]),
    m("w9-save-offered-without-a-title", BAR, "disabled={!hasTitle || busy !== null}", "disabled={busy !== null}", ["does not offer Save as template until the form has a title"]),
    m("w9-unoffered-priority-forced-in", LIBT, "if (form.priorityKeys.includes(payload.priority)) fill.priority = payload.priority", "if (true) fill.priority = payload.priority", ["keeps the priority the form has when the template's is no longer offered", "keeps the priority it has, and says so"]),
    m("w9-due-date-off-by-one", LIBT, "fill.dueDate = dayAfterToday(payload.due_in_days, form.today)", "fill.dueDate = dayAfterToday(payload.due_in_days + 1, form.today)", ["fills the task's own fields and has no field for a person", "fills in the fields of the task from a template"]),
    m("w9-repeat-forced-on-while-blocked", LIBT, "    if (form.repeatBlocker) notes.push(repeatLeftOffNote(form.repeatBlocker))\n    else fill.repeatDays = payload.repeat_days", "    if (form.repeatBlocker) notes.push(repeatLeftOffNote(form.repeatBlocker))\n    fill.repeatDays = payload.repeat_days", ["does not turn Repeat on where the form cannot repeat"]),
    m("w9-any-version-read", LIBT, "if (stored.v !== 1) return null", "if (false) return null", ["reads a saved payload safely"]),
    m("w9-role-not-awaited-so-the-title-is-lost", MODAL, "      if (spot.jobRoleId) await chooseJobRole(spot.jobRoleId)", "      if (spot.jobRoleId) void chooseJobRole(spot.jobRoleId)", ["takes the department and job role of the template only while the form has none"]),
    m("w9-list-not-read-after-save", BAR, "      setMessage('Template saved.')\n      await load()", "      setMessage('Template saved.')", ["saves what is on the form as a template"]),
    m("w9-list-not-read-after-delete", BAR, "      setMessage('Template deleted.')\n      await load()", "      setMessage('Template deleted.')", ["offers Delete only when the server says the viewer may"]),
    m("w9-templates-not-read-on-open", BAR, "queueMicrotask(() => { if (active) void load() })", "queueMicrotask(() => { if (active) void 0 })", ["reads the templates when the form opens"]),
    m("w9-place-not-found-by-job-role", LIBT, "  if (place.jobRoleId) {\n    for (const [departmentName, roles] of Object.entries(directory)) {", "  if (false) {\n    for (const [departmentName, roles] of Object.entries(directory)) {", ["finds the department and job role in the directory"]),
    m("w9-name-length-unchecked", LIBT, "  if (text.length > 191) return 'The name can have at most 191 characters.'\n", "", ["asks for a name"]),
]

pins_guards = [
    m("w9-apply-writes-assignees", MODAL, "    setTitleSource('custom'); setSelectedTaskId(''); setTaskSearch(''); setTaskDropdownOpen(false)", "    setTitleSource('custom'); setSelectedTaskId(''); setTaskSearch(''); setTaskDropdownOpen(false); setAssignees([])", ["applying a template writes the task's own fields and never a person"]),
    m("w9-place-guard-forgets-the-observer", MODAL, HAS_PLACE, "hasPlaceOrPeople: Boolean(department || jobRole || assignees.length),", ["applying a template writes the task's own fields and never a person"]),
    m("w9-place-applied-without-the-rule", MODAL, "const spot = fill.place ? resolvePlace(fill.place, directory) : null", "const spot = resolvePlace({ departmentId: payload.department_id ?? '', jobRoleId: payload.job_role_id ?? '' }, directory)", ["applying a template writes the task's own fields and never a person"]),
]

pins_sla = [
    m("w9-template-priority-set-directly", MODAL, "    if (fill.priority) pickPriority(fill.priority)", "    if (fill.priority) setPriority(fill.priority)", ["picks the priority of a template as any other pick"]),
]

pins_priority = [
    m("w7-create-call-ignores-the-repeat-fields", MODAL, "        priority, repeatDays: send.repeatDays, dueDate: send.dueDate,", "        priority, repeatDays, dueDate,", ["reads and sends keys only"]),
    m("w9-template-reads-a-label", MODAL, "    title, description, priority, kra, kpa, observation, departmentId, jobRoleId: jobRole,", "    title, description, priority: (priorityChoiceList.find((choice) => choice.name === priority)?.label ?? priority), kra, kpa, observation, departmentId, jobRoleId: jobRole,", ["reads and sends keys only"]),
]

json.dump(spec("lib/task/create-task-repeat.test.tsx", w7), open("spec-w7-fe.json", "w", encoding="utf-8"), indent=1)
json.dump(spec("lib/task/task-templates.test.tsx", w9), open("spec-w9-fe.json", "w", encoding="utf-8"), indent=1)
json.dump(spec("lib/task/edit-form-guards.test.ts", pins_guards), open("spec-w9-pin-guards.json", "w", encoding="utf-8"), indent=1)
json.dump(spec("lib/task/sla-default-screen.test.tsx", pins_sla), open("spec-w9-pin-sla.json", "w", encoding="utf-8"), indent=1)
json.dump(spec("lib/task/priority-screens.test.tsx", pins_priority), open("spec-w7-pin-priority.json", "w", encoding="utf-8"), indent=1)
print(len(w7), len(w9), len(pins_guards), len(pins_sla), len(pins_priority))
