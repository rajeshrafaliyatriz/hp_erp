<?php

namespace App\Domain\CustomerPortal\Auth;

use Illuminate\Http\Request;

/**
 * Who is calling the portal API. Built by App\Http\Middleware\PortalAuth from the session token and nothing else: the tenant, the organisation and the contact
 * are never taken from the request (docs/customer-portal/CONTRACT.md section 3).
 */
final class PortalSession
{
    public const ATTRIBUTE = 'portal.session';

    public function __construct(
        public readonly int $tenant,
        public readonly int $organizationId,
        public readonly int $contactId,
        public readonly int $accountId,
        public readonly int $tokenId,
        public readonly bool $billing,
        public readonly bool $tickets,
        public readonly object $account,
        public readonly object $contact,
    ) {
    }

    /** The session of this request. Only portal.auth sets it, so a route that reads it without the middleware fails loudly instead of running as nobody. */
    public static function of(Request $request): self
    {
        $session = $request->attributes->get(self::ATTRIBUTE);

        if (! $session instanceof self) {
            throw new \LogicException('This route needs the portal.auth middleware.');
        }

        return $session;
    }

    /** The live session a bearer token stands for, or null. The account is checked against its contact every time. */
    public static function fromToken(string $plain): ?self
    {
        $row = PortalTokens::findSession($plain);

        if (! $row) {
            return null;
        }

        $account = PortalAccounts::find((int) $row->sub_institute_id, (int) $row->account_id);

        if (! $account || $account->status !== PortalAccounts::ACTIVE) {
            PortalTokens::endSession((int) $row->sub_institute_id, (int) $row->id);

            return null;
        }

        $contact = PortalAccounts::verify($account);

        if ($contact === null || PortalAccounts::barred($account)) {
            return null;
        }

        PortalTokens::touch($row);

        return new self(
            (int) $account->sub_institute_id,
            (int) $account->organization_id,
            (int) $account->contact_id,
            (int) $account->id,
            (int) $row->id,
            (int) $account->perm_billing === 1,
            (int) $account->perm_tickets === 1,
            $account,
            $contact,
        );
    }
}
