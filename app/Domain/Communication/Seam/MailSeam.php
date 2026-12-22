<?php

namespace App\Domain\Communication\Seam;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The seam UNDER every e-mail the application sends (CONTRACT.md section 7): one place that sees each message just before it leaves and just after the mail
 * server accepted it, whichever of the sixteen call sites sent it. Laravel fires `MessageSending` (a listener may cancel the send) and `MessageSent` for every
 * mail that goes through its Mailer; `MailSender` stamps its mailer with the organisation, the module and the profile (`g2g|<organisation>|<module>|<profile id>`),
 * so this class knows whose mail it is. A mail with no stamp (the platform mailer, a bare `Mail::` call) belongs to organisation 0.
 *
 * What it does, in order, and what it never does:
 *   1. DECIDES first. Under an enforcing floor, or in a sandbox organisation, a mail with ANY recipient (to, cc or bcc) that is not on the allowlist is cancelled
 *      WHOLE (it cannot be sent to only some of them from a listener). Under a shadow floor nothing is held and the row says what would have been.
 *   2. Then RECORDS, one ledger row per recipient (at most `max_legacy_rows_per_mail`): `not_sent` with the reason when held, `sending` otherwise. A failure to
 *      record is logged and swallowed and can never change the decision above. The decision is made BEFORE any database work for exactly that reason.
 *   3. After the server accepts the mail, moves the rows to `accepted` with the server's message id and marks the account healthy. Failures are not reported by
 *      Laravel for a mail, so a row still `sending` after `legacy_unknown_after_minutes` is shown and swept as `unknown`: honest, not a guess of "failed".
 *
 * It does not store the body of a legacy mail (it does not know who owns it) and it gives NO exactly-once guarantee for legacy sends (they carry no idempotency key);
 * that guarantee belongs to Communicator.
 */
final class MailSeam
{
    /** @var array<int, array{ids: list<int>, tenant: int, account: string}> spl_object_id(Email) => the rows opened for it */
    private static array $open = [];

    public function __construct(private readonly Ledger $ledger = new Ledger())
    {
    }

    /** @return bool false = cancel the send */
    public function before(Email $email, array $data): bool
    {
        $mailer = (string) ($data['mailer'] ?? '');
        [$tenant, $module, $profile] = self::parseName($mailer);

        // A transport that cannot deliver anything (array, log) has nothing to protect and nothing worth recording; tests of the floor switch this on.
        if ($tenant === 0 && $profile === 0 && self::harmless($mailer) && ! config('communication.judge_harmless_transports')) {
            return true;
        }

        $floor = Settings::floor();
        $mode = $tenant > 0 ? Settings::mode($tenant) : 'observe';
        $allow = Settings::allowlist();
        $people = self::recipients($email);

        $outside = 0;
        foreach ($people as [$address]) {
            if (! Allowlist::emailAllowed($address, $allow['emails'])) {
                $outside++;
            }
        }

        // ---- 1. the decision, made before anything can fail ---------------------------------------------------------------------------------------------
        $hold = null;
        if ($outside > 0) {
            if ($mode === 'sandbox') {
                $hold = 'sandbox_not_allowlisted';
            } elseif ($floor['state'] === 'enforce') {
                $hold = 'floor_held';
            }
        }
        $wouldHold = $outside > 0 && $hold === null && $floor['state'] === 'shadow';

        // A message made by Communicator already has its own ledger row: the floor above still holds it (a second line of defence), but no second legacy row is written.
        if (SendContext::active()) {
            return $hold === null;
        }

        // ---- 2. the record (never allowed to change the decision) ---------------------------------------------------------------------------------------
        try {
            if (Ledger::ready() && $people !== []) {
                $this->record($email, $people, $tenant, $module, $profile, $mailer, $hold, $wouldHold, $outside, $floor, $mode, spl_object_id($email));
            }
        } catch (Throwable $e) {
            Log::warning('communication.seam.record_failed', ['error' => class_basename($e)]);
        }

        return $hold === null;
    }

    public function after(Email $original, ?string $messageId): void
    {
        $key = spl_object_id($original);
        $open = self::$open[$key] ?? null;
        unset(self::$open[$key]);

        if ($open === null || ! Ledger::ready()) {
            return;
        }

        foreach ($open['ids'] as $id) {
            $this->ledger->move($id, 'accepted', 'seam', ['provider_message_id' => $messageId === null ? null : mb_substr($messageId, 0, 191), 'sent_at' => Ledger::nowUtc()], null, 'The mail server accepted it.');
        }

        $this->ledger->health($open['tenant'], $open['account'], true);
    }

    /** For tests and long-running workers. */
    public static function forgetOpen(): void
    {
        self::$open = [];
    }

    /** @return array{0: int, 1: string, 2: int} organisation, module, profile id (0, '', 0 for a mailer nobody stamped) */
    public static function parseName(string $mailer): array
    {
        $parts = explode('|', $mailer);

        if (count($parts) === 4 && $parts[0] === 'g2g') {
            return [max(0, (int) $parts[1]), (string) $parts[2], max(0, (int) $parts[3])];
        }

        return [0, '', 0];
    }

    private static function harmless(string $mailer): bool
    {
        return in_array((string) config("mail.mailers.{$mailer}.transport"), ['array', 'log'], true);
    }

    /** @return list<array{0: string, 1: string}> address and display name of every to, cc and bcc recipient */
    private static function recipients(Email $email): array
    {
        $out = [];

        foreach ([$email->getTo(), $email->getCc(), $email->getBcc()] as $group) {
            foreach ($group as $address) {
                $out[] = [$address->getAddress(), (string) $address->getName()];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $people
     * @param  array{state: string, why: string}  $floor
     */
    private function record(Email $email, array $people, int $tenant, string $module, int $profile, string $mailer, ?string $hold, bool $wouldHold, int $outside, array $floor, string $mode, int $objectId): void
    {
        $account = $profile > 0 ? 'smtp:' . $profile : 'platform:smtp';
        $max = max(1, (int) config('communication.max_legacy_rows_per_mail', 20));
        $held = $hold !== null;
        $reason = match (true) {
            $hold === 'sandbox_not_allowlisted' => 'Held: this organisation is in sandbox mode and a recipient is not on the test list.',
            $hold === 'floor_held' => 'Held by the safety floor: this server only sends to the test recipients.',
            $wouldHold => 'The safety floor is only watching on this server: it would have held this message.',
            default => null,
        };
        $why = json_encode(['floor' => $floor['state'], 'mode' => $mode, 'recipients_outside_allowlist' => $outside, 'recipients' => count($people)]);
        $subject = $email->getSubject();
        $by = null;
        try {
            $by = Auth::id();
        } catch (Throwable) {
            // no session in a queue worker or a command: the row simply has no requester
        }

        $ids = [];
        foreach (array_slice($people, 0, $max) as $i => [$address, $name]) {
            $row = $this->ledger->open([
                'sub_institute_id' => $tenant,
                'idempotency_key' => sha1('legacy|' . Str::uuid()),
                'source' => 'legacy',
                'type_key' => 'legacy.' . ($module !== '' ? $module : 'platform'),
                'module' => mb_substr($module, 0, 24),
                'channel' => 'email',
                'account_key' => $account,
                'to_address' => mb_substr($address, 0, 191),
                'to_name' => $name === '' ? null : mb_substr($name, 0, 120),
                'subject' => $subject === null ? null : mb_substr($subject, 0, 255),
                'state' => $held ? 'not_sent' : 'sending',
                'reason_code' => $held ? $hold : ($wouldHold ? 'floor_shadow' : null),
                'reason' => $reason,
                'why' => $why,
                'attempt' => $held ? 0 : 1,
                'requested_by' => is_numeric($by) ? (int) $by : null,
                'variables' => $i === 0 && count($people) > $max ? json_encode(['more_recipients' => count($people) - $max]) : null,
            ]);

            $this->ledger->event($row['id'], $tenant, ($held ? 'not_sent' : 'sending') . ':seam', $held ? 'not_sent' : 'sending', 'seam', $reason);
            $ids[] = $row['id'];
        }

        if (! $held) {
            self::$open[$objectId] = ['ids' => $ids, 'tenant' => $tenant, 'account' => $account];
        }
    }
}
