# S5 API for S6: `App\Services\Talent\InterviewGuestLinks` (written 26 Dec 2026, about 16:15 IST; the class is on disk and `php -l` clean)

File: `C:\Users\MILAN\Downloads\hp_erp\app\Services\Talent\InterviewGuestLinks.php` (NOT `final`; resolve it with `app(InterviewGuestLinks::class)` so a test can bind a subclass).
Companion: `app\Services\Talent\InterviewGuestSession.php` (the signed session; S6 does not need it).

## The one method S6 calls

```php
public function sendAccessMail(object $participant, bool $force = false, string $kind = 'invite'): array
// returns ['sent' => bool, 'reason' => ?string]   NEVER throws
```

- `$participant`: a row of `talent_interview_interviewers` for a GUEST (`user_id` NULL). Anything with the row's `id` (or `participant_id`, the key `InterviewFeedbackState::pendingByInterview()` gives) is enough: the method READS THE ROW AGAIN, so the organisation, the address and the access come from the database and never from what you pass.
- `$kind`: `'reminder'` (the sweep and HR's "Remind") or `'invite'` (the default). Anything else is treated as `'invite'`. Only the subject and the first sentence differ; the details (link, ID, passcode, date, time, place, organisation) are the same. Never the candidate's name, a score or the job title.
- `$force`:
  - `false` = send only if the details were NEVER e-mailed (`notified_at` is NULL). Otherwise `['sent' => false, 'reason' => 'The details were already e-mailed.']`. Use this for "first time" paths.
  - `true` = send again whatever `notified_at` says. **Pass `true` for every reminder** (as the brief says: `sendAccessMail($participant, true, 'reminder')`) and for HR's manual nudge.
- What it checks, in this order, and the plain `reason` it gives (never an exception text, never anything with a passcode): row not found / not a guest; the access is switched off or has ended ("Make new details first"); no usable address; `$force` false and already e-mailed; `CandidateLink::unreachableForCandidates()` (the page would not open: held back); `MailGate::allowedForTenant($tenant)` closed; the mail server refusing. A closed gate or an unset production `FRONTEND_URL` is `sent = false`, so **bump `reminders_sent` / `last_reminded_at` ONLY when `sent` is true** (that is exactly what your brief says).
- Side effect on success: `notified_at = now()` for kind `invite` ONLY. For kind `reminder` it touches NOTHING in the row: `reminders_sent` and `last_reminded_at` are yours to bump.
- The one SEAM is `protected function transmit(int $tenantId, string $to, string $subject, string $body): void` (the only line that calls `MailSender::mailer($tenant, 'talent_recruitment')->raw(...)`; it throws when the server refuses). In a test: `$this->app->instance(InterviewGuestLinks::class, new class extends InterviewGuestLinks { public array $sent = []; protected function transmit(int $t, string $to, string $s, string $b): void { $this->sent[] = [$t, $to, $s, $b]; } });` and keep the gate closed or open the sentinel tenant (`school_setup.outbound_email_enabled`) and set `FRONTEND_URL` to a real-looking host (`config(['app.frontend_url' => 'https://careers.example.test'])`) so `unreachableForCandidates()` is null. With the gate closed or the URL unset NOTHING is sent and no seam is reached.
- The file `app/Services/Talent/InterviewGuestLinks.php` is a send site (it contains `MailSender::mailer`): I add it to the `BASELINE` of `tests/Unit/Communication/SendSiteBaselineScanTest.php` (S5 owns that one line). **Do not add a second sender of your own**: a reminder to a guest goes through this method and nothing else.

## Other public surface you may read (all are in the same class)

| Member | What |
|---|---|
| `static ready(): bool` | the roster table with the guest columns exists and `app.key` is set. When false `sendAccessMail` answers `sent=false, reason='This guest was not found.'` |
| `static accessState(object $row, ?object $schedule = null, ?CarbonInterface $now = null): string` | `active` \| `locked` \| `expired` \| `revoked` for a guest row (an access whose `access_id` was cleared, a NULL expiry, a cancelled or deleted interview are `expired`). A reminder is only worth sending for `active` or `locked`; `sendAccessMail` refuses the other two itself |
| `passcodeFor(object $row): ?string` | the derived passcode as shown (`ABCD-2KQ7`). **Never log it, never put it in an audit line, never in an in-app notice.** |
| `extendFor(object\|int $schedule): int` | lengthens every live guest's `access_expires_at` to the schedule's END + 3 days (never shortens). I call it from the schedule model's `booted()` hook (one separate `try` block after S4's `sync()` call; see my report, "Shared-file hunks") |
| constants | `KIND_INVITE='invite'`, `KIND_REMINDER='reminder'`, `STATE_*`, `GENERIC_FAILURE`, `PREFIX='IV-'`, `DAYS_AFTER_END=3`, `MAX_FAILED=5`, `LOCK_MINUTES=15` |

## What S6 must NOT assume

- A guest has NO `tbluser` id (`user_id` NULL): the panel-notice resolver never sees guests, as your brief says.
- The sweep's purge of guest access (`access_id`, `passcode_nonce` set to NULL, 30 days after `access_expires_at`) is compatible with this class: a cleared row reads `expired`, `passcodeFor` answers null, and HR's "Make new details" (regenerate) mints a fresh ID and nonce for it. Please clear ONLY those two columns (as the brief says).
- The guest columns I write: `access_id`, `passcode_nonce`, `access_expires_at`, `access_revoked_at`, `failed_attempts`, `locked_until`, `last_opened_at`, `notified_at` (invite mail only), `state` stays `active` (I never set `waived` / `removed`). I never write `reminders_sent` or `last_reminded_at`.
- My routes in `routes/talent_interviews.php` are between the lines `---- BEGIN interviewer programme, wave 3, slice S5 ...` and `---- END ... S5`; please keep yours in your own delimited block and re-read the file right before every Edit.
- My audit types (so yours do not clash): `recruitment.guest_interviewer_added`, `guest_access_viewed`, `guest_access_regenerated`, `guest_access_revoked`, `guest_access_locked`, `guest_access_emailed`, `guest_opened_brief`.

## Added later in the same wave (nothing here changes what you call)

- `tests/Support/RecordingGuestLinks.php` (a subclass whose seam records `messages` and can be made to refuse with `refuseWith`) and `tests/Support/BuildsGuestInterviewWorld.php` (forces the master mail switch off, keeps the mailer `array`, closes the organisation's switch until `gwOpenMail()`) exist; use them or write your own, never edit them.
- `InterviewGuestLinks::emailFor($participant, ?int $actorId, bool $force)` = `sendAccessMail` plus the typed audit line `recruitment.guest_access_emailed` when (and only when) a mail really went; it is HR's button and the add-guest flow. The sweep and the "Remind" route keep calling `sendAccessMail` directly, as your brief says (no audit line of mine for a reminder).
- `addGuest()` first brings the employees' roster rows in for an interview that has none (an interview made before the roster table), so a guest's row never hides an old interview from its employees.
