<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\Opportunities\ProductProfile;
use App\Domain\Signals\Opportunities\ProductProfileService;
use App\Domain\Signals\Opportunities\SearchProviderFactory;
use App\Domain\Signals\Providers\ProviderStatus;
use App\Domain\Signals\Search\SearchSettings;
use App\Domain\Signals\Search\SearXNGEndpoint;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Connection status and real connection tests for the two providers the Signals engine
 * depends on: the AI provider (existing G2G AI Providers configuration) and the web
 * search provider (chosen per organisation). Nothing here returns a key or token, only masked values.
 */
class ProviderController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly ProviderStatus $status, private readonly ProductProfileService $profiles)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $profile = ProductProfile::where('sub_institute_id', $tenantId)->first();
        $next = $profile ? $this->profiles->nextRun($profile) : null;

        return response()->json(['status' => 1, 'data' => [
            'ai' => $this->status->ai($tenantId),
            'search' => $this->status->search($tenantId),
            'schedule' => [
                'enabled' => (bool) ($profile?->research_enabled),
                'frequency' => $profile?->research_frequency ?? 'daily',
                'time' => $profile ? $this->profiles->scheduleTime($profile) : config('signals.opportunities.default_schedule_time'),
                'timezone' => config('signals.timezone'),
                'next_run_at' => $next?->toIso8601String(),
            ],
            'runtime' => $this->status->runtime(),
        ]]);
    }

    public function testAi(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return response()->json(['status' => 1, 'data' => $this->status->testAi($identity['sub_institute_id'], $identity['user_id'])]);
    }

    public function testSearch(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $driver = $request->input('provider');
        if ($driver !== null && ! in_array($driver, SearchSettings::SELECTABLE, true)) {
            return response()->json(['status' => 0, 'message' => 'Unknown web search provider.'], 422);
        }

        return response()->json(['status' => 1, 'data' => $this->status->testSearch($identity['sub_institute_id'], $identity['user_id'], $driver)]);
    }

    /**
     * Choose the organisation's web search provider and save its SearXNG settings. The organisation comes from the signed-in caller only. An
     * unsent setting keeps its saved value; a blank token keeps the saved one, unless the address changed (a token is never sent to a new one).
     */
    public function updateSearch(Request $request, SearchSettings $settings, SearXNGEndpoint $endpoint): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        $v = Validator::make($request->all(), [
            'provider' => ['required', Rule::in(SearchSettings::SELECTABLE)],
            'searxng' => 'sometimes|array',
            'searxng.base_url' => 'nullable|string|max:300',
            'searxng.token' => ['nullable', 'string', 'max:500', 'regex:/^[\x21-\x7E]*$/'],
            'searxng.clear_token' => 'sometimes|boolean',
            'searxng.timeout' => 'sometimes|integer|min:3|max:60',
            'searxng.connect_timeout' => 'sometimes|integer|min:1|max:15',
            'searxng.language' => ['sometimes', 'string', 'regex:/^(auto|all|[a-z]{2,3}(-[A-Z]{2})?)$/'],
            'searxng.results' => 'sometimes|integer|min:1|max:50',
            'searxng.safesearch' => 'sometimes|integer|min:0|max:2',
            'searxng.time_range' => ['sometimes', Rule::in(SearchSettings::TIME_RANGES)],
            'searxng.engines' => ['nullable', 'string', 'max:300', 'regex:/^[a-z0-9 _.,\-]*$/i'],
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        if (! $settings->storageReady()) {
            return response()->json(['status' => 0, 'code' => 'storage_not_ready', 'message' => 'The choice cannot be saved yet: an administrator must run the pending database migration (php artisan migrate) once.'], 503);
        }

        $provider = (string) $request->input('provider');
        $current = $settings->for($tenantId);
        $next = $current['searxng'];
        $input = (array) $request->input('searxng', []);

        foreach (['timeout', 'connect_timeout', 'results', 'safesearch'] as $key) {
            if (isset($input[$key])) {
                $next[$key] = (int) $input[$key];
            }
        }
        foreach (['language', 'time_range'] as $key) {
            if (isset($input[$key])) {
                $next[$key] = (string) $input[$key];
            }
        }
        if (array_key_exists('engines', $input)) {
            $next['engines'] = trim((string) $input['engines']);
        }
        if (array_key_exists('base_url', $input)) {
            $url = trim((string) $input['base_url']);
            if ($url !== '' && $url !== $current['searxng']['base_url']) {
                $checked = $endpoint->inspect($url);
                if (! $checked['ok']) {
                    return response()->json(['status' => 0, 'code' => 'url_not_allowed', 'message' => $checked['error'], 'errors' => ['searxng.base_url' => [$checked['error']]]], 422);
                }
                $url = $checked['base'];
            }
            if ($url !== $current['searxng']['base_url']) {
                $next['token'] = '';
            }
            $next['base_url'] = $url;
        }
        if (! empty($input['token'])) {
            $next['token'] = (string) $input['token'];
        } elseif (! empty($input['clear_token'])) {
            $next['token'] = '';
        }

        if ($provider === 'searxng' && $next['base_url'] === '' && trim((string) config('signals.web_search.searxng.url', '')) === '') {
            return response()->json(['status' => 0, 'code' => 'incomplete', 'message' => 'Enter the SearXNG base URL.', 'errors' => ['searxng.base_url' => ['Enter the SearXNG base URL.']]], 422);
        }

        $changed = array_keys(array_filter($next, fn ($value, $key) => $value !== $current['searxng'][$key], ARRAY_FILTER_USE_BOTH));
        if ($provider !== $current['driver'] || $current['source'] !== 'tenant') {
            array_unshift($changed, 'provider');
        }
        if ($changed !== []) {
            $settings->save($tenantId, $provider, $next, $changed, $identity['user_id'] ?? null);
        }

        return response()->json(['status' => 1, 'message' => 'Active web search provider: ' . SearchProviderFactory::label($provider) . '.', 'data' => $this->status->search($tenantId)]);
    }
}
