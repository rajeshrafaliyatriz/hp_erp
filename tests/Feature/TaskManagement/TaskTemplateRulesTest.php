<?php

namespace Tests\Feature\TaskManagement;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\TaskReadersWorld;
use Tests\TestCase;

/**
 * Task templates, the library the Assign Task form fills in from (Chain C2 / W9, 25 Dec 2026).
 *
 * The library belongs to the whole organisation. Anybody who may create a task saves a template; only a manager or an administrator (the roles the task middleware calls
 * privileged) deletes one: the route used to ask for the create ability on the delete too, so any member could empty the library. The list says whether the viewer may delete, which is
 * what the screen shows the delete control on. Through the real routes with real Sanctum tokens, in the world the task reader tests share.
 *
 * Ada is an administrator, Ann and Bob are employees, Rita is a reporting manager, Aud is an auditor, Olive works in another organisation.
 * Profile ids 9813 and 9814 are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class TaskTemplateRulesTest extends TestCase
{
    use TaskReadersWorld;

    private int $rita;

    private int $aud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();

        // As database/migrations/2026_08_04_140000_create_task_management_support_tables.php shapes it (the payload is a longtext on the live server).
        Schema::dropIfExists('task_management_templates');
        Schema::create('task_management_templates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->text('payload');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9813, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
            ['id' => 9814, 'name' => 'Auditor', 'role_key' => 'auditor'],
        ]);
        $this->rita = $this->person('Rita', 'Manager', 9813, $this->T);
        $this->aud = $this->person('Aud', 'Auditor', 9814, $this->T);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_management_templates');
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    private function template(string $name, int $tenant = 1, ?int $by = null, array $payload = ['v' => 1, 'title' => 'Check the stock', 'priority' => 'Urgent', 'repeat_days' => null, 'due_in_days' => 7]): int
    {
        return (int) DB::table('task_management_templates')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name, 'payload' => json_encode($payload), 'created_by' => $by ?? $this->ann,
            'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00',
        ]);
    }

    private function exists(int $id): bool
    {
        return DB::table('task_management_templates')->where('id', $id)->exists();
    }

    // ── the list ─────────────────────────────────────────────────────────────────

    public function test_the_list_is_the_organisations_own_by_name_and_says_who_may_delete(): void
    {
        $this->template('Weekly stock count');
        $this->template('Daily opening checklist');
        $theirs = $this->template('Their secret template', $this->OTHER_T, $this->olive);

        $employee = $this->api('GET', 'templates', $this->ann);

        $employee->assertOk();
        $this->assertSame(['Daily opening checklist', 'Weekly stock count'], array_column($employee->json('data.templates'), 'name'), 'ordered by name, and not another organisation\'s');
        $this->assertSame('Ann Assignee', $employee->json('data.templates.0.created_by'), 'the person who saved it, by name');
        $this->assertSame('Urgent', $employee->json('data.templates.0.payload.priority'), 'the payload is handed back as it was saved');
        $this->assertNotContains((string) $theirs, array_column($employee->json('data.templates'), 'id'));
        $this->assertFalse($employee->json('data.can_delete'), 'an employee is not offered the delete control');

        $this->assertTrue($this->api('GET', 'templates', $this->admin)->json('data.can_delete'));
        $this->assertTrue($this->api('GET', 'templates', $this->rita)->json('data.can_delete'), 'a reporting manager is privileged for tasks');
        $this->assertFalse($this->api('GET', 'templates', $this->aud)->json('data.can_delete'), 'an auditor reads and has no business in the task library');

        $other = $this->api('GET', 'templates', $this->olive);
        $this->assertSame(['Their secret template'], array_column($other->json('data.templates'), 'name'));
    }

    // ── saving ───────────────────────────────────────────────────────────────────

    public function test_any_member_saves_a_template_and_it_is_stored_as_sent(): void
    {
        $payload = ['v' => 1, 'title' => 'Check the stock', 'description' => 'Count the shelves.', 'priority' => 'Urgent', 'kra' => 'Stock', 'kpa' => 'Accuracy',
            'observation_point' => 'Photos', 'repeat_days' => 2, 'due_in_days' => 14];

        $response = $this->api('POST', 'templates', $this->ann, ['name' => 'Stock check', 'payload' => $payload]);

        $response->assertStatus(201);
        $row = DB::table('task_management_templates')->where('id', (int) $response->json('data.id'))->first();
        $this->assertSame('Stock check', $row->name);
        $this->assertSame($this->T, (int) $row->sub_institute_id, 'the organisation of the person who saved it');
        $this->assertSame($this->ann, (int) $row->created_by);
        $this->assertSame($payload, json_decode($row->payload, true), 'nothing is added to it, nothing left out');
    }

    public function test_a_template_needs_a_name_and_a_payload(): void
    {
        $this->api('POST', 'templates', $this->ann, ['payload' => ['v' => 1]])->assertStatus(422);
        $this->api('POST', 'templates', $this->ann, ['name' => 'No payload'])->assertStatus(422);
        $this->api('POST', 'templates', $this->ann, ['name' => 'Wrong payload', 'payload' => 'text'])->assertStatus(422);
        $this->assertSame(0, DB::table('task_management_templates')->count());
    }

    // ── deleting ─────────────────────────────────────────────────────────────────

    public function test_a_member_cannot_delete_a_template(): void
    {
        $mine = $this->template('Mine', 1, $this->ann);
        $theirs = $this->template('Bobs', 1, $this->bob);

        foreach ([$mine, $theirs] as $id) {
            $response = $this->api('DELETE', "templates/{$id}", $this->ann);
            $this->assertSame(403, $response->status(), 'not even their own: the library is the organisation\'s');
            $this->assertStringContainsString('managers and administrators', (string) $response->json('message'));
            $this->assertTrue($this->exists($id), 'nothing was deleted');
        }
    }

    public function test_an_administrator_and_a_reporting_manager_delete_a_template_of_their_organisation(): void
    {
        $a = $this->template('A');
        $b = $this->template('B');

        $this->api('DELETE', "templates/{$a}", $this->admin)->assertOk();
        $this->api('DELETE', "templates/{$b}", $this->rita)->assertOk();

        $this->assertFalse($this->exists($a));
        $this->assertFalse($this->exists($b));
    }

    public function test_an_auditor_cannot_delete_a_template(): void
    {
        $id = $this->template('A');

        $this->assertSame(403, $this->api('DELETE', "templates/{$id}", $this->aud)->status());
        $this->assertTrue($this->exists($id));
    }

    public function test_nobody_deletes_a_template_of_another_organisation(): void
    {
        $theirs = $this->template('Theirs', $this->OTHER_T, $this->olive);

        $this->assertSame(404, $this->api('DELETE', "templates/{$theirs}", $this->admin)->status());
        $this->assertTrue($this->exists($theirs));
    }

    public function test_a_template_that_does_not_exist_is_a_404_for_a_manager(): void
    {
        $this->assertSame(404, $this->api('DELETE', 'templates/99999', $this->admin)->status());
    }
}
