<?php

namespace App\Domain\KnowledgeGraph;

use App\Services\Graph\GraphSchema;

/**
 * Declarative "legal path shapes" for `GraphModuleBrowser::findTemplatedPath()`.
 *
 * `GraphModuleBrowser::findPath()` (the generic `/path` endpoint) only
 * checks that the requested labels/relationship-types are KNOWN to
 * `GraphSchema` and that every node on the resulting path is tenant-scoped
 * — it runs an unconstrained `shortestPath()` and will happily return a
 * path through any combination of labels/relationships that happens to
 * connect them. It does not check that the resolved label *sequence* is a
 * semantically legal chain. This registry is what adds that check, for the
 * one chain this task explicitly names: organization -> role -> capability.
 *
 * Each template is a list of adjacent (fromLabel, toLabel) pairs, built
 * directly from FK relationships `GraphSchema::nodes()` already declares —
 * nothing invented here, just a legality filter over paths `findPath()` can
 * already find.
 */
final class GraphPathTemplates
{
    /**
     * Organization -> Department (`BELONGS_TO_ORG`) -> Person (`WORKS_IN`,
     * reversed) -> JobRole (`HOLDS_JOBROLE`, reversed) -> Competency
     * (`REQUIRES_COMPETENCY`, edge-table). A requested path may legally
     * match any contiguous sub-sequence of this chain (e.g. JobRole ->
     * Competency alone), not only the full span.
     */
    public const ORGANIZATION_TO_CAPABILITY = ['Organization', 'Department', 'Person', 'JobRole', 'Competency'];

    /** @return list<string> every label in the template, in order — used to validate a resolved path's label sequence is a contiguous sub-chain of this. */
    public static function organizationToCapabilityChain(): array
    {
        foreach (self::ORGANIZATION_TO_CAPABILITY as $label) {
            GraphSchema::assertLabel($label);
        }

        return self::ORGANIZATION_TO_CAPABILITY;
    }

    /**
     * True if `$labels` (a resolved path's node labels, in order, duplicates
     * allowed e.g. for a same-node path) forms a contiguous sub-sequence of
     * the organization->capability chain, read in either direction (a path
     * can legally run Competency->...->Organization too).
     *
     * @param  list<string>  $labels
     */
    public static function matchesOrganizationToCapability(array $labels): bool
    {
        if ($labels === []) {
            return false;
        }

        $chain = self::organizationToCapabilityChain();

        return self::isContiguousSubsequence($labels, $chain) || self::isContiguousSubsequence(array_reverse($labels), $chain);
    }

    /** @param list<string> $needle @param list<string> $haystack */
    private static function isContiguousSubsequence(array $needle, array $haystack): bool
    {
        $n = count($needle);
        $h = count($haystack);

        if ($n === 0 || $n > $h) {
            return false;
        }

        for ($start = 0; $start <= $h - $n; $start++) {
            if (array_slice($haystack, $start, $n) === $needle) {
                return true;
            }
        }

        return false;
    }
}
