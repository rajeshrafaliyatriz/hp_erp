<?php

namespace App\Services\Notifications;

use App\Support\MailGate;
use App\Support\MailSender;
use App\Support\MailSenderModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE SEND. This is the line where the system stops being reversible.
 *
 * TWO CHANNELS, AND THEY ARE NOT THE SAME KIND OF THING:
 *
 *   inapp — writes a row to g2g_notification. Real: a person opens the bell and
 *           reads it. Recoverable: a wrong one can be marked read or corrected.
 *           ON by default.
 *
 *   email — leaves the building. NOT recoverable by any means available to us.
 *           OFF by default, behind G2G_NOTIFY_EMAIL.
 *
 * WHY EMAIL IS OFF BY DEFAULT AND STAYS OFF:
 *   386 of 387 users carry a real email address, and MAIL_MAILER is a live Gmail
 *   SMTP account. Enabling this channel on a shared database means real mail to
 *   real people at real companies the moment any event fires - including a
 *   backfill, a test, or a replay bug.
 *
 *   ┌───────────────────────────────────────────────────────────────────────┐
 *   │ THREE CONDITIONS BEFORE G2G_NOTIFY_EMAIL IS EVER SET TRUE.            │
 *   │ ALL THREE. NOT ANY.  (Triz, 2026-08-11)                               │
 *   │                                                                        │
 *   │   1. The C23 WRITE HALF exists and passes. 772 write routes are        │
 *   │      currently NOT TESTED AT ALL.                                      │
 *   │   2. A TEST TENANT with fake addresses to send to.                     │
 *   │   3. TRIZ'S EXPLICIT DECISION, IN WRITING, IN THE TURN IT HAPPENS.     │
 *   │                                                                        │
 *   │ "386 real addresses at real companies is not something to switch on    │
 *   │  to see what happens."                                                 │
 *   └───────────────────────────────────────────────────────────────────────┘
 *
 *   The regression suite FAILS if this flag flips, so it cannot drift on
 *   quietly. That check is not a correctness test - it is a TRIPWIRE ON A
 *   DELIBERATE DEFAULT.
 *
 *   The channel is BUILT, not stubbed: the send path below is complete and the
 *   templates are seeded. What is withheld is the trigger, not the capability.
 *
 * THE PROCESS-WIDE VALVE (S1 / SCH, 7 Dec 2026). The per-organisation switch above was the only
 *   brake, so a scheduler switched on for the first time could mail a backlog, and a person who
 *   had been disabled was still e-mailed (the address lookup ignored `status` and `deleted_at`).
 *   config/notify.php adds a mode (`off` by default, `allowlist`, `on`), asked by emailPlan()
 *   BEFORE the claim row is written and before any mail connection is built; a refusal leaves no
 *   trace, so opening e-mail later on purpose is not blocked by a claim from a run that refused.
 *   In-app delivery never consults it. `preview()` answers the same questions without writing,
 *   for `events:react --dry-run`.
 */
class NotificationSender
{
    public function __construct(
        private NotificationComposer $composer,
        private \App\Services\Account\UserPreferences $preferences,
    ) {
    }

    /**
     * The GLOBAL flag only - unchanged meaning, now delegated to
     * App\Support\MailGate instead of duplicating its exact check, so the
     * two can never drift apart. Existing callers (NotificationDispatcher's
     * status reporting, the phase-3 evidence scripts) keep working
     * unmodified - same method, same return semantics.
     *
     * The actual send gate in send()/sendEmail() below uses
     * MailGate::allowedForTenant() instead, which is a strict superset of
     * this (true whenever this is true, ALSO true for an allow-listed
     * tenant) - this method stays for backward compatibility and status
     * display, it is no longer what decides whether an email goes out.
     */
    public function emailEnabled(): bool
    {
        return MailGate::allowed();
    }

    /**
     * @param  array{user_id:int, reason:string}  $recipient
     * @return array<int,string> the channels actually delivered on
     */
    public function send(object $event, array $recipient, int $tenant): array
    {
        $delivered = [];

        if ($this->sendInApp($event, $recipient, $tenant)) {
            $delivered[] = 'inapp';
        }

        /*
         * ═══════════════════════════════════════════════════════════════════
         * THE FIRST TIME THIS METHOD HAS ASKED ANYBODY WHAT THEY WANT
         * ═══════════════════════════════════════════════════════════════════
         *
         * `send()` consulted no preference of any kind: no mute, no channel
         * choice, no opt-out. Once `G2G_NOTIFY_EMAIL` is switched on, every one
         * of the ten notifiable events would email every resolved recipient,
         * for ever, with no way for any of them to stop it.
         *
         * `wantsEmail()` defaults to TRUE - a preference nobody has expressed is
         * not consent to silence, and somebody who has never opened Settings
         * should still be told their leave was approved. So this changes nothing
         * for anybody who has not asked, which is why it is safe to add to a
         * live send path.
         *
         * IN-APP IS DELIBERATELY NOT GATED. It is the product telling you
         * something happened in your own workspace, and a silent inbox is how an
         * approval sits unseen for a week.
         */
        /*
         * MailGate::allowedForTenant(), not emailEnabled() - the per-tenant
         * allowlist (G2G_NOTIFY_EMAIL_TENANTS) previously had no effect
         * here at all, since emailEnabled() only ever consulted the global
         * flag. This is a strict widening in the SAME direction the global
         * flag already permits - allowedForTenant() is true whenever
         * emailEnabled() is, plus true for one more case (an allow-listed
         * tenant with the global flag still off).
         */
        if (MailGate::allowedForTenant($tenant)
            && $this->preferences->wantsEmail((int) $recipient['user_id'], $event->type)
            && $this->sendEmail($event, $recipient, $tenant)) {
            $delivered[] = 'email';
        }

        return $delivered;
    }

    private function sendInApp(object $event, array $recipient, int $tenant): bool
    {
        $msg = $this->composer->compose($event, 'inapp', $tenant);
        if ($msg === null) {
            return false;
        }

        // insertOrIgnore, not insert: the unique key (event_id, user_id, channel)
        // is what makes a retried dispatch harmless. Checking first and then
        // inserting would leave a race between the check and the write.
        $written = DB::table('g2g_notification')->insertOrIgnore([
            'sub_institute_id' => $tenant,
            'user_id'          => $recipient['user_id'],
            'event_id'         => (int) $event->id,
            'event_type'       => $event->type,
            'channel'          => 'inapp',
            'subject'          => $msg['subject'],
            'body'             => $msg['body'],
            'action_url'       => $msg['action_url'],
            'recipient_reason' => $recipient['reason'],
            'created_at'       => now(),
        ]);

        return $written > 0;
    }

    /**
     * What the e-mail step may do for ONE recipient of ONE event, decided WITHOUT writing anything. The real send and the dry-run preview both ask this, so they cannot disagree.
     *
     * THE ORDER IS THE POINT. The cheapest and most protective refusal comes first: while the process-wide mode (config/notify.php) is `off`, no address is even read. Then the person
     * must be an ACTIVE, not-deleted member of the event's organisation (a disabled person used to be e-mailed: the lookup ignored `status` and `deleted_at`), then the valve
     * (organisation switch plus, in `allowlist` mode, the address list), then a template. Nothing here claims a row or builds a mail connection.
     *
     * @return array{refusal: ?string, address: ?string, message: ?array}
     */
    private function emailPlan(object $event, array $recipient, int $tenant, ?string $runMode = null): array
    {
        if (MailGate::notificationEmailMode($runMode) === 'off') {
            return ['refusal' => 'mode_off', 'address' => null, 'message' => null];
        }

        $address = DB::table('tbluser')
            ->where('id', $recipient['user_id'])
            ->where('sub_institute_id', $tenant)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->value('email');

        if (! $address) {
            return ['refusal' => 'no_address', 'address' => null, 'message' => null];
        }

        $refusal = MailGate::notificationEmailRefusal($tenant, (string) $address, $runMode);
        if ($refusal !== null) {
            return ['refusal' => $refusal, 'address' => null, 'message' => null];
        }

        $msg = $this->composer->compose($event, 'email', $tenant);
        if ($msg === null) {
            return ['refusal' => 'no_template', 'address' => null, 'message' => null];
        }

        return ['refusal' => null, 'address' => (string) $address, 'message' => $msg];
    }

    /**
     * What WOULD be delivered to this recipient, for `events:react --dry-run`: two booleans and, for an e-mail that would not go, a short code. Writes nothing, builds no mail
     * connection, and returns no address, so a report built from it cannot leak one.
     *
     * @return array{inapp: bool, email: bool, email_refusal: ?string}
     */
    public function preview(object $event, array $recipient, int $tenant): array
    {
        $inapp = $this->composer->compose($event, 'inapp', $tenant) !== null;

        // the same two checks send() makes before it asks the e-mail step
        if (! MailGate::allowedForTenant($tenant)) {
            return ['inapp' => $inapp, 'email' => false, 'email_refusal' => 'organisation_closed'];
        }

        if (! $this->preferences->wantsEmail((int) $recipient['user_id'], $event->type)) {
            return ['inapp' => $inapp, 'email' => false, 'email_refusal' => 'opted_out'];
        }

        $plan = $this->emailPlan($event, $recipient, $tenant);

        return ['inapp' => $inapp, 'email' => $plan['refusal'] === null, 'email_refusal' => $plan['refusal']];
    }

    private function sendEmail(object $event, array $recipient, int $tenant): bool
    {
        // THE VALVE, BEFORE THE CLAIM ROW: a refused e-mail must leave no trace, because a claim row is read as "someone already sent this" and would stop the e-mail ever
        // being sent after the valve is opened on purpose.
        $plan = $this->emailPlan($event, $recipient, $tenant);

        if ($plan['refusal'] !== null) {
            return false;
        }

        $address = $plan['address'];
        $msg = $plan['message'];

        // Idempotency for an IRREVERSIBLE channel has to be claimed BEFORE the
        // send, not recorded after it. If the row inserts we own the send; if it
        // does not, someone already sent this and we must not send it again.
        $claimed = DB::table('g2g_notification')->insertOrIgnore([
            'sub_institute_id' => $tenant,
            'user_id'          => $recipient['user_id'],
            'event_id'         => (int) $event->id,
            'event_type'       => $event->type,
            'channel'          => 'email',
            'subject'          => $msg['subject'],
            'body'             => $msg['body'],
            'action_url'       => $msg['action_url'],
            'recipient_reason' => $recipient['reason'],
            'created_at'       => now(),
        ]);

        if ($claimed === 0) {
            return false;
        }

        try {
            MailSender::mailer($tenant, $this->moduleKeyFor($event->type))->raw($msg['body'], function ($m) use ($address, $msg) {
                $m->to($address)->subject($msg['subject']);
            });
            return true;
        } catch (\Throwable $e) {
            // The claim row STAYS. A failed send that leaves no trace is a send
            // that will be retried blindly; a claim row with a logged failure is
            // one a human can look at and decide about.
            Log::channel('single')->error('notification.email_failed', [
                'event_id' => $event->id,
                'user_id'  => $recipient['user_id'],
                'error'    => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * A coarse module key from the event's own type prefix - this class has
     * no other module concept (it is deliberately generic, fired for any
     * event type any module raises). 'talent.*'/'leave.*' route to that
     * module's own sender profile if an administrator has configured one;
     * everything else (task/rights/competency events) uses the
     * organisation's default profile.
     */
    private function moduleKeyFor(string $eventType): string
    {
        return match (true) {
            str_starts_with($eventType, 'talent.') => 'talent_recruitment',
            str_starts_with($eventType, 'leave.') => 'hrit_management',
            default => MailSenderModules::DEFAULT,
        };
    }
}
