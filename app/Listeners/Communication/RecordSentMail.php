<?php

namespace App\Listeners\Communication;

use App\Domain\Communication\Seam\MailSeam;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Laravel tells this listener AFTER the mail server accepted a mail: the ledger rows opened for it move to `accepted` (never to "delivered": a mail server's "250
 * OK" says it took the message, not that anybody has it).
 *
 * It never throws, and the reason is not tidiness: this event fires AFTER the server accepted the mail, so an exception here would travel back to the caller, which
 * (a queued job, a retrying sender) would send the same mail a second time. Registered by listener discovery; see GuardOutgoingMail.
 */
final class RecordSentMail
{
    public function handle(MessageSent $event): void
    {
        try {
            $original = $event->sent->getOriginalMessage();

            if ($original instanceof Email) {
                (new MailSeam())->after($original, $event->sent->getMessageId());
            }
        } catch (Throwable $e) {
            Log::warning('communication.seam.record_sent_failed', ['error' => class_basename($e)]);
        }
    }
}
