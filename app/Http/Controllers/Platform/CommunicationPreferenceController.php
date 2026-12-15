<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\AccountView;
use App\Domain\Communication\Api\PreferenceService;
use App\Domain\Communication\Api\Refusal;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Store\Settings;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `GET` and `PUT /api/account/communication`: what the SIGNED-IN PERSON chooses to receive, by kind of message and by way of sending (CONTRACT.md 9a and 9b item 5).
 *
 * It sits with the other Communication controllers and extends the same base, but it is NOT a platform route: it asks only for a signed-in token (`api.token`, like every
 * /api/account/* route) and acts on that token's own person in that token's own organisation, so there is no id in the request to change. Its envelope is the existing ACCOUNT
 * envelope (`{status, message, data}`), not the platform one, because that is what the profile screens already parse.
 */
class CommunicationPreferenceController extends CommunicationBaseController
{
    use ResolvesApiIdentity;

    public function __construct(private readonly PreferenceService $preferences, private readonly AccountView $accounts)
    {
    }

    public function show(Request $request): JsonResponse
    {
        try {
            $me = $this->me($request);

            return $me instanceof JsonResponse ? $me : $this->ok($this->payload($me[0], $me[1]));
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    public function update(Request $request): JsonResponse
    {
        try {
            $me = $this->me($request);

            if ($me instanceof JsonResponse) {
                return $me;
            }

            [$tenant, $user] = $me;
            // filter_var reads a MISSING value as false, which here would mean "switch it off": a missing or unreadable answer is refused instead
            $raw = $request->input('on');
            $on = $raw === null ? null : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if (! is_string($request->input('category')) || ! is_string($request->input('channel')) || $on === null) {
                throw Refusal::invalid('Nothing was changed.', ['category' => 'Say which kind of message, which way of sending, and on or off.']);
            }

            $this->preferences->write($tenant, $user, (string) $request->input('category'), (string) $request->input('channel'), $on);

            return $this->ok($this->payload($tenant, $user), 'Saved.');
        } catch (Throwable $e) {
            return $this->fail($e);
        }
    }

    /**
     * Organisation and person, from the token. The route's `api.token` has already refused an unknown token; what can still come back as a response is the account with no
     * organisation, whose answer (400) is the existing one and is passed on unchanged.
     *
     * @return array{0: int, 1: int}|JsonResponse
     */
    private function me(Request $request): array|JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        return is_array($identity) ? [(int) $identity['sub_institute_id'], (int) $identity['user_id']] : $identity;
    }

    /** @return array<string, mixed> */
    private function payload(int $tenant, int $user): array
    {
        return $this->preferences->read($tenant, $user) + [
            'my_accounts' => $this->accounts->mine($tenant, $user, Settings::value($tenant, Settings::ZONE) ?? When::DEFAULT_ZONE),
        ];
    }

    private function ok(array $data, string $message = ''): JsonResponse
    {
        return response()->json(['status' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(Throwable $e): JsonResponse
    {
        $platform = $this->handle($e);
        $body = $platform->getData(true);

        return response()->json(['status' => false, 'message' => (string) ($body['message'] ?? ''), 'errors' => $body['errors'] ?? null], $platform->getStatusCode());
    }
}
