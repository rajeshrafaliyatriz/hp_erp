<?php

namespace App\Domain\Communication\Send;

use App\Domain\Communication\Resolve\World;

/**
 * Two facts the pure resolver is told about rather than looking up: what a channel requires of the template (CONTRACT.md section 5, step 8), and the existing e-mail valve.
 * Shared by Communicator (when a message is made) and Attempt (when it is sent), so the two can never disagree.
 */
final class Gates
{
    /**
     * @param  array<string, mixed>|null  $template  the effective template as Templates::effective() returns it
     * @return array{dlt?: bool, whatsapp_approved?: bool}
     */
    public static function compliance(string $channel, ?array $template): array
    {
        $c = (array) ($template['compliance'] ?? []);

        return match ($channel) {
            // Indian carriers require the registered entity, header and template ids on every promotional or transactional text
            'sms' => ['dlt' => ! empty($c['dlt_entity_id']) && ! empty($c['dlt_header']) && ! empty($c['dlt_template_id'])],
            // WhatsApp only sends a template Meta approved beforehand
            'whatsapp' => ['whatsapp_approved' => ($c['wa_approval'] ?? null) === 'approved'],
            default => [],
        };
    }

    /**
     * `MailGate` is the platform's own valve on outgoing e-mail, consulted first on every existing path. Communicator never loosens it: an e-mail for an organisation the gate does not
     * allow is not sent, whatever its mode says. A sentence when it stops the message, else null.
     */
    public static function mailGateRefusal(World $world, string $channel): ?string
    {
        return $channel === 'email' && ! $world->mailGateAllowsTenant
            ? 'Outgoing e-mail is switched off for this organisation on this server, so the message was not sent.'
            : null;
    }
}
