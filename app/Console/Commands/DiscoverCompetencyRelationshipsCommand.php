<?php

namespace App\Console\Commands;

use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipCandidateValidator;
use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipCandidateWriter;
use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipDiscoveryEngine;
use Illuminate\Console\Command;
use Throwable;

/**
 * Self-Evolving KG phase 2 (G2G) — the actual write path this product's
 * Epic 5 discovery engine never had. `CompetencyRelationshipAnalyticsController::discover()`
 * has always been read-only (candidates returned live, never persisted);
 * `CompetencyRelationshipCandidateWriter::upsert()` had zero callers before
 * this command.
 *
 * Flow: CompetencyRelationshipDiscoveryEngine's two discovery methods (for
 * the given --tenant) -> CompetencyRelationshipCandidateValidator::validate()
 * -> passing candidates are persisted PENDING_APPROVAL via
 * CompetencyRelationshipCandidateWriter::upsert(). Nothing here auto-approves
 * — a human still has to approve/reject through the new
 * CompetencyRelationshipController routes before anything reaches Neo4j.
 *
 *   php artisan g2g:discover-competency-relationships --tenant=41 --dry-run
 *   php artisan g2g:discover-competency-relationships --tenant=41 --mode=succession
 */
class DiscoverCompetencyRelationshipsCommand extends Command
{
    protected $signature = 'g2g:discover-competency-relationships
        {--tenant= : sub_institute_id to scope discovery and persistence to (required)}
        {--mode=indirect,succession : comma-separated: indirect, succession}
        {--limit=50 : candidates per discovery call}
        {--min-shared=3 : succession mode only — minimum shared competencies}
        {--min-confidence= : override config(graph.discovery.min_confidence) for this run}
        {--dry-run : discover and validate, print what WOULD be persisted, write nothing}';

    protected $description = 'Discover, validate, and (unless --dry-run) persist AI-suggested competency-relationship candidates as reviewable drafts';

    public function handle(
        CompetencyRelationshipDiscoveryEngine $discovery,
        CompetencyRelationshipCandidateValidator $validator,
        CompetencyRelationshipCandidateWriter $writer
    ): int {
        $tenantOption = $this->option('tenant');
        if ($tenantOption === null || trim((string) $tenantOption) === '') {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }
        $tenant = (int) $tenantOption;

        $modes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('mode')))));
        $invalid = array_diff($modes, ['indirect', 'succession']);
        if ($modes === [] || $invalid !== []) {
            $this->error('--mode must be a comma-separated list from: indirect, succession'
                .($invalid !== [] ? ('. Got invalid: '.implode(', ', $invalid)) : ''));

            return self::FAILURE;
        }

        if ($this->option('min-confidence') !== null) {
            config(['graph.discovery.min_confidence' => (float) $this->option('min-confidence')]);
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $minShared = max(1, (int) $this->option('min-shared'));

        $this->info('g2g:discover-competency-relationships'.($dryRun ? ' (DRY RUN)' : '').' — tenant '.$tenant.', modes: '.implode(',', $modes));

        $candidates = [];

        if (in_array('indirect', $modes, true)) {
            $result = $discovery->discoverIndirectCompetencyRequirements($tenant, $limit);
            if (! $result['available']) {
                $this->warn('  indirect discovery unavailable: '.($result['reason'] ?? 'unknown'));
            } else {
                $candidates = array_merge($candidates, $result['candidates']);
            }
        }

        if (in_array('succession', $modes, true)) {
            $result = $discovery->discoverMissingSuccessionLinks($tenant, $minShared, $limit);
            if (! $result['available']) {
                $this->warn('  succession discovery unavailable: '.($result['reason'] ?? 'unknown'));
            } else {
                $candidates = array_merge($candidates, $result['candidates']);
            }
        }

        $counts = [
            'candidates_found' => 0, 'proposed' => 0, 'refreshed' => 0, 'already_reviewed' => 0,
            'low_confidence' => 0, 'insufficient_evidence' => 0, 'malformed' => 0, 'failed' => 0,
        ];

        foreach ($candidates as $candidate) {
            $counts['candidates_found']++;

            $validation = $validator->validate($candidate);

            if (! $validation['passed']) {
                match ($validation['blocking_reason']) {
                    'confidence' => $counts['low_confidence']++,
                    'evidence' => $counts['insufficient_evidence']++,
                    default => $counts['malformed']++,
                };

                continue;
            }

            if ($dryRun) {
                $this->line(sprintf(
                    '  [dry-run] %s %s -> %s %s type=%s confidence=%.4f%s',
                    $candidate['source_label'], $candidate['source_uid'],
                    $candidate['target_label'], $candidate['target_uid'],
                    $candidate['relationship_type'], $candidate['confidence'],
                    $validation['warnings'] === [] ? '' : ' warnings='.implode(',', $validation['warnings'])
                ));
                $counts['proposed']++;

                continue;
            }

            try {
                $persisted = $writer->upsert($tenant, $candidate);
            } catch (Throwable $e) {
                $counts['failed']++;
                $this->warn("  {$candidate['source_uid']}->{$candidate['target_uid']}: upsert failed — {$e->getMessage()}");

                continue;
            }

            if ($persisted['skipped_reason'] === 'already_reviewed') {
                $counts['already_reviewed']++;
            } elseif ($persisted['created']) {
                $counts['proposed']++;
            } else {
                $counts['refreshed']++;
            }
        }

        $this->line(str_repeat('-', 60));
        $this->table(
            ['candidates_found', 'proposed', 'refreshed', 'already_reviewed', 'low_confidence', 'insufficient_evidence', 'malformed', 'failed'],
            [[
                $counts['candidates_found'], $counts['proposed'], $counts['refreshed'], $counts['already_reviewed'],
                $counts['low_confidence'], $counts['insufficient_evidence'], $counts['malformed'], $counts['failed'],
            ]]
        );

        if ($dryRun) {
            $this->comment('Dry run — nothing was written. Re-run without --dry-run to persist as reviewable drafts.');
        }

        return $counts['failed'] > 0 && ! $dryRun ? self::FAILURE : self::SUCCESS;
    }
}
