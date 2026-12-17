# S9c registry subtitle output — 17 December 2026

## Red-first test

Command:

```text
node --import tsx --test lib/platform/registry-field-settings.test.ts
```

Raw output before the registry copy change:

```text
TAP version 13
# Subtest: Field settings registry copy
    # Subtest: describes the conversion surfaces now covered by organisation fields
    not ok 1 - describes the conversion surfaces now covered by organisation fields
      failureType: 'testCodeFailure'
      error: The input was expected to not match the regular expression /two today/i.
      input: "tblcustom_fields and tblfields_data are managed through /api/platform/fields, scoped to the signed-in organisation. The record a field can be added to is checked against an allowlist in config/platform_services.php (two today — the employee record and the leave request), and no DDL is run — values live in the existing key-value store rather than in a new column per field. Both allowlisted records render and save their fields for real: the employee edit form's Personal Info tab, and the leave request drawer's Additional Details tab."
1..1
not ok 1 - Field settings registry copy
1..1
# tests 1
# pass 0
# fail 1
```

## Focused green check

Command:

```text
node --import tsx --test lib/platform/registry-field-settings.test.ts
```

Raw output after the smallest `registry.ts` copy correction:

```text
TAP version 13
# Subtest: Field settings registry copy
    # Subtest: describes the conversion surfaces now covered by organisation fields
    ok 1 - describes the conversion surfaces now covered by organisation fields
      duration_ms: 2.4959
      ...
    1..1
ok 1 - Field settings registry copy
  duration_ms: 4.4738
  type: 'suite'
  ...
1..1
# tests 1
# pass 1
# fail 0
# cancelled 0
# skipped 0
# todo 0
```

**Verified:** the stale count is gone and the registry copy names the live conversion surfaces. **Not verified:** full frontend regression, mutation consolidation, MariaDB 10.1/db3, and S10 onward.

## Scoped TypeScript

Command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no stdout/stderr; exit code `0`.
