<?php

namespace App\Domain\Communication\Store;

use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Registry\TypeDef;
use App\Domain\Communication\Template\PlaceholderRenderer;
use App\Domain\Communication\Template\WhatsappParams;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The words of every message (CONTRACT.md sections 1 and 3): the PLATFORM default, and an organisation's own OVERRIDE on top of it.
 *
 * The default of an event notice stays in `g2g_notification_template` where it has always been; the default of a new type is in the registry (MessageTypes). An
 * organisation's override is a row in `g2g_comm_template`, which is empty until somebody customises a message: so nothing changes for anyone on the day this exists.
 * "Reset to the default" deletes the row. An override with status `inactive` means "do not send this channel for this organisation" (the notifier stays silent, exactly as it
 * does for an event with no template).
 *
 * What may be saved: only placeholders the type declares, only `{payload.x}` and `{term:x}` syntax. Stored text is NEVER executed: it is not Blade, not PHP, not a
 * template engine's language; the renderer replaces two kinds of placeholder and nothing else (that is what validate() enforces).
 */
final class Templates
{
    public const TABLE = 'g2g_comm_template';

    private const LIMITS = ['email' => 20000, 'inapp' => 2000, 'sms' => 1000, 'whatsapp' => 1024];

    public static function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    public function override(int $tenantId, string $typeKey, string $channel, string $locale = 'en'): ?object
    {
        if (! self::ready()) {
            return null;
        }

        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)
            ->where('type_key', $typeKey)
            ->where('channel', $channel)
            ->where('locale', $locale)
            ->first() ?: null;
    }

    /** @return array{subject: ?string, body: string, action_path: ?string}|null */
    public function platform(string $typeKey, string $channel, string $locale = 'en'): ?array
    {
        $type = MessageTypes::find($typeKey);

        if ($type !== null && isset($type->defaults[$channel])) {
            return ['subject' => $type->defaults[$channel]['subject'] ?? null, 'body' => $type->defaults[$channel]['body'], 'action_path' => null];
        }

        try {
            $row = DB::table('g2g_notification_template')
                ->where('event_type', $typeKey)->where('channel', $channel)->where('locale', $locale)->where('is_active', true)
                ->first(['subject', 'body', 'action_path']);
        } catch (Throwable) {
            return null;
        }

        return $row ? ['subject' => $row->subject, 'body' => (string) $row->body, 'action_path' => $row->action_path] : null;
    }

    /**
     * What an organisation really sends for one type on one channel, and where those words come from.
     *
     * @return array{source: string, subject: ?string, body: string, action_path: ?string, status: string, version: int, compliance: array<string, mixed>}|null
     */
    public function effective(int $tenantId, string $typeKey, string $channel, string $locale = 'en'): ?array
    {
        $own = $this->override($tenantId, $typeKey, $channel, $locale);

        if ($own !== null) {
            return [
                'source' => 'organisation',
                'subject' => $own->subject,
                'body' => (string) $own->body,
                'action_path' => $own->action_path,
                'status' => (string) $own->status,
                'version' => (int) $own->version,
                'compliance' => [
                    'dlt_entity_id' => $own->dlt_entity_id, 'dlt_header' => $own->dlt_header, 'dlt_template_id' => $own->dlt_template_id,
                    'wa_template_name' => $own->wa_template_name, 'wa_category' => $own->wa_category, 'wa_language' => $own->wa_language,
                    'wa_approval' => $own->wa_approval, 'wa_params' => $own->wa_params,
                ],
            ];
        }

        $platform = $this->platform($typeKey, $channel, $locale);

        return $platform === null ? null : $platform + ['source' => 'platform', 'status' => 'active', 'version' => 0, 'compliance' => []];
    }

    /**
     * Saves an organisation's override. Returns the stored row as `effective()` would.
     *
     * @param  array<string, mixed>  $data  subject, body, action_path, status, dlt_*, wa_*
     *
     * @throws TemplateInvalid
     */
    public function save(int $tenantId, TypeDef $type, string $channel, array $data, ?int $userId, string $locale = 'en'): array
    {
        $problems = $this->problems($type, $channel, $data);

        if ($problems !== []) {
            throw new TemplateInvalid($problems);
        }

        $now = Ledger::nowUtc();
        $columns = [
            'subject' => isset($data['subject']) ? trim((string) $data['subject']) : null,
            'body' => trim((string) $data['body']),
            'action_path' => isset($data['action_path']) && trim((string) $data['action_path']) !== '' ? trim((string) $data['action_path']) : null,
            'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
            'dlt_entity_id' => $this->text($data, 'dlt_entity_id', 40),
            'dlt_header' => $this->text($data, 'dlt_header', 20),
            'dlt_template_id' => $this->text($data, 'dlt_template_id', 40),
            'wa_template_name' => $this->text($data, 'wa_template_name', 80),
            'wa_category' => $this->text($data, 'wa_category', 16),
            'wa_language' => $this->text($data, 'wa_language', 10),
            'wa_approval' => $this->text($data, 'wa_approval', 12),
            'wa_params' => $this->text($data, 'wa_params', 500),
            'updated_by' => $userId,
            'updated_at' => $now,
        ];

        $key = ['sub_institute_id' => $tenantId, 'type_key' => $type->key, 'channel' => $channel, 'locale' => $locale];
        $existing = DB::table(self::TABLE)->where($key)->first(['id', 'version']);

        if ($existing) {
            DB::table(self::TABLE)->where('id', $existing->id)->update($columns + ['version' => (int) $existing->version + 1]);
        } else {
            DB::table(self::TABLE)->insert($key + $columns + ['version' => 1, 'created_at' => $now]);
        }

        return $this->effective($tenantId, $type->key, $channel, $locale) ?? [];
    }

    /** Back to the platform default. True when there was an override to remove. */
    public function reset(int $tenantId, string $typeKey, string $channel, string $locale = 'en'): bool
    {
        if (! self::ready()) {
            return false;
        }

        return DB::table(self::TABLE)
            ->where('sub_institute_id', $tenantId)->where('type_key', $typeKey)->where('channel', $channel)->where('locale', $locale)
            ->delete() > 0;
    }

    /** @return array<string, bool> "type|channel" => true for every override this organisation has */
    public function customised(int $tenantId): array
    {
        if (! self::ready()) {
            return [];
        }

        $out = [];

        foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenantId)->get(['type_key', 'channel']) as $row) {
            $out[$row->type_key . '|' . $row->channel] = true;
        }

        return $out;
    }

    /** @return list<string> */
    private function problems(TypeDef $type, string $channel, array $data): array
    {
        $problems = [];
        $body = trim((string) ($data['body'] ?? ''));
        $subject = trim((string) ($data['subject'] ?? ''));

        if (! in_array($channel, $type->channels, true)) {
            $problems[] = 'This message is not sent on that channel.';
        }

        if ($body === '') {
            $problems[] = 'The message cannot be empty.';
        }

        if (mb_strlen($body) > (self::LIMITS[$channel] ?? 2000)) {
            $problems[] = 'The message is too long for this channel.';
        }

        if (in_array($channel, ['email', 'inapp'], true) && $subject === '') {
            $problems[] = 'Please give the message a subject.';
        }

        if (mb_strlen($subject) > 255) {
            $problems[] = 'The subject is too long (at most 255 characters).';
        }

        $renderer = new PlaceholderRenderer();

        // A WhatsApp body is NOT written with {payload.x} blanks. WhatsApp only sends a template that Meta approved beforehand, whose blanks are numbered {{1}}, {{2}}: that is
        // exactly what PlaceholderRenderer::validate() refuses ('{{' is code-looking text), so the body is checked by WhatsappParams instead, and the variables that fill the blanks
        // (`wa_params`, in order) are checked against the type's own variables here. (Found 14 Dec evening: before this, no WhatsApp body with a blank could ever be saved.)
        $texts = $channel === 'whatsapp' ? [$subject, (string) ($data['action_path'] ?? '')] : [$subject, $body, (string) ($data['action_path'] ?? '')];

        foreach ($texts as $text) {
            foreach ($renderer->validate($text, $type->variableKeys()) as $problem) {
                $problems[] = $problem;
            }
        }

        if ($channel === 'whatsapp') {
            $keys = (string) ($data['wa_params'] ?? '');

            foreach (WhatsappParams::check($body, $keys) as $problem) {
                $problems[] = $problem;
            }

            foreach (array_filter(array_map('trim', explode(',', $keys)), 'strlen') as $key) {
                if (! in_array($key, $type->variableKeys(), true)) {
                    $problems[] = "'{$key}' is not a variable of this message" . ($type->variableKeys() === [] ? '.' : '. The variables it has are: ' . implode(', ', $type->variableKeys()) . '.');
                }
            }
        }

        return array_values(array_unique($problems));
    }

    private function text(array $data, string $key, int $max): ?string
    {
        $value = isset($data[$key]) ? trim((string) $data[$key]) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
