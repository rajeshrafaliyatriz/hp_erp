<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\talent\interview_panel\talent_interviewpanelController;
use App\Http\Controllers\talent\ResumeScreeningController;
use App\Http\Controllers\talent\talent_screening_results_controller;
use App\Models\auth\tbluserModel;
use App\Support\OrgLocations;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE STAFF WRITES OF THE HIRING SIDE THAT STILL LEFT ONLY THE GENERIC LINE GET THEIR OWN WORDS IN THE AUDIT LOG (closure run of 24 Dec 2026, track BE-2, item I1).
 *
 * Eight routes wrote only "made a change in Recruitment: ..." (the coverage floor's generic line) until now. Each is DECLARED (app/Domain/Audit/Routes/Recruitment.php) against a catalogue type
 * (app/Domain/Audit/Catalogue/Recruitment.php), the same method as the ten routes of 23 Dec (docs/talent-management/AUDIT-EVENTS-FOR-NEW-ROUTES.md; AuditTalentNewRoutesTest):
 *
 *   POST talent-offers/{id}/candidate-link          recruitment.offer_link_issued            (re-issuing kills the old link; the LINK is never stored)
 *   PUT  interview-schedules                        recruitment.interview_updated            (the record is named in the body, so the floor reads no values)
 *   POST interview-panel/store, PUT .../update/{id}, DELETE .../delete/{id}     recruitment.interview_panel_created / _updated / _removed
 *   POST talent-screening-results                   recruitment.screening_result_saved       (the AI verdict's numbers; never its words)
 *   POST / PUT / DELETE talent/resume-screenings    recruitment.resume_screening_created / _updated / _removed  (the score; never the keywords or the comments)
 *
 * HOW THIS FILE PROVES IT. Every request goes through the REAL floor (ChangeFloor::beforeRequest, the controller, ChangeFloor::afterResponse) on the REAL route object of the application's
 * route table, with a REAL Sanctum token, on the in-memory database; the panel, screening-result and resume-screening controllers run for real. The offer link and the interview update need a
 * mail gate and a larger world: they are given the answer their controller documents (as the bulk routes are in AuditTalentNewRoutesTest), so the floor reads the route and the row.
 * A SENTINEL text is in the request AND in the row each time, so that "never stored" means something. Tests run on SQLite :memory: only; nothing is sent.
 */
class AuditTalentClosureRoutesTest extends TestCase
{
    use CreatesEventStore;

    private const ORG = 6;

    private const OTHER_ORG = 7;

    private const NOW = '2026-12-24 10:00:00';

    /**
     * type => [module, sub-module, subject entity, verb, the pattern as registered in routes/api.php, a real path that matches it, the sentence with Hema Rao as the actor].
     *
     * @var array<string, array{0:string,1:string,2:string,3:string,4:string,5:string}>
     */
    private const ROUTES = [
        'recruitment.offer_link_issued' => ['recruitment', 'Offers', 'job_offer', 'POST', 'api/talent-offers/{id}/candidate-link', 'api/talent-offers/5/candidate-link'],
        'recruitment.interview_panel_created' => ['recruitment', 'Interview panels', 'interview_panel', 'POST', 'api/interview-panel/store', 'api/interview-panel/store'],
        'recruitment.interview_panel_updated' => ['recruitment', 'Interview panels', 'interview_panel', 'PUT', 'api/interview-panel/update/{id}', 'api/interview-panel/update/5'],
        'recruitment.interview_panel_removed' => ['recruitment', 'Interview panels', 'interview_panel', 'DELETE', 'api/interview-panel/delete/{id}', 'api/interview-panel/delete/5'],
        'recruitment.screening_result_saved' => ['recruitment', 'Screening', 'screening_result', 'POST', 'api/talent-screening-results', 'api/talent-screening-results'],
        'recruitment.resume_screening_created' => ['recruitment', 'Screening', 'resume_screening', 'POST', 'api/talent/resume-screenings', 'api/talent/resume-screenings'],
        'recruitment.resume_screening_updated' => ['recruitment', 'Screening', 'resume_screening', 'PUT', 'api/talent/resume-screenings/{id}', 'api/talent/resume-screenings/5'],
        'recruitment.resume_screening_removed' => ['recruitment', 'Screening', 'resume_screening', 'DELETE', 'api/talent/resume-screenings/{id}', 'api/talent/resume-screenings/5'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        $this->createEventStoreTable();
        $this->buildWorld();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        OrgLocations::forget();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── the world ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function buildWorld(): void
    {
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('position')->nullable();
            $t->string('status')->nullable();
            $t->string('salary')->nullable();
            $t->date('start_date')->nullable();
            $t->date('expires_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
        });
        Schema::create('talent_interview_panel', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('panel_name')->nullable();
            $t->string('target_positions')->nullable();
            $t->text('description')->nullable();
            $t->text('available_interviewers')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_screening_results', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('candidate_id');
            $t->unsignedInteger('competency_match')->nullable();
            $t->string('cultural_fit')->nullable();
            $t->string('predicted_success')->nullable();
            $t->unsignedInteger('overall_fit_score')->nullable();
            $t->unsignedInteger('ranking_score')->nullable();
            $t->text('skill_gaps')->nullable();
            $t->text('strengths')->nullable();
            $t->text('recommendation')->nullable();
            $t->text('deepseek_analysis')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_resume_screenings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id');
            $t->decimal('ai_score', 5, 2)->nullable();
            $t->text('keywords_matched')->nullable();
            $t->text('comments')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function person(string $first, string $last, int $tenant = self::ORG): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first) . $tenant, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@staff.invalid', 'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    private function token(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    private function offer(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offers')->insertGetId($over + ['sub_institute_id' => $tenant, 'position' => 'Senior Accountant', 'status' => 'sent', 'salary' => '99999-SENTINEL-PAY']);
    }

    private function application(int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_applications')->insertGetId(['sub_institute_id' => $tenant, 'first_name' => 'Cand', 'last_name' => 'Idate', 'email' => 'cand.idate@candidates.invalid']);
    }

    private function panel(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_interview_panel')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'panel_name' => 'Tech panel', 'target_positions' => 'Developer', 'description' => 'OLD-PANEL-NOTE-1111', 'available_interviewers' => '[7,8]',
            'status' => 'available', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    private function resume(int $application, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_resume_screenings')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'application_id' => $application, 'ai_score' => 55.5, 'keywords_matched' => 'OLD-KEYWORD-SENTINEL', 'comments' => 'OLD-COMMENT-SENTINEL-2222',
            'reviewed_by' => null, 'reviewed_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    // ── one request, the way production serves it ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param callable(Request): Response $controller
     * @return array{0: Response, 1: ?int} the answer and the id of the event the floor wrote
     */
    private function through(string $method, string $path, ?int $userId, array $body, callable $controller): array
    {
        AuditContext::beginRequest();

        // the legacy controllers read `type` and `token` from the request itself (as the front end sends them); the floor accepts the bearer header or the same `token`
        $token = $userId !== null ? $this->token($userId) : null;
        $request = Request::create('/' . $path, $method, $body + ($token !== null ? ['type' => 'API', 'token' => $token] : []));
        $request->headers->set('Accept', 'application/json');

        if ($token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $response = $controller($request);

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    private function answer(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }

    private function theEvent(string $type, ?int $eventId): object
    {
        [$module, $subModule, $subject] = self::ROUTES[$type] ?? ['recruitment', 'Interviews', 'interview_schedule'];

        $this->assertNotNull($eventId, "{$type}: the floor wrote an event");
        $this->assertSame([$type], DB::table('g2g_event')->pluck('type')->all(), 'exactly one event, of the typed kind');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and no second, generic line for the same request');

        $event = DB::table('g2g_event')->where('id', $eventId)->first();
        $this->assertSame($module, $event->module);
        $this->assertSame($subModule, $event->sub_module);
        $this->assertSame('business', $event->tier);
        $this->assertSame($subject, $event->entity_type);
        $this->assertSame('success', $event->outcome);
        $this->assertSame(self::ORG, (int) $event->sub_institute_id);

        return $event;
    }

    /** @return array<string,object> the change rows of an event keyed by field */
    private function changes(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->orderBy('position')->get()->keyBy('field_key')->all();
    }

    /** @param list<string> $needles */
    private function assertNeverStored(array $needles): void
    {
        $stored = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);

        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $stored, "'{$needle}' must never reach the audit log");
        }
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no event of any kind: not the typed one and not the generic line');
        $this->assertSame(0, DB::table('g2g_audit_change')->count());
    }

    // ── the catalogue and the declarations ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_new_type_is_in_the_catalogue_once_with_its_words(): void
    {
        $everywhere = '';

        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        $this->assertCount(8, self::ROUTES);

        foreach (self::ROUTES as $type => [$module, $subModule, $subject]) {
            $this->assertSame(1, substr_count($everywhere, "'{$type}' =>"), "{$type} is defined exactly once");

            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, "{$type} is in the catalogue");
            $this->assertSame($module, $definition['module'] ?? null, "{$type}: module");
            $this->assertArrayHasKey($definition['module'], (array) config('audit.modules'), "{$type}: the module is a key of config('audit.modules')");
            $this->assertSame($subModule, $definition['sub_module'] ?? null, "{$type}: sub_module");
            $this->assertSame($subject, $definition['subject'] ?? null, "{$type}: subject");
            $this->assertSame('business', $definition['tier'] ?? null, "{$type}: tier");
            $this->assertNotSame('', trim((string) ($definition['label'] ?? '')), "{$type}: label");
            $this->assertStringContainsString('{actor}', (string) ($definition['summary'] ?? ''), "{$type}: the sentence starts from the person who acted");
            $this->assertFalse(AuditCatalogue::failsClosed($type), "{$type}: fails open, like every other Talent event");
        }
    }

    public function test_only_the_free_text_and_the_lists_of_people_are_hidden_and_no_field_is_named_like_a_secret(): void
    {
        $hidden = [];

        foreach (array_keys(self::ROUTES) as $type) {
            foreach ((array) (AuditCatalogue::definition($type)['fields'] ?? []) as $key => $meta) {
                $class = $meta['class'] ?? ChangeSet::classify((string) $key);
                $this->assertNotSame('never_store', $class, "{$type}.{$key}: a secret has no place in an entry");
                $this->assertNotSame('', trim((string) ($meta['label'] ?? '')), "{$type}.{$key}: label");

                if (($meta['type'] ?? null) === 'reference') {
                    $this->assertArrayHasKey($meta['ref'] ?? '', (array) config('audit.references'), "{$type}.{$key}: the reference it names exists");
                }

                if ($class !== 'full') {
                    $hidden[] = "{$type}.{$key}";
                }
            }
        }

        sort($hidden);
        $this->assertSame([
            'recruitment.interview_panel_created.available_interviewers', 'recruitment.interview_panel_created.description',
            'recruitment.interview_panel_updated.available_interviewers', 'recruitment.interview_panel_updated.description',
            'recruitment.resume_screening_created.comments', 'recruitment.resume_screening_created.keywords_matched',
            'recruitment.resume_screening_updated.comments', 'recruitment.resume_screening_updated.keywords_matched',
        ], $hidden, 'a note, a list of people, a recruiter\'s comments and the keywords found in a CV: "changed", never the words');

        // the AI verdict's WORDS are not tracked at all: only its numbers and its three-step ratings
        $this->assertSame(['competency_match', 'cultural_fit', 'predicted_success', 'overall_fit_score', 'ranking_score'], array_keys(AuditCatalogue::definition('recruitment.screening_result_saved')['fields']));
    }

    public function test_the_routes_exist_in_the_real_route_table_and_are_declared_with_their_types(): void
    {
        foreach (self::ROUTES as $type => [, , , $verb, $pattern, $path]) {
            $route = app('router')->getRoutes()->match(Request::create('/' . $path, $verb));

            $this->assertSame($pattern, $route->uri(), "{$verb} {$path} is the registered route {$pattern}");
            $this->assertContains($verb, $route->methods());

            $declared = RouteDeclarations::find($verb, $route->uri(), $route->getActionName());
            $this->assertNotNull($declared, "{$verb} {$pattern} is declared");
            $this->assertSame($type, $declared['type'], "{$verb} {$pattern} is written as {$type}");
            $this->assertSame([], RouteDeclarations::problems("{$verb} {$pattern}", $declared), "{$verb} {$pattern}: a well-formed declaration");
            $this->assertArrayHasKey("{$verb} {$pattern}", RouteDeclarations::all(), 'declared under its "METHOD uri" key');
        }

        // the interview update that names its record in the body, not in the path: the same type as the sibling route, declared under its own key
        $route = app('router')->getRoutes()->match(Request::create('/api/interview-schedules', 'PUT'));
        $this->assertSame('api/interview-schedules', $route->uri());
        $declared = RouteDeclarations::find('PUT', $route->uri(), $route->getActionName());
        $this->assertSame('recruitment.interview_updated', $declared['type'] ?? null);
        $this->assertSame([], RouteDeclarations::problems('PUT api/interview-schedules', $declared));
    }

    public function test_the_reads_of_the_same_controllers_are_not_declared(): void
    {
        foreach ([['GET', 'api/interview-panel/list'], ['GET', 'api/interview-panel/users'], ['GET', 'api/talent-screening-results/candidate/5'], ['GET', 'api/talent/resume-screenings']] as [$verb, $path]) {
            $route = app('router')->getRoutes()->match(Request::create('/' . $path, $verb));

            $this->assertNull(RouteDeclarations::find($verb, $route->uri(), $route->getActionName()), "{$verb} {$path} only reads: no event");
        }
    }

    // ── the offer link ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_issuing_a_new_link_for_an_offer_is_its_own_event_and_the_link_is_never_stored(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $offer = $this->offer();

        // the answer of TalentOfferController::candidateLink: the link itself (a secret) and whether an e-mail went
        [$response, $eventId] = $this->through(
            'POST', "api/talent-offers/{$offer}/candidate-link", $hema, ['syear' => '2026'],
            fn () => new JsonResponse(['status' => 1, 'message' => 'Link issued', 'data' => ['link' => 'https://app.invalid/offer/SECRET-LINK-TOKEN-9921', 'expires_at' => '2027-01-07', 'email_sent' => false, 'candidate_email' => 'cand.idate@candidates.invalid']])
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.offer_link_issued', $eventId);

        $this->assertSame($offer, (int) $event->entity_id);
        $this->assertSame('Senior Accountant', $event->subject_label, 'the offer is named by its position');
        $this->assertSame('Hema Rao issued a new link for the candidate to answer the offer for Senior Accountant (an earlier link, if there was one, no longer works)', $event->summary);
        $this->assertSame('full', $event->data_quality, 'a button has no before and after by nature: stated, not "partial"');
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertNeverStored(['SECRET-LINK-TOKEN-9921', 'cand.idate@candidates.invalid', '99999-SENTINEL-PAY']);
    }

    public function test_a_refused_link_and_another_organisations_offer_leave_no_event(): void
    {
        $hema = $this->person('Hema', 'Rao');

        [1 => $refused] = $this->through('POST', 'api/talent-offers/5/candidate-link', $hema, [], fn () => new JsonResponse(['status' => 0, 'message' => 'This offer is rejected and cannot be sent to a candidate.'], 422));
        $this->assertNull($refused);

        [1 => $unauthenticated] = $this->through('POST', 'api/talent-offers/5/candidate-link', null, [], fn () => new JsonResponse(['status' => 1, 'data' => ['link' => 'x']]));
        $this->assertNull($unauthenticated, 'a request with no token is not a caller');

        $this->assertNothingWritten();
    }

    // ── the interview update that names its record in the body ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_updating_an_interview_by_the_body_is_recorded_as_an_interview_change_and_keeps_none_of_the_request(): void
    {
        $hema = $this->person('Hema', 'Rao');

        [$response, $eventId] = $this->through(
            'PUT', 'api/interview-schedules', $hema,
            ['id' => 5, 'status' => 'Scheduled', 'additional_notes' => 'SECRET-INTERVIEW-NOTE-7733', 'interviewer_id' => [7, 8], 'feedback' => 'SECRET-FEEDBACK-4410'],
            fn () => new JsonResponse(['status' => 1, 'message' => 'Interview schedule updated successfully'])
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.interview_updated', $eventId);

        $this->assertSame('Hema Rao changed an interview', $event->summary);
        $this->assertSame([], $this->changes((int) $eventId), 'the record is named in the body, which the floor never reads: it says who and when, not what');
        $this->assertNeverStored(['SECRET-INTERVIEW-NOTE-7733', 'SECRET-FEEDBACK-4410']);
    }

    // ── interview panels ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_creating_a_panel_names_it_and_records_its_name_and_status_but_never_the_note_or_the_people(): void
    {
        $hema = $this->person('Hema', 'Rao');
        [$response, $eventId] = $this->through(
            'POST', 'api/interview-panel/store', $hema,
            ['sub_institute_id' => self::ORG, 'panel_name' => 'Finance panel', 'target_positions' => 'Accountant', 'description' => 'SECRET-PANEL-NOTE-5501', 'available_interviewers' => [7, 8, 9], 'status' => 'available'],
            fn (Request $r) => app(talent_interviewpanelController::class)->storeinterviewer($r)
        );

        $this->assertSame(201, $response->getStatusCode());
        $id = (int) $this->answer($response)['data']['id'];
        $event = $this->theEvent('recruitment.interview_panel_created', $eventId);

        $this->assertSame($id, (int) $event->entity_id, 'the panel the answer carries (a create has no id in its path)');
        $this->assertSame('Finance panel', $event->subject_label);
        $this->assertSame('Hema Rao created the interview panel Finance panel', $event->summary);
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['panel_name', 'target_positions', 'status', 'description', 'available_interviewers'], array_keys($rows));
        $this->assertSame([null, 'Finance panel', 'added'], [$rows['panel_name']->old_display, $rows['panel_name']->new_display, $rows['panel_name']->change_kind]);
        $this->assertSame([null, 'Available'], [$rows['status']->old_display, $rows['status']->new_display], 'a word a person knows');
        $this->assertSame('changed_only', $rows['description']->classification);
        $this->assertSame('changed_only', $rows['available_interviewers']->classification, 'a list of people is not shown as ids');
        $this->assertSame([null, null], [$rows['description']->new_raw, $rows['description']->new_display]);

        $this->assertStringContainsString('SECRET-PANEL-NOTE-5501', (string) DB::table('talent_interview_panel')->where('id', $id)->value('description'), 'the note really is in the panel row');
        $this->assertNeverStored(['SECRET-PANEL-NOTE-5501']);
    }

    public function test_changing_a_panel_records_the_old_and_the_new_name_and_that_the_note_changed(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->panel();

        [$response, $eventId] = $this->through(
            'PUT', "api/interview-panel/update/{$id}", $hema,
            ['panel_name' => 'Tech panel B', 'target_positions' => 'Developer', 'description' => 'NEW-PANEL-NOTE-2222', 'available_interviewers' => [7], 'status' => 'assigned'],
            fn (Request $r) => app(talent_interviewpanelController::class)->update($r, $id)
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.interview_panel_updated', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Tech panel B', $event->subject_label, 'named as it is after the change');
        $this->assertSame('Hema Rao changed the interview panel Tech panel B', $event->summary);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['panel_name', 'status', 'description', 'available_interviewers'], array_keys($rows), 'the positions did not change: no row for them');
        $this->assertSame(['Tech panel', 'Tech panel B'], [$rows['panel_name']->old_display, $rows['panel_name']->new_display]);
        $this->assertSame(['Available', 'Assigned'], [$rows['status']->old_display, $rows['status']->new_display]);
        $this->assertSame('changed_only', $rows['description']->classification);

        $this->assertNeverStored(['NEW-PANEL-NOTE-2222', 'OLD-PANEL-NOTE-1111']);
    }

    public function test_saving_a_panel_with_the_same_values_or_an_unknown_one_writes_nothing(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->panel();

        [$response, $eventId] = $this->through(
            'PUT', "api/interview-panel/update/{$id}", $hema,
            ['panel_name' => 'Tech panel', 'target_positions' => 'Developer', 'description' => 'OLD-PANEL-NOTE-1111', 'available_interviewers' => [7, 8], 'status' => 'available'],
            fn (Request $r) => app(talent_interviewpanelController::class)->update($r, $id)
        );
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($eventId, 'nothing the log tracks is different');

        [$gone, $goneEvent] = $this->through('PUT', 'api/interview-panel/update/999', $hema, ['panel_name' => 'x'], fn (Request $r) => app(talent_interviewpanelController::class)->update($r, 999));
        $this->assertSame(404, $gone->getStatusCode());
        $this->assertNull($goneEvent);

        $this->assertNothingWritten();
    }

    public function test_removing_a_panel_names_it_and_changes_nothing_else_in_the_log(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->panel(['panel_name' => 'Old panel']);

        [$response, $eventId] = $this->through('DELETE', "api/interview-panel/delete/{$id}", $hema, [], fn (Request $r) => app(talent_interviewpanelController::class)->destroy($r, $id));

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.interview_panel_removed', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Old panel', $event->subject_label);
        $this->assertSame('Hema Rao removed the interview panel Old panel', $event->summary);
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertNotNull(DB::table('talent_interview_panel')->where('id', $id)->value('deleted_at'), 'the panel really was removed');
        $this->assertNeverStored(['OLD-PANEL-NOTE-1111']);
    }

    // ── AI screening results ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_saving_an_ai_screening_result_records_its_numbers_and_never_its_words(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $application = $this->application();

        [$response, $eventId] = $this->through(
            'POST', 'api/talent-screening-results', $hema,
            [
                'candidate_id' => $application, 'competency_match' => 82, 'cultural_fit' => 'High', 'predicted_success' => 'Likely', 'overall_fit_score' => 77, 'ranking_score' => 91,
                'skill_gaps' => ['SECRET-SKILL-GAP-3301'], 'strengths' => ['SECRET-STRENGTH-4412'], 'recommendation' => 'SECRET-RECOMMENDATION-5523', 'deepseek_analysis' => ['summary' => 'SECRET-AI-ANALYSIS-6634'],
            ],
            fn (Request $r) => app(talent_screening_results_controller::class)->store($r)
        );

        $this->assertSame(201, $response->getStatusCode());
        $id = (int) $this->answer($response)['data']['id'];
        $event = $this->theEvent('recruitment.screening_result_saved', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Hema Rao saved an AI screening result for a candidate', $event->summary);
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['competency_match', 'cultural_fit', 'predicted_success', 'overall_fit_score', 'ranking_score'], array_keys($rows));
        $this->assertSame([null, '82'], [$rows['competency_match']->old_display, $rows['competency_match']->new_display]);
        $this->assertSame([null, 'High'], [$rows['cultural_fit']->old_display, $rows['cultural_fit']->new_display]);
        $this->assertSame([null, '91'], [$rows['ranking_score']->old_display, $rows['ranking_score']->new_display]);

        $this->assertStringContainsString('SECRET-RECOMMENDATION-5523', (string) DB::table('talent_screening_results')->where('id', $id)->value('recommendation'), 'the words really are in the row');
        $this->assertNeverStored(['SECRET-SKILL-GAP-3301', 'SECRET-STRENGTH-4412', 'SECRET-RECOMMENDATION-5523', 'SECRET-AI-ANALYSIS-6634']);
    }

    public function test_a_refused_screening_result_leaves_no_event(): void
    {
        $hema = $this->person('Hema', 'Rao');

        // a candidate of ANOTHER organisation: the controller answers 404 and the floor writes nothing
        $foreign = $this->application(self::OTHER_ORG);
        [$response, $eventId] = $this->through(
            'POST', 'api/talent-screening-results', $hema,
            ['candidate_id' => $foreign, 'competency_match' => 50, 'cultural_fit' => 'Low', 'predicted_success' => 'Unlikely', 'overall_fit_score' => 10, 'ranking_score' => 10, 'recommendation' => 'SECRET-RECOMMENDATION-5523'],
            fn (Request $r) => app(talent_screening_results_controller::class)->store($r)
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    // ── a recruiter's own review of one CV ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_recording_a_resume_screening_records_the_score_and_never_the_keywords_or_the_comments(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $application = $this->application();

        [$response, $eventId] = $this->through(
            'POST', 'api/talent/resume-screenings', $hema,
            ['application_id' => $application, 'ai_score' => 72.5, 'keywords_matched' => 'SECRET-KEYWORD-8801, php', 'comments' => 'SECRET-COMMENT-9902 about the candidate'],
            fn (Request $r) => app(ResumeScreeningController::class)->store($r)
        );

        $this->assertSame(201, $response->getStatusCode());
        $id = (int) $this->answer($response)['data']['id'];
        $event = $this->theEvent('recruitment.resume_screening_created', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Hema Rao recorded a screening of a CV', $event->summary);
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['ai_score', 'keywords_matched', 'comments'], array_keys($rows));
        $this->assertSame([null, '72.5'], [$rows['ai_score']->old_display, $rows['ai_score']->new_display]);
        $this->assertSame('changed_only', $rows['keywords_matched']->classification);
        $this->assertSame('changed_only', $rows['comments']->classification, 'a hiring judgement about a person: "changed", never the words');

        $this->assertStringContainsString('SECRET-COMMENT-9902', (string) DB::table('talent_resume_screenings')->where('id', $id)->value('comments'), 'the comment really is in the row');
        $this->assertNeverStored(['SECRET-KEYWORD-8801', 'SECRET-COMMENT-9902']);
    }

    public function test_changing_a_resume_screening_records_the_old_and_new_score_and_that_the_words_changed(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $application = $this->application();
        $id = $this->resume($application);

        [$response, $eventId] = $this->through(
            'PUT', "api/talent/resume-screenings/{$id}", $hema, ['ai_score' => 80, 'keywords_matched' => 'NEW-KEYWORD-SENTINEL', 'comments' => 'NEW-COMMENT-SENTINEL-3333'],
            fn (Request $r) => app(ResumeScreeningController::class)->update($r, $id)
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.resume_screening_updated', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Hema Rao changed a screening of a CV', $event->summary);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['ai_score', 'keywords_matched', 'comments'], array_keys($rows));
        $this->assertSame(['55.5', '80'], [$rows['ai_score']->old_display, $rows['ai_score']->new_display]);
        $this->assertSame('changed_only', $rows['comments']->classification);

        $this->assertNeverStored(['NEW-KEYWORD-SENTINEL', 'NEW-COMMENT-SENTINEL-3333', 'OLD-KEYWORD-SENTINEL', 'OLD-COMMENT-SENTINEL-2222']);
    }

    public function test_removing_a_resume_screening_is_its_own_event_and_another_organisations_screening_is_a_404_with_no_event(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $application = $this->application();
        $id = $this->resume($application);

        [$response, $eventId] = $this->through('DELETE', "api/talent/resume-screenings/{$id}", $hema, [], fn (Request $r) => app(ResumeScreeningController::class)->destroy($r, $id));

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.resume_screening_removed', $eventId);
        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Hema Rao removed a screening of a CV', $event->summary);
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertNeverStored(['OLD-KEYWORD-SENTINEL', 'OLD-COMMENT-SENTINEL-2222']);

        DB::table('g2g_event')->delete();
        $foreign = $this->resume($this->application(self::OTHER_ORG), [], self::OTHER_ORG);
        [$gone, $goneEvent] = $this->through('DELETE', "api/talent/resume-screenings/{$foreign}", $hema, [], fn (Request $r) => app(ResumeScreeningController::class)->destroy($r, $foreign));
        $this->assertSame(404, $gone->getStatusCode());
        $this->assertNull($goneEvent);
    }
}
