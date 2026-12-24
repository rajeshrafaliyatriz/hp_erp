<?php

namespace App\Domain\Signals\Opportunities;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What we ALREADY know about an organisation, before any search credit is spent: the contacts saved for it, what the signal's own source text printed, and the
 * CRM records that are safely the same organisation. Read-only. Every query is tenant-scoped.
 *
 * CRM matching is deliberately strict: an organisation or contact counts only when its website / email domain is the SAME domain as this company's, or when it is
 * linked by id (the company's lead_id). Names are never compared: two schools can share one.
 *
 * `assess()` answers "is that enough?" so the researcher can skip the paid searches.
 */
final class KnownContacts
{
    private const LIMIT = 40;

    /**
     * @return array{contacts: list<array<string, mixed>>, counts: array{saved: int, crm: int, signal: int}}
     *         each contact carries `origin` = saved | crm | signal
     */
    public static function gather(int $tenantId, ?object $company, ?object $opportunity, ?string $domain): array
    {
        $contacts = [];
        $counts = ['saved' => 0, 'crm' => 0, 'signal' => 0];
        $steps = [
            'saved' => fn () => self::saved($tenantId, $company),
            'signal' => fn () => self::fromSignal($opportunity, $domain),
            'crm' => fn () => self::fromCrm($tenantId, $company, $domain),
        ];
        foreach ($steps as $origin => $step) {
            try {
                foreach ($step() as $c) {
                    $contacts[] = $c + ['origin' => $origin];
                    $counts[$origin]++;
                }
            } catch (\Throwable) {
                // reuse is a saving, never a requirement: a table that is missing or a read that fails just means "nothing reused from there"
            }
        }

        return ['contacts' => $contacts, 'counts' => $counts];
    }

    /** @return list<array<string, mixed>> */
    private static function saved(int $tenantId, ?object $company): array
    {
        if (! $company || ! SignalContactStore::ready()) {
            return [];
        }

        return SignalContactStore::forCompanies($tenantId, [(int) $company->id])[(int) $company->id] ?? [];
    }

    /** Emails the signal's own source text printed at THIS organisation's domain: its published line, found without any search. @return list<array<string, mixed>> */
    private static function fromSignal(?object $opportunity, ?string $domain): array
    {
        if (! $opportunity || $domain === null) {
            return [];
        }
        $row = (object) (method_exists($opportunity, 'getAttributes') ? $opportunity->getAttributes() : get_object_vars($opportunity));
        $out = [];
        foreach (SignalContact::extract(SignalContact::evidenceText($row))['emails'] as $e) {
            if (ContactResearcher::hostMatches(strtolower((string) substr(strrchr($e, '@'), 1)), $domain)) {
                $out[] = ['email' => $e, 'designation' => 'Organisation contact (stated in the signal)'];
            }
        }

        return array_slice($out, 0, 5);
    }

    /** @return list<array<string, mixed>> */
    private static function fromCrm(int $tenantId, ?object $company, ?string $domain): array
    {
        if ($domain === null) {
            return [];
        }
        $out = [];
        if (Schema::hasTable('crm_organizations')) {
            $orgIds = [];
            $q = DB::table('crm_organizations')->where('sub_institute_id', $tenantId)->where('website', 'like', '%' . self::like($domain) . '%');
            if (\App\Support\ColumnExists::has('crm_organizations', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            foreach ($q->limit(10)->get(['id', 'website', 'email', 'phone']) as $o) {
                if (! ContactResearcher::hostMatches(ContactResearcher::hostOf((string) (str_contains((string) $o->website, '://') ? $o->website : 'https://' . $o->website)), $domain)) {
                    continue;
                }
                $orgIds[] = (int) $o->id;
                if (SignalContact::validEmail($o->email) || SignalContact::normalisePhone($o->phone) !== null) {
                    $out[] = ['email' => SignalContact::validEmail($o->email) ? trim((string) $o->email) : null, 'phone' => SignalContact::normalisePhone($o->phone),
                        'designation' => 'Organisation contact (CRM)'];
                }
            }
            if (Schema::hasTable('crm_contacts')) {
                $cq = DB::table('crm_contacts')->where('sub_institute_id', $tenantId)->where(function ($w) use ($orgIds, $domain) {
                    $w->where('email', 'like', '%@%' . self::like($domain));
                    if ($orgIds !== []) {
                        $w->orWhereIn('organization_id', $orgIds);
                    }
                });
                if (\App\Support\ColumnExists::has('crm_contacts', 'deleted_at')) {
                    $cq->whereNull('deleted_at');
                }
                foreach ($cq->limit(self::LIMIT)->get(['id', 'organization_id', 'first_name', 'last_name', 'title', 'email', 'phone', 'mobile']) as $c) {
                    $linked = in_array((int) $c->organization_id, $orgIds, true);
                    $emailDomain = strtolower((string) substr((string) strrchr((string) $c->email, '@'), 1));
                    if (! $linked && ! ContactResearcher::hostMatches($emailDomain, $domain)) {
                        continue;   // the SQL LIKE is looser than the rule: only the same domain counts
                    }
                    $out[] = ['full_name' => trim($c->first_name . ' ' . $c->last_name) ?: null, 'designation' => $c->title ?: null,
                        'email' => SignalContact::validEmail($c->email) ? trim((string) $c->email) : null,
                        'phone' => SignalContact::normalisePhone($c->mobile) ?? SignalContact::normalisePhone($c->phone)];
                }
            }
        }
        // The lead this company was turned into (linked by id, not by name).
        $leadId = (int) ($company->lead_id ?? 0);
        if ($leadId > 0 && Schema::hasTable('crm_leads')) {
            $lq = DB::table('crm_leads')->where('sub_institute_id', $tenantId)->where('id', $leadId);
            if (\App\Support\ColumnExists::has('crm_leads', 'deleted_at')) {
                $lq->whereNull('deleted_at');
            }
            if ($l = $lq->first()) {
                $out[] = ['full_name' => trim(($l->first_name ?? '') . ' ' . ($l->last_name ?? '')) ?: null, 'designation' => ($l->designation ?? null) ?: null,
                    'email' => SignalContact::validEmail($l->email ?? null) ? trim((string) $l->email) : null,
                    'phone' => SignalContact::normalisePhone($l->mobile ?? null) ?? SignalContact::normalisePhone($l->phone ?? null)];
            }
        }

        return array_values(array_filter($out, fn ($c) => ! empty($c['email']) || ! empty($c['phone']) || ! empty($c['full_name'])));
    }

    private static function like(string $v): string
    {
        return addcslashes($v, '%_\\');
    }

    /**
     * Is what we have enough to stop spending search credits? Enough means EITHER
     *   - a named decision-maker we can reach directly (an email that is not a shared inbox, or a phone) AND the organisation's own contact line
     *     (an email or phone with no person attached), OR
     *   - at least $threshold named people we can reach.
     *
     * @param list<array<string, mixed>> $contacts  known + newly found
     * @return array{enough: bool, decision_maker: bool, org_line: bool, reachable_people: int, named_decision_makers: int}
     */
    public static function assess(array $contacts, int $threshold = 3): array
    {
        $dm = false;
        $orgLine = false;
        $people = [];
        $named = [];
        foreach ($contacts as $c) {
            $name = trim((string) ($c['full_name'] ?? ''));
            $email = trim((string) ($c['email'] ?? ''));
            $phone = trim((string) ($c['phone'] ?? ''));
            $directEmail = $email !== '' && ! ContactVerifier::isGenericMailbox($email);
            if ($name === '') {
                if ($email !== '' || $phone !== '') {
                    $orgLine = true;
                }

                continue;
            }
            $isDm = preg_match(ContactResearcher::DECISION_ROLE, (string) ($c['designation'] ?? '')) === 1;
            if ($isDm) {
                $named[strtolower($name)] = true;
            }
            if ($directEmail || $phone !== '') {
                $people[strtolower($name)] = true;
                $dm = $dm || $isDm;
            }
        }

        return [
            'enough' => ($dm && $orgLine) || count($people) >= max(1, $threshold),
            'decision_maker' => $dm, 'org_line' => $orgLine, 'reachable_people' => count($people), 'named_decision_makers' => count($named),
        ];
    }
}
