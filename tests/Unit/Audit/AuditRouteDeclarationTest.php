<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * A MODULE DECLARES ITS CHANGE ROUTES; THE FLOOR WRITES THE RICH EVENT.
 *
 * The floor says only THAT something changed. A declared route (RouteDeclarations) also gets the record's name and its tracked fields before and after, read from the database by
 * the floor, with no change to the controller. These tests pin what must hold: the values are the real ones, a create/update/delete each read the right image, another
 * organisation's record is never read, a secret column never enters the log, and a route nobody declared (or a declaration that is wrong) falls back to the generic line.
 */
class AuditRouteDeclarationTest extends TestCase
{
    use CreatesEventStore;

    private const ACTION = 'App\\Http\\Controllers\\Api\\Demo\\ItemController@';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEventStoreTable();
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        Schema::create('demo_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->string('status')->default('open');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('api_secret')->nullable();
        });
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluser')->insert([
            ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
            ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
            ['id' => 88, 'first_name' => 'Esha', 'last_name' => 'Shah', 'user_name' => 'esha', 'sub_institute_id' => 1],
        ]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        AuditCatalogue::register([
            'demo.item_updated' => [
                'module' => 'task', 'sub_module' => 'Demo items', 'tier' => 'business', 'label' => 'Item changed', 'subject' => 'demo_item',
                'summary' => '{actor} changed the item {subject}',
                'fields' => [
                    'title' => ['label' => 'Title'],
                    'status' => ['label' => 'Status', 'type' => 'status', 'map' => ['open' => 'Open', 'done' => 'Done']],
                    'owner_id' => ['label' => 'Owner', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
                    'api_secret' => ['label' => 'Key'],
                ],
            ],
            'demo.item_created' => [
                'module' => 'task', 'sub_module' => 'Demo items', 'tier' => 'business', 'label' => 'Item created', 'subject' => 'demo_item',
                'summary' => '{actor} created the item {subject}',
                'fields' => ['title' => ['label' => 'Title'], 'status' => ['label' => 'Status']],
            ],
            'demo.item_deleted' => [
                'module' => 'task', 'sub_module' => 'Demo items', 'tier' => 'business', 'label' => 'Item deleted', 'subject' => 'demo_item', 'changes' => false,
                'summary' => '{actor} deleted the item {subject}',
            ],
        ]);

        RouteDeclarations::register([
            'PUT api/demo/items/{id}' => ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title']],
            'DELETE api/demo/items/{id}' => ['type' => 'demo.item_deleted', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title']],
            'POST api/demo/projects/{project}/items' => ['type' => 'demo.item_created', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'create' => true],
            'Api\\Demo\\ItemController@checkStatus' => ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title']],
            'PUT api/demo/not-in-catalogue/{id}' => ['type' => 'demo.never_defined', 'table' => 'demo_items', 'tenant' => 'sub_institute_id'],
        ]);
    }

    private function request(string $method, string $uri, string $pattern, string $action = self::ACTION . 'update'): Request
    {
        $request = Request::create('/' . $uri, $method);
        $request->headers->set('Authorization', 'Bearer 1|secret');
        $route = new Route($method, $pattern, ['uses' => $action, 'controller' => $action]);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        return $request;
    }

    private function identity(int $tenant = 1): array
    {
        return ['user_id' => 145, 'sub_institute_id' => $tenant];
    }

    private function item(array $row = []): int
    {
        return (int) DB::table('demo_items')->insertGetId($row + ['sub_institute_id' => 1, 'title' => 'Fix login', 'status' => 'open', 'owner_id' => 77, 'api_secret' => 'old-key']);
    }

    private function event(): object
    {
        return DB::table('g2g_event')->orderByDesc('id')->first();
    }

    /** @return array<string,object> the change rows of an event keyed by field */
    private function changes(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->get()->keyBy('field_key')->all();
    }

    public function test_an_update_records_the_real_before_and_after_in_words(): void
    {
        $id = $this->item();
        $request = $this->request('PUT', "api/demo/items/{$id}", 'api/demo/items/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        // ... the controller runs and changes the row:
        DB::table('demo_items')->where('id', $id)->update(['status' => 'done', 'owner_id' => 88, 'title' => 'Fix login page']);
        $eventId = ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertNotNull($eventId);
        $e = $this->event();
        $this->assertSame('demo.item_updated', $e->type);
        $this->assertSame('task', $e->module, 'the module of the catalogue entry');
        $this->assertSame('Fix login page', $e->subject_label, 'the record is named by its label column, as it is AFTER the change');
        $this->assertSame('full', $e->data_quality, 'real values: not the floor\'s "partial"');
        $this->assertSame($id, (int) $e->entity_id);
        $this->assertStringContainsString('Milan Baldaniya changed the item Fix login page', $e->summary);

        $c = $this->changes((int) $e->id);
        $this->assertSame(['Fix login', 'Fix login page'], [$c['title']->old_display, $c['title']->new_display]);
        $this->assertSame(['Open', 'Done'], [$c['status']->old_display, $c['status']->new_display], 'a code becomes the word a person knows');
        $this->assertSame(['Asha Patel', 'Esha Shah'], [$c['owner_id']->old_display, $c['owner_id']->new_display], 'an id becomes a name');
        $this->assertSame('assignment', $c['owner_id']->change_kind);
    }

    public function test_a_secret_column_never_enters_the_log_even_when_a_module_tracks_it(): void
    {
        $id = $this->item();
        $request = $this->request('PUT', "api/demo/items/{$id}", 'api/demo/items/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['api_secret' => 'brand-new-key-123']);
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $c = $this->changes((int) $this->event()->id);
        $this->assertSame('never_store', $c['api_secret']->classification);
        $this->assertNull($c['api_secret']->old_raw);
        $this->assertNull($c['api_secret']->new_raw);
        $this->assertNull($c['api_secret']->new_display);
        $this->assertStringNotContainsString('brand-new-key-123', json_encode(DB::table('g2g_event')->get()) . json_encode(DB::table('g2g_audit_change')->get()));
    }

    public function test_a_delete_names_the_record_that_is_gone_and_keeps_no_field_list(): void
    {
        $id = $this->item(['title' => 'Old report']);
        $request = $this->request('DELETE', "api/demo/items/{$id}", 'api/demo/items/{id}', self::ACTION . 'destroy');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->delete();
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $e = $this->event();
        $this->assertSame('demo.item_deleted', $e->type);
        $this->assertSame('Old report', $e->subject_label, 'the row is gone after the request: its name was read BEFORE it');
        $this->assertStringContainsString('deleted the item Old report', $e->summary);
        $this->assertSame([], $this->changes((int) $e->id));
        $this->assertSame('full', $e->data_quality, 'a delete has no before/after by nature: stated, not partial');
    }

    public function test_a_create_uses_the_id_the_application_answered_with_not_an_id_in_the_path(): void
    {
        $request = $this->request('POST', 'api/demo/projects/9/items', 'api/demo/projects/{project}/items', self::ACTION . 'store');

        ChangeFloor::beforeRequest($request, $this->identity()); // a create has no record to read yet
        $this->assertNull($request->attributes->get('audit.floor.before'));
        $newId = $this->item(['title' => 'Brand new', 'status' => 'open']);
        ChangeFloor::afterResponse($request, new Response(json_encode(['data' => ['id' => $newId]]), 201), $this->identity());

        $e = $this->event();
        $this->assertSame('demo.item_created', $e->type);
        $this->assertSame($newId, (int) $e->entity_id, 'the item, not the project 9 of the path');
        $this->assertSame('Brand new', $e->subject_label);
        $c = $this->changes((int) $e->id);
        $this->assertSame('added', $c['title']->change_kind);
        $this->assertSame('Brand new', $c['title']->new_display);
    }

    public function test_another_organisations_record_is_never_read_into_this_ones_log(): void
    {
        $foreign = $this->item(['sub_institute_id' => 2, 'title' => 'Other org secret plan', 'api_secret' => 'theirs']);
        $request = $this->request('PUT', "api/demo/items/{$foreign}", 'api/demo/items/{id}');

        ChangeFloor::beforeRequest($request, $this->identity(1));
        $this->assertSame(['id' => $foreign, 'image' => null], $request->attributes->get('audit.floor.before'), 'looked up inside organisation 1 only: nothing found');
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity(1));

        $e = $this->event();
        $dump = json_encode(DB::table('g2g_event')->get()) . json_encode(DB::table('g2g_audit_change')->get());
        $this->assertSame(1, (int) $e->sub_institute_id);
        $this->assertNull($e->subject_label);
        $this->assertStringNotContainsString('Other org secret plan', $dump);
        $this->assertStringNotContainsString('theirs', $dump);
        $this->assertSame([], $this->changes((int) $e->id));
    }

    public function test_a_post_that_acts_on_an_existing_record_is_read_first_and_a_request_that_changed_nothing_leaves_no_event(): void
    {
        RouteDeclarations::register(['POST api/demo/items/{id}/status' => ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title']]]);
        $id = $this->item(['status' => 'done']);

        // The status button is pressed with the value the record already has: nothing is saved, so nothing is recorded (neither a rich event nor the generic line).
        $request = $this->request('POST', "api/demo/items/{$id}/status", 'api/demo/items/{id}/status', self::ACTION . 'setStatus');
        ChangeFloor::beforeRequest($request, $this->identity());
        $this->assertSame($id, $request->attributes->get('audit.floor.before')['id'], 'a POST on an existing record is read before the controller runs');
        $this->assertNull(ChangeFloor::afterResponse($request, new Response('', 200), $this->identity()));
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no tracked field differs: no event');

        // The same button with a different value is a real change and is recorded with both values.
        $request = $this->request('POST', "api/demo/items/{$id}/status", 'api/demo/items/{id}/status', self::ACTION . 'setStatus');
        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['status' => 'open']);
        $this->assertNotNull(ChangeFloor::afterResponse($request, new Response('', 200), $this->identity()));
        $c = $this->changes((int) $this->event()->id);
        $this->assertSame(['Done', 'Open'], [$c['status']->old_display, $c['status']->new_display]);
        $this->assertSame(1, DB::table('g2g_event')->count());
    }

    private function declareConfidential(): void
    {
        RouteDeclarations::register([
            'PUT api/demo/secret/{id}' => ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'confidential' => ['column' => 'status', 'values' => ['private']]],
            'DELETE api/demo/secret/{id}' => ['type' => 'demo.item_deleted', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'confidential' => ['column' => 'status', 'values' => ['private']]],
        ]);
    }

    public function test_a_confidential_record_is_recorded_without_its_name_or_its_values(): void
    {
        $this->declareConfidential();
        $id = $this->item(['title' => 'Salary review plan for Asha', 'status' => 'private', 'owner_id' => 77]);
        $request = $this->request('PUT', "api/demo/secret/{$id}", 'api/demo/secret/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['title' => 'Salary review plan for Asha (final)', 'owner_id' => 88]);
        $this->assertNotNull(ChangeFloor::afterResponse($request, new Response('', 200), $this->identity()), 'the action is still recorded: who, what kind of record, when');

        $e = $this->event();
        $dump = json_encode(DB::table('g2g_event')->get()) . json_encode(DB::table('g2g_audit_change')->get());

        $this->assertSame('demo.item_updated', $e->type);
        $this->assertStringNotContainsString('Salary review', $dump, 'the name of a private record is nowhere in the log');
        $this->assertStringNotContainsString('Esha Shah', $dump);
        $this->assertSame([], $this->changes((int) $e->id), 'no before/after rows for a private record');
        $this->assertSame('(private: details withheld)', $e->subject_label);
        $this->assertSame($id, (int) $e->entity_id, 'the record id stays, so the person who owns it can still find the entry');
        $this->assertSame('partial', $e->data_quality, 'said plainly: details were not recorded');
    }

    public function test_a_record_that_was_private_and_is_made_public_still_does_not_reveal_what_it_said(): void
    {
        $this->declareConfidential();
        $id = $this->item(['title' => 'Draft restructuring note', 'status' => 'private']);
        $request = $this->request('PUT', "api/demo/secret/{$id}", 'api/demo/secret/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['status' => 'open']);
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertStringNotContainsString('restructuring', json_encode(DB::table('g2g_event')->get()) . json_encode(DB::table('g2g_audit_change')->get()), 'the BEFORE image counts too');
    }

    public function test_a_delete_of_a_confidential_record_is_recorded_without_its_name(): void
    {
        $this->declareConfidential();
        $id = $this->item(['title' => 'Whistleblower follow-up', 'status' => 'private']);
        $request = $this->request('DELETE', "api/demo/secret/{$id}", 'api/demo/secret/{id}', self::ACTION . 'destroy');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->delete();
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertNotNull($this->event());
        $this->assertStringNotContainsString('Whistleblower', json_encode(DB::table('g2g_event')->get()));
    }

    public function test_an_ordinary_record_beside_a_confidential_rule_is_recorded_in_full(): void
    {
        $this->declareConfidential();
        $id = $this->item(['title' => 'Team lunch plan', 'status' => 'open']);
        $request = $this->request('PUT', "api/demo/secret/{$id}", 'api/demo/secret/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['title' => 'Team lunch plan v2']);
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertSame('Team lunch plan v2', $this->event()->subject_label);
        $this->assertSame('full', $this->event()->data_quality);
    }

    public function test_the_application_saying_nothing_happened_leaves_no_event(): void
    {
        $id = $this->item();
        RouteDeclarations::register(['POST api/demo/replay' => ['type' => 'demo.item_created', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title'], 'create' => true]]);

        // an idempotent create answered from its first run
        $request = $this->request('POST', 'api/demo/replay', 'api/demo/replay', self::ACTION . 'store');
        ChangeFloor::beforeRequest($request, $this->identity());
        $this->assertNull(ChangeFloor::afterResponse($request, new Response(json_encode(['data' => ['id' => $id, 'replayed' => true]]), 200), $this->identity()));

        // a delete of something that was not there
        $request = $this->request('DELETE', "api/demo/items/{$id}", 'api/demo/items/{id}', self::ACTION . 'destroy');
        ChangeFloor::beforeRequest($request, $this->identity());
        $this->assertNull(ChangeFloor::afterResponse($request, new Response(json_encode(['status' => 1, 'data' => ['removed' => 0]]), 200), $this->identity()));

        $this->assertSame(0, DB::table('g2g_event')->count(), 'no action, no event');

        // the same delete that DID remove something is recorded
        $request = $this->request('DELETE', "api/demo/items/{$id}", 'api/demo/items/{id}', self::ACTION . 'destroy');
        ChangeFloor::beforeRequest($request, $this->identity());
        $this->assertNotNull(ChangeFloor::afterResponse($request, new Response(json_encode(['status' => 1, 'data' => ['removed' => 1]]), 200), $this->identity()));
    }

    public function test_every_confidential_rule_that_ships_names_a_column_the_floor_reads(): void
    {
        RouteDeclarations::flush();
        $missing = [];

        foreach (RouteDeclarations::all() as $key => $declaration) {
            if (isset($declaration['confidential']) && (empty($declaration['confidential']['column']) || empty($declaration['confidential']['values']) || empty($declaration['table']))) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, 'a confidential rule needs a table, a column and the values that make a record private');
    }

    public function test_a_record_with_no_title_is_named_by_the_person_it_is_about(): void
    {
        $declaration = ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => [], 'label_ref' => ['owner_id' => 'user']];
        $this->assertSame([], RouteDeclarations::problems('PUT api/demo/items/{id}', $declaration));

        $id = $this->item(['owner_id' => 88]);
        $image = RouteDeclarations::read($declaration, 1, $id);

        $this->assertArrayHasKey('owner_id', $image, 'the label column is read even though no field lists it twice');
        $this->assertSame('Esha Shah', RouteDeclarations::labelOf($declaration, $image, 1));
        $this->assertNull(RouteDeclarations::labelOf($declaration, ['owner_id' => null], 1), 'no person, no name: the sentence must not invent one');
        $this->assertSame('Fix login', RouteDeclarations::labelOf(['label' => ['title'], 'label_ref' => ['owner_id' => 'user']], ['title' => 'Fix login', 'owner_id' => 88], 1), 'a title wins over a person');
    }

    public function test_a_route_nobody_declared_gets_the_generic_floor_line(): void
    {
        $request = $this->request('PUT', 'api/demo/other/5', 'api/demo/other/{id}', 'App\\Http\\Controllers\\Api\\Demo\\OtherController@update');

        ChangeFloor::beforeRequest($request, $this->identity());
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $e = $this->event();
        $this->assertSame('http.change', $e->type);
        $this->assertSame('partial', $e->data_quality);
    }

    public function test_a_declaration_whose_type_is_missing_falls_back_to_the_generic_line(): void
    {
        $id = $this->item();
        $request = $this->request('PUT', "api/demo/not-in-catalogue/{$id}", 'api/demo/not-in-catalogue/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertSame('http.change', $this->event()->type, 'a wrong declaration costs detail, never the trace');
    }

    public function test_a_controller_that_wrote_its_own_event_is_not_recorded_twice(): void
    {
        $id = $this->item();
        $request = $this->request('PUT', "api/demo/items/{$id}", 'api/demo/items/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        AuditContext::markRecorded(); // the controller's own Audit::event()
        $this->assertNull(ChangeFloor::afterResponse($request, new Response('', 200), $this->identity()));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_failed_request_records_nothing(): void
    {
        $id = $this->item();
        $request = $this->request('PUT', "api/demo/items/{$id}", 'api/demo/items/{id}');

        ChangeFloor::beforeRequest($request, $this->identity());
        $this->assertNull(ChangeFloor::afterResponse($request, new Response('', 422), $this->identity()));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_controller_can_hand_the_floor_facts_only_it_knows_but_never_over_the_floors_own(): void
    {
        $id = $this->item();
        $request = $this->request('DELETE', "api/demo/items/{$id}", 'api/demo/items/{id}', self::ACTION . 'destroy');

        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->delete();
        // The counts of a delete; a fact called `path` or `method` (the floor's own), a nested value and an unnamed one are not taken.
        $request->attributes->set('audit.floor.with', ['kept' => 3, 'removed' => 12, 'path' => 'forged', 'method' => 'forged', 'nested' => ['a' => 1], 7 => 'unnamed']);
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $payload = json_decode((string) $this->event()->payload, true);
        $with = $payload['with'] ?? $payload;
        $this->assertSame(3, $with['kept']);
        $this->assertSame(12, $with['removed']);
        $this->assertSame('api/demo/items/{id}', $with['path'], 'the floor\'s own fact is not replaced');
        $this->assertSame('DELETE', $with['method']);
        $this->assertArrayNotHasKey('nested', $with);
        $this->assertArrayNotHasKey(7, $with);
    }

    public function test_the_permanent_project_delete_is_declared_names_the_project_and_carries_the_counts(): void
    {
        Schema::create('task_management_projects', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        $id = (int) DB::table('task_management_projects')->insertGetId(['sub_institute_id' => 1, 'name' => 'Rollout plan']);
        $action = 'App\\Http\\Controllers\\Api\\TaskManagement\\ProjectController@destroy';

        // The declaration and the catalogue entry are the ones that ship.
        $declared = RouteDeclarations::find('DELETE', 'api/task-management/projects/{id}', $action);
        $this->assertNotNull($declared, 'DELETE api/task-management/projects/{id} is declared');
        $this->assertSame('task.project_deleted', $declared['type']);
        $this->assertSame([], RouteDeclarations::problems('DELETE api/task-management/projects/{id}', $declared));
        $this->assertSame('task', AuditCatalogue::definition('task.project_deleted')['module']);

        $request = $this->request('DELETE', "api/task-management/projects/{$id}", 'api/task-management/projects/{id}', $action);
        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('task_management_projects')->where('id', $id)->delete();
        $request->attributes->set('audit.floor.with', ['tasks_kept' => 4, 'records_deleted' => 21]);
        $eventId = ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertNotNull($eventId);
        $e = $this->event();
        $this->assertSame('task.project_deleted', $e->type);
        $this->assertSame('task', $e->module);
        $this->assertSame('Rollout plan', $e->subject_label, 'the project is gone after the request: its name was read BEFORE it');
        $this->assertSame($id, (int) $e->entity_id);
        $this->assertStringContainsString('Milan Baldaniya permanently deleted the project Rollout plan (4 tasks kept without a project, 21 related records deleted)', $e->summary);
        $this->assertSame([], $this->changes((int) $e->id), 'a delete has no field list');
        $this->assertSame(1, DB::table('g2g_event')->count(), 'one event');
        Schema::drop('task_management_projects');
    }

    public function test_the_action_key_also_finds_a_declaration_and_the_declared_name_beats_a_read_looking_action(): void
    {
        $id = $this->item();
        // `checkStatus` starts with a read verb, so the name-based guess calls it a read: the floor would stay silent for an UNdeclared route of that name.
        $action = self::ACTION . 'checkStatus';
        $this->assertTrue(ChangeFloor::readsOnly($action), 'the premise: by its name alone this action is a read');
        $this->assertNotNull(RouteDeclarations::find('PATCH', 'api/demo/items/{id}/status', $action), 'found by the controller action key (no App\\Http\\Controllers prefix)');

        $request = $this->request('PATCH', "api/demo/items/{$id}/status", 'api/demo/items/{id}/status', $action);
        ChangeFloor::beforeRequest($request, $this->identity());
        DB::table('demo_items')->where('id', $id)->update(['status' => 'done']);
        ChangeFloor::afterResponse($request, new Response('', 200), $this->identity());

        $this->assertSame('demo.item_updated', $this->event()->type, 'a declaration is an explicit statement that the route changes data');
    }

    public function test_a_declaration_with_no_tenant_column_is_refused_by_the_checker(): void
    {
        $bad = ['type' => 'demo.item_updated', 'table' => 'demo_items', 'label' => ['title']];

        $this->assertSame([], RouteDeclarations::problems('PUT api/demo/items/{id}', ['type' => 'demo.item_updated', 'table' => 'demo_items', 'tenant' => 'sub_institute_id', 'label' => ['title']]));
        $this->assertNotEmpty(RouteDeclarations::problems('PUT api/demo/items/{id}', $bad));
        $this->assertNull(RouteDeclarations::read($bad, 1, 1), 'and reading refuses it too: no values without an organisation column');
        $this->assertNotEmpty(RouteDeclarations::problems('PUT api/x/{id}', ['type' => 'demo.nothing', 'table' => 'demo_items', 'tenant' => 'sub_institute_id']));
        $this->assertNotEmpty(RouteDeclarations::problems('PUT api/x/{id}', ['type' => 'demo.item_updated', 'table' => 'demo items; drop', 'tenant' => 'sub_institute_id']));
        $this->assertNotEmpty(RouteDeclarations::problems('Bad', ['type' => 'demo.item_deleted']));
    }

    public function test_a_catalogue_field_with_a_word_map_has_the_type_that_applies_it(): void
    {
        AuditCatalogue::flush();
        $ignored = [];

        foreach (AuditCatalogue::all() as $type => $definition) {
            foreach ((array) ($definition['fields'] ?? []) as $field => $meta) {
                if (isset($meta['map']) && ($meta['type'] ?? null) !== 'status') {
                    $ignored[] = "{$type}.{$field}";
                }
            }
        }

        // LabelRegistry::display applies `map` only for `type => 'status'`: on any other type the person would read the raw code ("NEW") instead of the word ("New").
        $this->assertSame([], $ignored);
    }

    public function test_every_declaration_that_ships_with_the_application_is_well_formed(): void
    {
        RouteDeclarations::flush();
        AuditCatalogue::flush();
        $problems = [];

        foreach (RouteDeclarations::all() as $key => $declaration) {
            $problems = array_merge($problems, RouteDeclarations::problems($key, $declaration));
        }

        $this->assertSame([], $problems);
    }

    public function test_every_declared_key_is_a_real_route_so_a_typo_cannot_silently_fall_back_to_the_generic_line(): void
    {
        RouteDeclarations::flush();
        $real = [];

        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $real[ltrim((string) $route->uri(), '/')][] = $route->methods();
            $real[\Illuminate\Support\Str::after((string) $route->getActionName(), 'App\\Http\\Controllers\\')][] = $route->methods();
        }

        $missing = [];

        foreach (array_keys(RouteDeclarations::all()) as $key) {
            $found = str_contains($key, ' ')
                ? in_array(explode(' ', $key, 2)[0], array_merge(...($real[ltrim(explode(' ', $key, 2)[1], '/')] ?? [[]])), true)
                : isset($real[$key]);

            if (! $found) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing, 'declared, but no such route: the floor would write the generic line for it');
    }

    public function test_a_declared_route_is_never_one_the_floor_skips_by_path(): void
    {
        RouteDeclarations::flush();
        $skipped = [];

        foreach (array_keys(RouteDeclarations::all()) as $key) {
            if (str_contains($key, ' ') && ChangeFloor::skippedPath(ltrim(explode(' ', $key, 2)[1], '/'))) {
                $skipped[] = $key;
            }
        }

        $this->assertSame([], $skipped, 'a declared route under a skipped path (sign-in, token, search, export...) would be silently dropped');
    }
}
