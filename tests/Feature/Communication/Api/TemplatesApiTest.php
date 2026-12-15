<?php

namespace Tests\Feature\Communication\Api;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Messages tab's API through the real routes (CONTRACT.md 9, 9a, 9b): the kinds of message, the wording of each, saving it with a problem named under its field, preview, reset and
 * the test to the person editing. In-memory database; the one door is wired to a fake driver, so nothing leaves.
 */
class TemplatesApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
        $this->useFakeDriver();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    private function editor(array $over = []): array
    {
        return $this->person('hr_manager', ['hrms' => self::ALL, 'organization' => self::ALL], self::T, $over);
    }

    public function test_the_kinds_of_message_can_be_listed_by_module_and_searched(): void
    {
        $p = $this->editor();

        $all = $this->comm('GET', '/message-types', $p)->assertOk();
        $keys = array_column($all->json('data.types'), 'key');
        $this->assertContains('hr.employee_message', $keys);
        $this->assertContains('leave.submitted', $keys);
        $this->assertArrayHasKey('types', $all->json('data'), 'a named list, never a bare array');

        $hr = $this->comm('GET', '/message-types?module=hrms', $p)->assertOk();
        $this->assertNotEmpty($hr->json('data.types'));
        foreach ($hr->json('data.types') as $type) {
            $this->assertSame('hrms', $type['module']);
        }

        $found = $this->comm('GET', '/message-types?q=' . rawurlencode('performance review'), $p)->assertOk();
        $this->assertSame(['performance.review_reminder'], array_column($found->json('data.types'), 'key'));
        $row = $found->json('data.types.0');
        $this->assertSame(['email', 'inapp'], $row['channels']);
        $this->assertSame(['email' => false, 'sms' => false, 'whatsapp' => false, 'inapp' => false], $row['customised']);
        $this->assertSame('due_date', $row['variables'][2]['key']);
    }

    public function test_a_message_shows_its_wording_per_way_of_sending(): void
    {
        $p = $this->editor();

        $r = $this->comm('GET', '/templates/hr.employee_message', $p)->assertOk();

        $this->assertSame('hr.employee_message', $r->json('data.type'));
        $this->assertSame(['email', 'inapp'], array_keys($r->json('data.channels')));
        $email = $r->json('data.channels.email');
        $this->assertSame('platform', $email['source']);
        $this->assertSame('active', $email['status']);
        $this->assertTrue($email['active']);
        $this->assertFalse($email['mandatory']);
        $this->assertStringContainsString('{payload.person_name}', $email['body']);
        $this->assertSame('person_name', $email['variables'][0]['key']);
        $this->assertArrayNotHasKey('compliance', $email, 'only text and WhatsApp carry compliance details');

        $this->assertTrue($this->comm('GET', '/templates/leave.submitted', $p)->json('data.channels.email.mandatory'));
        $this->comm('GET', '/templates/no.such.type', $p)->assertNotFound();
    }

    public function test_wording_is_saved_as_the_organisations_own_and_reset_goes_back_to_the_standard(): void
    {
        $p = $this->editor();

        $saved = $this->comm('PUT', '/templates/hr.employee_message/email', $p, ['subject' => 'News: {payload.headline}', 'body' => 'Dear {payload.person_name}, {payload.message}', 'status' => 'active'])->assertOk();

        $this->assertSame('organisation', $saved->json('data.source'));
        $this->assertSame('News: {payload.headline}', $saved->json('data.subject'));
        $row = DB::table('g2g_comm_template')->first();
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame('hr.employee_message', $row->type_key);
        $this->assertSame('organisation', $this->comm('GET', '/templates/hr.employee_message', $p)->json('data.channels.email.source'));
        $this->assertTrue(collect($this->comm('GET', '/message-types?module=hrms', $p)->json('data.types'))->firstWhere('key', 'hr.employee_message')['customised']['email']);

        $this->assertTrue($this->comm('DELETE', '/templates/hr.employee_message/email', $p)->assertOk()->json('data.reset'));
        $this->assertSame(0, DB::table('g2g_comm_template')->count());
        $this->assertSame('platform', $this->comm('GET', '/templates/hr.employee_message', $p)->json('data.channels.email.source'));
    }

    public function test_a_problem_with_the_wording_comes_back_under_the_field_it_is_about(): void
    {
        $p = $this->editor();

        $r = $this->comm('PUT', '/templates/hr.employee_message/email', $p, ['subject' => 'About {payload.zzz}', 'body' => 'Hello {payload.foo}', 'status' => 'active'])->assertStatus(422);

        $this->assertStringContainsString('zzz', $r->json('errors.subject.0'));
        $this->assertStringContainsString('foo', $r->json('errors.body.0'));
        $this->assertArrayNotHasKey('fields.body', $r->json('errors'));

        $empty = $this->comm('PUT', '/templates/hr.employee_message/email', $p, ['subject' => '', 'body' => '', 'status' => 'active'])->assertStatus(422);
        $this->assertArrayHasKey('body', $empty->json('errors'));
        $this->assertArrayHasKey('subject', $empty->json('errors'));

        $code = $this->comm('PUT', '/templates/hr.employee_message/email', $p, ['subject' => 'x', 'body' => '<?php echo 1; ?> {{ 1 }}', 'status' => 'active'])->assertStatus(422);
        $this->assertArrayHasKey('body', $code->json('errors'), 'stored text is never run as code');

        $this->assertArrayHasKey('channel', $this->comm('PUT', '/templates/hr.employee_message/sms', $p, ['body' => 'Hi'])->assertStatus(422)->json('errors'));
        $this->assertSame(0, DB::table('g2g_comm_template')->count(), 'nothing invalid was saved');
    }

    public function test_a_message_people_cannot_switch_off_cannot_be_switched_off_here_either(): void
    {
        $p = $this->editor();

        $r = $this->comm('PUT', '/templates/leave.submitted/inapp', $p, ['subject' => 'A leave request', 'body' => 'Please look at {payload.title}.', 'status' => 'inactive'])->assertStatus(409);

        $this->assertSame('People cannot switch this off.', $r->json('message'));
        $this->assertSame(0, DB::table('g2g_comm_template')->count());

        $this->comm('PUT', '/templates/leave.submitted/inapp', $p, ['subject' => 'A leave request', 'body' => 'Please look at {payload.title}.', 'status' => 'active'])->assertOk();
        $this->assertSame(1, DB::table('g2g_comm_template')->count());
    }

    public function test_preview_uses_the_sample_values_and_warns_about_a_blank_or_an_unknown_one(): void
    {
        $p = $this->editor();

        $ok = $this->comm('POST', '/templates/hr.employee_message/email/preview', $p, ['subject' => '{payload.headline}', 'body' => 'Hello {payload.person_name}: {payload.message}'])->assertOk();
        $this->assertSame('Welcome to the team', $ok->json('data.subject'));
        $this->assertSame('Hello Asha Rao: Your laptop is ready for collection.', $ok->json('data.body'));
        $this->assertSame([], $ok->json('data.warnings'));

        $values = $this->comm('POST', '/templates/hr.employee_message/email/preview', $p, ['subject' => 'Hi', 'body' => 'Hello {payload.person_name}', 'values' => ['person_name' => '']])->assertOk();
        $this->assertSame('Hello —', $values->json('data.body'), 'a blank shows as a dash, like a send would');
        $this->assertStringContainsString('person_name is missing', $values->json('data.warnings.0'));

        $unknown = $this->comm('POST', '/templates/hr.employee_message/email/preview', $p, ['subject' => 'Hi', 'body' => 'Hello {payload.nope}'])->assertOk();
        $this->assertStringContainsString('nope', $unknown->json('data.warnings.0'));

        $this->assertArrayHasKey('body', $this->comm('POST', '/templates/hr.employee_message/email/preview', $p, ['body' => ''])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('channel', $this->comm('POST', '/templates/hr.employee_message/sms/preview', $p, ['body' => 'Hi'])->assertStatus(422)->json('errors'));
        $this->comm('POST', '/templates/no.such/email/preview', $p, ['body' => 'Hi'])->assertNotFound();
    }

    public function test_a_test_goes_to_the_person_editing_through_the_one_door_and_in_watch_only_mode_leaves_nothing(): void
    {
        $p = $this->editor(['email' => 'asha@example.test']);
        $this->mailbox(self::T);
        $saved = $this->comm('GET', '/templates/hr.employee_message', $p)->json('data.channels.email');

        $r = $this->comm('POST', '/templates/hr.employee_message/email/test', $p, ['subject' => $saved['subject'], 'body' => $saved['body']])->assertOk();

        $this->assertSame('email', $r->json('data.result.channel'));
        $this->assertSame('not_sent', $r->json('data.result.state'), 'this organisation only watches: the message is recorded and held back');
        $this->assertNotNull($r->json('data.result.message_id'));
        $this->assertSame([], $this->sent, 'nothing reached a driver');
        $ledger = DB::table('g2g_comm_message')->where('channel', 'email')->first();
        $this->assertSame($p['id'], (int) $ledger->recipient_user_id, 'the target is the caller, always');

        // two tests are two messages: the reference is new every time
        $this->comm('POST', '/templates/hr.employee_message/email/test', $p, ['subject' => $saved['subject'], 'body' => $saved['body']])->assertOk();
        $this->assertSame(2, DB::table('g2g_comm_message')->where('channel', 'email')->count());
    }

    public function test_a_draft_that_is_not_saved_is_not_tested_as_if_it_were(): void
    {
        $p = $this->editor(['email' => 'asha@example.test']);
        $this->mailbox(self::T);

        $r = $this->comm('POST', '/templates/hr.employee_message/email/test', $p, ['subject' => 'Something I just typed', 'body' => 'A draft'])->assertStatus(422);

        $this->assertStringContainsString('Save your changes first', $r->json('message'));
        $this->assertSame(0, DB::table('g2g_comm_message')->count());
    }
}
