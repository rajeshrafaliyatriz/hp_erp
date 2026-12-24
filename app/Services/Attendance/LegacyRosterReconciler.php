<?php

namespace App\Services\Attendance;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The two-line hook the LEGACY writers of a person's week call (the Blade `user/add_user` form).
 *
 * Those controllers copy request keys straight into `tbluser` and their behaviour must not change (decision
 * D1 of the Shift / Attendance / Schedule contract), so they are not routed through RosterWriter::apply().
 * They take a snapshot before their own write and call after() once it is done; RosterWriter then records
 * what is there as history and provenance, and writes no `tbluser` column.
 *
 * Never throws: a failure here must not turn a saved person into an error page. It is logged, and the
 * next change through the one writer writes the baseline from the columns anyway.
 */
final class LegacyRosterReconciler
{
    /** The roster state before the legacy write, or null when this host has not run the merge migrations. */
    public static function snapshot(Request $request, int $userId): ?array
    {
        try {
            if (!ShiftSchema::ready() || ($tenant = self::tenant($request)) <= 0) {
                return null;
            }

            return app(RosterWriter::class)->snapshot($tenant, $userId);
        } catch (\Throwable $caught) {
            Log::warning('Could not read the roster before a legacy save', ['user_id' => $userId, 'error' => $caught->getMessage()]);

            return null;
        }
    }

    /** After the legacy write: record history and provenance from the columns that are there now. */
    public static function after(Request $request, int $userId, ?array $before, string $source = RosterProvenance::HR_DIRECTORY): void
    {
        try {
            if ($userId <= 0 || !ShiftSchema::ready() || ($tenant = self::tenant($request)) <= 0) {
                return;
            }

            $actor = $request->attributes->has('rp_actor') ? $request->attributes->get('rp_actor') : ($request->hasSession() ? $request->session()->get('user_id') : null);

            app(RosterWriter::class)->reconcileFromColumns($tenant, $userId, $source, $actor !== null ? (int) $actor : null, $before);
        } catch (\Throwable $caught) {
            Log::warning('Could not reconcile the roster after a legacy save', ['user_id' => $userId, 'error' => $caught->getMessage()]);
        }
    }

    /** The organisation the legacy controller wrote into: the same lookup its own writers use. */
    private static function tenant(Request $request): int
    {
        if ($request->attributes->has('rp_tenant')) {
            return (int) $request->attributes->get('rp_tenant');
        }

        // A request with no session (a token call that was never gated) simply has no tenant here: nothing is reconciled.
        return $request->hasSession() ? (int) $request->session()->get('sub_institute_id') : 0;
    }
}
