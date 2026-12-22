<?php

namespace App\Domain\Signals\Outreach;

use App\Domain\Gtm\GtmActivity;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Domain\Gtm\OutreachMailer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Carries what happened to an outreach message back to the person, company and signal it was written for. Called by ReplyBounceProcessor AFTER it has applied an inbound
 * event; it NEVER sends, drafts or schedules anything and never calls a model.
 *
 * THE CHAIN (verified against the schema, nothing guessed):
 *   gtm_outreach_messages.contact_id            -> gtm_contacts.id                     (tenant = the message's sub_institute_id)
 *   g2g_signal_contacts.gtm_contact_id          -> gtm_contacts.id                     (set by SignalContactBridge when the first draft was written)
 *   g2g_signal_contacts.company_id              -> g2g_companies.id
 *   g2g_signal_contacts.opportunity_id          -> g2g_company_opportunities.id        (the signal the person was found for; may be NULL)
 *   gtm_outreach_messages.product_master_id     -> g2g_product_master.id               (else the signal's own product_master_id)
 * If no signal contact points at the message's GTM contact (a message from the Outreach screen, or an ambiguous pointer) the outcome is `unlinked`: the ledger row (when the
 * table exists) says so, and no signal-side record is changed. A pointer whose target is missing or belongs to another tenant is dropped (NULL), never trusted.
 *
 * WHAT IT WRITES (all additive, all keyed by sub_institute_id)
 *   g2g_signal_outreach_outcomes   one append-only row per (message, outcome): the evidence. UNIQUE key = idempotency. Absent table => nothing is recorded, the rest still runs.
 *   g2g_signal_contacts            hard bounce: verification_status = 'bounced' (the email and its source pages stay untouched, as provenance).
 *                                  complaint / explicit opt-out reply: email_opt_out = 1. Never deleted, never re-scored.
 *   gtm_contacts / suppressions    explicit opt-out reply only: contact -> unsubscribed, address suppressed, unsent messages cancelled (same as a complaint already does).
 * Outcome counters are READ from the ledger (summaryForOpportunity); no score, priority or confidence is ever rewritten.
 */
final class OutcomeFeedback
{
    public const TABLE = 'g2g_signal_outreach_outcomes';

    private const UNSENT = ['draft', 'pending_approval', 'approved', 'rejected'];

    /**
     * @param  array<string, mixed>  $n  the normalised inbound event (type, bounce_type, subject, text, reason, occurred_at, ...)
     * @return array{status: string, outcome: ?string, link: string, detail: string}  status: recorded | duplicate | skipped
     */
    public function record(int $tenant, ?object $message, array $n, ?int $inboundId = null): array
    {
        if (! $message || (int) $message->sub_institute_id !== $tenant) {
            return ['status' => 'skipped', 'outcome' => null, 'link' => 'unlinked', 'detail' => 'No outreach message to attach the outcome to.'];
        }
        [$outcome, $basis] = $this->outcomeOf($tenant, $message, $n);
        $chain = $this->chain($tenant, $message);
        $link = $chain['signal_contact'] ? 'linked' : 'unlinked';

        if (! Schema::hasTable(self::TABLE)) {
            // Degrades safely: no ledger yet, but the honest status effects below still apply for linked people.
            if ($chain['signal_contact']) {
                $this->apply($tenant, $message, $chain, $outcome);
            }

            return ['status' => 'skipped', 'outcome' => $outcome, 'link' => $link, 'detail' => 'The outcome ledger table is not installed.'];
        }

        $row = [
            'sub_institute_id' => $tenant, 'message_id' => (int) $message->id, 'gtm_contact_id' => (int) $message->contact_id,
            'signal_contact_id' => $chain['signal_contact']?->id, 'company_id' => $chain['company_id'], 'opportunity_id' => $chain['opportunity_id'], 'product_master_id' => $chain['product_id'],
            'outcome' => $outcome, 'link_status' => $link, 'basis' => $basis !== '' ? mb_substr($basis, 0, 80) : null, 'inbound_event_id' => $inboundId,
            'detail' => mb_substr((string) ($n['reason'] ?? $n['subject'] ?? ''), 0, 255) ?: null, 'occurred_at' => $n['occurred_at'] ?? now(), 'created_at' => now(),
        ];
        $exists = fn () => DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('message_id', $message->id)->where('outcome', $outcome)->exists();
        if ($exists()) {
            return ['status' => 'duplicate', 'outcome' => $outcome, 'link' => $link, 'detail' => 'This outcome was already recorded for this message.'];
        }
        try {
            DB::transaction(function () use ($row, $tenant, $message, $chain, $outcome) {
                DB::table(self::TABLE)->insert($row);
                if ($chain['signal_contact']) {
                    $this->apply($tenant, $message, $chain, $outcome);
                }
            });
        } catch (QueryException $e) {
            if ($exists()) {   // a concurrent delivery won the unique key
                return ['status' => 'duplicate', 'outcome' => $outcome, 'link' => $link, 'detail' => 'This outcome was already recorded for this message.'];
            }
            throw $e;
        }

        return ['status' => 'recorded', 'outcome' => $outcome, 'link' => $link, 'detail' => $link === 'linked' ? 'Outcome recorded against the signal contact.' : 'Unlinked: no signal contact points at this message\'s contact; only the ledger row was written.'];
    }

    /**
     * Outcome counts for one signal, from the ledger (evidence, not a score).
     *
     * @return array<string, int> outcome => count (only outcomes that happened)
     */
    public function summaryForOpportunity(int $tenant, int $opportunityId): array
    {
        if (! Schema::hasTable(self::TABLE)) {
            return [];
        }

        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('opportunity_id', $opportunityId)->selectRaw('outcome, COUNT(*) as n')->groupBy('outcome')->pluck('n', 'outcome')
            ->map(fn ($v) => (int) $v)->all();
    }

    /** @return array{0: string, 1: string} [outcome, basis] */
    private function outcomeOf(int $tenant, object $message, array $n): array
    {
        $type = (string) ($n['type'] ?? '');
        if ($type === 'complaint') {
            return ['complaint', 'spam complaint'];
        }
        if ($type === 'bounce') {
            $soft = ($n['bounce_type'] ?? 'hard') === 'soft';
            $status = DB::table('gtm_contacts')->where('sub_institute_id', $tenant)->where('id', $message->contact_id)->value('status');
            // a soft bounce the processor escalated (third in 30 days) already left the contact bounced
            if ($soft && $status !== 'bounced') {
                return ['bounce_soft', 'soft bounce'];
            }

            return ['bounce_hard', $soft ? 'soft bounce limit reached' : 'hard bounce'];
        }
        $c = OutcomeReplyClassifier::classify($n['subject'] ?? null, $n['text'] ?? null);

        return ['reply_'.$c['class'], $c['basis']];
    }

    /** @return array{signal_contact: ?object, company_id: ?int, opportunity_id: ?int, product_id: ?int} */
    private function chain(int $tenant, object $message): array
    {
        $none = ['signal_contact' => null, 'company_id' => null, 'opportunity_id' => null, 'product_id' => null];
        if (! Schema::hasTable('g2g_signal_contacts') || ! \App\Support\ColumnExists::has('g2g_signal_contacts', 'gtm_contact_id')) {
            return $none;
        }
        $q = DB::table('g2g_signal_contacts')->where('sub_institute_id', $tenant)->where('gtm_contact_id', $message->contact_id);
        if (\App\Support\ColumnExists::has('g2g_signal_contacts', 'deleted_at')) {
            $q->whereNull('deleted_at');
        }
        $people = $q->limit(2)->get();
        if ($people->count() !== 1) {   // none, or ambiguous: never guess
            return $none;
        }
        $p = $people->first();
        $company = Schema::hasTable('g2g_companies') ? DB::table('g2g_companies')->where('sub_institute_id', $tenant)->where('id', $p->company_id)->value('id') : null;
        $opp = null;
        $oppProduct = null;
        if ($p->opportunity_id && Schema::hasTable('g2g_company_opportunities')) {
            $cols = ['id', 'company_id'];
            if (\App\Support\ColumnExists::has('g2g_company_opportunities', 'product_master_id')) {
                $cols[] = 'product_master_id';
            }
            $o = DB::table('g2g_company_opportunities')->where('sub_institute_id', $tenant)->where('id', $p->opportunity_id)->first($cols);
            if ($o && (int) $o->company_id === (int) $p->company_id) {
                $opp = (int) $o->id;
                $oppProduct = $o->product_master_id ?? null;
            }
        }
        $product = null;
        $candidate = (\App\Support\ColumnExists::has('gtm_outreach_messages', 'product_master_id') ? ($message->product_master_id ?? null) : null) ?: $oppProduct;
        if ($candidate && Schema::hasTable('g2g_product_master') && DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $candidate)->exists()) {
            $product = (int) $candidate;
        }

        return ['signal_contact' => $p, 'company_id' => $company ? (int) $company : null, 'opportunity_id' => $opp, 'product_id' => $product];
    }

    /** Honest status changes on the signal contact, from real evidence only. */
    private function apply(int $tenant, object $message, array $chain, string $outcome): void
    {
        $p = $chain['signal_contact'];
        $touch = fn (array $set) => DB::table('g2g_signal_contacts')->where('sub_institute_id', $tenant)->where('id', $p->id)->update($set + ['updated_at' => now()]);
        if ($outcome === 'bounce_hard' && \App\Support\ColumnExists::has('g2g_signal_contacts', 'verification_status')) {
            $touch(['verification_status' => 'bounced']);   // the email, its source urls and researched_at stay as provenance
        } elseif (in_array($outcome, ['complaint', 'reply_optout'], true) && \App\Support\ColumnExists::has('g2g_signal_contacts', 'email_opt_out')) {
            $touch(['email_opt_out' => 1]);
        }
        if ($outcome === 'reply_optout') {
            $gtm = DB::table('gtm_contacts')->where('sub_institute_id', $tenant)->where('id', $message->contact_id)->first(['id', 'email', 'status', 'account_id']);
            if ($gtm) {
                if (! in_array($gtm->status, OutreachMailer::BLOCKED_CONTACT, true)) {
                    DB::table('gtm_contacts')->where('sub_institute_id', $tenant)->where('id', $gtm->id)->update(['status' => 'unsubscribed', 'updated_at' => now()]);
                }
                if (trim((string) $gtm->email) !== '') {
                    app(Suppressions::class)->add($tenant, 'email', (string) $gtm->email, 'unsubscribed', 'Asked to stop in a reply');
                }
                DB::table('gtm_outreach_messages')->where('sub_institute_id', $tenant)->where('contact_id', $gtm->id)->whereIn('status', self::UNSENT)
                    ->update(['status' => 'cancelled', 'decision_note' => 'Asked to stop in a reply', 'scheduled_for' => null, 'updated_at' => now()]);
                GtmActivity::create(['sub_institute_id' => $tenant, 'account_id' => $gtm->account_id, 'contact_id' => $gtm->id, 'type' => 'system', 'subject' => 'Reply asked to stop: contact marked unsubscribed', 'occurred_at' => now()]);
            }
        }
    }
}
