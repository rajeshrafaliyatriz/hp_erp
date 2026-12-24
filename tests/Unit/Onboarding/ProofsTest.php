<?php

namespace Tests\Unit\Onboarding;

use App\Domain\Onboarding\Engine\SafeProof;
use App\Domain\Onboarding\Proof\Custom\MyUsableRatingsProof;
use App\Domain\Onboarding\Proof\Custom\ReadinessGatesProof;
use App\Domain\Onboarding\Proof\Custom\StandardRolesProof;
use App\Domain\Onboarding\Proof\Custom\UsableRatingsProof;
use App\Domain\Onboarding\Proof\Proof;
use App\Domain\Onboarding\Proof\ProofContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Feature\Onboarding\BuildsGettingStartedWorld;
use Tests\TestCase;

/**
 * The proofs: how "done" is decided from real rows (CONTRACT.md section 3), and the rules that bind every one of them. Every case that protects something has a row that would
 * wrongly make the step done if the protection were missing: another organisation's row, a soft-deleted row, a seeded row with empty columns, a delegate, somebody else's row.
 */
class ProofsTest extends TestCase
{
    use BuildsGettingStartedWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGettingStartedWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGettingStartedWorld();
        parent::tearDown();
    }

    private function ctx(int $tenant = self::T, int $user = 0): ProofContext
    {
        return new ProofContext($tenant, $user);
    }

    // ─── rows ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_rows_counts_the_organisations_own_rows_and_reports_have_and_need(): void
    {
        DB::table('fx_departments')->insert([['sub_institute_id' => 1, 'name' => 'A'], ['sub_institute_id' => 1, 'name' => 'B']]);

        $proof = Proof::rows('fx_departments', 3, noun: 'department');
        $result = $proof->evaluate($this->ctx());

        $this->assertFalse($result->done);
        $this->assertSame([2, 3, '2 departments'], [$result->have, $result->need, $result->detail]);

        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'C']);
        $this->assertTrue($proof->evaluate($this->ctx())->done);
    }

    /** @return array{0: bool, 1: ?string, 2: ?int, 3: ?int} */
    private function shape(\App\Domain\Onboarding\Proof\ProofResult $result): array
    {
        return [$result->done, $result->detail, $result->have, $result->need];
    }

    public function test_a_counting_proof_says_nothing_at_zero_no_sentence_and_no_numbers_so_the_screen_prints_no_found_line(): void
    {
        $nothing = [false, null, null, null];

        // rows, with and without a noun
        $this->assertSame($nothing, $this->shape(Proof::rows('fx_departments', 1, noun: 'department')->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::rows('fx_departments', 3)->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::rows('fx_leaves', 1, userColumn: 'user_id', noun: 'application')->evaluate($this->ctx(self::T, 10))));
        $this->assertSame($nothing, $this->shape(Proof::rows('fx_leaves', 1, userColumn: 'user_id')->evaluate($this->ctx(self::T, 0))), 'nobody asking');
        $this->assertSame($nothing, $this->shape(Proof::rows('fx_departments', 1)->evaluate($this->ctx(0))), 'no organisation');

        // the batch of a per-user proof says the same for the people with nothing
        $many = Proof::rows('fx_leaves', 2, userColumn: 'user_id')->evaluateMany(self::T, [10, 11]);
        $this->assertSame([$nothing, $nothing], [$this->shape($many[10]), $this->shape($many[11])]);

        // people, with and without a manager
        $this->assertSame($nothing, $this->shape(Proof::people(2)->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::peopleWithManager()->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::people(2)->evaluate($this->ctx(0))));

        // an event
        $this->assertSame($nothing, $this->shape(Proof::event('x.y')->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::event('x.y', true)->evaluate($this->ctx(self::T, 10))));
        $this->assertSame([$nothing], [$this->shape(Proof::event('x.y', true)->evaluateMany(self::T, [10])[10])]);

        // the custom counting ones
        $this->assertSame($nothing, $this->shape(Proof::custom(StandardRolesProof::class)->evaluate($this->ctx())));
        Schema::create('competency_kasba_rating', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->integer('is_test_data')->default(0);
        });
        \App\Support\Competency\UsableRatings::forget();
        $this->assertSame($nothing, $this->shape(Proof::custom(UsableRatingsProof::class)->evaluate($this->ctx())));
        $this->assertSame($nothing, $this->shape(Proof::custom(MyUsableRatingsProof::class)->evaluate($this->ctx(self::T, 10))));
        $this->assertSame($nothing, $this->shape(Proof::custom(MyUsableRatingsProof::class)->evaluateMany(self::T, [10])[10]));
        $this->assertSame($nothing, $this->shape(Proof::custom(MyUsableRatingsProof::class)->evaluate($this->ctx(self::T, 0))));

        // and the result type itself
        $this->assertSame($nothing, $this->shape(\App\Domain\Onboarding\Proof\ProofResult::counted(0, 5, 'thing')));
        $this->assertSame($nothing, $this->shape(\App\Domain\Onboarding\Proof\ProofResult::numbers(0, 5)));
    }

    public function test_between_nothing_and_enough_a_counting_proof_keeps_its_sentence_and_its_numbers_and_when_done_too(): void
    {
        // with a noun: "1 person" of 2, then done
        DB::table('tbluser')->insert(['sub_institute_id' => 1, 'status' => 1, 'user_name' => 'one']);
        $this->assertSame([false, '1 person', 1, 2], $this->shape(Proof::people(2)->evaluate($this->ctx())));

        DB::table('tbluser')->insert(['sub_institute_id' => 1, 'status' => 1, 'user_name' => 'two']);
        $this->assertSame([true, '2 people', 2, 2], $this->shape(Proof::people(2)->evaluate($this->ctx())));

        // rows with a noun, short of the minimum and done
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'A']);
        $this->assertSame([false, '1 department', 1, 3], $this->shape(Proof::rows('fx_departments', 3, noun: 'department')->evaluate($this->ctx())));
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'B']);
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'C']);
        $this->assertSame([true, '3 departments', 3, 3], $this->shape(Proof::rows('fx_departments', 3, noun: 'department')->evaluate($this->ctx())));

        // rows with no noun: the numbers alone, partial and done
        $this->assertSame([false, null, 3, 4], $this->shape(Proof::rows('fx_departments', 4)->evaluate($this->ctx())));
        $this->assertSame([true, null, 3, 3], $this->shape(Proof::rows('fx_departments', 3)->evaluate($this->ctx())));

        // an event that happened: one of one
        DB::table('g2g_event')->insert(['event_uuid' => 'u1', 'type' => 'x.y', 'sub_institute_id' => 1, 'entity_type' => 'user', 'actor_id' => 10, 'payload' => '{}', 'occurred_at' => '2026-12-21 10:00:00', 'recorded_at' => '2026-12-21 10:00:00']);
        $this->assertSame([true, null, 1, 1], $this->shape(Proof::event('x.y')->evaluate($this->ctx())));

        // the roles: some of nine
        DB::table('tbluserprofilemaster')->insert(['name' => 'Staff', 'role_key' => 'employee', 'sub_institute_id' => 1]);
        $this->assertSame([false, '1 of 9 standard roles', 1, 9], $this->shape(Proof::custom(StandardRolesProof::class)->evaluate($this->ctx())));
    }

    public function test_rows_never_counts_another_organisations_rows(): void
    {
        DB::table('fx_departments')->insert([['sub_institute_id' => 2, 'name' => 'Theirs'], ['sub_institute_id' => 2, 'name' => 'Theirs 2']]);

        $this->assertFalse(Proof::rows('fx_departments')->evaluate($this->ctx(self::T))->done);
        $this->assertTrue(Proof::rows('fx_departments')->evaluate($this->ctx(self::T2))->done);
        $this->assertNull(Proof::rows('fx_departments')->evaluate($this->ctx(self::T))->have, 'nothing found says nothing');
    }

    public function test_rows_ignores_soft_deleted_rows_unless_told_the_table_has_no_such_column(): void
    {
        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Gone', 'deleted_at' => '2026-12-01 10:00:00']);

        $this->assertFalse(Proof::rows('fx_departments')->evaluate($this->ctx())->done, 'a soft-deleted row is not a department');

        DB::table('fx_departments')->insert(['sub_institute_id' => 1, 'name' => 'Here']);
        $this->assertSame(1, Proof::rows('fx_departments')->evaluate($this->ctx())->have);
    }

    public function test_rows_honours_where_triples_including_null_and_in(): void
    {
        DB::table('fx_shifts')->insert([
            ['sub_institute_id' => 1, 'active' => 0],
            ['sub_institute_id' => 1, 'active' => 2],
        ]);

        $this->assertFalse(Proof::rows('fx_shifts', 1, where: [['active', '=', 1]])->evaluate($this->ctx())->done);
        $this->assertTrue(Proof::rows('fx_shifts', 1, where: [['active', 'in', [1, 2]]])->evaluate($this->ctx())->done);
        $this->assertTrue(Proof::rows('fx_shifts', 1, where: [['active', '>', 1]])->evaluate($this->ctx())->done);
        $this->assertTrue(Proof::rows('fx_shifts', 1, where: [['deleted_at', '=', null]])->evaluate($this->ctx())->done);
        $this->assertFalse(Proof::rows('fx_shifts', 1, where: [['deleted_at', '!=', null]])->evaluate($this->ctx())->done);
    }

    public function test_a_per_user_rows_proof_reads_only_the_asking_persons_own_rows(): void
    {
        foreach ([
            ['sub_institute_id' => 1, 'user_id' => 10],
            ['sub_institute_id' => 1, 'user_id' => 10],
            ['sub_institute_id' => 1, 'user_id' => 11],
            ['sub_institute_id' => 2, 'user_id' => 12],           // somebody of another organisation
            ['sub_institute_id' => 1, 'user_id' => 13, 'deleted_at' => '2026-12-01 10:00:00'],
        ] as $row) {
            DB::table('fx_leaves')->insert($row);
        }

        $proof = Proof::rows('fx_leaves', 1, userColumn: 'user_id');

        $this->assertTrue($proof->perUser());
        $this->assertSame(2, $proof->evaluate($this->ctx(self::T, 10))->have);
        $this->assertSame(1, $proof->evaluate($this->ctx(self::T, 11))->have);
        $this->assertFalse($proof->evaluate($this->ctx(self::T, 12))->done, 'a row of another organisation never counts, even under the same user id');
        $this->assertFalse($proof->evaluate($this->ctx(self::T, 13))->done, 'a deleted row never counts');
        $this->assertFalse($proof->evaluate($this->ctx(self::T, 0))->done, 'nobody asking, nothing read');
    }

    public function test_the_batch_of_a_per_user_proof_is_one_query_and_agrees_with_asking_one_at_a_time(): void
    {
        DB::table('fx_leaves')->insert([
            ['sub_institute_id' => 1, 'user_id' => 10], ['sub_institute_id' => 1, 'user_id' => 10], ['sub_institute_id' => 1, 'user_id' => 11],
            ['sub_institute_id' => 2, 'user_id' => 12],
        ]);
        $proof = Proof::rows('fx_leaves', 2, userColumn: 'user_id');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $many = $proof->evaluateMany(self::T, [10, 11, 12, 99]);
        $this->assertCount(1, DB::getQueryLog(), 'one GROUP BY for everybody');
        DB::disableQueryLog();

        foreach ([10, 11, 12, 99] as $id) {
            $one = $proof->evaluate($this->ctx(self::T, $id));
            $this->assertSame([$one->done, $one->have], [$many[$id]->done, $many[$id]->have], "person {$id}");
        }
        $this->assertTrue($many[10]->done);
        $this->assertFalse($many[11]->done);
    }

    public function test_a_proof_with_no_organisation_is_never_done(): void
    {
        DB::table('fx_departments')->insert(['sub_institute_id' => 0, 'name' => 'Orphan']);

        $this->assertFalse(Proof::rows('fx_departments')->evaluate($this->ctx(0))->done);
        $this->assertFalse(Proof::people(1)->evaluate($this->ctx(0))->done);
        $this->assertFalse(Proof::fields('fx_org', ['legal_name'])->evaluate($this->ctx(0))->done);
        $this->assertFalse(Proof::event('x.y')->evaluate($this->ctx(0))->done);
    }

    // ─── fields ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_fields_is_not_fooled_by_a_row_that_provisioning_seeded_with_empty_columns(): void
    {
        $proof = Proof::fields('fx_org', ['legal_name', 'industry']);

        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => null, 'industry' => null]);
        $this->assertFalse($proof->evaluate($this->ctx())->done, 'a seeded row with NULL columns');

        DB::table('fx_org')->where('sub_institute_id', 1)->update(['legal_name' => 'Acme', 'industry' => '']);
        $this->assertFalse($proof->evaluate($this->ctx())->done, 'one column still empty text');

        DB::table('fx_org')->where('sub_institute_id', 1)->update(['industry' => '   ']);
        $this->assertFalse($proof->evaluate($this->ctx())->done, 'blank spaces are blank');

        DB::table('fx_org')->where('sub_institute_id', 1)->update(['industry' => 'Education']);
        $this->assertTrue($proof->evaluate($this->ctx())->done);
    }

    public function test_fields_says_not_started_yet_when_there_is_no_row_still_blank_with_the_missing_words_and_filled_in_when_done_and_never_reports_have_and_need(): void
    {
        Schema::create('fx_profile', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('legal_name')->nullable();
            $t->string('registered_address')->nullable();
            $t->string('industry')->nullable();
            $t->unsignedBigInteger('country_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $proof = Proof::fields('fx_profile', ['legal_name', 'registered_address', 'industry', 'country_id']);

        // no row at all
        $none = $proof->evaluate($this->ctx());
        $this->assertSame([false, 'Not started yet', null, null], [$none->done, $none->detail, $none->have, $none->need]);

        // a row that provisioning seeded, every column empty: everything is named, in the order the step lists them, as plain words
        DB::table('fx_profile')->insert(['sub_institute_id' => 1]);
        $seeded = $proof->evaluate($this->ctx());
        $this->assertSame([false, 'Still blank: legal name, registered address, industry, country', null, null], [$seeded->done, $seeded->detail, $seeded->have, $seeded->need]);

        // part filled: only what is still missing
        DB::table('fx_profile')->where('sub_institute_id', 1)->update(['legal_name' => 'Acme', 'industry' => '   ']);
        $part = $proof->evaluate($this->ctx());
        $this->assertSame('Still blank: registered address, industry, country', $part->detail);

        DB::table('fx_profile')->where('sub_institute_id', 1)->update(['registered_address' => '1 Main Road', 'industry' => 'Education']);
        $this->assertSame('Still blank: country', $proof->evaluate($this->ctx())->detail);

        // done
        DB::table('fx_profile')->where('sub_institute_id', 1)->update(['country_id' => 5]);
        $done = $proof->evaluate($this->ctx());
        $this->assertSame([true, 'Filled in', null, null], [$done->done, $done->detail, $done->have, $done->need]);
    }

    public function test_fields_names_a_column_by_the_journeys_own_words_when_given_and_otherwise_as_plain_words(): void
    {
        $proof = Proof::fields('fx_org', ['legal_name', 'industry'], 'sub_institute_id', 'deleted_at', ['industry' => 'line of business']);
        DB::table('fx_org')->insert(['sub_institute_id' => 1]);

        $this->assertSame('Still blank: legal name, line of business', $proof->evaluate($this->ctx())->detail);
        $this->assertSame('registered address', $proof->label('registered_address'));
        $this->assertSame('department', $proof->label('department_id'));
        $this->assertSame('line of business', $proof->label('industry'));

        foreach ([
            fn () => Proof::fields('fx_org', ['legal_name'], 'sub_institute_id', 'deleted_at', ['nothere' => 'x']),
            fn () => Proof::fields('fx_org', ['legal_name'], 'sub_institute_id', 'deleted_at', ['legal_name' => ' ']),
        ] as $make) {
            try {
                $make();
                $this->fail('bad labels were accepted');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_fields_names_what_is_missing_from_the_row_closest_to_complete_and_ignores_other_organisations_and_deleted_rows(): void
    {
        $proof = Proof::fields('fx_org', ['legal_name', 'industry']);

        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => null, 'industry' => null]);          // empty
        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => 'Acme', 'industry' => null]);          // one missing: this one speaks
        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => 'Gone', 'industry' => 'Gone', 'deleted_at' => '2026-12-01 10:00:00']);
        DB::table('fx_org')->insert(['sub_institute_id' => 2, 'legal_name' => 'Theirs', 'industry' => 'Theirs']);

        $result = $proof->evaluate($this->ctx(self::T));

        $this->assertFalse($result->done);
        $this->assertSame('Still blank: industry', $result->detail, 'neither the deleted row nor the other organisation\'s complete row counts');
        $this->assertSame('Filled in', $proof->evaluate($this->ctx(self::T2))->detail);
    }

    public function test_fields_on_a_numeric_column_counts_zero_as_something(): void
    {
        Schema::create('fx_num', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->integer('seats')->nullable();
        });
        $proof = Proof::fields('fx_num', ['seats'], 'sub_institute_id', null);

        DB::table('fx_num')->insert(['sub_institute_id' => 1, 'seats' => null]);
        $this->assertSame('Still blank: seats', $proof->evaluate($this->ctx())->detail);

        DB::table('fx_num')->update(['seats' => 0]);
        $this->assertSame('Filled in', $proof->evaluate($this->ctx())->detail);
    }

    public function test_readiness_speaks_in_counts_the_screen_can_put_after_the_word_found(): void
    {
        Schema::create('tenant_readiness_gate', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('state')->nullable();
            $t->decimal('value', 8, 2)->nullable();
            $t->decimal('enable_threshold', 8, 2)->nullable();
        });
        $proof = Proof::custom(ReadinessGatesProof::class);

        $none = $proof->evaluate($this->ctx());
        $this->assertSame([true, null, null, null], [$none->done, $none->detail, $none->have, $none->need], 'no gate rows yet: nothing is held back, and no line at all, never "0 of 1"');

        DB::table('tenant_readiness_gate')->insert(['sub_institute_id' => 1, 'state' => 'enabled', 'value' => 90, 'enable_threshold' => 60]);
        $this->assertSame('1 capability ready', $proof->evaluate($this->ctx())->detail);

        DB::table('tenant_readiness_gate')->insert(['sub_institute_id' => 1, 'state' => 'blocked', 'value' => 10, 'enable_threshold' => 60]);
        DB::table('tenant_readiness_gate')->insert(['sub_institute_id' => 1, 'state' => 'blocked', 'value' => 5, 'enable_threshold' => 60]);
        $this->assertSame('2 capabilities waiting on your data', $proof->evaluate($this->ctx())->detail);
    }

    public function test_fields_ignores_another_organisations_filled_row_and_a_deleted_one(): void
    {
        $proof = Proof::fields('fx_org', ['legal_name']);

        DB::table('fx_org')->insert(['sub_institute_id' => 2, 'legal_name' => 'Theirs']);
        DB::table('fx_org')->insert(['sub_institute_id' => 1, 'legal_name' => 'Deleted', 'deleted_at' => '2026-12-01 10:00:00']);

        $this->assertFalse($proof->evaluate($this->ctx(self::T))->done);
        $this->assertTrue($proof->evaluate($this->ctx(self::T2))->done);
    }

    // ─── people ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_people_counts_only_active_undeleted_non_delegate_people_of_the_organisation(): void
    {
        $base = ['sub_institute_id' => 1, 'status' => 1];
        foreach ([
            $base + ['user_name' => 'real1'],
            $base + ['user_name' => 'real2'],
            ['sub_institute_id' => 1, 'status' => 0, 'user_name' => 'suspended'],
            $base + ['user_name' => 'deleted', 'deleted_at' => '2026-12-01 10:00:00'],
            $base + ['user_name' => 'delegate', 'group_home_user_id' => 77],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-1'],
            ['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'other-org-2'],
        ] as $row) {
            DB::table('tbluser')->insert($row);
        }

        $this->assertSame(2, Proof::people(1)->evaluate($this->ctx(self::T))->have);
        $this->assertTrue(Proof::people(2)->evaluate($this->ctx(self::T))->done);
        $this->assertFalse(Proof::people(3)->evaluate($this->ctx(self::T))->done, 'suspended, deleted and delegate rows are not people');
        $this->assertSame(2, Proof::people(1)->evaluate($this->ctx(self::T2))->have);
    }

    public function test_people_with_a_manager_needs_a_real_reporting_line(): void
    {
        $base = ['sub_institute_id' => 1, 'status' => 1];
        foreach ([
            $base + ['user_name' => 'boss'],
            $base + ['user_name' => 'null-manager', 'reporting_manager_id' => null],
            $base + ['user_name' => 'zero-manager', 'reporting_manager_id' => 0],
        ] as $row) {
            DB::table('tbluser')->insert($row);
        }

        $this->assertFalse(Proof::peopleWithManager()->evaluate($this->ctx())->done);

        DB::table('tbluser')->insert($base + ['user_name' => 'report', 'reporting_manager_id' => 1]);
        DB::table('tbluser')->insert(['sub_institute_id' => 2, 'status' => 1, 'user_name' => 'x', 'reporting_manager_id' => 5]);

        $this->assertTrue(Proof::peopleWithManager()->evaluate($this->ctx(self::T))->done);
        $this->assertSame(1, Proof::peopleWithManager()->evaluate($this->ctx(self::T))->have);
    }

    // ─── event, manual, custom ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_event_proof_reads_the_organisations_events_and_with_by_viewer_only_the_askers_own(): void
    {
        $event = fn (int $tenant, int $actor, string $type) => DB::table('g2g_event')->insert([
            'event_uuid' => uniqid('', true), 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'user', 'actor_id' => $actor,
            'payload' => '{}', 'occurred_at' => '2026-12-21 10:00:00', 'recorded_at' => '2026-12-21 10:00:00',
        ]);
        $event(1, 10, 'auth.signed_in');
        $event(2, 12, 'auth.signed_in');

        $anyone = Proof::event('auth.signed_in');
        $mine = Proof::event('auth.signed_in', true);

        $this->assertTrue($anyone->evaluate($this->ctx(self::T))->done);
        $this->assertFalse(Proof::event('auth.other')->evaluate($this->ctx(self::T))->done);
        $this->assertTrue($mine->evaluate($this->ctx(self::T, 10))->done);
        $this->assertFalse($mine->evaluate($this->ctx(self::T, 11))->done, 'somebody else did it');
        $this->assertFalse($mine->evaluate($this->ctx(self::T, 12))->done, 'in another organisation');
        $this->assertTrue($mine->perUser());
        $this->assertFalse($anyone->perUser());
        $this->assertSame(['g2g_event' => ['sub_institute_id', 'type', 'actor_id']], $mine->describe());

        $many = $mine->evaluateMany(self::T, [10, 11, 12]);
        $this->assertSame([true, false, false], [$many[10]->done, $many[11]->done, $many[12]->done]);
    }

    public function test_manual_is_never_done_by_itself_and_reads_nothing(): void
    {
        $proof = Proof::manual();

        $this->assertTrue($proof->isManual());
        $this->assertFalse($proof->evaluate($this->ctx())->done);
        $this->assertSame([], $proof->describe());
    }

    public function test_custom_must_be_a_class_that_implements_custom_proof(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Proof::custom(\stdClass::class);
    }

    public function test_standard_roles_counts_the_nine_keys_including_legacy_names_and_not_other_organisations(): void
    {
        $add = fn (string $name, ?string $key, int $tenant = 1, ?string $deleted = null) => DB::table('tbluserprofilemaster')->insert(['name' => $name, 'role_key' => $key, 'sub_institute_id' => $tenant, 'deleted_at' => $deleted]);
        $add('Administrator', null);          // a legacy name: still the administrator role
        $add('Staff', 'employee');
        $add('Deleted HR', 'hr_manager', 1, '2026-12-01 10:00:00');
        $add('Made up', 'wizard');
        foreach (\App\Support\RoleKey::ALL as $key) {
            $add('Theirs ' . $key, $key, 2);
        }

        $proof = Proof::custom(StandardRolesProof::class);
        $result = $proof->evaluate($this->ctx(self::T));

        $this->assertSame([2, 9, false], [$result->have, $result->need, $result->done]);
        $this->assertTrue($proof->evaluate($this->ctx(self::T2))->done);
        $this->assertFalse($proof->perUser());
    }

    public function test_readiness_is_done_with_no_gate_rows_not_done_while_one_is_held_back_and_done_when_all_are_present_and_none_is_held_back(): void
    {
        Schema::create('tenant_readiness_gate', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('state')->nullable();
            $t->decimal('value', 8, 2)->nullable();
            $t->decimal('enable_threshold', 8, 2)->nullable();
        });
        $proof = Proof::custom(ReadinessGatesProof::class);

        // 1. no gate rows for the organisation: the scheduled job has not run, no screen can make a row, so nothing is held back: done
        $none = $proof->evaluate($this->ctx());
        $this->assertSame([true, null, null, null], [$none->done, $none->detail, $none->have, $none->need]);

        DB::table('tenant_readiness_gate')->insert([
            ['sub_institute_id' => 1, 'state' => 'enabled', 'value' => 90, 'enable_threshold' => 60],
            ['sub_institute_id' => 1, 'state' => 'blocked', 'value' => 10, 'enable_threshold' => 60],
            ['sub_institute_id' => 2, 'state' => 'enabled', 'value' => 90, 'enable_threshold' => 60],
        ]);
        // 2. a gate is held back: not done, with the counts and the words it always had
        $held = $proof->evaluate($this->ctx(self::T));
        $this->assertSame([false, '1 capability waiting on your data', 1, 2], [$held->done, $held->detail, $held->have, $held->need]);

        // 3. rows present and none held back: done (organisation 2); another organisation's blocked gate never counts against this one
        $ready = $proof->evaluate($this->ctx(self::T2));
        $this->assertSame([true, '1 capability ready', 1, 1], [$ready->done, $ready->detail, $ready->have, $ready->need]);

        // a blocked gate with no measured value yet, or one already over its threshold, is not held back
        DB::table('tenant_readiness_gate')->where('sub_institute_id', 1)->where('state', 'blocked')->update(['value' => null]);
        $this->assertTrue($proof->evaluate($this->ctx(self::T))->done, 'blocked, but nothing measured yet: not held back');
        DB::table('tenant_readiness_gate')->where('sub_institute_id', 1)->where('state', 'blocked')->update(['value' => 70]);
        $this->assertTrue($proof->evaluate($this->ctx(self::T))->done, 'blocked, but over the threshold: not held back');
    }

    public function test_usable_ratings_skip_test_data_and_the_personal_form_reads_only_the_askers_rows(): void
    {
        Schema::create('competency_kasba_rating', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->integer('rating')->nullable();
            $t->integer('is_test_data')->default(0);
        });
        \App\Support\Competency\UsableRatings::forget();

        DB::table('competency_kasba_rating')->insert([
            ['sub_institute_id' => 1, 'user_id' => 10, 'rating' => 3, 'is_test_data' => 0],
            ['sub_institute_id' => 1, 'user_id' => 11, 'rating' => 1, 'is_test_data' => 1],
            ['sub_institute_id' => 2, 'user_id' => 12, 'rating' => 4, 'is_test_data' => 0],
        ]);

        $org = Proof::custom(UsableRatingsProof::class);
        $mine = Proof::custom(MyUsableRatingsProof::class);

        $this->assertSame(1, $org->evaluate($this->ctx(self::T))->have, 'the marked rating does not count and the other organisation does not either');
        $this->assertFalse($org->perUser());
        $this->assertTrue($mine->perUser());
        $this->assertTrue($mine->evaluate($this->ctx(self::T, 10))->done);
        $this->assertFalse($mine->evaluate($this->ctx(self::T, 11))->done, 'test data');
        $this->assertFalse($mine->evaluate($this->ctx(self::T, 12))->done, 'another organisation');
        $this->assertTrue($mine->evaluateMany(self::T, [10, 11])[10]->done);
        $this->assertFalse($mine->evaluateMany(self::T, [10, 11])[11]->done);
    }

    // ─── describe, validation, isolation of failure ────────────────────────────────────────────────────────────────────────────────

    public function test_describe_lists_every_table_and_column_a_proof_reads(): void
    {
        $this->assertSame(['fx_leaves' => ['sub_institute_id', 'deleted_at', 'user_id']], Proof::rows('fx_leaves', 1, userColumn: 'user_id')->describe());
        $this->assertSame(['fx_shifts' => ['sub_institute_id', 'deleted_at', 'active']], Proof::rows('fx_shifts', 1, where: [['active', '=', 1]])->describe());
        $this->assertSame(['fx_x' => ['org_id', 'a', 'b']], Proof::rows('fx_x', 1, 'org_id', null, [['a', '=', 1], ['b', '=', 2], ['a', '<', 9]])->describe());
        $this->assertSame(['fx_org' => ['sub_institute_id', 'deleted_at', 'legal_name', 'industry']], Proof::fields('fx_org', ['legal_name', 'industry'])->describe());
        $this->assertSame(['fx_org' => ['org', 'legal_name']], Proof::fields('fx_org', ['legal_name'], 'org', null)->describe());
        $this->assertSame(['tbluser' => ['sub_institute_id', 'status', 'deleted_at', 'group_home_user_id']], Proof::people(2)->describe());
        $this->assertSame(['tbluser' => ['sub_institute_id', 'status', 'deleted_at', 'group_home_user_id', 'reporting_manager_id']], Proof::peopleWithManager()->describe());
    }

    public function test_a_name_that_could_never_be_a_table_or_a_column_is_refused_when_the_catalogue_is_built(): void
    {
        foreach ([
            fn () => Proof::rows('fx; DROP TABLE x'),
            fn () => Proof::rows('fx_x', 1, 'sub_institute_id', 'deleted_at', [['a b', '=', 1]]),
            fn () => Proof::rows('fx_x', 1, 'sub_institute_id', 'deleted_at', [['a', 'sounds like', 1]]),
            fn () => Proof::rows('fx_x', 0),
            fn () => Proof::fields('fx_x', []),
            fn () => Proof::people(0),
            fn () => Proof::event(' '),
        ] as $i => $make) {
            try {
                $make();
                $this->fail("case {$i} was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_proof_that_cannot_read_its_table_makes_that_step_not_done_instead_of_failing_the_screen(): void
    {
        $proof = Proof::rows('fx_table_that_was_renamed');

        $result = SafeProof::run($proof, $this->ctx());

        $this->assertFalse($result->done);
        $this->assertNull($result->detail);

        // and asked directly, the proof itself does raise: it is the safe wrapper that contains it
        $this->expectException(\Illuminate\Database\QueryException::class);
        $proof->evaluate($this->ctx());
    }
}
