<?php

namespace Tests\Feature\OrgProfile;

use App\Domain\OrgProfile\SisterCompanies;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * THE THREE SISTER-COMPANY ROUTES (CONTRACT.md section 6), through the real router, middleware and token: add, change and remove one sister by its id.
 *
 * Every route is probed four ways: the caller's own tenant, another tenant's row (404, as if it did not exist), the wrong profile (403) and no token (401).
 * Sentinel tenants 91001 and 91002 and invented names only.
 */
class SisterCompanyRoutesTest extends TestCase
{
    use BuildsOrgProfileWorld;

    private const BASE = '/api/organization/sister-companies';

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

    private function logo(string $name = 'logo.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 40);
    }

    // ─── the four probes, route by route ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_add_answers_201_for_an_administrator_and_for_hr(): void
    {
        foreach ([$this->admin(), $this->hr()] as $person) {
            $response = $this->api('POST', self::BASE, $person, ['legal_name' => 'RK Infratel '.$person['id']]);

            $response->assertStatus(201);
            $this->assertSame(1, $response->json('status'));
            $this->assertIsArray($response->json('data.item'));
            $this->assertSame('RK Infratel '.$person['id'], $response->json('data.item.legal_name'));
        }
    }

    public function test_add_names_the_callers_own_organisation_whatever_the_request_says(): void
    {
        // The second organisation has a profile of its own. A caller of the first who NAMES it in the body, the query or a header still writes into their own.
        $other = $this->organisation(self::OTHER_TENANT);
        $admin = $this->admin();

        $response = $this->api('POST', self::BASE.'?sub_institute_id='.self::OTHER_TENANT, $admin, [
            'legal_name' => 'Named Elsewhere', 'sub_institute_id' => self::OTHER_TENANT, 'org_id' => $other, 'created_by' => 999,
        ]);

        $response->assertStatus(201);
        $item = $response->json('data.item');
        $this->assertSame(self::TENANT, (int) $item['sub_institute_id']);
        $this->assertSame($this->org, (int) $item['org_id']);
        $this->assertSame($admin['id'], (int) $item['created_by']);
        $this->assertSame(0, DB::table('org_sister_details')->where('sub_institute_id', self::OTHER_TENANT)->count());
    }

    public function test_add_with_no_profile_yet_says_so_in_one_sentence_and_writes_nothing(): void
    {
        $admin = $this->admin(self::OTHER_TENANT);   // this organisation has no org_details row

        $response = $this->api('POST', self::BASE, $admin, ['legal_name' => 'Nobody Ltd']);

        $response->assertStatus(409);
        $this->assertSame(['status' => 0, 'message' => 'Save your organization details first, then add the sister company.'], $response->json());
        $this->assertSame(0, DB::table('org_sister_details')->count());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_add_is_403_for_an_employee_and_401_with_no_token(): void
    {
        $this->api('POST', self::BASE, $this->employee(), ['legal_name' => 'X'])->assertStatus(403)
            ->assertExactJson(['status' => 0, 'message' => 'You do not have permission to perform this action.']);
        $this->api('POST', self::BASE, null, ['legal_name' => 'X'])->assertStatus(401);
        $this->api('POST', self::BASE, ['h' => ['Authorization' => 'Bearer not-a-token']], ['legal_name' => 'X'])->assertStatus(401);
        $this->assertSame(0, DB::table('org_sister_details')->count());
    }

    public function test_change_answers_200_for_the_callers_own_row(): void
    {
        $id = $this->sister($this->org);

        $response = $this->api('POST', self::BASE."/{$id}", $this->admin(), ['industry' => 'Software']);

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $this->assertSame('Software', $response->json('data.item.industry'));
        $this->assertSame($id, (int) $response->json('data.item.id'));
    }

    public function test_change_of_another_tenants_row_is_404_and_changes_nothing(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);
        $this->organisation(self::OTHER_TENANT);

        $response = $this->api('POST', self::BASE."/{$id}", $this->admin(self::OTHER_TENANT), ['legal_name' => 'Taken Over', 'industry' => 'Anything']);

        $response->assertStatus(404);
        $this->assertSame(['status' => 0, 'message' => 'The sister company was not found.'], $response->json());
        $this->assertSame($before, $this->sisterRow($id));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_change_is_403_for_an_employee_and_401_with_no_token(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);

        $this->api('POST', self::BASE."/{$id}", $this->employee(), ['industry' => 'x'])->assertStatus(403);
        $this->api('POST', self::BASE."/{$id}", null, ['industry' => 'x'])->assertStatus(401);
        $this->assertSame($before, $this->sisterRow($id));
    }

    public function test_remove_answers_200_for_the_callers_own_row(): void
    {
        $id = $this->sister($this->org);

        $response = $this->api('DELETE', self::BASE."/{$id}", $this->admin());

        $response->assertOk();
        $this->assertSame(1, $response->json('status'));
        $this->assertNull(DB::table('org_sister_details')->where('id', $id)->first());
    }

    public function test_remove_of_another_tenants_row_is_404_and_deletes_nothing(): void
    {
        $id = $this->sister($this->org);
        $this->organisation(self::OTHER_TENANT);

        $response = $this->api('DELETE', self::BASE."/{$id}", $this->admin(self::OTHER_TENANT));

        $response->assertStatus(404);
        $this->assertSame(['status' => 0, 'message' => 'The sister company was not found.'], $response->json());
        $this->assertNotNull(DB::table('org_sister_details')->where('id', $id)->first());
    }

    public function test_remove_is_403_for_an_employee_and_401_with_no_token(): void
    {
        $id = $this->sister($this->org);

        $this->api('DELETE', self::BASE."/{$id}", $this->employee())->assertStatus(403);
        $this->api('DELETE', self::BASE."/{$id}", null)->assertStatus(401);
        $this->assertNotNull(DB::table('org_sister_details')->where('id', $id)->first());
    }

    public function test_an_id_that_is_not_a_whole_number_is_a_plain_404_in_the_usual_envelope(): void
    {
        $admin = $this->admin();

        foreach (['abc', '0', '1.5', '-3'] as $id) {
            $this->api('POST', self::BASE."/{$id}", $admin, ['industry' => 'x'])->assertStatus(404)->assertJson(['status' => 0]);
            $this->api('DELETE', self::BASE."/{$id}", $admin)->assertStatus(404)->assertJson(['status' => 0]);
        }
    }

    // ─── adding ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_added_sister_is_stored_with_what_was_sent_and_the_default_dial_code(): void
    {
        $admin = $this->admin();

        $response = $this->api('POST', self::BASE, $admin, [
            'legal_name' => 'RK Infratel', 'cin' => 'U00000XX0000TST000009', 'gstin' => '00TESTX0000X0Z9', 'pan' => 'TESTX0009X', 'registered_address' => '12 Test Road, Surat',
            'industry' => 'Telecom', 'employee_count' => '25', 'work_week' => 'Mon-Sat', 'mobile_no' => '9000000009', 'email' => 'office@sister.example', 'website' => 'https://sister.example',
        ]);

        $response->assertStatus(201);
        $this->assertSame('Sister company added.', $response->json('message'));
        $row = $this->sisterRow((int) $response->json('data.item.id'));
        $this->assertSame('RK Infratel', $row['legal_name']);
        $this->assertSame('U00000XX0000TST000009', $row['cin']);
        $this->assertSame('00TESTX0000X0Z9', $row['gstin']);
        $this->assertSame('TESTX0009X', $row['pan']);
        $this->assertSame('9000000009', $row['mobile_no']);
        $this->assertSame('+91', $row['country_code']);
        $this->assertSame('office@sister.example', $row['email']);
        $this->assertNull($row['logo']);
        $this->assertSame($admin['id'], (int) $row['created_by']);
        $this->assertSame($admin['id'], (int) $row['updated_by']);
        $this->assertSame($response->json('data.item'), $row + ['logo_url' => null], 'the item is the stored row and the address of its logo (none here), in the shape the profile read returns');
    }

    public function test_an_added_sister_takes_its_logo_to_the_same_disk_and_folder_under_a_cleaned_name(): void
    {
        $response = $this->api('POST', self::BASE, $this->admin(), ['legal_name' => 'RK Infratel', 'logo' => $this->logo('Logo Mark (1).png')]);

        $response->assertStatus(201);
        $name = $response->json('data.item.logo');
        $this->assertMatchesRegularExpression('/^\d+_Logo_Mark_1.png$/', $name);
        Storage::disk('digitalocean')->assertExists('public/hp_logo/'.$name);
    }

    public function test_the_item_carries_the_address_the_logo_can_be_drawn_from_and_null_when_there_is_none(): void
    {
        $admin = $this->admin();

        $with = $this->api('POST', self::BASE, $admin, ['legal_name' => 'With Logo Ltd', 'logo' => $this->logo('mark.png')])->assertStatus(201);
        $without = $this->api('POST', self::BASE, $admin, ['legal_name' => 'Without Logo Ltd'])->assertStatus(201);

        $this->assertStringEndsWith('hp_logo/'.$with->json('data.item.logo'), (string) $with->json('data.item.logo_url'), 'the address ends with the stored name, under the same folder');
        $this->assertNull($without->json('data.item.logo_url'));
        $this->assertNull($without->json('data.item.logo'), 'and the stored column itself still holds only the file name');
    }

    public function test_a_change_answers_with_the_address_of_the_logo_it_now_has(): void
    {
        $id = $this->sister($this->org, self::TENANT, ['logo' => '1700000000_rk.png']);
        $admin = $this->admin();

        $kept = $this->api('POST', self::BASE."/{$id}", $admin, ['industry' => 'Software'])->assertOk();
        $this->assertStringEndsWith('hp_logo/1700000000_rk.png', (string) $kept->json('data.item.logo_url'));

        $replaced = $this->api('POST', self::BASE."/{$id}", $admin, ['logo' => $this->logo('new.png')])->assertOk();
        $this->assertStringEndsWith('hp_logo/'.$this->sisterRow($id)['logo'], (string) $replaced->json('data.item.logo_url'));

        $removed = $this->api('POST', self::BASE."/{$id}", $admin, ['remove_logo' => '1'])->assertOk();
        $this->assertNull($removed->json('data.item.logo_url'));
    }

    public function test_an_added_sister_writes_one_audit_entry_that_names_the_company_and_copies_nothing_else(): void
    {
        $admin = $this->admin();

        $id = (int) $this->api('POST', self::BASE, $admin, [
            'legal_name' => 'RK Infratel', 'gstin' => '00TESTX0000X0Z9', 'pan' => 'TESTX0009X', 'registered_address' => '12 Test Road, Surat', 'email' => 'office@sister.example',
        ])->json('data.item.id');

        $events = $this->events('organization.sister_company_added');
        $this->assertCount(1, $events);
        $this->assertSame(self::TENANT, (int) $events[0]->sub_institute_id);
        $this->assertSame($admin['id'], (int) $events[0]->actor_id);
        $this->assertSame('sister_company', $events[0]->entity_type);
        $this->assertSame($id, (int) $events[0]->entity_id);
        $this->assertSame('organization', $events[0]->module);
        $this->assertSame('Organisation profile', $events[0]->sub_module);
        $this->assertSame('business', $events[0]->tier);
        $this->assertSame('RK Infratel', $events[0]->subject_label);
        $this->assertSame('Asha Rao added the sister company RK Infratel', $events[0]->summary);
        $this->assertNoPrivateValue($events[0], ['00TESTX0000X0Z9', 'TESTX0009X', '12 Test Road', 'office@sister.example']);
    }

    /** No column of the audit row carries any of these values. @param  list<string>  $values */
    private function assertNoPrivateValue(object $event, array $values): void
    {
        $stored = (string) json_encode($event, JSON_UNESCAPED_UNICODE);

        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $stored, "the audit entry must not carry {$value}");
        }
    }

    public function test_a_value_that_cannot_be_stored_is_a_422_with_the_first_message_and_the_message_of_each_field(): void
    {
        $admin = $this->admin();

        $response = $this->api('POST', self::BASE, $admin, ['cin' => 'U1']);

        $response->assertStatus(422);
        $this->assertSame(0, $response->json('status'));
        $this->assertSame('The company name field is required.', $response->json('message'));
        $this->assertArrayHasKey('legal_name', $response->json('errors'));

        $bad = $this->api('POST', self::BASE, $admin, ['legal_name' => 'A', 'email' => 'not-an-email', 'website' => 'nowhere', 'mobile_no' => str_repeat('9', 21)]);
        $bad->assertStatus(422);
        $this->assertEqualsCanonicalizing(['email', 'website', 'mobile_no'], array_keys($bad->json('errors')));
        $this->assertSame(0, DB::table('org_sister_details')->count());
    }

    public function test_a_logo_that_is_not_a_small_picture_is_refused(): void
    {
        $admin = $this->admin();

        $this->api('POST', self::BASE, $admin, ['legal_name' => 'A', 'logo' => UploadedFile::fake()->create('terms.pdf', 10, 'application/pdf')])->assertStatus(422)
            ->assertJsonPath('errors.logo.0', 'The logo must be a JPG, PNG, WebP or GIF picture.');
        $this->api('POST', self::BASE, $admin, ['legal_name' => 'A', 'logo' => UploadedFile::fake()->image('big.png')->size(6000)])->assertStatus(422)
            ->assertJsonPath('errors.logo.0', 'The logo must be smaller than 5 MB.');
        $this->assertSame(0, DB::table('org_sister_details')->count());
        $this->assertSame([], Storage::disk('digitalocean')->allFiles());
    }

    // ─── changing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_change_touches_only_the_keys_it_sends(): void
    {
        $id = $this->sister($this->org);
        $before = $this->sisterRow($id);
        $admin = $this->hr();

        $response = $this->api('POST', self::BASE."/{$id}", $admin, ['industry' => 'Software', 'employee_count' => '40']);

        $response->assertOk();
        $after = $this->sisterRow($id);
        $this->assertSame('Software', $after['industry']);
        $this->assertSame('40', $after['employee_count']);
        $this->assertSame($admin['id'], (int) $after['updated_by']);
        foreach (['legal_name', 'cin', 'gstin', 'pan', 'registered_address', 'work_week', 'mobile_no', 'country_code', 'email', 'website', 'logo', 'created_by', 'org_id', 'sub_institute_id'] as $kept) {
            $this->assertSame($before[$kept], $after[$kept], "{$kept} must not change when the request does not carry it");
        }
    }

    public function test_a_key_that_is_sent_empty_clears_its_column_and_a_name_that_is_sent_cannot_be_empty(): void
    {
        $id = $this->sister($this->org);
        $admin = $this->admin();

        $this->api('POST', self::BASE."/{$id}", $admin, ['gstin' => '', 'website' => '', 'mobile_no' => ''])->assertOk();
        $row = $this->sisterRow($id);
        $this->assertNull($row['gstin']);
        $this->assertNull($row['website']);
        $this->assertNull($row['mobile_no']);

        $this->api('POST', self::BASE."/{$id}", $admin, ['legal_name' => ''])->assertStatus(422)
            ->assertJsonPath('message', 'The company name field is required.');
        $this->assertSame('RK Infratel', $this->sisterRow($id)['legal_name']);
    }

    public function test_the_stored_logo_stays_unless_a_new_file_or_remove_logo_arrives(): void
    {
        $id = $this->sister($this->org, self::TENANT, ['logo' => '1700000000_rk.png']);
        Storage::disk('digitalocean')->put('public/hp_logo/1700000000_rk.png', 'old picture');
        $admin = $this->admin();

        // 1. a change with no logo key at all keeps it
        $this->api('POST', self::BASE."/{$id}", $admin, ['industry' => 'Software'])->assertOk();
        $this->assertSame('1700000000_rk.png', $this->sisterRow($id)['logo']);

        // 2. remove_logo = 0 is not a removal
        $this->api('POST', self::BASE."/{$id}", $admin, ['remove_logo' => '0'])->assertOk();
        $this->assertSame('1700000000_rk.png', $this->sisterRow($id)['logo']);

        // 3. a new file replaces it; the old file stays on the disk
        $response = $this->api('POST', self::BASE."/{$id}", $admin, ['logo' => $this->logo('new.png')]);
        $response->assertOk();
        $new = $this->sisterRow($id)['logo'];
        $this->assertNotSame('1700000000_rk.png', $new);
        $this->assertMatchesRegularExpression('/^\d+_new\.png$/', $new);
        Storage::disk('digitalocean')->assertExists('public/hp_logo/'.$new);
        Storage::disk('digitalocean')->assertExists('public/hp_logo/1700000000_rk.png');
    }

    public function test_remove_logo_clears_the_column_and_leaves_the_file_on_the_disk(): void
    {
        $id = $this->sister($this->org, self::TENANT, ['logo' => '1700000000_rk.png']);
        Storage::disk('digitalocean')->put('public/hp_logo/1700000000_rk.png', 'old picture');

        $this->api('POST', self::BASE."/{$id}", $this->admin(), ['remove_logo' => '1'])->assertOk();

        $this->assertNull($this->sisterRow($id)['logo']);
        Storage::disk('digitalocean')->assertExists('public/hp_logo/1700000000_rk.png');
    }

    public function test_a_new_file_and_remove_logo_together_leave_the_new_file(): void
    {
        $id = $this->sister($this->org);

        $this->api('POST', self::BASE."/{$id}", $this->admin(), ['remove_logo' => '1', 'logo' => $this->logo('fresh.png')])->assertOk();

        $this->assertMatchesRegularExpression('/^\d+_fresh\.png$/', $this->sisterRow($id)['logo']);
    }

    public function test_a_change_writes_one_audit_entry_with_the_current_name(): void
    {
        $id = $this->sister($this->org);
        $admin = $this->admin();

        $this->api('POST', self::BASE."/{$id}", $admin, ['legal_name' => 'RK Infratel Services', 'gstin' => '00TESTX0000X0Z1'])->assertOk();

        $events = $this->events('organization.sister_company_changed');
        $this->assertCount(1, $events);
        $this->assertSame($id, (int) $events[0]->entity_id);
        $this->assertSame($admin['id'], (int) $events[0]->actor_id);
        $this->assertSame('RK Infratel Services', $events[0]->subject_label);
        $this->assertSame('Asha Rao changed the sister company RK Infratel Services', $events[0]->summary);
        $this->assertNoPrivateValue($events[0], ['00TESTX0000X0Z1']);
    }

    // ─── removing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_removal_deletes_the_row_for_good_writes_one_entry_and_leaves_the_logo_file(): void
    {
        $id = $this->sister($this->org, self::TENANT, ['logo' => '1700000000_rk.png']);
        $keep = $this->sister($this->org, self::TENANT, ['legal_name' => 'Other Sister']);
        Storage::disk('digitalocean')->put('public/hp_logo/1700000000_rk.png', 'old picture');
        $admin = $this->admin();

        $response = $this->api('DELETE', self::BASE."/{$id}", $admin);

        $response->assertOk();
        $this->assertSame('Sister company removed.', $response->json('message'));
        $this->assertNull(DB::table('org_sister_details')->where('id', $id)->first());
        $this->assertNotNull(DB::table('org_sister_details')->where('id', $keep)->first(), 'only the named row goes');
        Storage::disk('digitalocean')->assertExists('public/hp_logo/1700000000_rk.png');

        $events = $this->events('organization.sister_company_removed');
        $this->assertCount(1, $events);
        $this->assertSame($id, (int) $events[0]->entity_id);
        $this->assertSame('Asha Rao removed the sister company RK Infratel', $events[0]->summary);
        $this->assertNoPrivateValue($events[0], ['00TESTX0000X0Z9', 'office@sister.example', '12 Test Road']);

        $this->api('DELETE', self::BASE."/{$id}", $admin)->assertStatus(404);
        $this->assertCount(1, $this->events('organization.sister_company_removed'), 'a second attempt writes nothing');
    }

    public function test_a_removal_is_refused_with_409_and_the_names_when_something_still_uses_the_row(): void
    {
        $asked = new \ArrayObject;
        $this->app->bind(SisterCompanies::class, fn () => new class($asked) extends SisterCompanies
        {
            public function __construct(private \ArrayObject $asked) {}

            public function dependencies(int $id): array
            {
                $this->asked[] = $id;

                return ['Payroll run April', 'Shift plan A'];
            }
        });
        $id = $this->sister($this->org);

        $response = $this->api('DELETE', self::BASE."/{$id}", $this->admin());

        $response->assertStatus(409);
        $this->assertSame(['status' => 0, 'message' => 'RK Infratel is still used by Payroll run April and Shift plan A, so it cannot be removed.'], $response->json());
        $this->assertSame([$id], $asked->getArrayCopy(), 'the guard is asked about the row, by id, once');
        $this->assertNotNull(DB::table('org_sister_details')->where('id', $id)->first());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_nothing_refers_to_a_sister_company_today_so_the_guard_lists_nothing(): void
    {
        $this->assertSame([], (new SisterCompanies)->dependencies(1));
    }

    public function test_the_refusal_sentence_lists_up_to_five_names_and_counts_the_rest(): void
    {
        $this->assertSame('A is still used by one, so it cannot be removed.', SisterCompanies::inUseSentence('A', ['one']));
        $this->assertSame('A is still used by one and two, so it cannot be removed.', SisterCompanies::inUseSentence('A', ['one', 'two']));
        $this->assertSame('A is still used by one, two and three, so it cannot be removed.', SisterCompanies::inUseSentence('A', ['one', 'two', 'three']));
        $this->assertSame('A is still used by 1, 2, 3, 4, 5 and 2 more, so it cannot be removed.', SisterCompanies::inUseSentence('A', ['1', '2', '3', '4', '5', '6', '7']));
        $this->assertSame('A is still used by one, so it cannot be removed.', SisterCompanies::inUseSentence('A', [' one ', '', '  ']));
    }
}
