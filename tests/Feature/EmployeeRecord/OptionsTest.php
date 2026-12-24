<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\EmployeeRecord\Options;
use Tests\TestCase;

/**
 * GET api/employee-record/options (CONTRACT 4.1): the fixed lists, the calling codes file, and what Options answers to the validation rules that use it.
 */
class OptionsTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
    }

    public function test_any_signed_in_person_gets_the_four_lists(): void
    {
        $data = $this->api('GET', '/api/employee-record/options', self::ASHA)->assertOk()->json();

        $this->assertSame(1, $data['status']);
        $this->assertSame(['relationships', 'dial_codes', 'reporting_methods', 'limits'], array_keys($data['data']));
        $this->assertSame(['emergency_contacts' => 5, 'responsibilities' => 20], $data['data']['limits']);
        $this->assertSame([['value' => 'Direct', 'label' => 'Direct'], ['value' => 'Matrix', 'label' => 'Matrix']], $data['data']['reporting_methods']);
    }

    public function test_the_relationships_are_the_eleven_of_the_contract_in_order(): void
    {
        $list = $this->api('GET', '/api/employee-record/options', self::ASHA)->json('data.relationships');

        $this->assertSame(
            ['mother', 'father', 'spouse', 'brother', 'sister', 'son', 'daughter', 'guardian', 'friend', 'relative', 'other'],
            array_column($list, 'code')
        );
        $this->assertSame('Other relative', collect($list)->firstWhere('code', 'relative')['label']);
        $this->assertSame('Other', collect($list)->firstWhere('code', 'other')['label']);
    }

    public function test_the_calling_codes_start_with_india_and_then_run_from_a_to_z_by_name(): void
    {
        $codes = $this->api('GET', '/api/employee-record/options', self::ASHA)->json('data.dial_codes');

        $this->assertSame(['country_code' => 'IN', 'dial_code' => '+91', 'name' => 'India'], $codes[0]);
        $this->assertCount(243, $codes, 'the 243 countries of countries.json that have a calling code');

        $names = array_column(array_slice($codes, 1), 'name');
        $sorted = $names;
        usort($sorted, fn ($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)));
        $this->assertSame($sorted, $names, 'A to Z by name after India');
        $this->assertNotContains('India', $names, 'India is listed once');
        $this->assertSame('Afghanistan', $names[0]);
    }

    public function test_every_entry_has_the_three_keys_and_a_calling_code_that_looks_like_one(): void
    {
        foreach (Options::dialCodes() as $row) {
            $this->assertSame(['country_code', 'dial_code', 'name'], array_keys($row));
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $row['country_code']);
            $this->assertMatchesRegularExpression('/^\+\d{1,4}$/', $row['dial_code'], $row['name']);
            $this->assertNotSame('', $row['name']);
        }
    }

    public function test_the_shared_codes_are_offered_once_per_country_and_checked_by_their_text(): void
    {
        $plusOne = array_values(array_filter(Options::dialCodes(), fn ($r) => $r['dial_code'] === '+1'));
        $this->assertGreaterThan(10, count($plusOne), '+1 serves many countries; each is its own entry');

        $this->assertTrue(Options::isDialCode('+91'));
        $this->assertTrue(Options::isDialCode('+1'));
        $this->assertFalse(Options::isDialCode('91'), 'the plus sign is part of the code');
        $this->assertFalse(Options::isDialCode('+ 91'));
        $this->assertFalse(Options::isDialCode('+999'));
        $this->assertFalse(Options::isDialCode(''));
        $this->assertFalse(Options::isDialCode(null));
    }

    public function test_a_country_code_is_the_upper_case_iso_code_of_a_country_in_the_list(): void
    {
        $this->assertTrue(Options::isCountryCode('IN'));
        $this->assertTrue(Options::isCountryCode('AQ'), 'Antarctica is in countries.json even though it has no calling code');
        $this->assertFalse(Options::isCountryCode('XX'));
        $this->assertFalse(Options::isCountryCode('in'), 'upper case only');
        $this->assertFalse(Options::isCountryCode('IND'));
        $this->assertFalse(Options::isCountryCode('UK'), 'an alias for a country is not its code');
        $this->assertFalse(Options::isCountryCode(null));
    }

    public function test_a_country_with_no_calling_code_is_not_offered(): void
    {
        $offered = array_column(Options::dialCodes(), 'country_code');

        foreach (['AQ', 'BV', 'TF', 'HM', 'PN', 'GS', 'UM'] as $left) {
            $this->assertNotContains($left, $offered);
        }
    }

    public function test_the_calling_codes_file_is_a_byte_for_byte_copy_of_the_evidence_file(): void
    {
        $evidence = base_path('docs/organization-management/_evidence/dial-codes.json');

        if (! is_file($evidence)) {
            $this->markTestSkipped('The evidence file is not in this checkout.');
        }

        $this->assertFileEquals($evidence, base_path('resources/data/locations/dial-codes.json'));
    }
}
