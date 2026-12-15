# What the coverage floor adds (generated)

Generated `2026-12-15T06:30:17+00:00` by `au_floor_coverage.php` from `route-universe-dev.json` (the route table of the working tree, 1486 mutating routes). **Static estimate** (`inferred`): it applies the floor's own skip and read-only rules to each route and assumes every `api/*` route can carry a token; the real proof is `_evidence/oracle/au_oracle.php` on the running stack.

| What | Routes | Share |
| --- | --- | --- |
| mutating routes | 1486 | 100% |
| write an audit event of their own (recorded or delegated) | 498 | 33.5% |
| **covered by the floor** (a coarse "made a change in X: Y" line, no values) | 625 | 42.1% |
| not counted: a web page, not an `api/` route (covered only when the call carries a token parameter; a Blade page that signs in by session is NOT covered) | 287 | 19.3% |
| not covered: skipped on purpose (sign-in, password, search, export, preview and the like) | 20 | 1.3% |
| not covered: the action only reads (named like a read) | 9 | 0.6% |
| not reachable: the route names a controller method that does not exist | 47 | 3.2% |

Never covered by either: changes with no HTTP request (artisan, queue, scheduler), anonymous public forms (no token), and a refused request (the floor writes only successes).

## By module (controller namespace)

| module | mutating | own event | floor | web only | skipped | reads only | dead |
| --- | --- | --- | --- | --- | --- | --- | --- |
| (framework closure) | 1486 | 498 | 625 | 287 | 20 | 9 | 47 |
| Api\Outreach | 1485 | 498 | 625 | 286 | 20 | 9 | 47 |
| Api\Facts | 1483 | 496 | 625 | 286 | 20 | 9 | 47 |
| Api\Agent | 1481 | 496 | 623 | 286 | 20 | 9 | 47 |
| Api\OrgAccounts | 1475 | 496 | 617 | 286 | 20 | 9 | 47 |
| Api\ProductMaster | 1471 | 496 | 613 | 286 | 20 | 9 | 47 |
| Platform | 1457 | 493 | 602 | 286 | 20 | 9 | 47 |
| AI | 1415 | 486 | 569 | 286 | 18 | 9 | 47 |
| Payroll | 1356 | 457 | 556 | 272 | 17 | 9 | 45 |
| settings | 1329 | 455 | 556 | 247 | 17 | 9 | 45 |
| lms\curriculum | 1253 | 445 | 556 | 192 | 17 | 9 | 34 |
| lms\content_library | 1250 | 445 | 556 | 191 | 17 | 9 | 32 |
| lms\flashcard | 1238 | 445 | 556 | 179 | 17 | 9 | 32 |
| lms\teacher_resource | 1235 | 445 | 556 | 176 | 17 | 9 | 32 |
| lms\lessonplan | 1228 | 445 | 556 | 169 | 17 | 9 | 32 |
| lms\reports | 1225 | 445 | 556 | 168 | 17 | 9 | 30 |
| lms | 1222 | 443 | 556 | 170 | 17 | 9 | 27 |
| lms\leaderboard | 1208 | 443 | 556 | 155 | 17 | 9 | 28 |
| lms\counselling | 1202 | 443 | 556 | 149 | 17 | 9 | 28 |
| lms\pal | 1158 | 443 | 556 | 109 | 17 | 9 | 24 |
| lms\library | 1146 | 443 | 556 | 99 | 17 | 9 | 22 |
| front_desk\syllabus | 1108 | 443 | 556 | 67 | 17 | 9 | 16 |
| Api\Group | 1105 | 443 | 556 | 64 | 17 | 9 | 16 |
| Import | 1103 | 441 | 556 | 64 | 17 | 9 | 16 |
| custom_module | 1096 | 441 | 556 | 57 | 17 | 9 | 16 |
| school_setup | 1089 | 441 | 556 | 50 | 17 | 9 | 16 |
| leave | 1082 | 441 | 556 | 44 | 17 | 9 | 15 |
| leave\leave_summary_report | 1079 | 441 | 556 | 43 | 17 | 9 | 13 |
| leave\leave_report | 1077 | 441 | 556 | 41 | 17 | 9 | 13 |
| auth | 1030 | 441 | 556 | 3 | 17 | 9 | 4 |
| dashboards | 1028 | 439 | 556 | 3 | 17 | 9 | 4 |
| Api\Reports | 1021 | 439 | 555 | 0 | 17 | 9 | 1 |
| Api\Crm | 944 | 381 | 538 | 0 | 15 | 9 | 1 |
| Idms | 842 | 384 | 432 | 0 | 16 | 9 | 1 |
| Api\Gtm | 830 | 373 | 432 | 0 | 15 | 9 | 1 |
| Api\Portfolio | 777 | 323 | 429 | 0 | 15 | 9 | 1 |
| Api\Signals | 771 | 323 | 423 | 0 | 15 | 9 | 1 |
| Api\Readiness | 681 | 310 | 354 | 0 | 8 | 8 | 1 |
| Api\Org | 676 | 310 | 351 | 0 | 6 | 8 | 1 |
| Api\Notifications | 673 | 308 | 350 | 0 | 6 | 8 | 1 |
| Api\Agentic | 670 | 308 | 347 | 0 | 6 | 8 | 1 |
| Api\Offboarding | 645 | 308 | 322 | 0 | 6 | 8 | 1 |
| Api\Mobility | 635 | 308 | 312 | 0 | 6 | 8 | 1 |
| Api\Performance | 593 | 277 | 301 | 0 | 6 | 8 | 1 |
| user | 575 | 238 | 292 | 23 | 5 | 7 | 10 |
| HRTemplates | 546 | 235 | 299 | 0 | 5 | 7 | 0 |
| Api\signup_api | 537 | 234 | 291 | 0 | 5 | 7 | 0 |
| Api\Platform | 533 | 230 | 291 | 0 | 5 | 7 | 0 |
| Api\Auth | 531 | 230 | 289 | 0 | 5 | 7 | 0 |
| Api\Account | 510 | 221 | 280 | 0 | 3 | 6 | 0 |
| Api\TaskManagement | 497 | 211 | 278 | 0 | 2 | 6 | 0 |
| front_desk | 404 | 192 | 203 | 0 | 2 | 6 | 1 |
| Api\Gemini | 389 | 182 | 199 | 0 | 2 | 6 | 0 |
| talent\feedback | 385 | 182 | 195 | 0 | 2 | 6 | 0 |
| talent\interview_panel | 382 | 182 | 192 | 0 | 2 | 6 | 0 |
| build_with_AI | 367 | 176 | 183 | 0 | 2 | 6 | 0 |
| Documents | 322 | 170 | 143 | 0 | 2 | 7 | 0 |
| lms_course_enroll | 290 | 153 | 130 | 0 | 2 | 5 | 0 |
| Api\Onboarding | 277 | 164 | 106 | 0 | 2 | 5 | 0 |
| Api\Organization | 249 | 139 | 103 | 0 | 2 | 5 | 0 |
| lms\assignment | 210 | 131 | 63 | 7 | 2 | 5 | 2 |
| Api\Attendance | 192 | 127 | 58 | 0 | 2 | 5 | 0 |
| Api\Competency | 191 | 119 | 63 | 0 | 4 | 5 | 0 |
| Api\Leave | 180 | 121 | 52 | 0 | 2 | 5 | 0 |
| HRMS | 126 | 21 | 83 | 15 | 2 | 5 | 0 |
| Api | 93 | 23 | 66 | 0 | 3 | 1 | 0 |
| libraries | 81 | 8 | 41 | 22 | 2 | 5 | 3 |
| talent\TalentAcquisition | 39 | 1 | 31 | 0 | 2 | 5 | 0 |
| Api\Talent | 35 | 1 | 31 | 0 | 2 | 1 | 0 |
| talent | 29 | 1 | 28 | 0 | 0 | 0 | 0 |
| (root) | 15 | 1 | 5 | 3 | 2 | 1 | 3 |
| ai_generated_assessment | 10 | 1 | 6 | 0 | 2 | 1 | 0 |
