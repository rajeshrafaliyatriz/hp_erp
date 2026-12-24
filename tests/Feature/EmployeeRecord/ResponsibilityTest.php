<?php

namespace Tests\Feature\EmployeeRecord;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The level of responsibility and the responsibilities of an employee (CONTRACT 4.3): how the level is worked out from the stored row ids, what is written, every validation rule, the limit
 * of twenty, who may read and who may change, a host without the new table, and what the audit entries hold (the level NAMES, never the row ids; never the text of the details).
 */
class ResponsibilityTest extends TestCase
{
    use BuildsEmployeeRecordWorld;

    private const NO_LEVEL_MESSAGE = 'Choose a level from 1 to 7, or clear it.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRecordWorld();
    }

    private function read(int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('GET', "/api/employee-record/{$person}/responsibility", $as);
    }

    private function putLevel(mixed $level, int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('PUT', "/api/employee-record/{$person}/level", $as, ['level' => $level]);
    }

    /** @return array<string, mixed> a valid body, with the given keys replaced */
    private function body(array $over = []): array
    {
        return $over + ['level' => 3, 'title' => 'Own the quarterly budget review', 'details' => 'Prepares the review and presents it to the leadership team.'];
    }

    private function add(array $over = [], int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('POST', "/api/employee-record/{$person}/responsibilities", $as, $this->body($over));
    }

    private function addOk(array $over = [], int $person = self::ASHA, int $as = self::HIRA): int
    {
        return (int) $this->add($over, $person, $as)->assertStatus(201)->json('data.item.id');
    }

    private function change(int $id, array $body, int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('PUT', "/api/employee-record/{$person}/responsibilities/{$id}", $as, $body);
    }

    private function remove(int $id, int $person = self::ASHA, int $as = self::HIRA): TestResponse
    {
        return $this->api('DELETE', "/api/employee-record/{$person}/responsibilities/{$id}", $as);
    }

    private function storedLevel(int $person = self::ASHA): mixed
    {
        return DB::table('tbluser')->where('id', $person)->value('subject_ids');
    }

    private function setStored(?string $value, int $person = self::ASHA): void
    {
        DB::table('tbluser')->where('id', $person)->update(['subject_ids' => $value]);
    }

    /** @return list<object> */
    private function rows(int $person = self::ASHA, bool $liveOnly = true): array
    {
        return DB::table('employee_responsibilities')->where('user_id', $person)->when($liveOnly, fn ($q) => $q->whereNull('deleted_at'))->orderBy('id')->get()->all();
    }

    // ---- reading the level -----------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_with_no_level_and_no_items_reads_the_seven_levels_and_the_limit(): void
    {
        $r = $this->read()->assertOk()->json();

        $this->assertSame(1, $r['status']);
        $this->assertSame(['level', 'levels', 'items', 'can_edit', 'max'], array_keys($r['data']));
        $this->assertNull($r['data']['level']);
        $this->assertSame([], $r['data']['items']);
        $this->assertSame(20, $r['data']['max']);
        $this->assertSame(range(1, 7), array_column($r['data']['levels'], 'number'));
        $this->assertSame(['Follow', 'Assist', 'Apply', 'Enable', 'Ensure, advise', 'Initiate, influence', 'Set strategy, inspire'], array_column($r['data']['levels'], 'name'));
        $this->assertSame(['number', 'name'], array_keys($r['data']['levels'][0]), 'a level in the list is a number and a name only: the descriptions come from the competency library');
    }

    public function test_the_level_is_the_level_of_the_stored_row_and_not_the_lowest_row_of_that_level(): void
    {
        $this->setStored('35');

        $level = $this->read()->assertOk()->json('data.level');

        $this->assertSame(['number' => 3, 'name' => 'Apply', 'essence' => 'Essence of level 3.'], $level);
    }

    public function test_every_lowest_row_id_is_the_level_it_belongs_to(): void
    {
        foreach (range(1, 7) as $number) {
            $this->setStored((string) $this->lowestRowOfLevel($number));

            $this->assertSame($number, $this->read()->json('data.level.number'), "row {$this->lowestRowOfLevel($number)}");
        }
    }

    public function test_a_comma_list_takes_the_first_id_that_exists(): void
    {
        $this->setStored('33,34');
        $this->assertSame(3, $this->read()->json('data.level.number'));

        $this->setStored('9999, 66');
        $this->assertSame(5, $this->read()->json('data.level.number'), 'the first id that exists in the table, with or without spaces');

        $this->setStored('34,1');
        $this->assertSame(3, $this->read()->json('data.level.number'), 'in the order they were stored, not the lowest');
    }

    public function test_a_stored_value_that_matches_no_row_is_no_level_and_never_an_error(): void
    {
        foreach (['9999', '9999,10000', 'abc', '0', '-5', '3.5', ',,,', ' ', ''] as $stored) {
            $this->setStored($stored);

            $r = $this->read()->assertOk()->json();

            $this->assertSame(1, $r['status'], "stored '{$stored}'");
            $this->assertNull($r['data']['level'], "stored '{$stored}'");
        }

        $this->setStored(null);
        $this->assertNull($this->read()->assertOk()->json('data.level'));
    }

    public function test_a_row_whose_level_is_not_between_one_and_seven_is_no_level(): void
    {
        DB::table('s_level_responsibility')->insert(['id' => 500, 'level' => '9', 'guiding_phrase' => 'Not a level']);
        $this->setStored('500');

        $this->assertNull($this->read()->assertOk()->json('data.level'));
    }

    public function test_without_the_table_of_levels_nothing_is_made_up(): void
    {
        $this->setStored('33');
        Schema::drop('s_level_responsibility');

        $data = $this->read()->assertOk()->json('data');

        $this->assertNull($data['level']);
        $this->assertSame([], $data['levels']);
    }

    public function test_a_level_that_does_not_exist_in_the_table_is_left_out_of_the_list(): void
    {
        DB::table('s_level_responsibility')->where('level', '6')->delete();

        $this->assertSame([1, 2, 3, 4, 5, 7], array_column($this->read()->json('data.levels'), 'number'));
    }

    // ---- setting the level -----------------------------------------------------------------------------------------------------------------------------------------------

    public function test_setting_a_level_stores_the_lowest_row_id_of_that_level_and_returns_the_level(): void
    {
        $this->at('2026-12-23 11:30:00');
        $r = $this->putLevel(3)->assertOk()->json();

        $this->assertSame(1, $r['status']);
        $this->assertSame('Level of responsibility saved.', $r['message']);
        $this->assertSame(['level' => ['number' => 3, 'name' => 'Apply', 'essence' => 'Essence of level 3.']], $r['data']);

        $row = DB::table('tbluser')->where('id', self::ASHA)->first();
        $this->assertSame('33', (string) $row->subject_ids, 'level 3 is stored as the lowest row id of level 3 (not as the number 3)');
        $this->assertSame(self::HIRA, (int) $row->updated_by);
        $this->assertSame('2026-12-23 11:30:00', Carbon::parse($row->updated_at)->format('Y-m-d H:i:s'));
        $this->assertSame('Asha', $row->first_name, 'nothing else of the person changes');
        $this->assertSame($this->read()->json('data.level'), $r['data']['level']);
    }

    public function test_each_level_from_one_to_seven_is_stored_as_its_lowest_row_id(): void
    {
        foreach (range(1, 7) as $number) {
            $this->putLevel($number)->assertOk()->assertJsonPath('data.level.number', $number);

            $this->assertSame((string) $this->lowestRowOfLevel($number), (string) $this->storedLevel());
        }
    }

    public function test_a_level_given_as_text_is_accepted_and_null_clears_it(): void
    {
        $this->putLevel('4')->assertOk()->assertJsonPath('data.level.number', 4);
        $this->assertSame('49', (string) $this->storedLevel());

        $this->putLevel(null)->assertOk()->assertExactJson(['status' => 1, 'message' => 'Level of responsibility saved.', 'data' => ['level' => null]]);
        $this->assertNull($this->storedLevel());
        $this->assertNull($this->read()->json('data.level'));
    }

    public function test_an_empty_text_is_the_same_as_null_and_clears_the_level(): void
    {
        $this->setStored('33');

        $this->putLevel('')->assertOk()->assertJsonPath('data.level', null);

        $this->assertNull($this->storedLevel());
    }

    public function test_a_level_stored_under_another_row_of_the_same_level_is_tidied_to_the_lowest_row(): void
    {
        $this->setStored('35,36');

        $this->putLevel(3)->assertOk();

        $this->assertSame('33', (string) $this->storedLevel());
    }

    /** @return array<string, array{0: mixed}> */
    public static function badLevels(): array
    {
        return [
            'zero' => [0], 'eight' => [8], 'negative' => [-1], 'text' => ['abc'], 'a fraction' => [3.5], 'true' => [true], 'a list' => [[3]],
            'a number in text with a letter' => ['3a'], 'large' => [100000],
        ];
    }

    #[DataProvider('badLevels')]
    public function test_a_level_that_is_not_one_to_seven_is_refused_and_nothing_is_written(mixed $level): void
    {
        $this->setStored('17');

        $r = $this->putLevel($level)->assertStatus(422)->json();

        $this->assertSame(0, $r['status']);
        $this->assertSame(self::NO_LEVEL_MESSAGE, $r['message']);
        $this->assertSame([self::NO_LEVEL_MESSAGE], $r['errors']['level']);
        $this->assertSame('17', (string) $this->storedLevel(), 'the stored level is untouched');
    }

    public function test_a_body_without_the_level_key_is_refused_and_does_not_clear_the_level(): void
    {
        $this->setStored('17');

        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', self::HIRA, [])->assertStatus(422)->assertJsonPath('message', self::NO_LEVEL_MESSAGE);
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', self::HIRA, ['subject_ids' => '1'])->assertStatus(422);

        $this->assertSame('17', (string) $this->storedLevel());
    }

    public function test_a_level_the_table_has_no_row_for_is_refused_in_one_plain_sentence(): void
    {
        DB::table('s_level_responsibility')->where('level', '5')->delete();

        $this->putLevel(5)->assertStatus(422)->assertJsonPath('message', 'That level of responsibility is not available on this server.');
        $this->assertNull($this->storedLevel());
    }

    public function test_only_the_level_is_taken_from_the_body(): void
    {
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', self::HIRA, [
            'level' => 2, 'subject_ids' => '97', 'user_id' => self::BHARAT, 'sub_institute_id' => self::T2, 'first_name' => 'Changed',
        ])->assertOk();

        $this->assertSame('17', (string) $this->storedLevel());
        $this->assertNull($this->storedLevel(self::BHARAT));
        $this->assertSame('Asha', DB::table('tbluser')->where('id', self::ASHA)->value('first_name'));
    }

    public function test_the_level_of_one_person_never_changes_another(): void
    {
        $this->setStored('1', self::BHARAT);

        $this->putLevel(7)->assertOk();

        $this->assertSame('1', (string) $this->storedLevel(self::BHARAT));
    }

    // ---- who may do what with the level ---------------------------------------------------------------------------------------------------------------------------------

    public function test_hr_and_the_administrator_may_set_the_level(): void
    {
        $this->putLevel(2, self::ASHA, self::HIRA)->assertOk();
        $this->putLevel(3, self::ASHA, self::ADITI)->assertOk();

        $this->assertSame('33', (string) $this->storedLevel());
    }

    public function test_the_person_themselves_a_colleague_a_manager_and_an_auditor_may_not_set_the_level(): void
    {
        $this->setStored('17');

        foreach ([self::ASHA, self::BHARAT, self::MANAV, self::ARUN] as $caller) {
            $this->putLevel(5, self::ASHA, $caller)->assertStatus(403)->assertJsonPath('status', 0);
        }

        $this->assertSame('17', (string) $this->storedLevel());
    }

    public function test_no_token_is_401_and_a_person_of_another_organisation_is_not_found(): void
    {
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/level', null, ['level' => 2])->assertStatus(401)->assertJsonPath('message', 'Token not provided');

        $this->putLevel(2, self::CHIRAG, self::ADITI)->assertStatus(404)->assertJsonPath('message', 'The person was not found.');
        $this->assertNull($this->storedLevel(self::CHIRAG));
    }

    public function test_the_level_of_a_person_who_is_not_a_person_is_not_found(): void
    {
        $this->putLevel(2, 999999)->assertStatus(404)->assertJsonPath('message', 'The person was not found.');
        $this->api('PUT', '/api/employee-record/abc/level', self::HIRA, ['level' => 2])->assertStatus(404);
    }

    // ---- the audit entry for the level ---------------------------------------------------------------------------------------------------------------------------------

    public function test_setting_the_level_leaves_one_entry_with_the_names_and_never_the_row_ids(): void
    {
        $this->buildAuditStore();

        $this->putLevel(3)->assertOk();
        $this->putLevel(5)->assertOk();
        $this->putLevel(null)->assertOk();

        $events = $this->auditEvents('employee.level_changed');
        $this->assertCount(3, $events);
        $this->assertCount(3, $this->auditEvents(), 'one entry for each change and nothing else');

        $changes = fn (int $i) => DB::table('g2g_audit_change')->where('event_id', $events[$i]->id)->get();

        $first = $changes(0);
        $this->assertCount(1, $first);
        $this->assertSame('level', $first[0]->field_key);
        $this->assertSame('Level of responsibility', $first[0]->field_label);
        $this->assertNull($first[0]->old_raw);
        $this->assertSame('Apply', $first[0]->new_raw);
        $this->assertSame('Apply', $first[0]->new_display);

        $second = $changes(1)[0];
        $this->assertSame(['Apply', 'Ensure, advise'], [$second->old_raw, $second->new_raw]);

        $third = $changes(2)[0];
        $this->assertSame(['Ensure, advise', null], [$third->old_raw, $third->new_raw]);

        $this->assertSame([self::T1, self::HIRA, self::ASHA], [(int) $events[0]->sub_institute_id, (int) $events[0]->actor_id, (int) $events[0]->subject_user_id]);
        $this->assertSame(['employee', self::ASHA], [$events[0]->entity_type, (int) $events[0]->entity_id]);
        $this->assertStringContainsString('Hira Mehta changed the level of responsibility of Asha Patel from not set to Apply', (string) $events[0]->summary);
    }

    public function test_a_save_that_leaves_the_level_as_it_was_leaves_no_entry(): void
    {
        $this->buildAuditStore();
        $this->putLevel(3)->assertOk();
        $this->setStored('35');

        $this->putLevel(3)->assertOk();
        $this->putLevel(3)->assertOk();

        $this->assertCount(1, $this->auditEvents('employee.level_changed'));
    }

    public function test_clearing_a_level_that_was_never_set_leaves_no_entry(): void
    {
        $this->buildAuditStore();

        $this->putLevel(null)->assertOk();
        $this->setStored('not a level');
        $this->putLevel(null)->assertOk();

        $this->assertSame([], $this->auditEvents());
        $this->assertNull($this->storedLevel());
    }

    public function test_a_refused_level_leaves_no_entry(): void
    {
        $this->buildAuditStore();

        $this->putLevel(9)->assertStatus(422);
        $this->putLevel(3, self::ASHA, self::BHARAT)->assertStatus(403);
        $this->putLevel(3, self::CHIRAG, self::ADITI)->assertStatus(404);

        $this->assertSame([], $this->auditEvents());
    }

    // ---- reading and adding responsibilities --------------------------------------------------------------------------------------------------------------------------

    public function test_a_new_responsibility_is_created_with_201_and_every_key_of_the_contract(): void
    {
        $r = $this->add(['title' => '  Own   the budget  ', 'details' => "  Line one.\r\nLine two.  "])->assertStatus(201)->json();

        $this->assertSame(1, $r['status']);
        $this->assertSame('Responsibility added.', $r['message']);
        $item = $r['data']['item'];
        $this->assertSame(['id', 'level', 'level_name', 'title', 'details', 'created_at'], array_keys($item));
        $this->assertSame([3, 'Apply'], [$item['level'], $item['level_name']]);
        $this->assertSame('Own the budget', $item['title'], 'spaces are collapsed and trimmed');
        $this->assertSame("Line one.\nLine two.", $item['details']);
        $this->assertSame('2026-12-23T10:00:00+00:00', $item['created_at']);

        $row = $this->rows()[0];
        $this->assertSame([self::T1, self::ASHA, self::HIRA], [(int) $row->sub_institute_id, (int) $row->user_id, (int) $row->created_by], 'the organisation comes from the token, the person from the path');
    }

    public function test_the_details_are_optional(): void
    {
        $a = $this->add(['details' => null])->assertStatus(201)->json('data.item.details');
        $b = $this->add(['details' => ''])->assertStatus(201)->json('data.item.details');
        $c = $this->api('POST', '/api/employee-record/' . self::ASHA . '/responsibilities', self::HIRA, ['level' => 2, 'title' => 'No details here'])->assertStatus(201)->json('data.item.details');

        $this->assertSame([null, null, null], [$a, $b, $c]);
    }

    public function test_the_organisation_the_person_and_the_author_in_the_body_are_ignored(): void
    {
        $this->add(['sub_institute_id' => self::T2, 'user_id' => self::BHARAT, 'created_by' => 1, 'sort_order' => 40, 'deleted_at' => '2026-01-01 00:00:00'])->assertStatus(201);

        $row = $this->rows()[0];
        $this->assertSame([self::T1, self::ASHA, self::HIRA], [(int) $row->sub_institute_id, (int) $row->user_id, (int) $row->created_by]);
        $this->assertNull($row->deleted_at);
        $this->assertSame([], $this->rows(self::BHARAT));
    }

    public function test_the_list_is_in_the_order_they_were_added_and_holds_only_this_persons_live_items(): void
    {
        $first = $this->addOk(['title' => 'First responsibility']);
        $second = $this->addOk(['title' => 'Second responsibility', 'level' => 5]);
        $gone = $this->addOk(['title' => 'Removed responsibility']);
        $third = $this->addOk(['title' => 'Third responsibility', 'level' => 1]);
        $this->addOk(['title' => 'Belongs to Bharat'], self::BHARAT);
        $this->remove($gone)->assertOk();

        $items = $this->read()->assertOk()->json('data.items');

        $this->assertSame([$first, $second, $third], array_column($items, 'id'));
        $this->assertSame([3, 5, 1], array_column($items, 'level'));
        $this->assertSame(['Apply', 'Ensure, advise', 'Follow'], array_column($items, 'level_name'));
        $this->assertSame(['Belongs to Bharat'], array_column($this->read(self::BHARAT)->json('data.items'), 'title'));
    }

    public function test_the_boundaries_of_every_rule_are_accepted(): void
    {
        $this->add(['level' => 1, 'title' => 'abc', 'details' => str_repeat('d', 500)])->assertStatus(201);
        $this->add(['level' => 7, 'title' => str_repeat('t', 150), 'details' => null])->assertStatus(201);
        $this->add(['level' => '7', 'title' => 'Level as text'])->assertStatus(201)->assertJsonPath('data.item.level', 7);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> the body, the field that is refused, the sentence */
    public static function refusedBodies(): array
    {
        return [
            'no level' => [['level' => null], 'level', 'Choose a level from 1 to 7.'],
            'level zero' => [['level' => 0], 'level', 'Choose a level from 1 to 7.'],
            'level eight' => [['level' => 8], 'level', 'Choose a level from 1 to 7.'],
            'level text' => [['level' => 'high'], 'level', 'Choose a level from 1 to 7.'],
            'level fraction' => [['level' => 2.5], 'level', 'Choose a level from 1 to 7.'],
            'no title' => [['title' => null], 'title', 'Enter what the person is responsible for.'],
            'blank title' => [['title' => '   '], 'title', 'Enter what the person is responsible for.'],
            'title of two' => [['title' => 'ab'], 'title', 'The title needs at least 3 characters.'],
            'title of one with spaces' => [['title' => '  a   '], 'title', 'The title needs at least 3 characters.'],
            'title of 151' => [['title' => 'x'], 'title', 'The title can have up to 150 characters.'],
            'details of 501' => [['details' => 'x'], 'details', 'The details can have up to 500 characters.'],
            'details not text' => [['details' => ['a']], 'details', 'The details must be text.'],
        ];
    }

    #[DataProvider('refusedBodies')]
    public function test_every_rule_refuses_with_a_plain_sentence_and_nothing_is_written(array $over, string $field, string $message): void
    {
        if ($field === 'title' && ($over['title'] ?? null) === 'x') {
            $over['title'] = str_repeat('x', 151);
        }
        if ($field === 'details' && ($over['details'] ?? null) === 'x') {
            $over['details'] = str_repeat('x', 501);
        }

        $r = $this->add($over)->assertStatus(422)->json();

        $this->assertSame(0, $r['status']);
        $this->assertSame($message, $r['message'], 'the first problem is the message');
        $this->assertSame([$message], $r['errors'][$field]);
        $this->assertSame([], $this->rows());
    }

    public function test_every_problem_is_in_the_errors_and_the_first_one_is_the_message(): void
    {
        $r = $this->api('POST', '/api/employee-record/' . self::ASHA . '/responsibilities', self::HIRA, ['level' => 12, 'title' => 'a'])->assertStatus(422)->json();

        $this->assertSame('Choose a level from 1 to 7.', $r['message']);
        $this->assertSame(['level', 'title'], array_keys($r['errors']));
    }

    public function test_a_title_made_of_multibyte_letters_is_counted_in_characters(): void
    {
        $this->add(['title' => str_repeat('é', 150)])->assertStatus(201);
        $this->add(['title' => str_repeat('é', 151)])->assertStatus(422);
        $this->add(['title' => 'éé'])->assertStatus(422);
    }

    // ---- the limit of twenty --------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_twenty_first_responsibility_is_refused_with_409_and_a_removed_one_makes_room(): void
    {
        $last = 0;
        foreach (range(1, 20) as $i) {
            $last = $this->addOk(['title' => "Responsibility {$i}"]);
        }

        $this->add(['title' => 'Responsibility 21'])->assertStatus(409)->assertExactJson(['status' => 0, 'message' => 'You can keep up to 20 responsibilities.']);
        $this->assertCount(20, $this->rows());

        $this->remove($last)->assertOk();
        $this->add(['title' => 'Responsibility 21'])->assertStatus(201);
        $this->assertCount(20, $this->rows());
        $this->assertCount(21, $this->rows(self::ASHA, false), 'a removal is a soft delete');
    }

    public function test_the_limit_is_per_person(): void
    {
        foreach (range(1, 20) as $i) {
            $this->addOk(['title' => "Responsibility {$i}"]);
        }

        $this->add(['title' => 'Belongs to Bharat'], self::BHARAT)->assertStatus(201);
    }

    // ---- changing ---------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_change_with_some_keys_keeps_the_others(): void
    {
        $id = $this->addOk(['level' => 3, 'title' => 'Original title', 'details' => 'Original details']);

        $this->change($id, ['title' => 'New title'])->assertOk()->assertJsonPath('data.item.title', 'New title')->assertJsonPath('data.item.level', 3)->assertJsonPath('data.item.details', 'Original details');
        $this->change($id, ['level' => 6])->assertOk()->assertJsonPath('data.item.level', 6)->assertJsonPath('data.item.level_name', 'Initiate, influence')->assertJsonPath('data.item.title', 'New title');
        $this->change($id, ['details' => null])->assertOk()->assertJsonPath('data.item.details', null)->assertJsonPath('data.item.level', 6);

        $row = $this->rows()[0];
        $this->assertSame([6, 'New title', null, self::HIRA], [(int) $row->level, $row->title, $row->details, (int) $row->updated_by]);
    }

    public function test_a_change_answers_with_the_message_and_the_item_and_keeps_the_position(): void
    {
        $first = $this->addOk(['title' => 'First responsibility']);
        $second = $this->addOk(['title' => 'Second responsibility']);

        $r = $this->change($first, ['title' => 'First, changed'])->assertOk()->json();

        $this->assertSame('Responsibility saved.', $r['message']);
        $this->assertSame($first, $r['data']['item']['id']);
        $this->assertSame([$first, $second], array_column($this->read()->json('data.items'), 'id'));
    }

    #[DataProvider('refusedBodies')]
    public function test_a_change_is_checked_by_the_same_rules_and_leaves_the_responsibility_as_it_was(array $over, string $field, string $message): void
    {
        $id = $this->addOk();
        if ($field === 'title' && ($over['title'] ?? null) === 'x') {
            $over['title'] = str_repeat('x', 151);
        }
        if ($field === 'details' && ($over['details'] ?? null) === 'x') {
            $over['details'] = str_repeat('x', 501);
        }

        $before = (array) $this->rows()[0];
        $r = $this->change($id, $over)->assertStatus(422)->json();

        $this->assertSame($message, $r['message']);
        $this->assertSame($before, (array) $this->rows()[0], 'nothing is written');
    }

    public function test_a_responsibility_of_another_person_or_a_removed_one_or_one_that_does_not_exist_is_not_found(): void
    {
        $mine = $this->addOk();
        $bharats = $this->addOk(['title' => 'Belongs to Bharat'], self::BHARAT);
        $gone = $this->addOk(['title' => 'Removed responsibility']);
        $this->remove($gone)->assertOk();

        foreach ([$bharats, $gone, 999999, 0] as $id) {
            $this->change($id, ['title' => 'Changed title'])->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'The responsibility was not found.']);
            $this->remove($id)->assertStatus(404)->assertJsonPath('message', 'The responsibility was not found.');
        }
        $this->api('PUT', '/api/employee-record/' . self::ASHA . '/responsibilities/abc', self::HIRA, ['title' => 'Changed title'])->assertStatus(404);
        $this->api('DELETE', '/api/employee-record/' . self::ASHA . '/responsibilities/1e3', self::HIRA)->assertStatus(404);

        $this->assertSame('Belongs to Bharat', DB::table('employee_responsibilities')->where('id', $bharats)->value('title'));
        $this->assertSame([$mine], array_map(fn ($r) => (int) $r->id, $this->rows()));
    }

    public function test_a_responsibility_cannot_be_reached_through_a_person_of_another_organisation(): void
    {
        $deepas = $this->addOk(['title' => 'Belongs to Deepa'], self::DEEPA, self::DEEPA);

        $this->change($deepas, ['title' => 'Changed title'], self::DEEPA, self::ADITI)->assertStatus(404)->assertJsonPath('message', 'The person was not found.');
        $this->change($deepas, ['title' => 'Changed title'], self::ASHA, self::ADITI)->assertStatus(404)->assertJsonPath('message', 'The responsibility was not found.');
        $this->assertSame('Belongs to Deepa', DB::table('employee_responsibilities')->where('id', $deepas)->value('title'));
    }

    // ---- removing ---------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_removal_is_a_soft_delete_and_the_item_leaves_the_list(): void
    {
        $id = $this->addOk();
        $keep = $this->addOk(['title' => 'Stays in the list']);

        $this->remove($id)->assertOk()->assertExactJson(['status' => 1, 'message' => 'Responsibility removed.', 'data' => null]);

        $row = DB::table('employee_responsibilities')->where('id', $id)->first();
        $this->assertNotNull($row->deleted_at);
        $this->assertSame(self::HIRA, (int) $row->deleted_by);
        $this->assertSame([$keep], array_column($this->read()->json('data.items'), 'id'));
        $this->remove($id)->assertStatus(404);
    }

    // ---- who may do what with the items ---------------------------------------------------------------------------------------------------------------------------------

    public function test_the_person_themselves_a_colleague_a_manager_and_an_auditor_may_not_change_the_items(): void
    {
        $id = $this->addOk();

        foreach ([self::ASHA, self::BHARAT, self::MANAV, self::ARUN] as $caller) {
            $this->add(['title' => 'Added by someone else'], self::ASHA, $caller)->assertStatus(403);
            $this->change($id, ['title' => 'Changed by someone else'], self::ASHA, $caller)->assertStatus(403);
            $this->remove($id, self::ASHA, $caller)->assertStatus(403);
        }

        $this->assertCount(1, $this->rows());
        $this->assertSame('Own the quarterly budget review', $this->rows()[0]->title);
    }

    public function test_hr_and_the_administrator_may_change_the_items(): void
    {
        $id = $this->addOk();

        $this->add(['title' => 'Added by the administrator'], self::ASHA, self::ADITI)->assertStatus(201);
        $this->change($id, ['title' => 'Changed by the administrator'], self::ASHA, self::ADITI)->assertOk();
        $this->remove($id, self::ASHA, self::HIRA)->assertOk();
    }

    public function test_a_colleague_may_not_read_but_the_person_a_manager_an_auditor_and_hr_may(): void
    {
        $this->read(self::ASHA, self::BHARAT)->assertStatus(403)->assertJsonPath('message', "You do not have access to this person's record.");

        foreach ([self::ASHA, self::MANAV, self::ARUN, self::HIRA, self::ADITI] as $caller) {
            $this->read(self::ASHA, $caller)->assertOk();
        }
    }

    public function test_can_edit_is_true_only_for_hr_and_the_administrator(): void
    {
        foreach ([self::HIRA => true, self::ADITI => true, self::ASHA => false, self::MANAV => false, self::ARUN => false] as $caller => $canEdit) {
            $this->assertSame($canEdit, $this->read(self::ASHA, $caller)->assertOk()->json('data.can_edit'), "caller {$caller}");
        }
    }

    public function test_a_person_of_another_organisation_is_not_found_to_read_or_to_write(): void
    {
        $this->read(self::CHIRAG, self::ADITI)->assertStatus(404)->assertJsonPath('message', 'The person was not found.');
        $this->add([], self::CHIRAG, self::ADITI)->assertStatus(404);
        $this->assertSame([], $this->rows(self::CHIRAG));
    }

    public function test_a_removed_person_is_not_found(): void
    {
        DB::table('tbluser')->where('id', self::BHARAT)->update(['deleted_at' => '2026-12-01 00:00:00']);

        $this->read(self::BHARAT)->assertStatus(404);
        $this->add([], self::BHARAT)->assertStatus(404);
    }

    // ---- a host that has not run the migration yet ----------------------------------------------------------------------------------------------------------------------

    public function test_without_the_table_the_read_has_no_items_the_level_still_works_and_an_item_write_says_so_in_one_plain_sentence(): void
    {
        $this->setStored('33');
        Schema::drop('employee_responsibilities');

        $data = $this->read()->assertOk()->json('data');
        $this->assertSame(3, $data['level']['number']);
        $this->assertSame([], $data['items']);
        $this->assertTrue($data['can_edit'], 'the level needs no new table');

        $this->putLevel(4)->assertOk()->assertJsonPath('data.level.number', 4);
        $this->add()->assertStatus(409)->assertExactJson(['status' => 0, 'message' => 'This feature is not ready on this server yet.']);
        $this->change(1, ['title' => 'Changed title'])->assertStatus(409);
        $this->remove(1)->assertStatus(409);
    }

    // ---- the audit entries for the items ---------------------------------------------------------------------------------------------------------------------------------

    /** Everything an audit entry stores, as one string: the event row, its payload and summary, and every change row. */
    private function everythingStored(): string
    {
        $events = DB::table('g2g_event')->get()->map(fn ($e) => json_encode($e))->implode("\n");
        $changes = DB::table('g2g_audit_change')->get()->map(fn ($c) => json_encode($c))->implode("\n");

        return $events . "\n" . $changes;
    }

    public function test_an_add_a_change_and_a_removal_each_leave_one_entry_with_the_level_and_the_title(): void
    {
        $this->buildAuditStore();

        $id = $this->addOk(['title' => 'Own the budget review', 'details' => 'Confidential working notes for the review']);
        $this->change($id, ['title' => 'Own the annual budget', 'level' => 5, 'details' => 'Different confidential working notes'])->assertOk();
        $this->remove($id)->assertOk();

        $this->assertSame(
            ['employee.responsibility_added', 'employee.responsibility_changed', 'employee.responsibility_removed'],
            array_map(fn ($e) => $e->type, $this->auditEvents())
        );

        $added = $this->auditEvents('employee.responsibility_added')[0];
        $this->assertSame(['level' => 3, 'title' => 'Own the budget review'], json_decode($added->payload, true)['with']);
        $this->assertSame([self::T1, self::HIRA, self::ASHA], [(int) $added->sub_institute_id, (int) $added->actor_id, (int) $added->subject_user_id]);
        $this->assertSame('employee.responsibility_added:' . $id, $added->idempotency_key);
        $this->assertStringContainsString('Hira Mehta added the responsibility "Own the budget review" (level 3) for Asha Patel', (string) $added->summary);

        $removed = $this->auditEvents('employee.responsibility_removed')[0];
        $this->assertSame(['level' => 5, 'title' => 'Own the annual budget'], json_decode($removed->payload, true)['with']);
        $this->assertSame('employee.responsibility_removed:' . $id, $removed->idempotency_key);

        $this->assertStringNotContainsString('working notes', $this->everythingStored(), 'the text of the details is never stored in the audit entry');
    }

    public function test_a_change_names_the_fields_that_changed_and_hides_the_details(): void
    {
        $this->buildAuditStore();
        $id = $this->addOk();

        $this->change($id, ['title' => 'A different title', 'level' => 6, 'details' => 'Different details of the work'])->assertOk();

        $event = $this->auditEvents('employee.responsibility_changed')[0];
        $changes = DB::table('g2g_audit_change')->where('event_id', $event->id)->get()->keyBy('field_key');

        $this->assertEqualsCanonicalizing(['title', 'level', 'details'], $changes->keys()->all());
        $this->assertSame(['Own the quarterly budget review', 'A different title'], [$changes['title']->old_display, $changes['title']->new_display]);
        $this->assertSame(['3', '6'], [(string) $changes['level']->old_display, (string) $changes['level']->new_display]);
        $this->assertSame('changed_only', $changes['details']->classification);
        $this->assertNull($changes['details']->old_raw);
        $this->assertNull($changes['details']->new_raw);
        $this->assertSame(['level' => 6, 'title' => 'A different title'], json_decode($event->payload, true)['with']);
    }

    public function test_a_save_that_changes_nothing_leaves_no_entry(): void
    {
        $this->buildAuditStore();
        $id = $this->addOk();
        $before = count($this->auditEvents());

        $this->change($id, ['title' => 'Own the quarterly budget review', 'level' => 3])->assertOk();

        $this->assertCount($before, $this->auditEvents());
    }

    public function test_a_refused_request_leaves_no_entry_and_the_catalogue_knows_the_types(): void
    {
        $this->buildAuditStore();
        foreach (range(1, 20) as $i) {
            $this->addOk(['title' => "Responsibility {$i}"]);
        }
        $count = count($this->auditEvents());

        $this->add(['title' => 'Responsibility 21'])->assertStatus(409);
        $this->add(['title' => 'x'])->assertStatus(422);
        $this->add([], self::ASHA, self::BHARAT)->assertStatus(403);
        $this->add([], self::CHIRAG, self::ADITI)->assertStatus(404);

        $this->assertCount($count, $this->auditEvents());
        foreach (['added', 'changed', 'removed'] as $kind) {
            $this->assertNotNull(\App\Domain\Audit\AuditCatalogue::definition("employee.responsibility_{$kind}"), $kind);
        }
        $this->assertNotNull(\App\Domain\Audit\AuditCatalogue::definition('employee.level_changed'));
    }
}
