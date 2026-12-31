<?php

namespace App\Domain\Gtm;

use Illuminate\Database\Eloquent\Model;

/** A 15-minute call booked from an Outreach e-mail (see docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md). Tenant-scoped (sub_institute_id): never query it without the caller's tenant. */
class GtmOutreachBooking extends Model
{
    use \App\Models\Concerns\SkipsGuardableColumnCheck;

    public const BOOKED = 'booked';

    public const CANCELLED = 'cancelled';

    protected $table = 'gtm_outreach_bookings';

    protected $guarded = ['id'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'confirmation_sent_at' => 'datetime', 'cancelled_at' => 'datetime'];
}
