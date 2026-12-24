# Card 1 read-only recheck — 18 Dec 2026

This is the Codex Card 1 recheck of one A finding, one B finding, and one C finding. No application code, database data, migration, server, or other session file was changed.

## WS-050 — A, event replay route

Read-only command:

```text
$l=Get-Content -LiteralPath 'routes/platform.php'; $l[80..116]
```

Observed output:

```text
Route::middleware('platformright:/platform-services/event-bus,view')->group(function () {
    Route::get('/events/summary', [EventBusController::class, 'summary']);
    Route::get('/events/stream', [EventBusController::class, 'stream']);
    Route::get('/events/consumers', [EventBusController::class, 'consumers']);
    Route::get('/events/failures', [EventBusController::class, 'failures']);
    Route::get('/events/catalogue', [EventBusController::class, 'catalogue']);
    Route::get('/events/options', [EventBusController::class, 'options']);
    Route::post('/events/replay', [EventBusController::class, 'replay']);
});
```

The preceding comment still says there is deliberately no replay route. The POST route is still inside the `view` middleware group. [verified]

Classification remains **A**. The smallest safe fix is still to put replay behind the edit/admin right and correct the stale comment. The failing test must prove that view-only receives 403 and an editor reaches the controller's own reactor refusal. This remains Card 2 work; no code was changed in Card 1.

## WS-083 — B, live clock cadence

Read-only command:

```text
rg -n -C 4 "everyMinute|\* \* \* \* \*" routes/console.php docs/platform-services/workflows-schedules/04-LIVE-CLOCK-RUNBOOK.md
```

Relevant output:

```text
routes/console.php:534:    Schedule::command('automations:tick')
routes/console.php:535:        ->everyMinute()
docs/platform-services/workflows-schedules/04-LIVE-CLOCK-RUNBOOK.md:14:* * * * * cd /path/to/hp_erp && php artisan schedule:run >> /dev/null 2>&1
```

The engine and runbook still require a minute cadence. The earlier read-only db3 measurement (16 Dec, saved in `clock_cadence_output_20261216.txt`) showed live ticks at `:00` and `:30`; this Card 1 source check does not claim a new live query. [verified in source; prior live evidence]

Classification remains **B**. A server person must decide whether the cron should become every minute; recommendation: change it to every minute unless the 30-minute load choice was intentional. No server change was made.

## WS-040 — C, Process Builder ownership

Read-only command:

```text
git log --oneline -3 -- app/Domain/Process
```

Observed output:

```text
bf28467d Process Builder: finish verified backend, evidence and Gujarati documents
```

The old claim that `git log -- app/Domain/Process` is empty is stale. Process Builder has now committed its engine and evidence in `bf28467d`; the files are still another session's area. [verified]

Classification remains **C**, but the specific BLOCKED predicate in Card 8 is no longer true. The Workflows session must read the Process Builder request/contract before any additive integration; it must not edit Process Builder files. No Process files were touched.

## Card 1 conclusion

The existing 15-row first-pass table remains the register for all findings. These three corrections are now checked against current source/history: WS-050 is still A, WS-083 is still B, and WS-040's stale empty-log statement is corrected while ownership remains C. Card 1 has no code-change gate, so the next available A work is Card 2 / WS-050 after the owner's B questions are answered or explicitly deferred.
