<?php

namespace Tests\Support;

use App\Services\Competency\EngineSwitches;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one person every FO1d test looks at (7 Dec 2026): person 101 on role 900 with eight requirements, each built to be a DIFFERENT thing the engine can say, all with one rating
 * of weight 1 so a competency's level IS its rating. "Today" is frozen at 2026-12-05 and 180 days is the window the owner named, so OLD (2025-06-01) is well past it.
 *
 *   C1 No target        no level in the role (NULL)          rated 4 by an assessor, fresh   today: met (an empty pass)    switch a: no_target
 *   C2 Zero target      a level of 0                         rated 3 by an assessor, fresh   today: met                    switch a: no_target
 *   C3 Self pass        level 3                              rated 4 by the person herself   today: met                    switch b: unverified
 *   C4 Self shortfall   level 3                              rated 2 by the person herself   today: gap                    switch b: STILL a gap (DEC23)
 *   C5 Old pass         level 3                              rated 4 by an assessor, OLD     today: met                    switch c: stale
 *   C6 Old shortfall    level 3                              rated 2 by an assessor, OLD     today: gap                    switch c: stale (DEC24)
 *   C7 Verified pass    level 3                              rated 4 by an assessor, fresh   today: met                    always met
 *   C8 Unrated          level 3                              nobody has rated it             always unmeasured
 *
 * Helpers are not called `put`, `call`, `run`, `delete` or `seed` - TestCase owns those names.
 */
trait BuildsFoEngineEverywhereWorld
{
    use BuildsEngineSwitchWorld;

    protected const RECENT = '2026-12-01 10:00:00';

    protected const OLD = '2025-06-01 10:00:00';

    /** The competency ids in the order of the cases above. */
    protected const C = [1, 2, 3, 4, 5, 6, 7, 8];

    protected function buildEverywhereWorld(bool $withSettingsTable = true): void
    {
        $this->buildEngineSwitchWorld($withSettingsTable);
        $this->buildPeopleTables();
        Carbon::setTestNow('2026-12-05 12:00:00');

        $this->role(self::ROLE, 'Tester');
        $this->person(self::PERSON_A, self::ROLE, self::TENANT, 1, 'Asha');

        // name, level the role needs, who rated (null = nobody), rating, when
        $cases = [
            1 => ['C1 No target', null, 'manual', 4, self::RECENT],
            2 => ['C2 Zero target', 0, 'manual', 3, self::RECENT],
            3 => ['C3 Self pass', 3, 'self', 4, self::RECENT],
            4 => ['C4 Self shortfall', 3, 'self', 2, self::RECENT],
            5 => ['C5 Old pass', 3, 'manual', 4, self::OLD],
            6 => ['C6 Old shortfall', 3, 'manual', 2, self::OLD],
            7 => ['C7 Verified pass', 3, 'manual', 4, self::RECENT],
            8 => ['C8 Unrated', 3, null, null, null],
        ];

        foreach ($cases as $id => [$name, $target, $source, $rating, $at]) {
            [$item] = $this->requirement($id, $name, $target);
            if ($source !== null) {
                $this->rate(self::PERSON_A, $item, $rating, $source, $source === 'self' ? self::PERSON_A : 999, $at);
            }
        }
    }

    protected function tearDownEverywhereWorld(): void
    {
        Carbon::setTestNow();
    }

    /** Every switch written as an explicit OFF row (the way an organisation that once turned them on and off again looks). */
    protected function allOffExplicitly(): void
    {
        $this->setSwitch(EngineSwitches::NO_TARGET, false);
        $this->setSwitch(EngineSwitches::SELF_RATING, false);
        $this->setSwitch(EngineSwitches::STALE_DAYS, 0);
    }

    /** All three on, at the owner's 180 days. */
    protected function allOn(): void
    {
        $this->setSwitch(EngineSwitches::NO_TARGET, true);
        $this->setSwitch(EngineSwitches::SELF_RATING, true);
        $this->setSwitch(EngineSwitches::STALE_DAYS, 180);
    }

    /** The count of rows in the settings store, so a test can prove a read wrote nothing. */
    protected function settingsRows(): int
    {
        return DB::table('s_competency_settings')->count();
    }
}
