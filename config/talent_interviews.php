<?php

/**
 * Talent > interviews: the rules of the interviewer programme that an organisation may one day want to change (26 Dec 2026, slice S4; plan, "Policy").
 *
 * NOBODY READS THIS FILE DIRECTLY: every reader asks App\Services\Talent\InterviewPolicy, which checks and clamps what is written here. Since 28 Dec 2026 (slice S8a) an organisation can set its own
 * in Master Setup > Interview rules (`talent.interview_rules`); what is written HERE is what an organisation gets until it saves rules of its own (and what every call without an organisation gets),
 * so changing a number below changes nothing for an organisation that has saved. `default_duration_minutes`, `legacy_grace_days` and `assessment_detail` are installation-wide and are not offered there.
 */
return [
    /*
     * Who sees the OTHER interviewers' scorecards of an interview, for a person on the panel (HR, administrator and recruiter always see them).
     *   after_own  the person sees them only once their OWN scorecard is submitted (the default: peeking makes people copy each other's rating)
     *   never      a person on the panel never sees them
     *   always     a person on the panel sees them at any time
     */
    'scorecard_visibility' => env('TALENT_SCORECARD_VISIBILITY', 'after_own'),

    /* How long after submitting a scorecard its author may still change it. After that it is locked and only HR can send it back. */
    'edit_window_hours' => 24,

    /* "Overdue": the interview ended more than this many hours ago and the scorecard is still not in. */
    'overdue_after_hours' => 24,

    /* How many days a guest's access to an interview lasts after the interview ends (it is never shortened when the interview is moved). */
    'guest_access_days' => 3,

    /* How long an interview with no stated length is taken to last, in minutes (it ends this long after it starts). */
    'default_duration_minutes' => 60,

    /*
     * The hand-run backfill of the people on interviews that were scheduled before this table existed (php artisan talent:interviewers-backfill): an interview that ended MORE than this many
     * days ago is "waived" (the note says "before scorecards were tracked"), a later one stays active so its scorecard is still asked for.
     */
    'legacy_grace_days' => 1,

    /* How much of the candidate's test an interviewer sees: 'band' (a word and the gaps) is the only value today. */
    'assessment_detail' => 'band',

    /* Reminders (slice S6 reads these; nothing here sends anything). */
    'reminders' => [
        'first_after_minutes' => 60,
        'repeat_every_hours' => 24,
        'max' => 7,
        'window_start' => '08:00',
        'window_end' => '20:00',
        /* HR's "Remind" button: at most one reminder to the same person in this many hours (slice S6, wave 3). */
        'manual_nudge_hours' => 6,
    ],
];
