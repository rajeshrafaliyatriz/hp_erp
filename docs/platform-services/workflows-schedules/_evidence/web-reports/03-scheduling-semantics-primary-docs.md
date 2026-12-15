# Scheduling semantics, from the primary documents (web read, 14 Dec 2026)

**Status: AGENT-READ.** A read-only web agent fetched the primary pages and returned **verbatim** quotes (line wraps and emphasis removed). I have not re-opened the pages. The agent flagged that some fetch tools appended model-written summaries which were wrong in three places (they said text was absent that was in the verbatim page); the agent quoted only verbatim text. Items the agent could not find are marked NOT FOUND and nothing is claimed for them.

## 1. RFC 5545 (iCalendar), https://www.rfc-editor.org/rfc/rfc5545.html

**3.3.5 Date-Time (a time with a TZID):**
- Does not exist (spring forward): "If the local time described does not occur (when changing from standard to daylight time), the DATE-TIME value is interpreted using the UTC offset before the gap in local times." Example given: "Thus, TZID=America/New_York:20070311T023000 indicates March 11, 2007 at 3:30 A.M. EDT (UTC-04:00), one hour after 1:30 A.M. EST (UTC-05:00)."
- Occurs twice (fall back): "If, based on the definition of the referenced time zone, the local time described occurs more than once (when changing from daylight to standard time), the DATE-TIME value refers to the first occurrence of the referenced time." Example: "Thus, TZID=America/New_York:20071104T013000 indicates November 4, 2007 at 1:30 A.M. EDT (UTC-04:00)."

**3.3.10 Recurrence rule, and the contradiction the RFC does not resolve:**
- "Recurrence rules may generate recurrence instances with an invalid date (e.g., February 30) or nonexistent local time (e.g., 1:30 AM on a day where the local time is moved forward by an hour at 1:00 AM). Such recurrence instances MUST be ignored and MUST NOT be counted as part of the recurrence set."
- but also: "If the computed local start time of a recurrence instance does not exist, or occurs more than once, for the specified time zone, the time of the recurrence instance is interpreted in the same manner as an explicit DATE-TIME value describing that date and time, as specified in Section 3.3.5."
- The agent's reading, which I share: for a nonexistent local time the first sentence says **ignore**, the last says **interpret as in 3.3.5 (shift)**; the text does not reconcile them. For a time that occurs twice only the last sentence applies (first occurrence).
- 3.8.5.3 (RRULE): NOT FOUND for any sentence about an instance in a gap or a repeated time. It does say a DTSTART "should be specified as a date with local time and time zone reference to make sure all the recurrence instances start at the same local time regardless of time zone changes."

### Decision this forces (CONTRACT.md section 5)

**A gap instance is shifted, not skipped: it keeps its day and fires at the instant 3.3.5 defines (the offset before the gap, which is the wall time one hour later).** Why: (1) it is the one reading of the RFC that keeps every instance and the recurrence COUNT intact; (2) a reminder that silently does not happen one day a year is worse than one that comes an hour later on the clock; (3) it equals Python's PEP 495 `fold=0`, so the oracle is independent AND uses the same convention (verified 14 Dec: 02:30 New York on 2026-03-08 is 07:30 UTC); (4) Laravel documents the opposite hazard of its own method ("your scheduled task may run twice or even not run at all"). It is a deliberate policy choice, stated here because the standard itself is ambiguous; the owner is told in the decisions document. An invalid DATE (Feb 30, April 31) IS ignored and not counted, as 3.3.10 says without contradiction.

## 2. Temporal Schedules, https://docs.temporal.io/schedules

- Overlap policies: **Skip** "Default. Nothing happens; the Workflow Execution is not started." **BufferOne** "Starts the Workflow Execution as soon as the current one completes. The buffer is limited to one. If another Workflow Execution is supposed to start, but one is already in the buffer, only the one in the buffer eventually starts." **BufferAll** "Buffers Actions while another Workflow Execution is running. They are started sequentially, subject to the Catchup Window and internal buffer limits." **CancelOther**, **TerminateOther** (cancel or terminate the running one, then start the new one). **AllowAll** "Starts any number of concurrent Workflow Executions."
- Catchup window: "The Catchup Window controls how late an automated Action can be taken. The default is one year, meaning Actions will be taken unless over one year late." Minimum ten seconds. "Manual triggers and Backfills are not restricted by the Catchup Window."
- Pause on failure: "If this policy is set, a Workflow Execution started by a Schedule that ends with a failure or timeout (but not Cancellation or Termination) causes the Schedule to automatically pause."
- Relationship: "A Schedule has an identity and is independent of a Workflow Execution." "A Schedule contains instructions for starting a Workflow Execution at specific times." "Internally, a Schedule is implemented as a Workflow."

## 3. Kubernetes CronJob, https://kubernetes.io/docs/concepts/workloads/controllers/cron-jobs/

- `.spec.timeZone`: "You can specify a time zone for a CronJob by setting .spec.timeZone to the name of a valid time zone." Without it "the kube-controller-manager interprets schedules relative to its local time zone." "Specifying a timezone using CRON_TZ or TZ variables inside .spec.schedule is not officially supported (and never has been)."
- `startingDeadlineSeconds`: "a deadline (in whole seconds) for starting the Job, if that Job misses its scheduled time for any reason." "After missing the deadline, the CronJob skips that instance of the Job (future occurrences are still scheduled)." "For Jobs that miss their configured deadline, Kubernetes treats them as failed Jobs."
- `concurrencyPolicy`: Allow (default) "allows concurrently running Jobs"; Forbid "if it is time for a new Job run and the previous Job run hasn't finished yet, the CronJob skips the new Job run"; Replace "replaces the currently running Job run with a new Job run".
- More than 100 missed schedules: "it records a TooManyMissedTimes Warning Event ... and still starts a Job for the most recent missed schedule." "Jobs for the earlier missed schedules are never started, however many there are."
- "Kubernetes tries to avoid those situations, but does not completely prevent them. Therefore, the Jobs that you define should be idempotent."

## 4. Quartz 2.3.0, https://www.quartz-scheduler.org/documentation/quartz-2.3.0/tutorials/tutorial-lesson-06.html and the JobStoreTX configuration page

- CronTrigger misfire constants: IGNORE_MISFIRE_POLICY (description NOT FOUND), **DO_NOTHING**: "the CronTrigger wants to have it's next-fire-time updated to the next time in the schedule after the current time ... but it does not want to be fired now", **FIRE_ONCE_NOW** (JavaDoc name; the tutorial calls it FIRE_NOW): "the CronTrigger wants to be fired now by Scheduler."
- Smart policy: "All triggers also have the Trigger.MISFIRE_INSTRUCTION_SMART_POLICY instruction available for use, and this instruction is also the default for all trigger types. The 'smart policy' instruction is interpreted by CronTrigger as MISFIRE_INSTRUCTION_FIRE_NOW." (**the default fires once now, however late**)
- `org.quartz.jobStore.misfireThreshold`: "The the number of milliseconds the scheduler will 'tolerate' a trigger to pass its next-fire-time by, before being considered 'misfired'. The default value ... is 60000 (60 seconds)."
- CronTrigger JavaDoc: "Be careful when setting fire times between mid-night and 1:00 AM - 'daylight savings' can cause a skip or a repeat depending on whether the time moves back or jumps forward."
- Caveat: the 2.3.0 API pages read were titled "2.3.0-SNAPSHOT", generated 2019.

## 5. Amazon EventBridge Scheduler, https://docs.aws.amazon.com/scheduler/latest/UserGuide/what-is-scheduler.html

- Read: flexible time windows ("allowing you to disperse your schedules and improve the reliability of your triggers for use cases that do not require precise scheduled invocation of targets"); "at-least-once event delivery"; retries "with delayed attempts"; cron, rate and one-time schedules.
- **NOT FOUND:** the time-zone and daylight-saving text, the retry limit numbers, the dead-letter queue. Those pages were not reachable from what was read, and the agent did not guess URLs. **No claim is made about EventBridge's DST behaviour.**

## 6. Laravel 12.x scheduling, https://laravel.com/docs/12.x/scheduling

- Cron entry: "we only need to add a single cron configuration entry to our server that runs the schedule:run command every minute": `* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1`.
- `onOneServer`: needs "the database, memcached, dynamodb, or redis cache driver" and "all servers must be communicating with the same central cache server".
- `withoutOverlapping`: "By default, the lock will expire after 24 hours" and "The expiration you pass to withoutOverlapping should therefore be longer than the longest your task can legitimately run."
- `runInBackground` "may only be used when scheduling tasks via the command and exec methods". (`schedule:finish` not on this page.)
- DST: "Remember that some timezones utilize daylight savings time. When daylight saving time changes occur, your scheduled task may run twice or even not run at all. For this reason, we recommend avoiding timezone scheduling when possible."
- `schedule:work`: "This command will run in the foreground and invoke the scheduler every minute until you terminate the command."

## What these sources change in the design

1. **Our defaults are stricter than the industry's on purpose.** Quartz's default misfire handling fires once now however late; Temporal's catch-up window is one year; Kubernetes has no deadline unless set. Ours is 60 minutes, per workflow, because a Monday 9:00 reminder arriving on Wednesday is wrong, and because this estate has already had a first clock start escalate 37 old approval steps and delete 48 documents at once. The setting exists so an owner can choose otherwise.
2. **Pause on failure** is a good idea we did not have: a workflow that fails five runs in a row pauses itself and tells its owner and the administrators (`settings.pause_after_failures`, default 5). Added to the contract.
3. **Overlap**: our `skip`, `queue_one`, `allow` are Temporal's Skip, BufferOne and AllowAll; Kubernetes' Forbid is `skip`. We do not offer cancel or terminate of a running run in v1 (the person can cancel by hand).
4. **Manual runs ignore the lateness rules** (Temporal: "Manual triggers and Backfills are not restricted by the Catchup Window"): a person pressing Run is never "late".
5. **Idempotency is stated as a requirement by Kubernetes itself**; our database UNIQUE keys are the enforcement, not a hope.
6. **Compute the next instant in UTC and store it**: Laravel's own docs warn that timezone scheduling "may run twice or even not run at all" around DST, and Quartz and Temporal's legacy cron say the same. Our calculator exists to remove that class of defect, and the oracle exists to prove it did.
