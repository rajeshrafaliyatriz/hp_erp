<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Account\ModuleMap;
use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Resolve\Decision;
use App\Domain\Communication\Resolve\ResolveRequest;
use App\Domain\Communication\Resolve\Resolver;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\Gates;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use App\Domain\Communication\Send\WorldBuilder;
use App\Domain\Communication\Store\Templates;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Why would this go that way?" and "send this" (CONTRACT.md 9a, `POST /explain` and `POST /send`), the two calls behind the Send message dialog.
 *
 * `explain()` asks the SAME resolver, with the SAME world, that `Communicator` asks when it sends (`Send\WorldBuilder`, `Resolve\Resolver`, `Send\Gates`), so the answer on the
 * screen cannot differ from what a send would do. It reads and decides; it writes nothing and sends nothing.
 *
 * `send()` is one call to the one door (`Communicator::send`): the caller's `idempotency_key` is its `callerKey`, so a double click or a retried request finds the first message
 * and sends nothing more. The recipient's e-mail address and mobile number are read from their own record in THIS organisation only (Communicator does that), never from the request
 * for a person the caller named by id.
 */
final class SendService
{
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'push', 'inapp'];

    public function __construct(
        private readonly WorldBuilder $worlds = new WorldBuilder(),
        private readonly Resolver $resolver = new Resolver(),
        private readonly Templates $templates = new Templates(),
    ) {
    }

    /**
     * @param  array<string, mixed>  $in  type_key, channel?, recipient {user_id?|address?}, module?
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public function explain(int $tenant, int $actor, array $in): array
    {
        $type = MessageTypes::find((string) ($in['type_key'] ?? ''));

        if ($type === null) {
            throw Refusal::invalid('That kind of message is not known.', ['type_key' => 'That kind of message is not known.']);
        }

        $recipient = (array) ($in['recipient'] ?? []);
        $address = trim((string) ($recipient['address'] ?? ''));
        $channel = isset($in['channel']) && $in['channel'] !== '' ? (string) $in['channel'] : (str_contains($address, '@') || in_array('email', $type->channels, true) ? 'email' : ($type->channels[0] ?? 'email'));

        if (! in_array($channel, self::CHANNELS, true)) {
            throw Refusal::invalid('That way of sending is not known.', ['channel' => 'Choose e-mail, text message, WhatsApp, push or in-app.']);
        }

        [$userId, $to] = $this->who($tenant, $recipient, $channel);
        $module = isset($in['module']) && trim((string) $in['module']) !== '' ? trim((string) $in['module']) : $type->module;
        $template = $this->templates->effective($tenant, $type->key, $channel);

        // no wording, or wording switched off, means Communicator does not use this channel at all: that is an answer, and it is the first one
        if (in_array($channel, $type->channels, true) && ($template === null || ($template['status'] ?? 'active') !== 'active')) {
            $line = 'This message has no wording switched on for this way of sending, so it is not sent this way.';

            return ['outcome' => Decision::REFUSE, 'sentence' => $line, 'steps' => [['step' => 'wording', 'passed' => false, 'sentence' => $line]]];
        }

        $world = $this->worlds->build($tenant, $channel, $userId, $channel === 'inapp' ? '' : $to);
        $decision = $this->resolver->resolve($world, new ResolveRequest(
            $type->key, $channel, $channel === 'inapp' ? '' : $to, $userId, $actor, ModuleMap::mailbox($module), null, true, Gates::compliance($channel, $template),
        ));

        $steps = array_map(
            static fn (array $line): array => ['step' => $line['step'], 'passed' => $line['passed'], 'sentence' => (string) Redact::text($line['sentence'], 500)],
            $decision->toArray()['reasons'],
        );
        $outcome = $decision->outcome;
        $sentence = (string) Redact::text($decision->sentence(), 500);

        // the same extra rule Communicator applies after the resolver: the platform's own valve on outgoing e-mail
        if ($outcome === Decision::SEND && ($refusal = Gates::mailGateRefusal($world, $channel)) !== null) {
            $outcome = Decision::REFUSE;
            $sentence = $refusal;
            $steps[] = ['step' => 'mail_gate', 'passed' => false, 'sentence' => $refusal];
        }

        $out = ['outcome' => $outcome, 'sentence' => $sentence, 'steps' => $steps];

        foreach ($world->accounts as $account) {
            if ($decision->accountKey !== null && $account->key === $decision->accountKey) {
                $out['account_label'] = $account->label;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $in  type_key, recipients [{user_id?|address?, name?}], variables {}, module?, idempotency_key
     * @param  callable(?string): bool  $mayAdd  does the caller hold the add right for this module?
     * @return array{results: list<array<string, mixed>>}
     *
     * @throws Refusal
     */
    public function send(int $tenant, int $actor, array $in, Communicator $communicator, callable $mayAdd): array
    {
        $errors = [];
        $type = MessageTypes::find((string) ($in['type_key'] ?? ''));

        if ($type === null) {
            $errors['type_key'] = ['That kind of message is not known.'];
        }

        $key = $in['idempotency_key'] ?? null;
        if (! is_string($key) || trim($key) === '' || mb_strlen($key) > 120) {
            $errors['idempotency_key'] = ['Every send needs its own reference of up to 120 characters, so that pressing Send twice cannot send twice.'];
        }

        $module = isset($in['module']) && $in['module'] !== '' ? $in['module'] : ($type?->module ?? '');
        if (! is_string($module) || ! in_array($module, Rights::MODULES, true)) {
            $errors['module'] = ['That is not one of the modules.'];
        }

        $recipients = [];
        $given = $in['recipients'] ?? null;
        if (! is_array($given) || $given === [] || count($given) > 100) {
            $errors['recipients'] = ['Choose between 1 and 100 people.'];
        } else {
            foreach ($given as $person) {
                $person = is_array($person) ? $person : [];
                $id = $person['user_id'] ?? null;
                $address = trim((string) ($person['address'] ?? ''));

                if (($id === null || ! is_numeric($id) || (int) $id < 1) && $address === '') {
                    $errors['recipients'] = ['Each person needs a person from this organisation or an address.'];

                    continue;
                }

                $recipients[] = new Recipient(
                    $id !== null && is_numeric($id) && (int) $id > 0 ? (int) $id : null,
                    str_contains($address, '@') ? $address : null,
                    $address !== '' && ! str_contains($address, '@') ? $address : null,
                    isset($person['name']) && trim((string) $person['name']) !== '' ? mb_substr(trim((string) $person['name']), 0, 120) : null,
                );
            }
        }

        $variables = [];
        foreach ((array) ($in['variables'] ?? []) as $name => $value) {
            if (! is_string($name) || preg_match('/^[a-z0-9_]{1,64}$/i', $name) !== 1 || ! (is_scalar($value) || $value === null)) {
                $errors['variables'] = ['The details of the message could not be read.'];

                continue;
            }

            $variables[$name] = mb_substr((string) $value, 0, 2000);
        }

        if ($errors !== []) {
            throw Refusal::invalid('Nothing was sent. Please check what is marked below.', $errors);
        }

        // The gate lets "any of the seven modules" through when the request names none, and the module is in the body: the person must hold the right for the module of the
        // message type AND for the module the message is filed under, not for whichever row happened to open the door.
        if (! $mayAdd($type->module) || ! $mayAdd($module)) {
            throw new Refusal('Your role may not send messages for that module. An administrator can give it the Add right on Platform Services for it.', 403);
        }

        $outcomes = $communicator->send(new MessageRequest($tenant, $type->key, $module, $recipients, $variables, trim($key), $actor));

        return ['results' => array_map(static function ($outcome): array {
            $row = $outcome->toArray();
            $row['sentence'] = (string) Redact::text($row['sentence'], 500);

            return $row;
        }, $outcomes)];
    }

    /**
     * The person or address an explain is about. A person is looked up in THIS organisation only; one that is not here is refused rather than explained as "no address".
     *
     * @param  array<string, mixed>  $recipient
     * @return array{0: ?int, 1: string} user id, and the address or number the channel needs
     */
    private function who(int $tenant, array $recipient, string $channel): array
    {
        $id = $recipient['user_id'] ?? null;
        $address = trim((string) ($recipient['address'] ?? ''));

        if ($id !== null && is_numeric($id) && (int) $id > 0) {
            try {
                $user = DB::table('tbluser')->where('id', (int) $id)->where('sub_institute_id', $tenant)->first(['email', 'mobile']);
            } catch (Throwable) {
                $user = null;
            }

            if ($user === null) {
                throw Refusal::invalid('That person is not in this organisation.', ['recipient' => 'That person is not in this organisation.']);
            }

            return [(int) $id, match ($channel) {
                'email' => $address !== '' ? $address : trim((string) $user->email),
                'sms', 'whatsapp' => $address !== '' ? $address : trim((string) $user->mobile),
                default => '',
            }];
        }

        if ($address === '') {
            throw Refusal::invalid('Choose who the message is for.', ['recipient' => 'Choose a person or give an address.']);
        }

        if ($channel === 'email' && filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw Refusal::invalid('That is not an e-mail address.', ['recipient' => 'That does not look like an e-mail address.']);
        }

        if (in_array($channel, ['sms', 'whatsapp'], true) && Phone::normalise($address) === null) {
            throw Refusal::invalid('That is not a mobile number.', ['recipient' => 'That does not look like a mobile number.']);
        }

        return [null, $address];
    }
}
