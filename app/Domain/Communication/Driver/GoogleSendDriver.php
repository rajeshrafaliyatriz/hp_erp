<?php

namespace App\Domain\Communication\Driver;

use App\Domain\Communication\Seam\GatewayGuard;
use App\Domain\Communication\Seam\Redact;
use App\Domain\Communication\Seam\SendContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * E-mail sent AS a person or a team through their Google account (`google:<id>`), with the SEND-ONLY Gmail scope (`gmail.send`): the connection can write a message, never read a mailbox.
 *
 * HIDDEN AND BLOCKED until the owner supplies a Google Cloud OAuth client (`config('communication.google')`, the keys `COMM_GOOGLE_CLIENT_ID` and `_SECRET` in the local .env): without
 * them every send is refused in a sentence, and nothing lists a Google account. The connect flow (the consent screen, storing the refresh token) is not built for the same reason; the
 * driver is built and contract-tested against faked Google answers so that it is ready the day the client exists. Honest limit: Google gives a Testing app's refresh token seven days
 * unless the app is verified; the driver turns the resulting `invalid_grant` into "reconnect" rather than into a retry.
 *
 * One send is two requests: a refresh token for a short-lived access token (Google's token endpoint), then `users.messages.send` with the whole message as one RFC 2822 text,
 * base64url-encoded in `raw`. The reply is the message id, which is all "accepted" can mean: Gmail taking the message says nothing about the recipient's inbox, so nothing here ever
 * says "delivered".
 *
 * The safety floor is asked EXACTLY as for SMS and WhatsApp (GatewayGuard decides, inside SendContext so it records nothing): this driver talks to Google directly, so it has no
 * mail-listener seam under it and must hold the line itself.
 */
final class GoogleSendDriver implements Driver
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const SEND_URL = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';

    public function send(DriverMessage $message): DriverResult
    {
        if (preg_match('/^google:(\d+)$/', $message->accountKey, $found) !== 1) {
            return DriverResult::failed('This is not a Google account this system knows how to send through.');
        }

        $account = DB::table('g2g_comm_account')->where('id', (int) $found[1])->where('driver', 'google_send')->whereNull('deleted_at')->first();

        if ($account === null || ! $message->mayUseAccountOf((int) $account->sub_institute_id)) {
            return DriverResult::failed('That Google account is not available to this organisation any more.');
        }

        if ($account->state !== 'connected') {
            return DriverResult::failed('This Google account is not connected. Its owner has to connect it again.');
        }

        $clientId = (string) config('communication.google.client_id');
        $clientSecret = (string) config('communication.google.client_secret');

        if ($clientId === '' || $clientSecret === '') {
            return DriverResult::failed('Google sign-in is not set up on this server yet, so nothing can be sent through a Google account.');
        }

        try {
            $refresh = (string) (json_decode(Crypt::decryptString((string) $account->credentials), true)['refresh_token'] ?? '');
        } catch (Throwable) {
            $refresh = '';
        }

        if ($refresh === '') {
            return $this->reconnect((int) $account->id, 'The saved Google connection could not be read. Its owner has to connect it again.');
        }

        // the floor, as for every other direct sender
        $held = SendContext::run(fn () => (new GatewayGuard())->before('email', $message->tenantId, $message->to, $message->accountKey));

        if ($held['held']) {
            return DriverResult::held($held['sentence']);
        }

        try {
            $token = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'client_id' => $clientId, 'client_secret' => $clientSecret, 'refresh_token' => $refresh, 'grant_type' => 'refresh_token',
            ]);

            if (! $token->successful() || empty($token->json('access_token'))) {
                return $this->tokenRefused((int) $account->id, $token->status(), (string) $token->json('error'));
            }

            $mime = (new Email())
                ->from(new Address((string) $account->identity))
                ->to($message->toName ? new Address($message->to, $message->toName) : new Address($message->to))
                ->subject((string) $message->subject)
                ->text($message->body)
                ->toString();

            $sent = Http::withToken((string) $token->json('access_token'))->acceptJson()->timeout(20)->post(self::SEND_URL, ['raw' => rtrim(strtr(base64_encode($mime), '+/', '-_'), '=')]);
        } catch (ConnectionException $e) {
            // the request went out and no answer came back: Google may or may not have sent it. Never retried blindly.
            return DriverResult::unknown('Google stopped answering, so we cannot tell whether it sent the message. Check the sent folder of that account before sending it again.');
        } catch (Throwable $e) {
            return DriverResult::failed('The message could not be handed to Google: ' . (Redact::text($e->getMessage(), 160) ?? 'no reason was given') . '.', false);
        }

        if ($sent->successful() && ! empty($sent->json('id'))) {
            return DriverResult::accepted((string) $sent->json('id'));
        }

        return $this->sendRefused((int) $account->id, $sent->status(), (string) $sent->json('error.status'), (string) $sent->json('error.errors.0.reason'));
    }

    private function tokenRefused(int $accountId, int $status, string $error): DriverResult
    {
        // Google says the connection is gone (the person removed the app, or a Testing app's seven days ran out)
        if ($error === 'invalid_grant' || $status === 400 || $status === 401) {
            return $this->reconnect($accountId, 'Google says this connection has expired or was removed. Its owner has to connect it again.');
        }

        return DriverResult::failed('Google could not be reached to start the send (it answered ' . $status . ').', $status === 429 || $status >= 500);
    }

    private function sendRefused(int $accountId, int $status, string $googleStatus, string $reason): DriverResult
    {
        if ($status === 401 || ($status === 403 && in_array($reason, ['insufficientPermissions', 'forbidden'], true)) || $googleStatus === 'UNAUTHENTICATED') {
            return $this->reconnect($accountId, 'Google no longer allows this account to send. Its owner has to connect it again.');
        }

        // Gmail's per-user and daily sending limits, and Google's own trouble: waiting helps
        if ($status === 429 || $status >= 500 || in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded'], true)) {
            return DriverResult::failed('Google is limiting how much this account may send right now.', true);
        }

        return DriverResult::failed('Google did not take the message (it answered ' . $status . ').', false);
    }

    /** The account can no longer send until its owner connects it again: say so on the account itself, so every screen and the resolver see it. */
    private function reconnect(int $accountId, string $sentence): DriverResult
    {
        DB::table('g2g_comm_account')->where('id', $accountId)->update(['state' => 'needs_reconnect', 'updated_at' => gmdate('Y-m-d H:i:s')]);

        return DriverResult::failed($sentence, false);
    }
}
