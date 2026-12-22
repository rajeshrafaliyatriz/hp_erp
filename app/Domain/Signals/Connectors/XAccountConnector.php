<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use Illuminate\Support\Facades\Http;

/**
 * X (Twitter) API v2: the connected account's own recent posts, and (when the organisation allows "comments") the posts that mention it.
 * Needs a paid X API tier with read access; a tier that lacks it answers 403, which is reported as permission_required.
 */
final class XAccountConnector implements SocialDataConnectorAdapter
{
    private const API = 'https://api.x.com/2';

    public function __construct(private readonly SocialConnectorTokenManager $tokens)
    {
    }

    public function key(): string
    {
        return 'x_account';
    }

    public function label(): string
    {
        return 'X (Twitter)';
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        $userId = trim((string) $connector->external_account_id);
        if ($userId === '' || ! ctype_digit($userId)) {
            throw new SocialConnectorApiException(403, 'permission_required');
        }

        $token = $this->tokens->accessToken($connector);
        $monitor = ConnectorMonitoring::for($connector);
        $username = trim((string) basename((string) parse_url((string) $connector->url, PHP_URL_PATH)));
        $items = [];

        if ($monitor->allows('own_posts')) {
            $items = $this->timeline($token, "/users/{$userId}/tweets", $monitor->maxItems, 'own_posts', $username, $heartbeat, true);
        }
        if ($monitor->allows('comments') && count($items) < $monitor->maxItems) {
            try {
                $items = array_merge($items, $this->timeline($token, "/users/{$userId}/mentions", $monitor->maxItems - count($items), 'comments', null, $heartbeat, false));
            } catch (SocialConnectorApiException $e) {
                // Mentions need a higher tier on some plans: that must not hide the account's own posts that were read.
                if (! in_array($e->connectionStatus, ['permission_required'], true) || $items === []) {
                    throw $e;
                }
            }
        }

        return $items;
    }

    /** @return list<SocialConnectorContent> */
    private function timeline(string $token, string $path, int $limit, string $origin, ?string $ownUsername, ?callable $heartbeat, bool $own): array
    {
        $items = [];
        $next = null;
        $maxPages = max(1, (int) config('signals_connectors.max_fetch_pages', 10) ?: 10);
        $pages = 0;
        while (count($items) < $limit && $pages < $maxPages) {
            $pages++;
            $query = [
                'max_results' => max(5, min(100, $limit - count($items))),
                'tweet.fields' => 'created_at,author_id,lang',
                'expansions' => 'author_id',
                'user.fields' => 'username',
            ];
            if ($own) {
                $query['exclude'] = 'retweets,replies';
            }
            if ($next !== null) {
                $query['pagination_token'] = $next;
            }
            $response = Http::withToken($token)->timeout(30)->get(self::API . $path, $query);
            $heartbeat && $heartbeat();
            $this->tokens->assertResponse($response);

            $usernames = [];
            foreach ((array) $response->json('includes.users', []) as $user) {
                if (is_array($user) && is_string($user['id'] ?? null) && is_string($user['username'] ?? null)) {
                    $usernames[$user['id']] = $user['username'];
                }
            }
            foreach ((array) $response->json('data', []) as $tweet) {
                if (count($items) >= $limit) {
                    break;
                }
                $id = $tweet['id'] ?? null;
                $text = $tweet['text'] ?? null;
                if (! is_string($id) || ! ctype_digit($id) || ! is_string($text) || trim($text) === '') {
                    continue;
                }
                $author = $own && $ownUsername ? $ownUsername : ($usernames[(string) ($tweet['author_id'] ?? '')] ?? null);
                $url = $author !== null && preg_match('/^[A-Za-z0-9_]{1,15}$/', $author) === 1
                    ? 'https://x.com/' . $author . '/status/' . $id
                    : 'https://x.com/i/status/' . $id;
                $text = trim($text);
                $items[] = new SocialConnectorContent(
                    $id,
                    $url,
                    mb_substr($text, 0, 191),
                    $text,
                    is_string($tweet['created_at'] ?? null) ? $tweet['created_at'] : null,
                    $origin,
                );
            }
            $next = $response->json('meta.next_token');
            if (! is_string($next) || $next === '') {
                break;
            }
        }

        return $items;
    }
}
