<?php

/**
 * Talent Management > General: the few change routes of `Api\Talent\*` that belong to no single section.
 *
 * Today that is the assessment invitation. It generates a test paper for the candidate (an AI call), mints a personal link, and e-mails the link to the candidate when the
 * organisation's mail gate allows it. It is DECLARED here, never executed by the oracle: a spec that ran it could e-mail a real address. The assessment blueprints of the same
 * controller are declared by Recruitment (`recruitment.blueprint_*`), and the staff-less candidate side (answering the test, accepting an offer) is invisible to the floor by design.
 */

$assessment = ['module' => 'talent', 'sub_module' => 'Candidate assessments', 'tier' => 'business', 'subject' => 'job_application'];

return [
    // The sentence says "invited", not "e-mailed": whether the mail went out depends on the organisation's mail gate and on the candidate-link setting, and the floor cannot see it.
    'talent.assessment_invited' => $assessment + ['label' => 'Candidate invited to an assessment', 'changes' => false, 'summary' => '{actor} invited {subject} to take an assessment'],
];
