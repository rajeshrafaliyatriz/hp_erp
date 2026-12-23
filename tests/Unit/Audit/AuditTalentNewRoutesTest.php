<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Me\MyTalentController;
use App\Http\Controllers\Api\Talent\OfferTemplateController;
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
 * THE TEN TALENT ROUTES OF 21-23 DEC 2026 GET THEIR OWN WORDS IN THE AUDIT LOG (track AU, 23 Dec 2026).
 *
 * Until now every write below left only the generic floor line ("made a change in Talent Management: Create offer template"). Each is now DECLARED (app/Domain/Audit/Routes/) against a
 * catalogue type (app/Domain/Audit/Catalogue/): who did what, to which record, in words, with the values before and after where the route has a record to read. The prepared table
 * is docs/talent-management/AUDIT-EVENTS-FOR-NEW-ROUTES.md; what differs from it, and why, is in the report of the track and in the notes of the catalogue files.
 *
 * HOW THIS FILE PROVES IT. Every request goes through the REAL floor (ChangeFloor::beforeRequest, then the controller, then ChangeFloor::afterResponse) on the REAL route object of the
 * application's route table, with a REAL Sanctum token, on the in-memory database. The offer template, My Talent (task, resign, withdraw) controllers run for real; the three bulk
 * routes are given the answer their controller documents, because their world needs the mail gate (their own feature tests cover the controller): for them the floor reads
 * the route and, of the answer, only what it reads for every route (a new record's id, the words `replayed` and `removed 0`), which is exactly what is pinned.
 *
 * WHAT MUST NEVER BE STORED, with a sentinel text in the request AND in the database row each time, so that "absent" means something: the letter text of a template, the text and the
 * addresses of a bulk e-mail, the notes of a resignation. Tests run on SQLite :memory: only; nothing touches the dev or live database.
 */
class AuditTalentNewRoutesTest extends TestCase
{
    use CreatesEventStore;

    private const ORG = 6;

    private const OTHER_ORG = 7;

    private const NOW = '2026-12-23 10:00:00';

    /**
     * type => [module, sub-module, subject entity, verb, the pattern as registered in routes/api.php, a real path that matches it].
     *
     * @var array<string, array{0:string,1:string,2:string,3:string,4:string,5:string}>
     */
    private const ROUTES = [
        'recruitment.applications_recruiter_assigned' => ['recruitment', 'Applications', 'job_application', 'POST', 'api/talent/applications/bulk/recruiter', 'api/talent/applications/bulk/recruiter'],
        'recruitment.applications_tags_changed' => ['recruitment', 'Applications', 'job_application', 'POST', 'api/talent/applications/bulk/tags', 'api/talent/applications/bulk/tags'],
        'recruitment.applications_bulk_emailed' => ['recruitment', 'Applications', 'job_application', 'POST', 'api/talent/applications/bulk/email', 'api/talent/applications/bulk/email'],
        'recruitment.offer_template_created' => ['recruitment', 'Offer templates', 'offer_template', 'POST', 'api/talent/admin/offer-templates', 'api/talent/admin/offer-templates'],
        'recruitment.offer_template_updated' => ['recruitment', 'Offer templates', 'offer_template', 'PUT', 'api/talent/admin/offer-templates/{id}', 'api/talent/admin/offer-templates/5'],
        'recruitment.offer_template_archived' => ['recruitment', 'Offer templates', 'offer_template', 'POST', 'api/talent/admin/offer-templates/{id}/archive', 'api/talent/admin/offer-templates/5/archive'],
        'recruitment.offer_template_restored' => ['recruitment', 'Offer templates', 'offer_template', 'POST', 'api/talent/admin/offer-templates/{id}/restore', 'api/talent/admin/offer-templates/5/restore'],
        'onboarding.task_completed_by_employee' => ['onboarding', 'Tasks', 'onboarding_task', 'POST', 'api/me/talent/onboarding/tasks/{id}/complete', 'api/me/talent/onboarding/tasks/7/complete'],
        'offboarding.resignation_submitted_by_employee' => ['offboarding', 'Exit cases', 'offboarding_case', 'POST', 'api/me/talent/exit/resign', 'api/me/talent/exit/resign'],
        'offboarding.resignation_withdrawn_by_employee' => ['offboarding', 'Exit cases', 'offboarding_case', 'POST', 'api/me/talent/exit/withdraw', 'api/me/talent/exit/withdraw'],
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

    /**
     * The tables the four real controllers touch. The onboarding and exit tables come from their REAL migration files (they run on sqlite); the rest carry the columns SHOW COLUMNS
     * gave on dev and live (the same shapes tests/Support/BuildsMyTalentWorld and BuildsOfferTemplateWorld use, copied so that this file stands alone).
     */
    private function buildWorld(): void
    {
        foreach ([
            '2026_07_30_120000_create_talent_onboarding_tables',
            '2026_07_30_120001_create_talent_offboarding_tables',
            '2026_08_02_100000_add_columns_to_talent_offboarding_cases',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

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
            $t->string('employee_no')->nullable();
            $t->string('mobile')->nullable();
            $t->string('city')->nullable();
            $t->string('image')->nullable();
            $t->date('joined_date')->nullable();
            $t->date('probation_period_from')->nullable();
            $t->date('probation_period_to')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('talent_offer_templates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('module_name', 255)->nullable();
            $t->string('title', 255)->nullable();
            $t->longText('html_content');
            $t->integer('sort_order')->nullable();
            $t->integer('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        Schema::create('talent_onboarding_activity_log', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->longText('changes')->nullable();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->timestamps();
        });

        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function person(string $first, string $last, int $tenant = self::ORG): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first) . $tenant, 'first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@staff.invalid',
            'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    /** A real Sanctum token: the floor and the controller both resolve the caller from it, exactly as in production. */
    private function token(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    private function template(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offer_templates')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'module_name' => 'offer_letter', 'title' => 'Offer v1', 'html_content' => '<p>OLD-LETTER-TEXT-1111 for {candidate_name}</p>',
            'sort_order' => 0, 'status' => 1, 'created_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** @return array{0:int, 1:int} [journey id, task id] of a task the person owns */
    private function taskOf(int $employeeId, array $task = [], int $tenant = self::ORG): array
    {
        $journey = (int) DB::table('talent_onboarding_journeys')->insertGetId([
            'sub_institute_id' => $tenant, 'employee_id' => $employeeId, 'journey_code' => 'OHB-2026-' . $employeeId . $tenant, 'stage' => 'preboarding', 'status' => 'in-progress',
            'confirmation_status' => 'pending', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        $id = (int) DB::table('talent_onboarding_tasks')->insertGetId($task + [
            'sub_institute_id' => $tenant, 'journey_id' => $journey, 'owner_id' => $employeeId, 'title' => 'Upload your signed offer letter', 'status' => 'pending',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return [$journey, $id];
    }

    // ── one request, the way production serves it ────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The floor reads the record, the controller runs, the floor writes (or stays silent). The route is the application's REAL route object for the path.
     *
     * @param callable(Request): Response $controller
     * @param array<string,mixed> $handed facts a controller hands the floor (`audit.floor.with`); none today for these routes
     * @return array{0: Response, 1: ?int} the answer and the id of the event the floor wrote
     */
    private function through(string $method, string $path, ?int $userId, array $body, callable $controller, array $handed = []): array
    {
        AuditContext::beginRequest();

        $request = Request::create('/' . $path, $method, $body);
        $request->headers->set('Accept', 'application/json');

        if ($userId !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->token($userId));
        }

        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $response = $controller($request);

        if ($handed !== []) {
            $request->attributes->set('audit.floor.with', $handed);
        }

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    private function answer(Response $response): array
    {
        return (array) json_decode((string) $response->getContent(), true);
    }

    // ── what was written ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The one event of the request, checked to be the typed one and not the generic line. */
    private function theEvent(string $type, ?int $eventId): object
    {
        [$module, $subModule, $subject] = self::ROUTES[$type];

        $this->assertNotNull($eventId, "{$type}: the floor wrote an event");
        $this->assertSame([$type], DB::table('g2g_event')->pluck('type')->all(), 'exactly one event, of the typed kind');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and no second, generic line for the same request');

        $event = DB::table('g2g_event')->where('id', $eventId)->first();
        $this->assertSame($type, $event->type);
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

    private function everythingStored(): string
    {
        return (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
    }

    /** @param list<string> $needles */
    private function assertNeverStored(array $needles): void
    {
        $stored = $this->everythingStored();

        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $stored, "'{$needle}' must never reach the audit log");
        }
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no event of any kind: not the typed one and not the generic line');
        $this->assertSame(0, DB::table('g2g_audit_change')->count());
    }

    // ── the catalogue ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_new_type_is_in_the_catalogue_once_with_its_words(): void
    {
        $everywhere = '';

        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        $this->assertCount(10, self::ROUTES, 'the ten routes');

        foreach (self::ROUTES as $type => [$module, $subModule, $subject]) {
            $this->assertSame(1, substr_count($everywhere, "'{$type}' =>"), "{$type} is defined exactly once");

            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, "{$type} is in the catalogue");
            $this->assertSame($module, $definition['module'] ?? null, "{$type}: module");
            $this->assertArrayHasKey($definition['module'], (array) config('audit.modules'), "{$type}: the module is a key of config('audit.modules')");
            $this->assertSame($subModule, $definition['sub_module'] ?? null, "{$type}: sub_module");
            $this->assertSame($subject, $definition['subject'] ?? null, "{$type}: subject");
            $this->assertContains($definition['tier'] ?? null, ['security', 'business', 'activity'], "{$type}: tier is one the screen knows (the prepared table said `people`, which is not one)");
            $this->assertSame('business', $definition['tier'], "{$type}: tier");
            $this->assertNotSame('', trim((string) ($definition['label'] ?? '')), "{$type}: label");
            $this->assertStringContainsString('{actor}', (string) ($definition['summary'] ?? ''), "{$type}: the sentence starts from the person who acted");
            $this->assertFalse(AuditCatalogue::failsClosed($type), "{$type}: fails open, like every other Talent event");
        }
    }

    public function test_no_new_field_is_named_like_a_secret_and_the_letter_text_is_the_only_value_that_is_hidden(): void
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

                if (isset($meta['map'])) {
                    $this->assertSame('status', $meta['type'] ?? null, "{$type}.{$key}: a word map is only applied to a status");
                }

                if ($class !== 'full') {
                    $hidden[] = "{$type}.{$key}";
                }
            }
        }

        sort($hidden);
        $this->assertSame(['recruitment.offer_template_created.html_content', 'recruitment.offer_template_updated.html_content'], $hidden, 'the letter text of a template: "changed", never the text');
    }

    // ── the declarations ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ten_routes_exist_in_the_real_route_table_and_are_declared_with_their_types(): void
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
    }

    public function test_the_preview_route_writes_nothing_so_it_is_not_declared(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/talent/admin/offer-templates/preview', 'POST'));

        $this->assertSame('api/talent/admin/offer-templates/preview', $route->uri(), 'the route exists');
        $this->assertNull(RouteDeclarations::find('POST', $route->uri(), $route->getActionName()), 'it makes a preview and saves nothing: no event');

        $hema = $this->person('Hema', 'Rao');
        [1 => $eventId] = $this->through('POST', 'api/talent/admin/offer-templates/preview', $hema, ['body' => 'PREVIEW-ONLY-TEXT-0001'], fn () => new JsonResponse(['status' => 1, 'data' => ['html' => '<p>x</p>']]));

        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    // ── bulk actions on candidates (type only: the request holds a list of ids) ────────────────────────────────────────────────────────────────────────────

    public function test_a_bulk_recruiter_change_is_its_own_event_and_names_nobody_it_cannot_know(): void
    {
        $hema = $this->person('Hema', 'Rao');
        [$response, $eventId] = $this->through(
            'POST', 'api/talent/applications/bulk/recruiter', $hema, ['application_ids' => [11, 12], 'recruiter_id' => 9],
            fn () => new JsonResponse(['status' => 1, 'message' => 'Recruiter assigned to 2 candidates.', 'data' => ['updated' => 2, 'skipped' => []]])
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.applications_recruiter_assigned', $eventId);

        $this->assertSame('Hema Rao changed the recruiter of several candidates at once', $event->summary);
        $this->assertSame('full', $event->data_quality, 'a bulk action has no before and after by nature: stated, not "partial"');
        $this->assertNull($event->entity_id, 'a list of candidates is no one record');
        $this->assertNull($event->subject_label);
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertSame(['area' => 'Recruitment', 'path' => 'api/talent/applications/bulk/recruiter', 'method' => 'POST'], json_decode((string) $event->payload, true)['with'], 'nothing of the request is kept');
    }

    public function test_a_bulk_tag_change_is_its_own_event_and_keeps_no_tag_name_or_candidate(): void
    {
        $hema = $this->person('Hema', 'Rao');
        [1 => $eventId] = $this->through(
            'POST', 'api/talent/applications/bulk/tags', $hema, ['application_ids' => [11, 12, 13], 'add' => ['Java-SENTINEL-TAG'], 'remove' => ['Python-SENTINEL-TAG']],
            fn () => new JsonResponse(['status' => 1, 'message' => 'Tags updated for 3 candidates.', 'data' => ['updated' => 3, 'skipped' => []]])
        );

        $event = $this->theEvent('recruitment.applications_tags_changed', $eventId);

        $this->assertSame('Hema Rao changed the tags of several candidates at once', $event->summary);
        $this->assertSame('full', $event->data_quality);
        $this->assertNull($event->entity_id);
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertNeverStored(['SENTINEL-TAG']);
    }

    public function test_a_bulk_e_mail_never_stores_the_message_the_subject_line_the_recipients_or_an_address(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $batch = '0d8f2b1c-4a47-4c1e-9d3a-6b6c2f0e9a11';
        [1 => $eventId] = $this->through(
            'POST', 'api/talent/applications/bulk/email', $hema,
            ['application_ids' => [5, 6], 'subject' => 'SECRET-SUBJECT-LINE-3301', 'body' => 'Dear friend, SECRET-MESSAGE-BODY-5512, write to secret.reply@candidates.invalid', 'batch_id' => $batch],
            // the answer of BulkApplicationController::sendEmail (BulkEmailBatch::present): per-candidate lines with names, and a reason that may name an address
            fn () => new JsonResponse(['status' => 1, 'message' => '1 sent, 1 not sent, 0 failed.', 'data' => [
                'batch_id' => $batch, 'counts' => ['sent' => 1, 'not_sent' => 1, 'failed' => 0], 'mail_open' => true, 'logged' => true, 'replayed' => false, 'not_attempted' => [],
                'results' => [
                    ['application_id' => 5, 'name' => 'Cand Five', 'result' => 'sent', 'reason' => null],
                    ['application_id' => 6, 'name' => 'Cand Six', 'result' => 'not_sent', 'reason' => 'Another candidate already has the address cand5@candidates.invalid in this batch.'],
                ],
            ]])
        );

        $event = $this->theEvent('recruitment.applications_bulk_emailed', $eventId);

        $this->assertSame('Hema Rao asked for an e-mail to be sent to several candidates at once', $event->summary, 'the floor cannot see whether the mail gate let it out, so the sentence does not say it was delivered');
        $this->assertNull($event->entity_id, 'the answer carries a batch reference and counts, no `id`: nothing is mistaken for a candidate');
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertNeverStored(['SECRET-SUBJECT-LINE-3301', 'SECRET-MESSAGE-BODY-5512', 'secret.reply@candidates.invalid', 'cand5@candidates.invalid', 'Cand Five', 'Cand Six', $batch]);
    }

    public function test_when_the_controller_hands_over_the_subject_and_the_counts_they_reach_the_sentence_and_no_address_or_text_does(): void
    {
        $hema = $this->person('Hema', 'Rao');
        // What one line in BulkApplicationController::sendEmail would hand the floor (`audit.floor.with`). `email` is an address key the platform's own classifier refuses to keep.
        $handed = [
            'detail' => '(subject "Interview invitation": 3 sent, 1 not sent, 0 failed)', 'sent' => 3, 'not_sent' => 1, 'failed' => 0, 'batch_id' => '0d8f2b1c-4a47-4c1e-9d3a-6b6c2f0e9a11',
            'email' => 'leak@candidates.invalid', 'recipients' => ['a@b.invalid'],
        ];
        [1 => $eventId] = $this->through(
            'POST', 'api/talent/applications/bulk/email', $hema, ['application_ids' => [5], 'subject' => 'Interview invitation', 'body' => 'SECRET-MESSAGE-BODY-5512'],
            fn () => new JsonResponse(['status' => 1, 'message' => '3 sent.', 'data' => ['counts' => ['sent' => 3, 'not_sent' => 1, 'failed' => 0], 'replayed' => false]]),
            $handed
        );

        $event = $this->theEvent('recruitment.applications_bulk_emailed', $eventId);
        $with = json_decode((string) $event->payload, true)['with'];

        $this->assertSame('Hema Rao asked for an e-mail to be sent to several candidates at once (subject "Interview invitation": 3 sent, 1 not sent, 0 failed)', $event->summary);
        $this->assertSame([3, 1, 0], [$with['sent'], $with['not_sent'], $with['failed']]);
        $this->assertArrayNotHasKey('email', $with, 'an address key is dropped by the platform classifier');
        $this->assertArrayNotHasKey('recipients', $with, 'a list is not a plain fact');
        $this->assertNeverStored(['leak@candidates.invalid', 'a@b.invalid', 'SECRET-MESSAGE-BODY-5512']);
    }

    public function test_a_bulk_e_mail_that_was_already_processed_or_refused_leaves_no_event(): void
    {
        $hema = $this->person('Hema', 'Rao');

        // the same batch again: the answer says `replayed`, and nothing was sent again
        [1 => $eventId] = $this->through(
            'POST', 'api/talent/applications/bulk/email', $hema, ['application_ids' => [5], 'subject' => 'x', 'body' => 'y'],
            fn () => new JsonResponse(['status' => 1, 'message' => 'This batch had already been processed, so nothing was sent again.', 'data' => ['counts' => ['sent' => 1, 'not_sent' => 0, 'failed' => 0], 'replayed' => true]])
        );
        $this->assertNull($eventId);

        // a refused request (a sentence of 422) and a batch that is still going (409)
        foreach ([422, 409] as $status) {
            [1 => $eventId] = $this->through(
                'POST', 'api/talent/applications/bulk/email', $hema, ['application_ids' => [5]],
                fn () => new JsonResponse(['status' => 0, 'message' => 'Write a subject.', 'data' => null], $status)
            );
            $this->assertNull($eventId, (string) $status);
        }

        // a request that carries no token at all is not a caller
        [1 => $eventId] = $this->through('POST', 'api/talent/applications/bulk/recruiter', null, ['application_ids' => [5], 'recruiter_id' => null], fn () => new JsonResponse(['status' => 1, 'data' => ['updated' => 1]]));
        $this->assertNull($eventId);

        $this->assertNothingWritten();
    }

    // ── offer letter templates ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_creating_a_template_names_it_and_records_its_title_and_status_but_never_its_letter_text(): void
    {
        $hema = $this->person('Hema', 'Rao');
        [$response, $eventId] = $this->through(
            'POST', 'api/talent/admin/offer-templates', $hema, ['title' => 'Standard offer', 'body' => "Dear {candidate_name},\n\nSECRET-LETTER-TEXT-4711. Welcome to {company_name}."],
            fn (Request $r) => app(OfferTemplateController::class)->store($r)
        );

        $this->assertSame(201, $response->getStatusCode());
        $id = (int) $this->answer($response)['data']['id'];
        $event = $this->theEvent('recruitment.offer_template_created', $eventId);

        $this->assertSame($id, (int) $event->entity_id, 'the template the answer carries, not an id of the path (a create has none)');
        $this->assertSame('Standard offer', $event->subject_label);
        $this->assertSame('Hema Rao created the offer letter template Standard offer', $event->summary);
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['title', 'status', 'html_content'], array_keys($rows));
        $this->assertSame([null, 'Standard offer', 'added'], [$rows['title']->old_display, $rows['title']->new_display, $rows['title']->change_kind]);
        $this->assertSame([null, 'Active', 'status'], [$rows['status']->old_display, $rows['status']->new_display, $rows['status']->change_kind], 'the number 1 is the word a person knows');
        $this->assertSame('changed_only', $rows['html_content']->classification, 'the letter text: "changed, value hidden"');
        $this->assertSame([null, null, null, null], [$rows['html_content']->old_raw, $rows['html_content']->new_raw, $rows['html_content']->old_display, $rows['html_content']->new_display]);
        $this->assertSame('Letter text', $rows['html_content']->field_label);

        $this->assertStringContainsString('SECRET-LETTER-TEXT-4711', (string) DB::table('talent_offer_templates')->where('id', $id)->value('html_content'), 'the text really is in the template row');
        $this->assertNeverStored(['SECRET-LETTER-TEXT-4711', 'Welcome to', '<p>']);
    }

    public function test_renaming_a_template_records_the_old_and_the_new_title_and_that_the_letter_text_changed(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->template();
        [$response, $eventId] = $this->through(
            'PUT', "api/talent/admin/offer-templates/{$id}", $hema, ['title' => 'Offer v2', 'body' => 'NEW-LETTER-TEXT-2222 for {candidate_name}'],
            fn (Request $r) => app(OfferTemplateController::class)->update($r, $id)
        );

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.offer_template_updated', $eventId);

        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Offer v2', $event->subject_label, 'named as it is after the change');
        $this->assertSame('Hema Rao changed the offer letter template Offer v2', $event->summary);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['title', 'html_content'], array_keys($rows), 'the order did not change and the status is not edited here: no rows for them');
        $this->assertSame(['Offer v1', 'Offer v2', 'changed'], [$rows['title']->old_display, $rows['title']->new_display, $rows['title']->change_kind]);
        $this->assertSame('changed_only', $rows['html_content']->classification);
        $this->assertSame([null, null, null, null], [$rows['html_content']->old_raw, $rows['html_content']->new_raw, $rows['html_content']->old_display, $rows['html_content']->new_display]);

        $this->assertStringContainsString('NEW-LETTER-TEXT-2222', (string) DB::table('talent_offer_templates')->where('id', $id)->value('html_content'));
        $this->assertNeverStored(['NEW-LETTER-TEXT-2222', 'OLD-LETTER-TEXT-1111']);
    }

    public function test_changing_only_the_letter_text_or_only_the_order_is_still_recorded_and_saving_the_same_values_is_not(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->template();

        // only the letter text: ONE row, the title is not in it
        [1 => $eventId] = $this->through('PUT', "api/talent/admin/offer-templates/{$id}", $hema, ['body' => 'ONLY-THE-TEXT-3333 {candidate_name}'], fn (Request $r) => app(OfferTemplateController::class)->update($r, $id));
        $this->assertNotNull($eventId);
        $this->assertSame(['html_content'], array_keys($this->changes((int) $eventId)));

        // only the order in the list: a real change that must not fall between the cracks (it would leave NO line at all if the order were not a tracked field)
        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();
        [1 => $eventId] = $this->through('PUT', "api/talent/admin/offer-templates/{$id}", $hema, ['sort_order' => 3], fn (Request $r) => app(OfferTemplateController::class)->update($r, $id));
        $this->assertNotNull($eventId, 'a change of the order is recorded');
        $row = $this->changes((int) $eventId)['sort_order'];
        $this->assertSame(['Order in the list', '0', '3'], [$row->field_label, $row->old_display, $row->new_display]);

        // the same values again: nothing changed, so no event and no generic line either
        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();
        [$response, $eventId] = $this->through('PUT', "api/talent/admin/offer-templates/{$id}", $hema, ['title' => 'Offer v1', 'sort_order' => 3], fn (Request $r) => app(OfferTemplateController::class)->update($r, $id));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    public function test_archiving_and_restoring_a_template_record_the_status_before_and_after(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $id = $this->template(['title' => 'Quarterly offer']);

        [$response, $eventId] = $this->through('POST', "api/talent/admin/offer-templates/{$id}/archive", $hema, [], fn (Request $r) => app(OfferTemplateController::class)->archive($r, $id));
        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('recruitment.offer_template_archived', $eventId);
        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame('Quarterly offer', $event->subject_label);
        $this->assertSame('Hema Rao archived the offer letter template Quarterly offer', $event->summary);
        $rows = $this->changes((int) $eventId);
        $this->assertSame(['status'], array_keys($rows));
        $this->assertSame(['Active', 'Archived', 'status'], [$rows['status']->old_display, $rows['status']->new_display, $rows['status']->change_kind]);
        $this->assertSame('full', $event->data_quality);

        // archiving it AGAIN changes nothing: no event, and not the generic line either
        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();
        [$response, $eventId] = $this->through('POST', "api/talent/admin/offer-templates/{$id}/archive", $hema, [], fn (Request $r) => app(OfferTemplateController::class)->archive($r, $id));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($eventId);
        $this->assertNothingWritten();

        [1 => $eventId] = $this->through('POST', "api/talent/admin/offer-templates/{$id}/restore", $hema, [], fn (Request $r) => app(OfferTemplateController::class)->restore($r, $id));
        $event = $this->theEvent('recruitment.offer_template_restored', $eventId);
        $this->assertSame('Hema Rao restored the offer letter template Quarterly offer', $event->summary);
        $rows = $this->changes((int) $eventId);
        $this->assertSame(['Archived', 'Active'], [$rows['status']->old_display, $rows['status']->new_display]);
    }

    public function test_a_template_of_another_organisation_is_refused_and_never_named(): void
    {
        $hema = $this->person('Hema', 'Rao');
        $foreign = $this->template(['title' => 'Other organisation secret plan', 'html_content' => '<p>THEIRS-LETTER-TEXT-8888</p>'], self::OTHER_ORG);

        foreach ([
            ['PUT', "api/talent/admin/offer-templates/{$foreign}", ['title' => 'Mine now'], fn (Request $r) => app(OfferTemplateController::class)->update($r, $foreign)],
            ['POST', "api/talent/admin/offer-templates/{$foreign}/archive", [], fn (Request $r) => app(OfferTemplateController::class)->archive($r, $foreign)],
            ['POST', "api/talent/admin/offer-templates/{$foreign}/restore", [], fn (Request $r) => app(OfferTemplateController::class)->restore($r, $foreign)],
        ] as [$verb, $path, $body, $controller]) {
            [$response, $eventId] = $this->through($verb, $path, $hema, $body, $controller);
            $this->assertSame(404, $response->getStatusCode(), "{$verb} {$path}");
            $this->assertNull($eventId);
        }

        $this->assertNothingWritten();
        $this->assertSame(1, (int) DB::table('talent_offer_templates')->where('id', $foreign)->value('status'), 'and nothing of theirs changed');

        // her own template is still hers to archive, and nothing of the other organisation's template is in what is written
        $own = $this->template(['title' => 'Own offer']);
        [$response, $eventId] = $this->through('POST', "api/talent/admin/offer-templates/{$own}/archive", $hema, [], fn (Request $r) => app(OfferTemplateController::class)->archive($r, $own));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Own offer', $this->theEvent('recruitment.offer_template_archived', $eventId)->subject_label);
        $this->assertNeverStored(['Other organisation secret plan', 'THEIRS-LETTER-TEXT-8888', 'Mine now']);
    }

    // ── My Talent: an employee's own onboarding task and resignation ────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_completing_their_own_task_is_written_as_theirs_with_the_status_before_and_after(): void
    {
        $asha = $this->person('Asha', 'Tester');
        [1 => $task] = $this->taskOf($asha);

        [$response, $eventId] = $this->through('POST', "api/me/talent/onboarding/tasks/{$task}/complete", $asha, [], fn (Request $r) => app(MyTalentController::class)->completeTask($r, $task));

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('onboarding.task_completed_by_employee', $eventId);

        $this->assertSame($task, (int) $event->entity_id);
        $this->assertSame('Upload your signed offer letter', $event->subject_label, 'the task is named by its title');
        $this->assertSame('Asha Tester completed their own onboarding task Upload your signed offer letter', $event->summary);
        $this->assertSame((int) $asha, (int) $event->actor_id, 'the actor is the person themselves');
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['status', 'completed_at'], array_keys($rows));
        $this->assertSame(['Pending', 'Completed', 'status'], [$rows['status']->old_display, $rows['status']->new_display, $rows['status']->change_kind]);
        $this->assertSame([null, '23 Dec 2026, 10:00 AM'], [$rows['completed_at']->old_display, $rows['completed_at']->new_display]);

        // pressing the button again: the controller answers 200 and writes nothing, so neither does the floor
        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();
        [$response, $eventId] = $this->through('POST', "api/me/talent/onboarding/tasks/{$task}/complete", $asha, [], fn (Request $r) => app(MyTalentController::class)->completeTask($r, $task));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    public function test_somebody_elses_task_and_another_organisations_task_are_refused_and_leave_no_event(): void
    {
        $asha = $this->person('Asha', 'Tester');
        $meera = $this->person('Meera', 'Joshi');
        [1 => $hers] = $this->taskOf($meera, ['title' => 'Meera private task']);
        [1 => $hr] = $this->taskOf($meera, ['title' => 'HR task', 'owner_id' => null, 'owner_label' => 'HR']);
        $stranger = $this->person('Sam', 'Other', self::OTHER_ORG);
        [1 => $theirs] = $this->taskOf($stranger, ['title' => 'Other organisation task'], self::OTHER_ORG);

        foreach ([$hers, $hr, $theirs] as $task) {
            [$response, $eventId] = $this->through('POST', "api/me/talent/onboarding/tasks/{$task}/complete", $asha, [], fn (Request $r) => app(MyTalentController::class)->completeTask($r, $task));
            $this->assertSame(404, $response->getStatusCode());
            $this->assertNull($eventId);
        }

        $this->assertNothingWritten();
        $this->assertSame(['pending', 'pending', 'pending'], DB::table('talent_onboarding_tasks')->orderBy('id')->pluck('status')->all());

        // and the owner of a task can still complete it: the refusals above used up nothing, and nothing of the others' tasks is in what is written
        [1 => $mine] = $this->taskOf($asha, ['title' => 'My own task']);
        [$response, $eventId] = $this->through('POST', "api/me/talent/onboarding/tasks/{$mine}/complete", $asha, [], fn (Request $r) => app(MyTalentController::class)->completeTask($r, $mine));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('My own task', $this->theEvent('onboarding.task_completed_by_employee', $eventId)->subject_label);
        $this->assertNeverStored(['Meera private task', 'HR task', 'Other organisation task']);
    }

    public function test_a_resignation_records_the_last_working_day_and_the_reason_but_never_the_notes(): void
    {
        $asha = $this->person('Asha', 'Tester');
        [$response, $eventId] = $this->through(
            'POST', 'api/me/talent/exit/resign', $asha,
            ['last_working_day' => '2027-01-31', 'exit_reason' => 'Moving to another city', 'notes' => 'SECRET-NOTES-TEXT-9921 about my manager'],
            fn (Request $r) => app(MyTalentController::class)->resign($r)
        );

        $this->assertSame(201, $response->getStatusCode());
        $case = (int) $this->answer($response)['data']['id'];
        $event = $this->theEvent('offboarding.resignation_submitted_by_employee', $eventId);

        $this->assertSame($case, (int) $event->entity_id, 'the case the answer carries');
        $this->assertSame('Asha Tester', $event->subject_label, 'a case is named by the person it is about');
        $this->assertSame('Asha Tester submitted their resignation', $event->summary);
        $this->assertSame($asha, (int) $event->actor_id);
        $this->assertSame('full', $event->data_quality);

        $rows = $this->changes((int) $eventId);
        $this->assertSame(['last_working_day', 'exit_reason'], array_keys($rows), 'exactly these two: the prepared table says "last working day, reason"');
        $this->assertSame([null, '31 Jan 2027', 'added'], [$rows['last_working_day']->old_display, $rows['last_working_day']->new_display, $rows['last_working_day']->change_kind]);
        $this->assertSame([null, 'Moving to another city'], [$rows['exit_reason']->old_display, $rows['exit_reason']->new_display]);

        $this->assertStringContainsString('SECRET-NOTES-TEXT-9921', (string) DB::table('talent_offboarding_cases')->where('id', $case)->value('comments'), 'the notes really are in the case row');
        $this->assertNeverStored(['SECRET-NOTES-TEXT-9921', 'about my manager']);
    }

    public function test_a_second_resignation_and_an_invalid_one_leave_no_event(): void
    {
        $asha = $this->person('Asha', 'Tester');
        $resign = fn (array $body) => $this->through('POST', 'api/me/talent/exit/resign', $asha, $body, fn (Request $r) => app(MyTalentController::class)->resign($r));

        [$response, $eventId] = $resign(['last_working_day' => '2020-01-01', 'exit_reason' => 'x']);
        $this->assertSame(422, $response->getStatusCode(), 'a last working day in the past');
        $this->assertNull($eventId);

        [$response, $eventId] = $resign(['last_working_day' => '2027-01-31', 'exit_reason' => 'Moving']);
        $this->assertSame(201, $response->getStatusCode());
        $this->theEvent('offboarding.resignation_submitted_by_employee', $eventId);

        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();
        [$response, $eventId] = $resign(['last_working_day' => '2027-02-28', 'exit_reason' => 'Again']);
        $this->assertSame(422, $response->getStatusCode(), 'an exit is already in progress');
        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    public function test_withdrawing_a_resignation_is_its_own_event_with_no_values(): void
    {
        $asha = $this->person('Asha', 'Tester');
        $this->through(
            'POST', 'api/me/talent/exit/resign', $asha, ['last_working_day' => '2027-01-31', 'exit_reason' => 'REASON-TO-LEAVE-7744', 'notes' => 'SECRET-NOTES-TEXT-9921'],
            fn (Request $r) => app(MyTalentController::class)->resign($r)
        );
        DB::table('g2g_event')->delete();
        DB::table('g2g_audit_change')->delete();

        [$response, $eventId] = $this->through('POST', 'api/me/talent/exit/withdraw', $asha, [], fn (Request $r) => app(MyTalentController::class)->withdraw($r));

        $this->assertSame(200, $response->getStatusCode());
        $event = $this->theEvent('offboarding.resignation_withdrawn_by_employee', $eventId);

        $this->assertSame('Asha Tester withdrew their resignation', $event->summary);
        $this->assertSame($asha, (int) $event->actor_id);
        $this->assertSame('full', $event->data_quality, 'a withdrawal has no before and after by nature');
        $this->assertSame([], $this->changes((int) $eventId));
        $this->assertSame('cancelled', DB::table('talent_offboarding_cases')->value('status'), 'the case is kept and marked cancelled: this entry is the only place HR can still see the resignation was made');
        $this->assertNeverStored(['REASON-TO-LEAVE-7744', 'SECRET-NOTES-TEXT-9921']);

        // nothing to withdraw any more: the controller answers 422 and so does the log stay quiet
        DB::table('g2g_event')->delete();
        [$response, $eventId] = $this->through('POST', 'api/me/talent/exit/withdraw', $asha, [], fn (Request $r) => app(MyTalentController::class)->withdraw($r));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull($eventId);
        $this->assertNothingWritten();
    }

    // ── the screen ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_hr_can_still_see_a_resignation_and_its_withdrawal_and_another_employee_cannot(): void
    {
        $hr = $this->person('Hema', 'Rao');
        $asha = $this->person('Asha', 'Tester');
        $bela = $this->person('Bela', 'Other');

        $this->through('POST', 'api/me/talent/exit/resign', $asha, ['last_working_day' => '2027-01-31', 'exit_reason' => 'Moving'], fn (Request $r) => app(MyTalentController::class)->resign($r));
        $this->through('POST', 'api/me/talent/exit/withdraw', $asha, [], fn (Request $r) => app(MyTalentController::class)->withdraw($r));

        $typesSeenBy = function (int $userId, string $roleKey, string $mode = 'central'): array {
            $types = array_map(fn ($entry) => $entry['action']['type'], (new AuditQuery(new AuditViewer($userId, self::ORG, $roleKey)))->page([], $mode)['entries']);
            sort($types);

            return $types;
        };
        $both = ['offboarding.resignation_submitted_by_employee', 'offboarding.resignation_withdrawn_by_employee'];

        // The case is `cancelled` and HR's own lists leave it out: for an HR manager these two lines are what is left of it. A tier the screen does not know (the prepared table's `people`)
        // would hide them from every viewer who is not an administrator or an auditor.
        $this->assertSame($both, $typesSeenBy($hr, 'hr_manager'));
        $this->assertSame($both, $typesSeenBy($asha, 'employee'), 'the person themselves: they did it');
        $this->assertSame($both, $typesSeenBy($asha, 'employee', 'mine'));

        // another employee is neither the actor nor the person it is about: they see nothing of it, in the central list or in their own activity
        $this->assertSame([], $typesSeenBy($bela, 'employee'));
        $this->assertSame([], $typesSeenBy($bela, 'employee', 'mine'));
    }

    public function test_the_central_list_and_my_activity_read_the_new_events_in_words(): void
    {
        $admin = $this->person('Milan', 'Baldaniya');
        $asha = $this->person('Asha', 'Tester');

        $this->through('POST', 'api/talent/admin/offer-templates', $admin, ['title' => 'Standard offer', 'body' => 'Dear {candidate_name}'], fn (Request $r) => app(OfferTemplateController::class)->store($r));
        $this->through('POST', 'api/talent/applications/bulk/tags', $admin, ['application_ids' => [1], 'add' => ['x']], fn () => new JsonResponse(['status' => 1, 'data' => ['updated' => 1, 'skipped' => []]]));
        $this->through('POST', 'api/me/talent/exit/resign', $asha, ['last_working_day' => '2027-01-31', 'exit_reason' => 'Moving'], fn (Request $r) => app(MyTalentController::class)->resign($r));

        $entries = (new AuditQuery(new AuditViewer($admin, self::ORG, 'administrator')))->page([])['entries'];
        $byType = collect($entries)->keyBy(fn ($entry) => $entry['action']['type']);

        $this->assertSame(['offboarding.resignation_submitted_by_employee', 'recruitment.applications_tags_changed', 'recruitment.offer_template_created'], $byType->keys()->sort()->values()->all());
        $this->assertSame('Recruitment', $byType['recruitment.offer_template_created']['module']['name']);
        $this->assertSame('Offboarding', $byType['offboarding.resignation_submitted_by_employee']['module']['name']);
        $this->assertSame('Offer letter template created', $byType['recruitment.offer_template_created']['action']['label']);
        $this->assertSame('Milan Baldaniya created the offer letter template Standard offer', $byType['recruitment.offer_template_created']['summary']);
        $this->assertSame('full', $byType['recruitment.offer_template_created']['data_quality']);

        // the employee finds their own resignation in "My activity" (they are the actor); an auditor can tell it from one HR recorded for them (`offboarding.case_created`)
        $mine = (new AuditQuery(new AuditViewer($asha, self::ORG, 'employee')))->page([], 'mine')['entries'];
        $this->assertSame(['offboarding.resignation_submitted_by_employee'], array_map(fn ($entry) => $entry['action']['type'], $mine));
        $this->assertSame('Asha Tester submitted their resignation', $mine[0]['summary']);
    }
}
