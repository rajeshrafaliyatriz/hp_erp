<?php

namespace App\Domain\Gtm;

use App\Domain\Gtm\Booking\BookingLinks;
use App\Domain\Gtm\Outreach\EmailCopies;
use App\Domain\Gtm\Outreach\EmailLayout;
use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use App\Domain\Gtm\Outreach\EmailLogo;
use App\Domain\Gtm\Outreach\SendFailure;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Domain\OutreachGate\DraftFactory;
use App\Domain\OutreachGate\OutreachGate;
use App\Services\Crm\OutreachLimits;
use App\Support\MailGate;
use App\Support\MailSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * The only place GTM mail leaves the system, and every condition that must hold before it does.
 *
 * Order of checks, none skippable: the platform gate (MailGate, per organisation), the GTM master
 * switch, a reachable unsubscribe link, the recipient's own status and the suppression list, the daily cap
 * (and the organisation's own quiet hours and per-contact limit, Master Setup > Outreach limits, which also
 * name the daily number when the organisation set one), sequence order and replies, and that the text being
 * sent is byte-for-byte what was approved. Only then is the message claimed (approved -> sending, atomic)
 * and handed to the mailer.
 *
 * EVERY attempt is recorded (gtm_outreach_attempts), including refusals, so "what happened to this email" is
 * answerable from data. A failure is classified by SendFailure: a scheduled send retries transient and
 * rate-limited failures with bounded backoff and never retries a permanent one; a manual send simply
 * becomes `failed` and can be retried by a person. Each email carries a Message-ID we generate, which is
 * how a later reply or bounce is matched back to it.
 */
final class OutreachMailer
{
    public const BLOCKED_CONTACT = ['bounced', 'unsubscribed', 'do_not_contact'];

    /** @return array<string, mixed> What would stop a send right now, without sending anything. */
    public function readiness(int $tenant, bool $probeSmtp = false): array
    {
        $tenantSmtp = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('smtp_details')) {
            $tenantSmtp = MailSender::resolveRow($tenant, 'gtm_outreach');
        }

        $mailer = $tenantSmtp !== null ? 'smtp' : (string) config('mail.default');
        $host = $tenantSmtp !== null ? (string) $tenantSmtp->server_address : (string) config("mail.mailers.{$mailer}.host", '');
        $from = $tenantSmtp !== null ? (string) $tenantSmtp->gmail : (string) config('mail.from.address');
        $fromName = $tenantSmtp !== null ? (string) ($tenantSmtp->from_name ?: config('mail.from.name')) : (string) config('mail.from.name');
        $gtmSendingEnabled = $tenantSmtp !== null ? true : (bool) config('gtm.outreach.sending_enabled');

        $sentToday = $this->sentToday($tenant);
        // the organisation's own daily number when it saved one (Master Setup > Outreach limits), else the installation's, exactly as before; and whether its quiet hours are on right now
        $limits = app(OutreachLimits::class);
        $cap = $limits->dailyCap($tenant, (int) config('gtm.outreach.daily_cap'));
        $quiet = $limits->quiet($tenant, CarbonImmutable::now());
        $unsub = $this->unsubscribeProblem();
        $out = [
            'mailer' => $mailer, 'host' => $host !== '' ? $host : null,
            'from' => $from, 'from_name' => $fromName,
            'platform_gate_allows' => MailGate::allowedForTenant($tenant), 'platform_gate_reason' => MailGate::reasonForTenant($tenant),
            'gtm_sending_enabled' => $gtmSendingEnabled,
            'scheduler_enabled' => (bool) config('gtm.outreach.scheduler_enabled'),
            'unsubscribe_link_ok' => $unsub === null, 'unsubscribe_problem' => $unsub,
            'daily_cap' => $cap, 'sent_today' => $sentToday, 'require_second_approver' => (bool) config('gtm.outreach.require_second_approver'),
            'smtp' => null,
        ];
        $out['can_send'] = $out['platform_gate_allows'] && $out['gtm_sending_enabled'] && $out['unsubscribe_link_ok'] && $sentToday < $cap && ! in_array($mailer, ['log', 'array'], true) && $quiet === null;
        $out['blockers'] = array_values(array_filter([
            $out['platform_gate_allows'] ? null : $out['platform_gate_reason'],
            $out['gtm_sending_enabled'] ? null : 'GTM outreach sending is switched off (GTM_OUTREACH_SENDING_ENABLED).',
            $unsub,
            $sentToday < $cap ? null : "The daily limit of {$cap} emails has been reached.",
            $quiet === null ? null : 'Outside the sending hours: messages are not sent ' . OutreachLimits::window($quiet['from'], $quiet['to']) . '.',
            in_array($mailer, ['log', 'array'], true) ? "The mail driver is '{$mailer}', which writes to a log instead of delivering." : null,
        ]));

        if ($probeSmtp) {
            // Connect and authenticate WITHOUT sending: proves the credentials and host, nothing more.
            $cacheKey = $tenantSmtp !== null ? "gtm:smtp-probe:tenant:{$tenant}:{$tenantSmtp->id}" : "gtm:smtp-probe:{$mailer}";
            $out['smtp'] = Cache::remember($cacheKey, 60, function () use ($tenantSmtp, $mailer) {
                if ($tenantSmtp !== null) {
                    try {
                        MailSender::mailerForRow($tenantSmtp)->getSymfonyTransport()->start();

                        return ['ok' => true, 'error' => null];
                    } catch (\Throwable $e) {
                        return ['ok' => false, 'error' => $this->safe($e->getMessage())];
                    }
                }
                if ($mailer !== 'smtp') {
                    return ['ok' => false, 'error' => "The mail driver is '{$mailer}', not smtp."];
                }
                try {
                    Mail::mailer()->getSymfonyTransport()->start();

                    return ['ok' => true, 'error' => null];
                } catch (\Throwable $e) {
                    return ['ok' => false, 'error' => $this->safe($e->getMessage())];
                }
            });
        }

        return $out;
    }

    /**
     * Send one APPROVED message. Returns the outcome; never throws for an expected refusal.
     *
     * `$scheduled` is true when the scheduler (not a person) is sending: it changes only what happens to a
     * message after a TRANSIENT failure (it goes back to `approved` to be retried, up to a bound).
     *
     * `$copies` (`cc`, `bcc`: lists of addresses, 30 Dec 2026) are the same message sent to more addresses. Nothing is assumed about them: a bad address or one on the suppression list refuses
     * the whole send, and the contact's own address is dropped. Without `$copies` this behaves exactly as before.
     *
     * @param  array{cc?: array<int, string>, bcc?: array<int, string>}  $copies
     * @return array{ok: bool, http: int, code: string, message: string, kind?: string, retry_at?: ?string}
     */
    public function send(GtmOutreachMessage $m, ?int $actorId, bool $scheduled = false, array $copies = []): array
    {
        $tenant = (int) $m->sub_institute_id;
        $refuse = function (int $http, string $code, string $message) use ($m, $tenant, $actorId, $scheduled) {
            $this->attempt($m, 'refused', $code, $message, $scheduled, $actorId, false);

            return ['ok' => false, 'http' => $http, 'code' => $code, 'message' => $message];
        };

        if (! in_array($m->status, ['approved', 'failed'], true)) {
            return ['ok' => false, 'http' => 409, 'code' => 'not_approved', 'message' => 'Only an approved message can be sent.'];
        }
        if (! MailGate::allowedForTenant($tenant)) {
            return $refuse(403, 'mail_disabled', (string) MailGate::reasonForTenant($tenant));
        }
        $tenantSmtp = null;
        if (\Illuminate\Support\Facades\Schema::hasTable('smtp_details')) {
            $tenantSmtp = MailSender::resolveRow($tenant, 'gtm_outreach');
        }
        $gtmSendingEnabled = $tenantSmtp !== null ? true : (bool) config('gtm.outreach.sending_enabled');
        if (! $gtmSendingEnabled) {
            return $refuse(403, 'sending_disabled', 'GTM outreach sending is switched off. Set GTM_OUTREACH_SENDING_ENABLED=true to enable it.');
        }
        if ($problem = $this->unsubscribeProblem()) {
            return $refuse(422, 'unsubscribe_unreachable', $problem);
        }
        $mailer = $tenantSmtp !== null ? 'smtp' : (string) config('mail.default');
        if (in_array($mailer, ['log', 'array'], true)) {
            return $refuse(422, 'mailer_not_delivering', 'The mail driver does not deliver real email.');
        }

        $contact = GtmContact::where('sub_institute_id', $tenant)->find($m->contact_id);
        if (! $contact || trim((string) $contact->email) === '' || ! filter_var($contact->email, FILTER_VALIDATE_EMAIL)) {
            return $refuse(422, 'no_recipient', 'The contact has no valid email address.');
        }
        if (in_array($contact->status, self::BLOCKED_CONTACT, true)) {
            return $refuse(422, 'contact_blocked', "The contact is marked '{$contact->status}'. Nothing was sent.");
        }
        if ($block = app(Suppressions::class)->blocking($tenant, $contact->email)) {
            return $refuse(422, 'suppressed', "This address is on the suppression list ({$block['kind']} {$block['value']}, {$block['reason']}). Nothing was sent.");
        }
        // Cc and Bcc: asked about like any other recipient, and before anything is claimed.
        $copy = EmailCopies::forRecipient(EmailCopies::clean($copies['cc'] ?? []), EmailCopies::clean($copies['bcc'] ?? []), (string) $contact->email);
        if ($problem = EmailCopies::problem($copy['cc'], $copy['bcc'])) {
            return $refuse(422, $problem['code'], $problem['message'].' Nothing was sent.');
        }
        foreach (array_merge($copy['cc'], $copy['bcc']) as $address) {
            if ($block = app(Suppressions::class)->blocking($tenant, $address)) {
                return $refuse(422, 'copy_suppressed', "The address {$address} is on the suppression list ({$block['kind']} {$block['value']}, {$block['reason']}), so it cannot be copied. Nothing was sent.");
            }
        }
        if ($m->approved_hash === null || ! hash_equals($m->approved_hash, $m->contentHash())) {
            return $refuse(409, 'content_changed', 'The text differs from what was approved. Resubmit it for approval.');
        }
        // The organisation's own limits (Master Setup > Outreach limits), asked of the same reader the preview uses. Nothing saved: no quiet hours, no per-contact limit, and the daily number
        // is the installation's, exactly as before. A refusal here changes no message; it is recorded like every other.
        $limits = app(OutreachLimits::class);
        if ($refusal = $limits->refusal($tenant, (string) $contact->email, CarbonImmutable::now())) {
            return $refuse($refusal['http'], $refusal['code'], $refusal['message']);
        }
        if ($this->sentToday($tenant) >= $limits->dailyCap($tenant, (int) config('gtm.outreach.daily_cap'))) {
            return $refuse(429, 'daily_cap', 'The daily sending limit has been reached. Try again tomorrow.');
        }
        if ($m->sequence_key) {
            $earlier = GtmOutreachMessage::where('sub_institute_id', $tenant)->where('sequence_key', $m->sequence_key)->where('step', '<', $m->step)
                ->whereNotIn('status', ['sent', 'cancelled'])->exists();
            if ($earlier) {
                return $refuse(409, 'sequence_order', 'An earlier step of this sequence has not been sent yet.');
            }
            $firstSent = GtmOutreachMessage::where('sub_institute_id', $tenant)->where('sequence_key', $m->sequence_key)->where('status', 'sent')->min('sent_at');
            if ($firstSent && GtmActivity::where('sub_institute_id', $tenant)->where('contact_id', $contact->id)->where('direction', 'inbound')->where('occurred_at', '>=', $firstSent)->exists()) {
                return $refuse(409, 'reply_recorded', 'The contact has replied since this sequence began, so it is stopped. Cancel the remaining steps.');
            }
        }

        // The outreach gate (slice 10): one more REASON to refuse, asked after every step above and before the message is claimed or handed to the transport. It cannot
        // send; a message it blocks stays `approved` and a person sees which checks failed. Fail closed: if the gate cannot run, forSend() answers "blocked".
        $gate = app(OutreachGate::class)->forSend(fn () => app(DraftFactory::class)->gtm($m));
        if (! $gate['passed']) {
            return $refuse(422, 'gate_blocked', $gate['message']) + ['checks' => $gate['checks']];
        }

        // Atomic claim: only one caller can move approved/failed -> sending.
        $messageId = sprintf('gtm.%d.%d.%s@%s', $tenant, $m->id, bin2hex(random_bytes(6)), $this->domain($tenantSmtp));
        $claimed = DB::table('gtm_outreach_messages')->where('id', $m->id)->where('sub_institute_id', $tenant)->whereIn('status', ['approved', 'failed'])
            ->update(['status' => 'sending', 'to_email' => $contact->email, 'error' => null, 'provider_message_id' => $messageId, 'updated_at' => now()]);
        if ($claimed !== 1) {
            return ['ok' => false, 'http' => 409, 'code' => 'already_claimed', 'message' => 'This message is already being sent.'];
        }

        $unsubscribeUrl = URL::temporarySignedRoute('gtm.unsubscribe', now()->addDays(365), ['contact' => $contact->id]);
        // `{{booking_link}}` in the text becomes THIS person's own "Book a call" link (BookingLinks). What was approved is the text with the token; the hash above was checked on that.
        $body = BookingLinks::expand((string) $m->body, $tenant, (int) $contact->id);
        $text = rtrim($body)."\n\n--\nIf you would rather not receive emails from us, unsubscribe here: {$unsubscribeUrl}\n";
        // The HTML dress of the mail (the organisation's logo and name, the message, an Unsubscribe button). The plain text above goes with it as the other half of the same message.
        $html = $this->htmlBody($tenant, $m, $unsubscribeUrl, $body);

        try {
            MailSender::mailer($tenant, 'gtm_outreach')->raw($text, function ($message) use ($contact, $m, $unsubscribeUrl, $messageId, $copy, $html) {
                $message->to($contact->email, $contact->full_name)->subject($m->subject);
                if ($copy['cc'] !== []) {
                    $message->cc($copy['cc']);
                }
                if ($copy['bcc'] !== []) {
                    $message->bcc($copy['bcc']);
                }
                $headers = $message->getSymfonyMessage()->getHeaders();
                $headers->remove('Message-ID');
                $headers->addIdHeader('Message-ID', $messageId);
                $headers->addTextHeader('List-Unsubscribe', "<{$unsubscribeUrl}>");
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                if ($html !== null) {
                    $message->getSymfonyMessage()->html($html['html']);
                    if ($html['logo'] !== null) {
                        // The logo travels inside the mail (`cid:org-logo`), so it shows even where a web address would not load.
                        $message->getSymfonyMessage()->embed($html['logo']['bytes'], EmailLogo::CID, $html['logo']['mime']);
                    }
                }
            });
        } catch (\Throwable $e) {
            return $this->failed($m, $e, $scheduled, $actorId);
        }

        $copied = $copy['cc'] !== [] || $copy['bcc'] !== [];
        DB::transaction(function () use ($m, $contact, $tenant, $actorId, $text, $copy, $copied) {
            DB::table('gtm_outreach_messages')->where('id', $m->id)->update(['status' => 'sent', 'sent_at' => now(), 'next_attempt_at' => null, 'updated_at' => now()]);
            GtmActivity::create([
                'sub_institute_id' => $tenant, 'account_id' => $m->account_id, 'contact_id' => $contact->id, 'deal_id' => $m->deal_id,
                'type' => 'email', 'direction' => 'outbound', 'subject' => $m->subject, 'body' => $text, 'occurred_at' => now(), 'user_id' => $actorId,
                'metadata' => ['outreach_message_id' => $m->id, 'sequence_key' => $m->sequence_key, 'step' => $m->step] + ($copied ? ['cc' => $copy['cc'], 'bcc' => $copy['bcc']] : []),
            ]);
        });
        $this->attempt($m, 'sent', 'sent', 'Accepted by the mail server.'.($copied ? ' Copied to '.count($copy['cc']).' in Cc and '.count($copy['bcc']).' in Bcc.' : ''), $scheduled, $actorId, true);
        GtmAudit::record('gtm.outreach.sent', $tenant, 'gtm_outreach_messages', $m->id, $actorId, ['contact_id' => $contact->id, 'step' => $m->step, 'scheduled' => $scheduled] + ($copied ? ['cc' => count($copy['cc']), 'bcc' => count($copy['bcc'])] : []));

        return ['ok' => true, 'http' => 200, 'code' => 'sent', 'message' => 'Sent.'];
    }

    /**
     * Record and apply the consequence of a failed send. Transient and rate-limited failures of a SCHEDULED
     * send go back to `approved` with a retry time (bounded by SendFailure::backoff); everything else is `failed`.
     *
     * @return array{ok: false, http: int, code: string, message: string, kind: string, retry_at: ?string}
     */
    private function failed(GtmOutreachMessage $m, \Throwable $e, bool $scheduled, ?int $actorId): array
    {
        $tenant = (int) $m->sub_institute_id;
        $error = $this->safe($e->getMessage());
        $c = SendFailure::classify($e->getMessage());
        $attempts = (int) DB::table('gtm_outreach_messages')->where('id', $m->id)->value('attempts') + 1;
        $retryAt = null;

        if ($scheduled && $c['kind'] === 'transient') {
            $wait = SendFailure::backoff($attempts);
            $retryAt = $wait === null ? null : now()->addMinutes($wait);
        } elseif ($scheduled && $c['kind'] === 'rate_limited' && $attempts < 8) {
            $retryAt = now()->addMinutes((int) $c['retry_after_minutes']);
        }

        DB::table('gtm_outreach_messages')->where('id', $m->id)->update($retryAt
            ? ['status' => 'approved', 'error' => $error, 'next_attempt_at' => $retryAt, 'attempts' => $attempts, 'last_attempt_at' => now(), 'updated_at' => now()]
            : ['status' => 'failed', 'error' => $error, 'next_attempt_at' => null, 'attempts' => $attempts, 'last_attempt_at' => now(), 'updated_at' => now()]);
        $this->attempt($m, $retryAt ? 'retry' : 'failed', $c['kind'].($c['code'] ? ":{$c['code']}" : ''), $error, $scheduled, $actorId, false, $attempts);
        GtmAudit::record('gtm.outreach.send_failed', $tenant, 'gtm_outreach_messages', $m->id, $actorId, ['error' => $error, 'kind' => $c['kind'], 'will_retry' => $retryAt !== null, 'attempt' => $attempts]);

        $http = match ($c['kind']) { 'rate_limited' => 429, 'auth' => 502, default => 502 };

        return ['ok' => false, 'http' => $http, 'code' => 'send_failed', 'message' => "The email could not be sent: {$error}", 'kind' => $c['kind'], 'retry_at' => $retryAt?->toDateTimeString()];
    }

    private function attempt(GtmOutreachMessage $m, string $outcome, string $code, string $detail, bool $scheduled, ?int $actorId, bool $counts, ?int $attemptNo = null): void
    {
        if ($counts) {
            DB::table('gtm_outreach_messages')->where('id', $m->id)->increment('attempts', 1, ['last_attempt_at' => now()]);
        }
        $n = $attemptNo ?? (int) DB::table('gtm_outreach_messages')->where('id', $m->id)->value('attempts');
        DB::table('gtm_outreach_attempts')->insert([
            'sub_institute_id' => (int) $m->sub_institute_id, 'message_id' => $m->id, 'attempt' => min(255, max(1, $n)), 'outcome' => $outcome,
            'code' => mb_substr($code, 0, 40), 'detail' => mb_substr($detail, 0, 400), 'scheduled' => $scheduled, 'actor_id' => $actorId, 'created_at' => now(),
        ]);
    }

    private function sentToday(int $tenant): int
    {
        return GtmOutreachMessage::where('sub_institute_id', $tenant)->where('status', 'sent')->where('sent_at', '>=', now()->startOfDay())->count();
    }

    /** Why the unsubscribe link in an email would not work for a real recipient, or null. */
    public function unsubscribeProblem(): ?string
    {
        if (config('gtm.outreach.allow_local_unsubscribe')) {
            return null;
        }
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $local = $host === '' || in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.test')
            || (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));

        return $local
            ? "Every email carries an unsubscribe link built from APP_URL ({$host}), which a recipient cannot reach. Set APP_URL to the public API address before sending to real contacts."
            : null;
    }

    /** The domain used in generated Message-IDs: the sender's own, so replies thread back to us. */
    private function domain(?object $tenantSmtp = null): string
    {
        $from = $tenantSmtp !== null && ! empty($tenantSmtp->gmail) ? (string) $tenantSmtp->gmail : (string) config('mail.from.address');

        return str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : 'gtm.local';
    }

    /**
     * The HTML of the mail in the organisation's chosen design with its own logo and name, and the logo file to attach (null: the layout then uses the logo's web address), or null (the mail
     * then goes as plain text) when it cannot be built: dressing a mail never stops it.
     *
     * @return array{html: string, logo: ?array{bytes: string, mime: string}}|null
     */
    private function htmlBody(int $tenant, GtmOutreachMessage $m, string $unsubscribeUrl, string $body): ?array
    {
        try {
            $look = EmailLayoutSettings::for($tenant);
            $brand = app(\App\Domain\AI\Templates\OrganisationBranding::class)->for($tenant);
            $logo = EmailLogo::load($brand);
            if ($logo !== null) {
                $brand['logo_url'] = 'cid:'.EmailLogo::CID;
            }

            return ['logo' => $logo, 'html' => EmailLayout::render($brand, $look['design'], $look['accent'], (string) $m->subject, $body, $unsubscribeUrl, $look['footer_note'])];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Never put credentials or long provider dumps into a stored error. */
    private function safe(string $message): string
    {
        $message = preg_replace('/(password|passwd|pwd|token|secret)\s*[=:]\s*\S+/i', '$1=[redacted]', $message) ?? $message;
        $password = (string) config('mail.mailers.smtp.password');
        if ($password !== '') {
            $message = str_replace($password, '[redacted]', $message);
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', $message) ?? $message), 0, 400);
    }
}
