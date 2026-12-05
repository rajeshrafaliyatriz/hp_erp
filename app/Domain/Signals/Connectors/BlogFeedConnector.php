<?php

namespace App\Domain\Signals\Connectors;

use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Support\RobotsPolicy;
use App\Domain\Signals\Support\SafeUrlFetcher;
use App\Domain\Signals\Support\UnsafeUrlException;

/**
 * Blog connector: reads the PUBLIC RSS / Atom / JSON Feed a blog publishes for exactly this purpose. The person gives the feed address, or the blog address (one
 * <link rel="alternate"> feed announcement on that page is followed). Only what the feed itself carries is used (title, link, the date the blog states, the
 * summary or full text it chose to publish): article pages are never fetched, so a paywalled or members-only article contributes no more than its public excerpt.
 *
 * Every request goes through SafeUrlFetcher (public addresses only, pinned DNS, byte and time caps, no redirect into the private network) and robots.txt is
 * honoured for the feed address. No credentials exist for this connector.
 */
final class BlogFeedConnector implements SocialDataConnectorAdapter
{
    private const FEED_TYPES = ['application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml', 'application/json', 'application/feed+json', 'application/rdf+xml'];

    private readonly SafeUrlFetcher $fetcher;

    public function __construct(?SafeUrlFetcher $fetcher = null)
    {
        $this->fetcher = $fetcher ?? app(SafeUrlFetcher::class);
    }

    public function key(): string
    {
        return 'blog_feed';
    }

    public function label(): string
    {
        return 'Blog (RSS / Atom feed)';
    }

    public function fetch(DataConnector $connector, ?callable $heartbeat = null): array
    {
        try {
            return $this->fetchFeed($connector, $heartbeat);
        } catch (UnsafeUrlException $e) {
            // A feed that cannot be read is not a broken sign-in: the connector stays "connected" (there is no credential to lose) and the sync reports why.
            throw new SocialConnectorApiException(400, 'connected', null, $e->getMessage());
        }
    }

    /** @return list<SocialConnectorContent> */
    private function fetchFeed(DataConnector $connector, ?callable $heartbeat): array
    {
        $url = trim((string) $connector->url);
        if ($url === '') {
            throw new UnsafeUrlException('No blog or feed address is saved for this connector.', 'other');
        }
        $maxItems = ConnectorMonitoring::for($connector)->maxItems;
        $fetcher = $this->fetcher->withinSeconds(max(10, (int) config('signals.ingestion.url_operation_timeout', 30)));
        $robots = new RobotsPolicy($fetcher);
        $maxBytes = (int) config('signals_connectors.blog_feed_max_bytes', 1572864);

        $page = $this->read($fetcher, $robots, $url, $maxBytes);
        $heartbeat && $heartbeat();
        if (self::isHtml($page)) {
            $feedUrl = self::discoverFeedUrl($page['body'], $page['url']);
            if ($feedUrl === null) {
                throw new UnsafeUrlException('That page does not announce an RSS, Atom or JSON feed. Paste the feed address itself, or use "Public website or article" for a single page.', 'non_html');
            }
            $page = $this->read($fetcher, $robots, $feedUrl, $maxBytes);
            $heartbeat && $heartbeat();
            if (self::isHtml($page)) {
                throw new UnsafeUrlException('The announced feed address returned a web page, not a feed.', 'non_html');
            }
        }

        $items = self::parse($page['body'], $page['url']);

        return array_slice($items, 0, $maxItems);
    }

    /** @return array{url: string, status: int, content_type: string, body: string, truncated: bool} */
    private function read(SafeUrlFetcher $fetcher, RobotsPolicy $robots, string $url, int $maxBytes): array
    {
        $fetcher->validate($url);
        if (! $robots->allows($url)) {
            throw new UnsafeUrlException('This website asks automated tools not to read that address (robots.txt).', 'robots');
        }

        return $fetcher->fetch($url, $maxBytes, null, true, self::FEED_TYPES);
    }

    /** @param array{content_type: string, body: string} $page */
    private static function isHtml(array $page): bool
    {
        if (in_array($page['content_type'], ['text/html', 'application/xhtml+xml'], true)) {
            $head = ltrim(substr($page['body'], 0, 600));

            // Some blogs serve a feed as text/html: judge by the content, not only the label.
            return ! preg_match('/^(<\?xml|<rss\b|<feed\b|<rdf:RDF\b|\{)/i', $head);
        }

        return false;
    }

    /** The first feed a page announces with <link rel="alternate" type="application/rss+xml|atom+xml|feed+json" href="...">, as an absolute http(s) URL. */
    public static function discoverFeedUrl(string $html, string $pageUrl): ?string
    {
        if (! preg_match_all('/<link\b[^>]*>/i', substr($html, 0, 200000), $tags)) {
            return null;
        }
        foreach ($tags[0] as $tag) {
            if (! preg_match('/\brel\s*=\s*["\']?alternate["\']?/i', $tag) || ! preg_match('/\btype\s*=\s*["\']?(application\/(?:rss\+xml|atom\+xml|feed\+json)|application\/json)["\']?/i', $tag)) {
                continue;
            }
            if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href)) {
                $absolute = self::absolute($pageUrl, html_entity_decode($href[1], ENT_QUOTES | ENT_HTML5));
                if ($absolute !== null) {
                    return $absolute;
                }
            }
        }

        return null;
    }

    /** @return list<SocialConnectorContent> */
    public static function parse(string $body, string $feedUrl): array
    {
        $trimmed = ltrim($body, "\xEF\xBB\xBF \t\r\n");
        $items = str_starts_with($trimmed, '{') ? self::parseJsonFeed($trimmed, $feedUrl) : self::parseXml($trimmed, $feedUrl);

        // Newest first, so a sync limited by max items keeps the latest posts; an item without a date goes last.
        usort($items, fn (SocialConnectorContent $a, SocialConnectorContent $b) => strcmp((string) $b->publishedAt, (string) $a->publishedAt));

        return $items;
    }

    /** @return list<SocialConnectorContent> */
    private static function parseXml(string $xml, string $feedUrl): array
    {
        // A feed has no business declaring entities or a DTD: refuse them outright (entity-expansion bombs), and never let libxml touch the network.
        if ($xml === '' || preg_match('/<!(DOCTYPE|ENTITY)/i', $xml)) {
            throw new UnsafeUrlException('The feed could not be read (it is empty or uses an unsupported structure).', 'non_html');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $doc instanceof \SimpleXMLElement) {
            throw new UnsafeUrlException('The address did not return a valid RSS or Atom feed.', 'non_html');
        }

        $ns = $doc->getNamespaces(true);
        $entries = [];
        $root = strtolower($doc->getName());
        if ($root === 'rss') {
            $entries = $doc->channel->item ?? [];
        } elseif ($root === 'feed') {
            $entries = $doc->entry ?? [];
        } elseif ($root === 'rdf') {
            $entries = $doc->item ?? [];
        } else {
            throw new UnsafeUrlException('The address did not return a valid RSS or Atom feed.', 'non_html');
        }

        $out = [];
        foreach ($entries as $entry) {
            $content = isset($ns['content']) ? (string) $entry->children($ns['content'])->encoded : '';
            $dc = isset($ns['dc']) ? $entry->children($ns['dc']) : null;
            $link = '';
            if ($root === 'feed') {
                foreach ($entry->link as $l) {
                    $rel = (string) ($l['rel'] ?? 'alternate');
                    if ($rel === 'alternate' || $rel === '') {
                        $link = (string) $l['href'];
                        break;
                    }
                }
            } else {
                $link = (string) $entry->link;
            }
            $guid = $root === 'feed' ? (string) $entry->id : (string) $entry->guid;
            $summary = $root === 'feed' ? ((string) $entry->content ?: (string) $entry->summary) : ((string) $entry->description);
            $date = $root === 'feed'
                ? ((string) $entry->published ?: (string) $entry->updated)
                : ((string) $entry->pubDate ?: ($dc ? (string) $dc->date : ''));
            $item = self::item($guid, $link, (string) $entry->title, $content !== '' ? $content : $summary, $date, $feedUrl);
            if ($item !== null) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return list<SocialConnectorContent> */
    private static function parseJsonFeed(string $json, string $feedUrl): array
    {
        $data = json_decode($json, true);
        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
            throw new UnsafeUrlException('The address did not return a valid JSON Feed.', 'non_html');
        }
        $out = [];
        foreach ($data['items'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $body = (string) ($entry['content_html'] ?? $entry['content_text'] ?? $entry['summary'] ?? '');
            $item = self::item((string) ($entry['id'] ?? ''), (string) ($entry['url'] ?? ''), (string) ($entry['title'] ?? ''), $body, (string) ($entry['date_published'] ?? $entry['date_modified'] ?? ''), $feedUrl);
            if ($item !== null) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function item(string $guid, string $link, string $title, string $body, string $date, string $feedUrl): ?SocialConnectorContent
    {
        $link = self::absolute($feedUrl, trim($link));
        if ($link === null) {
            return null;   // no original address to point back to: not stored
        }
        $title = trim(ConnectorText::fromHtml($title, 300));
        $text = ConnectorText::fromHtml($body);
        if ($title !== '' && ! str_contains($text, $title)) {
            $text = $title . "\n\n" . $text;
        }
        $guid = trim($guid) !== '' ? trim($guid) : $link;
        // External ids are limited to 180 characters by the store; a longer one is replaced by its hash (stable for the same item).
        $externalId = mb_strlen($guid) > 170 ? 'h:' . hash('sha256', $guid) : $guid;

        return new SocialConnectorContent($externalId, $link, mb_substr($title !== '' ? $title : $link, 0, 191), $text, ConnectorText::isoDate($date), 'own_posts');
    }

    /** $href made absolute against $base; only http(s) results are returned. */
    private static function absolute(string $base, string $href): ?string
    {
        $href = trim($href);
        if ($href === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            return filter_var($href, FILTER_VALIDATE_URL) ? $href : null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return null;   // mailto:, javascript:, data: ...
        }
        $parts = parse_url($base);
        if (! is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($href, '//')) {
            $result = $parts['scheme'] . ':' . $href;
        } elseif (str_starts_with($href, '/')) {
            $result = $origin . $href;
        } else {
            $dir = rtrim(dirname(($parts['path'] ?? '/') . 'x'), '/');
            $result = $origin . $dir . '/' . $href;
        }

        return filter_var($result, FILTER_VALIDATE_URL) ? $result : null;
    }
}
