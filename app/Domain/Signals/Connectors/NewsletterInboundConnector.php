<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Ingestion\IngestionAnalysis;
use App\Domain\Signals\Ingestion\IngestionSource;

/**
 * Newsletter inbound. Nothing is fetched from anywhere: the emails reach G2G through the signed webhook (NewsletterInbound), already stored. A sync hands the
 * stored messages that have not been analysed yet to the same analysis step every other connector uses; a message already analysed is never analysed twice.
 */
final class NewsletterInboundConnector implements SocialDataConnectorAdapter
{
    public function key(): string
    {
        return 'newsletter_inbound';
    }

    public function label(): string
    {
        return 'Newsletter (forwarded email)';
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        $maxItems = ConnectorMonitoring::for($connector)->maxItems;
        $analysed = IngestionAnalysis::where('sub_institute_id', $connector->sub_institute_id)->whereIn('status', ['success', 'partial'])->select('source_id');
        $sources = IngestionSource::where('sub_institute_id', $connector->sub_institute_id)
            ->where('connector_id', $connector->id)
            ->whereNotNull('external_content_id')
            ->whereNotIn('id', $analysed)
            ->orderBy('id')->limit($maxItems)->get();
        $heartbeat && $heartbeat();

        $items = [];
        foreach ($sources as $source) {
            $text = [];
            foreach ((array) json_decode((string) ($source->segments ?? ''), true) as $segment) {
                $text[] = trim((string) ($segment['text'] ?? ''));
            }
            $items[] = new SocialConnectorContent(
                (string) $source->external_content_id,
                (string) $source->url,
                (string) ($source->page_title ?: $source->name),
                trim(implode("\n", array_filter($text))),
                $source->published_at?->toIso8601String(),
                'discovery',
            );
        }

        return $items;
    }
}
