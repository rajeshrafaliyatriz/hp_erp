<?php

namespace App\Services\Competency;

/**
 * THE ONE WAY A SCREEN OR A CONSUMER ASKS THE ENGINE WHAT A REQUIREMENT'S STATE IS (FO1d, 7 Dec 2026).
 *
 * FO1a-c put the rules in EngineRules and the gap trait (ResolvesCompetencyGap) and the Dashboard (CapabilityCoverage) obey them. Eleven other places had written their own
 * comparison of "what the role needs" against "what the person has" (the list is in tracks/2026-12-05/F-fo1/HANDOFF.md). Each of them now asks THIS class two questions and
 * leaves the deciding to EngineRules:
 *
 *   1. switchesIfOn($tenant)  - null when every switch is off, so the place runs the code it has always run, untouched; the three switches when one is on.
 *   2. factsFor(...) + state(...) - only when a switch is on: who rated and when (EngineEvidence), and the state EngineRules::classify gives (no_target, unmeasured, unverified,
 *      stale, met, gap).
 *
 * WITH EVERY SWITCH OFF NOTHING HERE RUNS BUT ONE READ OF THE SETTINGS (which cannot throw: a switch that cannot be read is off), so no place changes an answer, a key or a query
 * beyond that one read until an organisation turns a switch on.
 *
 * The owner-facing words for the three new states are kept here once (LABELS, SENTENCES) so the back end, the AI prompts and (mirrored in lib/competency/engine-state.ts) the
 * screens say the same thing.
 */
final class EngineStates
{
    /** Short words for a chip or a cell. "Unmeasured" is never one of them: nobody has rated an unmeasured row, and these three have a reason. */
    public const LABELS = [
        EngineRules::NO_TARGET => 'No target',
        EngineRules::UNVERIFIED => 'Unverified',
        EngineRules::STALE => 'Stale: re-check first',
    ];

    /** One sentence for each, for a tooltip, an AI prompt or a ledger line. */
    public const SENTENCES = [
        EngineRules::NO_TARGET => 'The role does not say what level this competency needs, so nobody can meet it or miss it.',
        EngineRules::UNVERIFIED => 'Only the person themselves has rated this, so it is input, not proof, until someone else rates it.',
        EngineRules::STALE => 'The newest rating is older than the organisation allows, so it should be re-checked before anyone acts on it.',
    ];

    /** The states that are neither met nor a gap nor "nobody has rated this": a reading that cannot be acted on yet. */
    public const UNRELIABLE = [EngineRules::NO_TARGET, EngineRules::UNVERIFIED, EngineRules::STALE];

    /**
     * The organisation's switches when AT LEAST ONE is on, otherwise null.
     *
     * @return array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int}|null
     */
    public function switchesIfOn(int $tenant): ?array
    {
        $switches = app(EngineSwitches::class)->for($tenant);

        return EngineRules::anyOn($switches) ? $switches : null;
    }

    /**
     * Who rated, and when, for these people and competencies (EngineEvidence::load). Call it ONLY when switchesIfOn() answered: with every switch off no evidence query may run.
     *
     * @param  list<int>  $userIds
     * @param  list<int>  $competencyIds
     * @return array<int, array<int, array{rated:int, self:int, self_only:bool, newest:?string}>> user id => competency id => facts
     */
    public function factsFor(int $tenant, array $userIds, array $competencyIds): array
    {
        return app(EngineEvidence::class)->load($tenant, $userIds, $competencyIds);
    }

    /**
     * The state of one requirement for one person, with the switches in force. $level is the ProficiencyService roll-up (null = nothing rated), $fact the entry of factsFor() for
     * this person and competency (null = no rating behind the level).
     *
     * @param  array<string, bool|int>  $switches
     * @param  array{self_only?:bool, newest?:?string}|null  $fact
     */
    public function state(?int $required, ?float $level, ?array $fact, array $switches, ?string $today = null): string
    {
        return EngineRules::classify(
            $required,
            $level,
            $level !== null && (bool) ($fact['self_only'] ?? false),
            $fact['newest'] ?? null,
            $switches,
            $today ?? EngineRules::today()
        );
    }

    /** Is this one of the three states that carry a reason a screen must say in words? */
    public static function isUnreliable(?string $state): bool
    {
        return $state !== null && in_array($state, self::UNRELIABLE, true);
    }

    /** The short owner-facing word for a state, or null for a state that has its own old wording (met, gap, unmeasured). */
    public static function label(?string $state): ?string
    {
        return $state !== null ? (self::LABELS[$state] ?? null) : null;
    }
}
