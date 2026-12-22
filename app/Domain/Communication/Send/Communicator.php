<?php

namespace App\Domain\Communication\Send;

use App\Domain\Communication\Account\ModuleMap;
use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Dispatch\PersonalBody;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Registry\TypeDef;
use App\Domain\Communication\Resolve\Decision;
use App\Domain\Communication\Resolve\ResolveRequest;
use App\Domain\Communication\Resolve\Resolver;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use App\Domain\Communication\Store\Templates;
use App\Domain\Communication\Template\PlaceholderRenderer;
use App\Domain\Communication\Template\WhatsappParams;
use App\Services\Notifications\TerminologyService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE ONE DOOR FOR NEW SENDS (CONTRACT.md section 8). A module that wants to tell somebody something says WHAT (a message type), TO WHOM and WITH WHICH FACTS; this class decides
 * whether it may go, through which account and why, writes it down once, and sends it (now, or by the delivery clock).
 *
 * For each recipient and each channel the message type uses:
 *   1. the words: the organisation's own wording if it has one, else the platform's (Templates::effective); no wording, or wording switched off, means that channel is simply not used;
 *   2. the people: a person's e-mail address and mobile number come from their own record in THIS organisation only;
 *   3. the decision: Resolver (pure) says send, capture (watch-only mode), hold (the test-only rule) or refuse, with the whole trace of why;
 *   4. the record: ONE ledger row, opened before anything is sent. The key is sha1(callerKey | channel | recipient) and the database refuses a second row with the same key, so the
 *      same send made twice (a double click, a retry, a re-queued workflow step) finds the first row and sends nothing more;
 *   5. delivery: an in-app notice is written to the inbox at once; anything else is attempted now (`inline`, and nothing says wait) or left for the delivery clock.
 *
 * What is sent is exactly the rendered words stored on the row; the facts (`variables`) are kept as NAMES only, not values, so the record holds no more personal data than it needs.
 * A message that is held, captured or refused is still recorded, as `not_sent` with the reason: "why did Asha not get it?" always has an answer.
 */
final class Communicator
{
    public function __construct(
        private readonly Ledger $ledger = new Ledger(),
        private readonly WorldBuilder $worlds = new WorldBuilder(),
        private readonly Resolver $resolver = new Resolver(),
        private readonly Templates $templates = new Templates(),
        private readonly ?Attempt $attempt = null,
    ) {
    }

    /** @return list<SendOutcome> one per recipient and channel that was actually considered */
    public function send(MessageRequest $m): array
    {
        $type = MessageTypes::find($m->typeKey);

        if ($type === null) {
            return [new SendOutcome('', 'email', MessageState::NOT_SENT, 'This kind of message is not known to the system, so nothing was sent.')];
        }

        $outcomes = [];

        foreach ($m->recipients as $recipient) {
            $contact = $this->contact($m->tenantId, $recipient);
            $considered = false;

            foreach ($type->channels as $channel) {
                $template = $this->templates->effective($m->tenantId, $type->key, $channel, $m->locale);

                // no wording for this channel, or the organisation switched it off: this message is not sent this way, and that is not a failure
                if ($template === null || ($template['status'] ?? 'active') !== 'active') {
                    continue;
                }

                $address = match ($channel) {
                    'email' => $contact['email'],
                    'sms', 'whatsapp' => $contact['phone'],
                    default => '',
                };

                if (($channel === 'inapp' || $channel === 'push') ? $contact['userId'] === null : $address === '') {
                    continue;
                }

                $considered = true;
                $outcomes[] = $this->one($m, $type, $channel, $template, $contact, $address);
            }

            if (! $considered) {
                $outcomes[] = new SendOutcome($contact['label'], $type->channels[0] ?? 'email', MessageState::NOT_SENT, 'This person has no address on file for any way this message is sent, so nothing was sent.');
            }
        }

        return $outcomes;
    }

    /**
     * @param  array<string, mixed>  $template
     * @param  array{userId: ?int, email: string, phone: string, name: ?string, label: string}  $contact
     */
    private function one(MessageRequest $m, TypeDef $type, string $channel, array $template, array $contact, string $address): SendOutcome
    {
        $tenant = $m->tenantId;
        $normal = match ($channel) {
            'email' => strtolower(trim($address)),
            'sms', 'whatsapp' => Phone::normalise($address) ?? trim($address),
            default => 'u' . (int) $contact['userId'],
        };
        $key = sha1($m->callerKey . '|' . $channel . '|' . $normal);

        // the same send, made again: report what happened the first time and do nothing more
        $earlier = DB::table(Ledger::MESSAGE)->where('sub_institute_id', $tenant)->where('idempotency_key', $key)->first(['id', 'state', 'reason', 'account_key']);
        if ($earlier !== null) {
            return new SendOutcome($contact['label'], $channel, (string) $earlier->state, 'This message was already made by an earlier request, so nothing was sent again. ' . (string) $earlier->reason, (int) $earlier->id, false, $earlier->account_key);
        }

        // ---- the words ---------------------------------------------------------------------------------------------------------------------------------
        [$subject, $body, $missing] = $this->render($m, $channel, $template);

        // ---- the decision --------------------------------------------------------------------------------------------------------------------------------
        $world = $this->worlds->build($tenant, $channel, $contact['userId'], $channel === 'inapp' ? '' : $address);
        $decision = $this->resolver->resolve($world, new ResolveRequest(
            $type->key, $channel, $channel === 'inapp' ? '' : $address, $contact['userId'], $m->actorUserId, ModuleMap::mailbox($m->module), $m->requestedAccountKey, true,
            Gates::compliance($channel, $template),
        ));

        $send = $decision->outcome === Decision::SEND;
        $code = $send ? null : $decision->code();
        $reason = $send ? null : $decision->sentence();

        if ($send && $missing !== []) {
            [$send, $code, $reason] = [false, 'missing_value', 'A value this message needs is missing (' . implode(', ', array_slice($missing, 0, 5)) . '), so nothing was sent.'];
        }

        if ($send && ($refusal = Gates::mailGateRefusal($world, $channel)) !== null) {
            [$send, $code, $reason] = [false, 'mail_gate_off', $refusal];
        }

        // ---- the record: opened BEFORE anything is sent -----------------------------------------------------------------------------------------------
        $now = Ledger::nowUtc();
        $opened = $this->ledger->open([
            'sub_institute_id' => $tenant,
            'idempotency_key' => $key,
            'source' => 'communicator',
            'type_key' => $type->key,
            'module' => mb_substr($m->module, 0, 24),
            'channel' => $channel,
            'account_key' => $decision->accountKey,
            'recipient_user_id' => $contact['userId'],
            'to_address' => mb_substr($normal === 'u' . (int) $contact['userId'] ? '' : $normal, 0, 191) ?: null,
            'to_name' => $contact['name'] === null ? null : mb_substr($contact['name'], 0, 120),
            'subject' => $subject === null ? null : mb_substr($subject, 0, 255),
            'body' => $body,
            'template_ref' => mb_substr((string) ($template['source'] ?? 'platform') . ':' . (int) ($template['version'] ?? 0), 0, 40),
            'variables' => json_encode(array_keys($m->variables)),
            'state' => $send ? MessageState::WAITING : MessageState::NOT_SENT,
            'reason_code' => $code === null ? null : mb_substr($code, 0, 40),
            'reason' => $reason === null ? null : Redact::text($reason),
            'why' => json_encode($decision->toArray()['reasons']),
            'not_before' => $send && $decision->notBefore !== null ? $decision->notBefore->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + max(1, (int) config('communication.expire_days', 7)) * 86400),
            'requested_by' => $m->actorUserId,
        ]);

        if (! $opened['created']) {
            // another request with the same key won the race between our look and our write: the database decided, and it is not ours to send
            $row = DB::table(Ledger::MESSAGE)->where('id', $opened['id'])->first(['state', 'reason', 'account_key']);

            return new SendOutcome($contact['label'], $channel, (string) $row->state, 'This message was already made by an earlier request, so nothing was sent again.', $opened['id'], false, $row->account_key);
        }

        $id = $opened['id'];
        $this->ledger->event($id, $tenant, ($send ? 'waiting' : 'not_sent') . ':0', $send ? MessageState::WAITING : MessageState::NOT_SENT, 'communicator', $reason ?? 'Waiting to be sent.');

        if (! $send) {
            PersonalBody::forget($id);   // a refused message from a person's own account keeps no words either

            return new SendOutcome($contact['label'], $channel, MessageState::NOT_SENT, (string) $reason, $id, true, $decision->accountKey, $code);
        }

        // ---- delivery ------------------------------------------------------------------------------------------------------------------------------------
        if ($channel === 'inapp') {
            return $this->deliverInApp($id, $tenant, $type, $contact, (string) $subject, $body, $this->actionUrl($m, $template), $contact['label']);
        }

        if ($m->inline && $decision->notBefore === null) {
            $done = ($this->attempt ?? new Attempt($this->ledger))->run($id, 'inline');

            if ($done !== null) {
                return new SendOutcome($contact['label'], $channel, $done['state'], $done['sentence'], $id, true, $decision->accountKey);
            }
        }

        return new SendOutcome(
            $contact['label'], $channel, MessageState::WAITING,
            $decision->notBefore !== null ? 'Quiet hours: ' . $decision->sentence() : 'It is waiting for the delivery clock to send it.', $id, true, $decision->accountKey,
        );
    }

    /** @param  array{userId: ?int, email: string, phone: string, name: ?string, label: string}  $contact */
    private function deliverInApp(int $id, int $tenant, TypeDef $type, array $contact, string $subject, string $body, ?string $url, string $label): SendOutcome
    {
        try {
            DB::table('g2g_notification')->insert([
                'sub_institute_id' => $tenant,
                'user_id' => (int) $contact['userId'],
                'event_id' => null,   // the ledger's own key is what keeps this exactly-once (the table's unique key cannot, with no event)
                'event_type' => $type->key,
                'channel' => 'inapp',
                'subject' => mb_substr($subject, 0, 255),
                'body' => mb_substr($body, 0, 2000),
                'action_url' => $url,
                'recipient_reason' => 'communication',
                'created_at' => Ledger::nowUtc(),
            ]);
        } catch (Throwable $e) {
            $this->ledger->move($id, MessageState::FAILED, 'communicator', ['reason_code' => 'inbox_write_failed', 'reason' => 'The notice could not be written to the inbox.'], null, class_basename($e));

            return new SendOutcome($label, 'inapp', MessageState::FAILED, 'The notice could not be written to the inbox.', $id);
        }

        $this->ledger->move($id, MessageState::DELIVERED, 'communicator', ['delivered_at' => Ledger::nowUtc(), 'sent_at' => Ledger::nowUtc()], null, 'In the inbox.');

        return new SendOutcome($label, 'inapp', MessageState::DELIVERED, "It is in the person's inbox.", $id);
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array{0: ?string, 1: string, 2: list<string>} subject, body, and the names of values that were needed but not given
     */
    private function render(MessageRequest $m, string $channel, array $template): array
    {
        $renderer = new PlaceholderRenderer($this->terms($m));
        $subject = $template['subject'] === null ? null : $renderer->render((string) $template['subject'], $m->variables);

        if ($channel === 'whatsapp') {
            // Meta's numbered blanks, filled in order from the variables the template names
            $mapped = WhatsappParams::map((string) $template['body'], (string) ($template['compliance']['wa_params'] ?? ''), $m->variables);
            $body = (string) preg_replace_callback('/\{\{(\d+)\}\}/', static fn (array $found): string => (string) ($mapped['params'][(int) $found[1] - 1] ?? ''), (string) $template['body']);

            return [$subject, $body, $mapped['missing']];
        }

        return [$subject, $renderer->render((string) $template['body'], $m->variables), []];
    }

    /** @return array<string, string|array{one: string, other: string}> the organisation's own words for things, when its terminology can be read (it is optional) */
    private function terms(MessageRequest $m): array
    {
        try {
            return app(TerminologyService::class)->map($m->tenantId, $m->locale);
        } catch (Throwable) {
            return [];
        }
    }

    /** @param  array<string, mixed>  $template */
    private function actionUrl(MessageRequest $m, array $template): ?string
    {
        $path = (string) ($template['action_path'] ?? '');

        if ($path === '') {
            return null;
        }

        $url = (new PlaceholderRenderer())->render($path, $m->variables);

        // a link that still has an unfilled blank points nowhere: send the notice without one
        return str_contains($url, '{') ? null : mb_substr($url, 0, 255);
    }

    /** @return array{userId: ?int, email: string, phone: string, name: ?string, label: string} */
    private function contact(int $tenant, Recipient $r): array
    {
        $email = trim((string) $r->email);
        $phone = trim((string) $r->phone);
        $name = $r->name;
        $userId = $r->userId !== null && $r->userId > 0 ? $r->userId : null;

        if ($userId !== null) {
            try {
                $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['email', 'mobile', 'first_name', 'last_name']);
            } catch (Throwable) {
                $user = null;
            }

            if ($user === null) {
                // a person who is not in this organisation has no contact details here: nothing can reach them through this message
                return ['userId' => null, 'email' => $email, 'phone' => $phone, 'name' => $name, 'label' => $name ?? 'Unknown person'];
            }

            $email = $email !== '' ? $email : trim((string) $user->email);
            $phone = $phone !== '' ? $phone : trim((string) $user->mobile);
            $name ??= trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name)) ?: null;
        }

        return [
            'userId' => $userId, 'email' => $email, 'phone' => $phone, 'name' => $name,
            'label' => $name ?? ($email !== '' ? $this->maskEmail($email) : ($phone !== '' ? $this->maskPhone($phone) : 'Unknown person')),
        ];
    }

    private function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false || $at < 1 ? 'an e-mail address' : substr($email, 0, 1) . '••••' . substr($email, $at);
    }

    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return strlen($digits) < 4 ? 'a phone number' : '••••••' . substr($digits, -3);
    }
}
