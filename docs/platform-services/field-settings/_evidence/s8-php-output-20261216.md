# S8 PHP output — 16 December 2026

## Red first

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\s8-php-red-20261216.txt tests/Feature/Fields/ListFilterTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:03.039, Memory: 90.00 MB

There was 1 error:

1) Tests\Feature\Fields\ListFilterTest::test_custom_number_and_date_sorts_are_resolved_bound_and_tenant_scoped
Error: Call to undefined method App\Services\Fields\ListFilter::applySort()

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\ListFilterTest.php:65
C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\ListFilterTest.php:379

ERRORS!
Tests: 13, Assertions: 171, Errors: 1.

finished with exit 2
```

## Green

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\s8-php-green-20261216-run2.txt tests/Feature/Fields/ListFilterTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.178, Memory: 90.00 MB

OK (13 tests, 179 assertions)

finished with exit 0
```
