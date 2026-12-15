# What the coverage floor adds (generated)

Generated `2026-12-15T08:00:27+00:00` by `au_floor_coverage.php` from `route-universe-dev.json` (the route table of the working tree, 1486 mutating routes). **Static estimate** (`inferred`): it applies the floor's own skip and read-only rules to each route and assumes every `api/*` route can carry a token; the real proof is `_evidence/oracle/au_oracle.php` on the running stack.

| What | Routes | Share |
| --- | --- | --- |
| mutating routes | 1486 | 100% |
| write an audit event of their own (recorded or delegated) | 498 | 33.5% |
| **covered by the floor** (a coarse "made a change in X: Y" line, no values) | 609 | 41.0% |
| not counted: a web page, not an `api/` route (covered only when the call carries a token parameter; a Blade page that signs in by session is NOT covered) | 287 | 19.3% |
| not covered: skipped on purpose (sign-in, password, search, export, preview and the like) | 20 | 1.3% |
| not covered: the action only reads (named like a read) | 25 | 1.7% |
| not reachable: the route names a controller method that does not exist | 47 | 3.2% |

Never covered by either: changes with no HTTP request (artisan, queue, scheduler), anonymous public forms (no token), and a refused request (the floor writes only successes).

## By module (controller namespace)

| module | mutating | own event | floor | web only | skipped | reads only | dead |
| --- | --- | --- | --- | --- | --- | --- | --- |
| (framework closure) | 1486 | 498 | 609 | 287 | 20 | 25 | 47 |
| Api\Outreach | 1485 | 498 | 609 | 286 | 20 | 25 | 47 |
| Api\Facts | 1483 | 496 | 609 | 286 | 20 | 25 | 47 |
| Api\Agent | 1481 | 496 | 607 | 286 | 20 | 25 | 47 |
| Api\OrgAccounts | 1475 | 496 | 601 | 286 | 20 | 25 | 47 |
| Api\ProductMaster | 1471 | 496 | 597 | 286 | 20 | 25 | 47 |
| Platform | 1457 | 493 | 586 | 286 | 20 | 25 | 47 |
| AI | 1415 | 486 | 557 | 286 | 18 | 21 | 47 |
| Payroll | 1356 | 457 | 546 | 272 | 17 | 19 | 45 |
| settings | 1329 | 455 | 546 | 247 | 17 | 19 | 45 |
| lms\curriculum | 1253 | 445 | 546 | 192 | 17 | 19 | 34 |
| lms\content_library | 1250 | 445 | 546 | 191 | 17 | 19 | 32 |
| lms\flashcard | 1238 | 445 | 546 | 179 | 17 | 19 | 32 |
| lms\teacher_resource | 1235 | 445 | 546 | 176 | 17 | 19 | 32 |
| lms\lessonplan | 1228 | 445 | 546 | 169 | 17 | 19 | 32 |
| lms\reports | 1225 | 445 | 546 | 168 | 17 | 19 | 30 |
| lms | 1222 | 443 | 546 | 170 | 17 | 19 | 27 |
| lms\leaderboard | 1208 | 443 | 546 | 155 | 17 | 19 | 28 |
| lms\counselling | 1202 | 443 | 546 | 149 | 17 | 19 | 28 |
| lms\pal | 1158 | 443 | 546 | 109 | 17 | 19 | 24 |
| lms\library | 1146 | 443 | 546 | 99 | 17 | 19 | 22 |
| front_desk\syllabus | 1108 | 443 | 546 | 67 | 17 | 19 | 16 |
| Api\Group | 1105 | 443 | 546 | 64 | 17 | 19 | 16 |
| Import | 1103 | 441 | 546 | 64 | 17 | 19 | 16 |
| custom_module | 1096 | 441 | 546 | 57 | 17 | 19 | 16 |
| school_setup | 1089 | 441 | 546 | 50 | 17 | 19 | 16 |
| leave | 1082 | 441 | 546 | 44 | 17 | 19 | 15 |
| leave\leave_summary_report | 1079 | 441 | 546 | 43 | 17 | 19 | 13 |
| leave\leave_report | 1077 | 441 | 546 | 41 | 17 | 19 | 13 |
| auth | 1030 | 441 | 546 | 3 | 17 | 19 | 4 |
| dashboards | 1028 | 439 | 546 | 3 | 17 | 19 | 4 |
| Api\Reports | 1021 | 439 | 545 | 0 | 17 | 19 | 1 |
| Api\Crm | 944 | 381 | 530 | 0 | 15 | 17 | 1 |
| Idms | 842 | 384 | 423 | 0 | 16 | 18 | 1 |
| Api\Gtm | 830 | 373 | 423 | 0 | 15 | 18 | 1 |
| Api\Portfolio | 777 | 323 | 421 | 0 | 15 | 17 | 1 |
| Api\Signals | 771 | 323 | 415 | 0 | 15 | 17 | 1 |
| Api\Readiness | 681 | 310 | 348 | 0 | 8 | 14 | 1 |
| Api\Org | 676 | 310 | 345 | 0 | 6 | 14 | 1 |
| Api\Notifications | 673 | 308 | 344 | 0 | 6 | 14 | 1 |
| Api\Agentic | 670 | 308 | 341 | 0 | 6 | 14 | 1 |
| Api\Offboarding | 645 | 308 | 316 | 0 | 6 | 14 | 1 |
| Api\Mobility | 635 | 308 | 306 | 0 | 6 | 14 | 1 |
| Api\Performance | 593 | 277 | 295 | 0 | 6 | 14 | 1 |
| user | 575 | 238 | 288 | 23 | 5 | 11 | 10 |
| HRTemplates | 546 | 235 | 294 | 0 | 5 | 12 | 0 |
| Api\signup_api | 537 | 234 | 287 | 0 | 5 | 11 | 0 |
| Api\Platform | 533 | 230 | 287 | 0 | 5 | 11 | 0 |
| Api\Auth | 531 | 230 | 285 | 0 | 5 | 11 | 0 |
| Api\Account | 510 | 221 | 276 | 0 | 3 | 10 | 0 |
| Api\TaskManagement | 497 | 211 | 274 | 0 | 2 | 10 | 0 |
| front_desk | 404 | 192 | 200 | 0 | 2 | 9 | 1 |
| Api\Gemini | 389 | 182 | 196 | 0 | 2 | 9 | 0 |
| talent\feedback | 385 | 182 | 192 | 0 | 2 | 9 | 0 |
| talent\interview_panel | 382 | 182 | 189 | 0 | 2 | 9 | 0 |
| build_with_AI | 367 | 176 | 180 | 0 | 2 | 9 | 0 |
| Documents | 322 | 170 | 140 | 0 | 2 | 10 | 0 |
| lms_course_enroll | 290 | 153 | 127 | 0 | 2 | 8 | 0 |
| Api\Onboarding | 277 | 164 | 103 | 0 | 2 | 8 | 0 |
| Api\Organization | 249 | 139 | 100 | 0 | 2 | 8 | 0 |
| lms\assignment | 210 | 131 | 63 | 7 | 2 | 5 | 2 |
| Api\Attendance | 192 | 127 | 58 | 0 | 2 | 5 | 0 |
| Api\Competency | 191 | 119 | 63 | 0 | 4 | 5 | 0 |
| Api\Leave | 180 | 121 | 52 | 0 | 2 | 5 | 0 |
| HRMS | 126 | 21 | 83 | 15 | 2 | 5 | 0 |
| Api | 93 | 23 | 65 | 0 | 3 | 2 | 0 |
| libraries | 81 | 8 | 41 | 22 | 2 | 5 | 3 |
| talent\TalentAcquisition | 39 | 1 | 31 | 0 | 2 | 5 | 0 |
| Api\Talent | 35 | 1 | 31 | 0 | 2 | 1 | 0 |
| talent | 29 | 1 | 28 | 0 | 0 | 0 | 0 |
| (root) | 15 | 1 | 4 | 3 | 2 | 2 | 3 |
| ai_generated_assessment | 10 | 1 | 6 | 0 | 2 | 1 | 0 |
