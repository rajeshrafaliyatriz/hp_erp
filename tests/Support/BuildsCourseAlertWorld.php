<?php

namespace Tests\Support;

use App\Services\Lms\CourseAlerts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory world of the Scenario B alerts (Track EV-B, 7 Dec 2026): everything BuildsEvidenceWorld builds (courses, lessons, enrolments in their migrated shape, papers, the event
 * store, the people and their tokens) plus the alert table of the draft migration 091800, the two administrators and the tables the REAL notification chain writes (templates, inbox).
 *
 * Organisations ET (7701) and EO (7702) are the sentinels of BuildsEvidenceWorld. People: 63 and 64 learners of ET, 900 learner of EO (from buildLmsIdentity); 28 = administrator of ET, 29 =
 * an HR manager of ET, 901 = administrator of EO, 30 = an employee of ET who is NOT staff. Real Sanctum tokens through lmsToken().
 */
trait BuildsCourseAlertWorld
{
    use BuildsEvidenceWorld;

    protected function buildAlertWorld(bool $withAlertTable = true, bool $withTemplates = true): void
    {
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
        $this->buildLmsIdentity();

        if ($withAlertTable) {
            Schema::create('lms_course_alerts', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('course_id');
                $t->string('kind', 24)->default('missing_assessment');
                $t->string('reason', 24);
                $t->string('status', 12)->default('open');
                $t->unsignedInteger('affected_count')->default(0);
                $t->unsignedInteger('times_seen')->default(1);
                $t->unsignedInteger('raise_count')->default(1);
                $t->dateTime('first_raised_at');
                $t->dateTime('last_seen_at');
                $t->dateTime('resolved_at')->nullable();
                $t->unsignedBigInteger('resolved_by')->nullable();
                $t->unsignedBigInteger('paper_id')->nullable();
                $t->string('dismissed_reason', 191)->nullable();
                $t->dateTime('dismissed_at')->nullable();
                $t->unsignedBigInteger('reviewer_id')->nullable();
                $t->timestamps();
                $t->timestamp('deleted_at')->nullable();
                $t->unique(['sub_institute_id', 'course_id', 'kind'], 'uq_lca');
            });
        }

        // the notification chain
        Schema::create('g2g_notification_template', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event_type', 'channel', 'locale'], 'g2g_tpl_unique');
        });
        Schema::create('g2g_terminology', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->default(0);
            $t->string('term_key', 64);
            $t->string('locale', 10)->default('en');
            $t->string('singular', 191);
            $t->string('plural', 191);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('g2g_notification', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_url', 255)->nullable();
            $t->string('recipient_reason', 64);
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['event_id', 'user_id', 'channel'], 'g2g_notif_once');
        });
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->boolean('outbound_email_enabled')->default(false);
        });
        Schema::create('user_preferences', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->string('pref_value')->nullable();
        });

        if ($withTemplates) {
            foreach (CourseAlerts::templates() as $row) {
                DB::table('g2g_notification_template')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
            }
        }

        // staff: an administrator and an HR manager of ET, an administrator of EO, one more employee
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 702, 'sub_institute_id' => self::ET, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => 703, 'sub_institute_id' => self::ET, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            ['id' => 704, 'sub_institute_id' => self::EO, 'name' => 'Administrator', 'role_key' => 'administrator'],
        ]);
        foreach ([[28, self::ET, 702], [29, self::ET, 703], [901, self::EO, 704], [30, self::ET, 701]] as [$id, $tenant, $profile]) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => 'u' . $id, 'first_name' => 'User', 'last_name' => (string) $id, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile]);
        }
    }

    /** The alert row of a course, or null. */
    protected function alertOf(int $course, int $tenant = self::ET): ?object
    {
        return DB::table('lms_course_alerts')->where('sub_institute_id', $tenant)->where('course_id', $course)->where('kind', CourseAlerts::KIND)->first();
    }

    /** @return list<string> the idempotency keys of every event of a type, sorted */
    protected function keysOf(string $type): array
    {
        $keys = DB::table('g2g_event')->where('type', $type)->pluck('idempotency_key')->all();
        sort($keys);

        return $keys;
    }

    /** Deliver the events of these types through the REAL dispatcher (recipient resolver, composer, sender). */
    protected function deliverTypes(array $types): int
    {
        $events = DB::table('g2g_event')->whereIn('type', $types)->orderBy('id')->get()
            ->filter(fn ($e) => ! DB::table('g2g_event_delivery')->where('event_id', $e->id)->exists());   // an event is delivered once
        foreach ($events as $event) {
            // sqlite refuses a column name inside VALUES, which the dispatcher's ledger writes for a new row; put the row it would otherwise create (BuildsNotificationWorld does the same)
            DB::table('g2g_event_delivery')->insert(['event_id' => $event->id, 'consumer' => \App\Services\Events\NotificationDispatcher::CONSUMER, 'status' => 'pending', 'attempts' => 0]);
            app(\App\Services\Events\NotificationDispatcher::class)->dispatch($event);
        }

        return $events->count();
    }
}
