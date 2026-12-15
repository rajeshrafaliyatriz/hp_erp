<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Seam\Redact;
use App\Support\MailSenderModules;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The accounts of one organisation as the Accounts tab reads them (`GET /accounts`, and the one row every write answers with): `AccountDirectory`'s rows plus what the caller may do
 * to each, plus the NON-SECRET settings of each one so an edit form can start from what is saved.
 *
 * NOTHING SECRET LEAVES HERE, by construction and not by luck: a row is built by naming the keys that go out (never by removing the ones that must not), the gateway key (`pram`),
 * every password, token and app secret are never read into the row, and the text of an error (which comes from a provider and may repeat an address, a number or a key) is
 * passed through `Redact::text` again on its way out even though the writers already did.
 */
final class AccountView
{
    public function __construct(private readonly AccountDirectory $directory = new AccountDirectory())
    {
    }

    /**
     * @param  array{view: bool, add: bool, edit: bool, delete: bool}  $can
     * @return array<string, mixed>
     */
    public function list(int $tenant, string $zone, array $can): array
    {
        $rows = $this->directory->rows($tenant, $zone);
        $fields = $this->fieldsOf($tenant);

        return [
            'accounts' => array_map(fn (array $row): array => $this->present($row, $can, $fields[$row['key']] ?? null), $rows),
            'other_connections' => $this->directory->otherConnections($tenant),
            'options' => [
                'email_modules' => array_map(
                    fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'taken' => $this->moduleTaken($tenant, $key)],
                    array_keys(MailSenderModules::OPTIONS),
                    array_values(MailSenderModules::OPTIONS),
                ),
                'channels' => AccountDirectory::CHANNELS,
            ],
            'can' => $can,
        ];
    }

    /**
     * @param  array{view: bool, add: bool, edit: bool, delete: bool}  $can
     * @return array<string, mixed>|null
     */
    public function one(int $tenant, string $key, string $zone, array $can): ?array
    {
        foreach ($this->directory->rows($tenant, $zone) as $row) {
            if ($row['key'] === $key) {
                return $this->present($row, $can, $this->fieldsOf($tenant)[$key] ?? null);
            }
        }

        return null;
    }

    /**
     * The accounts that belong to this ONE person (their own Google sign-in, once they have connected one), as rows limited to them. They can look and nothing else here.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(int $tenant, int $user, string $zone): array
    {
        $none = ['view' => true, 'add' => false, 'edit' => false, 'delete' => false];

        return array_values(array_map(
            fn (array $row): array => $this->present($row, $none, null),
            array_filter($this->directory->rows($tenant, $zone), static fn (array $row): bool => $row['owner_user_id'] === $user),
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{view: bool, add: bool, edit: bool, delete: bool}  $can
     * @param  array<string, mixed>|null  $fields
     * @return array<string, mixed>
     */
    private function present(array $row, array $can, ?array $fields): array
    {
        // an account that belongs to a person, or to the platform, is managed by its owner: these writers do not touch it
        $managedHere = in_array($row['channel'], AccountDirectory::CHANNELS, true) && in_array(strstr((string) $row['key'], ':', true), ['smtp', 'sms', 'whatsapp'], true);

        return [
            'key' => $row['key'],
            'channel' => $row['channel'],
            'driver' => $row['driver'],
            'label' => $row['label'],
            'owner' => $row['owner'],
            'identity' => $row['identity'] === '' ? null : $row['identity'],
            'state' => $row['state'],
            'state_label' => $row['state_label'],
            'state_sentence' => (string) Redact::text($row['state_sentence'], 500),
            'last_ok_at' => $this->iso($row['last_ok_at']),
            'last_ok_at_label' => $row['last_ok_at_label'],
            'last_error_sentence' => $row['last_error_sentence'] === null ? null : Redact::text($row['last_error_sentence'], 500),
            'sent_7d' => $row['sent_7d'],
            'used_by' => $row['used_by'],
            'can' => [
                'edit' => $managedHere && $can['edit'],
                'test' => $managedHere && $can['edit'],
                'disable' => $managedHere && $can['edit'] && in_array($row['channel'], ['sms', 'whatsapp'], true),
                'delete' => $managedHere && $can['delete'],
            ],
            'fields' => $fields,
        ];
    }

    /**
     * The settings a form may start from, by account key. Only what is not secret: never a password, the gateway key (`pram`), an access token, an app secret, and for the SMS
     * gateway not even the address, which may carry a key in its query string and would then be saved back as it was read.
     *
     * @return array<string, array<string, mixed>>
     */
    private function fieldsOf(int $tenant): array
    {
        $out = [];

        try {
            foreach (DB::table('smtp_details')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->get(['id', 'module_key', 'gmail', 'from_name', 'server_address', 'port']) as $r) {
                $out['smtp:' . $r->id] = [
                    'module_key' => (string) $r->module_key, 'from_address' => (string) $r->gmail, 'from_name' => (string) ($r->from_name ?? ''),
                    'server' => (string) $r->server_address, 'port' => $r->port === null ? null : (int) $r->port,
                ];
            }
        } catch (Throwable) {
            // no table, no mailboxes
        }

        $sms = AccountWriter::currentSms($tenant);
        if ($sms !== null) {
            $out['sms:' . $tenant] = [
                'mobile_var' => (string) ($sms['mobile_var'] ?? ''), 'text_var' => (string) ($sms['text_var'] ?? ''), 'last_var' => (string) ($sms['last_var'] ?? ''),
                'is_active' => AccountWriter::isActive($tenant, 'sms') ? 1 : 0,
            ];
        }

        $wa = AccountWriter::currentWhatsapp($tenant);
        if ($wa !== null) {
            $out['whatsapp:' . $tenant] = [
                'user_whatsapp_no' => (string) ($wa['user_whatsapp_no'] ?? ''), 'phone_number_id' => (string) ($wa['phone_number_id'] ?? ''),
                'api_version' => (string) ($wa['api_version'] ?? 'v25.0'), 'is_active' => AccountWriter::isActive($tenant, 'whatsapp') ? 1 : 0,
            ];
        }

        return $out;
    }

    private function moduleTaken(int $tenant, string $module): bool
    {
        try {
            return DB::table('smtp_details')->where('sub_institute_id', $tenant)->where('module_key', $module)->whereNull('deleted_at')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function iso(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return null;
        }
    }
}
