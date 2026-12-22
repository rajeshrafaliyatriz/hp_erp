# S7 jsdom output — 16 December 2026

## Red first

Command:

```text
node --import tsx --test lib/fields/profile-additional-details.test.tsx
```

Raw failing output captured before the component existed:

```text
Cannot find module '../../components/domain/fields/employee-additional-details'
```

## Green after the implementation

Command:

```text
node --import tsx --test lib/fields/profile-additional-details.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Employee Profile and My Profile additional details
    # Subtest: uses the detail surface, shows answers without edit controls, and keeps a sensitive answer hidden
    ok 1 - uses the detail surface, shows answers without edit controls, and keeps a sensitive answer hidden
      ---
      duration_ms: 299.1613
      ...
    # Subtest: renders no block when the organisation has no detail fields
    ok 2 - renders no block when the organisation has no detail fields
      ---
      duration_ms: 86.1906
      ...
    1..2
ok 1 - Employee Profile and My Profile additional details
  ---
  duration_ms: 387.5271
  type: 'suite'
  ...
1..1
# tests 2
# suites 1
# pass 2
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 4130.37
```
