<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Registry\TypeDef;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use App\Domain\Communication\Store\TemplateInvalid;
use App\Domain\Communication\Store\Templates;
use App\Domain\Communication\Template\PlaceholderRenderer;
use App\Domain\Communication\Template\SmsCounter;
use App\Domain\Communication\Template\WhatsappParams;
use App\Services\Notifications\TerminologyService;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Messages tab (CONTRACT.md 9, 9a and 9b): every kind of message, the words of each on each channel, a preview of a draft, and a test to the person who is editing.
 *
 * The words themselves are `Store\Templates` (the organisation's override on top of the platform's default); this class is what a screen needs around them: the channels a type
 * may use, who may not switch it off, a problem written against the FIELD it is about, and a preview that uses the real renderer, so what the editor shows is what a send would say.
 */
final class TemplateService
{
    private const CHANNELS = ['email', 'sms', 'whatsapp', 'inapp'];

    private const COMPLIANCE = ['dlt_entity_id', 'dlt_header', 'dlt_template_id', 'wa_template_name', 'wa_category', 'wa_language', 'wa_approval', 'wa_params'];

    public function __construct(private readonly Templates $templates = new Templates())
    {
    }

    /** @return array{types: list<array<string, mixed>>} */
    public function types(int $tenant, ?string $module, ?string $q): array
    {
        $customised = $this->templates->customised($tenant);
        $needle = $q === null ? '' : mb_strtolower(trim($q));
        $out = [];

        foreach (MessageTypes::forModule($module) as $type) {
            if ($needle !== '' && ! str_contains(mb_strtolower($type->label . ' ' . $type->key), $needle)) {
                continue;
            }

            $out[] = [
                'key' => $type->key, 'module' => $type->module, 'label' => $type->label, 'category' => $type->category, 'channels' => $type->channels, 'variables' => $type->variables,
                'customised' => array_combine(self::CHANNELS, array_map(static fn (string $channel): bool => isset($customised[$type->key . '|' . $channel]), self::CHANNELS)),
            ];
        }

        return ['types' => $out];
    }

    /**
     * @return array{type: string, channels: array<string, array<string, mixed>>}
     *
     * @throws Refusal
     */
    public function show(int $tenant, string $key): array
    {
        $type = $this->type($key);
        $channels = [];

        foreach ($type->channels as $channel) {
            $channels[$channel] = $this->channel($tenant, $type, $channel);
        }

        return ['type' => $type->key, 'channels' => $channels];
    }

    /**
     * @param  array<string, mixed>  $in  subject, body, status, action_path, compliance {...}
     * @return array<string, mixed> the channel as `show()` words it
     *
     * @throws Refusal
     */
    public function save(int $tenant, ?int $userId, string $key, string $channel, array $in): array
    {
        $type = $this->type($key);
        $this->channelOf($type, $channel);

        if (! Templates::ready()) {
            throw new Refusal('Message wording cannot be saved on this server yet.', 503);
        }

        $status = $in['status'] ?? 'active';

        if (! in_array($status, ['active', 'inactive'], true)) {
            throw Refusal::invalid('Nothing was saved.', ['status' => 'Choose active or inactive.']);
        }

        if ($status === 'inactive' && $type->category === 'mandatory') {
            throw Refusal::conflict('People cannot switch this off.');
        }

        $data = [
            'subject' => isset($in['subject']) ? (string) $in['subject'] : null,
            'body' => (string) ($in['body'] ?? ''),
            'action_path' => isset($in['action_path']) ? (string) $in['action_path'] : null,
            'status' => $status,
        ];

        foreach (self::COMPLIANCE as $field) {
            if (isset($in['compliance'][$field])) {
                $data[$field] = (string) $in['compliance'][$field];
            }
        }

        try {
            $this->templates->save($tenant, $type, $channel, $data, $userId);
        } catch (TemplateInvalid $invalid) {
            throw Refusal::invalid('Nothing was saved. Please check what is marked below.', $this->byField($type, $channel, $data, $invalid->problems));
        }

        return $this->channel($tenant, $type, $channel);
    }

    /** @throws Refusal */
    public function reset(int $tenant, string $key, string $channel): void
    {
        $type = $this->type($key);
        $this->channelOf($type, $channel);
        $this->templates->reset($tenant, $type->key, $channel);
    }

    /**
     * What a draft would look like, with sample values (the type's own examples) unless the caller gives some.
     *
     * @param  array<string, mixed>  $in  subject, body, values {key: text}, compliance {wa_params}
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    public function preview(int $tenant, string $key, string $channel, array $in): array
    {
        $type = $this->type($key);
        $this->channelOf($type, $channel);

        $body = (string) ($in['body'] ?? '');
        $subject = isset($in['subject']) ? (string) $in['subject'] : null;

        if (trim($body) === '') {
            throw Refusal::invalid('There is nothing to preview.', ['body' => 'The message cannot be empty.']);
        }

        $values = [];
        foreach ($type->variables as $variable) {
            $values[$variable['key']] = $variable['example'];
        }
        foreach ((array) ($in['values'] ?? []) as $name => $value) {
            if (is_string($name) && (is_scalar($value) || $value === null)) {
                $values[$name] = (string) $value;
            }
        }

        $renderer = new PlaceholderRenderer($this->terms($tenant));
        $warnings = [];
        $out = ['subject' => null, 'body' => '', 'warnings' => []];

        if ($channel === 'whatsapp') {
            $keys = (string) ($in['compliance']['wa_params'] ?? $this->templates->effective($tenant, $type->key, 'whatsapp')['compliance']['wa_params'] ?? '');
            $mapped = WhatsappParams::map($body, $keys, $values);
            $warnings = WhatsappParams::check($body, $keys);

            foreach ($mapped['missing'] as $missing) {
                $warnings[] = "A value for {$missing} is missing.";
            }

            $out['body'] = (string) preg_replace_callback('/\{\{(\d+)\}\}/', static fn (array $m): string => $mapped['params'][(int) $m[1] - 1] ?? '', $body);
            $out['whatsapp'] = ['params' => $mapped['params']];
        } else {
            foreach (array_filter([$subject, $body]) as $text) {
                foreach ($renderer->validate((string) $text, $type->variableKeys()) as $problem) {
                    $warnings[] = $problem;
                }

                foreach ($renderer->variablesIn((string) $text) as $name) {
                    if (in_array($name, $type->variableKeys(), true) && trim((string) ($values[$name] ?? '')) === '') {
                        $warnings[] = "A value for {$name} is missing, so it shows as a dash.";
                    }
                }
            }

            $out['subject'] = $subject === null ? null : $renderer->render($subject, $values);
            $out['body'] = $renderer->render($body, $values);

            if ($channel === 'sms') {
                $out['sms'] = SmsCounter::count($out['body']);
            }
        }

        $out['warnings'] = array_values(array_unique($warnings));

        return $out;
    }

    /**
     * One real message to the person editing, through the one door (`Communicator`), so the safety rule and the organisation's mode apply to a test exactly as to any send.
     *
     * The door sends the SAVED wording. A draft that differs from what is saved would be tested as something else than what the person is looking at, so it is refused with
     * "save first" instead of being tested wrongly.
     *
     * @param  array<string, mixed>  $in  subject, body (the draft in the editor)
     * @return array<string, mixed> one result of POST /send
     *
     * @throws Refusal
     */
    public function test(int $tenant, int $userId, string $key, string $channel, array $in, Communicator $communicator): array
    {
        $type = $this->type($key);
        $this->channelOf($type, $channel);

        $saved = $this->templates->effective($tenant, $type->key, $channel);

        if ($saved === null || ($saved['status'] ?? 'active') !== 'active') {
            throw Refusal::conflict('This message is switched off for this way of sending, so there is nothing to test.');
        }

        if (trim((string) ($in['body'] ?? '')) !== trim((string) $saved['body']) || trim((string) ($in['subject'] ?? '')) !== trim((string) ($saved['subject'] ?? ''))) {
            throw Refusal::invalid('Save your changes first. A test is sent with the saved wording, not with what is on the screen.', ['body' => 'Save your changes first. A test is sent with the saved wording.']);
        }

        $values = [];
        foreach ($type->variables as $variable) {
            $values[$variable['key']] = $variable['example'];
        }

        $outcomes = $communicator->send(new MessageRequest(
            $tenant, $type->key, $type->module, [new Recipient(userId: $userId)], $values, 'template-test|' . Str::uuid(), $userId,
        ));

        foreach ($outcomes as $outcome) {
            if ($outcome->channel === $channel) {
                return $outcome->toArray();
            }
        }

        return ($outcomes[0] ?? throw Refusal::conflict('The test could not be made.'))->toArray();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @throws Refusal */
    private function type(string $key): TypeDef
    {
        return MessageTypes::find($key) ?? throw Refusal::notFound('That kind of message was not found.');
    }

    /** @throws Refusal */
    private function channelOf(TypeDef $type, string $channel): void
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw Refusal::notFound('That way of sending was not found.');
        }

        if (! in_array($channel, $type->channels, true)) {
            throw Refusal::invalid('This message is not sent that way.', ['channel' => 'This message is not sent that way.']);
        }
    }

    /** @return array<string, mixed> */
    private function channel(int $tenant, TypeDef $type, string $channel): array
    {
        $effective = $this->templates->effective($tenant, $type->key, $channel);
        $out = [
            'subject' => $effective['subject'] ?? null,
            'body' => (string) ($effective['body'] ?? ''),
            'source' => $effective['source'] ?? 'platform',
            // no wording at all is "not sent this way", the same reading Communicator takes
            'status' => $effective === null ? 'inactive' : (string) $effective['status'],
            'active' => $effective !== null && $effective['status'] === 'active',
            'mandatory' => $type->category === 'mandatory',
            'variables' => $type->variables,
            'action_path' => $effective['action_path'] ?? null,
        ];

        if (in_array($channel, ['sms', 'whatsapp'], true)) {
            $out['compliance'] = array_combine(self::COMPLIANCE, array_map(static fn (string $field): string => (string) ($effective['compliance'][$field] ?? ''), self::COMPLIANCE));
        }

        return $out;
    }

    /**
     * Each problem under the field it is about. A blank written into the subject or the link is reported against that field, because the sentence alone ("'{payload.x}' is not
     * available") does not say which one held it; the rest are placed by what they talk about.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $problems
     * @return array<string, list<string>>
     */
    private function byField(TypeDef $type, string $channel, array $data, array $problems): array
    {
        $renderer = new PlaceholderRenderer();
        $owner = [];

        foreach (['subject' => (string) ($data['subject'] ?? ''), 'action_path' => (string) ($data['action_path'] ?? ''), 'body' => $channel === 'whatsapp' ? '' : (string) $data['body']] as $field => $text) {
            foreach ($renderer->validate($text, $type->variableKeys()) as $problem) {
                $owner[$problem] ??= $field;
            }
        }

        $errors = [];

        foreach ($problems as $problem) {
            $field = $owner[$problem] ?? match (true) {
                $problem === 'This message is not sent on that channel.' => 'channel',
                str_contains($problem, 'subject') => 'subject',
                str_contains($problem, 'WhatsApp text') || str_contains($problem, 'variable name') || str_contains($problem, 'is not a variable') => 'compliance',
                default => 'body',
            };

            $errors[$field][] = $problem;
        }

        return $errors;
    }

    /** @return array<string, string|array<string, string>> */
    private function terms(int $tenant): array
    {
        try {
            return app(TerminologyService::class)->map($tenant, 'en');
        } catch (Throwable) {
            return [];
        }
    }
}
