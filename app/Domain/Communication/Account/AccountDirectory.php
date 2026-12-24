<?php

namespace App\Domain\Communication\Account;

use App\Domain\Communication\Core\When;
use App\Domain\Communication\Resolve\AccountInfo;
use App\Domain\Communication\Store\Ledger;
use App\Services\Platform\PlatformRegistry;
use App\Services\Sms\TenantSmsGateway;
use App\Services\Whatsapp\TenantWhatsappCloud;
use App\Support\MailSenderModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Every account an organisation can send through, as ONE list (CONTRACT.md section 3.2).
 *
 * THIS IS AN ADAPTER, NOT A COPY. The mailboxes, SMS gateways and WhatsApp numbers that exist today stay in `smtp_details`, the Integrations vault
 * (`g2g_integration_credentials`), `sms_api_details` and `whatapp_user_details`, and are read here through the SAME readers the real senders use (`MailSender::resolveRow`
 * semantics, `TenantSmsGateway::resolve`, `TenantWhatsappCloud::resolve`). Only the Google send driver has a table of its own (`g2g_comm_account`). Reading through the
 * senders' own resolvers is the point: a second reader could say "connected" about an account the real sender would not use.
 *
 * No credential leaves this class. A row carries an `identity` a person can recognise (an address, a gateway host, the last digits of a phone-number id) and never a
 * password, token or gateway key.
 *
 * What "connected" means, said plainly: SAVED, and the last real attempt (a send or a Test) did not fail. Nobody ever tested most of today's mailboxes; the sentence says so
 * ("Saved. It has not been used or tested yet.") instead of claiming it works.
 */
final class AccountDirectory
{
    public const CHANNELS = ['email', 'sms', 'whatsapp'];

    /** The short word on the state chip (CONTRACT.md section 9b); `state_sentence` is the long form. */
    public const STATE_LABELS = ['connected' => 'Ready', 'needs_attention' => 'Needs attention', 'needs_reconnect' => 'Reconnect needed', 'disabled' => 'Switched off'];

    /**
     * @return list<array<string, mixed>> rows ready for the API, minus `can` (the controller adds the caller's rights)
     */
    public function rows(int $tenant, string $zone = When::DEFAULT_ZONE): array
    {
        $health = $this->health($tenant);
        $sent = $this->sentLastSevenDays($tenant);
        $rows = [...$this->smtpRows($tenant), ...$this->smsRows($tenant), ...$this->whatsappRows($tenant), ...$this->googleRows($tenant)];

        foreach ($rows as &$row) {
            $h = $health[$row['key']] ?? null;
            // what the SAVED configuration says; a failed attempt only changes the words a person reads (below), never whether the resolver may try again
            $row['base_state'] = $row['state'];
            [$row['state'], $row['state_sentence']] = $this->stateOf($row['state'], $h);
            $row['state_label'] = self::STATE_LABELS[$row['state']] ?? 'Needs attention';
            $row['last_ok_at'] = $h->last_ok_at ?? null;
            $row['last_ok_at_label'] = When::label($row['last_ok_at'], $zone);
            $row['last_error_sentence'] = $this->failedAfterLastSuccess($h) ? (string) $h->last_error : null;
            $row['sent_7d'] = (int) ($sent[$row['key']] ?? 0);
        }
        unset($row);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenant, string $key): ?array
    {
        foreach ($this->rows($tenant) as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * What the resolver is allowed to know about the organisation's accounts. With `$inheritFromParent` the parent organisation's DEFAULT accounts are added, flagged,
     * so the resolver names them in the trace ("used the group's mailbox") and a screen can show where a message really left from.
     *
     * @return list<AccountInfo>
     */
    public function infos(int $tenant, bool $inheritFromParent = false): array
    {
        $infos = [];

        foreach ($this->rows($tenant) as $row) {
            $infos[] = $this->info($row, false);
        }

        $parent = $inheritFromParent ? $this->parentOf($tenant) : null;

        if ($parent !== null) {
            foreach ($this->rows($parent) as $row) {
                if ($row['is_default'] && in_array($row['channel'], self::CHANNELS, true)) {
                    $infos[] = $this->info($row, true);
                }
            }
        }

        return $infos;
    }

    /** The organisation above this one, or null. */
    public function parentOf(int $tenant): ?int
    {
        try {
            $parent = (int) DB::table('school_setup')->where('id', $tenant)->value('parent_sub_institute_id');
        } catch (Throwable) {
            return null;
        }

        return $parent > 0 && $parent !== $tenant ? $parent : null;
    }

    /**
     * The declared connections that are not communication (Gemini, n8n, calendar, partners), as one small read-only line. They used to sit on the Platform Services Integrations
     * console, which the owner removed on 21 Dec 2026 (the outbound webhook went with it); this line is the one place they are listed now, so nothing here may promise a page that
     * opens them. Moving or deleting them is the owner's call (progress log, open item 2).
     *
     * @return list<array{key: string, label: string, status: string}>
     */
    public function otherConnections(int $tenant): array
    {
        try {
            $stored = DB::table('g2g_integration_credentials')->where('sub_institute_id', $tenant)->pluck('status', 'provider_key');
            $out = [];

            foreach (app(PlatformRegistry::class)->integrations() as $key => $meta) {
                if (in_array($key, ['smtp', 'sms', 'whatsapp', 'fcm', 'push'], true)) {
                    continue;
                }

                $out[] = [
                    'key' => (string) $key,
                    'label' => (string) ($meta['label'] ?? $key),
                    'status' => ($stored[$key] ?? null) === 'configured' ? 'Set up' : 'Not set up',
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    // ── the four sources ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function smtpRows(int $tenant): array
    {
        try {
            $found = DB::table('smtp_details')
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['id', 'label', 'module_key', 'gmail', 'from_name', 'password']);
        } catch (Throwable) {
            return [];
        }

        $rows = [];

        foreach ($found as $r) {
            $default = $r->module_key === MailSenderModules::DEFAULT;
            $rows[] = $this->row([
                'key' => 'smtp:' . $r->id,
                'channel' => 'email',
                'driver' => 'smtp',
                'label' => (string) $r->label,
                'owner' => $default
                    ? ['kind' => 'organisation', 'ref' => (string) $tenant, 'label' => 'Whole organisation']
                    : ['kind' => 'module', 'ref' => (string) $r->module_key, 'label' => ModuleMap::mailboxLabel((string) $r->module_key)],
                'identity' => (string) $r->gmail,
                'state' => empty($r->password) ? 'needs_attention' : 'connected',
                'used_by' => [['module' => (string) $r->module_key, 'label' => $default ? 'Everything that has no mailbox of its own' : ModuleMap::mailboxLabel((string) $r->module_key)]],
                'is_default' => $default,
                'module_key' => (string) $r->module_key,
                'can_disable' => false,
            ]);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function smsRows(int $tenant): array
    {
        try {
            $gateway = (new TenantSmsGateway())->resolve($tenant);
        } catch (Throwable) {
            $gateway = null;
        }

        if ($gateway === null) {
            return [];
        }

        return [$this->row([
            'key' => 'sms:' . $tenant,
            'channel' => 'sms',
            'driver' => 'sms_http',
            'label' => 'SMS gateway',
            'owner' => ['kind' => 'organisation', 'ref' => (string) $tenant, 'label' => 'Whole organisation'],
            'identity' => (string) (parse_url((string) $gateway['url'], PHP_URL_HOST) ?: ''),
            'state' => $this->legacySwitchedOff('sms_api_details', $tenant) || $this->vaultSwitchedOff($tenant, 'sms') ? 'disabled' : 'connected',
            'used_by' => [['module' => 'organization', 'label' => 'Every text message of this organisation']],
            'is_default' => true,
            'can_disable' => true,
        ])];
    }

    /** @return list<array<string, mixed>> */
    private function whatsappRows(int $tenant): array
    {
        try {
            $account = (new TenantWhatsappCloud())->resolve($tenant);
        } catch (Throwable) {
            $account = null;
        }

        if ($account === null) {
            return [];
        }

        return [$this->row([
            'key' => 'whatsapp:' . $tenant,
            'channel' => 'whatsapp',
            'driver' => 'whatsapp_cloud',
            'label' => 'WhatsApp number',
            'owner' => ['kind' => 'organisation', 'ref' => (string) $tenant, 'label' => 'Whole organisation'],
            'identity' => 'Number id ending ' . substr((string) $account['phone_number_id'], -4),
            'state' => $this->legacySwitchedOff('whatapp_user_details', $tenant) || $this->vaultSwitchedOff($tenant, 'whatsapp') ? 'disabled' : 'connected',
            'used_by' => [['module' => 'organization', 'label' => 'Every WhatsApp message of this organisation']],
            'is_default' => true,
            'can_disable' => true,
        ])];
    }

    /** @return list<array<string, mixed>> */
    private function googleRows(int $tenant): array
    {
        try {
            if (! Schema::hasTable('g2g_comm_account')) {
                return [];
            }

            $found = DB::table('g2g_comm_account')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')
                ->get(['id', 'driver', 'owner_kind', 'owner_ref', 'label', 'identity', 'state', 'channel']);
        } catch (Throwable) {
            return [];
        }

        $rows = [];

        foreach ($found as $r) {
            $person = $r->owner_kind === 'person';
            $rows[] = $this->row([
                'key' => 'google:' . $r->id,
                'channel' => (string) $r->channel,
                'driver' => (string) $r->driver,
                'label' => (string) $r->label,
                'owner' => ['kind' => (string) $r->owner_kind, 'ref' => (string) $r->owner_ref, 'label' => $person ? 'One person' : ucfirst((string) $r->owner_kind)],
                // a person's own address is shown only as far as that person would recognise it
                'identity' => $person ? $this->maskAddress((string) $r->identity) : (string) $r->identity,
                'state' => in_array($r->state, ['connected', 'needs_attention', 'needs_reconnect', 'disabled'], true) ? (string) $r->state : 'needs_attention',
                'used_by' => [['module' => (string) $r->owner_ref, 'label' => $person ? 'Messages this person sends as themselves' : 'Messages of this ' . $r->owner_kind]],
                'is_default' => ! $person && $r->owner_kind === 'organisation',
                'owner_user_id' => $person ? (int) $r->owner_ref : null,
                'can_disable' => true,
            ]);
        }

        return $rows;
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function row(array $row): array
    {
        return $row + [
            'owner_user_id' => null, 'module_key' => null, 'base_state' => null, 'state_label' => '', 'state_sentence' => '', 'last_ok_at' => null, 'last_ok_at_label' => null,
            'last_error_sentence' => null, 'sent_7d' => 0,
        ];
    }

    /** @param array<string, mixed> $row */
    private function info(array $row, bool $parent): AccountInfo
    {
        $kind = (string) $row['owner']['kind'];
        $default = (bool) $row['is_default'];

        return new AccountInfo(
            (string) $row['key'],
            (string) $row['channel'],
            (string) $row['driver'],
            $kind,
            // a mailbox of a module is matched to a message by its MAILBOX module key (ModuleMap), not by the label
            $kind === 'module' && $row['module_key'] !== null ? (string) $row['module_key'] : (string) $row['owner']['ref'],
            ($parent ? 'Your group\'s ' : '') . (string) $row['label'],
            // The resolver sees the configuration's state, not the last attempt's: if one failed send marked an account unusable, nothing could ever be sent through it
            // again to prove it works, and a single busy moment at the mail server would be a permanent outage.
            (string) ($row['base_state'] ?? $row['state']),
            $default && ! $parent,
            $default && $parent,
            $row['owner_user_id'] !== null ? (int) $row['owner_user_id'] : null,
        );
    }

    /** @return array<string, object> account key => health row */
    private function health(int $tenant): array
    {
        try {
            return DB::table(Ledger::HEALTH)->where('sub_institute_id', $tenant)->get()->keyBy('account_key')->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, int> */
    private function sentLastSevenDays(int $tenant): array
    {
        try {
            return DB::table(Ledger::MESSAGE)
                ->where('sub_institute_id', $tenant)
                ->where('created_at', '>=', now('UTC')->subDays(7)->format('Y-m-d H:i:s'))
                ->whereIn('state', ['accepted', 'delivered', 'read'])
                ->whereNotNull('account_key')
                ->groupBy('account_key')
                ->selectRaw('account_key, COUNT(*) as c')
                ->pluck('c', 'account_key')
                ->map(static fn ($c) => (int) $c)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** True when the last real attempt FAILED and nothing succeeded after it: only then does a saved account stop reading as working. */
    private function failedAfterLastSuccess(?object $h): bool
    {
        return $h !== null && ! empty($h->last_error_at) && (empty($h->last_ok_at) || (string) $h->last_error_at > (string) $h->last_ok_at);
    }

    /** @return array{0: string, 1: string} state and the sentence that goes with it */
    private function stateOf(string $base, ?object $h): array
    {
        if ($base === 'disabled') {
            return ['disabled', 'Switched off. Nothing is sent through it until you switch it on.'];
        }

        if ($base === 'needs_reconnect') {
            return ['needs_reconnect', 'The connection has expired. Its owner needs to connect it again.'];
        }

        if ($this->failedAfterLastSuccess($h)) {
            return ['needs_attention', 'The last attempt did not work: ' . rtrim((string) $h->last_error, '. ') . '.'];
        }

        if ($base === 'needs_attention') {
            return ['needs_attention', 'It is saved but incomplete. Open it and fill in what is missing.'];
        }

        return ['connected', ! empty($h->last_ok_at ?? null)
            ? 'Working. The last message was handed over ' . (When::ago($h->last_ok_at) ?? 'recently') . '.'
            : 'Saved. It has not been used or tested yet.'];
    }

    /** The Activate / Deactivate switch of the SMS and WhatsApp screens, read where the legacy writers keep it. A missing table or column means "not switched off". */
    private function legacySwitchedOff(string $table, int $tenant): bool
    {
        try {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'is_active')) {
                return false;
            }

            $value = DB::table($table)->where('sub_institute_id', $tenant)->value('is_active');

            return $value !== null && (int) $value === 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** The same switch as kept in the Integrations vault: on a host without the legacy table (live has no WhatsApp table) the vault row's status is the only place it can live. */
    private function vaultSwitchedOff(int $tenant, string $provider): bool
    {
        try {
            return DB::table('g2g_integration_credentials')->where('sub_institute_id', $tenant)->where('provider_key', $provider)->value('status') === 'inactive';
        } catch (Throwable) {
            return false;
        }
    }

    private function maskAddress(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false || $at < 1 ? '' : substr($address, 0, 1) . str_repeat('•', max(2, min(6, $at - 1))) . substr($address, $at);
    }
}
