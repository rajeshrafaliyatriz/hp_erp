"""
Self-mutation check for track B1. Runs ONLY in the sandbox mirror D:\\dev\\sp-scratch\\B1\\mirror (a copy of the files, node_modules junctioned), never in the repo.

For each mutation: apply one small change to one source file in the mirror, run the tests that are meant to guard it, record KILLED (a test failed) or SURVIVED (all passed, the tests
cannot see this change), and restore the file byte for byte. A mutation whose text is not found, or whose run crashes without a test summary, is reported as INVALID so it is not
counted as a kill.
"""
import json
import os
import shutil
import subprocess
import sys
import time

REPO = r"C:\Users\MILAN\Downloads\g2gv0"
OUT = sys.argv[1] if len(sys.argv) > 1 else r"D:\dev\sp-scratch\B1\mutation-results.json"
ONLY = sys.argv[2].split(",") if len(sys.argv) > 2 and sys.argv[2] else None
MIRROR = sys.argv[3] if len(sys.argv) > 3 else r"D:\dev\sp-scratch\B1\mirror"

# 1) the mirror is the repo's current files
SYNC = [
    "lib/gantt", "types/support-projects.ts", "services/support-projects", "services/task/index.ts",
]
for item in SYNC:
    src = os.path.join(REPO, item)
    dst = os.path.join(MIRROR, item)
    if os.path.isdir(src):
        for name in os.listdir(src):
            shutil.copyfile(os.path.join(src, name), os.path.join(dst, name)) if os.path.isfile(os.path.join(src, name)) else None
    else:
        shutil.copyfile(src, dst)

T_DATES = ["lib/gantt/dates.test.ts", "lib/gantt/scale.test.ts"]
T_SCALE = ["lib/gantt/scale.test.ts"]
T_MODEL = ["lib/gantt/model.test.ts"]
T_LAYOUT = ["lib/gantt/layout.test.ts"]
T_DEPS = ["lib/gantt/deps.test.ts"]
T_INTENTS = ["lib/gantt/intents.test.ts", "lib/gantt/keyboard.test.ts"]
T_PENDING = ["lib/gantt/pending.test.ts"]
T_KEYS = ["lib/gantt/keyboard.test.ts"]
T_CLIENT = ["lib/gantt/client.test.ts"]

M = []  # (id, file, old, new, tests)


def m(file, label, old, new, tests):
    M.append((f"{os.path.basename(file)}: {label}", file, old, new, tests))


# ---- dates.ts
D = "lib/gantt/dates.ts"
m(D, "epoch offset", "era * 146097 + dayOfEra - 719468", "era * 146097 + dayOfEra - 719469", T_DATES)
m(D, "weekday of the epoch", "(((value + 4) % 7) + 7) % 7", "(((value + 3) % 7) + 7) % 7", T_DATES)
m(D, "last day of the month allowed", "return day >= 1 && day <= daysInMonth(year, month)", "return day >= 1 && day < daysInMonth(year, month)", T_DATES)
m(D, "leap rule", "return (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0", "return year % 4 === 0", T_DATES)
m(D, "strict end of text", "const DAY_TEXT = /^(\\d{4})-(\\d{2})-(\\d{2})$/", "const DAY_TEXT = /^(\\d{4})-(\\d{2})-(\\d{2})/", T_DATES)
m(D, "wall-clock day read through UTC", "return daysFromCivil(date.getFullYear(), date.getMonth() + 1, date.getDate())", "return daysFromCivil(date.getUTCFullYear(), date.getUTCMonth() + 1, date.getUTCDate())", T_DATES)
m(D, "week start modulo", "return value - ((weekday(value) - start + 7) % 7)", "return value - ((weekday(value) - start) % 7)", T_DATES)
m(D, "span inside a month", "if (a.month === b.month) return `${a.day} to ${withYear ? formatLong(last) : formatShort(last)}`", "if (a.month === b.month) return `${a.day} to ${a.day}`", T_DATES)
m(D, "whole number of days", "requireWhole(delta, 'delta')\n  return value + delta", "return value + delta", T_DATES)
m(D, "ISO Sunday", "if (value === 7) return SUNDAY", "if (value === 7) return 7", T_DATES)
m(D, "weekend test", "return weekendDays.includes(weekday(value))", "return !weekendDays.includes(weekday(value))", T_DATES)
m(D, "next month across the year", "return month === 12 ? daysFromCivil(year + 1, 1, 1) : daysFromCivil(year, month + 1, 1)", "return month === 12 ? daysFromCivil(year, 1, 1) : daysFromCivil(year, month + 1, 1)", T_DATES)
m(D, "minimum year", "export const MIN_YEAR = 1000", "export const MIN_YEAR = 100", T_DATES)
m(D, "Date for a day built in local time", "return new Date(year, month - 1, day)", "return new Date(Date.UTC(year, month - 1, day))", T_DATES)
m(D, "words through a local zone", "const WORDS = new Intl.DateTimeFormat('en-US', { timeZone: 'UTC',", "const WORDS = new Intl.DateTimeFormat('en-US', {", T_DATES)

# ---- scale.ts
S = "lib/gantt/scale.ts"
m(S, "inclusive end day in a span", "width: (last - first + 1) * timeline.pxPerDay", "width: (last - first) * timeline.pxPerDay", T_SCALE + T_LAYOUT)
m(S, "float guard in xToDay", "return timeline.startDay + Math.floor(x / timeline.pxPerDay + EPSILON)", "return timeline.startDay + Math.floor(x / timeline.pxPerDay)", T_SCALE)
m(S, "negative zero", "return dx < 0 && days !== 0 ? -days : days", "return dx < 0 ? -days : days", T_SCALE)
m(S, "half rounding", "const days = Math.round(Math.abs(dx) / timeline.pxPerDay + EPSILON)", "const days = Math.round(Math.abs(dx) / timeline.pxPerDay)", T_SCALE)
m(S, "left edge of a day", "return (day - timeline.startDay) * timeline.pxPerDay", "return (day - timeline.startDay + 1) * timeline.pxPerDay", T_SCALE + T_LAYOUT)
m(S, "centre of a day", "return dayToX(timeline, day) + timeline.pxPerDay / 2", "return dayToX(timeline, day) + timeline.pxPerDay / 3", T_SCALE + T_LAYOUT)
m(S, "week start of the week header", "floor: (day) => startOfWeek(day, weekStart),", "floor: (day) => startOfWeek(day, 0),", T_SCALE)
m(S, "last weekend band closed", "for (let day = timeline.startDay; day <= timeline.endDay + 1; day++) {", "for (let day = timeline.startDay; day <= timeline.endDay; day++) {", T_SCALE)
m(S, "fit rounds down", "const exact = Math.floor((viewportWidth / dayCount) * 100) / 100", "const exact = Math.round((viewportWidth / dayCount) * 100) / 100", T_SCALE)
m(S, "scale boundary", "if (pxPerDay < 10) return 'month'", "if (pxPerDay <= 10) return 'month'", T_SCALE)
m(S, "range includes today", "? { startDay: Math.min(input.extent.startDay, input.today) - before, endDay: Math.max(input.extent.endDay, input.today) + after }", "? { startDay: input.extent.startDay - before, endDay: input.extent.endDay + after }", T_SCALE)
m(S, "week aligned end", "endDay: startOfWeek(range.endDay, weekStart) + 6", "endDay: startOfWeek(range.endDay, weekStart) + 7", T_SCALE)
m(S, "today cell test", "options.today >= startDay && options.today <= endDay", "options.today >= startDay && options.today < endDay", T_SCALE)
m(S, "visible window right edge", "const lastPixel = Math.max(0, scrollLeft + viewportWidth - 1e-6)", "const lastPixel = Math.max(0, scrollLeft + viewportWidth)", T_SCALE)
m(S, "dateToX checks its input", "if (day === null || !Number.isInteger(day)) throw new RangeError(`Not a day: ${JSON.stringify(date)}`)", "if (day === null) throw new RangeError(`Not a day`)", T_SCALE)
m(S, "xToDate is the column of x", "return formatDay(xToDay(timeline, x))", "return formatDay(xToDay(timeline, x) + 1)", T_SCALE)
m(S, "header cell clipping", "const startDay = Math.max(cursor, timeline.startDay)", "const startDay = cursor", T_SCALE)

# ---- model.ts
O = "lib/gantt/model.ts"
m(O, "id zero", "if (typeof value === 'number' && Number.isSafeInteger(value) && value >= 0) return String(value)", "if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) return String(value)", T_MODEL)
m(O, "break a parent loop", "first.parentKey = null\n        problems.push({ code: 'parent-cycle', rowKey: first.key, message: `${first.key} is inside a loop", "void first\n        problems.push({ code: 'parent-cycle', rowKey: first.key, message: `${first.key} is inside a loop", T_MODEL)
m(O, "completed in any case", "return typeof status === 'string' && status.trim().toUpperCase() === 'COMPLETED'", "return typeof status === 'string' && status.trim() === 'COMPLETED'", T_MODEL + T_LAYOUT)
m(O, "a permission must be exactly true", "return value === true || value === 1 || value === '1'", "return Boolean(value)", T_MODEL)
m(O, "a repeated group is dropped", "if (isGroup(row)) {\n        problems.push({ code: 'row-duplicate'", "if (true) {\n        problems.push({ code: 'row-duplicate'", T_MODEL)
m(O, "ambiguous parent", "if (matches.length === 1) candidate = matches[0]", "if (matches.length >= 1) candidate = matches[0]", T_MODEL)
m(O, "unknown edge state", "const state: GanttEdgeState = entry.state === 'ok' || entry.state === 'violated' || entry.state === 'incomplete' ? entry.state : 'incomplete'", "const state: GanttEdgeState = entry.state === 'ok' || entry.state === 'violated' || entry.state === 'incomplete' ? entry.state : 'ok'", T_MODEL)
m(O, "deny by default", "let can = { move: false, edit: false, link: false }", "let can = { move: true, edit: false, link: false }", T_MODEL)
m(O, "progress upper bound", "return Math.min(100, Math.max(0, raw))", "return Math.max(0, raw)", T_MODEL)
m(O, "finished task is not moved", "if (isCompleted(task.status)) return { canMove: false, reason: 'This task is completed.", "if (false) return { canMove: false, reason: 'This task is completed.", T_MODEL + T_LAYOUT + T_INTENTS)
m(O, "tray leaves out finished tasks", "return task !== null && task.due === null && !isCompleted(task.status)", "return task !== null && task.due === null", T_MODEL)
m(O, "ongoing is dropped", "if (task.source?.kind === 'ongoing') {\n        problems.push({ code: 'row-ongoing', rowKey: key,", "if (false) {\n        problems.push({ code: 'row-ongoing', rowKey: key,", T_MODEL)
m(O, "source link", "const url = safeInternalHref(raw.url)", "const url = typeof raw.url === 'string' ? raw.url : null", T_MODEL)
m(O, "date strictness", "if (parseDay(value) !== null) return value as DayString", "if (typeof value === 'string' && value.length >= 10) return value.slice(0, 10) as DayString", T_MODEL)
m(O, "a task filed twice keeps both rows", "row = { ...row, key: `${baseKey}#${count}` }", "return", T_MODEL)
m(O, "order then feed position", "return left.order - right.order || left.index - right.index", "return left.order - right.order", T_MODEL)
m(O, "ISO weekday list", "const parsed = normalizeWeekdays(meta.weekend_days)", "const parsed = Array.isArray(meta.weekend_days) ? (meta.weekend_days as number[]) : null", T_MODEL)

# ---- layout.ts
L = "lib/gantt/layout.ts"
m(L, "handles need 36 px", "const hasHandles = movable && width >= MIN_BAR_FOR_HANDLES", "const hasHandles = movable && width > MIN_BAR_FOR_HANDLES", T_LAYOUT)
m(L, "hit area at least 24", "const hitWidth = Math.max(width, HIT_SIZE)", "const hitWidth = width", T_LAYOUT)
m(L, "vertical centre of a marker", "const centerY = top + rowHeight / 2\n  return {", "const centerY = top + rowHeight / 3\n  return {", T_LAYOUT)
m(L, "overdue is the last day before today", "return span !== null && span.end < today", "return span !== null && span.end <= today", T_LAYOUT)
m(L, "on hold is never late", "if (isCompleted(status) || status.trim().toUpperCase() === 'ON HOLD') return false", "if (isCompleted(status)) return false", T_LAYOUT)
m(L, "outside the window start", "(win.start !== null && span.start < win.start)", "(win.start !== null && span.start <= win.start)", T_LAYOUT)
m(L, "tray leaves when dated", "if (result.fromOverlay && result.window.due !== null) continue", "if (false) continue", T_LAYOUT)
m(L, "a folded group hides its rows", "if (collapsed.has(key)) return\n    for (const child", "for (const child", T_LAYOUT)
m(L, "union of spans", "return { start: Math.min(a.start, b.start), end: Math.max(a.end, b.end) }", "return { start: Math.max(a.start, b.start), end: Math.max(a.end, b.end) }", T_LAYOUT)
m(L, "also in skips its own project", "if (ownProject && ownProject.id === projectId) continue", "if (ownProject && ownProject.id !== projectId) continue", T_LAYOUT)
m(L, "days late", "const late = due === null ? 0 : diffDays(due, today)", "const late = due === null ? 0 : diffDays(today, due)", T_LAYOUT)
m(L, "inverted test", "inverted = raw.start !== null && raw.due !== null && raw.start > raw.due", "inverted = raw.start !== null && raw.due !== null && raw.start >= raw.due", T_LAYOUT)
m(L, "row above the top", "if (!Number.isFinite(y) || y < 0) return null", "if (!Number.isFinite(y) || y <= 0) return null", T_LAYOUT)
m(L, "add-start only when movable", "addStart: moves.canMove ? {", "addStart: true ? {", T_LAYOUT)
m(L, "group window needs both ends", "groupWindow.start !== null && groupWindow.due !== null ? {", "groupWindow.start !== null || groupWindow.due !== null ? {", T_LAYOUT)
m(L, "bar y centre", "const barY = top + (rowHeight - BAR_HEIGHT) / 2\n  const hitWidth", "const barY = top + (rowHeight - BAR_HEIGHT)\n  const hitWidth", T_LAYOUT)
m(L, "overlay recomputes overdue", "overdue: task ? (fromOverlay ? isOverdueOn(task.status, shown as DateWindow, today) : task.overdue) : false,", "overdue: task ? task.overdue : false,", T_LAYOUT)
m(L, "extent is work only", "for (const top of feed.children.get(null) ?? []) extent = union(extent, spanUnder(top))", "for (const top of feed.children.get(null) ?? []) extent = union(extent, spanUnder(top) ?? null); extent = extent ?? null; void 0", T_LAYOUT)

# ---- deps.ts
P = "lib/gantt/deps.ts"
m(P, "the day after, for finish to start", "return anchor + lagDays + (type === 'FS' ? 1 : 0)", "return anchor + lagDays + (type === 'FS' ? 0 : 0)", T_DEPS)
m(P, "violated is strictly earlier", "if (implied !== null && target !== null) return { state: target < implied ? 'violated' : 'ok', implied }", "if (implied !== null && target !== null) return { state: target <= implied ? 'violated' : 'ok', implied }", T_DEPS)
m(P, "due-only rule is strictly before", "if (predecessorDue !== null && successorDue !== null && successorDue < predecessorDue)", "if (predecessorDue !== null && successorDue !== null && successorDue <= predecessorDue)", T_DEPS)
m(P, "anchor of each type", "return type === 'FS' || type === 'FF' ? 'due' : 'start'", "return type === 'FS' || type === 'SS' ? 'due' : 'start'", T_DEPS)
m(P, "target of each type", "return type === 'FS' || type === 'SS' ? 'start' : 'due'", "return type === 'FS' || type === 'FF' ? 'start' : 'due'", T_DEPS)
m(P, "leaving side", "const out = edge.type === 'FS' || edge.type === 'FF' ? 1 : -1", "const out = edge.type === 'FS' || edge.type === 'FF' ? -1 : 1", T_DEPS)
m(P, "entering side", "const into = edge.type === 'FS' || edge.type === 'SS' ? 1 : -1", "const into = edge.type === 'FS' || edge.type === 'SS' ? -1 : 1", T_DEPS)
m(P, "room for the Z", "if (lo <= hi) {", "if (lo < hi) {", T_DEPS)
m(P, "gap below or above", "const channel = below ? a.y + rowHeight / 2 : a.y - rowHeight / 2", "const channel = below ? a.y - rowHeight / 2 : a.y + rowHeight / 2", T_DEPS)
m(P, "stub length", "export const ROUTE_STUB = 10", "export const ROUTE_STUB = 8", T_DEPS)
m(P, "how far later", "return governed === null ? 0 : Math.max(0, diffDays(governed, implied))", "return governed === null ? 0 : Math.max(0, diffDays(implied, governed))", T_DEPS)
m(P, "a task that may not move is blocked", "if (strongest > 0 && !canMove) stuck.add(taskId)", "if (false) stuck.add(taskId)", T_DEPS)
m(P, "loops are found", "for (let pass = 0; pass <= reach.length && !settled; pass++) {", "for (let pass = 0; pass < 1 && !settled; pass++) {", T_DEPS)
m(P, "the batch gives the start only when there is one", "if (move.from.start !== null && move.to.start !== null) body.planned_start_date = move.to.start", "if (move.to.start !== null) body.planned_start_date = move.to.start", T_DEPS)
m(P, "the sign of a lag", "${edge.lagDays > 0 ? '+' : '-'}", "${edge.lagDays > 0 ? '-' : '+'}", T_DEPS)
m(P, "repeated points are dropped", "if (last && last.x === point.x && last.y === point.y) continue", "if (false) continue", T_DEPS)
m(P, "an end that moved is judged again", "const moved = options.shown?.has(edge.predecessorTaskId) || options.shown?.has(edge.successorTaskId)", "const moved = options.shown?.has(edge.predecessorTaskId) && options.shown?.has(edge.successorTaskId)", T_DEPS)
m(P, "the feed is believed when nothing moved", "} else if (untouched && edge.state !== 'violated') {\n      return 0\n    } else {", "} else {", T_DEPS)
m(P, "only violated edges ask for a move", "if (state !== 'violated' || implied === null) return 0", "if (implied === null) return 0", T_DEPS)

# ---- intents.ts
I = "lib/gantt/intents.ts"
m(I, "the start rides along with a due date", "if (write.due_date !== undefined && target.start !== null) write.planned_start_date = target.start", "void 0", T_INTENTS)
m(I, "start clamp", "return Math.min(start, due)", "return Math.max(start, due)", T_INTENTS)
m(I, "due clamp", "return Math.max(due, start)", "return Math.min(due, start)", T_INTENTS)
m(I, "no change is no request", "if (target.start === from.start && target.due === from.due) return refuse('unchanged', 'The dates are the same.')", "if (target.start === from.start || target.due === from.due) return refuse('unchanged', 'The dates are the same.')", T_INTENTS)
m(I, "via gantt", "via: 'gantt' }", "via: 'calendar' }", T_INTENTS + T_PENDING + T_DEPS)
m(I, "expected is a copy", "expected: { planned_start_date: expected.planned_start_date, due_date: expected.due_date }", "expected", T_INTENTS)
m(I, "inverted dates cannot be dragged", "if (start !== null && start > due) return refuse('inverted', INVERTED)\n      return plan(task, intent, from, start === null ? null : start + intent.deltaDays", "return plan(task, intent, from, start === null ? null : start + intent.deltaDays", T_INTENTS)
m(I, "a drop before the start", "if (start !== null && intent.day < start) {", "if (start !== null && intent.day < start - 1) {", T_INTENTS)
m(I, "refusal code of a finished task", "const code: RefusalCode = isCompleted(task.status) ? 'completed' : task.lock ? 'locked' : 'no-permission'", "const code: RefusalCode = task.lock ? 'locked' : isCompleted(task.status) ? 'completed' : 'no-permission'", T_INTENTS)
m(I, "a marker has no start to shorten", "if (intent.deltaDays > 0) return refuse('unchanged', 'The dates are the same.')\n        return plan(task, intent, from, due + intent.deltaDays, due, false)", "return plan(task, intent, from, due + intent.deltaDays, due, false)", T_INTENTS)
m(I, "typed dates are refused", "if (nextStart !== null && nextDue !== null && nextStart > nextDue) return refuse('after-due', START_AFTER_DUE)", "void 0", T_INTENTS)
m(I, "the permission check", "if (!can.canMove) return refusalFor(task, can.reason)", "void can", T_INTENTS)
m(I, "an end resize is clamped", "const settled = start === null ? wanted : clampDue(wanted, start)", "const settled = wanted", T_INTENTS)
m(I, "a start resize is clamped", "const settled = clampStart(wanted, due)\n      return plan(task, intent, from, settled, due, settled !== wanted)", "const settled = wanted\n      return plan(task, intent, from, settled, due, settled !== wanted)", T_INTENTS)
m(I, "range check", "if (!Number.isInteger(day)) return false", "if (false) return false", T_INTENTS)

# ---- pending.ts
Q = "lib/gantt/pending.ts"
m(Q, "a list asked before the answer", "if (action.issuedAt < held.clock) continue", "void 0", T_PENDING)
m(Q, "stale reads are bounded", "export const MAX_STALE_REFETCHES = 2", "export const MAX_STALE_REFETCHES = 3", T_PENDING)
m(Q, "a conflict takes no move", "if (entry?.phase === 'conflict') return IGNORE(state)\n      const seq = state.clock + 1", "const seq = state.clock + 1", T_PENDING)
m(Q, "a second move is queued", "if (entry?.phase === 'inflight') {\n        const queued: QueuedMove", "if (false) {\n        const queued: QueuedMove", T_PENDING)
m(Q, "an answer for the request in flight", "if (entry?.phase !== 'inflight' || entry.request.seq !== action.seq) return IGNORE(state)\n      const clock = state.clock + 1", "if (entry?.phase !== 'inflight') return IGNORE(state)\n      const clock = state.clock + 1", T_PENDING)
m(Q, "a queued move equal to the answer", "if (queued && !same(queued.target, action.schedule)) {", "if (queued) {", T_PENDING)
m(Q, "retry keeps the newest intent", "const retry: PendingRequest = queued\n        ? {", "const retry: PendingRequest = false\n        ? {", T_PENDING)
m(Q, "the bar shows the newest intent", "shown.set(taskId, entry.queued ? entry.queued.target : entry.request.target)", "shown.set(taskId, entry.request.target)", T_PENDING)
m(Q, "use mine against theirs", "expected: expectedOf(entry.current), target: entry.mine.target }", "expected: expectedOf(entry.base), target: entry.mine.target }", T_PENDING)
m(Q, "the queued move goes against the answer", "expected: expectedOf(action.schedule), target: queued.target }", "expected: entry.request.expected, target: queued.target }", T_PENDING)
m(Q, "the next move expects the acknowledged dates", "if (entry?.phase === 'settled') return expectedOf(entry.dates)", "void 0", T_PENDING)
m(Q, "no move while a conflict waits", "return state.entries[taskId]?.phase !== 'conflict'", "return state.entries[taskId]?.phase === 'conflict'", T_PENDING)
m(Q, "the old dates again are a stale read", "else if (same(seen, held.stale) && held.ignored < MAX_STALE_REFETCHES)", "else if (false)", T_PENDING)
m(Q, "what a stale read is compared with", "stale: windowOfExpected(entry.request.expected), clock, ignored: 0 }", "stale: action.schedule, clock, ignored: 0 }", T_PENDING)
m(Q, "a conflict shows their dates", "else if (entry.phase === 'conflict') shown.set(taskId, entry.current)", "else if (entry.phase === 'conflict') shown.set(taskId, entry.mine.target)", T_PENDING)
m(Q, "a failure shows nothing", "else if (entry.phase === 'settled') shown.set(taskId, entry.dates)", "else if (entry.phase === 'settled' || entry.phase === 'failed') shown.set(taskId, entry.phase === 'failed' ? entry.retry.target : entry.dates)", T_PENDING)
m(Q, "the body is built by the one rule", "return scheduleBody(request.write, request.expected)", "return { ...request.write, via: 'gantt' }", T_PENDING)

# ---- keyboard.ts
K = "lib/gantt/keyboard.ts"
m(K, "a plain arrow moves", "if (!shift && !alt) return { type: 'intent', intent: { kind: 'move', deltaDays } }", "if (!shift) return { type: 'intent', intent: { kind: 'move', deltaDays } }", T_KEYS)
m(K, "alt and shift resize the start", "if (shift && alt) return { type: 'intent', intent: { kind: 'resize-start', deltaDays } }", "if (shift || alt) return { type: 'intent', intent: { kind: 'resize-start', deltaDays } }", T_KEYS)
m(K, "control belongs to the browser", "if (control) return NONE\n\n  switch (event.key) {", "switch (event.key) {", T_KEYS)
m(K, "left is earlier", "const deltaDays = event.key === 'ArrowLeft' ? -1 : 1", "const deltaDays = event.key === 'ArrowLeft' ? 1 : -1", T_KEYS)
m(K, "Enter with a modifier", "return !shift && !alt ? { type: 'open-popover' } : NONE", "return { type: 'open-popover' }", T_KEYS)
m(K, "right opens a collapsed group", "if (context.hasChildren && !context.expanded) return { type: 'expand', row: focus.row }", "if (context.hasChildren) return { type: 'expand', row: focus.row }", T_KEYS)
m(K, "left closes an open group", "return context.hasChildren && context.expanded ? { type: 'collapse', row: focus.row } : { type: 'none' }", "return context.hasChildren ? { type: 'collapse', row: focus.row } : { type: 'none' }", T_KEYS)
m(K, "control home keeps the column", "if (control || focus.cell === null) return at(0)", "if (focus.cell === null) return at(0)", T_KEYS)
m(K, "a page stops at the last row", "return control ? { type: 'none' } : at(Math.min(last, focus.row + page))", "return control ? { type: 'none' } : at(focus.row + page)", T_KEYS)
m(K, "one stop in the tab order", "return current.row === row && current.cell === cell ? 0 : -1", "return current.row === row ? 0 : -1", T_KEYS)
m(K, "could not save", "return lead(`Could not save: ${sentence(outcome.message)}", "return lead(`Failed: ${sentence(outcome.message)}", T_KEYS)
m(K, "stopped at one day", "const shortest = plan.clamped && target.start !== null && target.start === target.due", "const shortest = target.start !== null && target.start === target.due", T_KEYS)
m(K, "shift in the tree", "if (event.altKey === true || event.metaKey === true || event.shiftKey === true) return { type: 'none' }", "if (event.altKey === true || event.metaKey === true) return { type: 'none' }", T_KEYS)
m(K, "no wrap at the last row", "return control ? { type: 'none' } : at(Math.min(last, focus.row + 1))", "return control ? { type: 'none' } : at((focus.row + 1) % context.rowCount)", T_KEYS)
m(K, "unchanged says nothing", "return outcome.code === 'unchanged' ? null : lead(outcome.message)", "return lead(outcome.message)", T_KEYS)

# ---- feed-query.ts / services (client)
F = "lib/gantt/feed-query.ts"
m(F, "one project", "if (projects.length === 1) query.project_id = projects[0]", "if (projects.length >= 1) query.project_id = projects[0]", T_CLIENT)
m(F, "include children", "query.include_children = '1'", "query.include_children = 'true'", T_CLIENT)
m(F, "from after to", "(parseDay(params.from) as number) > (parseDay(params.to) as number)", "false", T_CLIENT)
m(F, "include order", "const INCLUDE_ORDER: readonly GanttInclude[] = ['tickets', 'milestones', 'dependencies']", "const INCLUDE_ORDER: readonly GanttInclude[] = ['dependencies', 'milestones', 'tickets']", T_CLIENT)
m(F, "statuses are trimmed", ".map((status) => status.trim())", ".map((status) => status)", T_CLIENT)
m(F, "a department only by id", "const department = ids([params.departmentId], 'A department id')[0]", "const department = String(params.departmentId)", T_CLIENT)

SC = "services/support-projects/schedule.ts"
m(SC, "the 409 code", "answer.code === 'schedule_changed' && ", "", T_CLIENT)
m(SC, "bearer header", "...(context.token ? { Authorization: `Bearer ${context.token}` } : {}),", "", T_CLIENT)
m(SC, "a 5xx is a failure", "if (status >= 400 && status < 500) {\n    return { kind: 'refused', status, message: message ?? `The server refused the change", "if (status >= 400) {\n    return { kind: 'refused', status, message: message ?? `The server refused the change", T_CLIENT)
m(SC, "a batch result that says no", "if (!isRecord(result) || result.ok === false) {", "if (!isRecord(result)) {", T_CLIENT)
m(SC, "edges only when asked", "const payload: ScheduleBody = options.includeDependencies ? { ...body, include: 'dependencies' } : body", "const payload: ScheduleBody = body", T_CLIENT)
m(SC, "the three keys in the body", "body: JSON.stringify({ ...payload, token: context.token, sub_institute_id: context.subInstituteId, syear: context.syear }),", "body: JSON.stringify({ ...payload, token: context.token }),", T_CLIENT)
m(SC, "an unreadable 200", "if (!parsed) return { kind: 'failed', status, message: 'The server saved the change but its answer could not be read. Reload to see the dates.' }", "if (!parsed) return { kind: 'saved', message: 'ok', window: { start: null, due: null }, schedule: {} as ScheduleResource, dependencies: null }", T_CLIENT)

SP = "services/support-projects/index.ts"
m(SP, "page size", "per_page: String(params.perPage ?? 12),", "per_page: String(params.perPage ?? 10),", T_CLIENT)
m(SP, "ticket link is a post", "apiClient.post<{ status: 1; message: string }>(`/support-projects/${segment(id, 'id')}/tickets`,", "apiClient.put<{ status: 1; message: string }>(`/support-projects/${segment(id, 'id')}/tickets`,", T_CLIENT)
m(SP, "ids are checked", "const clean = apiId(id)\n  if (clean === null) throw new RangeError(`${what} is not an id: ${JSON.stringify(id)}`)\n  return clean\n}\n\n/** An id as a query value", "const clean = String(id)\n  return clean\n}\n\n/** An id as a query value", T_CLIENT)

MODEL = "lib/gantt/model.ts"
m(O, "apiId is digits only", "return /^\\d+$/.test(trimmed) ? trimmed : null", "return /^\\d*$/.test(trimmed) ? trimmed : null", T_CLIENT)

TK = "services/task/index.ts"
m(TK, "the feed address", "apiClient.get<GanttFeedResponse>('/task-management/gantt', ganttFeedQuery(context, params)),", "apiClient.get<GanttFeedResponse>('/task-management/ganttx', ganttFeedQuery(context, params)),", T_CLIENT)
m(TK, "the batch address", "apiClient.post<ScheduleBatchResponse>('/task-management/schedule/batch', {", "apiClient.post<ScheduleBatchResponse>('/task-management/schedule/batchx', {", T_CLIENT)


def run_tests(tests, timeout):
    """Run the node test runner in the mirror; on a timeout kill the whole process tree. Returns (output, hung)."""
    proc = subprocess.Popen(["node", "--import", "tsx", "--test", *tests], cwd=MIRROR, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    try:
        out, _ = proc.communicate(timeout=timeout)
        return out, False
    except subprocess.TimeoutExpired:
        subprocess.run(["taskkill", "/T", "/F", "/PID", str(proc.pid)], capture_output=True)
        out, _ = proc.communicate()
        return out or "", True


results = []
t0 = time.time()
for index, (label, file, old, new, tests) in enumerate(M):
    if ONLY and not any(label.startswith(o) for o in ONLY):
        continue
    path = os.path.join(MIRROR, file.replace("/", os.sep))
    with open(path, "rb") as handle:
        original = handle.read()
    text = original.decode("utf-8")
    if old not in text:
        results.append({"id": label, "result": "INVALID", "why": "old text not found"})
        print(f"[{index + 1}/{len(M)}] INVALID (text not found): {label}", flush=True)
        continue
    mutated = text.replace(old, new, 1)
    try:
        with open(path, "wb") as handle:
            handle.write(mutated.encode("utf-8"))
        out, hung = run_tests(tests, 120)
        if hung:
            out, hung = run_tests(tests, 300)  # once more, longer: a slow machine must not be taken for a hang
        if hung:
            out = "# tests 0\n# fail 1\n# pass 0\n"
            hang_note = True
        else:
            hang_note = False
        tests_line = [l for l in out.splitlines() if l.startswith("# tests ")]
        fail_line = [l for l in out.splitlines() if l.startswith("# fail ")]
        pass_line = [l for l in out.splitlines() if l.startswith("# pass ")]
        if not tests_line:
            result = {"id": label, "result": "INVALID", "why": "no test summary: " + out[-300:].replace("\n", " ")}
        else:
            failed = int(fail_line[0].split()[-1]) if fail_line else 0
            result = {"id": label, "result": "KILLED" if failed > 0 else "SURVIVED", "failed": failed, "passed": int(pass_line[0].split()[-1]) if pass_line else None}
            if hang_note:
                result["why"] = "the run hung (timeout twice): counted as a kill"
    finally:
        with open(path, "wb") as handle:
            handle.write(original)
        with open(path, "rb") as handle:
            assert handle.read() == original, f"RESTORE FAILED for {file}"
    results.append(result)
    print(f"[{index + 1}/{len(M)}] {result['result']:9s} {label}  ({time.time() - t0:.0f}s)", flush=True)
    with open(OUT, "w", encoding="utf-8") as handle:
        json.dump(results, handle, indent=2)

with open(OUT, "w", encoding="utf-8") as handle:
    json.dump(results, handle, indent=2)
killed = sum(1 for r in results if r["result"] == "KILLED")
survived = [r["id"] for r in results if r["result"] == "SURVIVED"]
invalid = [r for r in results if r["result"] == "INVALID"]
print(f"\nDONE: {len(results)} mutations; killed {killed}; survived {len(survived)}; invalid {len(invalid)}")
for s in survived:
    print("  SURVIVED:", s)
for r in invalid:
    print("  INVALID:", r["id"], "-", r["why"][:120])
