<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Models\auth\tbluserModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\Feature\Performance\OwnReviewWorldTestCase;
use Tests\Support\CreatesEventStore;

/**
 * Closure run of 24 Dec 2026, track BE-5, item 2 (the cold review's CR1-8): HR'S BULK "ADVANCE" TELLS THE MANAGER.
 *
 * `POST api/performance/reviews/bulk` (action `advance`) used to write the stage straight onto the review rows: a whole cycle moved from `self_review` to `manager_review` and no manager was
 * told, no typed line was written for any of them. Now every review that REALLY moves from the self-review stage to the manager's records `performance.self_review_passed_on` exactly as
 * `advance` does (the same helper, in the same transaction as the move, the person who pressed the button as the actor), and BE-2's dispatcher tells the manager. Reviews that are skipped or
 * that move between other stages record nothing.
 *
 * THE TRAP BE-4 FOUND: any event written through `Audit::event` marks the request as recorded, which silences the coverage floor's one line for the whole request
 * (`performance.reviews_bulk`, "who ran a bulk action and when"). So when at least one typed event was recorded, `bulk()` writes that bulk line itself, with the type and the facts the floor
 * would have written: the log keeps both, and keeps ONE bulk line, never two and never none.
 *
 * The world is BE-2's (`ClosureBe2SelfReviewNoticeTest`): the real controller, real Sanctum tokens, the real dispatcher, the real words, in-memory sqlite. Nothing is sent.
 */
class ClosureBe5BulkAdvanceTest extends OwnReviewWorldTestCase
{
    use BuildsNotificationWorld;
    use CreatesEventStore;

    private const NOW = '2026-12-24 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer', 96);
            $t->string('status', 20)->default('pending');
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unique(['event_id', 'consumer'], 'uq_delivery');
        });
        Schema::create('g2g_notification_template', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event_type', 'channel', 'locale'], 'g2g_tpl_unique');
        });
        Schema::create('g2g_terminology', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->default(0);
            $t->string('term_key', 64);
            $t->string('locale', 10)->default('en');
            $t->string('singular', 191);
            $t->string('plural', 191);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('g2g_notification', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_url', 255)->nullable();
            $t->string('recipient_reason', 64);
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['event_id', 'user_id', 'channel'], 'g2g_notif_once');
        });
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->boolean('outbound_email_enabled')->default(false);
        });
        Schema::create('user_preferences', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->string('pref_value')->nullable();
        });
        (require base_path('database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php'))->up();

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A review at the self-review stage the way the product has it: something saved, nothing of the manager's side yet. @param array<string, mixed> $over */
    private function selfReview(int $person, array $over = []): int
    {
        return $this->review($person, 'self_review', $over + [
            'status' => 'pending', 'self_rating' => 3.5, 'self_comments' => 'My own words about my year.',
            'manager_rating' => null, 'calibrated_rating' => null, 'overall_rating' => null, 'overall_rating_label' => null,
            'potential_rating' => null, 'potential_rating_label' => null, 'manager_comments' => null,
        ]);
    }

    /** HR's press of a bulk action, straight on the controller (no floor). @param list<int> $ids @param array<string, mixed> $more @return array{0:int, 1:array<string,mixed>} */
    private function bulk(int $caller, array $ids, string $action = 'advance', array $more = []): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'bulk', 'POST', ['ids' => $ids, 'action' => $action] + $more);
    }

    /** The same press as production serves it: the floor reads the record, the controller runs, the floor writes (or stays silent). @param array<string, mixed> $body @return array{0: Response, 1: ?int} */
    private function bulkThroughTheFloor(int $callerId, array $body): array
    {
        AuditContext::beginRequest();

        $request = Request::create('/api/performance/reviews/bulk', 'POST', $body);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($callerId)->createToken('test')->plainTextToken);
        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $response = app()->call([app(PerformanceReviewController::class), 'bulk'], ['request' => $request]);

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    /** @return list<int> the people who have an in-app notice, in id order */
    private function told(): array
    {
        return $this->inbox('inapp')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<object> */
    private function theEvents(string $type): array
    {
        return $this->eventsOfType($type)->all();
    }

    private function stageOf(int $review): string
    {
        return (string) DB::table('s_performance_reviews')->where('id', $review)->value('stage');
    }

    private function eventsCount(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    // ── the manager is told, once per review that really moved ─────────────────────────────────────────────────────────────────

    public function test_a_bulk_advance_of_three_reviews_records_one_event_and_tells_the_right_manager_once(): void
    {
        $moves = $this->selfReview($this->asha);                    // self-review stage: moves to the manager's
        $between = $this->review($this->ravi, 'manager_review');    // moves between two other stages
        $refused = $this->review($this->dhruv, 'completed');        // nowhere to go: skipped

        [$status, $body] = $this->bulk($this->hema, [$moves, $between, $refused]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(2, $body['data']['affected']);
        $this->assertSame([$refused], $body['data']['skipped']);
        $this->assertSame(['manager_review', 'calibration', 'completed'], [$this->stageOf($moves), $this->stageOf($between), $this->stageOf($refused)]);

        $events = $this->theEvents('performance.self_review_passed_on');
        $this->assertCount(1, $events, 'only the review that left the self-review stage records the event');
        $this->assertSame($moves, (int) $events[0]->entity_id);
        $this->assertSame('performance_review', $events[0]->entity_type);
        $this->assertSame($this->hema, (int) $events[0]->actor_id, 'the person who pressed the button');
        $this->assertSame(self::ORG, (int) $events[0]->sub_institute_id);
        $this->assertSame(0, $this->eventsCount('performance.self_review_sent'), 'Asha did not send it: the audit log must not say she did');
        $rows = DB::table('g2g_audit_change')->where('event_id', $events[0]->id)->get()->keyBy('field_key')->all();
        $this->assertSame(['Self review', 'Manager review'], [$rows['stage']->old_display, $rows['stage']->new_display], 'the line carries what changed, as the line of advance() does');

        $this->assertSame(1, $this->deliverEvents(['performance.self_review_passed_on']));
        $this->assertSame([$this->meera], $this->told(), 'the manager named on the review, once; nobody for the two reviews that recorded nothing');
        $row = $this->inbox('inapp')[0];
        $this->assertSame('Asha Test\'s self-review is with you', $row->subject);
        $this->assertSame("Hema Test passed Asha Test's self-review on to you.\n\nOpen the review to read it and add your own.", $row->body);
    }

    public function test_a_whole_cycle_of_self_reviews_tells_each_manager_of_each_review(): void
    {
        DB::table('tbluser')->where('id', $this->ravi)->update(['reporting_manager_id' => $this->dhruv]);
        $first = $this->selfReview($this->asha);                              // the manager named on it: Meera
        $second = $this->selfReview($this->ravi, ['manager_id' => null]);     // none named: the reporting manager, Dhruv

        $this->assertSame(200, $this->bulk($this->hema, [$first, $second])[0]);

        $this->assertCount(2, $this->theEvents('performance.self_review_passed_on'));
        $this->assertSame(2, $this->deliverEvents(['performance.self_review_passed_on']));
        $told = $this->told();
        sort($told);
        $expected = [$this->meera, $this->dhruv];
        sort($expected);
        $this->assertSame($expected, $told);
    }

    public function test_a_review_that_comes_back_to_the_manager_stage_or_is_already_there_records_nothing(): void
    {
        $back = $this->review($this->ravi, 'calibration');
        $already = $this->review($this->dhruv, 'manager_review');

        [$status, $body] = $this->bulk($this->hema, [$back, $already], 'advance', ['stage' => 'manager_review']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $body['data']['affected']);
        $this->assertSame([$already], $body['data']['skipped'], 'a review already at the target stage is skipped');
        $this->assertSame('manager_review', $this->stageOf($back));
        $this->assertSame(0, DB::table('g2g_event')->whereIn('type', ['performance.self_review_sent', 'performance.self_review_passed_on'])->count(), 'it did not just leave the self-review stage');
    }

    public function test_only_the_advance_action_records_the_event(): void
    {
        $complete = $this->selfReview($this->asha);
        $remind = $this->selfReview($this->ravi);

        $this->assertSame(200, $this->bulk($this->hema, [$complete], 'complete')[0]);
        $this->assertSame(200, $this->bulk($this->hema, [$remind], 'remind')[0]);
        $this->assertSame(200, $this->bulk($this->hema, [$remind], 'assign_manager', ['manager_id' => $this->dhruv])[0]);

        $this->assertSame('completed', $this->stageOf($complete));
        $this->assertSame(0, DB::table('g2g_event')->whereIn('type', ['performance.self_review_sent', 'performance.self_review_passed_on'])->count(), 'completing is not "reaching the manager"');
    }

    public function test_the_move_and_its_line_succeed_or_fail_together_in_the_bulk_too(): void
    {
        // make the line fail CLOSED (as a change of rights does) and take the event store away: the line cannot be written, so the whole bulk request fails and no review moves
        config(['audit.fail_closed' => ['performance.self_review_passed_on']]);
        $first = $this->selfReview($this->asha);
        $second = $this->review($this->ravi, 'manager_review');
        Schema::drop('g2g_audit_change');
        Schema::drop('g2g_event');

        try {
            $this->bulk($this->hema, [$second, $first]);
            $this->fail('the line could not be written, so the request must fail');
        } catch (\Illuminate\Database\QueryException) {
            // expected
        }

        $this->assertSame('self_review', $this->stageOf($first), 'rolled back with its line');
        $this->assertSame('manager_review', $this->stageOf($second), 'the other review of the same request was rolled back too: a bulk action commits once');
        $this->assertSame(0, DB::table('s_performance_activity_log')->count(), 'and so was the old trail');
    }

    // ── the trap: the bulk line is still ONE, and the same as the floor writes ─────────────────────────────────────────────────

    public function test_a_bulk_advance_that_records_the_event_still_writes_the_one_bulk_line(): void
    {
        $moves = $this->selfReview($this->asha);
        $between = $this->review($this->ravi, 'manager_review');

        [$response, $floorEvent] = $this->bulkThroughTheFloor($this->hema, ['ids' => [$moves, $between], 'action' => 'advance']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($floorEvent, 'the controller recorded its own events, so the floor wrote nothing');
        $this->assertSame(1, $this->eventsCount('performance.reviews_bulk'), 'who ran a bulk action and when: one line, not none and not two');
        $this->assertSame(1, $this->eventsCount('performance.self_review_passed_on'));
        $this->assertSame(2, DB::table('g2g_event')->count(), 'and nothing else, no generic http.change beside them');

        $line = DB::table('g2g_event')->where('type', 'performance.reviews_bulk')->first();
        $this->assertSame($this->hema, (int) $line->actor_id);
        $this->assertSame(self::ORG, (int) $line->sub_institute_id);
    }

    public function test_the_bulk_line_the_controller_writes_is_the_line_the_floor_would_have_written(): void
    {
        // the floor's own line: a bulk advance that moves between other stages records no typed event, so the floor writes the bulk line
        $quiet = $this->review($this->ravi, 'manager_review');
        [, $floorEvent] = $this->bulkThroughTheFloor($this->hema, ['ids' => [$quiet], 'action' => 'advance']);
        $this->assertNotNull($floorEvent, 'the floor wrote it');
        $floor = DB::table('g2g_event')->where('id', $floorEvent)->first();
        $this->assertSame('performance.reviews_bulk', $floor->type);

        // the controller's line: a bulk advance of a self-review
        AuditContext::beginRequest();
        $moves = $this->selfReview($this->asha);
        [, $none] = $this->bulkThroughTheFloor($this->hema, ['ids' => [$moves], 'action' => 'advance']);
        $this->assertNull($none);
        $mine = DB::table('g2g_event')->where('type', 'performance.reviews_bulk')->where('id', '!=', $floorEvent)->first();
        $this->assertNotNull($mine, 'the controller wrote the line');

        foreach (['type', 'module', 'sub_module', 'tier', 'entity_type', 'entity_id', 'subject_label', 'summary', 'actor_id', 'actor_kind', 'actor_label', 'sub_institute_id', 'data_quality', 'outcome'] as $column) {
            $this->assertSame($floor->{$column} ?? null, $mine->{$column} ?? null, 'the same ' . $column . ' as the floor writes');
        }
        $this->assertSame('Hema Test applied a bulk action to performance reviews', $mine->summary);
        $this->assertSame(json_decode((string) $floor->payload, true)['with'], json_decode((string) $mine->payload, true)['with'], 'the same facts: area, path and method');
        $this->assertSame(['area', 'path', 'method'], array_keys(json_decode((string) $mine->payload, true)['with']));
    }

    public function test_a_bulk_advance_with_no_typed_event_leaves_the_bulk_line_to_the_floor(): void
    {
        $quiet = $this->review($this->ravi, 'manager_review');

        $this->assertSame(200, $this->bulk($this->hema, [$quiet])[0]);
        $this->assertSame(0, $this->eventsCount('performance.reviews_bulk'), 'the controller writes the line only when it recorded a typed event: the floor owns every other bulk request');

        [, $floorEvent] = $this->bulkThroughTheFloor($this->hema, ['ids' => [$this->review($this->dhruv, 'manager_review')], 'action' => 'advance']);
        $this->assertNotNull($floorEvent);
        $this->assertSame(1, $this->eventsCount('performance.reviews_bulk'));
    }

    public function test_a_bulk_for_reviews_of_another_organisation_is_not_found_and_records_nothing(): void
    {
        $foreign = (int) DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => self::OTHER_ORG, 'cycle_id' => $this->cycle('FOREIGN', self::OTHER_ORG), 'user_id' => $this->olga, 'manager_id' => $this->meera, 'stage' => 'self_review', 'status' => 'pending',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        [$notFound] = $this->bulk($this->hema, [$foreign]);

        $this->assertSame(404, $notFound);
        $this->assertSame('self_review', $this->stageOf($foreign));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }
}
