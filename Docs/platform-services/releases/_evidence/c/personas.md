# Personas for the browser pass (dev database, read only)

Chosen 23 Dec 2026 with `oracle.php` (SELECT and SHOW only, connection `mysql` = dev, MariaDB 10.11.9). The SQL text and every answer are in `oracle-output-dev-personas.txt` and `oracle-output-dev-candidates.txt`. Tags: **[V]** ran it and read the answer, **[I]** computed by Track C from the seed and the oracle (not yet seen on screen), **[U]** not run.

- **How the module sets were computed [V]:** level-1 rows of `tblmenumaster_g2g` (`parent_id = 0`, `status = 1`, `deleted_at IS NULL`, non-empty `access_link`, visible to the person's organisation by `sub_institute_id` NULL, empty or in the CSV), joined to `tblgroupwise_rights_g2g` for the person's profile: the row stamped with the organisation wins over a legacy row, then `can_view = 1` and `right_view` not `deny`.
- **Cross-check [V]:** for all seven people below, `App\Support\MenuRight::allowed()` returned exactly the same set (the script prints AGREES).
- **Rules applied [V]:** `tbluser.status = 1`, `deleted_at IS NULL`, e-mail not ending `.invalid`, no "e2e" or "sentinel" in name, user name or e-mail, organisation not a test organisation. The one sentinel platform owner (user 849, organisation 99501) is excluded. Names are not printed anywhere; e-mails are masked.

## (a) Platform owner: user 28

- Profile 16 Admin, organisation 6 Scholar Clone, status 1; `platform_owners` row not revoked [V]. E-mail `sch***@gmail.com`.
- Opens 10 level-1 modules [V]: `/dashboard`, `/module/organizational-management`, `/module/crm`, `/module/capability-intelligence`, `/module/talent-management`, `/module/lms`, `/module/hrit-solutions`, `/module/task-management`, `/module/agentic-ai`, `/module/crm/support`. Cannot open `/module/reports` (menu switched off).
- **Why a good test:** the only person who must see the editor, drafts, withdrawn releases, `refs` and `rev`. Because owner status decides this and not the module rights, also check that the screen does not depend on the module list.
- **Expect for the 1.0.0 seed [I]:** all 30 lines (new 12, improved 10, fixed 4, security 2, removed 2), 2 administrator actions, PR numbers visible on every line.
- Alternate: **user 49** (organisation 6, profile 17 "Employee", `kal***@scholarclone.com`): also a platform owner, but with an ordinary employee profile and no right on `/module/crm/support` (9 modules). Shows that the editor follows the platform owner row, not the profile.

## (b) HR profile: user 451

- Profile 21 HR (`hr_manager`), organisation 7 Muljibhai Mehta International School (94 active people), status 1 [V]. E-mail `jag***@eduschooldemo.test`. Not a platform owner.
- Opens 8 [V]: `/dashboard`, `/module/crm`, `/module/capability-intelligence`, `/module/talent-management`, `/module/lms`, `/module/hrit-solutions`, `/module/task-management`, `/module/agentic-ai`. Cannot open `/module/organizational-management` (`can_view = 0` on its rights row), `/module/reports` (switched off), `/module/crm/support` (organisation 6 only).
- **Why a good test:** sees almost everything, but exactly one module is closed to this profile. The lines tagged Organizational Management must vanish without a trace (not in a count, in the module filter or in search), and the other 28 must stay.
- **Expect [I]:** 28 of 30 lines (new 11, improved 10, fixed 4, security 2, removed 1). Hidden: "Centers inside an institute, with Center then Department in employee forms" and "Guided Setup, Shift Master, Readiness Gates and Knowledge Graph (Enterprise Brain) rows removed". Module filter: Capability Intelligence, Sales & Marketing Intelligence, HRIT Management, LMS, Task Management (plus Platform services if the screen lists platform-wide lines). No editor, no PR numbers.
- Alternate: **user 386** (organisation 7, Department Head, `zee***@eduschooldemo.test`): opens only Organizational Management, Capability Intelligence and Talent Management (3 modules) [V]; expect 17 of 30 [I]. Note this profile has no right on `/dashboard`, so the shell may show its no-access screen on the home page.

## (c) Employee with few rights: user 585

- Profile 88 Employee (`employee`), organisation 19 G2G Demo Branch 1 (Main), status 1 [V]. E-mail `dem***@g2g-demo.example`. A seeded demo account of the group demo organisations, so no customer data is involved. Not a platform owner.
- Opens 1 [V]: `/dashboard` only. Every other level-1 row answers "no rights row for this profile".
- **Why a good test:** the hardest case for the visibility rule. Only platform-wide lines may show.
- **Expect [I]:** 12 of 30 lines (new 7, improved 1, fixed 2, security 2): the 8 tagged `/platform-services` and the 4 with no module, plus the doc "How releases work". The module filter offers nothing but, at most, Platform services. A search for words that occur only in hidden lines (for example "Gantt", "Outreach", "currency", "Centers") finds nothing. Both administrator actions still show (their lines carry no module).
- Alternates: **user 565** (organisation 15 Future Varsity, profile 58 Employee, `ank***@naemd.edu.in`): same single module, but a real customer's employee, so prefer 585. **User 387** (organisation 7, profile 20 Employee, `yog***@eduschooldemo.test`): a typical employee with 7 modules (no Organizational Management, no Sales & Marketing); expect 21 of 30 [I].

## Reproduce

```
php Docs/platform-services/releases/_evidence/c/oracle.php 28 451 585
php Docs/platform-services/releases/_evidence/c/oracle.php --candidates
php Docs/platform-services/releases/_evidence/c/oracle.php --connection=live 28   (read only; ids differ per host)
```

User ids and profile ids are the dev database's. On live only users 28 and 49 are known to be platform owners [R, 00-PROGRESS.md]; other ids must be looked up again with `--candidates --connection=live`.
