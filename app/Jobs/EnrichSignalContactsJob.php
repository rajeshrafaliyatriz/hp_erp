<?php

namespace App\Jobs;

use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ContactResearcher;
use App\Domain\Signals\Opportunities\ContactRoles;
use App\Domain\Signals\Opportunities\KnownContacts;
use App\Domain\Signals\Opportunities\OwnPageReader;
use App\Domain\Signals\Opportunities\SearchProviderFactory;
use App\Domain\Signals\Opportunities\SignalContactStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Looks up public contacts for the organisation behind ONE signal, after the signal exists. It runs on its own, on the signals queue:
 * signal generation never waits for it and never fails because of it, and it changes nothing about the signal itself (status, qualification,
 * score, visibility). Any failure is logged without secrets and leaves the signal exactly as it was.
 */
class EnrichSignalContactsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 180;

    /** Set when the lookup is for a company itself (one with no signal, e.g. from an imported list). Declared here so jobs already queued without it still load. */
    public int $companyId = 0;

    /** True = only the company's own website is read: no web search, no credit spent. */
    public bool $websiteOnly = false;

    public function __construct(public int $tenantId, public int $opportunityId, public bool $force = false)
    {
        $this->onQueue((string) config('signals.queue', 'signals'));
    }

    /** Contact research is switched on and a web-search provider is configured (otherwise nothing is searched, and the screen says so). */
    public static function isAvailable(?int $tenantId = null): bool
    {
        try {
            // Automated tests never reach a real search provider by accident: a credential in the environment must not be spent by a test that merely
            // creates a signal. A test that exercises the lookup turns this on itself, with the HTTP layer faked.
            if (app()->runningUnitTests() && ! config('signals_connectors.contact_research.allow_in_tests', false)) {
                return false;
            }

            return (bool) config('signals_connectors.contact_research.enabled', true) && SearchProviderFactory::make($tenantId)?->isConfigured() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** A company's own website can be read for contacts. This needs no search provider and costs nothing. */
    public static function canReadWebsites(): bool
    {
        return (bool) config('signals_connectors.contact_research.enabled', true) && OwnPageReader::make() !== null;
    }

    /** Read one company's own website NOW, in this request, so one person asking sees the result at once and needs no queue worker. Never throws. */
    public static function readWebsiteNow(int $tenantId, int $companyId): void
    {
        $job = new static($tenantId, 0, false);
        $job->companyId = $companyId;
        $job->websiteOnly = true;
        $job->handle();
    }

    /** Queue the lookup if contact research is on and a search provider is configured. Never throws: a signal is already saved when this runs. */
    public static function dispatchFor(int $tenantId, int $opportunityId, bool $force = false): bool
    {
        try {
            if (! static::isAvailable($tenantId)) {
                return false;
            }
            // After the signal's own transaction commits (the importer saves signals inside one): the job must never run, or hold anything open, while a signal is being saved.
            static::dispatch($tenantId, $opportunityId, $force)->afterCommit();

            return true;
        } catch (\Throwable $e) {
            Log::warning('signals.contact_research_dispatch_failed', ['opportunity' => $opportunityId, 'error' => class_basename($e)]);

            return false;
        }
    }

    /** The same lookup for a company with no signal. `$webSearch` false reads only its own website (no credit). Never throws. */
    public static function dispatchForCompany(int $tenantId, int $companyId, bool $webSearch): bool
    {
        try {
            if ($webSearch ? ! static::isAvailable($tenantId) : ! static::canReadWebsites()) {
                return false;
            }
            $job = new static($tenantId, 0, $webSearch);
            $job->companyId = $companyId;
            $job->websiteOnly = ! $webSearch;
            dispatch($job)->afterCommit();

            return true;
        } catch (\Throwable $e) {
            Log::warning('signals.contact_research_dispatch_failed', ['company' => $companyId, 'error' => class_basename($e)]);

            return false;
        }
    }

    public function handle(): void
    {
        try {
            $opp = CompanyOpportunity::where('sub_institute_id', $this->tenantId)->whereKey($this->opportunityId)->first();
            $companyId = $this->companyId ?: (int) ($opp?->company_id ?? 0);
            $company = $companyId > 0 ? Company::where('sub_institute_id', $this->tenantId)->whereKey($companyId)->first() : null;
            if ((! $opp && $this->companyId === 0) || ! $company || $company->getAttribute('deleted_at') !== null) {
                return;
            }
            // One lookup per organisation at a time: several signals of the same organisation queue several jobs, and two running together would both
            // see "no contacts yet" and both store them. The loser simply leaves; the winner's result serves every signal of the organisation.
            try {
                $lock = Cache::lock("signals:contact-research-lock:{$this->tenantId}:{$company->id}", 300);
                $held = $lock->get();
            } catch (\Throwable) {
                $lock = null;   // this cache store cannot make locks: run without one (the stored-contact de-duplication still prevents repeats)
                $held = true;
            }
            if (! $held) {
                return;
            }
            // A database claim as well: it works on cache stores that cannot lock (array / file), so two workers never look the same organisation up together.
            $claimed = SignalContactStore::claimLookup($this->tenantId, (int) $company->id, 300);
            if ($claimed === false) {
                try {
                    $lock?->release();
                } catch (\Throwable) {
                }

                return;
            }
            try {
                $this->lookup($opp, $company);
            } finally {
                if ($claimed === true) {
                    SignalContactStore::releaseLookup($this->tenantId, (int) $company->id);
                }
                try {
                    $lock?->release();
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable $e) {
            Log::warning('signals.contact_research_failed', ['tenant' => $this->tenantId, 'opportunity' => $this->opportunityId, 'error' => class_basename($e), 'attempt' => $this->job !== null ? $this->attempts() : null]);
            // A queued job with attempts left is put back and tried again (this used to swallow the error, so `tries` never retried anything). Only when the
            // attempts are used up, or when there is no queue to retry on, is the lookup recorded as failed.
            if ($this->job !== null && $this->attempts() < $this->tries) {
                $this->release($this->retryDelay());

                return;
            }
            $this->recordFailure();
        }
    }

    /** Seconds before the next attempt: 30 s after the first failure, 2 minutes after the second. */
    private function retryDelay(): int
    {
        return [30, 120][max(0, min($this->attempts() - 1, 1))];
    }

    /** The queue gave up on the job (timeout, repeated exception): the signal is untouched, and the screen can say the lookup failed instead of "not searched". */
    public function failed(?\Throwable $exception = null): void
    {
        Log::warning('signals.contact_research_job_failed', ['tenant' => $this->tenantId, 'opportunity' => $this->opportunityId, 'error' => $exception ? class_basename($exception) : null]);
        $this->recordFailure();
    }

    /** Enrichment status 'failed' for the signal's organisation. Never throws, and never touches the signal. */
    private function recordFailure(): void
    {
        try {
            $companyId = $this->companyId ?: (int) CompanyOpportunity::where('sub_institute_id', $this->tenantId)->whereKey($this->opportunityId)->value('company_id');
            if ($companyId > 0) {
                SignalContactStore::recordAttempt($this->tenantId, $companyId, ['outcome' => 'failed', 'searches' => 0, 'failed' => 0, 'found' => 0,
                    'note' => 'The contact lookup did not finish. The signal is unaffected; try Find contacts again.']);
            }
        } catch (\Throwable) {
        }
    }

    private function lookup(?CompanyOpportunity $opp, Company $company): void
    {
        $last = SignalContactStore::lastSearch($this->tenantId, (int) $company->id);
        if (! $this->force && $last !== null) {
            return;   // this organisation was searched recently
        }
        $provider = SearchProviderFactory::make($this->tenantId);
        if ($provider !== null && ! $provider->isConfigured()) {
            $provider = null;
        }
        // With no search provider a company's own website can still be read; a signal's lookup stays as it was.
        if ($provider === null && ($opp !== null || OwnPageReader::make() === null)) {
            return;
        }

        // Search credits are shared with signal generation. Never spend what the provider has already refused.
        // Daily limits apply to EVERY lookup, a person's Find contacts included (that only skips the 7-day recheck marker): this organisation's own
        // allowance and the global provider cap shared by all organisations. The lookup is also held to what is left, so it cannot overshoot either.
        // Both limits are about SEARCHES only: reading the organisation's own pages costs no credit, so when searches are not allowed the lookup still reads them.
        // QUOTA: an AUTOMATIC run (not forced) is free-only unless signals_connectors.contact_research.auto_paid_searches is on: it reuses known contacts and reads the
        // organisation's own pages (no credit) and makes NO search, so no gate/budget applies to it. A person's Find contacts (force) keeps the full, budgeted behaviour.
        $freeOnly = $provider === null || $this->websiteOnly || (! $this->force && ! (bool) config('signals_connectors.contact_research.auto_paid_searches', false));
        $gate = null;
        if (! $freeOnly && $provider instanceof \App\Domain\Signals\Opportunities\TavilySearchProvider && $provider->allKeysResting()) {
            $gate = 'quota';
        }
        $remaining = SignalContactStore::searchesRemaining($this->tenantId);
        if (! $freeOnly && $gate === null && $remaining !== null && $remaining <= 0) {
            $gate = 'budget';
        }
        $reader = OwnPageReader::make();
        $maxSearches = (int) config('signals_connectors.contact_research.max_searches', 6);
        if ($remaining !== null) {
            $maxSearches = min($maxSearches, $remaining);
        }
        if ($gate !== null || $freeOnly) {
            $maxSearches = 0;
        }
        // RESERVE the searches before making them (an atomic, durable claim on today's organisation and global budgets), so concurrent lookups cannot overshoot;
        // what is not really spent is given back afterwards. Nothing granted = the budget is gone: only free own-page reading is left.
        $reservation = null;
        if ($maxSearches > 0) {
            $reservation = SignalContactStore::reserveSearches($this->tenantId, $maxSearches);
            if ($reservation['granted'] <= 0) {
                $gate = 'budget';
                $maxSearches = 0;
                $reservation = null;
            } else {
                $maxSearches = min($maxSearches, $reservation['granted']);
            }
        }
        if ($gate !== null && $reader === null) {
            SignalContactStore::recordAttempt($this->tenantId, (int) $company->id, ['outcome' => $gate, 'searches' => 0, 'failed' => 0, 'found' => 0]);
            Log::info('signals.contact_research_skipped', ['tenant' => $this->tenantId, 'opportunity' => $opp?->id, 'company' => $company->id, 'why' => $gate === 'quota' ? 'provider_quota' : 'daily_budget']);

            return;
        }

        // What the signal is about decides which titles are looked for first; what is already known (saved contacts, the signal's own text, the same organisation in the
        // CRM, all tenant-scoped and read-only) decides what the lookup still has to find.
        $signal = [
            'trigger_type' => $opp->trigger_type ?? null, 'category' => $opp->category ?? null,
            'text' => mb_substr(implode(' ', array_filter([$opp->title ?? null, $opp->what_we_could_sell ?? null, $opp->product_fit ?? null, $opp->observed_event ?? null, $opp->likely_problem ?? null], fn ($v) => is_string($v) && $v !== '')), 0, 3000),
        ];
        $roles = ContactRoles::forSignal($company->type ?? null, (string) $company->name, $opp?->likely_stakeholder ?: null, $signal, (array) config('signals_connectors.contact_research.roles', []),
            (int) config('signals_connectors.contact_research.max_roles', 6));
        $domain = ContactResearcher::domainOf($company->website);
        $known = ['contacts' => [], 'counts' => []];
        try {
            $known = KnownContacts::gather($this->tenantId, $company, $opp, $domain);
        } catch (\Throwable) {
            // reuse is an optimisation only
        }

        $researcher = new ContactResearcher($provider, $maxSearches, $reader);
        try {
            $contacts = $researcher->research([
                'company_name' => (string) $company->name, 'website' => $company->website,
                // With no signal to place it, the state tells apart schools of one name in different places.
                'location' => $opp ? $company->location : implode(', ', array_filter([$company->location, $company->state])), 'roles' => $roles,
                'known' => $known['contacts'], 'enough_contacts' => (int) config('signals_connectors.contact_research.enough_contacts', 3),
                'min_decision_makers' => (int) config('signals_connectors.contact_research.min_decision_makers', 2),
                'free_only' => $freeOnly,
            ]);
        } finally {
            // Reconcile the reservation with what really ran, even when the lookup threw: a search that could not run (failed) costs no budget.
            if ($reservation !== null) {
                SignalContactStore::settleSearches($this->tenantId, $reservation, max(0, $researcher->searchesUsed() - $researcher->failures));
            }
        }
        $saved = SignalContactStore::save($this->tenantId, (int) $company->id, $opp ? (int) $opp->id : null, $contacts);
        // One primary contact per organisation, only when it has none (a person's own choice is never replaced). A failure here never matters to the lookup.
        try {
            SignalContactStore::assignPrimary($this->tenantId, (int) $company->id, $roles, $domain);
        } catch (\Throwable) {
        }

        // A search that could not run at all is retried next time; one that ran and found nothing is remembered so credits are not spent again.
        $couldNotSearch = $gate === null && $contacts === [] && $researcher->failures > 0 && $researcher->failures >= $researcher->searchesUsed();
        $r = $researcher->report;
        $haveBefore = count($known['contacts']);
        $summary = [
            'outcome' => $gate ?? ($couldNotSearch ? 'failed' : ($saved > 0 || $contacts !== [] || $haveBefore > 0 && ($r['searches_skipped'] ?? null) !== null ? 'found' : 'none')),
            'searches' => $researcher->searchesUsed(), 'failed' => $researcher->failures, 'found' => count($contacts),
            'reused' => $r['reused'] ?? [], 'pages_read' => (int) ($r['pages_read'] ?? 0), 'pages_attempted' => (int) ($r['pages_attempted'] ?? 0),
        ];
        if (! empty($r['page_notes'])) {
            $summary['page_notes'] = $r['page_notes'];
        }
        if (! empty($r['searches_skipped'])) {
            $summary['note'] = $r['searches_skipped'];
        } elseif ($gate !== null) {
            $summary['note'] = $gate === 'quota' ? 'The search provider is out of credits, so only known and own-website contacts were used.' : 'The daily search budget is used up, so only known and own-website contacts were used.';
        }
        if ($summary['outcome'] === 'none' || ($contacts === [] && $haveBefore === 0)) {
            $summary['why_none'] = self::whyNone($researcher, $domain, $reader !== null);
        }
        SignalContactStore::recordAttempt($this->tenantId, (int) $company->id, $summary);
        // A free-only run never sets the recheck marker: it did not search, so it must not stop a later automatic-with-searches or a manual search (force bypasses it anyway).
        if ($gate === null && ! $couldNotSearch && ! $freeOnly) {
            SignalContactStore::markSearched($this->tenantId, (int) $company->id, $saved > 0 || ($haveBefore > 0 && ! empty($r['searches_skipped'])) ? 'found' : 'none');
        }
        Log::info('signals.contact_research', ['tenant' => $this->tenantId, 'opportunity' => $opp?->id, 'company' => $company->id, 'searches' => $researcher->searchesUsed(), 'failed' => $researcher->failures, 'found' => count($contacts), 'saved' => $saved,
            'pages_read' => $summary['pages_read'], 'reused' => $summary['reused'], 'gate' => $gate, 'free_only' => $freeOnly]);
    }

    /** One plain sentence on why nothing was found (no secrets, no URLs of searches). */
    private static function whyNone(ContactResearcher $r, ?string $domain, bool $pagesEnabled): string
    {
        $parts = [];
        if ($domain === null) {
            $parts[] = 'no website is known for this organisation' . ($r->searchesUsed() > 0 ? ' and a search did not find one' : '');
        } elseif ($pagesEnabled) {
            $read = (int) ($r->report['pages_read'] ?? 0);
            $parts[] = $read > 0 ? "{$read} page(s) of its own website were read and printed no usable contact" : 'its own website could not be read';
        }
        $parts[] = $r->searchesUsed() > 0
            ? ($r->failures >= $r->searchesUsed() ? 'every search failed' : "{$r->searchesUsed()} search(es) returned nothing about this organisation")
            : 'no search was made';

        return ucfirst(implode('; ', $parts)) . '.';
    }
}
