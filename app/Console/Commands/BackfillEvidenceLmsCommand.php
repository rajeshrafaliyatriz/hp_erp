<?php

namespace App\Console\Commands;

use App\Services\Competency\EvidenceBackfill;

/**
 * Evidence for the courses that were passed and certified BEFORE the common evidence path (Track EV-C, S9; spec: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 3.1 step 7).
 *
 *   php artisan lms:backfill-evidence --tenant=6                                  DRY RUN: every passed attempt and every certificate with no evidence row, what would be written, which
 *                                                                                 pending proposals say level 5 (reported, never touched)
 *   php artisan lms:backfill-evidence --tenant=6 --apply --image-dir=...          writes the missing evidence rows after saving a before-image and a summary
 *   php artisan lms:backfill-evidence --rollback=<summary.json>                   undoes one run
 *
 * An attempt counts only if its course has a valid assessment today and the paper is that assessment (the gate a learner meets now); an attempt still awaiting marking, or on a course mapped to
 * no competency, is listed and skipped. NEVER a level, a certificate, a proposal, an enrolment or a notice: the two live proposals that say level 5 on a level-3 course stay pending for HR.
 */
class BackfillEvidenceLmsCommand extends BackfillEvidenceBase
{
    protected $signature = 'lms:backfill-evidence ' . self::COMMON;

    protected $description = 'Dry run by default: record the competency evidence of passed attempts and certificates that happened before the common evidence path (evidence rows only, never a level or a certificate).';

    protected function kind(): string
    {
        return 'lms';
    }

    protected function sources(): array
    {
        return ['lms_assessment', 'lms_certificate'];
    }

    protected function tenantsToLookAt(EvidenceBackfill $backfill): array
    {
        return $backfill->lmsTenants();
    }

    protected function plan(EvidenceBackfill $backfill, int $tenant): array
    {
        return $backfill->lmsPlan($tenant);
    }

    protected function carryOut(EvidenceBackfill $backfill, int $tenant, array $plan): array
    {
        return $backfill->lmsApply($tenant, $plan);
    }

    protected function report(array $plan, bool $apply): void
    {
        $t = $plan['totals'];
        $this->line("organisation {$plan['tenant']}");

        if (! $plan['evidence_ready']) {
            $this->warn('  the evidence table has no `verification` column here: the EV-A migration 091500 has not run on this database, so there is nothing to back-fill into.');

            return;
        }

        $this->line("  passed attempts: {$t['attempts']} ({$t['attempts_skipped']} skipped, see why below)");
        $this->line('  assessment evidence rows: ' . ($apply ? 'writing ' : 'would write ') . $t['attempt_rows_to_write'] . ", already there {$t['attempt_rows_there']}");
        $this->line('  certificate evidence rows: ' . ($apply ? 'writing ' : 'would write ') . $t['certificate_rows_to_write'] . ", already there {$t['certificate_rows_there']} (from " . count($plan['certificates']) . ' active certificate(s))');
        if ($plan['certificates_without_organisation'] > 0) {
            $this->line("  {$plan['certificates_without_organisation']} active certificate(s) name no organisation at all and are not written (listed here once; they are not any organisation's to back-fill)");
        }

        foreach ($plan['attempts'] as $row) {
            $this->line(sprintf('    attempt %d  course %d  person %d  %s%%  %s%s', $row['attempt_id'], $row['course_id'], $row['user_id'], $row['percent'] ?? '-', $row['state'], $row['reason'] ? ' (' . $row['reason'] . ')' : ''));
            foreach ($row['competencies'] as $c) {
                $this->line(sprintf('        competency %d  %s  today the rule says %s', $c['competency_id'], $c['action'], $c['today_level'] !== null ? 'level ' . $c['today_level'] : 'no level'));
            }
        }

        $this->line('  proposals still pending that say level 5: ' . $t['pending_high'] . ($t['pending_high'] > 0 ? ' - they stay pending for HR; this command never changes a proposal' : ''));
        foreach ($plan['pending_high'] as $p) {
            $this->line(sprintf('    proposal %d  attempt %d  person %d  competency %s  %s%%  proposes %d  the course teaches level %s  the rule says %s', $p['proposal_id'], $p['attempt_id'], $p['user_id'], $p['competency_id'] ?? '-', $p['scored_percent'] ?? '-', $p['proposed'], $p['course_level'] ?? 'none', $p['rule_says'] !== null ? 'level ' . $p['rule_says'] : 'no level'));
        }
    }
}
