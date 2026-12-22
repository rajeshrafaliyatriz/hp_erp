<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A CREDENTIAL WHOSE VALID-UNTIL DATE HAS PASSED TELLS ITS HOLDER, ONCE (PL5; owner decisions DEC15 = A "minimal notifications", DEC17 = "I do not know" whether the scheduler runs).
 *
 * `certifications:scan-expiry` already warned at 90 / 60 / 30 days and corrected the `status` column, but nothing was said once the date had passed: the owner measured 161 lapsed
 * credentials with an active holder, HR has not rejected, on dev and live alike (`02-REVIEW-23-POINTS.md` #22 "no certification.expired event"). The same command now records ONE
 * `certification.expired` event per credential per valid-until date; the existing notification dispatcher turns it into an inbox row for the holder.
 *
 * WHO AND WHAT (one place, so the sweep, the dispatcher and the tests cannot disagree):
 *  - a credential with NO valid-until date never expires and is never touched;
 *  - one that HR revoked (`status` = revoked) or rejected (`verification_status` = rejected) is not "expired": it was withdrawn or never accepted, and telling the holder it lapsed would
 *    be untrue;
 *  - the holder must be an active person of the same organisation (`tbluser.status` = 1, not soft-deleted): a person who left cannot read an inbox, and the event store is append-only.
 *    (The older `certification.expiring` sweep does not make this check; it is left exactly as it was.)
 *
 * ONE EVENT PER CREDENTIAL PER VALID-UNTIL DATE: the key carries the date. A credential renewed in place (HR moves the date forward) and lapsing again later is a NEW fact and a new
 * event; a key naming only the credential would silently lose it. A re-run changes nothing.
 *
 * THE WORDS live here as constants and the draft migration seeds them (see PlanOverdue for why). In-app only; no e-mail template exists for this event, so the e-mail channel has nothing to
 * send even when somebody turns it on. `action_path` is NULL (no static route reaches My Certifications; 2026_08_11_000300_correct_notification_action_paths).
 *
 * Pure rules (strings in, string-or-array out); only `sweepReady()` and `templateReady()` touch the database.
 */
final class CredentialExpired
{
    public const EVENT = 'certification.expired';

    public const TABLE = 's_competency_certifications';

    public const REASON_HOLDER = 'certification_holder';

    public const SUBJECT = 'Your {term:certification} expired on {payload.expiry_label}';

    public const BODY = "{payload.certification_name} expired on {payload.expiry_label}.\n\nIf it still applies to your work, renew it. If you have already renewed it, add the new credential on My Certifications so your record is up to date.";

    public const ACTION_PATH = null;

    /** Every key the template reads: the emitter must write each one (a test pins this). */
    public const PAYLOAD_KEYS = ['certification_name', 'expiry_label'];

    /** The `g2g_notification_template` row the draft migration seeds. */
    public static function template(): array
    {
        return [
            'event_type'  => self::EVENT,
            'channel'     => 'inapp',
            'locale'      => 'en',
            'subject'     => self::SUBJECT,
            'body'        => self::BODY,
            'action_path' => self::ACTION_PATH,
            'is_active'   => 1,
        ];
    }

    /** The expired rule. A date is `Y-m-d` (a longer timestamp is cut to its date); today is not expired, the day after is. */
    public static function isExpired(?string $expiryDate, ?string $status, ?string $verificationStatus, string $today): bool
    {
        $expiry = PlanOverdue::date($expiryDate);
        if ($expiry === null || strtolower(trim((string) $status)) === 'revoked' || strtolower(trim((string) $verificationStatus)) === 'rejected') {
            return false;
        }

        return $expiry < PlanOverdue::date($today);
    }

    /** The idempotency key: one event per credential per valid-until date. */
    public static function key(int $tenant, int $certificationId, string $expiryDate): string
    {
        return self::EVENT . ':' . $tenant . ':' . $certificationId . ':' . (PlanOverdue::date($expiryDate) ?? $expiryDate);
    }

    /** Whole days since the date passed (the day after the valid-until date is 1). */
    public static function daysSince(string $expiryDate, string $today): int
    {
        return PlanOverdue::daysOverdue($expiryDate, $today);
    }

    /** The plain sentence the holder reads; the dry run prints it, the template says the same thing. */
    public static function sentence(string $name, string $expiryDate): string
    {
        return $name . ' expired on ' . PlanOverdue::label($expiryDate) . '.';
    }

    /**
     * The event payload: facts only.
     *
     * @return array<string, mixed>
     */
    public static function payload(int $certificationId, int $holderId, ?int $competencyId, string $name, string $expiryDate, string $today): array
    {
        return [
            'certification_id'   => $certificationId,
            'user_id'            => $holderId,
            'competency_id'      => $competencyId !== null && $competencyId > 0 ? $competencyId : null,
            'certification_name' => $name,
            'expiry_date'        => PlanOverdue::date($expiryDate) ?? $expiryDate,
            'expiry_label'       => PlanOverdue::label($expiryDate),
            'days_since_expiry'  => self::daysSince($expiryDate, $today),
        ];
    }

    /**
     * Does the database hold what the expired sweep reads? `verification_status` on the register and the person table (`status`, `deleted_at`). A table made before the register
     * had its verification column is left alone rather than failing the older sweep that shares the command. Asked through information_schema on MySQL / MariaDB
     * (Schema::hasTable() / hasColumn() have thrown on live's 10.1). Never throws.
     */
    public static function sweepReady(): bool
    {
        return self::columnsExist(self::TABLE, ['id', 'sub_institute_id', 'user_id', 'name', 'status', 'verification_status', 'expiry_date', 'competency_id', 'deleted_at'])
            && self::columnsExist('tbluser', ['id', 'sub_institute_id', 'status', 'deleted_at']);
    }

    /**
     * Is there an active in-app template for this event? Emitting before it exists would let the dispatcher mark the event done with nothing sent, and the unique key then stops it
     * ever being emitted again, so the sweep refuses to emit until the draft migration has run. Never throws.
     */
    public static function templateReady(): bool
    {
        try {
            return DB::table('g2g_notification_template')
                ->where('event_type', self::EVENT)
                ->where('channel', 'inapp')
                ->where('locale', 'en')
                ->where('is_active', true)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param  array<int, string>  $columns */
    private static function columnsExist(string $table, array $columns): bool
    {
        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count($columns), '?'));
                $row = DB::selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ({$marks})",
                    [$table, ...$columns]
                );

                return (int) ($row->c ?? 0) === count($columns);
            }

            return Schema::hasColumns($table, $columns);
        } catch (\Throwable) {
            return false;
        }
    }
}
