# S12 `hrms_leave_types` frontend check — 17 December 2026

Command from `g2gv0`:

```text
node --import tsx --test lib/leave/leave-type-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: leave type custom fields
    # Subtest: blocks an empty required answer and sends a filled answer with the leave type
    ok 1 - blocks an empty required answer and sends a filled answer with the leave type
      ---
      duration_ms: 7174.805
      ...
    1..1
ok 1 - leave type custom fields
  ---
  duration_ms: 7177.0876
  type: 'suite'
  ...
1..1
# tests 1
# suites 1
# pass 1
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 9791.2238
```

Result: `exit 0`.

The test selects the custom control through the shared visible label's `for` attribute; the product keeps the existing project field control path.
