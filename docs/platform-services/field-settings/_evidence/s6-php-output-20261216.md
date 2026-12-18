# S6 PHP check output — 2026-12-16

Command:

```text
$out='D:\dev\s6-php-output-20261216.txt'; & 'C:\Python313\python.exe' -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py $out tests/Feature/Fields/LeaveFieldsTest.php; Get-Content -Raw -LiteralPath $out
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.076, Memory: 90.00 MB

OK (5 tests, 3096 assertions)

finished with exit 0
```
