# Brief T1: the schedule calculator and its independent oracle

You are a build agent. **You may NOT start other agents of any kind. You may NOT commit, push, run `git add`, start servers, create tokens, or touch any database.** Read `Docs/platform-services/workflows-schedules/CONTRACT.md` sections 0, 4 and 5 first; this brief only adds what you need to build. Work in `C:\Users\MILAN\Downloads\hp_erp`. Another session is working in the same tree: touch ONLY the files named below.

## What you build (files you own; create nothing else)

1. `app/Domain/Automation/Time/ScheduleRule.php`, `InvalidScheduleRule.php`, `ScheduleCalculator.php`, `ScheduleSentence.php`
2. `tests/Unit/Automation/Time/ScheduleRuleTest.php`, `ScheduleCalculatorTest.php`, `ScheduleSentenceTest.php`
3. `Docs/platform-services/workflows-schedules/_evidence/oracle/` : `oracle_php.php`, `run_oracle.py`, `README.md`, and `results-YYYYMMDD.txt` (the run output)

Pure PHP 8.2 + Carbon (already installed). **No database, no framework facades, no new composer package, no `composer.lock` change.** The classes must work with `Carbon::setTestNow()` untouched (they take every instant as an argument; none of them reads the clock).

## The API (exact)

```php
namespace App\Domain\Automation\Time;

final class ScheduleRule {
    public readonly string $freq;      // once | hourly | daily | weekly | monthly | yearly
    public readonly int $interval;     // >= 1
    public readonly array $byweekday;  // list of 'MO','TU','WE','TH','FR','SA','SU' (upper case, de-duplicated, Monday-first order)
    public readonly array $bymonthday; // list of ints 1..31 or -1, ascending with -1 last
    public readonly ?int $bysetpos;    // null, or one of 1,2,3,4,-1 (monthly only)
    public readonly ?int $month;       // yearly only: 1..12
    public readonly string $time;      // 'HH:MM' 24-hour, local
    public readonly string $tz;        // IANA name, validated with new \DateTimeZone()
    public readonly string $start;     // 'YYYY-MM-DD' local: the first local date allowed
    public readonly ?string $until;    // null or 'YYYY-MM-DD' local, inclusive
    public readonly ?int $count;       // null or >= 1: at most this many occurrences, counted from the first one
    public static function fromArray(array $data): self;   // validates and normalises; throws InvalidScheduleRule
    public function toArray(): array;                       // normalised, JSON-ready, round-trips through fromArray
}
final class InvalidScheduleRule extends \InvalidArgumentException { /** @return array<string,string> field => one plain sentence a non-technical person can act on */ public function errors(): array; }

final class ScheduleCalculator {
    public function localToUtc(string $date, string $time, string $tz): \Carbon\CarbonImmutable;           // the DST policy lives only here
    public function next(ScheduleRule $rule, \Carbon\CarbonInterface $afterUtc): ?\Carbon\CarbonImmutable;   // first occurrence STRICTLY after $afterUtc, UTC; null when the rule is exhausted or has none in the next 20 years
    /** @return list<\Carbon\CarbonImmutable> */ public function between(ScheduleRule $rule, \Carbon\CarbonInterface $afterUtc, \Carbon\CarbonInterface $toUtc, int $limit = 1000): array; // occurrences with after < t <= to, ascending
    /** @return list<\Carbon\CarbonImmutable> */ public function upcoming(ScheduleRule $rule, \Carbon\CarbonInterface $afterUtc, int $n = 5): array;
}
final class ScheduleSentence { public static function for(ScheduleRule $rule): string; }  // e.g. "Every week on Monday and Wednesday at 9:00 AM (Asia/Kolkata)"
```

## Semantics (these are the contract; the oracle will hold you to them)

- **once**: one occurrence at `start` + `time` local. **daily**: local dates `start + k*interval` days. **weekly**: weeks start on **Monday** (RFC 5545 WKST=MO); the week containing `start` is week 0; occurrences on `byweekday` of weeks where `weekIndex % interval == 0`, never before `start`. **monthly**: the month of `start` is month 0; months where `monthIndex % interval == 0`; days are `bymonthday` (a day that does not exist in that month, such as 31 in April, is **skipped**, not moved; `-1` is the last day) **or** `bysetpos` + exactly one weekday (first Monday = `1`+`MO`; last Friday = `-1`+`FR`). **yearly**: years where `yearIndex % interval == 0`, `month` + one `bymonthday` (Feb 29 in a non-leap year is skipped). **hourly**: **elapsed** hours: the anchor is `localToUtc(start, time)`, occurrences are `anchor + k*interval hours` for k >= 0, so it is DST-safe by construction; `until` applies to the occurrence's LOCAL date.
- Only dates that match the rule are occurrences (the start date itself is not an occurrence when it does not match, same as dateutil). `count` counts matching occurrences from the first one. `until` is inclusive on the local date.
- **DST** (RFC 5545 convention, also PEP 495 `fold=0`): a local time that **does not exist** (spring forward) resolves with the UTC offset from **before** the gap (02:30 on 2026-03-08 in America/New_York is 07:30 UTC, the same instant as 03:30 EDT); a local time that occurs **twice** (fall back) resolves to the **first** occurrence (01:30 on 2026-11-01 in America/New_York is 05:30 UTC). Do not rely on PHP's own handling; implement it explicitly with `DateTimeZone::getTransitions()` or an equivalent that you test. A zone with a 30-minute shift (Australia/Lord_Howe) and a +05:45 zone (Asia/Kathmandu) must work.
- **Termination**: no unbounded loop. If nothing matches within 20 years after `$afterUtc` (for example a yearly rule on Feb 30), return null. Performance: `next()` for a rule whose `start` is up to 10 years in the past must answer in well under 50 ms (jump arithmetically for daily, weekly, monthly, yearly and hourly when there is no `count`; iterate only when `count` is set, and cap `count` at 10,000).
- **Validation** (every message one plain sentence, no jargon): unknown `freq`; `interval` outside 1..365 (hourly 1..168, weekly 1..52, monthly 1..120, yearly 1..10); weekly needs at least one weekday; monthly needs `bymonthday` or `bysetpos` with exactly one weekday, never both; yearly needs `month` and exactly one `bymonthday`; `time` not `HH:MM`; unknown time zone; `start` not a real date; `until` before `start`; `count` and `until` together are allowed (whichever ends first); `once` ignores interval, weekdays and until and count.
- `ScheduleSentence::for` produces one clear English sentence per rule type, using the zone name as given, 12-hour clock with AM/PM, ordinal-free (use "the 1st", "the last day" only where needed). Tests pin the exact text for each frequency.

## The oracle (independent proof; this is the part that matters)

`run_oracle.py` (Python 3.13, `python-dateutil` 2.9 and `tzdata` 2026.6 are installed; do not install anything else):

1. Generates at least **6,000 random valid rules** (fixed seed printed; all six frequencies; zones: Asia/Kolkata, America/New_York, Europe/London, Australia/Lord_Howe, Asia/Kathmandu, plus UTC) with starts between 2025-06-01 and 2027-06-01, with and without `until` and `count`, intervals up to the limits, and **deliberately many rules whose local time is 01:30, 02:00, 02:30 or 03:00 and whose dates land on the 2026 and 2027 DST changes of each zone**.
2. Computes the expected occurrences **independently** with `dateutil.rrule` (naive local wall time from `dtstart = start + time`, `wkst=MO`, `until = until_date 23:59:59`), converted to UTC with `zoneinfo` using `fold=0` (PEP 495). `hourly` is computed with `rrule(HOURLY, interval=n, dtstart=<anchor in UTC>)` and filtered by the local `until` date.
3. Calls `oracle_php.php` once per batch (it reads a JSON file of cases, calls your `ScheduleCalculator::between` over a window, prints one JSON result list) and compares the two lists instant by instant over 2026-01-01 .. 2028-12-31 (cap the window per rule at 400 occurrences). It also checks `next()` at 20 random `after` instants per rule against the oracle's first instant after.
4. Prints: number of rules, number of occurrences compared, number of `next()` queries compared, **number of disagreements (must be 0)**, and for every disagreement the rule, the first differing instant on each side and a classification: `LOGIC` or `TZDATA-DRIFT`. It also prints **both time-zone database versions** (`timezone_version_get()` in PHP, `importlib.metadata.version('tzdata')` in Python): PHP's bundled data on this machine is 2023.3 and Python's is 2026.6, so a disagreement whose two sides differ only because the zone's UTC offset at that instant differs between the two databases is `TZDATA-DRIFT`, reported separately and not hidden. Then a short informational drift probe over zones whose rules changed after 2023.3 (for example America/Asuncion, Asia/Almaty) that lists how many instants differ; do not count these toward the 0.
5. Also runs a **simulated year of minute ticks** for 12 hand-picked rules: step a clock minute by minute through 2026, call `next()` once per fire to chain the occurrences, and assert the chain equals the oracle's list (this is what the engine will do).
6. Save the full output to `_evidence/oracle/results-YYYYMMDD.txt` and keep `README.md` to 20 lines: how to run, what it proves, what it does not (it does not prove the tz databases agree on every zone).

## The unit tests (hand-verified, not copied from your own implementation)

`tests/Unit/Automation/Time/*Test.php` (PHPUnit 11, `Tests\TestCase` is NOT needed: use `PHPUnit\Framework\TestCase`). At least: every frequency once with a hand-computed expected instant; the two New York DST cases above exactly; the London changes (2026-03-29 01:30 does not exist; 2026-10-25 01:30 occurs twice); Lord_Howe 2026-10-04 (02:00 to 02:30) and 2026-04-05; Kathmandu offset; Kolkata no DST; monthly 31st skipping April; `-1` last day; first Monday and last Friday; yearly Feb 29; `count` and `until` ends; `once` then null; hourly across a DST change keeps elapsed hours; validation messages for every rule above; a never-matching rule returns null quickly; `fromArray(toArray())` is stable. Run them ONLY through `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation/Time` (one PHPUnit at a time across all tracks).

**Small tests only: do not run the whole suite.** A test that merely repeats your implementation is worthless: derive every expected value by hand or from the oracle.

## Hand-back (your last message)

Files created (paths), test counts and result, oracle numbers (rules, occurrences, `next()` queries, disagreements, drift), any place the contract was ambiguous and what you chose (so I can update `CONTRACT.md`), and anything surprising in PHP's or Python's time behaviour. Tag each claim `verified` (you ran it) or `read in source`. If the oracle finds a disagreement you cannot resolve in two honest attempts, stop and report it with the case; do not weaken the rule or the oracle to make it pass.
