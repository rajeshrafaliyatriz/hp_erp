<?php

namespace App\Models\talent;

use Illuminate\Database\Eloquent\Model;
use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use app\Http\Controllers\talent\candidate\candidateController;
use App\Http\Controllers\talent\feedback\feedbackController;



class talent_interviewschedules extends Model
{
    protected $table = 'talent_interview_schedules';
    protected $casts = [
        'interviewer_id' => 'array',
    ];
    protected $fillable = [
        'job_id',
        'applicant_id',
        'round_no',
        'interview_date',
        'time',
        'duration',
        'location',
        'interviewer_id',
        'status',
        'rating',
        'feedback',
        'additional_notes',
        'sub_institute_id',
        'created_by',
        'panel_id'
    ];

    /**
     * THE WRITE-THROUGH (Talent interviewer programme, wave 2, 26 Dec 2026): every save of a schedule (store, update and customUpdate all go through the model) brings the per-interview table
     * `talent_interview_interviewers` in step with the schedule's own `interviewer_id` list. The list stays the input; the table is derived from it (App\Services\Talent\InterviewRoster::sync).
     *
     * It must never fail the save: the schedule is the thing the person asked for, the index is what we keep about it, so anything that goes wrong is reported and swallowed. A host that has not
     * run the migration has no table and sync() does nothing. The two places that change a schedule without the model (cancel, and the feedback path that completes interviews) call sync() by hand.
     */
    protected static function booted(): void
    {
        static::saved(function (self $schedule): void {
            $roster = null;

            try {
                $roster = \App\Services\Talent\InterviewRoster::sync($schedule);
            } catch (\Throwable $e) {
                report($e);
            }

            // BEGIN wave 3, slice S6 (notices): the people this save put on the interview, took off it or left on a moved one are told, AFTER the response (the notice is queued and written when the
            // application terminates, so the audit floor still writes the line of this request). It never throws and never changes the save; it does nothing on a host without the roster table.
            \App\Services\Talent\InterviewNotices::afterSave($schedule, $roster);
            // END wave 3, slice S6

            // BEGIN wave 3, slice S5 (outside guests): an interview that was MOVED (its day, time or length changed) gives every guest whose access is not switched off the new end plus three days.
            // Only ever longer, never fails the save (extendFor never throws), and does nothing on a host without the guest columns.
            try {
                if (! $schedule->wasRecentlyCreated && $schedule->wasChanged(['interview_date', 'time', 'duration'])) {
                    app(\App\Services\Talent\InterviewGuestLinks::class)->extendFor($schedule);
                }
            } catch (\Throwable $e) {
                report($e);
            }
            // END wave 3, slice S5
        });
    }

    public function jobPosting()
    {
        return $this->belongsTo(talent_jobposting::class, 'job_id');
    }

    public function panel()
    {
        return $this->belongsTo(\App\Models\talent\interview_panel\TalentInterviewPanel::class, 'panel_id');
    }
}