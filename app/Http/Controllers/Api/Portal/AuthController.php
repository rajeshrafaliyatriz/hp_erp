<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\Auth\LoginId;
use App\Domain\CustomerPortal\Auth\PortalAccounts;
use App\Domain\CustomerPortal\Auth\PortalLinks;
use App\Domain\CustomerPortal\Auth\PortalLogin;
use App\Domain\CustomerPortal\Auth\PortalPasswords;
use App\Domain\CustomerPortal\Auth\PortalThrottle;
use App\Domain\CustomerPortal\Auth\PortalTokens;
use App\Domain\CustomerPortal\PortalProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Signing in, the invitation and reset links, and passwords (docs/customer-portal/CONTRACT.md sections 3 and 5). Everything before signing in is rate limited by
 * the address and by what was typed, and none of it says whether an account exists.
 */
class AuthController extends PortalApiController
{
    private const WRONG = 'Wrong e-mail or mobile number, or password.';

    private const LOCKED = 'Too many tries. Please wait 15 minutes and try again, or use "Forgot password".';

    private const SLOW_DOWN = 'Too many requests. Please wait a minute and try again.';

    /** A generous ceiling per address: every customer may reach the API through one front-end server (section 3). */
    private const PER_ADDRESS = 120;

    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['login' => 'required|string|max:191', 'password' => 'required|string|max:1024']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $typed = trim((string) $request->input('login'));
        $login = LoginId::fromInput($typed);
        $key = $login[1] ?? mb_strtolower($typed);

        if (PortalThrottle::over('login', $key, 5, 60) || PortalThrottle::over('login-ip', (string) $request->ip(), 300, 60)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }
        if (PortalThrottle::locked($key)) {
            return $this->fail(self::LOCKED, 423);
        }

        $result = PortalLogin::attempt($login, $this->secret($request, 'password'), $key);

        return match ($result['result']) {
            PortalLogin::OK => $this->ok('Signed in.', PortalLogin::signIn($result['account'], $result['contact'], $request->ip(), $request->userAgent())),
            PortalLogin::CHOOSE => $this->ok('Choose which account to open.', ['chooseToken' => $result['chooseToken'], 'choices' => $result['choices']]),
            PortalLogin::LOCKED => $this->fail(self::LOCKED, 423),
            default => $this->fail(self::WRONG, 401),
        };
    }

    public function choose(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['chooseToken' => 'required|string|max:4000', 'key' => ['required', 'regex:/^\d{1,2}$/']]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }
        if (PortalThrottle::over('choose', (string) $request->ip(), self::PER_ADDRESS, 60)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }

        $picked = PortalLogin::choose((string) $request->input('chooseToken'), (string) $request->input('key'));

        return $picked === null
            ? $this->fail('That choice has expired. Please sign in again.')
            : $this->ok('Signed in.', PortalLogin::signIn($picked['account'], $picked['contact'], $request->ip(), $request->userAgent()));
    }

    /** What an invitation or reset link is for, before a password is chosen. A link that cannot be used says only that. */
    public function activation(Request $request): JsonResponse
    {
        if (PortalThrottle::over('activation', (string) $request->ip(), self::PER_ADDRESS, 60)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }

        $token = $request->query('token');
        $opened = PortalLinks::open(is_string($token) ? $token : '');

        return $this->ok('Link checked.', $opened === null
            ? ['valid' => false, 'kind' => null, 'firstName' => null, 'supplierName' => null, 'loginHint' => null]
            : [
                'valid' => true,
                'kind' => $opened['link']->kind,
                'firstName' => trim((string) $opened['contact']->first_name),
                'supplierName' => PortalProfile::supplierName((int) $opened['account']->sub_institute_id),
                'loginHint' => LoginId::mask($opened['account']->login_email, $opened['account']->login_mobile),
            ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['token' => 'required|string|max:200', 'password' => 'required|string|max:1024']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }
        if (PortalThrottle::over('activate', (string) $request->ip(), self::PER_ADDRESS, 60)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }

        $opened = PortalLinks::open((string) $request->input('token'));

        if ($opened === null) {
            return $this->fail(PortalLinks::BAD_LINK);
        }

        $result = PortalLinks::setPassword($opened, $this->secret($request, 'password'));

        return $result['problem'] !== null
            ? $this->fail($result['problem'])
            : $this->ok('Your password is set.', PortalLogin::signIn($result['account'], $opened['contact'], $request->ip(), $request->userAgent()));
    }

    public function forgot(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['login' => 'required|string|max:191']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $typed = trim((string) $request->input('login'));
        $login = LoginId::fromInput($typed);

        if (PortalThrottle::over('forgot', $login[1] ?? mb_strtolower($typed), 3, 900) || PortalThrottle::over('forgot-ip', (string) $request->ip(), 300, 3600)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }

        if ($login !== null) {
            // After the answer has been sent: the time taken says nothing about whether an account exists.
            defer(fn () => PortalLinks::sendResets($login));
        }

        return $this->ok('If that e-mail or mobile number has a portal account with an e-mail address, we have e-mailed a link to set a new password. Otherwise ask your supplier for a new link.');
    }

    public function logout(Request $request): JsonResponse
    {
        $who = $this->who($request);
        PortalTokens::endSession($who->tenant, $who->tokenId);

        return $this->ok('Signed out.');
    }

    /** Changing a password signs the person out everywhere (section 3), this session included: the front end sends them to sign in again. */
    public function password(Request $request): JsonResponse
    {
        $who = $this->who($request);
        $validator = Validator::make($request->all(), ['currentPassword' => 'required|string|max:1024', 'newPassword' => 'required|string|max:1024']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }
        if (PortalThrottle::over('password', (string) $who->accountId, 5, 60)) {
            return $this->fail(self::SLOW_DOWN, 429);
        }

        $account = PortalAccounts::find($who->tenant, $who->accountId);

        if (PortalLogin::isLocked($account)) {
            return $this->fail(self::LOCKED, 423);
        }

        // Never 401: that would send a signed-in person to the sign-in page for a mistyped password.
        if (! PortalPasswords::check($this->secret($request, 'currentPassword'), $account->password_hash)) {
            PortalLogin::countWrong($account);

            return $this->fail('Your current password is not correct.');
        }

        $new = $this->secret($request, 'newPassword');
        $problem = PortalPasswords::problemFor($account, $new, PortalProfile::passwordContext($account, $who->contact));

        if ($problem !== null) {
            return $this->fail($problem);
        }

        DB::table('crm_portal_accounts')->where('sub_institute_id', $who->tenant)->where('id', $account->id)->update([
            'password_hash' => PortalPasswords::hash($new),
            'password_changed_at' => now(),
            'failed_attempts' => 0,
            'updated_at' => now(),
        ]);
        PortalTokens::endSessions($who->tenant, (int) $account->id);
        PortalTokens::revokeLinks($who->tenant, (int) $account->id);

        return $this->ok('Your password was changed. Please sign in again.');
    }
}
