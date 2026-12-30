<?php

namespace App\Domain\MasterSetup;

use App\Domain\Audit\Audit;
use App\Domain\MasterSetup\Registry\Area;

/**
 * THE ONE PLACE MASTER SETUP WRITES TO THE AUDIT LOG. Called INSIDE the transaction that stores the version, so a rollback leaves no audit row, and never wrapped in a try / catch.
 * The events and their words are in `app/Domain/Audit/Catalogue/MasterSetup.php`. The change is recorded as the policy's own sentences (what it said, what it says now), so the log
 * reads like the screen.
 */
final class MasterSetupAudit
{
    /**
     * @param  list<array{key: string, label: string, sentence: string, short: string}>  $before  the sentences of the version that was in force (empty if none)
     * @param  list<array{key: string, label: string, sentence: string, short: string}>  $after  the sentences of the new version (empty when it only ends an exception)
     * @param  int|null  $actorId  the person who saved it; null when nobody was signed in (an artisan command run for the owner: the log then says "The system")
     */
    public function version(int $tenant, ?int $actorId, Area $area, Version $version, string $appliesTo, array $before, array $after): void
    {
        $ended = ! $version->isSet();

        $entry = Audit::event($ended ? 'master_setup.policy_ended' : 'master_setup.policy_saved')
            ->tenant($tenant)
            ->actor($actorId)
            ->subject('master_setup_policy', $version->id, $area->title())
            ->with(['applies_to' => $appliesTo, 'effective_from' => $version->effectiveFrom]);

        $entry->change(
            ['policy' => self::flat($before)],
            $ended ? ['policy' => ''] : ['policy' => self::flat($after), 'effective_from' => $version->effectiveFrom],
        )->write();
    }

    /** The area was turned on or off for the organisation from a date. `$people` is how many people it then covers (on) or released (off). */
    public function engine(int $tenant, int $actorId, Area $area, bool $on, string $from, int $people): void
    {
        $entry = Audit::event($on ? 'master_setup.engine_turned_on' : 'master_setup.engine_turned_off')
            ->tenant($tenant)
            ->actor($actorId)
            ->subject('master_setup_policy', 0, $area->title())
            ->with(['effective_from' => $from]);

        if ($on) {
            $entry = $entry->change(['people' => '0'], ['people' => (string) $people]);
        }

        $entry->write();
    }

    /** One text of all the sentences, so the log shows what a person reads on screen. */
    private static function flat(array $sentences): string
    {
        return implode(' | ', array_map(static fn (array $s): string => $s['label'] . ': ' . $s['sentence'], $sentences));
    }
}
