<?php

namespace App\Domain\Communication\Api;

use App\Support\MailSenderModules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Creates, changes and removes the accounts of ONE organisation (CONTRACT.md 9a), through the SAME stores and the SAME rules the existing screens write with, without calling their
 * HTTP methods:
 *
 *   e-mail    `smtp_details`, as `Api\Organization\DeliveryController` store / update / destroy do (one mailbox per module, the password encrypted, never read back);
 *   SMS       the vault row in `g2g_integration_credentials` (`Crypt::encryptString(json)`) AND the legacy `sms_api_details` row where that table exists, as `storeSms` does;
 *   WhatsApp  the vault row AND the legacy `whatapp_user_details` row where it exists, as `storeWhatsapp` does (and the removed Platform Services Integrations screen did).
 *
 * SECRETS ARE WRITE-ONLY. A password, a gateway key (`pram`), an access token or an app secret that is left out or empty on a change keeps the stored one; no sentence a person reads
 * is ever built from one; a value is encrypted before it is stored and decrypted only to be merged or tested, never to be answered. The WhatsApp merge differs from `storeWhatsapp`
 * in one way on purpose: that writer replaces the whole vault entry and so DROPS an app secret saved earlier (which the delivery-report webhook needs); this one merges onto what is there.
 *
 * Every method takes the organisation from its caller (the token's scope) and an account that is not that organisation's is "not found".
 */
final class AccountWriter
{
    private const VAULT = 'g2g_integration_credentials';

    private const MESSAGES = [
        'required' => 'Please fill in :attribute.',
        'email' => ':attribute does not look like an e-mail address.',
        'integer' => ':attribute must be a whole number.',
        'port.min' => 'The port must be a number from 1 to 65535.',
        'port.max' => 'The port must be a number from 1 to 65535.',
        'max.string' => ':attribute is too long (at most :max characters).',
        'min.string' => 'Please fill in :attribute.',
        'regex' => ':attribute is not written the way it should be.',
        'in' => ':attribute must be on or off.',
    ];

    private const NAMES = [
        'label' => 'a name for this mailbox', 'module_key' => 'the module', 'from_address' => 'the sender e-mail address', 'from_name' => 'the sender name', 'server' => 'the mail server',
        'port' => 'the port', 'password' => 'the password',
        'url' => 'the gateway address', 'pram' => 'the gateway key', 'mobile_var' => 'the mobile-number setting', 'text_var' => 'the message-text setting', 'last_var' => 'the extra setting',
        'user_whatsapp_no' => 'the WhatsApp number', 'phone_number_id' => 'the phone number id', 'access_token' => 'the access token', 'api_version' => 'the version',
        'app_secret' => 'the app secret', 'webhook_verify_token' => 'the verify token', 'is_active' => 'the switch',
    ];

    /**
     * @param  array<string, mixed>  $fields
     * @return string the key of the new account (`smtp:12`, `sms:6`, `whatsapp:6`)
     *
     * @throws Refusal
     */
    public function create(int $tenant, ?int $userId, string $channel, ?string $label, array $fields): string
    {
        return match ($channel) {
            'email' => $this->createEmail($tenant, $userId, $label, $fields),
            'sms' => $this->createSms($tenant, $userId, $fields),
            'whatsapp' => $this->createWhatsapp($tenant, $userId, $fields),
            default => throw Refusal::invalid('That kind of account cannot be added here.', ['channel' => 'Choose e-mail, text message or WhatsApp.']),
        };
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws Refusal
     */
    public function update(int $tenant, ?int $userId, string $key, ?string $label, array $fields): void
    {
        [$kind, $id] = $this->parse($tenant, $key);

        match ($kind) {
            'smtp' => $this->updateEmail($tenant, $userId, $id, $label, $fields),
            'sms' => $this->updateSms($tenant, $userId, $fields),
            'whatsapp' => $this->updateWhatsapp($tenant, $userId, $fields),
        };
    }

    /** @throws Refusal */
    public function remove(int $tenant, string $key): void
    {
        [$kind, $id] = $this->parse($tenant, $key);

        if ($kind === 'smtp') {
            // A real delete and not a soft one, as DeliveryController::destroy does and for its reason: the unique key on (organisation, module) ignores `deleted_at`, so a
            // soft-deleted mailbox would block adding a new one for the same module with a raw "duplicate entry".
            DB::table('smtp_details')->where('id', $id)->where('sub_institute_id', $tenant)->delete();

            return;
        }

        $legacy = $kind === 'sms' ? 'sms_api_details' : 'whatapp_user_details';

        if (Schema::hasTable($legacy)) {
            DB::table($legacy)->where('sub_institute_id', $tenant)->delete();
        }

        DB::table(self::VAULT)->where('sub_institute_id', $tenant)->where('provider_key', $kind)->delete();
    }

    /**
     * An account key into [kind, id], for an account that is THIS organisation's and is one these writers manage. Anything else is "not found": a key of another organisation
     * (`smtp:7` of somebody else, `sms:` or `whatsapp:` with another organisation's number) must read exactly like a key that does not exist.
     *
     * @return array{0: string, 1: int}
     *
     * @throws Refusal
     */
    public function parse(int $tenant, string $key): array
    {
        $notFound = Refusal::notFound('That account was not found.');

        if (preg_match('/^(smtp|sms|whatsapp|google):(\d+)$/', $key, $m) !== 1) {
            throw $notFound;
        }

        $id = (int) $m[2];

        $own = match ($m[1]) {
            'smtp' => DB::table('smtp_details')->where('id', $id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists(),
            'sms' => $id === $tenant && self::currentSms($tenant) !== null,
            'whatsapp' => $id === $tenant && self::currentWhatsapp($tenant) !== null,
            default => $this->googleIsOwn($tenant, $id),
        };

        if (! $own) {
            throw $notFound;
        }

        if ($m[1] === 'google') {
            throw Refusal::conflict('This account belongs to the person who connected it. Only they can change or remove it.');
        }

        return [$m[1], $id];
    }

    // ── the stores, as the existing senders read them ───────────────────────────────────────────────────────────────────────────────

    /**
     * What an organisation's SMS gateway is, WITH its key: the vault first, then the legacy table (the order `TenantSmsGateway::resolve` uses). Internal: a caller must pick the
     * non-secret keys out of it and never answer with the whole array.
     *
     * @return array<string, mixed>|null
     */
    public static function currentSms(int $tenant): ?array
    {
        $vault = self::vaultConfig($tenant, 'sms');

        if (! empty($vault['url']) && ! empty($vault['mobile_var']) && ! empty($vault['text_var'])) {
            return $vault;
        }

        try {
            if (Schema::hasTable('sms_api_details')) {
                $legacy = DB::table('sms_api_details')->where('sub_institute_id', $tenant)->first();

                if ($legacy && ! empty($legacy->url)) {
                    return [
                        'url' => $legacy->url, 'pram' => $legacy->pram ?? '', 'mobile_var' => $legacy->mobile_var ?? '', 'text_var' => $legacy->text_var ?? '', 'last_var' => $legacy->last_var ?? '',
                    ] + ($vault['test_mobile_number'] ?? null ? ['test_mobile_number' => $vault['test_mobile_number']] : []);
                }
            }
        } catch (Throwable) {
            // a host without the legacy table has only the vault
        }

        return null;
    }

    /**
     * The WhatsApp account (the vault is the only place `TenantWhatsappCloud::resolve` reads), WITH its token. Internal, like currentSms().
     *
     * @return array<string, mixed>|null
     */
    public static function currentWhatsapp(int $tenant): ?array
    {
        $vault = self::vaultConfig($tenant, 'whatsapp');

        return trim((string) ($vault['access_token'] ?? '')) !== '' && trim((string) ($vault['phone_number_id'] ?? '')) !== '' ? $vault : null;
    }

    /** The switch of the SMS and WhatsApp screens: off when the legacy row says 0 or the vault entry says inactive. */
    public static function isActive(int $tenant, string $provider): bool
    {
        try {
            $legacy = $provider === 'sms' ? 'sms_api_details' : 'whatapp_user_details';

            if (Schema::hasTable($legacy) && Schema::hasColumn($legacy, 'is_active')) {
                $value = DB::table($legacy)->where('sub_institute_id', $tenant)->value('is_active');

                if ($value !== null && (int) $value === 0) {
                    return false;
                }
            }

            return DB::table(self::VAULT)->where('sub_institute_id', $tenant)->where('provider_key', $provider)->value('status') !== 'inactive';
        } catch (Throwable) {
            return true;
        }
    }

    /** @return array<string, mixed> */
    private static function vaultConfig(int $tenant, string $provider): array
    {
        try {
            $encrypted = DB::table(self::VAULT)->where('sub_institute_id', $tenant)->where('provider_key', $provider)->value('config');

            return $encrypted ? (json_decode(Crypt::decryptString((string) $encrypted), true) ?: []) : [];
        } catch (Throwable) {
            // a value saved under an application key that has since been replaced cannot be read: it is treated as empty, never as an error that prints
            return [];
        }
    }

    // ── e-mail ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $fields */
    private function createEmail(int $tenant, ?int $userId, ?string $label, array $fields): string
    {
        $data = $this->check($fields + ['label' => $label], [
            'label' => ['required', 'string', 'max:191'],
            'module_key' => ['required', 'string', 'max:60', $this->knownModule(...)],
            'from_address' => ['required', 'email:filter', 'max:191'],
            'from_name' => ['nullable', 'string', 'max:191'],
            'server' => ['required', 'string', 'max:191'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'password' => ['required', 'string', 'min:1', 'max:191'],
        ]);

        if ($this->moduleTaken($tenant, $data['module_key'])) {
            throw Refusal::invalid('Nothing was saved.', ['module_key' => 'This organisation already has a mailbox for that module. Edit the existing one instead.']);
        }

        try {
            $id = DB::table('smtp_details')->insertGetId([
                'label' => $data['label'],
                'module_key' => $data['module_key'],
                'gmail' => $data['from_address'],
                'from_name' => $data['from_name'] ?? null,
                'server_address' => $data['server'],
                'port' => (string) $data['port'],
                'password' => Crypt::encryptString($data['password']),
                'sub_institute_id' => $tenant,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // two submits at once: the unique key is the real guarantee, this only makes its refusal a sentence
            throw Refusal::invalid('Nothing was saved.', ['module_key' => 'This organisation already has a mailbox for that module. Edit the existing one instead.']);
        }

        return 'smtp:' . $id;
    }

    /** @param  array<string, mixed>  $fields */
    private function updateEmail(int $tenant, ?int $userId, int $id, ?string $label, array $fields): void
    {
        $existing = DB::table('smtp_details')->where('id', $id)->where('sub_institute_id', $tenant)->first(['module_key']);

        if (array_key_exists('is_active', $fields)) {
            throw Refusal::invalid('Nothing was saved.', ['is_active' => 'A mailbox cannot be switched off. Edit it or remove it.']);
        }

        if (isset($fields['module_key']) && $fields['module_key'] !== $existing->module_key) {
            throw Refusal::invalid('Nothing was saved.', ['module_key' => 'The module of a mailbox cannot be changed. Remove it and add a new one.']);
        }

        // an empty password is "keep the one that is saved", not "blank the password"
        if (array_key_exists('password', $fields) && trim((string) $fields['password']) === '') {
            unset($fields['password']);
        }

        if ($label !== null) {
            $fields['label'] = $label;
        }

        $data = $this->check($fields, [
            'label' => ['sometimes', 'required', 'string', 'max:191'],
            'from_address' => ['sometimes', 'required', 'email:filter', 'max:191'],
            'from_name' => ['sometimes', 'nullable', 'string', 'max:191'],
            'server' => ['sometimes', 'required', 'string', 'max:191'],
            'port' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'password' => ['sometimes', 'string', 'min:1', 'max:191'],
        ]);

        $set = [];
        foreach (['label' => 'label', 'from_address' => 'gmail', 'from_name' => 'from_name', 'server' => 'server_address'] as $field => $column) {
            if (array_key_exists($field, $data)) {
                $set[$column] = $data[$field];
            }
        }
        if (array_key_exists('port', $data)) {
            $set['port'] = (string) $data['port'];
        }
        if (array_key_exists('password', $data)) {
            $set['password'] = Crypt::encryptString($data['password']);
        }

        DB::table('smtp_details')->where('id', $id)->where('sub_institute_id', $tenant)->update($set + ['updated_by' => $userId, 'updated_at' => now()]);
    }

    // ── SMS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $fields */
    private function createSms(int $tenant, ?int $userId, array $fields): string
    {
        if (self::currentSms($tenant) !== null) {
            throw Refusal::invalid('Nothing was saved.', ['channel' => 'This organisation already has an SMS gateway. Edit it instead.']);
        }

        $data = $this->check($fields, [
            'url' => ['required', 'string', 'max:2000', 'regex:#^https?://#i'],
            'pram' => ['required', 'string', 'max:500'],
            'mobile_var' => ['required', 'string', 'max:255'],
            'text_var' => ['required', 'string', 'max:255'],
            'last_var' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'in:0,1'],
        ]);

        $this->putSms($tenant, $userId, $data, (int) ($data['is_active'] ?? 1) === 1);

        return 'sms:' . $tenant;
    }

    /** @param  array<string, mixed>  $fields */
    private function updateSms(int $tenant, ?int $userId, array $fields): void
    {
        $current = self::currentSms($tenant) ?? [];

        if (array_key_exists('pram', $fields) && trim((string) $fields['pram']) === '') {
            unset($fields['pram']);
        }

        $data = $this->check($fields, [
            'url' => ['sometimes', 'required', 'string', 'max:2000', 'regex:#^https?://#i'],
            'pram' => ['sometimes', 'string', 'max:500'],
            'mobile_var' => ['sometimes', 'required', 'string', 'max:255'],
            'text_var' => ['sometimes', 'required', 'string', 'max:255'],
            'last_var' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'in:0,1'],
        ]);

        $active = array_key_exists('is_active', $data) ? (int) $data['is_active'] === 1 : self::isActive($tenant, 'sms');

        if (array_keys($data) === ['is_active']) {
            $this->setActive($tenant, 'sms', $active);

            return;
        }

        $this->putSms($tenant, $userId, array_replace($current, $data), $active);
    }

    /** @param  array<string, mixed>  $config  url, pram, mobile_var, text_var, last_var (and the test number the older screen kept in the vault) */
    private function putSms(int $tenant, ?int $userId, array $config, bool $active): void
    {
        $now = now();
        $config = [
            'url' => trim((string) $config['url']), 'pram' => trim((string) $config['pram']), 'mobile_var' => trim((string) $config['mobile_var']),
            'text_var' => trim((string) $config['text_var']), 'last_var' => trim((string) ($config['last_var'] ?? '')),
            'test_mobile_number' => trim((string) ($config['test_mobile_number'] ?? '')),
        ];

        if (Schema::hasTable('sms_api_details')) {
            DB::table('sms_api_details')->updateOrInsert(['sub_institute_id' => $tenant], [
                'url' => $config['url'], 'pram' => $config['pram'], 'mobile_var' => $config['mobile_var'], 'text_var' => $config['text_var'], 'last_var' => $config['last_var'],
                'is_active' => $active ? 1 : 0, 'updated_at' => $now,
            ]);
        }

        $this->putVault($tenant, $userId, 'sms', $config, $active);
    }

    // ── WhatsApp ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $fields */
    private function createWhatsapp(int $tenant, ?int $userId, array $fields): string
    {
        if (self::currentWhatsapp($tenant) !== null) {
            throw Refusal::invalid('Nothing was saved.', ['channel' => 'This organisation already has a WhatsApp number. Edit it instead.']);
        }

        $data = $this->check($fields, $this->whatsappRules(true));

        $this->putWhatsapp($tenant, $userId, $data, (int) ($data['is_active'] ?? 1) === 1);

        return 'whatsapp:' . $tenant;
    }

    /** @param  array<string, mixed>  $fields */
    private function updateWhatsapp(int $tenant, ?int $userId, array $fields): void
    {
        $current = self::currentWhatsapp($tenant) ?? [];

        foreach (['access_token', 'app_secret', 'webhook_verify_token'] as $secret) {
            if (array_key_exists($secret, $fields) && trim((string) $fields[$secret]) === '') {
                unset($fields[$secret]);
            }
        }

        $data = $this->check($fields, $this->whatsappRules(false));
        $active = array_key_exists('is_active', $data) ? (int) $data['is_active'] === 1 : self::isActive($tenant, 'whatsapp');

        if (array_keys($data) === ['is_active']) {
            $this->setActive($tenant, 'whatsapp', $active);

            return;
        }

        $this->putWhatsapp($tenant, $userId, array_replace($current, $data), $active);
    }

    /** @return array<string, list<mixed>> */
    private function whatsappRules(bool $creating): array
    {
        $required = $creating ? ['required'] : ['sometimes', 'required'];

        return [
            'user_whatsapp_no' => [...$required, 'string', 'max:20'],
            'phone_number_id' => [...$required, 'string', 'max:191', 'regex:/^\d+$/'],
            'access_token' => [...$required, 'string', 'max:1000'],
            'api_version' => ['sometimes', 'nullable', 'string', 'regex:/^v\d+\.\d+$/'],
            'app_secret' => ['sometimes', 'string', 'max:255'],
            'webhook_verify_token' => ['sometimes', 'string', 'max:255'],
            'is_active' => ['sometimes', 'in:0,1'],
        ];
    }

    /** @param  array<string, mixed>  $config */
    private function putWhatsapp(int $tenant, ?int $userId, array $config, bool $active): void
    {
        $now = now();
        $token = trim((string) ($config['access_token'] ?? ''));
        $number = trim((string) ($config['user_whatsapp_no'] ?? ''));
        $phoneId = trim((string) ($config['phone_number_id'] ?? ''));

        if ($token === '' || $number === '' || $phoneId === '') {
            throw Refusal::invalid('Nothing was saved.', ['access_token' => 'An access token is needed the first time you set this up.']);
        }

        // merged onto what is saved, so an app secret saved earlier survives a change of number
        $vault = array_replace(self::vaultConfig($tenant, 'whatsapp'), array_filter([
            'user_whatsapp_no' => $number, 'phone_number_id' => $phoneId, 'access_token' => $token,
            'api_version' => trim((string) ($config['api_version'] ?? '')) ?: 'v25.0',
            'app_secret' => trim((string) ($config['app_secret'] ?? '')), 'webhook_verify_token' => trim((string) ($config['webhook_verify_token'] ?? '')),
        ], static fn ($value): bool => $value !== ''));

        if (Schema::hasTable('whatapp_user_details')) {
            $row = [
                'user_whatsapp_no' => $number, 'cloud_api_phone_number_id' => $phoneId, 'cloud_api_access_token' => $token, 'api_type' => 'cloud_api', 'updated_at' => $now,
            ] + (Schema::hasColumn('whatapp_user_details', 'is_active') ? ['is_active' => $active ? 1 : 0] : []);

            if (DB::table('whatapp_user_details')->where('sub_institute_id', $tenant)->exists()) {
                DB::table('whatapp_user_details')->where('sub_institute_id', $tenant)->update($row);
            } else {
                DB::table('whatapp_user_details')->insert($row + [
                    'sub_institute_id' => $tenant, 'user_whatsapp_sid' => '', 'user_whatsapp_token' => '', 'created_by' => $userId, 'created_by_name' => $this->nameOf($userId), 'created_at' => $now,
                ]);
            }
        }

        $this->putVault($tenant, $userId, 'whatsapp', $vault, $active);
    }

    // ── shared ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The Activate / Deactivate switch of the SMS and WhatsApp screens, written where both of the old screens write it. */
    private function setActive(int $tenant, string $provider, bool $active): void
    {
        $legacy = $provider === 'sms' ? 'sms_api_details' : 'whatapp_user_details';

        if (Schema::hasTable($legacy) && Schema::hasColumn($legacy, 'is_active')) {
            DB::table($legacy)->where('sub_institute_id', $tenant)->update(['is_active' => $active ? 1 : 0, 'updated_at' => now()]);
        }

        DB::table(self::VAULT)->where('sub_institute_id', $tenant)->where('provider_key', $provider)->update(['status' => $active ? 'configured' : 'inactive', 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $config */
    private function putVault(int $tenant, ?int $userId, string $provider, array $config, bool $active): void
    {
        $now = now();
        $values = [
            'status' => $active ? 'configured' : 'inactive',
            'config' => Crypt::encryptString((string) json_encode($config)),
            // a save makes the last test out of date: the fields it described have just changed
            'last_tested_at' => null,
            'last_test_message' => null,
            'updated_by' => $userId,
            'updated_at' => $now,
        ];

        $where = DB::table(self::VAULT)->where('sub_institute_id', $tenant)->where('provider_key', $provider);

        if ($where->exists()) {
            $where->update($values);

            return;
        }

        DB::table(self::VAULT)->insert($values + ['sub_institute_id' => $tenant, 'provider_key' => $provider, 'created_by' => $userId, 'created_at' => $now]);
    }

    private function moduleTaken(int $tenant, string $module): bool
    {
        return DB::table('smtp_details')->where('sub_institute_id', $tenant)->where('module_key', $module)->whereNull('deleted_at')->exists();
    }

    private function googleIsOwn(int $tenant, int $id): bool
    {
        try {
            return Schema::hasTable('g2g_comm_account') && DB::table('g2g_comm_account')->where('id', $id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function nameOf(?int $userId): string
    {
        try {
            $user = $userId === null ? null : DB::table('tbluser')->where('id', $userId)->first(['first_name', 'last_name']);

            return $user === null ? '' : trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
        } catch (Throwable) {
            return '';
        }
    }

    /** @param  string  $attribute  @param  mixed  $value */
    private function knownModule(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || ! MailSenderModules::isValid($value)) {
            $fail('That is not a module a mailbox can be added for.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>
     *
     * @throws Refusal
     */
    private function check(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules, self::MESSAGES, self::NAMES);

        if ($validator->fails()) {
            throw Refusal::invalid('Nothing was saved. Please check what is marked below.', $validator->errors()->toArray());
        }

        return $validator->validated();
    }
}
