# S9a phone validation evidence — 17 Dec 2026

## Red-first checks

PHP command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-settings-s9a-php-red-20261217.txt tests/Unit/Fields/PresetsTest.php tests/Unit/Fields/ValidatorVectorsTest.php
```

Raw output:

```text
There were 4 failures:

1) ... "phone: sixteen digits" ... Failed asserting that true is identical to false.
2) ... "phone: punctuation without a digit" ... Failed asserting that true is identical to false.
3) ... "phone_sixteen_digits_is_too_long" ... Failed asserting that null is identical to 'Enter a phone number such as +91 98765 43210.'.
4) ... "phone_punctuation_without_a_digit_is_refused" ... Failed asserting that null is identical to 'Enter a phone number such as +91 98765 43210.'.

FAILURES!
Tests: 224, Assertions: 562, Failures: 4.
finished with exit 1
```

Frontend command:

```text
node --import tsx --test lib/fields/validate.test.ts lib/fields/validation-vectors.test.ts
```

Raw failure lines from the first run:

```text
not ok 82 - sixteen digits
  + actual - expected
  + null
  - 'Enter a phone number such as +91 98765 43210.'
not ok 83 - punctuation without a digit
  + actual - expected
  + null
  - 'Enter a phone number such as +91 98765 43210.'
not ok 127 - phone_sixteen_digits_is_too_long
  + actual - expected
  + null
  - 'Enter a phone number such as +91 98765 43210.'
not ok 128 - phone_punctuation_without_a_digit_is_refused
  + actual - expected
  + null
  - 'Enter a phone number such as +91 98765 43210.'
# tests 302
# pass 298
# fail 4
```

## Green checks after the smallest change

PHP command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-settings-s9a-php-green-20261217.txt tests/Unit/Fields/PresetsTest.php tests/Unit/Fields/ValidatorVectorsTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Time: 00:00.889, Memory: 42.00 MB

OK (224 tests, 562 assertions)

finished with exit 0
```

Frontend command:

```text
node --import tsx --test lib/fields/validate.test.ts lib/fields/validation-vectors.test.ts
```

Raw output tail:

```text
1..6
# tests 302
# suites 6
# pass 302
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 1807.9536
```

Scoped type check:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output:

```text
Exit code: 0
```

The shared vector test also verified that the hp_erp and g2gv0 vector files have the same SHA-256 bytes.
