<?php

namespace App\Domain\Communication\Account;

use App\Support\MailSenderModules;

/**
 * Two vocabularies name "a module" and they must not be mixed up (CONTRACT.md section 3.2).
 *
 *   - The MESSAGE module (`hrms`, `talent`, `lms`, `competency`, `task`, `crm`, `organization`): who owns a message type, and the `?module=` rights scope of the API.
 *   - The MAILBOX module (`hrit_management`, `talent_recruitment`, `crm`, `gtm_outreach`, `report_builder`, `ai_reports`, `default`): the key of a row in `smtp_details`
 *     (`MailSenderModules::OPTIONS`), which is what an organisation chooses a mailbox FOR.
 *
 * A message belongs to a message module; the resolver picks the mailbox of the matching mailbox module, else the organisation default. LMS, Competency and Task have no
 * mailbox of their own today, so they use the default: exactly what `MailSender::mailer()` already does for a module without a row.
 */
final class ModuleMap
{
    /** message module => mailbox module */
    private const MAILBOX = [
        'hrms' => 'hrit_management',
        'talent' => 'talent_recruitment',
        'crm' => 'crm',
        'gtm' => 'gtm_outreach',
        'reports' => 'report_builder',
        'ai' => 'ai_reports',
    ];

    /** The mailbox module a message of this module is sent through (`default` when the module has no mailbox of its own). */
    public static function mailbox(string $messageModule): string
    {
        return self::MAILBOX[$messageModule] ?? MailSenderModules::DEFAULT;
    }

    /** The message modules that use this mailbox module (for the "used by" column; the default mailbox serves everything that has no row of its own). */
    public static function messageModules(string $mailboxModule): array
    {
        return array_keys(array_filter(self::MAILBOX, static fn (string $box) => $box === $mailboxModule));
    }

    /** A plain label for a mailbox module, as the existing Settings > Delivery screen words it. */
    public static function mailboxLabel(string $mailboxModule): string
    {
        return MailSenderModules::OPTIONS[$mailboxModule] ?? $mailboxModule;
    }

    /** @return list<string> every mailbox module key, `default` first */
    public static function mailboxModules(): array
    {
        return array_keys(MailSenderModules::OPTIONS);
    }
}
