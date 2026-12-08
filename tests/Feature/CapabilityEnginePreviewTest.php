<?php

namespace Tests\Feature;

use App\Services\Competency\EnginePreview;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * php artisan capability:engine-preview (FO1a-c): how many requirement rows, people and competencies WOULD change if a switch were turned on - read only, before -> after.
 *
 * The expected numbers below were worked out BY HAND from the fixture (the comments next to each rating say what it does), not by running the code:
 *
 *   person 101 (Engineer)  Back-End 4 by an assessor, fresh   Negotiation (no level) 2 by herself   Testing 1 by an assessor on 2026-01-01 (old, below target)
 *   person 102 (Engineer)  Back-End 2 by herself              the other two unrated
 *   person 103 (Analyst)   Back-End 4 by himself (target 4)
 *   person 104 has no role (no rows); person 105 is inactive (no rows, but her rating is still a rating in the organisation)
 *
 * 7 requirement rows. Today: met 3, gap 2, unmeasured 2. The dashboard block is the same arithmetic the Dashboard uses (CapabilityCoverage), so "people meeting every requirement"
 * is what the screen would say.
 */
class CapabilityEnginePreviewTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const STATES = ['met', 'gap', 'unmeasured', 'no_target', 'unverified', 'stale'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Carbon::setTestNow('2026-12-05 12:00:00');

        $this->role(900, 'Engineer');
        $this->role(901, 'Analyst');
        [$c1] = $this->competency(1, 'Back-End Design', [1]);
        [$c2] = $this->competency(2, 'Negotiation', [1]);
        [$c3] = $this->competency(3, 'Testing', [1]);
        $this->needsLevel(1, 3, true, 900);
        $this->needsLevel(2, null, true, 900);
        $this->needsLevel(3, 3, true, 900);
        $this->needsLevel(1, 4, true, 901);

        $this->person(101, 900);
        $this->person(102, 900);
        $this->person(103, 901);
        $this->person(104, null);
        $this->person(105, 900, self::TENANT, 0);

        $this->rate(101, $c1, 4, 'manual', 999, '2026-12-01 10:00:00');
        $this->rate(101, $c2, 2, 'self', 101, '2026-12-02 10:00:00');
        $this->rate(101, $c3, 1, 'manual', 999, '2026-01-01 10:00:00');
        $this->rate(102, $c1, 2, 'self', 102, '2026-12-02 10:00:00');
        $this->rate(103, $c1, 4, 'self', 103, '2026-12-03 10:00:00');
        $this->rate(105, $c1, 1, 'manual', 999, '2026-12-01 10:00:00');

        // another organisation, with a lot more going on: nothing of it may reach organisation 6101's numbers
        $this->role(950, 'Other engineer', self::OTHER_TENANT);
        [$o1] = $this->competency(11, 'Other competency', [1], self::OTHER_TENANT);
        $this->needsLevel(11, null, true, 950, self::OTHER_TENANT);
        $this->person(201, 950, self::OTHER_TENANT);
        $this->rate(201, $o1, 5, 'self', 201, '2020-01-01 10:00:00', self::OTHER_TENANT);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function counts(array $scenario): array
    {
        return array_values(array_map(fn ($state) => $scenario['counts'][$state], self::STATES));
    }

    public function test_the_numbers_equal_the_hand_computed_fixture(): void
    {
        $out = app(EnginePreview::class)->forTenant(self::TENANT, 180);

        $this->assertSame('2026-12-05', $out['today']);
        $this->assertSame(180, $out['stale_days']);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0], $out['current'], 'what the organisation has today: all off');

        $facts = $out['facts'];
        $this->assertSame(4, $facts['people_active']);
        $this->assertSame(3, $facts['people_with_role']);
        $this->assertSame(4, $facts['requirement_definitions'], 'role 900 needs three competencies and role 901 one, whether or not anyone holds them');
        $this->assertSame(1, $facts['requirement_definitions_without_target']);
        $this->assertSame(7, $facts['requirement_rows']);
        $this->assertSame(2, $facts['requirement_rows_without_target']);
        $this->assertSame(5, $facts['measured_pairs']);
        $this->assertSame(3, $facts['self_only_pairs']);
        $this->assertSame(6, $facts['ratings_total']);
        $this->assertSame(1, $facts['ratings_older_than_stale_days'], 'only 101\'s Testing (2026-01-01) is more than 180 days old; the other organisation\'s 2020 rating is not counted here');
        $this->assertSame('2026-01-01', substr((string) $facts['oldest_rating'], 0, 10));

        $s = $out['scenarios'];
        $this->assertSame(['today', 'no_target_is_not_met', 'self_rating_is_unverified', 'stale_after_days', 'all'], array_keys($s));

        //                                   met gap unm. no_t unver. stale
        $this->assertSame([3, 2, 2, 0, 0, 0], $this->counts($s['today']));
        $this->assertSame([2, 2, 1, 2, 0, 0], $this->counts($s['no_target_is_not_met']));
        // DEC23: 102's self-rated 2 against 3 stays a gap (a self-rating can raise a flag); only 101's Negotiation and 103's Back-End, self-rated readings that would pass, are unverified
        $this->assertSame([1, 2, 2, 0, 2, 0], $this->counts($s['self_rating_is_unverified']));
        $this->assertSame([3, 1, 2, 0, 0, 1], $this->counts($s['stale_after_days']));
        $this->assertSame([1, 1, 1, 2, 1, 1], $this->counts($s['all']));

        // how many rows / people / competencies move away from today's answer
        $this->assertSame(['rows' => 0, 'people' => 0, 'competencies' => 0], $s['today']['changed']);
        $this->assertSame(['rows' => 2, 'people' => 2, 'competencies' => 1], $s['no_target_is_not_met']['changed']);
        $this->assertSame(['rows' => 2, 'people' => 2, 'competencies' => 2], $s['self_rating_is_unverified']['changed']);
        $this->assertSame(['rows' => 1, 'people' => 1, 'competencies' => 1], $s['stale_after_days']['changed']);
        $this->assertSame(['rows' => 4, 'people' => 3, 'competencies' => 3], $s['all']['changed']);

        // the same questions the Dashboard answers (CapabilityCoverage): in scope, with a role, assessable, measured, with a gap, meeting every requirement
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 3, 'with_gap' => 2, 'meeting_all' => 1], $s['today']['dashboard']);
        $this->assertSame($s['today']['dashboard'], $s['no_target_is_not_met']['dashboard'], 'the Dashboard has always shown "no target" on its own');
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 2, 'with_gap' => 2, 'meeting_all' => 0], $s['self_rating_is_unverified']['dashboard']);
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 3, 'with_gap' => 1, 'meeting_all' => 1], $s['stale_after_days']['dashboard']);
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 2, 'with_gap' => 1, 'meeting_all' => 0], $s['all']['dashboard']);
    }

    public function test_another_organisation_is_counted_on_its_own_and_a_shorter_window_catches_more(): void
    {
        $other = app(EnginePreview::class)->forTenant(self::OTHER_TENANT, 180);

        $this->assertSame(1, $other['facts']['requirement_rows']);
        $this->assertSame(1, $other['facts']['requirement_rows_without_target']);
        $this->assertSame(1, $other['facts']['ratings_total']);
        $this->assertSame([1, 0, 0, 0, 0, 0], $this->counts($other['scenarios']['today']), 'a self-rated 5 against no level is an empty pass today');
        $this->assertSame([0, 0, 0, 1, 0, 0], $this->counts($other['scenarios']['no_target_is_not_met']));
        $this->assertSame([0, 0, 0, 0, 0, 1], $this->counts($other['scenarios']['stale_after_days']), 'rated in 2020');

        // at 60 days, 102's and 103's December ratings are still fresh but 101's Testing is not - and 90 days changes nothing more here
        $short = app(EnginePreview::class)->forTenant(self::TENANT, 60);
        $this->assertSame(60, $short['stale_days']);
        $this->assertSame([3, 1, 2, 0, 0, 1], $this->counts($short['scenarios']['stale_after_days']));
        $this->assertSame(1, $short['facts']['ratings_older_than_stale_days']);
    }

    public function test_it_reads_only_and_the_command_prints_the_same_numbers(): void
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });

        $exit = Artisan::call('capability:engine-preview', ['--tenant' => '6101,6102', '--json' => true]);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exit);
        $this->assertCount(2, $json['tenants']);
        $this->assertSame(6101, $json['tenants'][0]['tenant']);
        $this->assertSame([3, 2, 2, 0, 0, 0], $this->counts($json['tenants'][0]['scenarios']['today']));
        $this->assertSame(6102, $json['tenants'][1]['tenant']);

        $this->assertNotEmpty($sql);
        foreach ($sql as $statement) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $statement, 'the preview must only read: ' . $statement);
        }
        $this->assertSame(0, DB::table('s_competency_settings')->count(), 'and it never writes a switch');

        $text = $this->previewText(['--tenant' => '6101']);
        $this->assertStringContainsString('Organisation 6101', $text);
        $this->assertStringContainsString('2 of 7 requirement rows have no target level', $text);
        $this->assertStringContainsString('3 of 5 rated competencies rest on ratings the people gave themselves', $text);
        $this->assertStringContainsString('1 rating is older than 180 days', $text);
        $this->assertStringContainsString('Nothing was changed', $text);
    }

    public function test_it_refuses_a_missing_organisation_an_unknown_connection_and_a_bad_window(): void
    {
        $this->assertSame(2, Artisan::call('capability:engine-preview'), 'no --tenant is a refusal, not "all organisations"');
        $this->assertSame(2, Artisan::call('capability:engine-preview', ['--tenant' => 'six']));
        $this->assertSame(2, Artisan::call('capability:engine-preview', ['--tenant' => '6101', '--connection' => 'no_such_connection']));
        $this->assertSame(2, Artisan::call('capability:engine-preview', ['--tenant' => '6101', '--stale-days' => '0']));
        $this->assertSame(2, Artisan::call('capability:engine-preview', ['--tenant' => '6101', '--stale-days' => '99999']));
    }

    /** @param array<string,mixed> $options */
    private function previewText(array $options): string
    {
        Artisan::call('capability:engine-preview', $options);

        return Artisan::output();
    }
}
