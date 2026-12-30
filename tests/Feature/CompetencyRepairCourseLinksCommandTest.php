<?php

namespace Tests\Feature;

use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * `competency:repair-course-links` on a world shaped like dev (30 Dec 2026): organisation 6 with every kind of broken link, organisation 7 with the plain "course is gone" ones.
 *
 * THE WORLD (every table has the columns the product has; `course_competency_map` has the table-wide unique key `uq_ccm`)
 *
 *   courses 6   100 Fire safety, 101 Data privacy, 102 Negotiation, 103 negotiation (twin of 102), 111 Old induction (live)  | deleted: 110 "Old  INDUCTION", 112 Fire Safety Basics, 113 Negotiation, 114 Fire safety, 115 Data privacy
 *   courses 7   120 Safety (live), 900 Their course (live), 901 Data privacy (live; org 6 has a live "Data privacy" too)
 *   competencies  6: 200 FS-01, 201 DP-01, 202 NEG-01 (live)   3: 300 DP-01, 301 FS-01 (live; another organisation's)   7: 220, 221, 222 (live)
 *
 *   link  org  course  competency   what is wrong                                  the one proposal
 *     1    6     100      200       nothing                                         (untouched)
 *     2    6     101      201       nothing                                         (untouched)
 *     3    6      45      397       course gone AND competency gone (doubly broken) retire
 *     4    6      46      200       course gone                                     retire
 *     5    6     110      201       course deleted, ONE live twin (111)             relink_course -> 111
 *     6    6     113      202       course deleted, TWO live twins (102, 103)       needs_person
 *     7    6     112      202       course deleted, no twin                         retire
 *     8    6     100      300       competency is organisation 3's, ONE twin (201)  relink_competency -> 201
 *     9    6     114      200       course deleted, twin is 100, and (100, 200) is link 1  retire (unique pair)
 *    10    6     900      202       course is organisation 7's, no twin in 6        retire (crosses organisations)
 *    11    6     901      202       course is organisation 7's, twin is 101         relink_course -> 101
 *    12    6     115      301       course deleted (twin 101) AND competency is organisation 3's (twin 200)  relink_both -> 101, 200
 *    13    7     120      220       nothing                                         (untouched)
 *    14    7      47      221       course gone                                     retire
 *    15    7      48      222       course gone AND competency gone                 retire
 */
class CompetencyRepairCourseLinksCommandTest extends TestCase
{
    use CreatesEventStore;

    private string $out;

    /** @var list<string> every statement the run sent */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('display_name')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code', 64);
            $t->string('name', 191);
            $t->softDeletes();
            $t->unique(['sub_institute_id', 'code'], 'uq_competency_tenant_code');
        });
        Schema::create('course_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->index();
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('proficiency_level')->nullable();
            $t->boolean('is_primary')->default(false);
            $t->timestamps();
            $t->unique(['course_id', 'competency_id'], 'uq_ccm');
        });
        $this->createEventStoreTable();

        $this->course(100, 6, 'Fire safety');
        $this->course(101, 6, 'Data privacy');
        $this->course(102, 6, 'Negotiation');
        $this->course(103, 6, ' negotiation ');
        $this->course(111, 6, 'Old induction');
        $this->course(110, 6, 'Old  INDUCTION', true);
        $this->course(112, 6, 'Fire Safety Basics', true);
        $this->course(113, 6, 'Negotiation', true);
        $this->course(114, 6, 'Fire safety', true);
        $this->course(115, 6, 'Data privacy', true);
        $this->course(120, 7, 'Safety');
        $this->course(900, 7, 'Their course');
        $this->course(901, 7, 'Data privacy');

        $this->competency(200, 6, 'FS-01');
        $this->competency(201, 6, 'DP-01');
        $this->competency(202, 6, 'NEG-01');
        $this->competency(300, 3, 'DP-01');
        $this->competency(301, 3, 'FS-01');
        $this->competency(220, 7, 'S-01');
        $this->competency(221, 7, 'S-02');
        $this->competency(222, 7, 'S-03');

        foreach ([
            [1, 6, 100, 200], [2, 6, 101, 201], [3, 6, 45, 397], [4, 6, 46, 200], [5, 6, 110, 201], [6, 6, 113, 202], [7, 6, 112, 202],
            [8, 6, 100, 300], [9, 6, 114, 200], [10, 6, 900, 202], [11, 6, 901, 202], [12, 6, 115, 301],
            [13, 7, 120, 220], [14, 7, 47, 221], [15, 7, 48, 222],
        ] as [$id, $org, $course, $competency]) {
            DB::table('course_competency_map')->insert([
                'id' => $id, 'sub_institute_id' => $org, 'course_id' => $course, 'competency_id' => $competency,
                'proficiency_level' => $id % 2 === 0 ? 3 : null, 'is_primary' => $id % 3 === 0 ? 1 : 0,
                'created_at' => '2026-08-01 10:00:00', 'updated_at' => '2026-08-02 11:00:00',
            ]);
        }

        $this->out = sys_get_temp_dir() . '/course-link-repair-' . uniqid();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->out . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->out);
        parent::tearDown();
    }

    private function course(int $id, ?int $org, string $title, bool $deleted = false): void
    {
        DB::table('sub_std_map')->insert(['id' => $id, 'sub_institute_id' => $org, 'display_name' => $title, 'deleted_at' => $deleted ? '2026-11-01 00:00:00' : null]);
    }

    private function competency(int $id, int $org, string $code, bool $deleted = false): void
    {
        DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $org, 'code' => $code, 'name' => "Competency {$code}", 'deleted_at' => $deleted ? '2026-11-01 00:00:00' : null]);
    }

    /** @return array{0:int, 1:string} exit code and everything the command printed */
    private function repair(array $options = []): array
    {
        $code = Artisan::call('competency:repair-course-links', $options + ['--out' => $this->out]);

        return [$code, Artisan::output()];
    }

    /** Every row of the map as [id => [org, course, competency]]. */
    private function links(): array
    {
        $out = [];
        foreach (DB::table('course_competency_map')->orderBy('id')->get() as $row) {
            $out[(int) $row->id] = [(int) $row->sub_institute_id, (int) $row->course_id, (int) $row->competency_id];
        }

        return $out;
    }

    private function snapshot(): string
    {
        return json_encode(DB::table('course_competency_map')->orderBy('id')->get());
    }

    private function listenToEveryStatement(): void
    {
        $this->statements = [];
        DB::listen(function ($query) {
            $this->statements[] = $query->sql;
        });
    }

    private function beforeImages(): array
    {
        return glob($this->out . '/before-image-org*.json') ?: [];
    }

    private function summary(): array
    {
        $files = glob($this->out . '/summary-*.json');
        $this->assertNotEmpty($files, 'a summary is written');

        return json_decode((string) file_get_contents(end($files)), true);
    }

    // ------------------------------------------------------------------ the dry run

    public function test_a_dry_run_sends_only_select_changes_nothing_and_writes_the_review_sheet_and_the_summary(): void
    {
        $before = $this->snapshot();
        $this->listenToEveryStatement();

        [$code, $printed] = $this->repair();

        $this->assertSame(0, $code);
        $this->assertNotEmpty($this->statements, 'the run did read the database');
        foreach ($this->statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'a dry run sends nothing but SELECT: ' . $sql);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->beforeImages(), 'a dry run saves no before-image');
        $this->assertSame(0, DB::table('g2g_event')->count());

        // the screen: a plain table with one proposal per broken link, 12 of the 15 links are broken (10 + 2)
        $this->assertStringContainsString('DRY RUN', $printed);
        $this->assertStringContainsString('Organisation 6: 12 link(s), 2 healthy, 10 broken (2 relink_course, 1 relink_competency, 1 relink_both, 5 retire, 1 needs_person)', $printed);
        $this->assertStringContainsString('Organisation 7: 3 link(s), 1 healthy, 2 broken (2 retire)', $printed);

        $summary = $this->summary();
        $this->assertSame('dry-run', $summary['mode']);
        $this->assertSame(10, $summary['institutes']['6']['broken']);
        $this->assertSame(5, $summary['institutes']['6']['by_proposal']['retire']);
        $this->assertSame(2, $summary['institutes']['6']['by_class']['course_missing'], 'links 3 and 4');
        $this->assertSame(5, $summary['institutes']['6']['by_class']['course_deleted'], 'links 5, 6, 7, 9 and 12');
        $this->assertSame(2, $summary['institutes']['6']['by_class']['course_other_org'], 'links 10 and 11');
        $this->assertSame(1, $summary['institutes']['6']['by_class']['competency_missing'], 'link 3, which is also a missing course: counted under both words');
        $this->assertSame(2, $summary['institutes']['6']['by_class']['competency_other_org'], 'links 8 and 12');
        $this->assertSame(2, $summary['institutes']['7']['broken']);

        $sheet = (string) file_get_contents($this->out . '/' . $summary['review_sheet']);
        $this->assertStringContainsString('| Organisation | Map id | Course id | Competency id | What is wrong | Proposal | Why | Your call |', $sheet);
        // the doubly broken row, in words, with an empty last column for the person
        $this->assertMatchesRegularExpression('/\| 6 \| 3 \| 45 \| 397 \| The course no longer exists and the competency no longer exists\. \| retire \| .*\|  \|$/m', $sheet);
        $this->assertStringContainsString('| 6 | 5 | 110 | 201 | The course was deleted. | relink_course -> course 111 |', $sheet);
        $this->assertStringContainsString('| 6 | 6 | 113 | 202 | The course was deleted. | needs_person -> a person: courses 102, 103 |', $sheet);
        $this->assertStringNotContainsString('| 6 | 1 | 100 | 200 |', $sheet, 'a healthy link is not listed');
    }

    public function test_one_organisation_can_be_asked_for(): void
    {
        [, $printed] = $this->repair(['--institute' => '7']);

        $this->assertStringContainsString('Organisation 7: 3 link(s)', $printed);
        $this->assertStringNotContainsString('Organisation 6', $printed);

        [$code, $printed] = $this->repair(['--institute' => 'six']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--institute must be a whole number', $printed);
    }

    // ------------------------------------------------------------------ the apply

    public function test_apply_does_exactly_what_the_table_says_and_leaves_healthy_links_and_waiting_ones_alone(): void
    {
        $this->listenToEveryStatement();
        $firstWriteSawTheImages = null;
        DB::listen(function ($query) use (&$firstWriteSawTheImages) {
            if ($firstWriteSawTheImages === null && ! preg_match('/^\s*select\b/i', $query->sql)) {
                $firstWriteSawTheImages = array_map('basename', $this->beforeImages());
            }
        });

        [$code, $printed] = $this->repair(['--apply' => true]);

        $this->assertSame(0, $code, $printed);
        // gone: 3, 4, 7, 9, 10 (organisation 6) and 14, 15 (organisation 7); relinked in place (same row id): 5, 8, 11, 12
        $this->assertSame([
            1 => [6, 100, 200], 2 => [6, 101, 201],
            5 => [6, 111, 201],     // relink_course -> the one live twin
            6 => [6, 113, 202],     // needs_person: not touched
            8 => [6, 100, 201],     // relink_competency -> 201
            11 => [6, 101, 202],    // relink_course from another organisation's course
            12 => [6, 101, 200],    // relink_both
            13 => [7, 120, 220],
        ], $this->links());
        $this->assertStringContainsString('broken after: 1 (needs a person: 1)', $printed);
        $this->assertStringContainsString('Organisation 6: 4 relinked, 5 retired, 0 skipped', $printed);
        $this->assertStringContainsString('Organisation 7: 0 relinked, 2 retired, 0 skipped', $printed);

        // a relinked row keeps what is not an id: its level, its primary mark, when it was made
        $row5 = DB::table('course_competency_map')->where('id', 5)->first();
        $this->assertSame([null, 0, '2026-08-01 10:00:00'], [$row5->proficiency_level, (int) $row5->is_primary, $row5->created_at]);
        $this->assertNotSame('2026-08-02 11:00:00', $row5->updated_at, 'it is marked as changed');
        // the row waiting for a person and the healthy rows were not even touched
        $this->assertSame('2026-08-02 11:00:00', DB::table('course_competency_map')->where('id', 6)->value('updated_at'));
        $this->assertSame('2026-08-02 11:00:00', DB::table('course_competency_map')->where('id', 1)->value('updated_at'));

        // the before-image of each organisation existed BEFORE the first statement that is not a SELECT, and holds the complete original row of exactly what was touched
        $this->assertNotEmpty($firstWriteSawTheImages, 'the first write found a before-image already on disk');
        $images = [];
        foreach ($this->beforeImages() as $path) {
            $image = json_decode((string) file_get_contents($path), true);
            $images[$image['institute']] = $image;
        }
        $this->assertSame([6, 7], array_keys($images));
        $this->assertSame([3, 4, 5, 7, 8, 9, 10, 11, 12], array_column(array_column($images[6]['rows'], 'row'), 'id'));
        $this->assertSame([14, 15], array_column(array_column($images[7]['rows'], 'row'), 'id'));
        $first = $images[6]['rows'][2]; // link 5
        $this->assertSame('relink_course', $first['action']);
        $this->assertSame(['id' => 5, 'sub_institute_id' => 6, 'course_id' => 110, 'competency_id' => 201, 'proficiency_level' => null, 'is_primary' => 0, 'created_at' => '2026-08-01 10:00:00', 'updated_at' => '2026-08-02 11:00:00'], $first['row']);
        $this->assertSame(['course_id' => 111, 'competency_id' => 201], $first['to']);

        $this->assertSame('apply', $this->summary()['mode']);
        $this->assertSame(1, $this->summary()['broken_after']);
    }

    public function test_a_repair_records_no_event_and_never_reaches_the_event_recorder(): void
    {
        $this->app->instance(EventRecorder::class, new class extends EventRecorder {
            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                throw new \LogicException("a repair must not record the event {$type}");
            }
        });

        [$code] = $this->repair(['--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no event row at all: nobody is enrolled, nobody is told');
    }

    public function test_running_apply_again_changes_nothing(): void
    {
        $this->repair(['--apply' => true]);
        $after = $this->snapshot();
        $images = $this->beforeImages();

        [$code, $printed] = $this->repair(['--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertSame($after, $this->snapshot());
        $this->assertSame($images, $this->beforeImages(), 'nothing to change, so no new before-image');
        $this->assertStringContainsString('Organisation 6: nothing to change.', $printed);
        $this->assertStringContainsString('broken after: 1 (needs a person: 1)', $printed);
    }

    // ------------------------------------------------------------------ the rollback

    public function test_the_rollback_puts_back_exactly_what_the_repair_changed(): void
    {
        $before = $this->snapshot();
        $this->repair(['--apply' => true]);
        $this->assertNotSame($before, $this->snapshot());

        // asked without --apply it only says what it would do
        $afterRepair = $this->snapshot();
        [$code, $printed] = $this->repair(['--rollback' => $this->out . '/' . basename($this->beforeImages()[0])]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN of the rollback', $printed);
        $this->assertSame($afterRepair, $this->snapshot());

        foreach ($this->beforeImages() as $path) {
            [$code, $printed] = $this->repair(['--rollback' => $path, '--apply' => true]);
            $this->assertSame(0, $code, $printed);
        }

        $this->assertSame($before, $this->snapshot(), 'every row is back as it was, ids, levels and dates included');
    }

    public function test_the_rollback_skips_and_says_so_for_a_row_that_changed_since(): void
    {
        $this->repair(['--apply' => true]);
        $image6 = $this->out . '/' . basename(array_values(array_filter($this->beforeImages(), fn ($p) => str_contains($p, 'org6')))[0]);

        // somebody linked the pair of retired link 4 (course 46, competency 200) again, and link 5 was moved on by hand
        DB::table('course_competency_map')->insert(['sub_institute_id' => 6, 'course_id' => 46, 'competency_id' => 200, 'is_primary' => 0, 'created_at' => '2026-12-30 09:00:00', 'updated_at' => '2026-12-30 09:00:00']);
        DB::table('course_competency_map')->where('id', 5)->update(['course_id' => 103]);

        [$code, $printed] = $this->repair(['--rollback' => $image6, '--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('the course and the competency are linked again', $printed);
        $this->assertStringContainsString('the link no longer holds the ids the repair gave it', $printed);
        $this->assertStringContainsString('Restored 7 row(s), skipped 2.', $printed);
        $this->assertSame(1, DB::table('course_competency_map')->where('course_id', 46)->where('competency_id', 200)->count(), 'the newer link is not duplicated');
        $this->assertNull(DB::table('course_competency_map')->where('id', 4)->first(), 'retired link 4 stays out: its pair is taken');
        $this->assertSame(103, (int) DB::table('course_competency_map')->where('id', 5)->value('course_id'), 'link 5 keeps the value somebody gave it');
        $this->assertSame([6, 45, 397], $this->links()[3], 'link 3 is back with its own id');
    }

    public function test_a_file_that_is_not_a_before_image_is_refused(): void
    {
        mkdir($this->out, 0777, true);
        file_put_contents($this->out . '/other.json', json_encode(['format' => 'something-else', 'rows' => []]));

        [$code, $printed] = $this->repair(['--rollback' => $this->out . '/other.json', '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not a before-image of this command', $printed);
        [$code] = $this->repair(['--rollback' => $this->out . '/missing.json']);
        $this->assertSame(1, $code);
    }

    // ------------------------------------------------------------------ one organisation at a time

    public function test_an_organisation_that_fails_is_left_as_it_was_and_the_other_one_is_still_done(): void
    {
        // organisation 7 can retire its first link (14) and then cannot delete its second (15): a stand-in for a lock, a full disk or a trigger on the real table. The failure comes AFTER a
        // successful delete on purpose (review of 30 Dec 2026): a first delete that failed would leave nothing half-written even without the transaction, so it would prove nothing about it.
        DB::statement("CREATE TRIGGER no_delete_of_link_15 BEFORE DELETE ON course_competency_map WHEN OLD.id = 15 BEGIN SELECT RAISE(ABORT, 'no deleting here'); END");
        $seven = json_encode(DB::table('course_competency_map')->where('sub_institute_id', 7)->orderBy('id')->get());

        [$code, $printed] = $this->repair(['--apply' => true]);

        $this->assertSame(1, $code, 'the run says that something failed');
        $this->assertStringContainsString('Organisation 7 failed and was left exactly as it was', $printed);
        $this->assertStringContainsString('Organisation(s) 7 could not be changed', $printed);
        $this->assertSame($seven, json_encode(DB::table('course_competency_map')->where('sub_institute_id', 7)->orderBy('id')->get()), 'organisation 7 is byte for byte as before');
        $this->assertSame([5 => [6, 111, 201], 8 => [6, 100, 201], 11 => [6, 101, 202], 12 => [6, 101, 200]], array_intersect_key($this->links(), [5 => 1, 8 => 1, 11 => 1, 12 => 1]), 'organisation 6 was repaired');
        $this->assertNull(DB::table('course_competency_map')->where('id', 3)->first());
        $this->assertCount(1, $this->beforeImages(), 'the image of the organisation that changed nothing is removed');
        $this->assertStringContainsString('org6', $this->beforeImages()[0]);
        $this->assertSame(3, $this->summary()['broken_after'], 'link 6 waits for a person, and the two links of organisation 7 are still broken');
        $this->assertSame(1, $this->summary()['needs_person_after']);
    }

    // ------------------------------------------------------------------ the live guard

    /**
     * What the guard reads is the CONFIG of the default connection (the connection itself is already open on sqlite): its driver and host. `$host` is what the server says its database host is.
     * The sqlite test database counts as the dev one, as in the neighbouring commands; a mysql driver with any other host does not.
     */
    private function pretendTheDefaultConnectionIs(string $host, string $driver = 'mysql', string $liveHost = ''): void
    {
        $default = config('database.default');
        config(["database.connections.{$default}.driver" => $driver, "database.connections.{$default}.host" => $host, 'database.connections.live.host' => $liveHost]);
    }

    private function pretendTheDefaultConnectionIsLive(): void
    {
        $this->pretendTheDefaultConnectionIs('db3.example.test', 'mysql', 'db3.example.test');
    }

    public function test_a_server_that_does_not_name_the_live_host_or_names_it_differently_is_still_stopped(): void
    {
        // The review of 30 Dec 2026: the first guard fired only when the host EQUALLED the `live` connection's. With DB3_HOST unset (live host empty) or the live database reached as localhost
        // it let --apply through. The rule now is the neighbouring commands': only the dev host is known to be safe.
        $before = $this->snapshot();

        foreach ([['localhost', ''], ['127.0.0.1', 'db3.example.test'], ['db3.example.test', ''], ['', '']] as [$host, $liveHost]) {
            $this->pretendTheDefaultConnectionIs($host, 'mysql', $liveHost);

            [$code, $printed] = $this->repair(['--apply' => true]);

            $this->assertSame(1, $code, "host '{$host}', live host '{$liveHost}'");
            $this->assertStringContainsString('is not the dev host', $printed);
            $this->assertSame($before, $this->snapshot(), 'nothing was changed');
        }
        $this->assertSame([], $this->beforeImages());
    }

    public function test_the_dev_host_needs_no_extra_word(): void
    {
        $before = $this->snapshot();
        $this->pretendTheDefaultConnectionIs(\App\Console\Commands\ProductMasterCheckCommand::DEV_HOST, 'mysql', 'db3.example.test');

        [$code, $printed] = $this->repair(['--apply' => true]);

        $this->assertSame(0, $code, $printed);
        $this->assertNotSame($before, $this->snapshot());
    }

    public function test_a_before_image_is_never_put_back_into_another_database(): void
    {
        $this->repair(['--apply' => true]);
        $repaired = $this->snapshot();
        $image = $this->beforeImages()[0];
        $this->assertSame(['host' => '', 'database' => (string) config('database.connections.' . config('database.default') . '.database')], json_decode((string) file_get_contents($image), true)['where'], 'the image says where it was taken');

        // the same ids, another database: the dry run says no as well as the real one
        config(['database.connections.' . config('database.default') . '.database' => 'some_other_database']);
        foreach ([['--rollback' => $image], ['--rollback' => $image, '--apply' => true]] as $options) {
            [$code, $printed] = $this->repair($options);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('was taken on', $printed);
            $this->assertStringContainsString('some_other_database', $printed);
            $this->assertSame($repaired, $this->snapshot(), 'nothing was put back');
        }
    }

    public function test_an_image_that_does_not_say_where_it_was_taken_is_not_put_back_either(): void
    {
        $this->repair(['--apply' => true]);
        $repaired = $this->snapshot();
        $image = $this->beforeImages()[0];
        $content = json_decode((string) file_get_contents($image), true);
        unset($content['where']);
        file_put_contents($image, json_encode($content));

        [$code, $printed] = $this->repair(['--rollback' => $image, '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('a database it does not name', $printed);
        $this->assertSame($repaired, $this->snapshot());
    }

    public function test_one_organisation_can_be_applied_alone_and_the_other_is_not_touched(): void
    {
        $seven = json_encode(DB::table('course_competency_map')->where('sub_institute_id', 7)->orderBy('id')->get());
        $six = json_encode(DB::table('course_competency_map')->where('sub_institute_id', 6)->orderBy('id')->get());

        [$code, $printed] = $this->repair(['--apply' => true, '--institute' => '6']);

        $this->assertSame(0, $code, $printed);
        $this->assertSame($seven, json_encode(DB::table('course_competency_map')->where('sub_institute_id', 7)->orderBy('id')->get()), 'organisation 7 was not asked for and is byte for byte as before');
        $this->assertNotSame($six, json_encode(DB::table('course_competency_map')->where('sub_institute_id', 6)->orderBy('id')->get()));
        $this->assertCount(1, $this->beforeImages());
        $this->assertStringContainsString('org6', $this->beforeImages()[0]);
    }

    public function test_on_the_live_database_apply_and_rollback_need_the_extra_word_and_a_dry_run_is_still_allowed(): void
    {
        // The repair is made ON the "live" host (with the word), so its before-image names that host: a before-image only goes back where it was taken (see the test for that).
        $this->pretendTheDefaultConnectionIsLive();
        $this->repair(['--apply' => true, '--confirm-live' => true]);
        $repaired = $this->snapshot();
        $image = $this->beforeImages()[0];

        [$code, $printed] = $this->repair(['--rollback' => $image, '--apply' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is not the dev host', $printed);
        $this->assertSame($repaired, $this->snapshot());

        [$code, $printed] = $this->repair(['--rollback' => $image]);
        $this->assertSame(1, $code, 'even naming a rollback needs the word on live');

        // a dry run is allowed and sends only SELECT
        $this->listenToEveryStatement();
        [$code] = $this->repair();
        $this->assertSame(0, $code);
        foreach ($this->statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql);
        }

        // with the word it goes ahead
        [$code, $printed] = $this->repair(['--rollback' => $image, '--apply' => true, '--confirm-live' => true]);
        $this->assertSame(0, $code, $printed);
        $this->assertNotSame($repaired, $this->snapshot());
    }

    public function test_apply_is_refused_on_live_without_the_extra_word_and_changes_nothing(): void
    {
        $before = $this->snapshot();
        $this->pretendTheDefaultConnectionIsLive();

        [$code, $printed] = $this->repair(['--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('--confirm-live', $printed);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $this->beforeImages());

        [$code] = $this->repair(['--apply' => true, '--confirm-live' => true]);
        $this->assertSame(0, $code);
        $this->assertNotSame($before, $this->snapshot());
    }
}
