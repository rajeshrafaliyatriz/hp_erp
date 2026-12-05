<?php

namespace App\Domain\Signals\Context;

use App\Domain\Signals\Ingestion\IngestionSource;

/**
 * Where a signal came from: ONE definition of the source identity (type, provider, original reference), used by every entry route when it saves,
 * and by the list when it filters and labels. Source identity is separate from the Market Context.
 *
 * Signals saved before `source_type` existed have NULL there. They are NOT backfilled (nothing is guessed): `legacy()` and `applyFilter()` fall
 * back to the rule the list always used (research_run_id / ingestion_source_id / import_source), so every old signal still lands in a tab.
 */
final class SignalSource
{
    public const WEB = 'web_search';
    public const LLM = 'llm';
    public const CONNECTOR = 'connector';
    public const INGESTION = 'ingestion';
    public const MANUAL = 'manual';
    public const IMPORT = 'import';

    /** The tabs of the list, as the `source` filter sends them. `generated` is the older name of the web search tab. */
    public const TABS = ['all', 'generated', 'web_search', 'llm', 'connectors', 'ingestion', 'manual'];

    private const CONNECTOR_PROVIDERS = [
        'youtube' => 'youtube', 'linkedin' => 'linkedin', 'facebook_page' => 'facebook', 'facebook' => 'facebook',
        'instagram_business' => 'instagram', 'instagram' => 'instagram', 'public_web_page' => 'web_page',
        'x_account' => 'x', 'x' => 'x', 'reddit' => 'reddit', 'pinterest' => 'pinterest',
        'telegram_channel' => 'telegram', 'telegram' => 'telegram', 'whatsapp_business' => 'whatsapp', 'whatsapp' => 'whatsapp',
    ];

    private const LABELS = [
        'web_search' => 'Web Search', 'llm' => 'LLM', 'connector' => 'Connector', 'ingestion' => 'Ingestion', 'manual' => 'Manual', 'import' => 'Import',
    ];

    private const PROVIDER_LABELS = [
        'tavily' => 'Tavily', 'brave' => 'Brave', 'claude' => 'Claude', 'gpt' => 'ChatGPT', 'deepseek' => 'DeepSeek', 'gemini' => 'Gemini',
        'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'web_page' => 'Web page',
        'x' => 'X', 'reddit' => 'Reddit', 'pinterest' => 'Pinterest', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp',
        'website' => 'Website', 'document' => 'Document', 'user' => 'User', 'csv' => 'CSV', 'api' => 'API',
    ];

    /** @return array{source_type: string, source_provider: ?string, source_ref: ?string} */
    public static function web(?string $searchProvider, ?int $runId): array
    {
        return ['source_type' => self::WEB, 'source_provider' => self::clean($searchProvider) ?? 'web', 'source_ref' => $runId ? 'run:' . $runId : null];
    }

    /** @return array{source_type: string, source_provider: ?string, source_ref: ?string} */
    public static function llm(string $provider, ?int $deliveryId): array
    {
        return ['source_type' => self::LLM, 'source_provider' => self::clean($provider), 'source_ref' => $deliveryId ? 'delivery:' . $deliveryId : null];
    }

    /** A post of a social connector (or a page a connector fetched), or a website / document a person submitted. @return array{source_type: string, source_provider: ?string, source_ref: ?string} */
    public static function ingestion(IngestionSource $source): array
    {
        $ref = 'ingestion:' . $source->id;
        if ($source->connector_id !== null || (is_string($source->source_platform) && $source->source_platform !== '')) {
            $platform = (string) $source->source_platform;

            return ['source_type' => self::CONNECTOR, 'source_provider' => self::CONNECTOR_PROVIDERS[$platform] ?? self::clean($platform), 'source_ref' => $ref];
        }

        return ['source_type' => self::INGESTION, 'source_provider' => $source->type === 'file' ? 'document' : 'website', 'source_ref' => $ref];
    }

    /** @return array{source_type: string, source_provider: ?string, source_ref: ?string} */
    public static function manual(): array
    {
        return ['source_type' => self::MANUAL, 'source_provider' => 'user', 'source_ref' => null];
    }

    /** @return array{source_type: string, source_provider: ?string, source_ref: ?string} */
    public static function import(string $kind): array
    {
        return ['source_type' => self::IMPORT, 'source_provider' => $kind === 'csv' ? 'csv' : 'api', 'source_ref' => null];
    }

    /**
     * What an older row (no source_type) was, by the rule the list always used. 'unknown' when the row says nothing.
     *
     * @return array{source_type: string, source_provider: ?string}
     */
    public static function legacy(?int $researchRunId, ?int $ingestionSourceId, ?string $importSource, ?string $platform = null, ?string $ingestionType = null): array
    {
        if (is_string($importSource) && str_starts_with($importSource, 'ai:')) {
            return ['source_type' => self::LLM, 'source_provider' => substr($importSource, 3) ?: null];
        }
        if ($ingestionSourceId !== null) {
            if ($platform !== null && $platform !== '') {
                return ['source_type' => self::CONNECTOR, 'source_provider' => self::CONNECTOR_PROVIDERS[$platform] ?? $platform];
            }

            return ['source_type' => self::INGESTION, 'source_provider' => $ingestionType === 'file' ? 'document' : ($ingestionType === 'url' ? 'website' : null)];
        }
        if ($researchRunId !== null) {
            return ['source_type' => self::WEB, 'source_provider' => null];
        }
        if ($importSource === 'manual-entry') {
            return ['source_type' => self::MANUAL, 'source_provider' => 'user'];
        }

        return ['source_type' => $importSource === null || $importSource === '' ? 'unknown' : self::IMPORT, 'source_provider' => null];
    }

    /** "Web Search · Tavily", "LLM · Claude", "Connector · LinkedIn", "Ingestion · Document", "Manual · User". */
    public static function label(?string $type, ?string $provider): ?string
    {
        if ($type === null || $type === '' || $type === 'unknown') {
            return null;
        }
        $head = self::LABELS[$type] ?? ucfirst($type);
        $tail = $provider === null || $provider === '' ? null : (self::PROVIDER_LABELS[$provider] ?? ucfirst($provider));

        return $tail === null ? $head : $head . ' · ' . $tail;
    }

    /**
     * Limit a query over `g2g_company_opportunities o` LEFT JOIN `g2g_ingestion_sources isrc` to one tab. A row with a stored source_type is placed by
     * it; a row without one (saved earlier) by the rule the list used before. The result is always one tab per row.
     *   web_search (and its old name generated)  Web Search
     *   llm                                      LLM Models
     *   connectors                               social connectors (LinkedIn, YouTube, Facebook, Instagram) and connector page fetches
     *   ingestion                                a website or document a person submitted
     *   manual                                   Manually Added: typed by hand, CSV or API
     */
    public static function applyFilter($q, ?string $tab, bool $hasSourceType, bool $hasConnectorColumn = true): void
    {
        if ($tab === null || $tab === '' || $tab === 'all' || ! in_array($tab, self::TABS, true)) {
            return;
        }
        $q->where(fn ($w) => self::applyTabPredicate($w, $tab, $hasSourceType, $hasConnectorColumn));
    }

    /**
     * Narrow the list to one provider inside whatever source tab is selected (LinkedIn, X, Claude ...). A row with a stored source_provider matches
     * it; a row saved before source_type existed matches by the connector platform it was ingested from. Additive: an empty value changes nothing.
     */
    public static function applyProvider($q, ?string $provider, bool $hasSourceType, bool $hasConnectorColumn = true): void
    {
        $provider = $provider === null ? '' : strtolower(trim($provider));
        if ($provider === '' || $provider === 'all' || ! preg_match('/^[a-z0-9_]{1,40}$/', $provider)) {
            return;
        }
        $platforms = array_keys(array_filter(self::CONNECTOR_PROVIDERS, fn ($p) => $p === $provider));
        $q->where(function ($w) use ($provider, $platforms, $hasSourceType, $hasConnectorColumn) {
            if ($hasSourceType) {
                $w->where('o.source_provider', $provider);
            } else {
                $w->whereRaw('1 = 0');
            }
            if ($platforms !== [] && $hasConnectorColumn) {
                $w->orWhere(function ($l) use ($platforms, $hasSourceType) {
                    if ($hasSourceType) {
                        $l->whereNull('o.source_type');
                    }
                    $l->whereIn('isrc.source_platform', $platforms);
                });
            }
        });
    }

    /** Restrict an existing builder clause (`$w`) to rows belonging to one source tab (`o` + `isrc` join). */
    public static function applyTabPredicate($w, string $tab, bool $hasSourceType, bool $hasConnectorColumn = true): void
    {
        $tab = $tab === 'generated' ? 'web_search' : $tab;
        $type = ['web_search' => self::WEB, 'llm' => self::LLM, 'connectors' => self::CONNECTOR, 'ingestion' => self::INGESTION][$tab] ?? null;

        // The rule for a row with no stored source_type.
        $legacy = match ($tab) {
            'web_search' => fn ($q) => $q->whereNotNull('o.research_run_id')->whereNull('o.ingestion_source_id')
                ->where(fn ($i) => $i->whereNull('o.import_source')->orWhere('o.import_source', 'not like', 'ai:%')),
            'llm' => fn ($q) => $q->where('o.import_source', 'like', 'ai:%'),
            // Without the connector columns (a database that has no social connectors yet) every ingested source is a submitted website / document.
            'connectors' => fn ($q) => $hasConnectorColumn ? $q->whereNotNull('o.ingestion_source_id')->whereNotNull('isrc.connector_id') : $q->whereRaw('1 = 0'),
            'ingestion' => fn ($q) => $hasConnectorColumn ? $q->whereNotNull('o.ingestion_source_id')->whereNull('isrc.connector_id') : $q->whereNotNull('o.ingestion_source_id'),
            default => fn ($q) => $q->whereNull('o.research_run_id')->whereNull('o.ingestion_source_id')
                ->where(fn ($i) => $i->whereNull('o.import_source')->orWhere('o.import_source', 'not like', 'ai:%')),
        };

        if (! $hasSourceType) {
            $w->where($legacy);

            return;
        }
        $w->where(function ($stored) use ($tab, $type) {
            $tab === 'manual' ? $stored->whereIn('o.source_type', [self::MANUAL, self::IMPORT]) : $stored->where('o.source_type', $type);
        })->orWhere(fn ($old) => $old->whereNull('o.source_type')->where($legacy));
    }

    private static function clean(?string $v): ?string
    {
        $v = strtolower(trim((string) $v));

        return $v === '' ? null : mb_substr($v, 0, 40);
    }
}
