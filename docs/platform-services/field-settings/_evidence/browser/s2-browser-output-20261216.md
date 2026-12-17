# S2 browser evidence — 16 Dec 2026

Command:

```text
$env:STEPS='3,4,5,6'; $env:FS_SESSION='D:\dev\fs-session-20261216.json'; $env:FS_WEB='http://localhost:3050'; node docs/platform-services/field-settings/_evidence/browser/fs_review_pass.cjs
```

Raw output:

```text
# 3. HR of A opens Add Employee: each question is on the step its place names
  ok   3a step 2 (Employment) asks for "Union member number"
  ok   3b step 3 (Address) asks for "Landmark"
  ok   3c step 4 (Reporting & bank) asks for "Cost centre"
  ok   3d HR has no right to Field settings, so no "Add or change custom fields" link is offered

# 4. HR of A opens an employee: each question is on its part; only the changed answer is sent
  ok   4a Personal Details shows "Union member number" (Employment maps here on Edit)
  ok   4b Address shows "Landmark"
  ok   4c Reporting shows "Cost centre"
  ok   4d the save sends exactly ONE custom answer (the one that changed)
  ok   4e the save did not end in an error sentence

# 5. the Directory download holds the answer, made safe for Excel
  ok   5a the file has a column for each custom field
  ok   5b the formula answer is neutralised: it starts with an apostrophe inside the quotes
  ok   5c no cell of the file starts a formula

# 6. suspending somebody from a list that is being searched keeps the search
  ok   6a the search narrows the list
  ok   6b after Suspend the list is still the searched one (not everybody)
  ok   6c the list was read again WITH the search
  ok   6d the person is Active again (the sentinel is as it was)

16 of 16 checks ok
results: C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\browser/review-pass-results-3456.json
```

The runner also recorded two HTTP 500 console responses during step 4; all 16 named checks were `ok`. Their request details are deliberately not copied here because the generated detail included a session credential. This remains an unverified diagnostic item, not a failed named check.
