<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyProfileController;
use App\Http\Controllers\Api\Competency\KasbaRatingController;
use App\Http\Controllers\Api\Competency\MyCapabilityController;
use App\Services\Competency\CommandCenterService;
use App\Services\Competency\EngineEvidence;
use App\Services\Competency\EnginePreview;
use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Services\Dashboard\MeDashboardService;
use App\Services\DeepSeekService;
use App\Services\Readiness\ReadinessGateRecomputer;
use App\Support\Competency\UsableRatings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\Support\RecordingEventRecorder;
use Tests\Support\TodaysProficiencyService;
use Tests\TestCase;

/**
 * X1: a rating marked as TEST DATA stops counting in every reader of `competency_kasba_rating`, and stays on file; with nothing marked (or with no flag column yet) nothing changes.
 *
 * The world is person 101 on role 900 with the eight requirements of BuildsFoEngineEverywhereWorld (C1 .. C8, one item of weight 1 each, so a competency's level IS its rating; C8 is
 * unrated, so 7 ratings). C7 "Verified pass" (rated 4 by an assessor) is the one marked. Hand-worked:
 *
 *   level of C7 ............ 4.00 -> unmeasured (null), coverage 1 -> 0
 *   My capability / rating screen: items rated 7 -> 6      Dashboard radar: C7 current 4 -> null
 *   profile: rated competencies 7 -> 6                      engine preview: ratings 7 -> 6, measured pairs 7 -> 6
 *   evidence quality: ratings 7 -> 6                        coverage gate: 1 person measured -> 1 (the person still has six), 0 once ALL seven are marked
 *
 * The rows themselves are counted before and after: a marked rating is never deleted and keeps its value. The readers that cannot run on in-memory tables (the raw-SQL AI example, the
 * two library counts, the onboarding nudge) are covered by the source scan in tests/Unit/TestRatingsOnePathTest.php.
 */
class TestRatingsReadersTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
            $t->text('description')->nullable();
        });
        Schema::table('s_user_jobrole', function ($t) {
            $t->string('department')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode((string) $sep, array_filter($parts, fn ($p) => $p !== null)), -1);
        $this->allOffExplicitly();
        UsableRatings::forget();
    }

    protected function tearDown(): void
    {
        UsableRatings::forget();
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    /** The four columns the draft migration adds, as the in-memory table gets them. */
    private function addFlagColumns(): void
    {
        Schema::table('competency_kasba_rating', function ($t) {
            $t->boolean('is_test_data')->default(false);
            $t->dateTime('test_marked_at')->nullable();
            $t->unsignedBigInteger('test_marked_by')->nullable();
            $t->string('test_reason', 191)->nullable();
        });
        UsableRatings::forget();
    }

    private function mark(int $competencyId): void
    {
        $item = DB::table('competency_kasba_item')->where('competency_id', $competencyId)->value('id');
        $this->assertSame(1, DB::table('competency_kasba_rating')->where('kasba_item_id', $item)->update(['is_test_data' => 1, 'test_marked_at' => '2026-12-07 09:00:00', 'test_marked_by' => 1, 'test_reason' => 'test']));
    }

    private function unmark(): void
    {
        DB::table('competency_kasba_rating')->update(['is_test_data' => 0, 'test_marked_at' => null, 'test_marked_by' => null, 'test_reason' => null]);
    }

    // ── the readers, called the way the existing tests call them ────────────────────────────

    private function myCapability(): array
    {
        $controller = new class($this) extends MyCapabilityController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return json_decode((string) $controller->index(Request::create('/competency/my-capability', 'GET'))->getContent(), true)['data'];
    }

    private function ratingScreen(): array
    {
        $controller = new class($this) extends KasbaRatingController {
            public function __construct(private $test)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return json_decode((string) $controller->index(Request::create('/competency/kasba-ratings', 'GET', ['user_id' => self::PERSON_A]))->getContent(), true)['data'];
    }

    private function profile(): array
    {
        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $this) extends CompetencyProfileController {
            public function __construct($proficiency, $ai, private $test)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->show(Request::create('/competency/profile/101', 'GET', ['narrate' => '0']), self::PERSON_A)->getData(true)['data'];
    }

    /** CommandCenterService::evidenceQuality is private: the same reflection trick the readers test of FO11 uses for the career counts. */
    private function evidenceQuality(): array
    {
        $service = (new ReflectionClass(CommandCenterService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'evidenceQuality');
        $method->setAccessible(true);

        return $method->invoke($service, self::TENANT, [self::PERSON_A], null);
    }

    private function coverageGate(): array
    {
        $service = (new ReflectionClass(ReadinessGateRecomputer::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'measure');
        $method->setAccessible(true);

        return $method->invoke($service, 'capability_coverage', self::TENANT);
    }

    /** Every reader's answer, whole, so "before" and "after" can be compared as one string. */
    private function everything(): array
    {
        return [
            'roll_up' => app(ProficiencyService::class)->rollUp(self::TENANT, self::PERSON_A, self::C),
            'roll_up_many' => app(ProficiencyService::class)->rollUpMany(self::TENANT, [self::PERSON_A], self::C),
            'evidence' => app(EngineEvidence::class)->load(self::TENANT, [self::PERSON_A], self::C),
            'gap' => $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE),
            'radar' => (new MeDashboardService(app(ProficiencyService::class)))->capabilityGap(self::TENANT, self::PERSON_A, self::ROLE),
            'my_capability' => $this->myCapability(),
            'rating_screen' => $this->ratingScreen(),
            'profile' => $this->profile(),
            'preview' => app(EnginePreview::class)->forTenant(self::TENANT, 180, '2026-12-05')['facts'],
            'quality' => $this->evidenceQuality(),
            'coverage_gate' => $this->coverageGate(),
        ];
    }

    // ── the tests ───────────────────────────────────────────────────────────────────────────

    public function test_with_no_flag_column_and_with_the_column_but_nothing_marked_every_reader_answers_exactly_as_before(): void
    {
        $without = json_encode($this->everything());
        $this->assertFalse(UsableRatings::present(), 'the in-memory table has no flag column yet: a back end deployed before the migration');

        $this->addFlagColumns();
        $this->assertTrue(UsableRatings::present());

        $this->assertSame($without, json_encode($this->everything()), 'the column is there, nothing is marked: not one number moved');
    }

    public function test_the_roll_up_answers_byte_for_byte_what_it_answered_before_this_track_while_nothing_is_marked(): void
    {
        $frozen = new TodaysProficiencyService();
        $real = app(ProficiencyService::class);
        [$other] = $this->competency(701, 'Elsewhere', [1, 2], self::OTHER_TENANT);
        $this->rate(self::PERSON_B, $other, 3, 'manual', 999, self::RECENT, self::OTHER_TENANT);

        $answers = fn (object $service): string => json_encode([
            $service->rollUp(self::TENANT, self::PERSON_A, self::C),
            $service->rollUp(self::TENANT, 999, self::C),
            $service->rollUp(self::TENANT, self::PERSON_A, []),
            $service->rollUp(self::OTHER_TENANT, self::PERSON_B, [701]),
            $service->rollUpMany(self::TENANT, [self::PERSON_A, 999], self::C),
            $service->rollUpMany(self::OTHER_TENANT, [self::PERSON_B], [701]),
            $service->rollUpMany(self::TENANT, [], self::C),
        ]);

        $this->assertSame($answers($frozen), $answers($real), 'no flag column (a back end deployed before the migration)');

        $this->addFlagColumns();
        $this->assertSame($answers($frozen), $answers($real), 'the columns are there and nothing is marked');

        $this->mark(7);
        $this->assertNotSame($answers($frozen), $answers($real), 'a marked rating is the one thing that changes an answer (so this comparison can fail)');
    }

    public function test_a_marked_rating_is_skipped_by_every_reader_and_stays_on_file_and_unmarking_brings_it_back(): void
    {
        $this->addFlagColumns();
        $before = $this->everything();
        $rows = DB::table('competency_kasba_rating')->count();
        $this->assertSame(7, $rows);

        $this->mark(7);
        $after = $this->everything();

        // ProficiencyService (both roll-ups)
        $this->assertSame(4.0, (float) $before['roll_up'][7]['level']);
        $this->assertNull($after['roll_up'][7]['level']);
        $this->assertEqualsWithDelta(0.0, $after['roll_up'][7]['coverage'], 0.0001);
        $this->assertNull($after['roll_up_many'][self::PERSON_A][7]['level']);
        $this->assertEqualsWithDelta(4.0, (float) $after['roll_up'][3]['level'], 0.0001, 'a competency nobody marked keeps its level');
        // the engine's evidence reader and the gap report
        $this->assertArrayHasKey(7, $before['evidence'][self::PERSON_A]);
        $this->assertArrayNotHasKey(7, $after['evidence'][self::PERSON_A]);
        $row = collect($after['gap']['competencies'])->firstWhere('competency_id', 7);
        $this->assertNull($row['measured_level'], 'the gap report treats C7 as unmeasured');
        // the screens
        $this->assertSame(7, $before['my_capability']['items_rated']);
        $this->assertSame(6, $after['my_capability']['items_rated']);
        $this->assertSame(6, $after['rating_screen']['rated']);
        $this->assertSame(8, $after['rating_screen']['total'], 'the item is still offered for rating, as not yet rated');
        $this->assertSame(1, collect($before['radar']['axes'])->firstWhere('competency_id', 7)['items_rated']);
        $axis = collect($after['radar']['axes'])->firstWhere('competency_id', 7);
        $this->assertNull($axis['current'], 'the Dashboard radar has no level for C7');
        $this->assertSame(0, $axis['items_rated'], 'and counts no rated item there (the join, not only the level)');
        $this->assertCount(7, $before['profile']['competencies']);
        $this->assertCount(6, $after['profile']['competencies']);
        // the counts
        $this->assertSame($before['preview']['ratings_total'] - 1, $after['preview']['ratings_total']);
        $this->assertSame($before['preview']['measured_pairs'] - 1, $after['preview']['measured_pairs']);
        $this->assertSame($before['quality']['ratings'] - 1, $after['quality']['ratings']);
        // on file: the row is still there with its value and its marks
        $this->assertSame($rows, DB::table('competency_kasba_rating')->count());
        $item = DB::table('competency_kasba_item')->where('competency_id', 7)->value('id');
        $kept = DB::table('competency_kasba_rating')->where('kasba_item_id', $item)->first();
        $this->assertSame(4, (int) $kept->rating);
        $this->assertSame(1, (int) $kept->is_test_data);

        $this->unmark();
        $this->assertSame(json_encode($before), json_encode($this->everything()), 'unmarked: exactly the answers of before');
    }

    public function test_a_person_whose_every_rating_is_marked_is_not_counted_as_measured_at_all(): void
    {
        $this->addFlagColumns();
        $this->assertSame(1, $this->coverageGate()[1], 'one person measured');

        foreach (self::C as $c) {
            if ($c !== 8) {
                $this->mark($c);
            }
        }
        $all = $this->everything();

        $this->assertSame(0, $all['coverage_gate'][1], 'the readiness gate counts nobody as measured');
        $this->assertSame(0, $all['quality']['ratings']);
        $this->assertSame(0, $all['preview']['ratings_total']);
        $this->assertSame(0, $all['my_capability']['items_rated']);
        foreach (self::C as $c) {
            $this->assertNull($all['roll_up'][$c]['level'], "C{$c} has no level");
        }
        $this->assertSame(7, DB::table('competency_kasba_rating')->count(), 'all seven rows are still on file');
    }

    public function test_a_mark_in_one_organisation_never_changes_another_organisations_answers(): void
    {
        $this->addFlagColumns();
        [$item] = $this->competency(701, 'Elsewhere', [1], self::OTHER_TENANT);
        $this->rate(self::PERSON_B, $item, 3, 'manual', 999, self::RECENT, self::OTHER_TENANT);

        $this->mark(7); // tenant 6101, person 101
        $other = app(ProficiencyService::class)->rollUp(self::OTHER_TENANT, self::PERSON_B, [701]);

        $this->assertEqualsWithDelta(3.0, (float) $other[701]['level'], 0.0001);
    }

    public function test_the_history_line_that_wrote_a_marked_rating_is_hidden_from_the_history_readers_and_every_other_line_stays(): void
    {
        $this->addFlagColumns();
        [$itemX] = $this->competency(21, 'History X', [1]);
        [$itemY] = $this->competency(22, 'History Y', [1]);
        $writer = new RatingWriter(new RecordingEventRecorder());
        foreach ([$itemX => 21, $itemY => 22] as $item => $competency) {
            $writer->writeItem(['tenant' => self::TENANT, 'user_id' => self::PERSON_A, 'kasba_item_id' => $item, 'rating' => 2, 'source' => 'manual', 'assessor_id' => 325, 'competency_id' => $competency]);
        }
        $this->assertSame(2, DB::table('competency_rating_history')->count());
        $this->assertSame(2, UsableRatings::scopeHistory(DB::table('competency_rating_history as h'), 'h')->count(), 'nothing marked: both lines');

        DB::table('competency_kasba_rating')->where('kasba_item_id', $itemX)->update(['is_test_data' => 1]);

        $this->assertSame(1, UsableRatings::scopeHistory(DB::table('competency_rating_history as h'), 'h')->count(), 'the line that wrote the marked rating is hidden');
        $this->assertSame(1, UsableRatings::scopeHistory(DB::table('competency_rating_history'))->count(), 'the same on the bare table');
        $this->assertSame(2, DB::table('competency_rating_history')->count(), 'both lines are still on file');
        $this->assertSame([22], UsableRatings::scopeHistory(DB::table('competency_rating_history as h'), 'h')->pluck('competency_id')->map(fn ($c) => (int) $c)->all());

        // the person's own history screen (RatingWriter::historyFor) reads through it
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->string('display_name')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts), -1);
        $lines = $writer->historyFor(self::TENANT, self::PERSON_A);
        $this->assertSame([22], $lines->pluck('competency_id')->map(fn ($c) => (int) $c)->all());
    }

    public function test_the_scope_adds_one_condition_to_a_query_and_to_a_join_and_nothing_without_the_column(): void
    {
        $plain = DB::table('competency_kasba_rating')->toSql();
        $this->assertSame($plain, UsableRatings::scope(DB::table('competency_kasba_rating'))->toSql(), 'no column: the query is untouched');
        $this->assertSame('', UsableRatings::andSql('r'), 'no column: no raw fragment');

        $this->addFlagColumns();

        $this->assertStringContainsString('is_test_data', UsableRatings::scope(DB::table('competency_kasba_rating'))->toSql());
        $this->assertStringContainsString('"r"."is_test_data"', UsableRatings::scope(DB::table('competency_kasba_rating as r'), 'r')->toSql());
        $joined = DB::table('competency_kasba_item as k')->leftJoin('competency_kasba_rating as r', function ($j) {
            $j->on('r.kasba_item_id', '=', 'k.id');
            UsableRatings::scope($j, 'r');
        })->toSql();
        $this->assertMatchesRegularExpression('/left join "competency_kasba_rating" as "r" on .*"r"."is_test_data"/i', $joined, 'inside the ON clause, so an unrated item still comes back');
        $this->assertStringContainsString('r.is_test_data', UsableRatings::andSql('r'));
    }
}
