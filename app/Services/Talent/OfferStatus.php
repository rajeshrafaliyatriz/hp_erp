<?php

namespace App\Services\Talent;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one answer to "has this offer been accepted?".
 *
 * `talent_offers.status` is ENUM('draft','sent','rejected','expired') on every database (SHOW COLUMNS on dev and live, 21 Dec 2026) and can never hold 'accepted'.
 * Acceptance is recorded in `talent_offer_acceptances` (decision = 'accepted', `accepted_employee_id` = the person it created). Every reader that needs "accepted" asks
 * here, so the Offers list, the onboarding guards, the "start from offer" picker and the candidate's tracking page cannot disagree about it again.
 *
 * The 19 Dec guards compared `talent_offers.status` with 'accepted' directly: that comparison can never be true, so Start-onboarding-from-offer failed for every offer
 * (and, through a `deleted_at` lookup on a table that has no such column, failed with a database error when an offer id was supplied at all).
 */
final class OfferStatus
{
    /**
     * The accepted offers of one organisation: offer id => the employee that accepting it produced (null when none was recorded).
     *
     * @param  list<int>|null  $offerIds  limit to these offers; null = every accepted offer of the organisation
     * @return Collection<int, int|null>
     */
    public static function accepted(int $tenant, ?array $offerIds = null): Collection
    {
        return DB::table('talent_offer_acceptances')
            ->where('sub_institute_id', $tenant)
            ->where('decision', 'accepted')
            ->whereNull('deleted_at')
            ->when($offerIds !== null, fn ($query) => $query->whereIn('offer_id', $offerIds ?: [0]))
            ->pluck('accepted_employee_id', 'offer_id');
    }

    public static function isAccepted(int $tenant, int $offerId): bool
    {
        return self::accepted($tenant, [$offerId])->has($offerId);
    }

    /** The employee an accepted offer produced, or null (not accepted, or accepted without a recorded employee). */
    public static function employeeOf(int $tenant, int $offerId): ?int
    {
        $employee = self::accepted($tenant, [$offerId])->get($offerId);

        return $employee ? (int) $employee : null;
    }

    /**
     * What a person should read for an offer: 'accepted' once accepted, otherwise what the offer is in effect today (effective()).
     *
     * @param  Collection<int, int|null>  $accepted  the result of accepted() for the same organisation
     */
    public static function presented(object $offer, Collection $accepted): string
    {
        return $accepted->has($offer->id) ? 'accepted' : self::effective($offer);
    }

    // ── AN OFFER IS VALID FOR 14 DAYS (24 Dec 2026) ─────────────────────────────────────────────────────────────────────────────────────────────

    /** How many days an offer stays valid after it is sent, unless HR chose another last day. The same 14 days as the candidate's own link (OfferLinkService::TTL_DAYS). */
    public const VALID_DAYS = 14;

    /** The most days HR may ask an offer to stay valid (`valid_days`). */
    public const MAX_VALID_DAYS = 90;

    /** The date today, the day an offer's last day is compared with (the application's own clock: a test freezes it). */
    private static function today(): string
    {
        return now()->toDateString();
    }

    /** The last day an offer sent today can be accepted: today plus `$days` (14 unless HR chose), as a plain date. */
    public static function lastDayFor(?int $days = null): string
    {
        return now()->addDays($days ?? self::VALID_DAYS)->toDateString();
    }

    /**
     * HR's own choice of the last day, from a request: `expires_at` (a date) or `valid_days` (a whole number from 1 to 90). `expires_at` wins when both are sent, but both are checked. Nothing
     * sent is not a problem: the offer gets the default when it is sent.
     *
     * A date in the past, or more than a year from today, is refused with a plain sentence, and so is a number of days that is not a whole number from 1 to 90.
     *
     * @return array{0: ?string, 1: ?string} [the last day or null, the sentence that refuses the value or null]
     */
    public static function requestedLastDay(mixed $expiresAt, mixed $validDays): array
    {
        $date = null;

        if ($validDays !== null && $validDays !== '') {
            $days = is_int($validDays) ? $validDays : (is_string($validDays) && preg_match('/^\d{1,4}$/', trim($validDays)) === 1 ? (int) trim($validDays) : 0);

            if ($days < 1 || $days > self::MAX_VALID_DAYS) {
                return [null, 'An offer can stay valid for 1 to ' . self::MAX_VALID_DAYS . ' days.'];
            }

            $date = self::lastDayFor($days);
        }

        if ($expiresAt !== null && $expiresAt !== '') {
            $text = is_string($expiresAt) ? trim($expiresAt) : '';

            try {
                $parsed = preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1 ? \Illuminate\Support\Carbon::createFromFormat('Y-m-d', substr($text, 0, 10)) : false;
            } catch (\Throwable) {
                $parsed = false;
            }

            if (!$parsed || $parsed->format('Y-m-d') !== substr($text, 0, 10)) {
                return [null, 'Choose a real date for the last day an offer can be accepted.'];
            }

            $day = $parsed->toDateString();

            if ($day < self::today()) {
                return [null, 'The last day an offer can be accepted cannot be in the past.'];
            }

            if ($day > now()->addYear()->toDateString()) {
                return [null, 'The last day an offer can be accepted cannot be more than a year from today.'];
            }

            $date = $day;
        }

        return [$date, null];
    }

    /** True when the offer has a last day and it is before today. A NULL or empty last day is no expiry at all (every offer that existed before the 14-day rule). */
    public static function isPastItsLastDay(object $offer): bool
    {
        $last = substr(trim((string) ($offer->expires_at ?? '')), 0, 10);

        return $last !== '' && $last < self::today();
    }

    /**
     * What an offer is IN EFFECT today. A SENT offer whose last day (`expires_at`, inclusive) is before today is 'expired': nothing is stored and nothing sweeps, the status is worked out
     * when it is read. Every other offer is what its stored status says (a draft is not out, so it has no clock; an accepted offer is told apart by OfferStatus::accepted()).
     */
    public static function effective(object $offer): string
    {
        $status = (string) ($offer->status ?? '');

        return $status === 'sent' && self::isPastItsLastDay($offer) ? 'expired' : $status;
    }

    /**
     * Narrow a query on `talent_offers` to the offers that are NOT past their last day: no last day (NULL) or one that is today or later. The set-wise twin of effective(), for the
     * readers that count or pick offers in SQL (the candidate's tracking page, the requisition delete).
     *
     * @template TQuery of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereStillValid($query, string $column = 'expires_at')
    {
        return $query->where(fn ($open) => $open->whereNull($column)->orWhere($column, '>=', self::today()));
    }
}
