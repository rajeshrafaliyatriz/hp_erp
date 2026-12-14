# Schedule oracle (track T1)

An independent check of `App\Domain\Automation\Time\ScheduleCalculator`. The right answers come from `python-dateutil` `rrule` (weeks start Monday) and Python's `zoneinfo` (PEP 495, `fold=0`); nothing from the PHP code is reused.

**Run** (from this folder; Python 3.13 with `python-dateutil` and `tzdata`, and `php` on the PATH; it touches no database, no network, and writes only `results-YYYYMMDD.txt`):
`python run_oracle.py` (about 5 minutes). Options: `--rules --local --seed --jobs --php --php-timezone --workdir --no-save --no-mutants`. Exit code 0 only on PASS.

**What it does**
1. Draws about 6,500 valid rules from a fixed seed (printed): all six frequencies, six zones, starts 2025-06-01 to 2027-06-01, intervals up to the limits, with and without `until` and `count`; 45% are aimed at the 2026 and 2027 clock changes, at 01:30, 02:00, 02:30, 03:00 or a minute that is missing or doubled that day.
2. `oracle_php.php` (one call per batch) runs the real classes; `run_oracle.py` compares every occurrence over 2026-01-01 to 2028-12-31 (400 per rule), `next()` at 20 instants per rule and `upcoming()` (the next five) from one of them. It also puts 30,000 random local times (many missing or doubled, 2000 to 2100) to `localToUtc` on its own.
3. Reports disagreements as `LOGIC` or `TZDATA-DRIFT` (the two tz databases give different offsets at that instant), with both databases' versions, and a drift probe on zones that changed after 2023.3.
4. Steps a clock minute by minute through 2026 for 12 hand-picked rules and chains `next()` as the engine will, and compares with the oracle.
5. Mutation check of the oracle itself: 14 deliberately broken copies of the calculator (loaded from a scratch folder; the real files are never touched) must each draw disagreements.

**What it proves**: the calculator equals dateutil + zoneinfo on thousands of rules, including both 2026 and 2027 clock changes of New York, London and Lord Howe, and PHP's own default zone does not matter (it runs with +14:00).
**What it does not prove**: that the two tz databases agree on every zone (PHP bundles 2023.3, Python 2026.6; only the six zones the rules use are scanned, and the drift probe shows disagreement elsewhere); rules after 2028 or the 20-year horizon (the unit tests cover them); rules refused by validation (the unit tests pin those); the engine, the database or any screen.
