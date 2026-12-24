<?php

namespace Tests\Feature\EmployeeRecord;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The emergency contacts (CONTRACT 4.2): every validation rule, the main-contact rule, the limit of five, removal, who may read and who may change, and what the audit entry may hold.
 *
 * The names, numbers and addresses below are invented (reserved example domain, made-up numbers); the audit tests look for them in every place an entry is stored.
 */
class EmergencyContactsTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private const NAME = 'Ravi Kumarasamy';

    private const NUMBER = '9876543210';

    private const MAIL = 'ravi.kumarasamy@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
    }

    private function url(int $person = self::ASHA, ?int $contact = null): string
    {
        return "/api/employee-record/{$person}/emergency-contacts" . ($contact !== null ? "/{$contact}" : '');
    }

    /** @return array<string, mixed> a valid body, with the given keys replaced */
    private function body(array $over = []): array
    {
        return $over + [
            'full_name' => self::NAME, 'relationship' => 'father', 'phone_country_code' => '+91', 'phone_number' => self::NUMBER,
            'email' => self::MAIL,
        ];
    }

    private function add(array $over = [], int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('POST', $this->url($person), $as, $this->body($over));
    }

    private function addOk(array $over = [], int $person = self::ASHA): int
    {
        return (int) $this->add($over, $person)->assertStatus(201)->json('data.item.id');
    }

    private function rows(int $person = self::ASHA, bool $liveOnly = true): array
    {
        return DB::table('employee_emergency_contacts')->where('user_id', $person)->when($liveOnly, fn ($q) => $q->whereNull('deleted_at'))->orderBy('id')->get()->all();
    }

    // ---- reading ---------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_with_no_contacts_reads_an_empty_list_and_the_limit(): void
    {
        $r = $this->api('GET', $this->url(), self::ASHA)->assertOk()->json();

        $this->assertSame(1, $r['status']);
        $this->assertSame(['items' => [], 'can_edit' => true, 'max' => 5], $r['data']);
    }

    public function test_the_list_has_the_main_contact_first_then_the_oldest_and_every_key_of_the_contract(): void
    {
        $first = $this->addOk(['full_name' => 'First Contact']);
        $second = $this->addOk(['full_name' => 'Second Contact', 'relationship' => 'other', 'relationship_other' => 'Neighbour']);
        $third = $this->addOk(['full_name' => 'Third Contact', 'is_primary' => true]);

        $items = $this->api('GET', $this->url(), self::ASHA)->assertOk()->json('data.items');

        $this->assertSame([$third, $first, $second], array_column($items, 'id'), 'the main contact, then the oldest');
        $this->assertSame(
            ['id', 'full_name', 'relationship', 'relationship_label', 'relationship_other', 'phone_country_code', 'phone_number', 'alt_phone_country_code', 'alt_phone_number', 'email', 'is_primary'],
            array_keys($items[0])
        );
        $this->assertTrue($items[0]['is_primary']);
        $this->assertFalse($items[1]['is_primary']);
        $this->assertSame('Father', $items[0]['relationship_label']);
        $this->assertSame(['other', 'Other', 'Neighbour'], [$items[2]['relationship'], $items[2]['relationship_label'], $items[2]['relationship_other']]);
    }

    public function test_can_edit_is_true_for_the_person_and_for_hr_and_false_for_a_manager_and_an_auditor(): void
    {
        $this->addOk();

        foreach ([self::ASHA => true, self::HIRA => true, self::ADITI => true, self::MANAV => false, self::ARUN => false] as $caller => $canEdit) {
            $this->assertSame($canEdit, $this->api('GET', $this->url(), $caller)->assertOk()->json('data.can_edit'), "caller {$caller}");
        }
    }

    public function test_a_contact_of_another_person_never_shows_in_this_list(): void
    {
        $this->addOk(['full_name' => 'Contact Of Bharat'], self::BHARAT);

        $this->assertSame([], $this->api('GET', $this->url(self::ASHA), self::ASHA)->json('data.items'));
        $this->assertCount(1, $this->api('GET', $this->url(self::BHARAT), self::BHARAT)->json('data.items'));
    }

    // ---- adding ----------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_new_contact_is_created_with_201_and_the_item_and_the_digits_are_what_is_stored(): void
    {
        $r = $this->add(['phone_number' => '(09876) 54-321 0', 'alt_phone_country_code' => '+1', 'alt_phone_number' => '415 555 0100'])->assertStatus(201)->json();

        $this->assertSame(1, $r['status']);
        $this->assertSame('Emergency contact added.', $r['message']);
        $item = $r['data']['item'];
        $this->assertSame(['+91', '9876543210'], [$item['phone_country_code'], $item['phone_number']], 'brackets, spaces, hyphens and one leading zero are removed');
        $this->assertSame(['+1', '4155550100'], [$item['alt_phone_country_code'], $item['alt_phone_number']]);
        $this->assertSame(self::MAIL, $item['email']);

        $row = $this->rows()[0];
        $this->assertSame(self::T1, (int) $row->sub_institute_id, 'the organisation comes from the token');
        $this->assertSame(self::ASHA, (int) $row->user_id);
        $this->assertSame(self::HIRA, (int) $row->created_by);
    }

    public function test_the_organisation_and_the_person_in_the_body_are_ignored(): void
    {
        $this->add(['sub_institute_id' => self::T2, 'user_id' => self::BHARAT, 'created_by' => 1, 'is_primary' => false])->assertStatus(201);

        $row = $this->rows()[0];
        $this->assertSame([self::T1, self::ASHA], [(int) $row->sub_institute_id, (int) $row->user_id]);
        $this->assertSame([], $this->rows(self::BHARAT));
    }

    public function test_the_first_contact_is_the_main_contact_whatever_the_body_says(): void
    {
        $id = $this->addOk(['is_primary' => false]);

        $this->assertSame([$id => 1], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_setting_the_main_contact_clears_it_on_the_others_and_an_ordinary_add_does_not_touch_it(): void
    {
        $a = $this->addOk(['full_name' => 'Contact A']);
        $b = $this->addOk(['full_name' => 'Contact B']);
        $this->assertSame([$a => 1, $b => 0], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all());

        $c = $this->addOk(['full_name' => 'Contact C', 'is_primary' => true]);
        $this->assertSame([$a => 0, $b => 0, $c => 1], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_there_is_never_more_than_one_main_contact(): void
    {
        foreach (range(1, 5) as $i) {
            $this->addOk(['full_name' => "Contact {$i}", 'is_primary' => $i % 2 === 1]);
        }

        $this->assertSame(1, collect($this->rows())->sum(fn ($r) => (int) $r->is_primary));
    }

    // ---- the limit -------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_sixth_contact_is_refused_with_409_and_the_sentence_of_the_contract(): void
    {
        foreach (range(1, 5) as $i) {
            $this->addOk(['full_name' => "Contact {$i}"]);
        }

        $r = $this->add(['full_name' => 'Contact 6'])->assertStatus(409)->json();

        $this->assertSame(['status' => 0, 'message' => 'You can keep up to 5 emergency contacts.'], $r);
        $this->assertCount(5, $this->rows());
    }

    public function test_the_limit_counts_live_contacts_only_and_is_per_person(): void
    {
        $ids = [];
        foreach (range(1, 5) as $i) {
            $ids[] = $this->addOk(['full_name' => "Contact {$i}"]);
        }

        $this->addOk(['full_name' => 'Other person contact'], self::BHARAT);

        $this->api('DELETE', $this->url(self::ASHA, $ids[2]), self::HIRA)->assertOk();
        $this->add(['full_name' => 'Contact 6'])->assertStatus(201);
        $this->add(['full_name' => 'Contact 7'])->assertStatus(409);
    }

    // ---- validation: every rule of 4.2 -------------------------------------------------------------------------------------------------------------------------------------

    public static function refusedBodies(): array
    {
        $long = str_repeat('a', 151);

        return [
            'no name' => [['full_name' => ''], 'full_name', "Enter the contact's full name."],
            'a one-letter name' => [['full_name' => 'A'], 'full_name', "The contact's name needs at least 2 characters."],
            'a name of 151 characters' => [['full_name' => $long], 'full_name', "The contact's name can have up to 150 characters."],
            'no relationship' => [['relationship' => null], 'relationship', 'Choose how the contact is related to the employee.'],
            'a relationship that is not listed' => [['relationship' => 'cousin'], 'relationship', 'Choose one of the listed relationships.'],
            'other with no words' => [['relationship' => 'other'], 'relationship_other', 'Say how the contact is related to the employee.'],
            'other with 61 characters' => [['relationship' => 'other', 'relationship_other' => str_repeat('b', 61)], 'relationship_other', 'The relationship can have up to 60 characters.'],
            'no calling code' => [['phone_country_code' => ''], 'phone_country_code', 'Choose the country calling code of the phone number.'],
            'a calling code with no plus' => [['phone_country_code' => '91'], 'phone_country_code', 'Choose one of the listed country calling codes.'],
            'a calling code that is not listed' => [['phone_country_code' => '+999'], 'phone_country_code', 'Choose one of the listed country calling codes.'],
            'no number' => [['phone_number' => ''], 'phone_number', "Enter the contact's phone number."],
            'a number with letters' => [['phone_number' => '98765 4321x'], 'phone_number', 'The phone number can have digits only (spaces, hyphens and brackets are fine).'],
            'a number with a plus sign' => [['phone_number' => '+919876543210'], 'phone_number', 'The phone number can have digits only (spaces, hyphens and brackets are fine).'],
            'a number with a dot' => [['phone_country_code' => '+44', 'phone_number' => '7911.123456'], 'phone_number', 'The phone number can have digits only (spaces, hyphens and brackets are fine).'],
            'three digits' => [['phone_country_code' => '+44', 'phone_number' => '123'], 'phone_number', 'The phone number needs 4 to 14 digits.'],
            'fifteen digits' => [['phone_country_code' => '+44', 'phone_number' => '123456789012345'], 'phone_number', 'The phone number needs 4 to 14 digits.'],
            'an Indian number of nine digits' => [['phone_number' => '987654321'], 'phone_number', 'An Indian phone number needs exactly 10 digits and starts with 6, 7, 8 or 9.'],
            'an Indian number of eleven digits' => [['phone_number' => '98765432109'], 'phone_number', 'An Indian phone number needs exactly 10 digits and starts with 6, 7, 8 or 9.'],
            'an Indian number that starts with 5' => [['phone_number' => '5876543210'], 'phone_number', 'An Indian phone number needs exactly 10 digits and starts with 6, 7, 8 or 9.'],
            'an alternate number with no calling code' => [['alt_phone_number' => '4155550100'], 'alt_phone_country_code', 'Choose the country calling code of the alternate phone number.'],
            'an alternate Indian number of nine digits' => [['alt_phone_country_code' => '+91', 'alt_phone_number' => '987654321'], 'alt_phone_number', 'An Indian alternate phone number needs exactly 10 digits and starts with 6, 7, 8 or 9.'],
            'an email that is not one' => [['email' => 'not-an-email'], 'email', 'Enter a valid email address of up to 191 characters.'],
            'an email of 192 characters' => [['email' => str_repeat('c', 180) . '@example.test'], 'email', 'Enter a valid email address of up to 191 characters.'],
            'a main-contact flag that is not yes or no' => [['is_primary' => 'maybe'], 'is_primary', 'Say whether this is the main contact (yes or no).'],
        ];
    }

    #[DataProvider('refusedBodies')]
    public function test_every_rule_refuses_with_422_the_first_problem_as_the_message_and_writes_nothing(array $over, string $field, string $message): void
    {
        $r = $this->add($over)->assertStatus(422)->json();

        $this->assertSame(0, $r['status']);
        $this->assertSame($message, $r['message'], 'the message is the first problem');
        $this->assertArrayHasKey($field, $r['errors']);
        $this->assertSame($message, $r['errors'][$field][0]);
        $this->assertSame([], $this->rows(self::ASHA, false), 'a refused contact is not stored');
    }

    public function test_the_first_problem_follows_the_order_of_the_form_and_every_problem_is_listed(): void
    {
        $r = $this->add(['full_name' => '', 'phone_number' => '12', 'email' => 'nope'])->assertStatus(422)->json();

        $this->assertSame("Enter the contact's full name.", $r['message']);
        $this->assertSame(['full_name', 'phone_number', 'email'], array_keys($r['errors']));
    }

    public function test_the_numbers_that_are_allowed_are_accepted(): void
    {
        foreach ([
            ['+91', '9876543210'], ['+91', '09876543210'], ['+91', '6000000000'], ['+91', '98765-43210'], ['+91', '(98765) 43210'],
            ['+44', '7911123456'], ['+1', '2025550100'], ['+971', '501234567'], ['+44', '1234'], ['+44', '12345678901234'],
        ] as $n => [$code, $number]) {
            DB::table('employee_emergency_contacts')->delete(); // the limit of five is not what this test is about

            $this->add(['full_name' => 'Contact ' . $n, 'phone_country_code' => $code, 'phone_number' => $number])
                ->assertStatus(201);
        }
    }

    public function test_relationship_other_is_kept_for_other_and_dropped_for_every_other_relationship(): void
    {
        $other = $this->add(['relationship' => 'other', 'relationship_other' => '  Family   friend '])->assertStatus(201)->json('data.item');
        $this->assertSame('Family friend', $other['relationship_other'], 'trimmed, spaces collapsed');

        $father = $this->add(['full_name' => 'Another Contact', 'relationship' => 'father', 'relationship_other' => 'Ignored words'])->assertStatus(201)->json('data.item');
        $this->assertNull($father['relationship_other']);
    }

    public function test_an_alternate_calling_code_with_no_number_is_dropped_and_an_empty_email_is_none(): void
    {
        $item = $this->add(['alt_phone_country_code' => '+91', 'alt_phone_number' => '', 'email' => ''])->assertStatus(201)->json('data.item');

        $this->assertNull($item['alt_phone_country_code']);
        $this->assertNull($item['alt_phone_number']);
        $this->assertNull($item['email']);
    }

    public function test_a_json_number_for_the_phone_is_read_as_its_digits(): void
    {
        $this->api('POST', $this->url(), self::HIRA, $this->body(['phone_number' => 9876543210]))->assertStatus(201)->assertJsonPath('data.item.phone_number', '9876543210');
    }

    // ---- changing --------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_put_with_one_key_changes_that_key_only(): void
    {
        $id = $this->addOk(['alt_phone_country_code' => '+44', 'alt_phone_number' => '7911123456']);

        $r = $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['full_name' => 'Renamed Contact'])->assertOk()->json();

        $this->assertSame('Emergency contact saved.', $r['message']);
        $item = $r['data']['item'];
        $this->assertSame('Renamed Contact', $item['full_name']);
        $this->assertSame([self::NUMBER, self::MAIL, 'father', '+44', '7911123456'], [$item['phone_number'], $item['email'], $item['relationship'], $item['alt_phone_country_code'], $item['alt_phone_number']]);
    }

    public function test_a_put_is_checked_against_what_is_stored_so_a_change_cannot_make_the_whole_invalid(): void
    {
        $id = $this->addOk(['phone_country_code' => '+44', 'phone_number' => '123456789012']);

        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['phone_country_code' => '+91'])
            ->assertStatus(422)->assertJsonPath('message', 'An Indian phone number needs exactly 10 digits and starts with 6, 7, 8 or 9.');
        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['relationship' => 'other'])
            ->assertStatus(422)->assertJsonPath('message', 'Say how the contact is related to the employee.');

        $this->assertSame('+44', $this->rows()[0]->phone_country_code, 'nothing was changed');
    }

    public function test_a_contact_can_be_changed_to_other_in_one_request_and_back(): void
    {
        $id = $this->addOk();

        $this->api('PUT', $this->url(self::ASHA, $id), self::ASHA, ['relationship' => 'other', 'relationship_other' => 'Landlord'])->assertOk()->assertJsonPath('data.item.relationship_other', 'Landlord');
        $this->api('PUT', $this->url(self::ASHA, $id), self::ASHA, ['relationship' => 'mother'])->assertOk()->assertJsonPath('data.item.relationship_other', null);
    }

    public function test_the_main_contact_can_be_moved_by_a_put_and_taken_away_to_the_oldest_other(): void
    {
        $a = $this->addOk(['full_name' => 'Contact A']);
        $b = $this->addOk(['full_name' => 'Contact B']);
        $c = $this->addOk(['full_name' => 'Contact C']);

        $this->api('PUT', $this->url(self::ASHA, $c), self::HIRA, ['is_primary' => true])->assertOk()->assertJsonPath('data.item.is_primary', true);
        $this->assertSame([$a => 0, $b => 0, $c => 1], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all());

        $this->api('PUT', $this->url(self::ASHA, $c), self::HIRA, ['is_primary' => false])->assertOk()->assertJsonPath('data.item.is_primary', false);
        $this->assertSame([$a => 1, $b => 0, $c => 0], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all(), 'the oldest other contact became the main contact');
    }

    public function test_the_only_contact_stays_the_main_contact_even_if_the_flag_is_taken_away(): void
    {
        $id = $this->addOk();

        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['is_primary' => false])->assertOk()->assertJsonPath('data.item.is_primary', true);
    }

    public function test_a_put_for_a_contact_that_is_not_this_persons_or_is_removed_or_does_not_exist_is_404(): void
    {
        $mine = $this->addOk();
        $bharats = $this->addOk(['full_name' => 'Contact Of Bharat'], self::BHARAT);
        $removed = $this->addOk(['full_name' => 'Soon Removed']);
        $this->api('DELETE', $this->url(self::ASHA, $removed), self::HIRA)->assertOk();

        foreach ([$bharats, $removed, 987654, 0] as $contact) {
            $r = $this->api('PUT', $this->url(self::ASHA, $contact), self::HIRA, ['full_name' => 'Changed Name'])->assertStatus(404)->json();
            $this->assertSame(['status' => 0, 'message' => 'The emergency contact was not found.'], $r);
        }

        $this->assertSame('Contact Of Bharat', $this->rows(self::BHARAT)[0]->full_name, 'the other person\'s contact was not touched');
        $this->assertNotSame('Changed Name', $this->rows()[0]->full_name);
        $this->assertGreaterThan(0, $mine);
    }

    public function test_a_contact_of_another_organisation_is_404_even_for_that_organisations_own_id_in_this_path(): void
    {
        $theirs = (int) $this->add(['full_name' => 'Contact In Org Two'], self::CHIRAG, self::DEEPA)->assertStatus(201)->json('data.item.id');

        $this->api('PUT', $this->url(self::ASHA, $theirs), self::ADITI, ['full_name' => 'Changed Name'])->assertStatus(404);
        $this->api('DELETE', $this->url(self::ASHA, $theirs), self::ADITI)->assertStatus(404);
        $this->assertSame('Contact In Org Two', $this->rows(self::CHIRAG)[0]->full_name);
    }

    // ---- removing --------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_removed_contact_is_soft_deleted_and_leaves_the_list(): void
    {
        $a = $this->addOk(['full_name' => 'Contact A']);
        $b = $this->addOk(['full_name' => 'Contact B']);

        $r = $this->api('DELETE', $this->url(self::ASHA, $b), self::ASHA)->assertOk()->json();

        $this->assertSame(['status' => 1, 'message' => 'Emergency contact removed.', 'data' => null], $r);
        $this->assertSame([$a], array_column($this->api('GET', $this->url(), self::ASHA)->json('data.items'), 'id'));

        $stored = DB::table('employee_emergency_contacts')->find($b);
        $this->assertNotNull($stored->deleted_at);
        $this->assertSame(self::ASHA, (int) $stored->deleted_by);

        $this->api('DELETE', $this->url(self::ASHA, $b), self::ASHA)->assertStatus(404);
    }

    public function test_removing_the_main_contact_hands_it_to_the_oldest_remaining(): void
    {
        $a = $this->addOk(['full_name' => 'Contact A']);
        $b = $this->addOk(['full_name' => 'Contact B']);
        $c = $this->addOk(['full_name' => 'Contact C']);
        $this->api('PUT', $this->url(self::ASHA, $c), self::HIRA, ['is_primary' => true])->assertOk();

        $this->api('DELETE', $this->url(self::ASHA, $c), self::HIRA)->assertOk();

        $this->assertSame([$a => 1, $b => 0], collect($this->rows())->pluck('is_primary', 'id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$a, $b], array_column($this->api('GET', $this->url(), self::ASHA)->json('data.items'), 'id'));
    }

    public function test_removing_the_last_contact_leaves_an_empty_list_and_the_next_one_is_the_main_contact_again(): void
    {
        $only = $this->addOk();
        $this->api('DELETE', $this->url(self::ASHA, $only), self::HIRA)->assertOk();
        $this->assertSame([], $this->api('GET', $this->url(), self::ASHA)->json('data.items'));

        $next = $this->addOk(['full_name' => 'Next Contact']);
        $this->assertSame(1, (int) DB::table('employee_emergency_contacts')->find($next)->is_primary);
    }

    // ---- who may do what -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_person_themselves_hr_and_the_administrator_may_write(): void
    {
        $this->add(['full_name' => 'By The Person'], self::ASHA, self::ASHA)->assertStatus(201);
        $this->add(['full_name' => 'By Hr'], self::ASHA, self::HIRA)->assertStatus(201);
        $this->add(['full_name' => 'By The Administrator'], self::ASHA, self::ADITI)->assertStatus(201);
    }

    public function test_a_colleague_a_manager_and_an_auditor_may_not_write_and_nothing_changes(): void
    {
        $id = $this->addOk();

        $this->add(['full_name' => 'By A Colleague'], self::ASHA, self::BHARAT)->assertStatus(403)->assertJsonPath('message', "You do not have access to this person's record.");
        $this->add(['full_name' => 'By A Manager'], self::ASHA, self::MANAV)->assertStatus(403)->assertJsonPath('message', "You do not have permission to change this person's record.");
        $this->add(['full_name' => 'By An Auditor'], self::ASHA, self::ARUN)->assertStatus(403);
        $this->api('PUT', $this->url(self::ASHA, $id), self::MANAV, ['full_name' => 'Changed Name'])->assertStatus(403);
        $this->api('DELETE', $this->url(self::ASHA, $id), self::ARUN)->assertStatus(403);

        $this->assertCount(1, $this->rows());
    }

    public function test_a_colleague_may_not_read_but_a_manager_an_auditor_and_hr_may(): void
    {
        $this->addOk();

        $this->api('GET', $this->url(), self::BHARAT)->assertStatus(403)->assertJsonPath('message', "You do not have access to this person's record.");
        foreach ([self::MANAV, self::ARUN, self::HIRA, self::ADITI] as $caller) {
            $this->api('GET', $this->url(), $caller)->assertOk();
        }
    }

    public function test_a_person_of_another_organisation_is_not_found_to_read_or_to_write(): void
    {
        $this->api('GET', $this->url(self::CHIRAG), self::ADITI)->assertStatus(404)->assertJsonPath('message', 'The person was not found.');
        $this->add([], self::CHIRAG, self::ADITI)->assertStatus(404);
        $this->assertSame([], $this->rows(self::CHIRAG));
    }

    // ---- a host that has not run the migration yet ----------------------------------------------------------------------------------------------------------------------

    public function test_without_the_table_a_read_is_empty_and_a_write_says_so_in_one_plain_sentence(): void
    {
        Schema::drop('employee_emergency_contacts');

        $this->api('GET', $this->url(), self::ASHA)->assertOk()->assertExactJson([
            'status' => 1, 'message' => 'Emergency contacts loaded.', 'data' => ['items' => [], 'can_edit' => false, 'max' => 5],
        ]);

        $this->add()->assertStatus(409)->assertExactJson(['status' => 0, 'message' => 'This feature is not ready on this server yet.']);
        $this->api('PUT', $this->url(self::ASHA, 1), self::HIRA, ['full_name' => 'Changed Name'])->assertStatus(409);
        $this->api('DELETE', $this->url(self::ASHA, 1), self::HIRA)->assertStatus(409);
    }

    // ---- the audit entry ------------------------------------------------------------------------------------------------------------------------------------------------

    /** Everything an audit entry stores, as one string: the event row, its payload and summary, and every change row. */
    private function everythingStored(): string
    {
        $events = DB::table('g2g_event')->get()->map(fn ($e) => json_encode($e))->implode("\n");
        $changes = DB::table('g2g_audit_change')->get()->map(fn ($c) => json_encode($c))->implode("\n");

        return $events . "\n" . $changes;
    }

    public function test_an_add_a_change_and_a_removal_each_leave_one_entry_and_none_holds_the_name_the_number_or_the_email(): void
    {
        $this->buildAuditStore();

        $id = $this->addOk(['alt_phone_country_code' => '+44', 'alt_phone_number' => '7911123456']);
        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, [
            'full_name' => 'Renamed Kumarasamy', 'phone_number' => '9123456780', 'alt_phone_number' => '7911654321', 'email' => 'renamed.kumarasamy@example.test', 'relationship' => 'mother',
        ])->assertOk();
        $this->api('DELETE', $this->url(self::ASHA, $id), self::HIRA)->assertOk();

        $this->assertSame(
            ['employee.emergency_contact_added', 'employee.emergency_contact_changed', 'employee.emergency_contact_removed'],
            array_map(fn ($e) => $e->type, $this->auditEvents())
        );

        $stored = $this->everythingStored();
        foreach (['Kumarasamy', 'Renamed', self::NUMBER, '9123456780', '7911123456', '7911654321', 'example.test', '98765', '91234'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored, "the audit store must not hold '{$secret}'");
        }
    }

    public function test_the_entries_name_the_employee_and_the_actor_and_say_only_the_relationship_and_the_main_contact(): void
    {
        $this->buildAuditStore();
        $id = $this->addOk();

        $event = $this->auditEvents('employee.emergency_contact_added')[0];
        $payload = json_decode($event->payload, true);

        $this->assertSame(self::T1, (int) $event->sub_institute_id);
        $this->assertSame(self::HIRA, (int) $event->actor_id);
        $this->assertSame(['employee', self::ASHA], [$event->entity_type, (int) $event->entity_id]);
        $this->assertSame(self::ASHA, (int) $event->subject_user_id);
        $this->assertSame(['relationship' => 'Father', 'is_primary' => true], $payload['with']);
        $this->assertSame('employee.emergency_contact_added:' . $id, $event->idempotency_key);
        $this->assertStringContainsString('Hira Mehta added an emergency contact (Father) for Asha Patel', (string) $event->summary);
    }

    public function test_a_change_says_which_kind_of_detail_changed_with_the_value_hidden_and_the_relationship_in_words(): void
    {
        $this->buildAuditStore();
        $id = $this->addOk();
        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['full_name' => 'Renamed Kumarasamy', 'relationship' => 'mother', 'is_primary' => false, 'email' => 'other.address@example.test'])->assertOk();

        $event = $this->auditEvents('employee.emergency_contact_changed')[0];
        $changes = DB::table('g2g_audit_change')->where('event_id', $event->id)->get()->keyBy('field_key');

        $this->assertEqualsCanonicalizing(['full_name', 'relationship', 'email'], $changes->keys()->all(), 'is_primary did not change: the only contact stays the main one');
        foreach (['full_name', 'email'] as $hidden) {
            $row = $changes[$hidden];
            $this->assertSame('changed_only', $row->classification);
            $this->assertNull($row->old_raw);
            $this->assertNull($row->new_raw);
            $this->assertNull($row->old_display);
            $this->assertNull($row->new_display);
        }
        $this->assertSame(['Father', 'Mother'], [$changes['relationship']->old_display, $changes['relationship']->new_display]);
        $this->assertSame('Name', $changes['full_name']->field_label);
    }

    public function test_a_save_that_changes_nothing_leaves_no_entry(): void
    {
        $this->buildAuditStore();
        $id = $this->addOk();
        $before = count($this->auditEvents());

        $this->api('PUT', $this->url(self::ASHA, $id), self::HIRA, ['full_name' => self::NAME, 'phone_number' => self::NUMBER])->assertOk();

        $this->assertCount($before, $this->auditEvents());
    }

    public function test_a_refused_request_leaves_no_entry(): void
    {
        $this->buildAuditStore();

        $this->add(['phone_number' => '12'])->assertStatus(422);
        $this->add([], self::ASHA, self::BHARAT)->assertStatus(403);
        $this->add([], self::CHIRAG, self::ADITI)->assertStatus(404);

        $this->assertSame([], $this->auditEvents());
    }

    public function test_the_limit_refusal_leaves_no_entry_and_the_catalogue_knows_the_three_types(): void
    {
        $this->buildAuditStore();
        foreach (range(1, 5) as $i) {
            $this->addOk(['full_name' => "Contact {$i}"]);
        }
        $this->add(['full_name' => 'Contact 6'])->assertStatus(409);

        $this->assertCount(5, $this->auditEvents('employee.emergency_contact_added'));
        foreach (['added', 'changed', 'removed'] as $kind) {
            $this->assertNotNull(\App\Domain\Audit\AuditCatalogue::definition("employee.emergency_contact_{$kind}"), $kind);
        }
    }
}
