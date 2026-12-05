<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Http;

/**
 * Reddit Data API (oauth.reddit.com). Reads one configured subreddit (connector external_account_id) or, when none is set (or it is the signed-in
 * account's own profile space "u_name"), the signed-in account's own submissions. Only posts (submissions) are read; every request carries the
 * descriptive User-Agent Reddit requires (config signals_connectors.reddit.user_agent).
 */
final class RedditConnector implements SocialDataConnectorAdapter
{
    private const API = 'https://oauth.reddit.com';

    public function __construct(private readonly SocialConnectorTokenManager $tokens)
    {
    }

    public function key(): string
    {
        return 'reddit';
    }

    public function label(): string
    {
        return 'Reddit';
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        $target = trim((string) $connector->external_account_id);
        $owner = trim((string) $connector->account_name);
        $ownSpace = $target === '' || str_starts_with($target, 'u_');
        if ($ownSpace && preg_match('/^[A-Za-z0-9_-]{3,20}$/', $owner) !== 1) {
            throw new SocialConnectorApiException(403, 'permission_required');
        }
        if (! $ownSpace && preg_match('/^[A-Za-z0-9_]{2,21}$/', $target) !== 1) {
            throw new SocialConnectorApiException(403, 'permission_required', null, 'The subreddit name is not valid. Edit the connector and enter only the name, for example "education".');
        }

        $monitor = ConnectorMonitoring::for($connector);
        $origin = $ownSpace ? 'own_posts' : 'discovery';
        if (! $monitor->allows($origin)) {
            return [];
        }

        $token = $this->tokens->accessToken($connector);
        $path = $ownSpace ? '/user/' . rawurlencode($owner) . '/submitted' : '/r/' . rawurlencode($target) . '/new';
        $maxItems = $monitor->maxItems;
        $maxPages = max(1, (int) config('signals_connectors.max_fetch_pages', 10) ?: 10);
        $pages = 0;
        $after = null;
        $items = [];
        while (count($items) < $maxItems && $pages < $maxPages) {
            $pages++;
            $query = ['limit' => min(100, $maxItems - count($items)), 'raw_json' => 1];
            if ($after !== null) {
                $query['after'] = $after;
            }
            $response = Http::withToken($token)
                ->withUserAgent((string) config('signals_connectors.reddit.user_agent'))
                ->timeout(30)
                ->get(self::API . $path, $query);
            $heartbeat && $heartbeat();
            $this->tokens->assertResponse($response);

            $children = (array) $response->json('data.children', []);
            foreach ($children as $child) {
                if (count($items) >= $maxItems) {
                    break;
                }
                $post = is_array($child['data'] ?? null) ? $child['data'] : [];
                $id = $post['name'] ?? null;          // fullname, e.g. t3_abc123
                $permalink = $post['permalink'] ?? null;
                $title = trim((string) ($post['title'] ?? ''));
                if (! is_string($id) || ! is_string($permalink) || $permalink === '' || $title === '') {
                    continue;
                }
                $body = trim((string) ($post['selftext'] ?? ''));
                if (in_array($body, ['[removed]', '[deleted]'], true)) {
                    $body = '';
                }
                $text = $body === '' ? $title : $title . "\n\n" . $body;
                $created = $post['created_utc'] ?? null;
                $items[] = new SocialConnectorContent(
                    $id,
                    'https://www.reddit.com' . $permalink,
                    mb_substr($title, 0, 191),
                    $text,
                    is_numeric($created) ? now()->setTimestamp((int) $created)->toIso8601String() : null,
                    $origin,
                );
            }
            $after = $response->json('data.after');
            if ($children === [] || ! is_string($after) || $after === '') {
                break;
            }
        }

        return $items;
    }
}
