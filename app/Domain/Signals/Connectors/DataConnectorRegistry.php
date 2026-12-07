<?php

namespace App\Domain\Signals\Connectors;

use InvalidArgumentException;

final class DataConnectorRegistry
{
    public function __construct(
        private readonly PublicWebPageConnector $website,
        private readonly YouTubeDataApiConnector $youtube,
        private readonly LinkedInOfficialConnector $linkedin,
        private readonly FacebookPageConnector $facebook,
        private readonly InstagramOfficialConnector $instagram,
<<<<<<< HEAD
=======
        private readonly XAccountConnector $x,
        private readonly RedditConnector $reddit,
        private readonly PinterestConnector $pinterest,
        private readonly TelegramChannelConnector $telegram,
        private readonly WhatsAppBusinessConnector $whatsapp,
        private readonly BlogFeedConnector $blog,
        private readonly NewsletterInboundConnector $newsletter,
        private readonly ConnectorProviderReadiness $readiness,
>>>>>>> f3f66af33c1bdccb1e787eeda19eaefac86bfc78
    ) {
    }

    /** @return list<array{key: string, label: string, auth: string, requirements: list<string>}> */
    public function available(): array
    {
        $connectors = [];
        foreach ([$this->website, $this->youtube, $this->linkedin, $this->facebook, $this->instagram] as $adapter) {
            $social = $adapter instanceof SocialDataConnectorAdapter;
            $connectors[] = [
                'key' => $adapter->key(),
                'label' => $adapter->label(),
<<<<<<< HEAD
                'auth' => $social ? 'oauth' : 'public_url',
                'requirements' => match ($adapter->key()) {
                    'youtube' => ['YouTube Data API v3 enabled in a Google Cloud project', 'OAuth scope youtube.readonly'],
                    'linkedin' => ['Approved LinkedIn Community Management API access', 'Organization-level r_organization_social permission', 'Organization numeric ID'],
                    'facebook_page' => ['Meta app with pages_show_list and pages_read_engagement permissions', 'Admin/editor access to the Facebook Page'],
                    'instagram_business' => ['Instagram professional account linked to an accessible Facebook Page', 'instagram_basic, pages_show_list and pages_read_engagement permissions'],
                    default => [],
                },
=======
                'auth' => $definition['auth'] ?? ($adapter instanceof SocialDataConnectorAdapter ? 'oauth' : 'public_url'),
                'requirements' => $definition['requirements'] ?? [],
                'oauth_provider' => $definition['oauth_provider'] ?? null,
                'scopes' => $definition['scopes'] ?? [],
                'account_type' => $definition['account_type'] ?? null,
                'ready' => $readiness['ready'],
                'readiness_status' => $readiness['status'],
                'readiness_message' => $readiness['message'],
                'missing_config' => $readiness['missing_config'],
                'redirect_uri' => $readiness['redirect_uri'],
                'warnings' => $readiness['warnings'],
                'invalid_config' => $readiness['invalid_config'] ?? [],
                'approval' => $definition['approval'] ?? null,
                'available' => ($definition['available'] ?? true) !== false,
                'unavailable_reason' => $definition['unavailable_reason'] ?? null,
>>>>>>> f3f66af33c1bdccb1e787eeda19eaefac86bfc78
            ];
        }

        // Listed in the provider list but with no adapter: it can never be created, connected or synced (see ConnectorProviderCatalog::isAvailable).
        foreach (ConnectorProviderCatalog::all() as $definition) {
            if (($definition['available'] ?? true) === false) {
                $readiness = $this->readiness->check($definition['key'], $tenantId);
                $connectors[] = [
                    'key' => $definition['key'], 'label' => $definition['label'], 'auth' => $definition['auth'], 'requirements' => $definition['requirements'],
                    'oauth_provider' => null, 'scopes' => [], 'account_type' => $definition['account_type'],
                    'ready' => false, 'readiness_status' => $readiness['status'], 'readiness_message' => $readiness['message'],
                    'missing_config' => [], 'redirect_uri' => null, 'warnings' => [], 'invalid_config' => [],
                    'approval' => $definition['approval'] ?? null, 'available' => false, 'unavailable_reason' => $definition['unavailable_reason'] ?? null,
                ];
            }
        }

        return $connectors;
    }

    public function get(string $key): DataConnectorAdapter|SocialDataConnectorAdapter
    {
        foreach ([$this->website, $this->youtube, $this->linkedin, $this->facebook, $this->instagram] as $adapter) {
            if ($adapter->key() === $key) {
                return $adapter;
            }
        }

        throw new InvalidArgumentException("Unsupported data connector: {$key}");
    }
<<<<<<< HEAD
=======

    /** @return list<DataConnectorAdapter|SocialDataConnectorAdapter> */
    private function adapters(): array
    {
        return [$this->website, $this->youtube, $this->linkedin, $this->facebook, $this->instagram, $this->x, $this->reddit, $this->pinterest, $this->telegram, $this->whatsapp, $this->blog, $this->newsletter];
    }
>>>>>>> f3f66af33c1bdccb1e787eeda19eaefac86bfc78
}
