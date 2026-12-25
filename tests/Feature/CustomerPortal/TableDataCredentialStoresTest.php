<?php

namespace Tests\Feature\CustomerPortal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `GET /table_data` answers without a login. These pin what it must never give out: a credential store to anyone at all, and any other table that holds a
 * secret column to an anonymous caller. See AJAXController::TABLE_DATA_NEVER and TABLE_DATA_SENSITIVE_COLUMNS.
 *
 * HONEST LIMIT: the controller asks `information_schema` and `DATABASE()`, which SQLite does not have, so both are stood up here (as
 * tests/Security/DirectCallers/GroupYAjaxTest does).
 */
class TableDataCredentialStoresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);

        Schema::create('password_reset_tokens', function ($t) {
            $t->string('email');
            $t->string('token');
        });
        DB::table('password_reset_tokens')->insert(['email' => 'victim@example.test', 'token' => 'PLAINTEXT-RESET-TOKEN']);

        Schema::create('crm_portal_accounts', function ($t) {
            $t->increments('id');
            $t->string('password');
        });
        DB::table('crm_portal_accounts')->insert(['password' => 'HASH-OF-A-CUSTOMER']);

        Schema::create('candidate_links', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('token_hash');
            $t->string('label');
        });
        DB::table('candidate_links')->insert(['sub_institute_id' => 1, 'token_hash' => 'SECRET-LINK-HASH', 'label' => 'one']);

        Schema::create('widgets', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('name');
        });
        DB::table('widgets')->insert(['sub_institute_id' => 1, 'name' => 'ordinary']);

        $this->fakeInformationSchema([
            'password_reset_tokens' => ['email', 'token'],
            'crm_portal_accounts' => ['id', 'password'],
            'candidate_links' => ['id', 'sub_institute_id', 'token_hash', 'label'],
            'widgets' => ['id', 'sub_institute_id', 'name'],
        ]);
    }

    /** @param array<string, list<string>> $tables */
    private function fakeInformationSchema(array $tables): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', static fn () => 'main', 0);
        $pdo->sqliteCreateFunction('FIND_IN_SET', static fn ($needle, $list) => in_array((string) $needle, array_map('trim', explode(',', (string) $list)), true) ? 1 : 0, 2);
        $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.tables (table_schema TEXT, table_name TEXT)');
        $pdo->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT)');
        foreach ($tables as $table => $columns) {
            $pdo->exec("INSERT INTO information_schema.tables VALUES ('main', '{$table}')");
            foreach ($columns as $column) {
                $pdo->exec("INSERT INTO information_schema.columns VALUES ('main', '{$table}', '{$column}')");
            }
        }
    }

    public function test_an_anonymous_caller_gets_no_reset_token_and_no_portal_account(): void
    {
        foreach (['password_reset_tokens', 'PASSWORD_RESET_TOKENS', 'crm_portal_accounts', 'CRM_Portal_Accounts'] as $table) {
            $response = $this->getJson('/table_data?table=' . $table);
            $response->assertStatus(403);
            $this->assertStringNotContainsString('PLAINTEXT-RESET-TOKEN', $response->getContent());
            $this->assertStringNotContainsString('HASH-OF-A-CUSTOMER', $response->getContent());
        }
    }

    public function test_a_signed_in_employee_cannot_read_a_credential_store_either(): void
    {
        $this->withSession(['user_id' => 7, 'sub_institute_id' => 1])
            ->getJson('/table_data?table=password_reset_tokens')
            ->assertStatus(403);
    }

    public function test_a_table_with_a_secret_column_is_closed_to_anonymous_callers(): void
    {
        $response = $this->getJson('/table_data?table=candidate_links&sub_institute_id=1');

        $response->assertStatus(401);
        $this->assertStringNotContainsString('SECRET-LINK-HASH', $response->getContent());
    }

    public function test_a_signed_in_employee_reads_that_table_without_the_secret_column(): void
    {
        $response = $this->withSession(['user_id' => 7, 'sub_institute_id' => 1])->getJson('/table_data?table=candidate_links');

        $response->assertOk();
        $this->assertStringNotContainsString('SECRET-LINK-HASH', $response->getContent());
        $response->assertJsonPath('0.label', 'one');
    }

    public function test_an_ordinary_table_still_answers_as_before(): void
    {
        $this->getJson('/table_data?table=widgets&sub_institute_id=1')->assertOk()->assertJsonPath('0.name', 'ordinary');
    }
}
