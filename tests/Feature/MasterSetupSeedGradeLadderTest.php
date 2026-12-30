<?php

namespace Tests\Feature;

use App\Console\Commands\MasterSetupSeedGradeLadderCommand;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * `php artisan master-setup:seed-grade-ladder` (S1, 30 Dec 2026, at the owner's order): the starter ladder "G1 to G5" for the organisations he names, through the same path the Master Setup screen
 * uses (one version, one audit entry, one transaction). The organisations: 21 and 22 (named), 23 (never named: it must stay untouched), 24 (already has a saved ladder).
 *
 * What is proved: a dry run writes nothing; an apply writes exactly one version and one audit entry per named organisation and nothing for another; a second run changes nothing; a ladder somebody
 * already saved (even an empty one) is never replaced; a name that is not an organisation fails without writing for it; `--undo` takes back only the starter this command saved; and a bad call
 * (no organisation, a word instead of a number, a live host without `--confirm-live`) writes nothing.
 */
class MasterSetupSeedGradeLadderTest extends TestCase
{
    use CreatesEventStore;

    private const A = 21;

    private const B = 22;

    private const C = 23;

    private const D = 24;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('school_setup', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('SchoolName')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([self::A => 'Alpha', self::B => 'Beta', self::C => 'Gamma', self::D => 'Delta'] as $id => $name) {
            DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name]);
        }
        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('designation')->default('');
            $t->string('level')->default('');
            $t->timestamp('deleted_at')->nullable();
        });

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        // organisation 24 has a ladder of its own already
        (new PolicyStore())->append(self::D, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, ['grades' => [['code' => 'a', 'grade' => 'A', 'designation' => null]]], '2020-01-01', '2020-01-01', 'HR wrote it', 5);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────

    /** @return list<object> */
    private function versions(int $org): array
    {
        return DB::table('g2g_ms_policy_version')->where('sub_institute_id', $org)->where('area_key', DesignationGrades::AREA)->orderBy('version_no')->get()->all();
    }

    private function totalVersions(): int
    {
        return DB::table('g2g_ms_policy_version')->count();
    }

    private function audits(int $org): int
    {
        return DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->where('sub_institute_id', $org)->count();
    }

    private function seedLadder(array $args): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('master-setup:seed-grade-ladder', $args);
    }

    /** @return list<string> the grade words of the ladder as the readers see it */
    private function words(int $org): array
    {
        return array_column((new DesignationGrades())->steps($org), 'grade');
    }

    // ── a dry run is only a picture ───────────────────────────────────────────────

    public function test_a_dry_run_says_what_it_would_do_and_writes_nothing(): void
    {
        $before = $this->totalVersions();

        $exit = Artisan::call('master-setup:seed-grade-ladder', ['--org' => [self::A, self::B]]);
        $out = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertSame(2, substr_count($out, 'would save the ladder'), 'one picture for each named organisation');
        $this->assertStringContainsString('g1 = G1 Trainee, g2 = G2 Executive, g3 = G3 Senior Executive, g4 = G4 Manager, g5 = G5 Senior Manager', $out);
        $this->assertStringContainsString('Nothing was written.', $out);

        $this->assertSame($before, $this->totalVersions(), 'no version was written');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no audit entry was written');
        $this->assertSame([], $this->words(self::A));
    }

    // ── an apply writes exactly what the screen would ─────────────────────────────

    public function test_apply_saves_one_version_and_one_audit_entry_for_each_named_organisation_and_for_nobody_else(): void
    {
        $this->seedLadder(['--org' => [self::A, self::B], '--apply' => true])
            ->expectsOutputToContain('APPLY')
            ->expectsOutputToContain('saved: version 1')
            ->assertExitCode(0);

        foreach ([self::A, self::B] as $org) {
            $rows = $this->versions($org);
            $this->assertCount(1, $rows, "organisation {$org}: exactly one version");
            $row = $rows[0];
            $this->assertSame(1, (int) $row->version_no);
            $this->assertSame(Version::SET, $row->state);
            $this->assertNull($row->created_by, 'nobody was signed in: the version has no writer');
            $this->assertSame(MasterSetupSeedGradeLadderCommand::NOTE, $row->change_note);
            $this->assertSame('', $row->scope_id, 'the whole organisation');

            $payload = json_decode($row->payload, true);
            $this->assertSame(
                [
                    ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'],
                    ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive'],
                    ['code' => 'g3', 'grade' => 'G3', 'designation' => 'Senior Executive'],
                    ['code' => 'g4', 'grade' => 'G4', 'designation' => 'Manager'],
                    ['code' => 'g5', 'grade' => 'G5', 'designation' => 'Senior Manager'],
                ],
                $payload['grades'],
                'the five steps of the screen\'s own example, with the codes the server makes',
            );
            $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5'], $this->words($org), 'the reader every screen uses now sees the ladder');
            $this->assertSame(1, $this->audits($org), "organisation {$org}: one audit entry");
        }

        $this->assertSame([], $this->versions(self::C), 'an organisation that was not named has nothing');
        $this->assertSame(0, $this->audits(self::C));
        $this->assertSame([], $this->words(self::C));
    }

    public function test_the_audit_entry_is_the_screens_own_and_says_the_system_saved_it(): void
    {
        $this->seedLadder(['--org' => [self::A], '--apply' => true])->assertExitCode(0);

        $event = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->where('sub_institute_id', self::A)->first();
        $this->assertNotNull($event);
        $this->assertNull($event->actor_id, 'no signed-in person: the log says "The system"');
        $this->assertSame('master_setup_policy', $event->entity_type);
        $this->assertSame((int) $this->versions(self::A)[0]->id, (int) $event->entity_id, 'the audit entry points at the version it describes');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->seedLadder(['--org' => [self::A], '--apply' => true])->assertExitCode(0);
        $rows = $this->totalVersions();
        $events = DB::table('g2g_event')->count();

        $this->seedLadder(['--org' => [self::A], '--apply' => true])
            ->expectsOutputToContain('already has a saved ladder')
            ->assertExitCode(0);

        $this->assertSame($rows, $this->totalVersions());
        $this->assertSame($events, DB::table('g2g_event')->count());
    }

    public function test_a_ladder_somebody_already_saved_is_never_replaced_not_even_an_empty_one(): void
    {
        // organisation 24 has a one-step ladder of its own
        $this->seedLadder(['--org' => [self::D], '--apply' => true])->expectsOutputToContain('left alone')->assertExitCode(0);
        $this->assertSame(['A'], $this->words(self::D));
        $this->assertCount(1, $this->versions(self::D));

        // organisation 23 went back to "no list" by hand: an empty list is a decision too
        (new PolicyStore())->append(self::C, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, ['grades' => []], '2020-01-01', '2020-01-01', 'HR emptied it', 7);
        $this->seedLadder(['--org' => [self::C], '--apply' => true])->expectsOutputToContain('left alone')->assertExitCode(0);
        $this->assertCount(1, $this->versions(self::C), 'the empty list stays the only version');
        $this->assertSame([], $this->words(self::C));
    }

    public function test_a_person_whose_level_already_reads_as_a_grade_is_counted_before_anything_is_saved(): void
    {
        DB::table('org_designation')->insert([
            ['user_id' => 1, 'sub_institute_id' => self::A, 'designation' => 'x', 'level' => 'g2'],
            ['user_id' => 2, 'sub_institute_id' => self::A, 'designation' => 'x', 'level' => 'Board of Director'],
            ['user_id' => 3, 'sub_institute_id' => self::A, 'designation' => 'x', 'level' => 'NULL'],
        ]);

        $this->seedLadder(['--org' => [self::A]])
            ->expectsOutputToContain('already reads as one of these grades: 1')
            ->assertExitCode(0);
    }

    // ── a name that is not an organisation ───────────────────────────────────────

    public function test_an_unknown_organisation_fails_without_writing_for_it_and_the_others_are_still_done(): void
    {
        $this->seedLadder(['--org' => [self::A, 999], '--apply' => true])
            ->expectsOutputToContain('organisation 999: there is no such organisation')
            ->assertExitCode(1);

        $this->assertCount(1, $this->versions(self::A), 'the real organisation was done');
        $this->assertSame([], $this->versions(999));
    }

    public function test_a_deleted_organisation_is_not_an_organisation(): void
    {
        DB::table('school_setup')->where('id', self::B)->update(['deleted_at' => now()]);

        $this->seedLadder(['--org' => [self::B], '--apply' => true])->assertExitCode(1);

        $this->assertSame([], $this->versions(self::B));
    }

    // ── undo ─────────────────────────────────────────────────────────────────────

    public function test_undo_takes_back_the_starter_by_saving_an_empty_list_and_only_once(): void
    {
        $this->seedLadder(['--org' => [self::A], '--apply' => true])->assertExitCode(0);
        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5'], $this->words(self::A));

        // a dry run of the undo changes nothing
        $this->seedLadder(['--org' => [self::A], '--undo' => true])->expectsOutputToContain('would take back')->assertExitCode(0);
        $this->assertCount(1, $this->versions(self::A));

        $this->seedLadder(['--org' => [self::A], '--undo' => true, '--apply' => true])->expectsOutputToContain('no list again')->assertExitCode(0);
        $rows = $this->versions(self::A);
        $this->assertCount(2, $rows, 'the store is append-only: the undo is a second version');
        $this->assertSame(MasterSetupSeedGradeLadderCommand::UNDO_NOTE, $rows[1]->change_note);
        $this->assertSame([], json_decode($rows[1]->payload, true)['grades']);
        $this->assertSame([], $this->words(self::A), 'back to no list');
        $this->assertSame(2, $this->audits(self::A));

        // the newest version is now the undo, not the starter: a second undo has nothing to take back
        $this->seedLadder(['--org' => [self::A], '--undo' => true, '--apply' => true])->expectsOutputToContain('not the starter this command saved')->assertExitCode(0);
        $this->assertCount(2, $this->versions(self::A));
    }

    public function test_undo_never_takes_away_a_ladder_hr_has_edited_since(): void
    {
        $this->seedLadder(['--org' => [self::A], '--apply' => true])->assertExitCode(0);
        (new PolicyStore())->append(self::A, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, ['grades' => [['code' => 'g1', 'grade' => 'Grade 1', 'designation' => null]]], '2099-01-01', '2020-01-01', 'HR changed it', 9);

        $this->seedLadder(['--org' => [self::A], '--undo' => true, '--apply' => true])->expectsOutputToContain('left alone')->assertExitCode(0);

        $this->assertCount(2, $this->versions(self::A), 'HR\'s version is still the newest and nothing was added');
    }

    public function test_undo_on_an_organisation_with_no_ladder_is_a_no_op(): void
    {
        $this->seedLadder(['--org' => [self::B], '--undo' => true, '--apply' => true])->expectsOutputToContain('left alone')->assertExitCode(0);

        $this->assertSame([], $this->versions(self::B));
    }

    // ── a bad call writes nothing ────────────────────────────────────────────────

    public function test_no_organisation_named_is_refused_there_is_no_all(): void
    {
        $this->seedLadder(['--apply' => true])->expectsOutputToContain('Name the organisations')->assertExitCode(2);

        $this->assertSame(1, $this->totalVersions(), 'only the ladder organisation 24 had before');
    }

    public function test_a_word_instead_of_an_organisation_number_is_refused(): void
    {
        $this->seedLadder(['--org' => ['all'], '--apply' => true])->expectsOutputToContain('must be an organisation id')->assertExitCode(2);
        $this->seedLadder(['--org' => ['0'], '--apply' => true])->assertExitCode(2);

        $this->assertSame(1, $this->totalVersions());
    }

    public function test_a_host_other_than_dev_needs_confirm_live_before_it_writes(): void
    {
        config(['database.connections.pretend_live' => ['driver' => 'mysql', 'host' => '128.199.17.97', 'database' => 'x', 'username' => 'u', 'password' => '']]);

        $this->seedLadder(['--org' => [self::A], '--apply' => true, '--connection' => 'pretend_live'])
            ->expectsOutputToContain('needs --confirm-live')
            ->assertExitCode(2);

        $this->assertSame([], $this->versions(self::A));
    }

    public function test_a_connection_that_does_not_exist_is_refused(): void
    {
        $this->seedLadder(['--org' => [self::A], '--connection' => 'nowhere'])->expectsOutputToContain("no database connection named 'nowhere'")->assertExitCode(2);
    }
}
