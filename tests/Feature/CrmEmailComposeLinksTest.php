<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsOutreachWorld;
use Tests\TestCase;

/**
 * `POST /api/crm/emails/compose` with the optional second link `alsoLinked` (chain effort, W1: a quote e-mail is shown on the contact AND on the opportunity).
 *
 * The first link (`linkedType` / `linkedId`) is THE link of the email and stays so: the recipient's opt-out and the unsubscribe link are keyed on it, exactly as before; the second only makes
 * the email show on that record too. Nothing changes for a caller that does not send `alsoLinked`.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite (every table from the real migration files, see BuildsOutreachWorld), real users with real rights. Nothing here can deliver mail:
 * with sending OFF (the default of every test here) the email stays Queued; the one test that switches sending on points the default mailer at Laravel's in-memory `array` transport (the "capture"
 * mailer), proves that first, and sends only to an example.test address.
 */
class CrmEmailComposeLinksTest extends TestCase
{
    use BuildsOutreachWorld;

    private const EMAIL_TEMPLATES = '/module/crm/support/email-templates';

    /** @var array{id: int, h: array<string, string>} */
    private array $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOutreachWorld();
        // the email list joins the templates table (a plain compose names no template)
        (require base_path('database/migrations/2026_11_24_084200_create_crm_email_templates_table.php'))->up();
        DB::table('tblmenumaster_g2g')->insert(['id' => 530, 'menu_name' => 'Email Templates', 'access_link' => self::EMAIL_TEMPLATES]);
        $this->writer = $this->user([self::EMAIL_TEMPLATES => ['view', 'add']], self::T);
        config(['crm.email_sending_enabled' => false]);
    }

    // ---- helpers ----

    /** @return array{0: int, 1: int, 2: int} [organisation, contact, opportunity] of the tenant, the contact in the organisation */
    private function records(int $tenant = self::T): array
    {
        $org = $this->makeOrganization($tenant);
        $contact = $this->makeContact($tenant, ['organization_id' => $org, 'email' => 'person.' . uniqid() . '@example.test']);
        $opportunity = (int) DB::table('crm_opportunities')->insertGetId(['organization_id' => $org, 'sub_institute_id' => $tenant]);

        return [$org, $contact, $opportunity];
    }

    /** @param array<string, mixed> $extra */
    private function compose(int $contact, array $extra = [])
    {
        return $this->postJson('/api/crm/emails/compose', $extra + [
            'subject' => 'Your quote', 'body' => self::CLEAN_BODY, 'toAddress' => 'person@example.test', 'linkedType' => 'CONTACT', 'linkedId' => $contact,
        ], $this->writer['h']);
    }

    /** @return list<array{0: string, 1: int}> the links of an email, in the order they were written */
    private function links(int $emailId): array
    {
        return DB::table('crm_email_links')->where('email_id', $emailId)->orderBy('id')->get(['linked_type', 'linked_id'])->map(fn ($l) => [$l->linked_type, (int) $l->linked_id])->all();
    }

    // ---- the second link ----

    public function test_without_also_linked_the_email_has_its_one_link_as_before(): void
    {
        [, $contact] = $this->records();

        $emailId = (int) $this->compose($contact)->assertCreated()->assertJsonPath('message', 'Email queued.')->assertJsonPath('data.status', 'Queued')->json('data.id');

        $this->assertSame([['CONTACT', $contact]], $this->links($emailId));
    }

    public function test_also_linked_adds_a_second_link_and_the_first_stays_the_first(): void
    {
        [, $contact, $opportunity] = $this->records();

        $emailId = (int) $this->compose($contact, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY', 'linkedId' => $opportunity]])->assertCreated()->json('data.id');

        $this->assertSame([['CONTACT', $contact], ['OPPORTUNITY', $opportunity]], $this->links($emailId), 'the primary link is written first and is still the contact');
        // the email now shows on both records (the cross-entity list the per-record Emails tabs are built on)
        foreach ([['CONTACT', $contact], ['OPPORTUNITY', $opportunity]] as [$type, $id]) {
            $found = collect($this->getJson("/api/crm/emails?linked_type={$type}&linked_id={$id}", $this->writer['h'])->assertOk()->json('data.items'))->pluck('id')->all();
            $this->assertSame([(string) $emailId], $found, "the email is on the {$type}");
        }
    }

    public function test_the_same_record_named_twice_is_one_link(): void
    {
        [, $contact] = $this->records();

        $emailId = (int) $this->compose($contact, ['alsoLinked' => ['linkedType' => 'CONTACT', 'linkedId' => $contact]])->assertCreated()->json('data.id');

        $this->assertSame([['CONTACT', $contact]], $this->links($emailId));
    }

    public function test_an_empty_also_linked_is_no_second_link(): void
    {
        [, $contact] = $this->records();

        $emailId = (int) $this->compose($contact, ['alsoLinked' => []])->assertCreated()->json('data.id');

        $this->assertSame([['CONTACT', $contact]], $this->links($emailId));
    }

    public function test_a_second_record_that_is_missing_or_belongs_to_another_organisation_is_refused_and_nothing_is_written(): void
    {
        [, $contact] = $this->records();
        [, , $foreignOpportunity] = $this->records(self::T2);
        $deleted = (int) DB::table('crm_opportunities')->insertGetId(['sub_institute_id' => self::T, 'deleted_at' => now()]);

        foreach ([999999, $foreignOpportunity, $deleted] as $id) {
            $this->compose($contact, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY', 'linkedId' => $id]])->assertStatus(422)->assertJsonPath('message', 'The second linked record was not found.');
        }

        $this->assertSame(0, DB::table('crm_emails')->count(), 'no email was written');
        $this->assertSame(0, DB::table('crm_email_links')->count(), 'no link was written');
    }

    public function test_a_second_link_of_the_wrong_shape_is_refused(): void
    {
        [, $contact, $opportunity] = $this->records();

        $this->compose($contact, ['alsoLinked' => 'OPPORTUNITY'])->assertStatus(422);
        $this->compose($contact, ['alsoLinked' => ['linkedType' => 'COMPANY', 'linkedId' => $opportunity]])->assertStatus(422);
        $this->compose($contact, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY']])->assertStatus(422);
        $this->compose($contact, ['alsoLinked' => ['linkedId' => $opportunity]])->assertStatus(422);
        $this->compose($contact, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY', 'linkedId' => 'abc']])->assertStatus(422);

        $this->assertSame(0, DB::table('crm_emails')->count());
    }

    // ---- the opt-out and the unsubscribe stay keyed on the first link ----

    public function test_the_opt_out_and_the_send_are_decided_by_the_first_link_never_the_second(): void
    {
        $this->sendingOn();
        DB::table('crm_email_links')->delete();

        // the person has NOT opted out, but the company the deal belongs to has: the second link does not matter, the email goes
        [$org, $contact, $opportunity] = $this->records();
        DB::table('crm_organizations')->where('id', $org)->update(['email_opt_out' => 1]);
        $sent = $this->compose($contact, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY', 'linkedId' => $opportunity]])->assertCreated();
        $sent->assertJsonPath('data.status', 'Sent');
        $this->assertSame(1, $this->captured(), 'the email reached the in-memory transport once');
        $this->assertSame([['CONTACT', $contact], ['OPPORTUNITY', $opportunity]], $this->links((int) $sent->json('data.id')));

        // the person HAS opted out: refused, whatever the second link is; the email stays Queued and nothing more reaches the transport
        [, $optedOut, $other] = $this->records();
        DB::table('crm_contacts')->where('id', $optedOut)->update(['email_opt_out' => 1]);
        $held = $this->compose($optedOut, ['alsoLinked' => ['linkedType' => 'OPPORTUNITY', 'linkedId' => $other]])->assertCreated();
        $held->assertJsonPath('data.status', 'Queued')->assertJsonPath('message', 'This recipient has opted out of emails. Nothing was sent.');
        $this->assertSame(1, $this->captured(), 'still only the first email');
    }
}
