# S6 browser check output — 2026-12-16

Command:

```text
$env:FS_SESSION='D:\dev\fs-session-20261216.json'; $env:FS_WEB='http://localhost:3050'; node docs/platform-services/field-settings/_evidence/browser/fs_leave_pass.cjs
```

Raw output:

```text
  ok   setup the sentinel employee has a real leave option 
  ok   setup the real API exposes a department for allocation 
  ok   setup the required leave field through the real field-settings API 
  ok   setup the leave type through the real Leave API 
  ok   setup the entitlement through the real Leave allocation API 
  ok   the real Apply Leave screen shows the required custom question 
  ok   all required custom questions have a fillable control 
  ok   the real controller accepts the Apply Leave submission 
  ok   the controller response reports every required custom answer was saved 
  ok   the custom answer is read back through the real field-values API 
  ok   the list read-back contains the submitted leave row 
  ok   the real request-list API reads the submitted row back 

12 of 12 checks ok
results: C:\Users\MILAN\Downloads\hp_erp\docs/platform-services\field-settings\_evidence\browser/leave-pass-results.json
```

The result JSON is safe evidence: it contains statuses, counts, ids and booleans only; session credentials and answer text are not printed.
