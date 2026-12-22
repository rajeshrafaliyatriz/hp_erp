<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use App\Services\Platform\Integrations\IntegrationTester;
use App\Services\Platform\Integrations\SmsIntegrationTester;
use App\Services\Platform\Integrations\SmtpIntegrationTester;
use App\Services\Platform\Integrations\WhatsappIntegrationTester;
use App\Support\MailGate;
use App\Support\MailSender;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Test button of an account (CONTRACT.md 9a, `POST /accounts/{key}/test`).
 *
 * A CONNECTION CHECK BY DEFAULT. Nothing is sent unless the caller gives `to`, and then only to a place the caller may test: their own address, or one of the owner's test
 * recipients; on a server where the safety rule is `enforce`, the test recipients ONLY (your own address is not exempt: the rule exists so that nothing reaches a real inbox from
 * a developer machine). Anything else is a 422 with a sentence, before a socket is opened.
 *
 * The checks themselves are the EXISTING testers (`App\Services\Platform\Integrations\*`), which already refuse an address inside our own network. The SMS tester sends a real
 * text when it is given a `test_mobile_number`, so that key is built here from `to` and NEVER taken from the saved settings: a number saved long ago must not receive a text every
 * time somebody presses Test. WhatsApp sends only approved templates, so its check reads the number's profile and never sends; `to` is still judged, so a refused number is refused
 * the same way on every channel.
 *
 * What happened is written to the account's health (`Ledger::health(..., tested: true)`), which is what the Accounts tab shows as "last tested". Every sentence that comes back
 * from a provider passes through `Redact::text` first.
 */
final class AccountTester
{
    /**
     * @param  array<string, IntegrationTester>  $testers  channel => tester; the real ones when empty (a test passes fakes, so no socket is opened)
     * @param  (Closure(object): \Illuminate\Contracts\Mail\Mailer)|null  $mailerFor  builds the mailer for a mailbox row; the real one when null
     */
    public function __construct(private readonly array $testers = [], private readonly ?Closure $mailerFor = null)
    {
    }

    /**
     * @return array{ok: bool, sentence: string, checked_at_label: string}
     *
     * @throws Refusal
     */
    public function test(int $tenant, int $userId, string $kind, int $id, string $key, ?string $to, string $zone): array
    {
        $channel = ['smtp' => 'email', 'sms' => 'sms', 'whatsapp' => 'whatsapp'][$kind];
        $target = $to === null || trim($to) === '' ? null : $this->target($channel, trim($to), $tenant, $userId);

        [$ok, $sentence] = match ($kind) {
            'smtp' => $this->email($tenant, $id, $target),
            'sms' => $this->sms($tenant, $to === null ? null : (preg_replace('/\D+/', '', $to) ?: null), $target !== null),
            default => $this->whatsapp($tenant, $target !== null),
        };

        $sentence = (string) Redact::text($sentence, 500);

        if (Ledger::ready()) {
            try {
                (new Ledger())->health($tenant, $key, $ok, $ok ? null : $sentence, true);
            } catch (Throwable) {
                // the check happened; failing to write it down must not turn its answer into an error
            }
        }

        return ['ok' => $ok, 'sentence' => $sentence, 'checked_at_label' => (string) When::label(Ledger::nowUtc(), $zone)];
    }

    /** @return array{0: bool, 1: string} */
    private function email(int $tenant, int $id, ?string $to): array
    {
        $row = DB::table('smtp_details')->where('id', $id)->where('sub_institute_id', $tenant)->first();

        try {
            $password = Crypt::decryptString((string) $row->password);
        } catch (Throwable) {
            return [false, 'The saved password could not be read. Please enter it again.'];
        }

        $check = $this->tester('email')->test([
            'host' => (string) $row->server_address, 'port' => (int) $row->port, 'encryption' => (int) $row->port === 465 ? 'ssl' : 'tls',
            'username' => (string) $row->gmail, 'password' => $password,
        ]);

        if (! $check['ok'] || $to === null) {
            return [$check['ok'], $check['message']];
        }

        if (! MailGate::allowedForTenant($tenant)) {
            return [true, 'The connection works, but no test message was sent: outgoing e-mail is switched off for this organisation on this server.'];
        }

        try {
            $mailer = $this->mailerFor !== null ? ($this->mailerFor)($row) : MailSender::mailerForRow($row);
            $mailer->raw(
                "This is a test message from your organisation's settings, sent through the mailbox \"{$row->label}\".\n\nIf you are reading it, that mailbox is set up correctly.",
                static fn ($message) => $message->to($to)->subject('Test message'),
            );
        } catch (Throwable $e) {
            return [false, 'The connection works, but the test message could not be sent: ' . $e->getMessage()];
        }

        return [true, 'The connection works, and a test message was sent. If it does not arrive within a few minutes, check the spam folder.'];
    }

    /** @return array{0: bool, 1: string} */
    private function sms(int $tenant, ?string $number, bool $send): array
    {
        $saved = AccountWriter::currentSms($tenant) ?? [];

        $result = $this->tester('sms')->test([
            'url' => (string) ($saved['url'] ?? ''), 'pram' => (string) ($saved['pram'] ?? ''), 'mobile_var' => (string) ($saved['mobile_var'] ?? ''),
            'text_var' => (string) ($saved['text_var'] ?? ''), 'last_var' => (string) ($saved['last_var'] ?? ''),
        ] + ($send && $number !== null ? ['test_mobile_number' => $number] : []));

        return [$result['ok'], $result['message']];
    }

    /** @return array{0: bool, 1: string} */
    private function whatsapp(int $tenant, bool $asked): array
    {
        $saved = AccountWriter::currentWhatsapp($tenant) ?? [];

        $result = $this->tester('whatsapp')->test([
            'phone_number_id' => (string) ($saved['phone_number_id'] ?? ''), 'access_token' => (string) ($saved['access_token'] ?? ''), 'api_version' => (string) ($saved['api_version'] ?? ''),
        ]);

        return [$result['ok'], $result['message'] . ($asked ? ' No message was sent: WhatsApp only sends approved templates.' : '')];
    }

    private function tester(string $channel): IntegrationTester
    {
        return $this->testers[$channel] ?? match ($channel) {
            'email' => app(SmtpIntegrationTester::class),
            'sms' => app(SmsIntegrationTester::class),
            default => app(WhatsappIntegrationTester::class),
        };
    }

    /**
     * The address or number a test may go to, normalised.
     *
     * @throws Refusal
     */
    private function target(string $channel, string $to, int $tenant, int $userId): string
    {
        $mail = $channel === 'email';
        $normal = $mail ? (filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? strtolower($to) : null) : Phone::normalise($to);

        if ($normal === null) {
            throw Refusal::invalid('Nothing was tested.', ['to' => $mail ? 'That does not look like an e-mail address.' : 'That does not look like a mobile number.']);
        }

        $allow = Settings::allowlist();
        $onList = Allowlist::allows($channel, $normal, $allow['emails'], $allow['phones']);
        $own = $this->ownContact($tenant, $userId, $channel) === $normal;
        $enforcing = Settings::floor()['state'] === 'enforce';

        if ($enforcing ? ! $onList : ! ($onList || $own)) {
            $place = $mail ? 'address' : 'number';

            throw Refusal::invalid('Nothing was tested.', ['to' => $enforcing
                ? "This server only sends to its own test recipients, and that {$place} is not one of them. Leave this empty to check the connection without sending anything."
                : "A test message can go only to your own {$place}. Leave this empty to check the connection without sending anything."]);
        }

        return $normal;
    }

    private function ownContact(int $tenant, int $userId, string $channel): ?string
    {
        try {
            $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['email', 'mobile']);
        } catch (Throwable) {
            return null;
        }

        if ($user === null) {
            return null;
        }

        return $channel === 'email' ? (trim((string) $user->email) === '' ? null : strtolower(trim((string) $user->email))) : Phone::normalise((string) $user->mobile);
    }
}
