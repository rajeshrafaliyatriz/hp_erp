<?php

/**
 * Talent Management > General: the few change routes of `Api\Talent\*` that belong to no single section.
 *
 * Today that is the assessment invitation and the round-wise tests (wave 2 of the interviewer programme, 26 Dec 2026). The invitation generates a test paper for the candidate (an AI call), mints a
 * personal link, and e-mails the link to the candidate when the organisation's mail gate allows it. It is DECLARED here, never executed by the oracle: a spec that ran it could e-mail a real
 * address. The assessment blueprints of the same controller are declared by Recruitment (`recruitment.blueprint_*`), and the staff-less candidate side (answering the test, accepting an offer) is
 * invisible to the floor by design.
 *
 * The tests of a job role's plan (Test 1 of N, Test 2 of N) and their papers have their own honest verbs below. A paper holds the answer key and a test holds the candidates' bar: neither is ever
 * written into the log, only THAT it was saved, published, copied, paused or put in a new order.
 */

$assessment = ['module' => 'talent', 'sub_module' => 'Candidate assessments', 'tier' => 'business', 'subject' => 'job_application'];
$test = ['module' => 'talent', 'sub_module' => 'Candidate assessments', 'tier' => 'business', 'subject' => 'assessment_blueprint'];

return [
    // The sentence says "invited", not "e-mailed": whether the mail went out depends on the organisation's mail gate and on the candidate-link setting, and the floor cannot see it.
    'talent.assessment_invited' => $assessment + ['label' => 'Candidate invited to an assessment', 'changes' => false, 'summary' => '{actor} invited {subject} to take an assessment'],

    // ---- the plan of tests of a job role (wave 2, 26 Dec 2026) ---------------------------------------------------------------------------------------------------------------------
    // An edit to a test (its name, its pass mark in percent, its weight, the switch that moves a clear pass on by itself, the days its link works). The controller writes this line itself, so the
    // floor does not call an edit "created". A sitting that already exists keeps the pass mark it was frozen with: this changes what the NEXT candidate is held to.
    'talent.test_changed' => $test + ['label' => 'Assessment test changed', 'summary' => '{actor} changed the assessment test {subject}', 'fields' => [
        'title' => ['label' => 'Title'],
        'kind' => ['label' => 'Type', 'type' => 'status', 'map' => ['simple' => 'Simple', 'competency' => 'Competency']],
        'pass_percent' => ['label' => 'Pass mark (%)', 'type' => 'number'],
        'weight' => ['label' => 'Weight', 'type' => 'number'],
        'auto_advance' => ['label' => 'Move on automatically', 'type' => 'bool'],
        'valid_days' => ['label' => 'Link valid for (days)', 'type' => 'number'],
        'question_count' => ['label' => 'Questions', 'type' => 'number'],
        'total_marks' => ['label' => 'Total marks', 'type' => 'number'],
        'time_limit_minutes' => ['label' => 'Time limit (minutes)', 'type' => 'number'],
        'is_active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    // Paused (nobody new is sent it) or resumed. Also what removing a test that candidates were sent does: it is paused, never removed.
    'talent.test_paused' => $test + ['label' => 'Assessment test paused or resumed', 'summary' => '{actor} paused or resumed the assessment test {subject}', 'fields' => [
        'is_active' => ['label' => 'Active', 'type' => 'bool'],
    ]],
    'talent.test_paper_saved' => $test + ['label' => 'Test paper saved', 'changes' => false, 'summary' => '{actor} saved the paper of the assessment test {subject}'],
    'talent.test_paper_published' => $test + ['label' => 'Test paper published', 'changes' => false, 'summary' => '{actor} published the paper of the assessment test {subject}: every candidate of the test now sits it'],
    'talent.plan_copied' => $test + ['label' => 'Test plan copied', 'changes' => false, 'summary' => '{actor} copied the plan of tests of {subject} to another job role, with its papers'],
    'talent.plan_reordered' => $test + ['label' => 'Test plan reordered', 'changes' => false, 'summary' => '{actor} put the tests of a job role in a new order'],
    // Written by the controller: the id in the route is a sitting, which has no name; the line carries the candidate's name, which test it was, and passed / not passed / waiting for marks.
    'talent.assessment_re_evaluated' => $assessment + ['label' => 'Test result decided again', 'changes' => false, 'summary' => '{actor} decided the test result of {subject} again ({with:test|a test}: {with:result|no result})'],
];
