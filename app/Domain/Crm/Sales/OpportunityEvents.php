<?php

namespace App\Domain\Crm\Sales;

use App\Domain\Gtm\GtmAudit;
use App\Services\Crm\DealOutcomes;

/**
 * Tells the workflow engine (and the audit log) what happened to a CRM Opportunity. Recording never fails the action it
 * describes (GtmAudit logs instead). Open means "not Closed Won / Closed Lost": the two stages an organisation may choose for itself
 * (Master Setup > Won and lost stages, `DealOutcomes`), which are exactly those two words until it does.
 */
final class OpportunityEvents
{
    public const CLOSED = ['closed won', 'closed lost'];

    /**
     * Whether a deal in this stage is still open (case and outer spaces do not matter; a deal with no stage is open). With an organisation, the two closed stages are ITS won and lost stages;
     * a loop over many deals hands in one `$reader` so the organisation's choice is asked once.
     */
    public static function isOpen(?string $stage, ?int $tenant = null, ?DealOutcomes $reader = null): bool
    {
        $closed = $tenant !== null && $tenant > 0
            ? array_map(static fn (string $word): string => strtolower(trim($word)), ($reader ?? app(DealOutcomes::class))->closedStages($tenant))
            : self::CLOSED;

        return ! in_array(strtolower(trim((string) $stage)), $closed, true);
    }

    public static function created(int $tenant, int $opportunityId, ?int $actorId, ?int $organizationId, bool $fromLead): void
    {
        GtmAudit::record('crm.opportunity.created', $tenant, 'crm_opportunities', $opportunityId, $actorId,
            ['organization_id' => $organizationId, 'from_lead' => $fromLead], null, "crm.opportunity.created:{$tenant}:{$opportunityId}");
    }

    /** @param array<string, mixed>|null $meta pass ['source' => 'workflow'] for a change a workflow made (the engine then ignores it: no loops) */
    public static function stageChanged(int $tenant, int $opportunityId, ?string $from, ?string $to, ?int $actorId, ?array $meta = null): void
    {
        if ((string) $from === (string) $to || $to === null) {
            return;
        }
        GtmAudit::record('crm.opportunity.stage_changed', $tenant, 'crm_opportunities', $opportunityId, $actorId, ['from' => $from, 'to' => $to], $meta,
            'crm.opportunity.stage_changed:'.$tenant.':'.$opportunityId.':'.now()->format('YmdHis').':'.substr(md5((string) $from.'>'.(string) $to), 0, 6));
    }
}
