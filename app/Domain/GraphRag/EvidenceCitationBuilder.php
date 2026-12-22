<?php

namespace App\Domain\GraphRag;

/**
 * Validates a model's claimed evidence references against the real
 * evidenceIds it was actually shown — the same discipline
 * `App\Domain\Ask\AskJudge` already uses for the CRM "Ask" feature (a
 * reference is kept only when it names a row the model was shown; anything
 * else is dropped, never substituted with "cite everything"). Written as
 * its own class in this namespace rather than reusing `AskJudge` directly:
 * that class parses a model's full `{statements:[...]}` answer shape and is
 * tied to `AskRow`; this only needs the citation-membership check itself,
 * against `RagEvidenceItem`'s own identity.
 */
final class EvidenceCitationBuilder
{
    /**
     * @param  array<int, string>  $claimedRefs
     * @return array{citations: array<int, RagEvidenceItem>, droppedAsFabricatedOrUngrounded: array<int, string>}
     */
    public function validate(array $claimedRefs, RagEvidenceResult $evidence): array
    {
        $citations = [];
        $dropped = [];
        $seen = [];

        foreach (array_unique($claimedRefs) as $ref) {
            if (! is_string($ref) || $ref === '' || isset($seen[$ref])) {
                continue;
            }

            $seen[$ref] = true;
            $item = $evidence->findByEvidenceId($ref);

            if ($item === null) {
                $dropped[] = $ref;

                continue;
            }

            $citations[] = $item;
        }

        return ['citations' => $citations, 'droppedAsFabricatedOrUngrounded' => $dropped];
    }
}
