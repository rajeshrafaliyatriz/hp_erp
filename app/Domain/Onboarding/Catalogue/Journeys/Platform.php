<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * PLATFORM: the shared services every module uses (central page only).
 *
 * CONTRACT CONFLICT, REPORTED TO THE LEAD: every gate below is a hidden menu row (`status = 0`, they only anchor rights; the sidebar never shows them). CONTRACT.md section 2
 * says a gate must be a `status = 1` row, which would hide this whole journey from everyone. The existing code treats these rows by link and right alone (`MenuRight::idForAccessLink`
 * plus `MenuRight::can`, as `platformright:` and `displayPlatformServicesRightsG2g` do), so the engine needs one rule: a gate link that starts with `/platform-services/`, `/settings?s=audit`
 * or `/documents` is a rights anchor and does not need `status = 1`. `onboarding:verify-catalogue` reports these as "hidden anchor", not as a failure.
 *
 * Where the link the person opens differs from the gate row (the audit log page is `/platform-services/audit-log`, its right is on `/settings?s=audit`), `actionLink` is the page and
 * `gate` is the right.
 */
final class Platform
{
    private const COMMUNICATION = '/platform-services/communication';

    private const WORKFLOWS = '/platform-services/my-workflows';

    private const FIELDS = '/platform-services/fields-configuration';

    private const PROCESS = '/platform-services/add-process';

    private const DOCUMENTS = '/documents';

    private const AUDIT_RIGHT = '/settings?s=audit';

    public static function journey(): Journey
    {
        return new Journey('platform', 'Platform', 'Email, workflows, forms, documents and audit', [
            new Step(
                key: 'platform.email_account',
                kind: 'setup',
                scope: 'org',
                title: 'Connect an email account',
                why: 'Notices and reminders from the system need an email account to send from.',
                doneWhen: 'An email account with its password is saved',
                gate: Gate::edit(self::COMMUNICATION),
                actionLabel: 'Open communication',
                actionLink: self::COMMUNICATION,
                audience: ['administrator'],
                proof: Proof::fields('smtp_details', ['gmail', 'password']),
            ),
            new Step(
                key: 'platform.workflow',
                kind: 'setup',
                scope: 'org',
                title: 'Create your first workflow',
                why: 'A workflow does a routine job for you whenever something happens in the system.',
                doneWhen: 'At least one workflow exists',
                gate: Gate::add(self::WORKFLOWS),
                actionLabel: 'Open workflows',
                actionLink: '/platform-services/workflow',
                audience: ['administrator'],
                proof: Proof::rows('g2g_automation', 1, noun: 'workflow'),
                skippable: true,
            ),
            new Step(
                key: 'platform.field',
                kind: 'setup',
                scope: 'org',
                title: 'Add your own question to a form',
                why: 'Your own questions let each form collect what only your organisation needs.',
                doneWhen: 'At least one question of your own exists',
                gate: Gate::add(self::FIELDS),
                actionLabel: 'Open field settings',
                actionLink: self::FIELDS,
                audience: ['administrator'],
                // Custom questions are the rows of the field list that name their organisation in `origin_sub_institute_id`; the standard questions carry no organisation.
                proof: Proof::rows('g2g_field_meta', 1, 'origin_sub_institute_id', null, noun: 'question of your own'),
                skippable: true,
            ),
            new Step(
                key: 'platform.process',
                kind: 'setup',
                scope: 'org',
                title: 'Build your first process',
                why: 'A process lays out the steps of a routine from start to finish.',
                doneWhen: 'At least one process exists',
                gate: Gate::add(self::PROCESS),
                actionLabel: 'Open process builder',
                actionLink: self::PROCESS,
                audience: ['administrator'],
                proof: Proof::rows('g2g_process', 1, softDelete: null, noun: 'process/processes'),
                skippable: true,
            ),
            new Step(
                key: 'platform.document',
                kind: 'use',
                scope: 'user',
                title: 'Upload your first document',
                why: 'Documents you upload are filed, searchable and shared only as you choose.',
                doneWhen: 'You have uploaded at least one document',
                gate: Gate::view(self::DOCUMENTS),
                actionLabel: 'Open document library',
                actionLink: self::DOCUMENTS,
                audience: ['*'],
                // `owner_id` is not always a person on this table; `created_by` is the one that holds the uploader.
                proof: Proof::rows('document_library', 1, userColumn: 'created_by', noun: 'document'),
            ),
            new Step(
                key: 'platform.audit',
                kind: 'use',
                scope: 'user',
                title: 'Look at your audit trail',
                why: 'The audit trail shows who changed what, and when.',
                doneWhen: 'You have confirmed that you looked at it',
                gate: Gate::view(self::AUDIT_RIGHT),
                actionLabel: 'Open audit log',
                actionLink: '/platform-services/audit-log',
                audience: ['administrator', 'auditor'],
                // Looking at a page leaves no trace in the data, so only an acknowledgement can complete this one.
                proof: Proof::manual(),
            ),
        ]);
    }
}
