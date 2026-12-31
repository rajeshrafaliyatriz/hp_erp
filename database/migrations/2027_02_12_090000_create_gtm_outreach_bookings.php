<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outreach "Book a call" (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md): the 15-minute calls people book from the button of an Outreach e-mail, on the organisation's one common
 * Outreach calendar. One new table, nothing existing is altered.
 *
 * ONE CALL PER SLOT AND ONE CALL PER PERSON are enforced by the database, not by code that could race: `active_slot` holds the start ('Y-m-d H:i', application time zone) while the call is booked
 * and is NULL once it is cancelled, `active_contact` holds the person's id while booked and NULL afterwards, and each has a UNIQUE index with the organisation. Several NULLs are allowed in a unique
 * index, so a cancelled call frees its slot and its person at once; this also works on live MariaDB 10.1, which has no partial indexes. No foreign keys (loose pointers, as the other GTM tables).
 *
 * Times are stored in the application time zone (UTC) like every calendar row; `timezone` is the organisation's zone at the moment of booking, for display.
 *
 * RUN ONE FILE AT A TIME, dev first: php artisan migrate --force --path=database/migrations/2027_02_12_090000_create_gtm_outreach_bookings.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gtm_outreach_bookings')) {
            return;
        }
        Schema::create('gtm_outreach_bookings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('contact_id');
            $t->unsignedBigInteger('account_id')->nullable();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->unsignedSmallInteger('minutes')->default(15);
            $t->string('timezone', 64);
            // booked | cancelled
            $t->string('status', 12)->default('booked');
            $t->string('active_slot', 20)->nullable();
            $t->unsignedBigInteger('active_contact')->nullable();
            // What the person was called when they booked: the calendar stays readable if the contact is edited or deleted later.
            $t->string('contact_name', 191);
            $t->string('contact_email', 191)->nullable();
            $t->string('company_name', 191)->nullable();
            $t->string('note', 500)->nullable();
            // sent | skipped | failed (NULL: not tried yet)
            $t->string('confirmation_status', 12)->nullable();
            $t->string('confirmation_note', 300)->nullable();
            $t->timestamp('confirmation_sent_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            // contact | staff
            $t->string('cancelled_by', 12)->nullable();
            $t->string('cancel_reason', 200)->nullable();
            $t->timestamps();

            $t->unique(['sub_institute_id', 'active_slot'], 'gtm_book_slot_uq');
            $t->unique(['sub_institute_id', 'active_contact'], 'gtm_book_contact_uq');
            $t->index(['sub_institute_id', 'starts_at'], 'gtm_book_start_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gtm_outreach_bookings');
    }
};
