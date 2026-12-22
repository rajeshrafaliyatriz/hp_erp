# S7 browser output — 16 December 2026

The first two full attempts are recorded in the earlier stop evidence. A later run exposed and fixed a stale harness reference, then the 390px HR route failed before the runner waited for the exact heading. A scout showed that heading mounted at 390px, so the runner was corrected to wait for it and to require its presence for the no-controls assertion.

Final command:

```text
node --check docs/platform-services/field-settings/_evidence/browser/fs_profile_pass.cjs
$env:FS_SESSION=D:\dev\fs-session-20261216.json; $env:FS_WEB=http://localhost:3050; $env:FS_API=http://127.0.0.1:8060; $env:FS_SHOTS=D:\dev\fs-profile-shots-20261216-final3; node docs/platform-services/field-settings/_evidence/browser/fs_profile_pass.cjs
```

Raw output:

```text
  ok    a_emp-my-profile-1440: shows Additional details 
  ok    a_emp-my-profile-1440: Additional details has no edit controls 
  ok    a_emp-employee-profile-denied-1440: does not show Additional details 
  ok    a_hr-my-profile-1440: shows Additional details 
  ok    a_hr-my-profile-1440: Additional details has no edit controls 
  ok    a_hr-employee-profile-1440: shows Additional details 
  ok    a_hr-employee-profile-1440: Additional details has no edit controls 
  ok    a_emp-my-profile-390: shows Additional details 
  ok    a_emp-my-profile-390: Additional details has no edit controls 
  ok    a_emp-employee-profile-denied-390: does not show Additional details 
  ok    a_hr-my-profile-390: shows Additional details 
  ok    a_hr-my-profile-390: Additional details has no edit controls 
  ok    a_hr-employee-profile-390: shows Additional details 
  ok    a_hr-employee-profile-390: Additional details has no edit controls 
  ok    c_emp-my-profile-empty-org-1440: does not show Additional details 

15 checks passed, 0 failed
```

Screenshots were written outside the repository to `D:\dev\fs-profile-shots-20261216-final3\` for nine cases. The result recorded no page errors; HR Employee Profile cases retain the known unrelated `/api/competency/gap` 422 responses.
