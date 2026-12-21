<?php

/**
 * Talent Management > General: the change routes of `Api\Talent\*` that are not Recruitment's (see Floor/RouteDeclarations.php). Types: `../Catalogue/TalentGeneral.php`.
 * No controller is edited. DECLARED ONLY: the invitation can e-mail a candidate and call an AI model, so no oracle spec runs it.
 */

return [
    'POST api/talent/applications/{id}/assessment/invite' => [
        'type' => 'talent.assessment_invited', 'table' => 'talent_job_applications', 'tenant' => 'sub_institute_id', 'label' => ['first_name', 'last_name'],
    ],
];
