<?php

/*
 * Talent: how long a candidate's personal data is kept, and whether new resume files are private (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026).
 *
 * This is NOT legal advice. Each value is a TOOL with a plain default that the owner can change; nothing here runs by itself. The three commands that read these values
 * (`talent:resumes-private`, `talent:candidate-erase`, `talent:candidate-retention`) are HAND-RUN: dry-run is their default, `--apply` is needed to write, `--tenant=<id>` is required
 * (never "all"), and none of them is scheduled.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | New resume files are PRIVATE
    |--------------------------------------------------------------------------
    |
    | FALSE by default, on purpose: today every resume is stored public-read (`public/hp_resume/<name>`), and HR's old screens, the interviewer's signed link and the hire's copy into the
    | document library all work on that. When this is TRUE, a resume uploaded from now on is stored private; HR opens it through the signed link
    | (`GET api/talent/applications/{id}/resume-link`), an interviewer through the brief's, and the copy made when a candidate is hired reads it with the server's own credentials.
    |
    | It changes NEW uploads only. The files already stored stay as they are until somebody runs `php artisan talent:resumes-private --tenant=<id> --apply`, which is the owner's separate
    | decision. Set TALENT_RESUMES_PRIVATE=true in the environment to switch it on.
    */
    'resumes_private' => filter_var(env('TALENT_RESUMES_PRIVATE', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Retention: months after the job posting closed
    |--------------------------------------------------------------------------
    |
    | `php artisan talent:candidate-retention` lists (and, with --apply, erases) the applications of a posting that has been CLOSED for more than this many months. A candidate who said yes
    | to being kept (`talent_candidates.consent_to_retain`) is never listed. `--months=` overrides it for one run.
    */
    'retention_months' => (int) env('TALENT_RETENTION_MONTHS', 12),

    /*
    |--------------------------------------------------------------------------
    | Erasure on request: the promise, in days
    |--------------------------------------------------------------------------
    |
    | The number of days HR tells a candidate their data will be erased within, after they ask. Nothing enforces it: `php artisan talent:candidate-erase` is run by a person, and this number is
    | only what the command reminds the person of when it finishes.
    */
    'erase_within_days' => (int) env('TALENT_ERASE_WITHIN_DAYS', 90),
];
