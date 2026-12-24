<?php

namespace Tests\Feature\OrgProfile;

use App\Domain\OrgProfile\OrgSchema;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE REGISTERED ADDRESS IN SIX PARTS, through the profile's own two routes (`GET` and `POST api/organization/profile`).
 *
 * Read: the parts come from the six columns while those still say what `registered_address` says; otherwise the old text is read against the geo master (here the small
 * hand-made catalogue in tests/Fixtures/geo: Gujarat with Ahmedabad, Surat and Vadodara) and the answer says `parsed: true`.
 * Write: the parts arrive, the text is joined from them; only a text arrives (an old client) and the parts follow it.
 * Both: nothing fails on a host that has not run the migration yet.
 */
class OrganizationProfileAddressTest extends TestCase
{
    use BuildsOrgProfileWorld;

    private const PROFILE = '/api/organization/profile';

    protected function tearDown(): void
    {
        $this->tearDownOrgProfileWorld();
        parent::tearDown();
    }

    /** @return array<string, ?string> */
    private function parts(?string $line1 = null, ?string $line2 = null, ?string $city = null, ?string $state = null, ?string $postal = null, ?string $country = null): array
    {
        return ['line1' => $line1, 'line2' => $line2, 'city' => $city, 'state' => $state, 'postal_code' => $postal, 'country_code' => $country];
    }

    /** The keys a screen sends for the six parts. @return array<string, string> */
    private function sent(string $line1 = '', string $line2 = '', string $city = '', string $state = '', string $postal = '', string $country = ''): array
    {
        return [
            'registered_address_line1' => $line1, 'registered_address_line2' => $line2, 'registered_city' => $city, 'registered_state' => $state,
            'registered_postal_code' => $postal, 'registered_country_code' => $country,
        ];
    }

    /** @return array<string, mixed> the profile read as an administrator */
    private function show(): array
    {
        $this->flushHeaders();

        return $this->withHeaders($this->admin()['h'])->getJson(self::PROFILE)->assertOk()->json('data');
    }

    // ─── reading ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_no_profile_has_no_parts(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);

        $data = $this->show();

        $this->assertNull($data['profile']);
        $this->assertNull($data['registered_address_parts']);
    }

    public function test_an_address_that_was_never_entered_is_six_nulls_and_not_parsed(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation();

        $data = $this->show();

        $this->assertSame($this->parts() + ['parsed' => false], $data['registered_address_parts']);
    }

    public function test_the_old_text_is_read_against_the_geo_master_and_says_it_was_parsed(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        // The screenshot's text: no second line, "Adajan Patiya" is neither the city nor the state.
        $this->organisation(over: ['registered_address' => 'Shop 4, Sunrise Complex, Adajan Patiya, Surat, Gujarat']);

        $data = $this->show();

        $this->assertSame($this->parts('Shop 4, Sunrise Complex', 'Adajan Patiya', 'Surat', 'Gujarat', null, 'IN') + ['parsed' => true], $data['registered_address_parts']);
        // The screen's service hands on `data.profile` and no other key of `data`: the parts ride on it as well.
        $this->assertSame($data['registered_address_parts'], $data['profile']['registered_address_parts']);
        $this->assertSame('Shop 4, Sunrise Complex, Adajan Patiya, Surat, Gujarat', $data['profile']['registered_address'], 'the old text is still returned as it was');
    }

    public function test_a_text_the_geo_master_cannot_confirm_stays_whole_in_line_one(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation(over: ['registered_address' => 'Near Station Road, Somewhere']);

        $this->assertSame($this->parts('Near Station Road, Somewhere') + ['parsed' => true], $this->show()['registered_address_parts']);
    }

    public function test_the_columns_are_returned_as_they_are_stored_while_they_still_join_to_the_text(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation(over: [
            'registered_address' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India',
            'registered_address_line1' => 'Plot 12', 'registered_address_line2' => 'Ring Road', 'registered_city' => 'Surat', 'registered_state' => 'Gujarat',
            'registered_postal_code' => '395009', 'registered_country_code' => 'IN',
        ]);

        $this->assertSame($this->parts('Plot 12', 'Ring Road', 'Surat', 'Gujarat', '395009', 'IN') + ['parsed' => false], $this->show()['registered_address_parts']);
    }

    public function test_a_stored_part_the_geo_master_does_not_know_is_still_returned_as_written(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        // A town the master has no row for, typed into City by a person: the columns keep what was typed.
        $this->organisation(over: [
            'registered_address' => 'Plot 1, Smalltown, Gujarat, 395009, India',
            'registered_address_line1' => 'Plot 1', 'registered_city' => 'Smalltown', 'registered_state' => 'Gujarat', 'registered_postal_code' => '395009', 'registered_country_code' => 'IN',
        ]);

        $this->assertSame($this->parts('Plot 1', null, 'Smalltown', 'Gujarat', '395009', 'IN') + ['parsed' => false], $this->show()['registered_address_parts']);
    }

    public function test_columns_that_no_longer_say_what_the_text_says_do_not_overrule_it(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        // The legacy settings page wrote a new text and knows nothing of the columns.
        $this->organisation(over: [
            'registered_address' => '5 New Street, Ahmedabad, Gujarat, 380009',
            'registered_address_line1' => 'Plot 12', 'registered_city' => 'Surat', 'registered_state' => 'Gujarat', 'registered_postal_code' => '395009', 'registered_country_code' => 'IN',
        ]);

        $this->assertSame($this->parts('5 New Street', null, 'Ahmedabad', 'Gujarat', '380009', 'IN') + ['parsed' => true], $this->show()['registered_address_parts']);
    }

    public function test_columns_with_no_text_beside_them_are_used(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation(over: ['registered_address' => null, 'registered_address_line1' => 'Plot 12', 'registered_city' => 'Surat']);

        $this->assertSame($this->parts('Plot 12', null, 'Surat') + ['parsed' => false], $this->show()['registered_address_parts']);
    }

    public function test_a_host_that_has_not_run_the_migration_still_answers_by_parsing_the_text(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: false, withGeo: true);
        $this->assertFalse(OrgSchema::hasAddressColumns());
        $this->organisation(over: ['registered_address' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India']);

        $this->assertSame($this->parts('Plot 12', 'Ring Road', 'Surat', 'Gujarat', '395009', 'IN') + ['parsed' => true], $this->show()['registered_address_parts']);
    }

    public function test_a_host_with_no_geo_tables_keeps_the_whole_text_in_line_one(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: false);
        $this->organisation(over: ['registered_address' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India']);

        $this->assertSame($this->parts('Plot 12, Ring Road, Surat, Gujarat, 395009, India') + ['parsed' => true], $this->show()['registered_address_parts']);
    }

    // ─── writing ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_six_parts_are_stored_and_the_old_text_is_joined_from_them(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'Test Organisation'] + $this->sent('Plot 12', 'Ring Road', 'Surat', 'Gujarat', '395009', 'in'))->assertOk();

        $row = $this->orgRow();
        $this->assertSame('Plot 12', $row['registered_address_line1']);
        $this->assertSame('Ring Road', $row['registered_address_line2']);
        $this->assertSame('Surat', $row['registered_city']);
        $this->assertSame('Gujarat', $row['registered_state']);
        $this->assertSame('395009', $row['registered_postal_code']);
        $this->assertSame('IN', $row['registered_country_code'], 'the code is stored in capitals');
        $this->assertSame('Plot 12, Ring Road, Surat, Gujarat, 395009, India', $row['registered_address'], 'the text the rest of the product reads: the order the old screen wrote, the country by its name');
    }

    public function test_empty_parts_are_left_out_of_the_text_and_stored_as_null(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'Test Organisation'] + $this->sent('12 Ring Road', '', 'Surat', 'Gujarat', '', ''))->assertOk();

        $row = $this->orgRow();
        $this->assertNull($row['registered_address_line2']);
        $this->assertNull($row['registered_postal_code']);
        $this->assertNull($row['registered_country_code']);
        $this->assertSame('12 Ring Road, Surat, Gujarat', $row['registered_address']);
    }

    public function test_a_text_sent_beside_the_parts_is_ignored(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X', 'registered_address' => 'Somewhere else entirely'] + $this->sent('12 Ring Road', '', 'Surat', 'Gujarat'))->assertOk();

        $this->assertSame('12 Ring Road, Surat, Gujarat', $this->orgRow()['registered_address']);
    }

    public function test_emptying_every_part_empties_the_text(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation(over: ['registered_address' => '12 Ring Road, Surat, Gujarat', 'registered_address_line1' => '12 Ring Road', 'registered_city' => 'Surat', 'registered_state' => 'Gujarat']);

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X'] + $this->sent())->assertOk();

        $row = $this->orgRow();
        $this->assertNull($row['registered_address']);
        $this->assertNull($row['registered_address_line1']);
        $this->assertNull($row['registered_city']);
        $this->assertNull($row['registered_state']);
    }

    public function test_what_was_saved_is_what_is_read_back(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X'] + $this->sent('Plot 12', 'Ring Road', 'Surat', 'Gujarat', '395009', 'IN'))->assertOk();

        $this->assertSame($this->parts('Plot 12', 'Ring Road', 'Surat', 'Gujarat', '395009', 'IN') + ['parsed' => false], $this->show()['registered_address_parts']);
    }

    public function test_an_old_client_that_sends_only_the_text_leaves_the_parts_when_the_text_is_the_one_stored(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation(over: [
            'registered_address' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India',
            'registered_address_line1' => 'Plot 12', 'registered_address_line2' => 'Ring Road', 'registered_city' => 'Surat', 'registered_state' => 'Gujarat',
            'registered_postal_code' => '395009', 'registered_country_code' => 'IN',
        ]);

        // The old screen re-sends the text it showed (here with other spacing and case) while it saves something else, say the phone number.
        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X', 'mobile_no' => '9000000000', 'registered_address' => 'plot 12,  Ring Road, Surat, gujarat, 395009, india'])->assertOk();

        $row = $this->orgRow();
        $this->assertSame('Plot 12', $row['registered_address_line1']);
        $this->assertSame('Surat', $row['registered_city']);
        $this->assertSame('395009', $row['registered_postal_code']);
        $this->assertSame('plot 12,  Ring Road, Surat, gujarat, 395009, india', $row['registered_address'], 'the text is what the client sent');
        $this->assertSame('9000000000', $row['mobile_no']);
    }

    public function test_an_old_client_that_sends_a_different_text_empties_the_parts_so_they_never_disagree_with_it(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true, withGeo: true);
        $this->organisation(over: [
            'registered_address' => 'Plot 12, Ring Road, Surat, Gujarat, 395009, India',
            'registered_address_line1' => 'Plot 12', 'registered_address_line2' => 'Ring Road', 'registered_city' => 'Surat', 'registered_state' => 'Gujarat',
            'registered_postal_code' => '395009', 'registered_country_code' => 'IN',
        ]);

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X', 'registered_address' => '5 New Street, Ahmedabad, Gujarat, 380009'])->assertOk();

        $row = $this->orgRow();
        foreach (['registered_address_line1', 'registered_address_line2', 'registered_city', 'registered_state', 'registered_postal_code', 'registered_country_code'] as $column) {
            $this->assertNull($row[$column], $column);
        }
        $this->assertSame('5 New Street, Ahmedabad, Gujarat, 380009', $row['registered_address']);
        $this->assertSame($this->parts('5 New Street', null, 'Ahmedabad', 'Gujarat', '380009', 'IN') + ['parsed' => true], $this->show()['registered_address_parts']);
    }

    public function test_the_first_save_of_a_new_organisation_with_parts_inserts_the_row(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->assertNull(DB::table('org_details')->where('sub_institute_id', self::TENANT)->first());

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'Fresh Ltd'] + $this->sent('12 Ring Road', '', 'Surat', 'Gujarat', '395009', 'IN'))->assertOk();

        $row = $this->orgRow();
        $this->assertSame('Fresh Ltd', $row['legal_name']);
        $this->assertSame('12 Ring Road, Surat, Gujarat, 395009, India', $row['registered_address']);
        $this->assertSame('Surat', $row['registered_city']);
    }

    public function test_a_host_that_has_not_run_the_migration_stores_the_joined_text_and_nothing_fails(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: false);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X'] + $this->sent('12 Ring Road', '', 'Surat', 'Gujarat', '395009', 'IN'))->assertOk();

        $this->assertSame('12 Ring Road, Surat, Gujarat, 395009, India', $this->orgRow()['registered_address']);
        $this->assertArrayNotHasKey('registered_city', $this->orgRow());
    }

    // ─── refusals ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_country_the_product_does_not_know_is_refused(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $response = $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X'] + $this->sent('12 Ring Road', '', '', '', '', 'ZZ'));

        $response->assertStatus(422);
        $this->assertSame(['Choose a country from the list.'], $response->json('errors.registered_country_code'));
        $this->assertNull($this->orgRow()['registered_address_line1'] ?? null);
    }

    public function test_the_postal_code_is_six_digits_in_india_and_up_to_twelve_characters_elsewhere(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();
        $admin = $this->admin();

        foreach (['39500', '3950091', '39500A', '095009'] as $bad) {
            $response = $this->api('POST', self::PROFILE, $admin, ['legal_name' => 'X'] + $this->sent('x', '', '', '', $bad, 'IN'));
            $response->assertStatus(422);
            $this->assertSame(['Enter a six-digit postal code for India.'], $response->json('errors.registered_postal_code'), $bad);
        }

        $this->api('POST', self::PROFILE, $admin, ['legal_name' => 'X'] + $this->sent('x', '', '', '', '395009', 'IN'))->assertOk();
        $this->api('POST', self::PROFILE, $admin, ['legal_name' => 'X'] + $this->sent('x', '', '', '', 'SW1A 2AA', 'GB'))->assertOk();

        $long = $this->api('POST', self::PROFILE, $admin, ['legal_name' => 'X'] + $this->sent('x', '', '', '', 'ABCDEFGHIJKLM', 'GB'));
        $long->assertStatus(422);
        $this->assertSame(['The postal code can have up to 12 characters.'], $long->json('errors.registered_postal_code'));
    }

    public function test_a_part_longer_than_its_column_is_refused_rather_than_cut(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $response = $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X'] + $this->sent(str_repeat('a', 192), '', str_repeat('b', 101), str_repeat('c', 101)));

        $response->assertStatus(422);
        $this->assertEqualsCanonicalizing(['registered_address_line1', 'registered_city', 'registered_state'], array_keys($response->json('errors')));
    }

    public function test_a_caller_who_is_not_an_administrator_or_hr_cannot_write_the_parts(): void
    {
        $this->buildOrgProfileWorld(withAddressColumns: true);
        $this->organisation();

        $this->api('POST', self::PROFILE, $this->employee(), ['legal_name' => 'X'] + $this->sent('12 Ring Road'))->assertStatus(403);
        $this->assertNull($this->orgRow()['registered_address_line1']);
    }
}
