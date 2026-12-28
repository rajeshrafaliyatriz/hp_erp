<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\CandidateEraser;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsResumeWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * `php artisan talent:candidate-retention --tenant=<id> [--months=12] [--apply] [--limit=25]` (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026), on a BUILT world, with assertions on
 * the rows and on the faked store. The clock is frozen at HS_NOW (23 Dec 2026), so "closed N months ago" is read off by hand.
 *
 * THE RULE (written at the top of the command): an application is selected ONLY when it belongs to the organisation, is not deleted, not erased, has a stage that is not empty and not
 * Offered / Hired / Completed; points at a posting of the SAME organisation that is not deleted; that posting's status is Closed (any capitals); its last change and its apply-by date are older than
 * the cut-off (today minus `--months`); and its candidate has not agreed to be kept. Anything that cannot be told is NOT selected.
 *
 * EXPECTED, written before the assertions:
 *   selected    the ones that pass every line of the rule, and ONLY those: a still-active posting with an old apply-by date, an inactive one, a draft, a closed one with no change date, a deleted
 *               posting, a posting of another organisation, an application with no posting, a closed posting inside the period, one exactly on the cut-off: all left alone
 *   dry run     the default: byte for byte nothing changes; the same numbers an apply would act on
 *   apply       each selected application is erased through CandidateEraser (its file deleted, its person neutralised, ONE typed line each with the reason of the rule and no name)
 *   consent     a candidate who agreed to be kept is never listed; the run says how many it left alone
 *   limit       a run erases at most `--limit`, the lowest numbers first, and says how many wait; the next run takes them
 *   offers      an application with an offer on record is refused by the eraser and listed by number, nothing changed
 *   output      counts and application numbers only
 */
class CandidateRetentionTest extends TestCase
{
    use BuildsResumeWorld;
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildResumeWorld();
        $this->rwMigrateErasure();

        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: string} */
    private function retention(array $options = []): array
    {
        $code = Artisan::call('talent:candidate-retention', ['--tenant' => '6'] + $options);

        return [$code, Artisan::output()];
    }

    private function erasedIds(int $tenant = self::HS_T): array
    {
        return DB::table('talent_job_applications')->where('sub_institute_id', $tenant)->where('erased_at', '>=', self::HS_NOW)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function snapshot(): string
    {
        $out = [];

        foreach (['talent_job_applications', 'talent_candidates', 'talent_candidate_assessments', 'talent_evaluation_form', 'g2g_event'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return (string) json_encode($out);
    }

    /** A posting of organisation 6 whose last change was `$months` months and `$seconds` seconds before the frozen clock. @param array<string, mixed> $over */
    private function posting(int $months, array $over = [], int $seconds = 0): int
    {
        $changed = Carbon::parse(self::HS_NOW)->subMonthsNoOverflow($months)->subSeconds($seconds);

        return $this->hsPosting('Role', self::HS_T, $over + ['status' => 'Closed', 'deadline' => null, 'updated_at' => $changed->toDateTimeString()]);
    }

    private function application(int $posting, string $status = 'Rejected', array $over = [], int $tenant = self::HS_T): int
    {
        static $n = 0;
        $n++;

        return $this->rwApplication($over + ['job_id' => $posting], $status,'resume_6_Person' . $n . '__Name_f00000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT) . '.pdf', $tenant);
    }

    /**
     * Every case of the rule, one application each. `selected` are the ones that must be erased; `left` are the ones that must not.
     *
     * @return array{selected: list<int>, left: array<string, int>, offer: int, consent: int}
     */
    private function world(): array
    {
        $old = $this->posting(14, ['deadline' => Carbon::parse(self::HS_NOW)->subMonthsNoOverflow(15)->toDateString()]);

        // selected
        $rejected = $this->application($old, 'Rejected');
        $withdrawn = $this->application($old, 'Withdrawn');
        $stale = $this->application($old, 'Shortlisted');
        $interview = $this->application($old, 'Interview Scheduled');
        $lowerCaseWord = $this->hsPosting('Role', self::HS_T, ['status' => 'closed', 'deadline' => null, 'updated_at' => Carbon::parse(self::HS_NOW)->subMonthsNoOverflow(30)->toDateTimeString()]);
        $inLowerCase = $this->application($lowerCaseWord, 'Rejected');
        $justOver = $this->application($this->posting(12, [], 1), 'Rejected');   // closed 12 months and one second ago: MORE than 12 months

        // left alone: the stage
        $left = [
            'offered' => $this->application($old, 'Offered'),
            'hired' => $this->application($old, 'Hired'),
            'completed' => $this->application($old, 'Completed'),
            'completed in capitals' => $this->application($old, 'COMPLETED'),
            'no stage' => $this->application($old, '', ['status' => null]),
            'blank stage' => $this->application($old, '', ['status' => '  ']),
        ];

        // left alone: the application
        $left['erased already'] = $this->application($old, 'Rejected', ['erased_at' => '2026-01-01 00:00:00']);
        $left['deleted application'] = $this->application($old, 'Rejected', ['deleted_at' => self::HS_NOW]);

        // left alone: the posting cannot be told to be closed for long
        $left['closed inside the period'] = $this->application($this->posting(6), 'Rejected');
        $left['closed exactly on the cut-off'] = $this->application($this->posting(12), 'Rejected');
        $left['still active, old apply-by date'] = $this->application($this->posting(20, ['status' => 'active', 'deadline' => Carbon::parse(self::HS_NOW)->subMonthsNoOverflow(20)->toDateString()]), 'Rejected');
        $left['inactive'] = $this->application($this->posting(20, ['status' => 'Inactive']), 'Rejected');
        $left['draft'] = $this->application($this->posting(20, ['status' => 'Draft']), 'Rejected');
        $left['requested'] = $this->application($this->posting(20, ['status' => 'Requested']), 'Rejected');
        $left['no status'] = $this->application($this->posting(20, ['status' => '']), 'Rejected');
        $left['closed, no date of change'] = $this->application($this->posting(20, ['updated_at' => null]), 'Rejected');
        $left['closed, apply-by date still ahead'] = $this->application($this->posting(20, ['deadline' => Carbon::parse(self::HS_NOW)->addMonth()->toDateString()]), 'Rejected');
        $left['closed, apply-by inside the period'] = $this->application($this->posting(20, ['deadline' => Carbon::parse(self::HS_NOW)->subMonthsNoOverflow(3)->toDateString()]), 'Rejected');
        $left['deleted posting'] = $this->application($this->posting(20, ['deleted_at' => self::HS_NOW]), 'Rejected');
        $left['no posting'] = $this->application($old, 'Rejected', ['job_id' => null]);
        $left['a posting that is not there'] = $this->application($old, 'Rejected', ['job_id' => 987654]);

        // left alone: another organisation
        $foreignPosting = $this->hsPosting('Role', self::HS_T2, ['status' => 'Closed', 'updated_at' => Carbon::parse(self::HS_NOW)->subMonthsNoOverflow(30)->toDateTimeString()]);
        $left['another organisation'] = $this->application($foreignPosting, 'Rejected', [], self::HS_T2);
        $left['this organisation, the other\'s posting'] = $this->application($foreignPosting, 'Rejected');

        // consent
        $agreed = $this->rwPerson(['consent_to_retain' => 1, 'consent_at' => self::HS_NOW]);
        $consent = $this->application($old, 'Rejected', ['candidate_id' => $agreed]);
        $notAgreed = $this->rwPerson(['consent_to_retain' => 0]);
        $notAsked = $this->application($old, 'Rejected', ['candidate_id' => $notAgreed]);

        // an offer on record
        $withOffer = $this->application($old, 'Rejected');
        DB::table('talent_offers')->insert(['sub_institute_id' => self::HS_T, 'job_id' => $old, 'application_id' => $withOffer, 'position' => 'Accountant', 'status' => 'rejected']);

        $this->store->calls = [];

        return ['selected' => [$rejected, $withdrawn, $stale, $interview, $inLowerCase, $justOver, $notAsked], 'left' => $left + ['agreed to be kept' => $consent], 'offer' => $withOffer, 'consent' => $consent];
    }

    // ---- the options ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_it_refuses_a_missing_or_wrong_option_in_one_line_and_changes_nothing(): void
    {
        $this->world();
        $before = $this->snapshot();

        foreach ([[], ['--tenant' => 'all'], ['--tenant' => '0'], ['--tenant' => 'x'], ['--months' => '0'], ['--months' => '121'], ['--months' => 'many'], ['--months' => '-3'], ['--limit' => '0'], ['--limit' => '501'],
            ['--limit' => 'lots'], ['--apply' => true, '--dry-run' => true]] as $options) {
            $needsTenant = $options !== [] && ! array_key_exists('--tenant', $options);
            $code = Artisan::call('talent:candidate-retention', ($needsTenant ? ['--tenant' => '6'] : []) + $options);

            $this->assertSame(Command::INVALID, $code, json_encode($options));
            $this->assertCount(1, array_filter(explode("\n", trim(Artisan::output()))), json_encode($options));
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->store->calls);
    }

    // ---- the rule ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_is_the_default_lists_the_numbers_and_changes_nothing_anywhere(): void
    {
        $w = $this->world();
        $before = $this->snapshot();

        [$code, $output] = $this->retention();

        $this->assertSame(Command::SUCCESS, $code, $output);
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString('applications that match the rule: ' . (count($w['selected']) + 1), $output, 'the seven and the one with an offer');
        $this->assertStringContainsString('left alone because the candidate agreed to be kept: 1', $output);
        $this->assertStringContainsString('application numbers: ' . implode(', ', array_merge($w['selected'], [$w['offer']])), $output);
        $this->assertStringContainsString('would be erased', $output);
        $this->assertStringContainsString('Dry run: nothing was changed', $output);

        $this->assertSame($before, $this->snapshot(), 'byte for byte as it was');
        $this->assertSame([], $this->store->writes());
    }

    public function test_apply_erases_exactly_the_applications_that_pass_every_line_of_the_rule_and_no_other(): void
    {
        $w = $this->world();
        $filesBefore = count($this->store->allFiles('public/hp_resume'));

        [$code, $output] = $this->retention(['--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code, $output);
        $this->assertSame($w['selected'], $this->erasedIds(), 'only the selected ones carry the marker');

        // each of the others is byte for byte as it was: not erased, name and address still there
        foreach ($w['left'] + ['the one with an offer' => $w['offer']] as $why => $id) {
            if ($why === 'erased already') {
                continue;
            }

            $row = DB::table('talent_job_applications')->where('id', $id)->first();
            $this->assertNotSame('Erased', $row->first_name, $why);
            $this->assertNotNull($row->resume_path, $why . ' keeps its resume address');
        }

        // the selected ones lost their files, the others kept theirs
        $this->assertSame(count($w['selected']), count(array_filter($this->store->writes(), fn (array $call): bool => $call[0] === 'delete')), 'one delete for each selected application');
        $this->assertSame($filesBefore - count($w['selected']), count($this->store->allFiles('public/hp_resume')), 'every other file is still there');
    }

    public function test_the_application_with_an_offer_is_refused_by_the_eraser_listed_by_number_and_left_as_it_was(): void
    {
        $w = $this->world();
        $row = (string) json_encode(DB::table('talent_job_applications')->where('id', $w['offer'])->first());

        [$code, $output] = $this->retention(['--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code, 'a refusal that is expected is not a failure');
        $this->assertStringContainsString('refused (refused_offer): 1; application numbers: ' . $w['offer'], $output);
        $this->assertSame($row, (string) json_encode(DB::table('talent_job_applications')->where('id', $w['offer'])->first()));
        $this->assertNotContains($w['offer'], $this->erasedIds());
    }

    public function test_a_candidate_who_agreed_to_be_kept_is_never_listed_even_when_the_record_was_deleted_by_hand(): void
    {
        $w = $this->world();
        $person = (int) DB::table('talent_job_applications')->where('id', $w['consent'])->value('candidate_id');

        $this->retention(['--apply' => true]);
        $this->assertNotContains($w['consent'], $this->erasedIds());
        $this->assertSame('Meera', DB::table('talent_candidates')->where('id', $person)->value('first_name'));

        DB::table('talent_candidates')->where('id', $person)->update(['deleted_at' => self::HS_NOW]);
        [, $again] = $this->retention(['--apply' => true]);
        $this->assertNotContains($w['consent'], $this->erasedIds(), 'when in doubt, keep');
        $this->assertStringContainsString('left alone because the candidate agreed to be kept: 1', $again);
    }

    public function test_each_erased_application_has_its_own_typed_line_with_the_reason_of_the_rule_and_no_name(): void
    {
        $w = $this->world();

        $this->retention(['--apply' => true]);

        $lines = DB::table('g2g_event')->where('type', CandidateEraser::AUDIT_TYPE)->orderBy('entity_id')->get();
        $this->assertSame($w['selected'], $lines->pluck('entity_id')->map(fn ($id): int => (int) $id)->sort()->values()->all(), 'one line for each, and for nobody else');

        foreach ($lines as $line) {
            $with = json_decode((string) $line->payload, true)['with'];
            $this->assertSame('retention: the posting closed more than 12 months ago', $with['reason']);
            $this->assertSame(1, $with['resume_deleted']);
        }

        $everything = (string) json_encode([$lines, DB::table('g2g_audit_change')->get()]);
        foreach (['Meera', 'Shah', 'meera.shah', '9898989898', 'resume_6', 'store.example.test', 'Pune', 'Tally'] as $name) {
            $this->assertStringNotContainsString($name, $everything, $name);
        }
    }

    public function test_the_months_option_and_the_setting_move_the_cut_off_and_the_boundary_is_strict(): void
    {
        $this->world();

        [, $eighteen] = $this->retention(['--months' => '18']);
        $this->assertStringContainsString('applications that match the rule: 1', $eighteen, 'a posting closed 14 months ago is inside 18 months: only the one closed 30 months ago is past it');

        [, $none] = $this->retention(['--months' => '36']);
        $this->assertStringContainsString('applications that match the rule: 0', $none);
        $this->assertStringContainsString('Nothing to erase.', $none);

        // 6 months: the eight of 12 months, and the one closed exactly 12 months ago; the one closed exactly 6 months ago is ON the line and is not more than 6 months
        [, $six] = $this->retention(['--months' => '6']);
        $this->assertStringContainsString('before 2026-06-23 (6 months ago)', $six);
        $this->assertStringContainsString('applications that match the rule: 9', $six);

        // the setting is the default of --months
        config(['talent_retention.retention_months' => 24]);
        [, $setting] = $this->retention();
        $this->assertStringContainsString('(24 months ago)', $setting);
        $this->assertStringContainsString('applications that match the rule: 1', $setting, 'only the one closed 30 months ago');
    }

    public function test_the_limit_caps_a_run_the_lowest_numbers_first_and_the_next_run_takes_the_rest(): void
    {
        $w = $this->world();
        $eligible = array_merge($w['selected'], [$w['offer']]);
        sort($eligible);

        [, $first] = $this->retention(['--apply' => true, '--limit' => '3']);
        $this->assertStringContainsString('this run takes 3 (limit 3); ' . (count($eligible) - 3) . ' more wait for the next run', $first);
        $this->assertSame(array_slice($eligible, 0, 3), $this->erasedIds());

        [, $second] = $this->retention(['--apply' => true, '--limit' => '3']);
        $this->assertStringContainsString('this run takes 3 (limit 3)', $second);
        $this->assertSame(array_slice($eligible, 0, 6), $this->erasedIds(), 'six marked after two runs, the lowest numbers first');

        [, $last] = $this->retention(['--apply' => true]);
        $this->assertStringContainsString('refused (refused_offer): 1', $last);
        $this->assertSame(array_values(array_diff($eligible, [$w['offer']])), $this->erasedIds());
    }

    public function test_a_second_run_finds_nothing_and_the_output_is_counts_and_numbers_only(): void
    {
        $this->world();
        [, $first] = $this->retention(['--apply' => true]);
        [$code, $second] = $this->retention(['--apply' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('applications that match the rule: 1', $second, 'only the one with an offer is left');

        foreach ([$first, $second] as $output) {
            foreach (['Meera', 'Shah', 'Aarav', 'resume_6', 'hp_resume', 'store.example.test', 'https', '.pdf', '@', 'Person'] as $secret) {
                $this->assertStringNotContainsString($secret, $output, $secret);
            }
        }
    }

    public function test_another_organisations_rows_are_never_selected_by_this_organisations_run_and_a_run_for_it_takes_only_its_own(): void
    {
        $w = $this->world();
        $foreign = (int) DB::table('talent_job_applications')->where('sub_institute_id', self::HS_T2)->value('id');

        $this->retention(['--apply' => true]);
        $this->assertSame([], $this->erasedIds(self::HS_T2), 'organisation 7 was not asked');

        $code = Artisan::call('talent:candidate-retention', ['--tenant' => '7', '--apply' => true]);
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertSame([$foreign], $this->erasedIds(self::HS_T2));
        $this->assertSame($w['selected'], $this->erasedIds(), 'and organisation 6\'s are what they were');
    }

    public function test_the_rule_is_written_at_the_top_of_the_command(): void
    {
        $source = (string) file_get_contents(base_path('app/Console/Commands/TalentCandidateRetentionCommand.php'));

        foreach (['THE RULE, exactly', 'Closed, in any capitals', 'MORE than `--months` months', 'agreed to be kept', 'Anything that cannot be told is left alone', 'Offered, Hired or Completed'] as $sentence) {
            $this->assertStringContainsString($sentence, $source);
        }
    }
}
