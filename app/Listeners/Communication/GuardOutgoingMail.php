<?php

namespace App\Listeners\Communication;

use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Store\Settings;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Laravel asks this listener just before ANY e-mail leaves the application; returning `false` cancels the send (Mailer::shouldSendMessage uses events->until()).
 * Registered by Laravel's listener discovery (a `handle` method under app/Listeners): do not also register it by hand, the ledger would get two rows per mail.
 *
 * It never throws: an exception here would break a send that a person is waiting for. If it fails while the safety floor is ENFORCING it answers "cancel" (fail
 * closed: better a mail that did not leave on a developer machine than one that reached a real person); otherwise it lets the mail go exactly as before.
 */
final class GuardOutgoingMail
{
    public function handle(MessageSending $event): ?bool
    {
        try {
            return (new MailSeam())->before($event->message, $event->data) ? null : false;
        } catch (Throwable $e) {
            Log::warning('communication.seam.guard_failed', ['error' => class_basename($e)]);

            try {
                return Settings::floor()['state'] === 'enforce' ? false : null;
            } catch (Throwable) {
                return null;
            }
        }
    }
}
