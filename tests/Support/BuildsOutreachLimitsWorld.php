<?php

namespace Tests\Support;

use App\Domain\Gtm\GtmOutreachMessage;
use App\Domain\MasterSetup\Areas\OutreachLimitsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\OutreachLimits;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The world the Outreach limits tests run in: the outreach world of the two mailers (every table from the real migration files, the in-memory `capture` mailer that only appends to a PHP
 * array, no tenant SMTP profile) plus the REAL migration of the policy table, and the helpers that put an organisation's limits in it, build a recipient and put messages "already sent"
 * into either mailer's table.
 *
 * NOTHING HERE CAN DELIVER MAIL. See BuildsOutreachWorld: `sendingOn()` points the default mailer at the in-memory transport and proves it before anything is switched on. A test that
 * moves the clock calls `at()` and puts `Carbon::setTestNow()` back in its own `tearDown()`.
 *
 * The organisation's clock is Asia/Kolkata (UTC+05:30) unless a test says otherwise, so 22:00 there is 16:30 UTC.
 */
trait BuildsOutreachLimitsWorld
{
    use BuildsOutreachWorld;

    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const LONG_AGO = '2020-01-01';

    protected function buildOutreachLimitsWorld(): void
    {
        $this->buildOutreachWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** Put the clock at a moment, given in UTC. */
    protected function at(string $utc): CarbonImmutable
    {
        $moment = CarbonImmutable::parse($utc, 'UTC');
        Carbon::setTestNow($moment);

        return $moment;
    }

    /**
     * Save the organisation's limits as its own version, cleaned by the area itself so only values a person could really save are ever used. Replaces any earlier version
     * (the test's own reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveLimits(array $payload, int $tenant = self::T): array
    {
        $clean = (new OutreachLimitsArea())->normalise($tenant, $payload);
        $this->forgetLimits($tenant);
        (new PolicyStore())->append($tenant, OutreachLimits::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LONG_AGO, self::LONG_AGO, null, 1);

        return $clean;
    }

    protected function forgetLimits(int $tenant = self::T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();
    }

    /** @return array{0: int, 1: string} [GTM contact id, address]: a GTM contact with a CRM contact of the same address (the outreach gate maps one to the other) */
    protected function gtmContact(?string $email = null, int $tenant = self::T): array
    {
        $email ??= 'person.' . uniqid() . '@example.test';
        $this->makeContact($tenant, ['email' => $email]);

        return [$this->makeGtmContact($tenant, ['email' => $email]), $email];
    }

    /** An Outreach message that has already gone to this contact, `$at` (the test clock's now by default): status sent, the address it was sent to recorded. */
    protected function sentOutreach(int $contactId, string $email, ?CarbonInterface $at = null, int $tenant = self::T): GtmOutreachMessage
    {
        $at ??= now();

        return $this->makeGtmMessage($tenant, $contactId, ['status' => 'sent', 'sent_at' => $at->format('Y-m-d H:i:s'), 'to_email' => $email]);
    }

    /** A CRM email that has already gone to this address, `$at` (now by default): status Sent. */
    protected function sentCrm(string $email, ?CarbonInterface $at = null, int $tenant = self::T): object
    {
        $at ??= now();
        $lead = $this->makeLead($tenant, ['email' => $email]);

        return $this->makeCrmEmail($tenant, 'LEAD', $lead, ['to_address' => $email, 'status' => 'Sent', 'sent_at' => $at->format('Y-m-d H:i:s')]);
    }

    /** A CRM email waiting to go to this address (status Queued) and the lead it is linked to. @return array{0: object, 1: int} [email row, lead id] */
    protected function queuedCrm(string $email, int $tenant = self::T): array
    {
        $lead = $this->makeLead($tenant, ['email' => $email]);

        return [$this->makeCrmEmail($tenant, 'LEAD', $lead, ['to_address' => $email]), $lead];
    }
}
