<?php

namespace App\Domain\Communication\Driver;

use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Seam\SendContext;
use App\Support\MailSender;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * E-mail through an organisation's own mailbox (`smtp:<profile id>`) or, when the mail gate allows it, the platform's own mail server (`platform:smtp`).
 *
 * It builds the mailer the way every existing send site does (`MailSender::mailerForRow`: the saved, encrypted password, the profile's from address, the stamped name), so the seam
 * under it sees the same mail it has always seen. A mailbox row is used only if it belongs to the message's own organisation or to its group (`DriverMessage::mayUseAccountOf`): an
 * account key is never trusted just because it was handed in.
 *
 * What it can say: `accepted` (the server's 250: the mail server TOOK the mail; whether it reached the inbox nobody tells us, so this is never "delivered"), `failed` (a refusal or a
 * connection that never got going), `unknown` (the connection dropped or timed out AFTER we may have sent the message), `held` (the safety floor cancelled it at the last moment).
 */
final class SmtpDriver implements Driver
{
    /** @param (Closure(object, string): object)|null $mailerFor test seam: the profile row and the mailbox module in, something with raw() out */
    public function __construct(private readonly ?Closure $mailerFor = null)
    {
    }

    public function send(DriverMessage $message): DriverResult
    {
        try {
            $mailer = $this->mailer($message);
        } catch (Throwable) {
            return DriverResult::failed('The saved mailbox could not be opened. Save its password again and try once more.');
        }

        if ($mailer instanceof DriverResult) {
            return $mailer;
        }

        try {
            $sent = SendContext::run(static fn () => $mailer->raw($message->body, static function ($m) use ($message): void {
                $m->to($message->to, $message->toName ?: null)->subject($message->subject ?? '');
            }));
        } catch (Throwable $e) {
            return $this->classify($e);
        }

        if ($sent === null) {
            return DriverResult::held('The safety floor held this message at the last moment: this server only sends to the test recipients.');
        }

        return DriverResult::accepted(is_callable([$sent, 'getMessageId']) ? (string) $sent->getMessageId() : null);
    }

    /** @return object|DriverResult a mailer, or the result that explains why there is none */
    private function mailer(DriverMessage $message): object
    {
        if ($message->accountKey === 'platform:smtp') {
            return Mail::mailer();
        }

        if (preg_match('/^smtp:(\d+)$/', $message->accountKey, $found) !== 1) {
            return DriverResult::failed('This is not a mailbox this system knows how to send through.');
        }

        $row = DB::table('smtp_details')->where('id', (int) $found[1])->whereNull('deleted_at')->first();

        if ($row === null || ! $message->mayUseAccountOf((int) $row->sub_institute_id)) {
            return DriverResult::failed('That mailbox is not available to this organisation any more.');
        }

        return $this->mailerFor !== null ? ($this->mailerFor)($row, $message->module) : MailSender::mailerForRow($row, $message->module);
    }

    private function classify(Throwable $e): DriverResult
    {
        $text = $e->getMessage();

        // The connection dropped or went quiet: the mail server may or may not have taken the message. Never retried blindly.
        if (preg_match('/timed? ?out|timeout|connection (was )?(reset|closed|lost)|unexpected eof|broken pipe/i', $text) === 1) {
            return DriverResult::unknown('The mail server stopped answering, so we cannot tell whether it took the message. Check with the mail provider before sending it again.');
        }

        // A reply in the 5xx range, a refused login or a certificate problem will not get better by asking again; anything else (could not connect, a 4xx) may.
        $permanent = preg_match('/\b5\d\d\b|authenticat|credential|login|certificate|password/i', $text) === 1;

        return DriverResult::failed('The mail server did not take the message: ' . (Redact::text($text, 200) ?? 'no reason was given') . '.', ! $permanent);
    }
}
