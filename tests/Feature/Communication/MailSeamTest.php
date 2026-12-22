<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Seam\SendContext;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The seam under every e-mail (CONTRACT.md section 7), driven through a REAL Laravel mailer on the `array` transport (nothing can leave the process), stamped the way
 * `MailSender` stamps its mailers (`g2g|<organisation>|<module>|<profile id>`). Every address is a fake.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite. It proves the floor, the sandbox mode, the ledger rows and that the listeners are registered exactly
 * once. It does NOT prove anything about SMTP, the dev or live databases, or the real MailSender (its stamp is covered by the pure test of the name and by reading it).
 */
class MailSeamTest extends TestCase
{
    private const T = 6601;

    private const OK = 'tester@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        if (! Schema::hasTable('tenant_setting')) {
            Schema::create('tenant_setting', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('setting_key', 96);
                $t->text('setting_value')->nullable();
                $t->timestamps();
            });
        }

        foreach (['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_account_health', 'tenant_setting'] as $table) {
            DB::table($table)->delete();
        }

        Ledger::forgetReady();
        Settings::forget();
        MailSeam::forgetOpen();
        config(['communication.floor' => 'enforce', 'communication.allowlist' => ['emails' => [self::OK], 'phones' => ['+919000000001']]]);
    }

    /** @return int how many messages the array transport really received */
    private function send(string ...$to): int
    {
        $mailer = Mail::build(['transport' => 'array', 'name' => 'g2g|' . self::T . '|crm|12']);
        $mailer->raw('Hello', function ($message) use ($to) {
            // a real server needs a From; MailSender sets one from the profile (alwaysFrom), the test sets it here
            $message->from('sender@example.test')->to($to)->subject('A subject');
        });

        return $mailer->getSymfonyTransport()->messages()->count();
    }

    public function test_a_recipient_outside_the_allowlist_is_held_and_nothing_leaves(): void
    {
        $this->assertSame(0, $this->send('stranger@example.org'));

        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame(1, DB::table('g2g_comm_message')->count());
        $this->assertSame('not_sent', $row->state);
        $this->assertSame('floor_held', $row->reason_code);
        $this->assertSame('email', $row->channel);
        $this->assertSame('smtp:12', $row->account_key);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame('legacy', $row->source);
        $this->assertSame(1, DB::table('g2g_comm_event')->where('message_id', $row->id)->where('state', 'not_sent')->count());
    }

    public function test_an_allowed_recipient_goes_and_the_row_ends_accepted_exactly_once(): void
    {
        $this->assertSame(1, $this->send(self::OK));

        // exactly ONE row: the listeners are registered once (a second registration would write two)
        $this->assertSame(1, DB::table('g2g_comm_message')->count());
        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('accepted', $row->state);
        $this->assertNotNull($row->provider_message_id);
        $this->assertNotNull($row->sent_at);
        $this->assertNotNull(DB::table('g2g_comm_account_health')->where('account_key', 'smtp:12')->value('last_ok_at'));
        $this->assertSame(['sending', 'accepted'], DB::table('g2g_comm_event')->where('message_id', $row->id)->orderBy('id')->pluck('state')->all());
    }

    public function test_one_stranger_among_allowed_recipients_holds_the_whole_mail(): void
    {
        $this->assertSame(0, $this->send(self::OK, 'stranger@example.org'));
        $this->assertSame(2, DB::table('g2g_comm_message')->where('state', 'not_sent')->count());
    }

    public function test_a_sandbox_organisation_is_held_even_when_the_floor_is_off(): void
    {
        config(['communication.floor' => 'off']);
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T, 'setting_key' => 'comm.mode', 'setting_value' => 'sandbox']);

        $this->assertSame(0, $this->send('stranger@example.org'));
        $this->assertSame('sandbox_not_allowlisted', DB::table('g2g_comm_message')->value('reason_code'));

        DB::table('g2g_comm_message')->delete();
        $this->assertSame(1, $this->send(self::OK));
    }

    public function test_a_shadow_floor_lets_it_go_but_records_what_it_would_have_held(): void
    {
        config(['communication.floor' => 'shadow']);

        $this->assertSame(1, $this->send('stranger@example.org'));

        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('accepted', $row->state);
        $this->assertSame('floor_shadow', $row->reason_code);
    }

    public function test_a_mailer_that_cannot_deliver_anything_is_left_alone(): void
    {
        Mail::mailer('array')->raw('Hello', fn ($message) => $message->from('sender@example.test')->to('stranger@example.org')->subject('x'));

        $this->assertSame(0, DB::table('g2g_comm_message')->count(), 'the array and log transports have nothing to protect and nothing to record');
    }

    public function test_inside_a_communicator_send_the_seam_writes_no_second_row_but_the_floor_still_holds(): void
    {
        // Communicator records its own message; a second, legacy row for the same mail would count it twice
        $this->assertSame(1, SendContext::run(fn () => $this->send(self::OK)));
        $this->assertSame(0, DB::table('g2g_comm_message')->count(), 'the seam stood back from recording');

        // ...but only from recording: a stranger is still held by the floor, a second line of defence under Communicator's own decision
        $this->assertSame(0, SendContext::run(fn () => $this->send('stranger@example.org')));
        $this->assertSame(0, DB::table('g2g_comm_message')->count());

        // and the stand-back ends with the send: the next legacy mail is recorded as before
        $this->assertSame(1, $this->send(self::OK));
        $this->assertSame(1, DB::table('g2g_comm_message')->count());
        $this->assertFalse(SendContext::active());
    }

    public function test_the_same_idempotency_key_returns_the_first_row_and_writes_nothing_new(): void
    {
        $ledger = new Ledger();
        $base = ['sub_institute_id' => self::T, 'idempotency_key' => sha1('one-message'), 'channel' => 'email', 'state' => 'waiting'];

        $first = $ledger->open($base);
        $again = $ledger->open($base);

        $this->assertTrue($first['created']);
        $this->assertFalse($again['created']);
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame(1, DB::table('g2g_comm_message')->count());
        // the same key in ANOTHER organisation is another message
        $this->assertTrue($ledger->open(['sub_institute_id' => self::T + 1] + $base)['created']);
    }

    public function test_a_provider_callback_can_never_move_a_message_backwards_or_twice(): void
    {
        $ledger = new Ledger();
        $id = $ledger->open(['sub_institute_id' => self::T, 'idempotency_key' => sha1('wa-1'), 'channel' => 'whatsapp', 'state' => 'accepted'])['id'];

        $this->assertTrue($ledger->move($id, 'delivered', 'webhook', [], 'wamid.X:delivered'));
        $this->assertTrue($ledger->move($id, 'read', 'webhook', [], 'wamid.X:read'));
        $this->assertFalse($ledger->move($id, 'delivered', 'webhook', [], 'wamid.X:delivered'), 'a late duplicate of an older status');
        $this->assertFalse($ledger->move($id, 'read', 'webhook', [], 'wamid.X:read'), 'a repeated callback');

        $this->assertSame('read', DB::table('g2g_comm_message')->where('id', $id)->value('state'));
        $this->assertSame(['delivered', 'read'], DB::table('g2g_comm_event')->where('message_id', $id)->orderBy('id')->pluck('state')->all());
        $this->assertFalse($ledger->event($id, self::T, 'wamid.X:read', 'read', 'webhook'), 'the same event key twice is the duplicated callback it is');
    }
}
