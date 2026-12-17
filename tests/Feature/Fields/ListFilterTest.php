<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\FieldRefusal;
use App\Services\Fields\ListFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A list narrowed by custom fields ("only the employees whose Blood group is O positive"), through the real filter service, real fields made through the real API, real answers saved
 * through the real API, and real tokens, on the in-memory database.
 *
 * What these pin: each kind of field means the right thing as a filter (text contains, a number is a number, a pick-several never finds a part of a longer choice); a wildcard or a piece
 * of SQL typed into the box is only a value; a field the person may not filter by (another organisation's, hidden, removed, limited to other roles, sensitive and shown only as "••••", or
 * simply nobody's) is REFUSED with the same sentence rather than ignored; somebody who may see only their own record is given no filter at all; another organisation's answer, or another kind
 * of record's, never matches; an offered field filters only where it was switched on; and a request with no filter does nothing, not even a query.
 */
class ListFilterTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    /** @param array<string, mixed> $values */
    private function save(array $as, int $employee, array $values): void
    {
        $this->fapi('POST', "/values/tbluser/{$employee}", $as, ['values' => $values])->assertOk();
    }

    /** The ids of the organisation's employees a person's list would show once the custom-field conditions are applied. @param array{id: int} $person  @return list<int> */
    private function listed(array $person, array $cf, int $org = self::A): array
    {
        return array_map('intval', $this->query($person, $cf, $org)->orderBy('u.id')->pluck('u.id')->all());
    }

    /** @param array{id: int} $person  @param array<array-key, mixed> $cf */
    private function query(array $person, array $cf, int $org = self::A): \Illuminate\Database\Query\Builder
    {
        $user = DB::table('tbluser')->where('id', $person['id'])->first();
        $query = DB::table('tbluser as u')->where('u.sub_institute_id', $org)->whereNull('u.deleted_at');
        app(ListFilter::class)->apply($query, 'tbluser', $user, Request::create('/employees', 'GET', ['cf' => $cf]), 'u.id');

        return $query;
    }

    /** @param array{id: int} $person  @param list<int> $ids */
    private function sorted(array $person, int $field, string $direction = 'asc', int $org = self::A, array $ids = []): array
    {
        $user = DB::table('tbluser')->where('id', $person['id'])->first();
        $query = DB::table('tbluser as u')->where('u.sub_institute_id', $org)->whereNull('u.deleted_at');
        if ($ids !== []) $query->whereIn('u.id', $ids);

        app(ListFilter::class)->applySort($query, 'tbluser', $user, Request::create('/employees', 'GET', ['cf_sort' => $field . ':' . $direction]), 'u.id');

        return array_map('intval', $query->pluck('u.id')->all());
    }

    /** @param array{id: int} $person */
    private function sortRefusal(array $person, string $value, int $org = self::A): FieldRefusal
    {
        try {
            $user = DB::table('tbluser')->where('id', $person['id'])->first();
            app(ListFilter::class)->applySort(
                DB::table('tbluser as u')->where('u.sub_institute_id', $org),
                'tbluser',
                $user,
                Request::create('/employees', 'GET', ['cf_sort' => $value]),
                'u.id',
            );
        } catch (FieldRefusal $refusal) {
            return $refusal;
        }

        $this->fail('The custom-field sort was expected to be refused.');
    }

    /** @param array{id: int} $person  @param array<array-key, mixed> $cf */
    private function refusal(array $person, array $cf): FieldRefusal
    {
        try {
            $this->listed($person, $cf);
        } catch (FieldRefusal $refusal) {
            $this->assertSame(422, $refusal->status);

            return $refusal;
        }

        $this->fail('The filter was expected to be refused.');
    }

    /** @param list<int> $mine  @param list<int> $found  @return list<int> */
    private function among(array $mine, array $found): array
    {
        return array_values(array_intersect($found, $mine));
    }

    // ── what each kind of field means as a filter ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_request_with_no_filter_changes_nothing_and_asks_the_database_nothing(): void
    {
        $hr = $this->person('hr_manager', [], self::A);
        $this->makeField($this->fieldsAdmin(self::A), ['label' => 'Employee Identification', 'type' => 'text']);
        $user = DB::table('tbluser')->where('id', $hr['id'])->first();
        $service = app(ListFilter::class);

        foreach ([[], ['cf' => []], ['cf' => ['']], ['cf' => ['12' => '']], ['cf' => ['12' => ['', ' ']]]] as $params) {
            $query = DB::table('tbluser as u')->where('u.sub_institute_id', self::A);
            $sql = $query->toSql();
            DB::flushQueryLog();
            DB::enableQueryLog();

            $service->apply($query, 'tbluser', $user, Request::create('/employees', 'GET', $params), 'u.id');

            $this->assertSame($sql, $query->toSql(), json_encode($params));
            $this->assertSame([], DB::getQueryLog(), 'no condition means no lookup: ' . json_encode($params));
            DB::disableQueryLog();
        }
    }

    public function test_a_text_field_is_filtered_by_what_it_contains_and_a_wildcard_is_only_a_letter(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $id = $this->makeField($admin, ['label' => 'Employee Identification', 'type' => 'text']);
        [$one, $two, $three, $four, $none] = [$this->employee(self::A), $this->employee(self::A), $this->employee(self::A), $this->employee(self::A), $this->employee(self::A)];
        $this->save($admin, $one, [(string) $id => 'EMP-0044']);
        $this->save($admin, $two, [(string) $id => 'EMP-0100']);
        $this->save($admin, $three, [(string) $id => '50% off']);
        $this->save($admin, $four, [(string) $id => 'a_b']);
        $mine = [$one, $two, $three, $four, $none];

        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$id => '0044'])));
        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$id => 'emp-0044'])), 'case does not matter');
        $this->assertSame([$one, $two], $this->among($mine, $this->listed($hr, [$id => 'EMP'])));
        $this->assertSame([$three], $this->among($mine, $this->listed($hr, [$id => '%'])), 'a percent sign is a percent sign, not "anything"');
        $this->assertSame([$four], $this->among($mine, $this->listed($hr, [$id => '_'])), 'an underscore is an underscore, not "any one letter"');
        $this->assertSame([$four], $this->among($mine, $this->listed($hr, [(string) $id => 'a_b'])));
        $this->assertSame([], $this->among($mine, $this->listed($hr, [$id => 'nothing like this'])));
    }

    public function test_a_number_is_compared_as_a_number_a_date_and_a_yes_no_exactly(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $number = $this->makeField($admin, ['label' => 'Years abroad', 'type' => 'number']);
        $date = $this->makeField($admin, ['label' => 'Passport expiry', 'type' => 'date']);
        $yesNo = $this->makeField($admin, ['label' => 'Has a vehicle', 'type' => 'yesno']);
        [$one, $two] = [$this->employee(self::A), $this->employee(self::A)];
        $this->save($admin, $one, [(string) $number => '5', (string) $date => '2026-03-04', (string) $yesNo => 'yes']);
        $this->save($admin, $two, [(string) $number => '5.50', (string) $date => '2027-01-31', (string) $yesNo => 'no']);
        $mine = [$one, $two];

        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$number => '5'])));
        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$number => '05'])), 'compared as numbers, so a leading zero is no difference');
        $this->assertSame([$two], $this->among($mine, $this->listed($hr, [$number => '5.5'])));
        $this->assertSame([$two], $this->among($mine, $this->listed($hr, [$number => '5.50'])));
        $this->assertSame([], $this->among($mine, $this->listed($hr, [$number => '55'])), '5 is not a part of 55');
        $this->assertStringContainsString('Enter a number', $this->refusal($hr, [$number => 'five'])->getMessage());

        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$date => '2026-03-04'])));
        $this->assertSame([], $this->among($mine, $this->listed($hr, [$date => '2026-03-05'])));
        $this->assertStringContainsString('Pick a date', $this->refusal($hr, [$date => '4 March 2026'])->getMessage());
        $this->assertStringContainsString('Pick a date', $this->refusal($hr, [$date => '2026-02-30'])->getMessage());

        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$yesNo => 'yes'])));
        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$yesNo => 'TRUE'])));
        $this->assertSame([$two], $this->among($mine, $this->listed($hr, [$yesNo => '0'])));
        $this->assertStringContainsString('Choose yes or no', $this->refusal($hr, [$yesNo => 'maybe'])->getMessage());
    }

    public function test_a_pick_one_is_one_of_and_a_pick_several_has_any_of_and_never_a_part_of_a_longer_choice(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $blood = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'dropdown', 'options' => [['label' => 'A+'], ['label' => 'B+'], ['label' => 'O+']]]);
        $languages = $this->makeField($admin, ['label' => 'Languages', 'type' => 'pickmany', 'options' => [['label' => 'Hindi'], ['label' => 'Hi'], ['label' => 'Gujarati']]]);
        [$one, $two, $three] = [$this->employee(self::A), $this->employee(self::A), $this->employee(self::A)];
        $this->save($admin, $one, [(string) $blood => 'a', (string) $languages => ['hindi']]);
        $this->save($admin, $two, [(string) $blood => 'b', (string) $languages => ['hi', 'gujarati']]);
        $this->save($admin, $three, [(string) $blood => 'o']);
        $mine = [$one, $two, $three];

        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$blood => 'a'])));
        $this->assertSame([$one, $three], $this->among($mine, $this->listed($hr, [$blood => ['a', 'o']])), 'a list of values means "any of these"');
        $this->assertSame([], $this->among($mine, $this->listed($hr, [$blood => 'ab'])));

        $this->assertSame([$two], $this->among($mine, $this->listed($hr, [$languages => 'hi'])), 'Hi is not a part of Hindi');
        $this->assertSame([$one], $this->among($mine, $this->listed($hr, [$languages => 'hindi'])));
        $this->assertSame([$one, $two], $this->among($mine, $this->listed($hr, [$languages => ['hindi', 'gujarati']])));
        $this->assertSame([$one, $two], $this->among($mine, $this->listed($hr, [$languages => ['hi', 'hindi']])));

        // Two conditions together are "and".
        $this->assertSame([$two], $this->among($mine, $this->listed($hr, [$blood => ['a', 'b'], $languages => 'gujarati'])));
    }

    public function test_a_value_typed_as_sql_is_only_ever_a_value(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $text = $this->makeField($admin, ['label' => 'Employee Identification', 'type' => 'text']);
        $blood = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'dropdown', 'options' => [['label' => 'A+'], ['label' => 'O+']]]);
        $one = $this->employee(self::A);
        $this->save($admin, $one, [(string) $text => 'EMP-1', (string) $blood => 'a']);
        $before = DB::table('tbluser')->count();

        foreach (["' OR 1=1 --", "'); DROP TABLE tbluser; --", '" OR ""="', '\\', "a' UNION SELECT 1 --"] as $attack) {
            $this->assertSame([], $this->among([$one], $this->listed($hr, [$text => $attack])), $attack);
            $this->assertSame([], $this->among([$one], $this->listed($hr, [$blood => $attack])), $attack);
        }

        $this->assertSame($before, DB::table('tbluser')->count(), 'nothing was dropped or changed');
    }

    // ── what a person may filter by ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_field_nobody_here_may_filter_by_is_refused_with_one_sentence_whatever_the_reason(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $adminB = $this->fieldsAdmin(self::B);
        $hr = $this->person('hr_manager', [], self::A);
        $mine = $this->makeField($adminA, ['label' => 'Employee Identification', 'type' => 'text']);
        $theirs = $this->makeField($adminB, ['label' => 'Professional Registration Number', 'type' => 'text']);
        $hidden = $this->makeField($adminA, ['label' => 'Old badge', 'type' => 'text']);
        $removed = $this->makeField($adminA, ['label' => 'Old locker', 'type' => 'text']);
        DB::table('tblcustom_fields')->where('id', $hidden)->update(['status' => 0, 'live_key' => null]);
        DB::table('tblcustom_fields')->where('id', $removed)->update(['status' => 0, 'is_deleted' => 'Y', 'live_key' => null]);
        $leave = $this->rawField(self::A, ['table_name' => 'hrms_emp_leaves', 'field_label' => 'Leave note']);

        $this->assertSame([], $this->listed($hr, [$mine => 'x']), 'a field of this organisation works (and nobody has typed that)');

        $sentences = [];

        foreach ([$theirs => "another organisation's field", $hidden => 'a hidden field', $removed => 'a removed field', $leave => "another kind of record's field", 999999 => 'a field that does not exist'] as $fieldId => $why) {
            $refusal = $this->refusal($hr, [$fieldId => 'x']);
            $sentences[$why] = $refusal->getMessage();
            $this->assertSame(["cf.{$fieldId}" => [$refusal->getMessage()]], $refusal->errors, $why);
        }

        $this->assertCount(1, array_unique($sentences), 'the same sentence for every reason, so which field ids exist is never revealed: ' . json_encode($sentences));
    }

    public function test_a_field_limited_to_other_roles_and_a_sensitive_one_are_not_filters_for_a_person_who_may_not_see_the_real_answer(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $limited = $this->makeField($admin, ['label' => 'Only for admins', 'type' => 'text', 'view_roles' => ['administrator']]);
        $sensitive = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'text', 'sensitive' => true, 'edit_roles' => ['administrator']]);
        $employee = $this->employee(self::A);
        $this->save($admin, $employee, [(string) $limited => 'secret', (string) $sensitive => 'O positive']);

        $this->assertSame([$employee], $this->among([$employee], $this->listed($admin, [$limited => 'secret'])));
        $this->assertSame([$employee], $this->among([$employee], $this->listed($admin, [$sensitive => 'O pos'])), 'the person who may change it may filter by it');

        $this->refusal($hr, [$limited => 'secret']);
        // HR sees only "••••" for the blood group, and a filter would read the hidden answer out one guess at a time.
        $this->assertSame('••••', $this->fapi('GET', "/values/tbluser?ids={$employee}", $hr)->assertOk()->json("data.values.{$employee}.{$sensitive}"));
        $this->refusal($hr, [$sensitive => 'O pos']);
    }

    public function test_a_person_who_may_see_only_their_own_record_is_given_no_filter_at_all(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $me = $this->person('employee', [], self::A);
        $id = $this->makeField($admin, ['label' => 'Employee Identification', 'type' => 'text']);
        $colleague = $this->employee(self::A);
        $this->save($admin, $colleague, [(string) $id => 'EMP-0044']);
        $this->save($admin, $me['id'], [(string) $id => 'EMP-0001']);

        $this->assertTrue($this->fapi('GET', '/resolve/tbluser/list', $hr)->assertOk()->json('data.can_view_all'), 'HR may see everybody: the list shows custom columns');
        $this->assertFalse($this->fapi('GET', '/resolve/tbluser/list', $me)->assertOk()->json('data.can_view_all'), 'an ordinary employee may see only their own record: the list shows none');
        $this->assertSame([$id], array_column($this->fapi('GET', '/resolve/tbluser/filter', $hr)->assertOk()->json('data.fields'), 'id'));
        $this->assertSame([], $this->fapi('GET', '/resolve/tbluser/filter', $me)->assertOk()->json('data.fields'), 'they may open the list, not read everybody else\'s answers by asking who matches');
        $this->refusal($me, [$id => '0044']);   // "which colleague is EMP-0044?" is exactly the question that must not be answerable
    }

    public function test_another_organisations_answers_and_another_kinds_of_records_never_match(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $id = $this->makeField($admin, ['label' => 'Employee Identification', 'type' => 'text']);
        $ours = $this->employee(self::A);
        $foreign = $this->employee(self::A);
        $leaveNote = $this->employee(self::A);
        $row = ['field_id' => $id, 'value' => 'EMP-9999', 'created_at' => now(), 'updated_at' => now()];
        // An answer row that claims another organisation, and one that claims another kind of record: whatever put them there, they are not this list's answers.
        DB::table('g2g_custom_field_values')->insert($row + ['sub_institute_id' => self::B, 'record_table' => 'tbluser', 'record_id' => $foreign]);
        DB::table('g2g_custom_field_values')->insert($row + ['sub_institute_id' => self::A, 'record_table' => 'hrms_emp_leaves', 'record_id' => $leaveNote]);
        $this->save($admin, $ours, [(string) $id => 'EMP-9999']);

        $this->assertSame([$ours], $this->among([$ours, $foreign, $leaveNote], $this->listed($hr, [$id => 'EMP-9999'])));
    }

    public function test_an_offered_field_filters_only_where_it_was_switched_on_and_only_by_that_organisations_answers(): void
    {
        $a = $this->fieldsAdmin(self::A);
        $c = $this->fieldsAdmin(self::C);
        $this->makePlatformOwner($a);
        $id = $this->makeField($a, ['label' => 'Emergency contact number', 'type' => 'phone']);
        $this->fapi('POST', "/fields/{$id}/offer", $a)->assertOk();
        $cHr = $this->person('hr_manager', [], self::C);
        $aHr = $this->person('hr_manager', [], self::A);
        $cEmployee = $this->employee(self::C);
        $aEmployee = $this->employee(self::A);
        $this->save($a, $aEmployee, [(string) $id => '+91 98200 11111']);

        $this->refusal($cHr, [$id => '98200']);   // C has not switched it on: not C's field yet
        $this->fapi('POST', "/fields/{$id}/org-state", $c, ['enabled' => true])->assertOk();
        $this->save($cHr, $cEmployee, [(string) $id => '+91 98200 22222']);

        $this->assertSame([$cEmployee], $this->among([$cEmployee, $aEmployee], $this->listed($cHr, [$id => '98200'], self::C)), 'C finds C\'s people only');
        $this->assertSame([$aEmployee], $this->among([$cEmployee, $aEmployee], $this->listed($aHr, [$id => '98200'])), 'and A finds A\'s: the same field, two organisations, two sets of answers');
    }

    // ── a request that is not a filter ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_request_that_is_not_understood_is_refused_with_a_sentence(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $text = $this->makeField($admin, ['label' => 'Employee Identification', 'type' => 'text']);
        $user = DB::table('tbluser')->where('id', $hr['id'])->first();
        $service = app(ListFilter::class);

        // `cf` itself is not a list, a key is not a field id, a value is not simple.
        foreach ([['cf' => 'abc'], ['cf' => ['name' => 'x']], ['cf' => [$text => [['nested']]]]] as $params) {
            try {
                $service->apply(DB::table('tbluser as u'), 'tbluser', $user, Request::create('/employees', 'GET', $params), 'u.id');
                $this->fail('Expected a refusal for ' . json_encode($params));
            } catch (FieldRefusal $refusal) {
                $this->assertSame(422, $refusal->status, json_encode($params));
                $this->assertNotSame('', $refusal->getMessage());
            }
        }

        $this->assertStringContainsString('at most', $this->refusal($hr, [$text => str_repeat('x', ListFilter::MAX_TEXT + 1)])->getMessage());
        $this->assertStringContainsString('one value at a time', $this->refusal($hr, [$text => ['a', 'b']])->getMessage());
    }

    public function test_more_than_the_allowed_number_of_conditions_is_refused_for_that_reason_alone(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $fields = [];

        foreach (range(1, ListFilter::MAX_CONDITIONS + 1) as $n) {
            $fields[] = $this->makeField($admin, ['label' => "Question {$n}", 'type' => 'text']);   // every one of them is a field this person MAY filter by
        }

        $five = array_fill_keys(array_slice($fields, 0, ListFilter::MAX_CONDITIONS), 'x');
        $six = array_fill_keys($fields, 'x');

        $this->assertSame([], $this->listed($hr, $five), 'five conditions are fine');
        $this->assertStringContainsString('at most ' . ListFilter::MAX_CONDITIONS, $this->refusal($hr, $six)->getMessage());
    }

    public function test_custom_number_and_date_sorts_are_resolved_bound_and_tenant_scoped(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $number = $this->makeField($admin, ['label' => 'Sort number', 'type' => 'number']);
        $date = $this->makeField($admin, ['label' => 'Sort date', 'type' => 'date']);
        [$two, $ten] = [$this->employee(self::A), $this->employee(self::A)];
        $this->save($admin, $two, [(string) $number => '2', (string) $date => '2027-01-01']);
        $this->save($admin, $ten, [(string) $number => '10', (string) $date => '2026-12-31']);

        $this->assertSame([$two, $ten], $this->sorted($hr, $number, 'asc', self::A, [$two, $ten]), '2 must sort before 10');
        $this->assertSame([$ten, $two], $this->sorted($hr, $date, 'asc', self::A, [$two, $ten]), 'dates must sort chronologically');

        $adminB = $this->fieldsAdmin(self::B);
        $hrB = $this->person('hr_manager', [], self::B);
        $numberB = $this->makeField($adminB, ['label' => 'Sort number', 'type' => 'number']);
        [$bTwo, $bTen] = [$this->employee(self::B), $this->employee(self::B)];
        $this->save($adminB, $bTwo, [(string) $numberB => '2']);
        $this->save($adminB, $bTen, [(string) $numberB => '10']);
        $this->assertSame([$bTwo, $bTen], $this->sorted($hrB, $numberB, 'asc', self::B, [$bTwo, $bTen]), 'organisation B sorts its own answers');
        $this->assertSame(422, $this->sortRefusal($hrB, $number . ':asc', self::B)->status, 'organisation B cannot sort by organisation A field');
        $this->assertSame(422, $this->sortRefusal($hr, $number . ':asc, u.id')->status, 'the sort key is not SQL');
    }
}
