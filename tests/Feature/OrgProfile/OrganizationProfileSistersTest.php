<?php

namespace Tests\Feature\OrgProfile;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * THE OLD WHOLE-LIST SAVE (`POST api/organization/profile` with `sister_companies`), for clients that have not moved to the id-based routes yet.
 *
 * Until now every such save deleted every sister row and inserted the list again: new ids each time, and (the old screen sends six fields per sister and no logo) the GSTIN, PAN,
 * phone, e-mail, website and logo of every sister erased. A sister that matches a stored row by legal name (case does not matter) is now changed in place and keeps every column the
 * list does not carry.
 */
class OrganizationProfileSistersTest extends TestCase
{
    use BuildsOrgProfileWorld;

    private const PROFILE = '/api/organization/profile';

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('digitalocean');
        $this->buildOrgProfileWorld();
        $this->org = $this->organisation();
    }

    protected function tearDown(): void
    {
        $this->tearDownOrgProfileWorld();
        parent::tearDown();
    }

    /** The six fields the old screen sent for each sister, and nothing else. @return array<string, string> */
    private function oldEntry(string $name, string $industry = 'Telecom'): array
    {
        return ['legal_name' => $name, 'cin' => 'U00000XX0000TST000001', 'registered_address' => '12 Test Road, Surat, Gujarat', 'industry' => $industry, 'employee_count' => '25', 'work_week' => ''];
    }

    /** @param  list<array<string, mixed>>  $sisters */
    private function save(array $sisters, array $over = []): void
    {
        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'Test Organisation', 'sister_companies' => $sisters] + $over)->assertOk();
    }

    public function test_a_sister_the_old_screen_names_again_keeps_its_id_and_everything_the_list_does_not_carry(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);

        $this->save([$this->oldEntry('RK Infratel', 'Software')]);

        $this->assertSame(1, DB::table('org_sister_details')->count());
        $after = $this->sisterRow($id);
        $this->assertSame('Software', $after['industry'], 'what the list carries is applied');
        foreach (['gstin', 'pan', 'mobile_no', 'country_code', 'email', 'website', 'logo', 'created_by', 'created_at', 'org_id', 'sub_institute_id'] as $kept) {
            $this->assertSame($before[$kept], $after[$kept], "{$kept} must survive a save that does not carry it");
        }
    }

    public function test_matching_ignores_case_and_surrounding_space_and_takes_the_new_spelling(): void
    {
        $id = $this->sister($this->org);

        $this->save([$this->oldEntry('  rk INFRATEL ')]);

        $this->assertSame(1, DB::table('org_sister_details')->count());
        $this->assertSame($id, (int) DB::table('org_sister_details')->value('id'));
        $this->assertSame('rk INFRATEL', $this->sisterRow($id)['legal_name'], 'the spelling the client sent (the framework trims the spaces)');
        $this->assertSame('1700000000_rk.png', $this->sisterRow($id)['logo']);
    }

    public function test_a_key_the_list_does_carry_is_applied_even_when_empty(): void
    {
        $id = $this->sister($this->org);

        $this->save([$this->oldEntry('RK Infratel') + ['gstin' => '', 'website' => 'https://new.example']]);

        $row = $this->sisterRow($id);
        $this->assertNull($row['gstin']);
        $this->assertSame('https://new.example', $row['website']);
        $this->assertSame('TESTX0000X', $row['pan'], 'a key that is not carried is still kept');
    }

    public function test_a_sister_the_stored_rows_do_not_know_is_added_and_one_the_list_leaves_out_is_removed(): void
    {
        $stays = $this->sister($this->org, self::TENANT, ['legal_name' => 'RK Infratel']);
        $goes = $this->sister($this->org, self::TENANT, ['legal_name' => 'Old Sister']);

        $this->save([$this->oldEntry('RK Infratel'), $this->oldEntry('Brand New Sister')]);

        $names = DB::table('org_sister_details')->orderBy('id')->pluck('legal_name', 'id')->all();
        $this->assertSame('RK Infratel', $names[$stays]);
        $this->assertArrayNotHasKey($goes, $names, 'a sister absent from the list is removed');
        $this->assertContains('Brand New Sister', $names);
        $this->assertCount(2, $names);

        $new = DB::table('org_sister_details')->where('legal_name', 'Brand New Sister')->first();
        $this->assertSame($this->org, (int) $new->org_id);
        $this->assertSame(self::TENANT, (int) $new->sub_institute_id);
        $this->assertSame('+91', $new->country_code);
        $this->assertNull($new->logo);
        $this->assertNull($new->gstin);
    }

    public function test_two_entries_of_one_name_take_the_two_stored_rows_in_order_and_a_third_is_new(): void
    {
        $first = $this->sister($this->org, self::TENANT, ['legal_name' => 'Twin', 'industry' => 'one']);
        $second = $this->sister($this->org, self::TENANT, ['legal_name' => 'Twin', 'industry' => 'two']);

        $this->save([$this->oldEntry('Twin', 'A'), $this->oldEntry('twin', 'B'), $this->oldEntry('TWIN', 'C')]);

        $this->assertSame('A', $this->sisterRow($first)['industry']);
        $this->assertSame('B', $this->sisterRow($second)['industry']);
        $this->assertSame(3, DB::table('org_sister_details')->count());
        $this->assertSame('C', DB::table('org_sister_details')->orderByDesc('id')->value('industry'));
    }

    public function test_a_logo_file_that_comes_with_an_entry_replaces_the_stored_one_and_none_leaves_it(): void
    {
        $id = $this->sister($this->org);

        $this->save([$this->oldEntry('RK Infratel')]);
        $this->assertSame('1700000000_rk.png', $this->sisterRow($id)['logo']);

        $this->save([$this->oldEntry('RK Infratel') + ['logo' => UploadedFile::fake()->image('fresh.png', 20, 20)]]);

        $this->assertMatchesRegularExpression('/^\d+_fresh\.png$/', $this->sisterRow($id)['logo']);
    }

    public function test_the_profile_read_gives_each_sister_the_address_of_its_logo_and_null_when_it_has_none(): void
    {
        $with = $this->sister($this->org, self::TENANT, ['legal_name' => 'With Logo Ltd', 'logo' => '1700000000_rk.png']);
        $without = $this->sister($this->org, self::TENANT, ['legal_name' => 'Without Logo Ltd', 'logo' => null]);
        $blank = $this->sister($this->org, self::TENANT, ['legal_name' => 'Blank Logo Ltd', 'logo' => '']);

        $this->flushHeaders();
        $rows = collect($this->withHeaders($this->admin()['h'])->getJson(self::PROFILE)->assertOk()->json('data.sister_companies'))->keyBy('id');

        $this->assertStringEndsWith('hp_logo/1700000000_rk.png', (string) $rows[$with]['logo_url']);
        $this->assertSame('1700000000_rk.png', $rows[$with]['logo'], 'the stored file name is still sent as it was');
        $this->assertNull($rows[$without]['logo_url']);
        $this->assertNull($rows[$blank]['logo_url'], 'an empty name is no logo');
    }

    public function test_an_address_that_comes_back_with_a_save_is_never_stored(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);

        // A client that sends back what it was given (the address of the logo among it) must not change the row or fail on the extra key.
        $this->save([$this->oldEntry('RK Infratel') + ['logo_url' => 'https://elsewhere.example/other.png', 'id' => $id]]);

        $this->assertSame($before['logo'], $this->sisterRow($id)['logo']);
        $this->assertArrayNotHasKey('logo_url', $this->sisterRow($id), 'the table has no such column and none is made');
    }

    public function test_a_save_with_no_list_leaves_every_sister_alone(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'Renamed Organisation'])->assertOk();

        $this->assertSame($before, $this->sisterRow($id));
        $this->assertSame('Renamed Organisation', $this->orgRow()['legal_name']);
    }

    public function test_an_empty_list_removes_every_sister_as_it_always_did(): void
    {
        $this->sister($this->org);
        $this->sister($this->org, self::TENANT, ['legal_name' => 'Other']);

        $this->flushHeaders();
        $this->withHeaders($this->admin()['h'])->postJson(self::PROFILE, ['legal_name' => 'X', 'sister_companies' => []])->assertOk();

        $this->assertSame(0, DB::table('org_sister_details')->count());
    }

    public function test_another_organisations_sisters_are_never_matched_or_removed(): void
    {
        $other = $this->organisation(self::OTHER_TENANT);
        $theirs = $this->sister($other, self::OTHER_TENANT, ['legal_name' => 'RK Infratel', 'industry' => 'theirs']);

        $this->save([$this->oldEntry('RK Infratel', 'ours')]);

        $this->assertSame('theirs', $this->sisterRow($theirs)['industry']);
        $this->assertSame(1, DB::table('org_sister_details')->where('sub_institute_id', self::OTHER_TENANT)->count());
        $this->assertSame(1, DB::table('org_sister_details')->where('sub_institute_id', self::TENANT)->count(), 'ours was added: the stored one of the other organisation is not ours');
    }

    public function test_a_name_the_list_leaves_out_of_an_entry_is_refused_as_before(): void
    {
        $id = $this->sister($this->org);

        $this->api('POST', self::PROFILE, $this->admin(), ['legal_name' => 'X', 'sister_companies' => [['cin' => 'U1']]])->assertStatus(422);

        $this->assertNotNull(DB::table('org_sister_details')->where('id', $id)->first());
    }
}
