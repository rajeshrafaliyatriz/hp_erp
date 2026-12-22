# Card 0 baseline evidence — 2026-12-18

## Backend automation set

Command (PowerShell PATH attempt): `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation tests/Feature/Automation`

```text
bash : The term 'bash' is not recognized as the name of a cmdlet, function, script file, or operable program.
```

The same wrapper was then run through the installed Git Bash executable, without changing the test command:

Command: `C:\Program Files\Git\bin\bash.exe D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation tests/Feature/Automation`

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.
Runtime: PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml
Time: 02:37.686, Memory: 176.00 MB
OK (627 tests, 2851 assertions)
```

## S2 files

Command: `C:\Program Files\Git\bin\bash.exe D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/Automation/TalentProviderTest.php tests/Feature/Automation/OnboardingStepWithReactorTest.php tests/Feature/Talent/OnboardingLauncherCharacterisationTest.php`

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.
Runtime: PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml
Time: 00:18.459, Memory: 102.00 MB
OK (61 tests, 445 assertions)
```

## MariaDB 10.1 safety + Platform + Leave + Talent

Command: `C:\Program Files\Git\bin\bash.exe D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/MariaDb101SafetyTest.php tests/Feature/Platform tests/Feature/Leave tests/Feature/Talent`

```text
There was 1 failure:
1) Tests\Feature\Platform\FieldSettingsCharacterisationTest::test_the_fifteen_allowlisted_records_are_offered_and_a_module_narrows_them
Failed asserting that 26 is identical to 15.
...
FAILURES!
Tests: 239, Assertions: 1637, Failures: 1.
```

Cause, verified by reading the test and current source: the test still asserts 15, while the other session's current `config/platform_services.php` allowlist contains 26 entries after the Field Settings additions (`b2e1b281` and earlier Field Settings commits). The failing file and config are outside the Workflows/Schedules owned paths. I did not edit them. Expected `239 / 1645` is therefore NOT reproduced; the difference is an unrelated shared-branch regression, not an automation failure.

## Frontend automation set

Command: `node --import tsx --test "lib/automation/**/*.test.ts" "lib/automation/**/*.test.tsx" "components/domain/automation/**/*.test.tsx" "components/domain/automation/**/*.test.ts"`

The command emitted TAP for 210 suites. Its final result lines were:

```text
1..210
# tests 977
# suites 210
# pass 977
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 54687.1053
```

