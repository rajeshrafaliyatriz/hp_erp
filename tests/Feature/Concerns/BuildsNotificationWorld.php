<?php

namespace Tests\Feature\Concerns;

use App\Services\Events\NotificationDispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The in-memory tables the PL5 sweeps and the REAL notification chain read and write (event store, delivery ledger, templates, terminology, inbox, people, the organisation setting
 * the e-mail gate reads). Used by PlanOverdueScanTest and CertificationExpiredScanTest; it builds nothing else.
 *
 * ONE SQLITE DIFFERENCE, handled in one place: NotificationDispatcher::ledger() writes `attempts => DB::raw('attempts + 1')` through updateOrInsert. On MariaDB that works for an insert
 * too (the column reads its default); sqlite refuses a column name inside VALUES. So `deliverEvents()` first puts the ledger row the dispatcher would otherwise create ('pending',
 * 0 attempts), which makes updateOrInsert take its UPDATE path. Nothing else about the dispatcher, the resolver, the composer or the sender is touched.
 */
trait BuildsNotificationWorld
{
    protected function buildNotificationTables(): void
    {
        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer', 96);
            $t->string('status', 20)->default('pending');
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unique(['event_id', 'consumer'], 'uq_delivery');
        });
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
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        // read by MailGate::allowedForTenant() once the global flag is off, and by UserPreferences::wantsEmail() once a tenant is allowed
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

        foreach ([['development_plan', 'Development Plan', 'Development Plans'], ['certification', 'Certification', 'Certifications'], ['assessment', 'Assessment', 'Assessments']] as [$key, $one, $many]) {
            DB::table('g2g_terminology')->insert(['sub_institute_id' => 0, 'term_key' => $key, 'locale' => 'en', 'singular' => $one, 'plural' => $many]);
        }
    }

    /** @param  array<string, mixed>  $template  a row from CredentialExpired::template() / PlanOverdue::template() */
    protected function seedTemplate(array $template): void
    {
        DB::table('g2g_notification_template')->insert($template + ['created_at' => now(), 'updated_at' => now()]);
    }

    protected function addPerson(int $id, int $tenant, string $first = 'Asha', string $last = 'Rao', int $status = 1, ?string $deletedAt = null): void
    {
        DB::table('tbluser')->insert([
            'id' => $id, 'sub_institute_id' => $tenant, 'first_name' => $first, 'last_name' => $last,
            'email' => strtolower($first) . $id . '@example.test', 'status' => $status, 'deleted_at' => $deletedAt,
        ]);
    }

    /** @return Collection<int, object> */
    protected function eventsOfType(string $type): Collection
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get();
    }

    /** @return list<string> */
    protected function eventKeys(string $type): array
    {
        $keys = $this->eventsOfType($type)->pluck('idempotency_key')->all();
        sort($keys);

        return $keys;
    }

    /** Deliver every recorded event of these types through the REAL dispatcher (resolver, composer, sender); returns how many were handed over. */
    protected function deliverEvents(array $types): int
    {
        $events = DB::table('g2g_event')->whereIn('type', $types)->orderBy('id')->get();

        foreach ($events as $event) {
            DB::table('g2g_event_delivery')->insert(['event_id' => $event->id, 'consumer' => NotificationDispatcher::CONSUMER, 'status' => 'pending', 'attempts' => 0]);
            app(NotificationDispatcher::class)->dispatch($event);
        }

        return $events->count();
    }

    /** @return Collection<int, object> */
    protected function inbox(?string $channel = null): Collection
    {
        return DB::table('g2g_notification')->when($channel !== null, fn ($q) => $q->where('channel', $channel))->orderBy('user_id')->orderBy('id')->get();
    }

    protected function ledgerStatus(int $eventId): ?string
    {
        return DB::table('g2g_event_delivery')->where('event_id', $eventId)->where('consumer', NotificationDispatcher::CONSUMER)->value('status');
    }
}
