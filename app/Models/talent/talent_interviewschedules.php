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
            try {
                \App\Services\Talent\InterviewRoster::sync($schedule);
            } catch (\Throwable $e) {
                report($e);
            }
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