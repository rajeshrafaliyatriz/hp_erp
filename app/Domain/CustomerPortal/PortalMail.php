<?php

namespace App\Domain\CustomerPortal;

use App\Support\MailGate;
use App\Support\MailSender;
use Illuminate\Support\Facades\Log;

/**
 * The only e-mail the portal sends: the invitation and the password-reset link (docs/customer-portal/CONTRACT.md section 3).
 *
 * It goes out the way the employee invitation does (the organisation's own mail account through MailSender, only when MailGate allows that organisation) and NOT
 * through the Communication system: that system keeps what it sends in a message ledger, and a link that sets a password must not be stored there.
 * Nothing is sent unless the portal has an address (PORTAL_URL) to put in the link.
 */
final class PortalMail
{
    /** May a portal e-mail leave for this organisation? */
    public static function canSend(int $tenant): bool
    {
        return config('portal.url') !== null && MailGate::allowedForTenant($tenant);
    }

    /** @return bool whether the message was handed to the mail server */
    public static function invite(int $tenant, string $to, ?string $name, string $supplier, string $url, int $hours, string $kind): bool
    {
        $supplier = self::line($supplier);
        $greeting = 'Hello ' . (self::line((string) $name) ?: 'there') . ',';

        if ($kind === 'reset') {
            return self::send($tenant, $to, "Set a new password for the {$supplier} customer portal", implode("\n\n", [
                $greeting,
                "{$supplier} has sent you a link to set a new password for the customer portal.",
                $url,
                "The link works once and expires in {$hours} hours.",
                'If you were not expecting this, you can ignore this e-mail: nothing changes until the link is used.',
            ]));
        }

        return self::send($tenant, $to, "Your {$supplier} customer portal account", implode("\n\n", [
            $greeting,
            "{$supplier} has given you access to their customer portal, where you can follow your products, raise support requests and see your quotations and invoices.",
            'Choose your password here:',
            $url,
            "The link works once and expires in {$hours} hours.",
            'If you were not expecting this, you can ignore this e-mail.',
        ]));
    }

    public static function reset(int $tenant, string $to, ?string $name, string $supplier, string $url, int $hours): bool
    {
        $supplier = self::line($supplier);

        return self::send($tenant, $to, "Reset your {$supplier} customer portal password", implode("\n\n", [
            'Hello ' . (self::line((string) $name) ?: 'there') . ',',
            'Somebody asked to reset the password of your customer portal account. If it was you, choose a new one here:',
            $url,
            'The link works once and expires in ' . ($hours === 1 ? '1 hour' : "{$hours} hours") . '.',
            'If it was not you, ignore this e-mail: your password stays as it is.',
        ]));
    }

    private static function send(int $tenant, string $to, string $subject, string $body): bool
    {
        if (! self::canSend($tenant)) {
            return false;
        }

        try {
            MailSender::mailer($tenant)->raw($body, function ($message) use ($to, $subject) {
                $message->to($to)->subject($subject);
            });

            return true;
        } catch (\Throwable $e) {
            // The class only: a mail server's message can repeat the address and the link.
            Log::warning('Customer Portal e-mail could not be sent.', ['tenant' => $tenant, 'error' => $e::class]);

            return false;
        }
    }

    /** One line: a name is never able to add a second line to a subject or a header. */
    private static function line(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }
}
