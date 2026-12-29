<?php

namespace App\Domain\Signals\Search;

use App\Domain\Signals\Connectors\ConnectorProviderSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which web search provider one organisation uses, and how.
 *
 * Stored in the existing encrypted per-organisation settings table (g2g_connector_provider_settings, provider = "web_search"): client_id holds
 * the chosen provider and client_secret a JSON document of the SearXNG settings. Both are encrypted at rest and hidden from serialisation.
 *
 * An organisation that never chose one follows the server's SIGNALS_SEARCH_DRIVER. A saved choice that cannot be read is NOT replaced by the
 * server default: it reports no driver, so nothing is ever searched with a provider the organisation did not choose. Nothing is memoised, so a
 * long-running queue worker sees a change on its next job.
 */
class SearchSettings
{
    public const PROVIDER_ROW = 'web_search';

    public const SELECTABLE = ['tavily', 'searxng'];

    public const TIME_RANGES = ['auto', 'none', 'day', 'month', 'year'];

    private const TABLE = 'g2g_connector_provider_settings';

    private const AUDIT_TABLE = 'g2g_connector_setting_audits';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'base_url' => '',
            'token' => '',
            'timeout' => 20,
            'connect_timeout' => 5,
            'language' => 'auto',
            'results' => 20,
            'safesearch' => 1,
            'time_range' => 'auto',
            'engines' => '',
        ];
    }

    /**
     * @return array{source: 'tenant'|'environment'|'unreadable', driver: string, searxng: array<string, mixed>}
     */
    public function for(int $tenantId): array
    {
        $environment = [
            'source' => 'environment',
            'driver' => strtolower(trim((string) config('signals.web_search.driver'))),
            'searxng' => self::defaults(),
        ];

        try {
            if (! Schema::hasTable(self::TABLE)) {
                return $environment;
            }
            $row = ConnectorProviderSetting::where('sub_institute_id', $tenantId)->where('provider', self::PROVIDER_ROW)->first();
            if ($row === null) {
                return $environment;
            }
            $driver = (string) $row->client_id;
            $stored = json_decode((string) $row->client_secret, true);
            if (! in_array($driver, self::SELECTABLE, true) || ! is_array($stored)) {
                return ['source' => 'unreadable', 'driver' => '', 'searxng' => self::defaults()];
            }

            return ['source' => 'tenant', 'driver' => $driver, 'searxng' => array_intersect_key($stored, self::defaults()) + self::defaults()];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('signals.search_settings_unreadable', ['tenant' => $tenantId, 'exception' => get_class($e)]);

            return ['source' => 'unreadable', 'driver' => '', 'searxng' => self::defaults()];
        }
    }

    public function storageReady(): bool
    {
        try {
            return Schema::hasTable(self::TABLE) && Schema::hasTable(self::AUDIT_TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $searxng  the complete document to store
     * @param  list<string>  $changed  field names only, for the audit trail; values are never recorded
     */
    public function save(int $tenantId, string $driver, array $searxng, array $changed, ?int $userId): void
    {
        DB::transaction(function () use ($tenantId, $driver, $searxng, $changed, $userId) {
            $row = ConnectorProviderSetting::where('sub_institute_id', $tenantId)->where('provider', self::PROVIDER_ROW)->first()
                ?? new ConnectorProviderSetting(['sub_institute_id' => $tenantId, 'provider' => self::PROVIDER_ROW]);
            $action = $row->exists ? 'updated' : 'created';
            $row->client_id = $driver;
            $row->client_secret = json_encode(array_intersect_key($searxng, self::defaults()) + self::defaults());
            $row->updated_by = $userId;
            $row->save();

            DB::table(self::AUDIT_TABLE)->insert([
                'sub_institute_id' => $tenantId, 'provider' => self::PROVIDER_ROW, 'action' => $action,
                'fields' => implode(',', $changed), 'actor_id' => $userId, 'created_at' => now(),
            ]);
        });
    }
}
