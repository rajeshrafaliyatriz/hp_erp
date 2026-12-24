<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Services\Talent\HiringStages;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Hiring stages (`HiringStages`), with every case worked out by hand.
 *
 * The MEANING first (pure: which stage each of the nine stored statuses is in, the screening flag, a value nobody knows, the statuses of a stage, what a move writes), then the WORDS
 * through the real Resolver (a missing table, nothing saved, a saved version, a version that applies from a day, a hand-edited row that is impossible, another organisation) and the one
 * lookup per request. The organisations: 10 (the one under test) and 11 (another one, whose words must never be read for 10).
 */
class HiringStagesTest extends TestCase
{
    private const T = 10;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private HiringStages $stages;

    protected function setUp(): void
    {
        parent::setUp();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->store = new PolicyStore();
        $this->stages = new HiringStages(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, HiringStages::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
    }

    /** A stored row written by hand, the way a person with database access could leave it. */
    private function rawRow(string $payload, int $tenant = self::T): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();
        DB::table(PolicyStore::TABLE)->insert(['sub_institute_id' => $tenant, 'area_key' => HiringStages::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1,
            'effective_from' => self::LONG_AGO, 'state' => 'set', 'schema_version' => 1, 'created_at' => '2020-01-01 00:00:00', 'payload' => $payload]);
        $this->stages->forget();
    }

    // ── the meaning ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> every stored status, the stage it is in (the Recruitment board's own reading: `candidateStage`) */
    public static function nineStatuses(): array
    {
        return [
            'Pending Review' => ['Pending Review', 'applied'],
            'Under Review' => ['Under Review', 'screened'],
            'Shortlisted' => ['Shortlisted', 'screened'],
            'Assessment' => ['Assessment', 'assessment'],
            'Interview Scheduled' => ['Interview Scheduled', 'interview'],
            'Offered' => ['Offered', 'offer'],
            'Hired' => ['Hired', 'hired'],
            'Rejected' => ['Rejected', 'rejected'],
            'Completed (reads as Hired, as the board shows it)' => ['Completed', 'hired'],
        ];
    }

    #[DataProvider('nineStatuses')]
    public function test_each_stored_status_is_in_the_stage_the_board_has_always_put_it_in(string $status, string $stage): void
    {
        $this->assertSame($stage, HiringStages::stageOf($status));
        $this->assertSame($stage, HiringStages::STATUS_STAGE[$status]);
    }

    #[DataProvider('nineStatuses')]
    public function test_the_screening_flag_moves_only_a_pending_review_to_screened(string $status, string $stage): void
    {
        $expected = $status === 'Pending Review' ? 'screened' : $stage;

        $this->assertSame($expected, HiringStages::stageOf($status, true), 'a finished screening makes a Pending Review application Screened; nothing else moves');
    }

    public function test_the_map_holds_exactly_the_nine_legal_stored_values_in_their_order(): void
    {
        $this->assertSame(talent_jobapplicationcontroller::STATUSES, array_keys(HiringStages::STATUS_STAGE), 'a status added to the validator without a stage here (or the other way round) is caught');
        $this->assertCount(9, HiringStages::STATUS_STAGE);
        foreach (HiringStages::STATUS_STAGE as $stage) {
            $this->assertContains($stage, HiringStages::STAGES);
        }
    }

    public function test_a_value_the_list_does_not_know_and_a_blank_are_read_as_the_board_reads_them(): void
    {
        foreach (['Interviewed', 'Onboarding', 'something else', '', '   ', null] as $odd) {
            $this->assertSame('applied', HiringStages::stageOf($odd), var_export($odd, true) . ' is Applied');
            $this->assertSame('screened', HiringStages::stageOf($odd, true), var_export($odd, true) . ' with a finished screening is Screened');
        }
    }

    public function test_capitals_and_outer_spaces_do_not_matter_because_the_database_does_not_mind_them_either(): void
    {
        $this->assertSame('hired', HiringStages::stageOf('hired'));
        $this->assertSame('hired', HiringStages::stageOf('  HIRED  '));
        $this->assertSame('interview', HiringStages::stageOf('interview scheduled'));
        $this->assertSame('applied', HiringStages::stageOf('PENDING REVIEW'));
        $this->assertSame('screened', HiringStages::stageOf('under review'));
        $this->assertSame('applied', HiringStages::stageOf('Pending  Review'), 'two spaces inside is not a known status');
    }

    public function test_the_seven_stages_are_fixed_in_the_owners_order_with_his_words(): void
    {
        $this->assertSame(['applied', 'screened', 'assessment', 'interview', 'offer', 'hired', 'rejected'], HiringStages::STAGES);
        $this->assertSame(['applied', 'screened', 'assessment', 'interview', 'offer', 'hired', 'rejected'], array_keys(HiringStages::DEFAULT_LABELS));
        $this->assertSame(['Applied', 'Screened', 'Assessment', 'Interview', 'Offer', 'Hired', 'Rejected'], array_values(HiringStages::DEFAULT_LABELS));
        $this->assertSame(HiringStages::STAGES, array_keys(HiringStages::STAGE_MOVE_STATUS));
    }

    public function test_the_statuses_of_each_stage_together_are_the_nine_values_and_no_value_is_in_two_stages(): void
    {
        $this->assertSame(['Pending Review'], HiringStages::statusesOf('applied'));
        $this->assertSame(['Under Review', 'Shortlisted'], HiringStages::statusesOf('screened'));
        $this->assertSame(['Assessment'], HiringStages::statusesOf('assessment'));
        $this->assertSame(['Interview Scheduled'], HiringStages::statusesOf('interview'));
        $this->assertSame(['Offered'], HiringStages::statusesOf('offer'));
        $this->assertSame(['Hired', 'Completed'], HiringStages::statusesOf('hired'));
        $this->assertSame(['Rejected'], HiringStages::statusesOf('rejected'));

        $all = [];
        foreach (HiringStages::STAGES as $stage) {
            $all = array_merge($all, HiringStages::statusesOf($stage));
        }
        $this->assertCount(9, $all);
        $this->assertCount(9, array_unique($all), 'no status is in two stages');
        $this->assertEqualsCanonicalizing(talent_jobapplicationcontroller::STATUSES, $all);
    }

    public function test_a_stage_that_does_not_exist_is_refused_rather_than_answered_with_nothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HiringStages::statusesOf('interviewed');
    }

    public function test_a_move_writes_the_status_the_board_has_always_written_and_that_status_reads_back_as_the_same_stage(): void
    {
        // the Recruitment screen's `statusByStage`, copied by hand
        $this->assertSame([
            'applied' => 'Pending Review',
            'screened' => 'Shortlisted',
            'assessment' => 'Assessment',
            'interview' => 'Interview Scheduled',
            'offer' => 'Offered',
            'hired' => 'Hired',
            'rejected' => 'Rejected',
        ], HiringStages::STAGE_MOVE_STATUS);

        foreach (HiringStages::STAGE_MOVE_STATUS as $stage => $status) {
            $this->assertContains($status, talent_jobapplicationcontroller::STATUSES, $stage . ' writes a legal value');
            $this->assertSame($stage, HiringStages::stageOf($status), $stage . ' is where its own move lands');
        }
    }

    // ── a word, as a person types it ─────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> what was typed, the word that is kept (null: it cannot be a word) */
    public static function typed(): array
    {
        return [
            'a plain word' => ['Received', 'Received'],
            'outer spaces go' => ['  Received  ', 'Received'],
            'a run of spaces is one space' => ["Under   our\treview", 'Under our review'],
            'a line break is a space' => ["First\nround", 'First round'],
            'exactly 30 characters' => [str_repeat('a', 30), str_repeat('a', 30)],
            '31 characters' => [str_repeat('a', 31), null],
            '30 multibyte characters count as 30' => [str_repeat('é', 30), str_repeat('é', 30)],
            'Gujarati letters' => ['સ્વીકાર્યું', 'સ્વીકાર્યું'],
            'a less-than sign' => ['A<B', null],
            'a greater-than sign' => ['A>B', null],
            'a tag' => ['<b>Hired</b>', null],
            'a control character' => ["Hi\x07red", null],
            'empty' => ['', null],
            'only spaces' => ['   ', null],
            'nothing' => [null, null],
            'a list' => [['Hired'], null],
            'true' => [true, null],
            'a number is read as its digits' => [2024, '2024'],
            'bytes that are not text' => ["Hi\xC3\x28", null],
        ];
    }

    #[DataProvider('typed')]
    public function test_a_word_is_kept_tidied_or_not_kept_at_all(mixed $given, ?string $kept): void
    {
        $this->assertSame($kept, HiringStages::word($given));
    }

    public function test_what_is_wrong_with_a_word_is_named_so_the_screen_can_say_it_next_to_the_box(): void
    {
        $this->assertNull(HiringStages::problem('Received'));
        $this->assertSame(HiringStages::TOO_LONG, HiringStages::problem(str_repeat('a', 31)));
        $this->assertSame(HiringStages::BAD_CHARACTERS, HiringStages::problem('A<B'));
        $this->assertSame(HiringStages::BAD_CHARACTERS, HiringStages::problem('A>B'));
        $this->assertSame('', HiringStages::tidy('   '), 'an empty box tidies to nothing: it is not a mistake');
        $this->assertNull(HiringStages::tidy(['x']), 'a list is not text');
    }

    public function test_two_stages_with_one_word_are_found_whatever_the_capitals(): void
    {
        $this->assertSame([], HiringStages::shared(HiringStages::DEFAULT_LABELS));
        $this->assertSame(['applied', 'screened'], HiringStages::shared(['applied' => 'Seen', 'screened' => 'SEEN', 'hired' => 'Joined']));
        $this->assertSame(['screened', 'hired', 'rejected'], HiringStages::shared(['screened' => 'x', 'hired' => 'X', 'rejected' => 'x', 'offer' => 'y']), 'in the fixed order of the stages');
    }

    public function test_stored_words_are_cleaned_as_a_set_and_an_impossible_set_is_not_used_at_all(): void
    {
        $this->assertSame(['screened' => 'Reviewed', 'hired' => 'Joined'], HiringStages::cleanLabels(['hired' => ' Joined ', 'screened' => 'Reviewed']), 'in the fixed order, tidied');
        $this->assertSame(['screened' => 'Reviewed'], HiringStages::cleanLabels(['screened' => 'Reviewed', 'hired' => '<b>', 'offer' => '', 'rejected' => null, 'nonsense' => 'x']), 'a word that cannot be saved, an empty one and a stage that is not one are left out');
        $this->assertSame([], HiringStages::cleanLabels(['screened' => 'Applied']), 'Screened called Applied while Applied is still Applied: nobody chose that');
        $this->assertSame([], HiringStages::cleanLabels(['screened' => 'Reviewed', 'hired' => 'reviewed']), 'two words alike, capitals aside');
        $this->assertSame(['applied' => 'Screened', 'screened' => 'Applied'], HiringStages::cleanLabels(['applied' => 'Screened', 'screened' => 'Applied']), 'two stages that swapped words are all different, so it stands');
        $this->assertSame([], HiringStages::cleanLabels('Hired'));
        $this->assertSame([], HiringStages::cleanLabels(null));
        $this->assertSame([], HiringStages::cleanLabels([]));
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_gets_the_standard_words_and_no_error(): void
    {
        // no table() here: this is a host that has not made it
        $this->assertSame(HiringStages::defaults(), $this->stages->for(self::T));
        $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(self::T));
        $this->assertSame([], $this->stages->saved(self::T));
        $this->assertSame('Hired', $this->stages->labelOf(self::T, 'hired'));
    }

    public function test_before_anything_is_saved_the_answer_is_the_owners_seven_words(): void
    {
        $this->table();

        $this->assertSame(['labels' => [], 'source' => 'default'], $this->stages->for(self::T));
        $this->assertSame(['applied' => 'Applied', 'screened' => 'Screened', 'assessment' => 'Assessment', 'interview' => 'Interview', 'offer' => 'Offer', 'hired' => 'Hired', 'rejected' => 'Rejected'], $this->stages->labels(self::T));
        $this->assertSame([], $this->stages->saved(self::T), 'the candidate page asks this: nothing chosen, so it keeps its own five words');
    }

    public function test_no_organisation_means_the_standard_words_without_asking_the_database(): void
    {
        $this->assertSame(HiringStages::defaults(), $this->stages->for(0));
        $this->assertSame(HiringStages::defaults(), $this->stages->for(-3));
        $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(0));
    }

    public function test_the_organisations_words_apply_and_every_other_stage_keeps_its_standard_word(): void
    {
        $this->table();
        $this->save(['labels' => ['screened' => 'Reviewed', 'hired' => 'Joined']]);

        $this->assertSame(['labels' => ['screened' => 'Reviewed', 'hired' => 'Joined'], 'source' => 'organisation'], $this->stages->for(self::T));
        $this->assertSame(['applied' => 'Applied', 'screened' => 'Reviewed', 'assessment' => 'Assessment', 'interview' => 'Interview', 'offer' => 'Offer', 'hired' => 'Joined', 'rejected' => 'Rejected'], $this->stages->labels(self::T));
        $this->assertSame(['screened' => 'Reviewed', 'hired' => 'Joined'], $this->stages->saved(self::T), 'only what the organisation chose');
        $this->assertSame('Reviewed', $this->stages->labelOf(self::T, 'screened'));
        $this->assertSame('Applied', $this->stages->labelOf(self::T, 'applied'));
    }

    public function test_a_version_with_no_words_in_it_is_the_organisations_and_changes_nothing(): void
    {
        $this->table();
        $this->save(['labels' => []]);

        $this->assertSame(['labels' => [], 'source' => 'organisation'], $this->stages->for(self::T));
        $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(self::T));
        $this->assertSame([], $this->stages->saved(self::T));
    }

    public function test_the_stages_a_screen_draws_carry_the_key_the_word_the_standard_word_the_statuses_and_the_move(): void
    {
        $this->table();
        $this->save(['labels' => ['screened' => 'Reviewed']]);

        $stages = $this->stages->stages(self::T);

        $this->assertCount(7, $stages);
        $this->assertSame(['applied', 'screened', 'assessment', 'interview', 'offer', 'hired', 'rejected'], array_column($stages, 'key'));
        $this->assertSame(['key' => 'screened', 'label' => 'Reviewed', 'default_label' => 'Screened', 'statuses' => ['Under Review', 'Shortlisted'], 'move_status' => 'Shortlisted'], $stages[1]);
        $this->assertSame(['key' => 'hired', 'label' => 'Hired', 'default_label' => 'Hired', 'statuses' => ['Hired', 'Completed'], 'move_status' => 'Hired'], $stages[5]);
        $this->assertSame(['key', 'label', 'default_label', 'statuses', 'move_status'], array_keys($stages[0]));
    }

    public function test_a_stage_that_does_not_exist_has_no_word(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->stages->labelOf(self::T, 'interviewed');
    }

    public function test_a_version_applies_from_its_day_and_a_later_one_replaces_it_from_its_own_day(): void
    {
        $this->table();
        $this->save(['labels' => ['offer' => 'Proposal']], '2090-03-01');
        $this->save(['labels' => ['offer' => 'Package']], '2090-06-01');

        $this->assertSame(HiringStages::defaults(), $this->stages->for(self::T, '2090-02-28'), 'before the first version: the standard words');
        $this->assertSame('Proposal', $this->stages->for(self::T, '2090-03-01')['labels']['offer']);
        $this->assertSame('Proposal', $this->stages->for(self::T, '2090-05-31')['labels']['offer']);
        $this->assertSame('Package', $this->stages->for(self::T, '2090-06-01')['labels']['offer']);
        $this->assertSame(HiringStages::defaults(), $this->stages->for(self::T), 'today is before both: the standard words still apply');
    }

    public function test_another_organisations_words_are_never_read(): void
    {
        $this->table();
        $this->save(['labels' => ['hired' => 'Joined']], self::LONG_AGO, 11);
        $this->save(['labels' => ['hired' => 'Onboard']]);

        $this->assertSame('Onboard', $this->stages->labelOf(self::T, 'hired'));
        $this->assertSame('Joined', $this->stages->labelOf(11, 'hired'));
        $this->assertSame('Hired', $this->stages->labelOf(12, 'hired'), 'an organisation with nothing saved');
    }

    public function test_a_stored_row_that_is_impossible_is_not_a_naming_anybody_chose(): void
    {
        $this->table();

        // two stages with one word (Screened called Applied while Applied is still Applied): none of it is used
        $this->rawRow('{"labels":{"screened":"Applied"}}');
        $this->assertSame(['labels' => [], 'source' => 'organisation'], $this->stages->for(self::T));
        $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(self::T));

        // the same, capitals aside
        $this->rawRow('{"labels":{"screened":"Reviewed","hired":"REVIEWED"}}');
        $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(self::T));

        // a word that cannot be a word keeps its standard word, the others stand
        $this->rawRow('{"labels":{"screened":"Reviewed","hired":"<b>x</b>","offer":"' . str_repeat('x', 31) . '","rejected":""}}');
        $this->assertSame(['screened' => 'Reviewed'], $this->stages->saved(self::T));
        $this->assertSame('Hired', $this->stages->labelOf(self::T, 'hired'));

        // not a list of words, nothing at all, or a stage that is not one
        foreach (['{"labels":"Hired"}', '{"labels":null}', '{}', '{"words":{"hired":"Joined"}}', '{"labels":{"interviewed":"Seen"}}'] as $payload) {
            $this->rawRow($payload);
            $this->assertSame(HiringStages::DEFAULT_LABELS, $this->stages->labels(self::T), $payload);
        }

        // words written with stray spaces are read
        $this->rawRow('{"labels":{"hired":"  Joined  "}}');
        $this->assertSame('Joined', $this->stages->labelOf(self::T, 'hired'));
    }

    public function test_a_day_that_is_not_a_date_is_refused_by_the_lookup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->stages->for(self::T, 'next week');
    }

    public function test_a_dashboard_that_names_four_funnel_steps_asks_once_and_forget_makes_the_next_question_go_to_the_policy(): void
    {
        $this->table();
        $this->save(['labels' => ['hired' => 'Joined']]);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertSame('Joined', $this->stages->labelOf(self::T, 'hired'));
        $asked = $queries;
        $this->assertGreaterThan(0, $asked, 'the first question reads the policy');
        for ($row = 0; $row < 200; $row++) {
            $this->stages->labels(self::T);
            $this->stages->saved(self::T);
            $this->stages->stages(self::T);
        }
        $this->assertSame($asked, $queries, 'two hundred more questions about the same organisation read nothing');

        $this->save(['labels' => ['hired' => 'Onboard']], '2021-01-01');
        $this->assertSame('Joined', $this->stages->labelOf(self::T, 'hired'), 'what was asked is kept for the life of this object');
        $this->stages->forget();
        $this->assertSame('Onboard', $this->stages->labelOf(self::T, 'hired'), 'forgotten: the policy is asked again');
    }

    public function test_the_container_gives_one_object_to_a_request_so_every_reader_shares_the_answer(): void
    {
        $this->assertSame(app(HiringStages::class), app(HiringStages::class));
    }
}
