<?php

namespace App\Domain\Signals\Opportunities;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads and writes the contacts found for an organisation (g2g_signal_contacts). Always tenant-scoped. Tolerates the table not existing yet
 * (the migration not run): it then reads as "no contacts" and writes nothing, so a signal is displayed exactly as before.
 */
final class SignalContactStore
{
    private const TABLE = 'g2g_signal_contacts';
    private const FIELDS = ['full_name', 'designation', 'email', 'phone', 'linkedin_url', 'website', 'location', 'source_url', 'email_source_url', 'phone_source_url', 'role_searched'];

    public static function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function hasColumn(string $column): bool
    {
        try {
            return \App\Support\ColumnExists::has(self::TABLE, $column);
        } catch (\Throwable) {
            return false;
        }
    }

    /** A LinkedIn profile URL reduced to what identifies it (host and query stripped, lower case), or null when it is not a profile URL. */
    private static function linkedinKey(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || ! preg_match('~linkedin\.com/(in|pub)/([^/?#\s]+)~i', $url, $m)) {
            return $url === '' ? null : strtolower(rtrim(preg_replace('~^https?://(www\.)?~i', '', preg_split('~[?#]~', $url)[0]), '/'));
        }

        return 'linkedin.com/in/' . strtolower(rawurldecode($m[2]));
    }

    /** Same name, designation and source page, and no email / phone / LinkedIn on either side that differs: one finding seen twice, not two people. */
    private static function sameFinding(array $row, object $e): bool
    {
        foreach (['full_name', 'designation', 'source_url'] as $f) {
            if ($row[$f] === null || $row[$f] === '' || mb_strtolower((string) $row[$f]) !== mb_strtolower(trim((string) ($e->{$f} ?? '')))) {
                return false;
            }
        }
        if ($row['email'] !== null && $e->email !== null && $e->email !== '' && strtolower((string) $e->email) !== strtolower($row['email'])) {
            return false;
        }
        if ($row['phone'] !== null && $e->phone !== null && $e->phone !== '' && (string) $e->phone !== $row['phone']) {
            return false;
        }
        $a = self::linkedinKey($row['linkedin_url']);
        $b = self::linkedinKey($e->linkedin_url ?? null);

        return ! ($a !== null && $b !== null && $a !== $b);
    }

    /** @param  list<array<string, mixed>>  $contacts  @return int how many contacts were added or completed */
    public static function save(int $tenantId, int $companyId, ?int $opportunityId, array $contacts): int
    {
        if (! self::ready()) {
            return 0;
        }
        $changed = 0;
        $existing = DB::table(self::TABLE)->where('sub_institute_id', $tenantId)->where('company_id', $companyId)->get();
        $place = null;   // the company's place, read once and only when a new person is added
        foreach ($contacts as $c) {
            $row = [];
            foreach (self::FIELDS as $f) {
                $v = isset($c[$f]) ? trim((string) $c[$f]) : '';
                $row[$f] = $v === '' ? null : mb_substr($v, 0, in_array($f, ['linkedin_url', 'website', 'source_url', 'email_source_url', 'phone_source_url'], true) ? 490 : 190);
            }
            // Only values that pass the same checks as everywhere else are ever stored.
            if ($row['email'] !== null && ! SignalContact::validEmail($row['email'])) {
                $row['email'] = $row['email_source_url'] = null;
            }
            if ($row['phone'] !== null && ($n = SignalContact::normalisePhone($row['phone'])) === null) {
                $row['phone'] = $row['phone_source_url'] = null;
            } elseif ($row['phone'] !== null) {
                $row['phone'] = $n;
            }
            // The organisation's own Facebook / Instagram page is kept as a row of its own, labelled by its designation, with the page it came from.
            $profilePage = $row['website'] !== null && $row['source_url'] !== null && str_starts_with((string) $row['designation'], 'Company ');
            if ($row['email'] === null && $row['phone'] === null && $row['full_name'] === null && $row['linkedin_url'] === null && ! $profilePage) {
                continue;
            }
            // A person is the same person only on STRONG identity: the same email, the same phone, or the same LinkedIn profile. A name is never enough
            // (two people can share one), and designation / organisation are only supporting evidence. Anything less certain stays a separate row.
            // The one weaker case is the SAME FINDING seen again: identical name AND designation AND source page, with no identifier that contradicts it.
            $li = self::linkedinKey($row['linkedin_url']);
            $match = $existing->first(fn ($e) => ($row['email'] !== null && strtolower((string) $e->email) === strtolower($row['email']))
                || ($row['phone'] !== null && (string) $e->phone === $row['phone'])
                || ($li !== null && self::linkedinKey($e->linkedin_url ?? null) === $li)
                || ($profilePage && strtolower((string) $e->website) === strtolower($row['website']) && (string) $e->designation === (string) $row['designation'])
                || self::sameFinding($row, $e));
            $now = now();
            // The verification tier computed by ContactVerifier; anything else (or no value) is stored as unverified. Never assumed verified.
            $status = in_array((string) ($c['verification_status'] ?? ''), ContactVerifier::ALL, true) ? (string) $c['verification_status'] : ContactVerifier::UNVERIFIED;
            if ($match) {
                $fill = [];
                foreach ($row as $f => $v) {
                    if ($v !== null && ($match->{$f} === null || $match->{$f} === '')) {
                        $fill[$f] = $v;
                    }
                }
                // The same address seen again on a better page: its tier may rise from unverified, never fall and never replace a tier set by a person.
                if (isset($match->verification_status) && $match->verification_status === ContactVerifier::UNVERIFIED && $status !== ContactVerifier::UNVERIFIED && self::hasColumn('verification_status')
                    && $row['email'] !== null && strtolower((string) $match->email) === strtolower($row['email'])) {
                    $fill['verification_status'] = $status;
                }
                if ($fill !== []) {
                    DB::table(self::TABLE)->where('id', $match->id)->where('sub_institute_id', $tenantId)->update($fill + ['researched_at' => $now, 'updated_at' => $now]);
                    $changed++;
                }

                continue;
            }
            // A person found for a company is at that company: they take its place (state, city, country) when they are added - the `location` text they already got was the company's too.
            $place ??= self::companyPlace($tenantId, $companyId);
            $id = DB::table(self::TABLE)->insertGetId($row + $place + [
                'sub_institute_id' => $tenantId, 'company_id' => $companyId, 'opportunity_id' => $opportunityId,
                'verification_status' => $status, 'researched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $existing->push((object) ($row + ['id' => $id, 'verification_status' => $status]));
            $changed++;
        }

        return $changed;
    }

    /**
     * The columns that carry a company's place onto a new person of it (GeoWriter: ids, country, how it was found; only the columns this host has). Nothing when this host has not run
     * the database step for either table, or the company names no place, so the person is stored exactly as before. A place is copied, never worked out: a company with no place
     * gives its people none.
     *
     * @return array<string, mixed>
     */
    private static function companyPlace(int $tenantId, int $companyId): array
    {
        if (! \App\Domain\Geo\GeoWriter::ready('company') || ! \App\Domain\Geo\GeoWriter::ready('signal_contact')) {
            return [];
        }
        $company = DB::table('g2g_companies')->where('sub_institute_id', $tenantId)->where('id', $companyId)->first();
        if ($company === null) {
            return [];
        }

        return \App\Domain\Geo\GeoWriter::attributes('signal_contact', \App\Domain\Geo\GeoWriter::placeOf('company', $company));
    }

    /** @param  list<int>  $companyIds  @return array<int, list<array<string, mixed>>> contacts per company, most complete first */
    public static function forCompanies(int $tenantId, array $companyIds): array
    {
        if ($companyIds === [] || ! self::ready()) {
            return [];
        }
        $out = [];
        $q = DB::table(self::TABLE)->where('sub_institute_id', $tenantId)->whereIn('company_id', $companyIds);
        // A person removed from the Outreach lists (a soft delete) is not shown on the signal either. A server that has not run the Outreach migration has no such column.
        if (self::hasColumn('deleted_at')) {
            $q->whereNull('deleted_at');
        }
        foreach ($q->orderBy('id')->get() as $r) {
            $out[(int) $r->company_id][] = (array) $r;
        }
        foreach ($out as &$list) {
            usort($list, fn ($a, $b) => self::score($b) <=> self::score($a));
        }

        return $out;
    }

    private static function score(array $c): int
    {
        return ($c['email'] ? 4 : 0) + ($c['phone'] ? 4 : 0) + ($c['full_name'] ? 2 : 0) + ($c['designation'] ? 1 : 0) + ($c['linkedin_url'] ? 1 : 0)
            + (! empty($c['is_primary']) ? 10 : 0) + (($c['verification_status'] ?? '') === ContactVerifier::VERIFIED ? 2 : 0);
    }

    /**
     * Marks ONE contact of the company as primary, only when the company has none: a primary chosen by a person (or by an earlier lookup) is never replaced, and
     * nobody is ever un-marked. The best contact by ContactRanker (role fit, completeness, source authority, verification); a person who cannot be contacted
     * (opted out, suppressed) and company profile pages are never chosen. Does nothing when the column does not exist yet.
     *
     * @param  list<string>  $roles  the roles the signal calls for, most relevant first
     * @return ?int the id marked primary, or null when nothing was changed
     */
    public static function assignPrimary(int $tenantId, int $companyId, array $roles = [], ?string $orgDomain = null): ?int
    {
        if (! self::ready() || ! self::hasColumn('is_primary')) {
            return null;
        }
        $q = DB::table(self::TABLE)->where('sub_institute_id', $tenantId)->where('company_id', $companyId);
        if (self::hasColumn('deleted_at')) {
            $q->whereNull('deleted_at');
        }
        $rows = array_map(fn ($r) => (array) $r, $q->orderBy('id')->get()->all());
        foreach ($rows as $r) {
            if (! empty($r['is_primary'])) {
                return null;
            }
        }
        $best = ContactRanker::best($rows, $roles, $orgDomain);
        if ($best === null) {
            return null;
        }
        $update = ['is_primary' => 1];
        if (self::hasColumn('updated_at')) {
            $update['updated_at'] = now();
        }
        DB::table(self::TABLE)->where('id', $best['id'])->where('sub_institute_id', $tenantId)->where('company_id', $companyId)->update($update);

        return (int) $best['id'];
    }

    // ---------------------------------------------------------------------------------------------------------------------------------
    // Durable state (g2g_contact_research_state): the recheck marker, the last attempt, the daily search budgets and the in-flight claim live in the DATABASE
    // so a cache flush, an array/file cache store or a restart cannot cause a repeat paid search. The cache stays a fast path / the fallback when the table
    // does not exist yet (the migration not run): everything then behaves exactly as it did when it was cache-only.
    // ---------------------------------------------------------------------------------------------------------------------------------
    private const STATE = 'g2g_contact_research_state';

    public static function stateReady(): bool
    {
        try {
            return Schema::hasTable(self::STATE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Today's date in the configured signals timezone: the day a daily budget belongs to rolls over at that zone's midnight. */
    private static function today(): string
    {
        try {
            return now()->setTimezone((string) config('signals.timezone', 'Asia/Kolkata'))->format('Y-m-d');
        } catch (\Throwable) {
            return now()->format('Y-m-d');
        }
    }

    private static function stateWrite(string $kind, int $tenantId, string $scope, array $values): void
    {
        $now = now();
        $q = fn () => DB::table(self::STATE)->where('kind', $kind)->where('sub_institute_id', $tenantId)->where('scope_key', $scope);
        if ($q()->update($values + ['updated_at' => $now]) === 0) {
            DB::table(self::STATE)->insertOrIgnore(['kind' => $kind, 'sub_institute_id' => $tenantId, 'scope_key' => $scope, 'used' => 0, 'payload' => null,
                'marked_at' => null, 'created_at' => $now, 'updated_at' => $now]);
            $q()->update($values + ['updated_at' => $now]);
        }
    }

    private static function stateRead(string $kind, int $tenantId, string $scope): ?object
    {
        return DB::table(self::STATE)->where('kind', $kind)->where('sub_institute_id', $tenantId)->where('scope_key', $scope)->first();
    }

    // The "already searched" marker keeps one signal's refresh from spending search credits again for a company searched recently.
    private static function key(int $tenantId, int $companyId): string
    {
        return "signals:contact-research:{$tenantId}:{$companyId}";
    }

    private static function recheckDays(): int
    {
        return max(1, (int) config('signals_connectors.contact_research.recheck_days', 7));
    }

    public static function markSearched(int $tenantId, int $companyId, string $outcome): void
    {
        $payload = ['at' => now()->toIso8601String(), 'outcome' => $outcome];
        try {
            if (self::stateReady()) {
                self::stateWrite('recheck', $tenantId, (string) $companyId, ['payload' => json_encode($payload), 'marked_at' => now()]);
            }
        } catch (\Throwable) {
        }
        try {
            Cache::put(self::key($tenantId, $companyId), $payload, now()->addDays(self::recheckDays()));
        } catch (\Throwable) {
        }
    }

    /** @return ?array{at: string, outcome: string} */
    public static function lastSearch(int $tenantId, int $companyId): ?array
    {
        try {
            if (self::stateReady() && ($row = self::stateRead('recheck', $tenantId, (string) $companyId)) !== null && $row->marked_at !== null) {
                if (\Illuminate\Support\Carbon::parse($row->marked_at)->addDays(self::recheckDays())->isFuture()) {
                    $p = json_decode((string) $row->payload, true);

                    return is_array($p) ? $p : ['at' => \Illuminate\Support\Carbon::parse($row->marked_at)->toIso8601String(), 'outcome' => 'none'];
                }

                return null;   // the stored marker has expired: the organisation may be searched again
            }
        } catch (\Throwable) {
        }
        try {
            $v = Cache::get(self::key($tenantId, $companyId));

            return is_array($v) ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** What the last lookup did, even when it found nothing or could not search, so the screen can say why instead of staying blank. */
    public static function recordAttempt(int $tenantId, int $companyId, array $summary): void
    {
        $summary = $summary + ['at' => now()->toIso8601String()];
        try {
            if (self::stateReady()) {
                self::stateWrite('attempt', $tenantId, (string) $companyId, ['payload' => json_encode($summary), 'marked_at' => now()]);
            }
        } catch (\Throwable) {
        }
        try {
            Cache::put("signals:contact-attempt:{$tenantId}:{$companyId}", $summary, now()->addDays(30));
        } catch (\Throwable) {
        }
    }

    /** @return ?array{at: string, outcome: string, searches: int, failed: int, found: int} */
    public static function lastAttempt(int $tenantId, int $companyId): ?array
    {
        try {
            if (self::stateReady() && ($row = self::stateRead('attempt', $tenantId, (string) $companyId)) !== null) {
                $p = json_decode((string) $row->payload, true);
                if (is_array($p)) {
                    return $p;
                }
            }
        } catch (\Throwable) {
        }
        try {
            $v = Cache::get("signals:contact-attempt:{$tenantId}:{$companyId}");

            return is_array($v) ? $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function dayKey(?int $tenantId = null, ?string $date = null): string
    {
        return 'signals:contact-searches:' . ($tenantId === null ? '' : "t{$tenantId}:") . ($date ?? self::today());
    }

    /** Searches the contact lookups have spent (or hold reserved) today: for one organisation when $tenantId is given, otherwise all organisations together (the provider's credits are shared). */
    public static function searchesToday(?int $tenantId = null): int
    {
        try {
            if (self::stateReady()) {
                return (int) (self::stateRead('budget', $tenantId ?? 0, self::today())->used ?? 0);
            }
        } catch (\Throwable) {
        }
        try {
            return (int) Cache::get(self::dayKey($tenantId), 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Counts searches against the global day counter and, when a tenant is given, that tenant's own counter (unconditionally: use reserveSearches() to spend within the limits). */
    public static function countSearches(int $n, ?int $tenantId = null): void
    {
        if ($n <= 0) {
            return;
        }
        $date = self::today();
        foreach ($tenantId === null ? [null] : [null, $tenantId] as $t) {
            try {
                if (self::stateReady()) {
                    self::stateWrite('budget', $t ?? 0, $date, []);
                    DB::table(self::STATE)->where('kind', 'budget')->where('sub_institute_id', $t ?? 0)->where('scope_key', $date)->increment('used', $n);

                    continue;
                }
            } catch (\Throwable) {
            }
            try {
                Cache::add(self::dayKey($t, $date), 0, now()->addDays(2));
                Cache::increment(self::dayKey($t, $date), $n);
            } catch (\Throwable) {
            }
        }
    }

    /** @return array{0: int, 1: int} the global and per-organisation daily limits (0 = no limit) */
    private static function limits(): array
    {
        $global = (int) config('signals_connectors.contact_research.daily_search_budget', 40);

        return [$global, (int) config('signals_connectors.contact_research.tenant_daily_search_budget', $global)];
    }

    /**
     * Searches this organisation may still spend today: the smaller of its own allowance and what is left of the global cap. null = unlimited
     * (both limits 0). 0 = exhausted. Applies to automatic lookups and to a person's Find contacts alike.
     */
    public static function searchesRemaining(int $tenantId): ?int
    {
        [$global, $perTenant] = self::limits();
        $left = [];
        if ($global > 0) {
            $left[] = max(0, $global - self::searchesToday());
        }
        if ($perTenant > 0) {
            $left[] = max(0, $perTenant - self::searchesToday($tenantId));
        }

        return $left === [] ? null : min($left);
    }

    /**
     * Atomically reserves up to $wanted searches for this organisation BEFORE they are made, against today's organisation and global budgets. With the
     * table, the reservation is a compare-and-swap on the counters inside a transaction, so concurrent lookups can never reserve more than the limit.
     * Settle it with settleSearches() once the real number is known.
     *
     * @return array{granted: int, date: string, persisted: bool}
     */
    public static function reserveSearches(int $tenantId, int $wanted): array
    {
        $date = self::today();
        $wanted = max(0, $wanted);
        [$global, $perTenant] = self::limits();
        if ($wanted === 0) {
            return ['granted' => 0, 'date' => $date, 'persisted' => false];
        }
        if (self::stateReady()) {
            try {
                for ($i = 0; $i < 8; $i++) {
                    try {
                    $granted = DB::transaction(function () use ($tenantId, $wanted, $date, $global, $perTenant) {
                        foreach ([0, $tenantId] as $t) {
                            self::stateWrite('budget', $t, $date, []);
                        }
                        $g = (int) self::stateRead('budget', 0, $date)->used;
                        $o = (int) self::stateRead('budget', $tenantId, $date)->used;
                        $room = $wanted;
                        if ($global > 0) {
                            $room = min($room, max(0, $global - $g));
                        }
                        if ($perTenant > 0) {
                            $room = min($room, max(0, $perTenant - $o));
                        }
                        if ($room <= 0) {
                            return 0;
                        }
                        foreach ([[$tenantId, $o], [0, $g]] as [$t, $seen]) {
                            $ok = DB::table(self::STATE)->where('kind', 'budget')->where('sub_institute_id', $t)->where('scope_key', $date)->where('used', $seen)
                                ->update(['used' => $seen + $room, 'updated_at' => now()]);
                            if ($ok !== 1) {
                                throw new \RuntimeException('contention');   // another job moved the counter: roll back and read again
                            }
                        }

                        return $room;
                    });
                    } catch (\RuntimeException) {
                        continue;   // another job moved the counter between read and write: read again
                    }

                    return ['granted' => (int) $granted, 'date' => $date, 'persisted' => true];
                }

                // contention that did not settle after several tries: grant nothing rather than risk overshooting
                return ['granted' => 0, 'date' => $date, 'persisted' => true];
            } catch (\Throwable) {
                // the table became unusable: fall back to the cache counters below
            }
        }
        $room = $wanted;
        if ($global > 0) {
            $room = min($room, max(0, $global - (int) self::cacheGet(self::dayKey(null, $date))));
        }
        if ($perTenant > 0) {
            $room = min($room, max(0, $perTenant - (int) self::cacheGet(self::dayKey($tenantId, $date))));
        }
        if ($room > 0) {
            foreach ([null, $tenantId] as $t) {
                try {
                    Cache::add(self::dayKey($t, $date), 0, now()->addDays(2));
                    Cache::increment(self::dayKey($t, $date), $room);
                } catch (\Throwable) {
                }
            }
        }

        return ['granted' => max(0, $room), 'date' => $date, 'persisted' => false];
    }

    private static function cacheGet(string $key): int
    {
        try {
            return (int) Cache::get($key, 0);
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Reconciles a reservation with what was really spent: the unused part is given back (a search that could not run, or was never needed, costs nothing).
     *
     * @param  array{granted: int, date: string, persisted: bool}  $reservation
     */
    public static function settleSearches(int $tenantId, array $reservation, int $used): void
    {
        $release = (int) $reservation['granted'] - max(0, $used);
        if ($release <= 0) {
            return;
        }
        foreach ([0, $tenantId] as $t) {
            try {
                if ($reservation['persisted']) {
                    DB::table(self::STATE)->where('kind', 'budget')->where('sub_institute_id', $t)->where('scope_key', $reservation['date'])->where('used', '>=', $release)
                        ->update(['used' => DB::raw('used - ' . (int) $release), 'updated_at' => now()]);

                    continue;
                }
            } catch (\Throwable) {
            }
            try {
                $k = self::dayKey($t === 0 ? null : $t, $reservation['date']);
                if ((int) Cache::get($k, 0) >= $release) {
                    Cache::decrement($k, $release);
                }
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Claims the lookup of one organisation for $seconds, on any cache store (a database row). true = claimed, false = another lookup holds it, null = no table
     * (the caller relies on its cache lock). An expired claim (a worker that died) is taken over atomically.
     */
    public static function claimLookup(int $tenantId, int $companyId, int $seconds = 300): ?bool
    {
        if (! self::stateReady()) {
            return null;
        }
        try {
            $now = now();
            $until = $now->copy()->addSeconds($seconds);
            $created = DB::table(self::STATE)->insertOrIgnore(['kind' => 'claim', 'sub_institute_id' => $tenantId, 'scope_key' => (string) $companyId, 'used' => 0,
                'payload' => null, 'marked_at' => $until, 'created_at' => $now, 'updated_at' => $now]);
            if ($created > 0) {
                return true;
            }

            return DB::table(self::STATE)->where('kind', 'claim')->where('sub_institute_id', $tenantId)->where('scope_key', (string) $companyId)
                ->where(fn ($q) => $q->whereNull('marked_at')->orWhere('marked_at', '<', $now))->update(['marked_at' => $until, 'updated_at' => $now]) === 1;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function releaseLookup(int $tenantId, int $companyId): void
    {
        try {
            if (self::stateReady()) {
                DB::table(self::STATE)->where('kind', 'claim')->where('sub_institute_id', $tenantId)->where('scope_key', (string) $companyId)->delete();
            }
        } catch (\Throwable) {
        }
    }
}
