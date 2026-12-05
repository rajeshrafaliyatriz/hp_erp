<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Http;

/** Pinterest API v5: the signed-in account's own Pins (title, description and alt text), paged with the API's bookmark. */
final class PinterestConnector implements SocialDataConnectorAdapter
{
    public function __construct(private readonly SocialConnectorTokenManager $tokens)
    {
    }

    public function key(): string
    {
        return 'pinterest';
    }

    public function label(): string
    {
        return 'Pinterest';
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        $monitor = ConnectorMonitoring::for($connector);
        if (! $monitor->allows('own_posts')) {
            return [];
        }

        $token = $this->tokens->accessToken($connector);
        $maxItems = $monitor->maxItems;
        $maxPages = max(1, (int) config('signals_connectors.max_fetch_pages', 10) ?: 10);
        $pages = 0;
        $bookmark = null;
        $items = [];
        while (count($items) < $maxItems && $pages < $maxPages) {
            $pages++;
            $query = ['page_size' => max(1, min(100, $maxItems - count($items)))];
            if ($bookmark !== null) {
                $query['bookmark'] = $bookmark;
            }
            $response = Http::withToken($token)->timeout(30)->get('https://api.pinterest.com/v5/pins', $query);
            $heartbeat && $heartbeat();
            $this->tokens->assertResponse($response);

            foreach ((array) $response->json('items', []) as $pin) {
                if (count($items) >= $maxItems) {
                    break;
                }
                $id = $pin['id'] ?? null;
                if (! is_string($id) || preg_match('/^\d+$/', $id) !== 1) {
                    continue;
                }
                $title = trim((string) ($pin['title'] ?? ''));
                $parts = array_values(array_filter([
                    $title,
                    trim((string) ($pin['description'] ?? '')),
                    trim((string) ($pin['alt_text'] ?? '')),
                ], fn (string $part) => $part !== ''));
                if ($parts === []) {
                    continue;
                }
                $created = $pin['created_at'] ?? null;
                $items[] = new SocialConnectorContent(
                    $id,
                    'https://www.pinterest.com/pin/' . $id . '/',
                    mb_substr($title !== '' ? $title : $parts[0], 0, 191),
                    implode("\n\n", array_unique($parts)),
                    is_string($created) ? $created : null,
                );
            }
            $bookmark = $response->json('bookmark');
            if (! is_string($bookmark) || $bookmark === '') {
                break;
            }
        }

        return $items;
    }
}
