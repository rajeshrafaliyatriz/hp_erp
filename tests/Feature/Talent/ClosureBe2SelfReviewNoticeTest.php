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
 * Closure run of 24 Dec 2026, track BE-2: THE MANAGER IS TOLD WHEN A SELF-REVIEW REACHES THEM.
 *
 * Two doors lead a review from the self-review stage to the manager's, and each now records ONE event and tells the manager in the app:
 *   - the person a review is about presses "Send to my manager" (`sendToManager`): `performance.self_review_sent`, "<name> sent their self-review to you";
 *   - somebody else (HR, a department head, the manager themselves) moves it on with `advance`: `performance.self_review_passed_on`, because the audit sentence of the first type says
 *     the ACTOR sent THEIR OWN self-review, which would be false when HR pressed the button. (The brief allowed the same name "only if the catalogue allows it"; it does not, for that reason.)
 * Who is told: the manager named on the review, else (or when that person is gone) the person's reporting manager. Never the person themselves, never the one who pressed the button.
 *
 * THE EVENT IS THE AUDIT EVENT. The coverage floor writes its own typed line for a declared route only when the request recorded no event; any event recorded through EventRecorder marks
 * the request as recorded. So the event written here carries the same change rows the floor's line did (stage, status, sent at) and the floor stays silent: ONE row for the click, complete,
 * not two and not a poorer one. The floor tests below run the REAL floor on the REAL route objects to prove it.
 *
 * Real controller, real Sanctum tokens, the real dispatcher, resolver, composer and sender, the real words (read from the migration file that seeds them), in-memory sqlite. Nothing is sent.
 */
class ClosureBe2SelfReviewNoticeTest extends OwnReviewWorldTestCase
{
    use BuildsNotificationWorld;
    use CreatesEventStore;

    private const NOW = '2026-12-24 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        // read by LabelRegistry::homeUserOf() when an event is enriched (a group administrator's delegate): without the column sqlite reads the NAME of a missing column as its value
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        $this->createEventStoreTable();
        // the audit columns of the event store (the same two migrations AuditTalentNewRoutesTest runs): the real enrichment, and the table the floor writes the change rows to
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        // the rest of the notification world (the trait's own builder also makes the person table, which the Performance world already has)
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

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A review at the self-review stage the way the product has it: something saved, nothing of the manager's side yet. @param array<string, mixed> $over */
    private function selfReview(int $person, array $over = []): int
    {
        return $this->review($person, 'self_review', $over + [
            'status' => 'pending', 'self_rating' => 3.5, 'self_comments' => 'My own words about my year.',
            'manager_rating' => null, 'calibrated_rating' => null, 'overall_rating' => null, 'overall_rating_label' => null,
            'potential_rating' => null, 'potential_rating_label' => null, 'manager_comments' => null,
        ]);
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function send(int $caller, int $reviewId): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'sendToManager', 'POST', [], ['id' => $reviewId]);
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function advance(int $caller, int $reviewId, array $body = []): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'advance', 'POST', $body, ['id' => $reviewId]);
    }

    /** @return list<int> the people who have an in-app notice, in id order */
    private function told(): array
    {
        return $this->inbox('inapp')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function theEvents(string $type): array
    {
        return $this->eventsOfType($type)->all();
    }

    // ── "Send to my manager": the person presses it ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_sending_the_self_review_records_one_event_and_tells_the_manager_named_on_the_review(): void
    {
        // the person ALSO has a reporting manager: the one named on the review is the one who is told, and only that one
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        $id = $this->selfReview($this->asha);

        [$status] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $events = $this->theEvents('performance.self_review_sent');
        $this->assertCount(1, $events);
        $this->assertSame($id, (int) $events[0]->entity_id);
        $this->assertSame('performance_review', $events[0]->entity_type);
        $this->assertSame($this->asha, (int) $events[0]->actor_id, 'the person pressed it');
        $this->assertSame(self::ORG, (int) $events[0]->sub_institute_id);
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'performance.self_review_passed_on')->count());

        $this->assertSame(1, $this->deliverEvents(['performance.self_review_sent']));

        $rows = $this->inbox('inapp');
        $this->assertSame([$this->meera], $this->told(), 'the manager named on the review; not the person, not anybody else');
        $this->assertSame('review_manager', $rows[0]->recipient_reason);
        $this->assertSame('Asha Test sent their self-review to you', $rows[0]->subject);
        $this->assertSame("Asha Test sent their self-review to you.\n\nOpen the review to read it and add your own.", $rows[0]->body);
        $this->assertNull($rows[0]->action_url);
        $this->assertSame('done', $this->ledgerStatus((int) $events[0]->id));
        $this->assertSame([], $this->inbox('email')->all(), 'in the app only');
    }

    public function test_the_notice_never_carries_what_the_review_holds_back_or_the_persons_own_words(): void
    {
        $id = $this->selfReview($this->asha, ['self_comments' => 'SELF-WORDS-SENTINEL-8841']);
        $this->send($this->asha, $id);
        $this->deliverEvents(['performance.self_review_sent']);

        $stored = (string) json_encode([DB::table('g2g_notification')->get(), DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);

        $this->assertStringNotContainsString('SELF-WORDS-SENTINEL-8841', $stored, 'what the person wrote is not copied into an event or a notice');
        $this->assertStringNotContainsString('3.5', (string) json_encode(DB::table('g2g_notification')->get()), 'nor their rating');
    }

    public function test_with_no_manager_on_the_review_the_persons_reporting_manager_is_told(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        $id = $this->selfReview($this->asha, ['manager_id' => null]);

        $this->send($this->asha, $id);
        $this->deliverEvents(['performance.self_review_sent']);

        $this->assertSame([$this->dhruv], $this->told());
        $this->assertSame('reporting_manager', $this->inbox('inapp')[0]->recipient_reason);
    }

    public function test_a_named_manager_who_has_left_gives_way_to_the_reporting_manager(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        DB::table('tbluser')->where('id', $this->meera)->update(['status' => 0]);
        $id = $this->selfReview($this->asha);   // the manager named on it is Meera, now disabled

        $this->send($this->asha, $id);
        $this->deliverEvents(['performance.self_review_sent']);

        $this->assertSame([$this->dhruv], $this->told());
    }

    public function test_nobody_is_told_when_the_review_has_no_manager_and_the_person_has_none_or_the_manager_is_in_another_organisation(): void
    {
        $id = $this->selfReview($this->asha, ['manager_id' => null]);
        $this->send($this->asha, $id);
        $eventId = (int) $this->theEvents('performance.self_review_sent')[0]->id;
        $this->deliverEvents(['performance.self_review_sent']);
        $this->assertSame([], $this->told());
        $this->assertSame('skipped', $this->ledgerStatus($eventId), 'nobody to tell is recorded as such');

        DB::table('g2g_event_delivery')->delete();
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->olga]);   // a person of ANOTHER organisation
        $this->deliverEvents(['performance.self_review_sent']);
        $this->assertSame([], $this->told(), 'never a person of another organisation');
    }

    public function test_a_person_who_is_their_own_manager_is_not_told_about_themselves(): void
    {
        $id = $this->selfReview($this->asha, ['manager_id' => $this->asha]);

        $this->send($this->asha, $id);
        $this->deliverEvents(['performance.self_review_sent']);

        $this->assertSame([], $this->told());
    }

    public function test_pressing_it_again_records_and_tells_nothing_more(): void
    {
        $id = $this->selfReview($this->asha);
        $this->send($this->asha, $id);
        [$status, $body] = $this->send($this->asha, $id);

        $this->assertSame(200, $status);
        $this->assertTrue($body['already_sent'] ?? false);
        $this->assertCount(1, $this->theEvents('performance.self_review_sent'));
    }

    public function test_a_refused_send_records_nothing(): void
    {
        $nothingSaved = $this->selfReview($this->asha, ['self_rating' => null, 'self_comments' => null]);
        [$refused] = $this->send($this->asha, $nothingSaved);
        $this->assertSame(422, $refused);

        $someoneElses = $this->selfReview($this->ravi);
        [$forbidden] = $this->send($this->asha, $someoneElses);
        $this->assertSame(403, $forbidden);

        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    // ── "Move to the next stage": somebody else moves it on ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_moving_a_review_from_self_review_to_manager_review_tells_the_manager_in_words_that_are_true(): void
    {
        $id = $this->selfReview($this->asha);

        [$status] = $this->advance($this->hema, $id);

        $this->assertSame(200, $status);
        $this->assertSame('manager_review', DB::table('s_performance_reviews')->where('id', $id)->value('stage'));
        $this->assertCount(0, $this->theEvents('performance.self_review_sent'), 'Asha did not send it: the audit log must not say she did');
        $events = $this->theEvents('performance.self_review_passed_on');
        $this->assertCount(1, $events);
        $this->assertSame($this->hema, (int) $events[0]->actor_id, 'the person who moved it');
        $this->assertSame($id, (int) $events[0]->entity_id);

        $this->deliverEvents(['performance.self_review_passed_on']);

        $this->assertSame([$this->meera], $this->told());
        $row = $this->inbox('inapp')[0];
        $this->assertSame('Asha Test\'s self-review is with you', $row->subject);
        $this->assertSame("Hema Test passed Asha Test's self-review on to you.\n\nOpen the review to read it and add your own.", $row->body);
    }

    public function test_the_manager_who_moves_it_on_is_not_told_about_their_own_click(): void
    {
        $id = $this->selfReview($this->asha);

        [$status] = $this->advance($this->meera, $id);   // the manager named on the review

        $this->assertSame(200, $status);
        $event = $this->theEvents('performance.self_review_passed_on')[0];
        $this->deliverEvents(['performance.self_review_passed_on']);
        $this->assertSame([], $this->told());
        $this->assertSame('skipped', $this->ledgerStatus((int) $event->id));
    }

    public function test_the_reporting_manager_is_a_fallback_for_a_missing_manager_not_for_one_who_pressed_the_button(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        $id = $this->selfReview($this->asha);   // the manager named on it is Meera

        [$status] = $this->advance($this->meera, $id);

        $this->assertSame(200, $status);
        $this->deliverEvents(['performance.self_review_passed_on']);
        $this->assertSame([], $this->told(), 'the review is with Meera, who moved it; the reporting manager is not told on her behalf');
    }

    public function test_a_person_who_is_named_as_their_own_manager_gives_way_to_their_reporting_manager(): void
    {
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        $id = $this->selfReview($this->asha, ['manager_id' => $this->asha]);   // a review whose manager is its own subject

        $this->advance($this->hema, $id);   // somebody else moves it, so the person is not the actor
        $this->deliverEvents(['performance.self_review_passed_on']);

        $this->assertSame([$this->dhruv], $this->told(), 'never the person themselves: the reporting manager is told instead');
    }

    public function test_a_review_of_another_organisation_names_nobody_here(): void
    {
        // data that should not exist: a review of ANOTHER organisation whose manager is a person of this one; the event of THIS organisation names that review
        $foreign = (int) DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => self::OTHER_ORG, 'cycle_id' => $this->cycle('FOREIGN', self::OTHER_ORG), 'user_id' => $this->olga, 'manager_id' => $this->meera, 'stage' => 'manager_review', 'status' => 'in_progress',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        app(\App\Services\Events\EventRecorder::class)->record('performance.self_review_sent', self::ORG, 'performance_review', $foreign, $this->olga, ['v' => 1]);

        $this->deliverEvents(['performance.self_review_sent']);

        $this->assertSame([], $this->told());
    }

    public function test_a_review_sent_back_to_the_manager_stage_from_a_later_one_records_nothing(): void
    {
        $later = $this->review($this->ravi, 'calibration');

        [$status] = $this->advance($this->hema, $later, ['stage' => 'manager_review']);

        $this->assertSame(200, $status);
        $this->assertSame('manager_review', DB::table('s_performance_reviews')->where('id', $later)->value('stage'));
        $this->assertSame(0, DB::table('g2g_event')->whereIn('type', ['performance.self_review_sent', 'performance.self_review_passed_on'])->count(), 'a review that comes BACK to the manager did not just leave the self-review stage');
    }

    public function test_the_move_and_its_line_succeed_or_fail_together_on_both_doors(): void
    {
        // make the line fail CLOSED (as a change of rights does) and take the event store away: the line cannot be written, so the move must not stand either
        config(['audit.fail_closed' => ['performance.self_review_sent', 'performance.self_review_passed_on']]);
        $sent = $this->selfReview($this->asha);
        $moved = $this->selfReview($this->ravi);
        Schema::drop('g2g_audit_change');
        Schema::drop('g2g_event');

        foreach ([[fn () => $this->send($this->asha, $sent), $sent], [fn () => $this->advance($this->hema, $moved), $moved]] as [$press, $reviewId]) {
            try {
                $press();
                $this->fail('the line could not be written, so the request must fail');
            } catch (\Illuminate\Database\QueryException) {
                // expected
            }
            $row = DB::table('s_performance_reviews')->where('id', $reviewId)->first();
            $this->assertSame('self_review', $row->stage, 'the move was rolled back with its line');
            $this->assertNull($row->self_submitted_at);
            $this->assertSame(0, DB::table('s_performance_activity_log')->where('review_id', $reviewId)->count(), 'and so was the activity line of the old trail');
        }
    }

    public function test_only_the_step_from_self_review_to_manager_review_records_the_event(): void
    {
        // out of the manager's stage, and a jump over it: neither is "a self-review reaching the manager"
        $second = $this->review($this->ravi, 'manager_review');
        $this->assertSame(200, $this->advance($this->hema, $second)[0]);
        $jump = $this->selfReview($this->ravi, []);
        $this->assertSame(200, $this->advance($this->hema, $jump, ['stage' => 'calibration'])[0]);

        $this->assertSame(0, DB::table('g2g_event')->whereIn('type', ['performance.self_review_sent', 'performance.self_review_passed_on'])->count());
    }

    public function test_a_refused_advance_records_nothing(): void
    {
        $own = $this->selfReview($this->asha);
        $this->assertSame(403, $this->advance($this->asha, $own)[0], 'a person may not move their own review along');
        $this->assertSame(404, $this->advance($this->hema, 99999)[0]);

        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    // ── the audit line is still ONE, and complete ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One request, the way production serves it: the floor reads the record, the controller runs, the floor writes (or stays silent). The route is the application's REAL route object.
     *
     * @return array{0: Response, 1: ?int} the answer and the id of the event the floor wrote (null when it stayed silent)
     */
    private function throughTheFloor(int $callerId, string $path, int $reviewId): array
    {
        AuditContext::beginRequest();

        $request = Request::create('/' . $path, 'POST', []);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($callerId)->createToken('test')->plainTextToken);
        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $action = $path === 'api/performance/reviews/' . $reviewId . '/send-to-manager' ? 'sendToManager' : 'advance';
        $response = app()->call([app(PerformanceReviewController::class), $action], ['request' => $request, 'id' => $reviewId]);

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    /** @return array<string, object> the change rows of an event keyed by field */
    private function changesOf(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->orderBy('position')->get()->keyBy('field_key')->all();
    }

    public function test_sending_leaves_ONE_complete_typed_line_in_the_audit_log_and_the_floor_stays_silent(): void
    {
        $id = $this->selfReview($this->asha);

        [$response, $floorEvent] = $this->throughTheFloor($this->asha, 'api/performance/reviews/' . $id . '/send-to-manager', $id);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($floorEvent, 'the controller recorded its own event, so the floor wrote nothing');
        $this->assertSame(['performance.self_review_sent'], DB::table('g2g_event')->pluck('type')->all(), 'exactly one event, and no generic http.change beside it');

        $event = DB::table('g2g_event')->first();
        $this->assertSame('performance', $event->module);
        $this->assertSame('Reviews', $event->sub_module);
        $this->assertSame('business', $event->tier);
        $this->assertSame('performance_review', $event->entity_type);
        $this->assertSame('Asha Test', $event->subject_label);
        $this->assertSame('Asha Test sent their self-review to their manager', $event->summary);
        $this->assertSame('full', $event->data_quality);
        $this->assertSame('user', $event->actor_kind);
        $this->assertSame('Asha Test', $event->actor_label);

        $rows = $this->changesOf((int) $event->id);
        $this->assertSame(['stage', 'status', 'self_submitted_at'], array_keys($rows), 'what the floor\'s own line tracked, and nothing that the review holds back (no rating)');
        $this->assertSame(['Self review', 'Manager review'], [$rows['stage']->old_display, $rows['stage']->new_display]);
        $this->assertSame(['Pending', 'In progress'], [$rows['status']->old_display, $rows['status']->new_display]);
        $this->assertNull($rows['self_submitted_at']->old_display);
        $this->assertNotNull($rows['self_submitted_at']->new_display);
    }

    public function test_sending_twice_writes_one_line_not_two(): void
    {
        $id = $this->selfReview($this->asha);
        $this->throughTheFloor($this->asha, 'api/performance/reviews/' . $id . '/send-to-manager', $id);
        [$response, $floorEvent] = $this->throughTheFloor($this->asha, 'api/performance/reviews/' . $id . '/send-to-manager', $id);

        $this->assertTrue($this->decode($response)['already_sent'] ?? false);
        $this->assertNull($floorEvent, 'the second press changes nothing the log tracks: the floor stays silent as it did before');
        $this->assertSame(1, DB::table('g2g_event')->count());
    }

    public function test_the_other_door_leaves_its_own_true_line_and_a_move_out_of_another_stage_keeps_the_floors(): void
    {
        $id = $this->selfReview($this->asha);
        [, $floorEvent] = $this->throughTheFloor($this->hema, 'api/performance/reviews/' . $id . '/advance', $id);

        $this->assertNull($floorEvent);
        $event = DB::table('g2g_event')->first();
        $this->assertSame('performance.self_review_passed_on', $event->type);
        $this->assertSame('Hema Test passed the self-review of Asha Test on to the manager', $event->summary);
        $this->assertSame($this->hema, (int) $event->actor_id);
        $rows = $this->changesOf((int) $event->id);
        $this->assertSame(['stage', 'status', 'overall_rating', 'self_submitted_at'], array_keys($rows), 'everything the line `review_advanced` (written by the floor) tracked for this step, plus when it was sent');
        $this->assertSame(['Self review', 'Manager review'], [$rows['stage']->old_display, $rows['stage']->new_display]);
        $this->assertSame([null, '3.5'], [$rows['overall_rating']->old_display, $rows['overall_rating']->new_display], 'the move fills the overall rating from the self rating, and the line says so as it always did');

        // a later move (manager review to calibration) is still the floor's own `performance.review_advanced`
        AuditContext::beginRequest();
        DB::table('g2g_event')->delete();
        [, $later] = $this->throughTheFloor($this->hema, 'api/performance/reviews/' . $id . '/advance', $id);
        $this->assertNotNull($later, 'the floor wrote it');
        $this->assertSame('performance.review_advanced', DB::table('g2g_event')->where('id', $later)->value('type'));
    }

    private function decode(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }
}
