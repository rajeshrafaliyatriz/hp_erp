<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\MailGate;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * COM-008 (High): POST /api/newsletter/send needed only a valid token, so any signed-in user (an Employee profile included) could mail any list of addresses from the
 * platform's own account. Now only an administrator or HR may call it, one call mails at most 50 addresses, and each address is checked.
 *
 * Mail and the queue are faked in every test, so nothing can leave. The platform-wide mail switch (the `MailGate`) is NOT touched: whether it is open on the machine
 * running the tests is not known here, so a caller who passes the role check is shown to get either the gate's own 503 or a 200 and never a 403.
 */
class ComFixNewsletterRoleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RoleKey::flushCache();
        Mail::fake();
        Queue::fake();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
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
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 3, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            ['id' => 4, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
        ]);
        DB::table('tbluser')->insert([
            ['id' => 1, 'user_name' => 'admin', 'first_name' => 'Admin', 'sub_institute_id' => 5, 'user_profile_id' => 1],
            ['id' => 2, 'user_name' => 'employee', 'first_name' => 'Employee', 'sub_institute_id' => 5, 'user_profile_id' => 2],
            ['id' => 3, 'user_name' => 'hr', 'first_name' => 'Hr', 'sub_institute_id' => 5, 'user_profile_id' => 3],
            ['id' => 4, 'user_name' => 'manager', 'first_name' => 'Manager', 'sub_institute_id' => 5, 'user_profile_id' => 4],
        ]);
    }

    /** @param  list<string>  $emails */
    private function send(?int $userId, array $emails, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $headers = $userId === null ? [] : ['Authorization' => 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken];

        return $this->postJson('/api/newsletter/send', $extra + [
            'test_mode' => false, 'emails' => $emails, 'test_emails' => [], 'body' => "Subject: Hello\nA short note.", 'subject_override' => 'Hello',
            'send_immediately' => true, 'scheduled_time' => null, 'cta_link' => 'https://example.test/read', 'cta_text' => 'Read it',
        ], $headers);
    }

    /** @return list<string> */
    private function addresses(int $count): array
    {
        return array_map(fn (int $i) => "reader{$i}@example.test", range(1, $count));
    }

    public function test_a_signed_in_employee_or_manager_is_refused_and_nothing_is_mailed_or_queued(): void
    {
        $this->send(null, ['a@example.test'])->assertStatus(401);

        foreach ([2, 4] as $userId) {   // an Employee profile and a Reporting Manager profile
            $response = $this->send($userId, ['a@example.test', 'b@example.test']);

            $response->assertStatus(403);
            $this->assertNotSame('', (string) $response->json('message'), 'the refusal says why, in a sentence');
        }

        // the scheduled path as well: a refused caller must not leave a queued job behind
        $this->send(2, ['a@example.test'], ['send_immediately' => false, 'scheduled_time' => '2030-01-01 09:00:00'])->assertStatus(403);

        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_an_administrator_and_an_hr_manager_pass_the_role_check_and_then_meet_the_existing_mail_gate(): void
    {
        foreach ([1, 3] as $userId) {
            $response = $this->send($userId, ['a@example.test', 'b@example.test']);

            $this->assertContains($response->status(), [200, 503], "user {$userId} must be past the role check (got {$response->status()})");
            if ($response->status() === 503) {
                $this->assertSame(MailGate::reason(), $response->json('message'), 'the platform-wide mail switch still answers for itself');
                Mail::assertNothingOutgoing();
            }
        }
    }

    public function test_one_call_is_capped_at_fifty_addresses_and_each_address_is_checked(): void
    {
        // 51 is refused whichever list the call uses
        $this->send(1, $this->addresses(51))->assertStatus(422)->assertJsonPath('status', 0);
        $this->send(1, [], ['test_mode' => true, 'test_emails' => $this->addresses(51)])->assertStatus(422);

        // an address that is not an address stops the whole call, and the answer names it
        $bad = $this->send(1, ['good@example.test', 'not-an-address', 'padded@example.test ']);
        $bad->assertStatus(422);
        $this->assertStringContainsString('not-an-address', (string) $bad->json('message'));

        Mail::assertNothingOutgoing();   // none of the refused calls mailed anybody
        Queue::assertNothingPushed();

        // exactly fifty is allowed: it gets past the checks (the mail gate then answers, or the mail goes to the fake)
        $this->assertContains($this->send(1, $this->addresses(50))->status(), [200, 503]);
    }
}
