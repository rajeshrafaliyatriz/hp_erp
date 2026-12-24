<?php

namespace Tests\Feature\Fields;

use App\Services\Fields\EntityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Task Management backlog carries the organisation's own questions. The host routes are the real ones (`POST api/task-management/backlog`, `PUT api/task-management/backlog/{id}`, behind
 * `task.permission:task.create`, which any signed-in person passes: it is not one of the privileged abilities). The tables are built by their real migrations; only the legacy `task` table the
 * list joins to is a stub, because it has no migration.
 */
final class FieldBacklogItemTest extends TestCase
{
    use BuildsFieldsWorld;

    private const SYEAR = '2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();

        // The legacy task table the backlog list joins to for "which task this became"; it has no migration.
        Schema::create('task', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('task_title')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        foreach (['2026_07_28_000000_create_task_management_project_tables', '2026_09_02_120000_create_task_management_backlog_items'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    public function test_the_registry_names_the_real_backlog_create_and_update_routes(): void
    {
        $entity = app(EntityRegistry::class)->find('task_management_backlog_items');

        $this->assertNotNull($entity);
        $this->assertSame('task_management_backlog_items', $entity->table);
        $this->assertSame('sub_institute_id', $entity->orgColumn);
        $this->assertSame('deleted_at', $entity->deletedColumn);
        $this->assertSame('task', $entity->module);
        $this->assertSame('role_set', $entity->policy['type']);
        $this->assertSame([
            ['method' => 'POST', 'uri' => 'api/task-management/backlog', 'surface' => 'create', 'id_from' => 'data.id'],
            ['method' => 'PUT', 'uri' => 'api/task-management/backlog/{id}', 'surface' => 'edit'],
        ], $entity->guard);
    }

    public function test_the_registry_covers_every_role_the_host_lets_in(): void
    {
        // The host asks only for a valid token on these two routes, so every role the platform defines may use them; the answers' rule must not be narrower for any of them.
        $entity = app(EntityRegistry::class)->find('task_management_backlog_items');

        $this->assertNotNull($entity);
        $this->assertEqualsCanonicalizing(\App\Support\RoleKey::ALL, $entity->policy['view']);
        $this->assertEqualsCanonicalizing(\App\Support\RoleKey::ALL, $entity->policy['edit']);
    }

    public function test_the_real_create_route_refuses_a_missing_required_answer_before_creating_an_item(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'task_management_backlog_items', 'label' => 'Backlog note', 'type' => 'text', 'required' => true]);
        $employee = $this->person('employee', [], self::A);

        $response = $this->postJson('/api/task-management/backlog', $this->body(), $employee['h']);

        $response->assertStatus(422);
        $this->assertSame(['This field is required.'], $response->json('errors')["custom_fields.{$field}"] ?? null);
        $this->assertSame(0, DB::table('task_management_backlog_items')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_create_and_edit_save_the_answer_with_the_item(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'task_management_backlog_items', 'label' => 'Backlog note', 'type' => 'text', 'required' => true]);
        $employee = $this->person('employee', [], self::A);

        $id = (int) $this->postJson('/api/task-management/backlog', $this->body(['custom_fields' => [(string) $field => 'Ask the finance team']]), $employee['h'])
            ->assertCreated()->json('data.id');

        $this->assertSame(self::A, (int) DB::table('task_management_backlog_items')->where('id', $id)->value('sub_institute_id'));
        $this->assertSame('Ask the finance team', $this->answer($id, $field));

        $this->putJson("/api/task-management/backlog/{$id}", $this->body([
            'title' => 'Post the offer on social media (updated)', 'custom_fields' => [(string) $field => 'Ask finance and legal'],
        ]), $employee['h'])->assertOk();

        $this->assertSame('Post the offer on social media (updated)', DB::table('task_management_backlog_items')->where('id', $id)->value('title'));
        $this->assertSame('Ask finance and legal', $this->answer($id, $field));
    }

    public function test_a_person_of_another_organisation_can_neither_write_nor_read_the_answer(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $field = $this->makeField($adminA, ['entity' => 'task_management_backlog_items', 'label' => 'Backlog note', 'type' => 'text']);
        $employeeA = $this->person('employee', [], self::A);

        $id = (int) $this->postJson('/api/task-management/backlog', $this->body(['custom_fields' => [(string) $field => 'Ask the finance team']]), $employeeA['h'])
            ->assertCreated()->json('data.id');

        $employeeB = $this->person('employee', [], self::B);
        $this->putJson("/api/task-management/backlog/{$id}", $this->body(['title' => 'Tampered', 'custom_fields' => [(string) $field => 'CROSS-ORG']]), $employeeB['h'])->assertNotFound();

        $this->assertSame('Post the offer on social media', DB::table('task_management_backlog_items')->where('id', $id)->value('title'));
        $this->assertSame('Ask the finance team', $this->answer($id, $field));

        $this->fapi('POST', "/values/task_management_backlog_items/{$id}", $employeeB, ['values' => [(string) $field => 'CROSS-ORG']])->assertNotFound();
        $this->assertSame('Ask the finance team', $this->answer($id, $field));

        $this->fapi('GET', "/values/task_management_backlog_items/{$id}", $employeeB)->assertNotFound();
        $seen = $this->fapi('GET', "/values/task_management_backlog_items?ids={$id}", $employeeB)->assertOk()->json('data');
        $this->assertStringNotContainsString('Ask the finance team', json_encode($seen));
    }

    public function test_a_caller_the_host_refuses_is_refused_as_the_host_refuses_and_nothing_is_written(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['entity' => 'task_management_backlog_items', 'label' => 'Backlog note', 'type' => 'text']);

        // No token: the host's own answer is 401 "Token is required." and the guard stays out of the way. (`makeField` left the administrator's header on the test client.)
        $this->flushHeaders();
        $response = $this->postJson('/api/task-management/backlog', $this->body(['custom_fields' => [(string) $field => 'Sneaky']]));
        $response->assertStatus(401);
        $this->assertSame('Token is required.', $response->json('message'));
        $this->assertSame(0, DB::table('task_management_backlog_items')->count());
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());

        // A person whose role the platform cannot resolve passes the host (it asks only for a token) but the answers' rule does not know them: the item is saved, the answer is not, and the reply says so.
        $id = (int) $this->postJson('/api/task-management/backlog', $this->body(['custom_fields' => [(string) $field => 'Ask finance']]), $this->person('employee', [], self::A)['h'])
            ->assertCreated()->json('data.id');
        $nobody = $this->person('', [], self::A);

        $reply = $this->putJson("/api/task-management/backlog/{$id}", $this->body(['title' => 'Renamed', 'custom_fields' => [(string) $field => 'NOBODY']]), $nobody['h'])->assertOk();

        $this->assertSame('Renamed', DB::table('task_management_backlog_items')->where('id', $id)->value('title'));
        $this->assertSame('Ask finance', $this->answer($id, $field));
        $this->assertNotEmpty($reply->json('custom_fields.error'));
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private function body(array $over = []): array
    {
        return $over + ['title' => 'Post the offer on social media', 'type' => 'ROUTINE', 'priority' => 'Medium', 'syear' => self::SYEAR];
    }

    private function answer(int $record, int $field): ?string
    {
        return DB::table('g2g_custom_field_values')->where(['record_table' => 'task_management_backlog_items', 'record_id' => $record, 'field_id' => $field])->value('value');
    }
}
