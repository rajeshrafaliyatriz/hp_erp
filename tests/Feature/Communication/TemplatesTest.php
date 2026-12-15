<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Registry\TypeDef;
use App\Domain\Communication\Store\TemplateInvalid;
use App\Domain\Communication\Store\Templates;
use App\Services\Notifications\NotificationComposer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An organisation's own wording of a message (`g2g_comm_template`, CONTRACT.md section 3): save, read back, refuse what must be refused, reset to the platform default, and the
 * rule that an inactive override silences the event notice. Feature test on in-memory sqlite; every name and address is a fake.
 *
 * It does NOT prove: the screens, the API (neither exists yet), or the platform default of the 24 existing events (their table is not created here).
 */
class TemplatesTest extends TestCase
{
    private const T = 6601;

    protected function setUp(): void
    {
        parent::setUp();

        (require base_path('database/migrations/2027_01_14_100100_create_g2g_comm_config_tables.php'))->up();
        DB::table('g2g_comm_template')->delete();
    }

    private function type(): TypeDef
    {
        return MessageTypes::find('hr.employee_message');
    }

    /** A made-up type that may use WhatsApp: no registered type does yet. */
    private function whatsappType(): TypeDef
    {
        $v = fn (string $k) => ['key' => $k, 'label' => $k, 'example' => 'x'];

        return new TypeDef('test.whatsapp', 'hrms', 'A test message', 'optional', ['whatsapp'], [$v('person_name'), $v('review')]);
    }

    public function test_an_override_is_saved_read_back_versioned_and_reset_to_the_platform_default(): void
    {
        $templates = new Templates();
        $type = $this->type();

        $saved = $templates->save(self::T, $type, 'email', ['subject' => 'Hi {payload.person_name}', 'body' => 'Our own words, {payload.person_name}.'], 12);
        $this->assertSame('organisation', $saved['source']);
        $this->assertSame(1, $saved['version']);
        $this->assertSame('Our own words, {payload.person_name}.', $templates->effective(self::T, $type->key, 'email')['body']);

        $this->assertSame(2, $templates->save(self::T, $type, 'email', ['subject' => 'Hi', 'body' => 'Changed.'], 12)['version']);
        $this->assertSame(1, DB::table('g2g_comm_template')->count(), 'a second save changes the row, it does not add one');

        // another organisation is untouched
        $this->assertSame('platform', $templates->effective(self::T + 1, $type->key, 'email')['source']);

        $this->assertTrue($templates->reset(self::T, $type->key, 'email'));
        $this->assertSame('platform', $templates->effective(self::T, $type->key, 'email')['source']);
        $this->assertFalse($templates->reset(self::T, $type->key, 'email'), 'nothing left to reset');
    }

    public function test_a_variable_the_message_does_not_have_is_refused_by_name_and_nothing_is_written(): void
    {
        try {
            (new Templates())->save(self::T, $this->type(), 'email', ['subject' => 'Hi', 'body' => 'Hello {payload.nonsense}'], 12);
            $this->fail('an unknown variable must be refused');
        } catch (TemplateInvalid $e) {
            $this->assertStringContainsString('nonsense', implode(' ', $e->problems));
        }

        $this->assertSame(0, DB::table('g2g_comm_template')->count());
    }

    public function test_code_looking_text_and_a_channel_the_message_does_not_use_are_refused(): void
    {
        $templates = new Templates();

        try {
            $templates->save(self::T, $this->type(), 'email', ['subject' => 'Hi', 'body' => 'Hello {{ 1 + 1 }}'], 12);
            $this->fail('code-looking text must be refused');
        } catch (TemplateInvalid $e) {
            $this->assertStringContainsString('not allowed', implode(' ', $e->problems));
        }

        try {
            $templates->save(self::T, $this->type(), 'sms', ['body' => 'Hello'], 12);
            $this->fail('a channel the message does not use must be refused');
        } catch (TemplateInvalid $e) {
            $this->assertStringContainsString('not sent on that channel', implode(' ', $e->problems));
        }

        $this->assertSame(0, DB::table('g2g_comm_template')->count());
    }

    public function test_a_whatsapp_body_with_numbered_blanks_saves_when_the_variables_fit_and_is_refused_when_they_do_not(): void
    {
        $templates = new Templates();
        $type = $this->whatsappType();

        $saved = $templates->save(self::T, $type, 'whatsapp', ['body' => 'Hello {{1}}, {{2}} is due.', 'wa_params' => 'person_name,review'], 12);
        $this->assertSame('organisation', $saved['source'], 'the numbered form must not be refused as code-looking text');

        foreach ([
            'one variable for two blanks' => ['body' => 'Hello {{1}}, {{2}} is due.', 'wa_params' => 'person_name', 'says' => 'numbered blanks'],
            'a variable the message does not have' => ['body' => 'Hello {{1}}.', 'wa_params' => 'bogus', 'says' => 'bogus'],
            'a skipped blank' => ['body' => 'Hello {{2}}.', 'wa_params' => 'person_name', 'says' => 'none skipped'],
        ] as $case => $data) {
            try {
                $templates->save(self::T, $type, 'whatsapp', ['body' => $data['body'], 'wa_params' => $data['wa_params']], 12);
                $this->fail("must be refused: {$case}");
            } catch (TemplateInvalid $e) {
                $this->assertStringContainsString($data['says'], implode(' ', $e->problems), $case);
            }
        }

        $this->assertSame(1, DB::table('g2g_comm_template')->count(), 'only the good one was written');
    }

    public function test_an_inactive_override_silences_the_event_notice_for_that_organisation_only(): void
    {
        (new Templates())->save(self::T, MessageTypes::find('leave.decided'), 'inapp', ['subject' => 'Decided', 'body' => 'Your leave was decided.', 'status' => 'inactive'], 12);

        $event = (object) ['type' => 'leave.decided', 'payload' => '{}', 'entity_id' => 1, 'entity_type' => 'leave', 'actor_id' => 2];

        $this->assertNull(app(NotificationComposer::class)->compose($event, 'inapp', self::T), 'inactive override = this channel is not sent for this organisation');
    }
}
