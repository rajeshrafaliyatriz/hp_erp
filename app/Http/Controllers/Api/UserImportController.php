<?php

namespace App\Http\Controllers\Api;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;


class UserImportController extends Controller
{
    /**
     * Columns a CSV must never be able to set.
     *
     * This endpoint intersected the CSV header with the full tbluser column
     * list, so an uploaded file could write sub_institute_id (creating users
     * inside another institute), is_admin and portal_user (self-elevation),
     * status, or plain_password. None of those belong to the uploader.
     */
    private const FORBIDDEN_IMPORT_COLUMNS = [
        'id', 'sub_institute_id', 'client_id', 'is_admin', 'portal_user',
        'plain_password', 'otp', 'remember_token', 'fcm_token',
        'user_profile_id', 'created_by', 'updated_by', 'deleted_by', 'deleted_at',
        // The center is set only through EmployeeDirectoryController (EmployeeCenterRules); a file may not choose it.
        'location_id',
    ];

    public function importUsers(Request $request)
    {
        /*
         * This endpoint previously had no authentication of any kind: an
         * anonymous POST could insert users into any institute. A token is now
         * required, and the tenant is taken from that token rather than from
         * the request, so a caller cannot name someone else's institute.
         */
        $token = $request->input('token') ?: $request->bearerToken();
        $accessToken = $token ? \App\Support\PersonalAccessTokenResolver::findToken($token) : null;

        if (!$accessToken) {
            return response()->json([
                'status' => false,
                'message' => 'Authentication is required to import users.',
            ], 401);
        }

        $subInstituteId = optional($accessToken->tokenable)->sub_institute_id;

        if (!$subInstituteId) {
            return response()->json([
                'status' => false,
                'message' => 'Your account is not linked to an institute.',
            ], 403);
        }

        // RP-018 (Roles and Permissions review, 14 Dec 2026): importing people is managing people. The tenant came from the token but nothing asked what the caller IS, so any
        // employee could bulk-create accounts. Administrators and HR, as for every other write on people (`profile:admin,hr`); decided here, after the caller is authenticated,
        // so the answer a bad token gets is exactly what it was.
        if (! \App\Support\RoleKey::satisfies(\App\Support\RoleKey::forUser($accessToken->tokenable), ['admin', 'hr'])) {
            return response()->json([
                'status' => false,
                'message' => 'Only an administrator or HR can import people.',
            ], 403);
        }

        // ❌ Check file
        if (!$request->hasFile('file')) {
            return response()->json([
                'status' => false,
                'message' => 'Please upload CSV file'
            ]);
        }

        $file = fopen($request->file('file')->getRealPath(), 'r');

        // ✅ Read header
        $header = fgetcsv($file);

        if (!$header) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid CSV file'
            ]);
        }

        // ✅ Get DB columns
        $tableColumns = DB::getSchemaBuilder()->getColumnListing('tbluser');

        $data = [];
        $total = 0;
        $skipped = 0;

        // Shift / Attendance / Schedule merge: a file that carries a roster column or a shift writes people's weeks here, outside RosterWriter, so each
        // person it creates is reconciled afterwards (history + provenance; no column is written). The highest id before the insert marks "the new ones".
        $writesRoster = array_intersect($header, array_merge(\App\Services\Attendance\ShiftWeek::columnNames(), ['shift_id'])) !== [];
        $maxIdBefore = $writesRoster ? (int) DB::table('tbluser')->where('sub_institute_id', $subInstituteId)->max('id') : 0;

        while (($row = fgetcsv($file)) !== false) {

            // AU-018 (15 Dec 2026): on PHP 8 array_combine() THROWS when a row has a different number of cells than the header (a ragged CSV line), which made the whole
            // import a 500 and left the "skipped" count at 0 forever. Such a line is now skipped and counted, as the next test always meant to.
            $rowData = count($row) === count($header) ? array_combine($header, $row) : false;

            if (!$rowData) {
                $skipped++;
                continue;
            }

            // 🔥 FIX: \N and empty → NULL
            $rowData = array_map(function ($value) {
                return ($value === '\N' || $value === '') ? null : $value;
            }, $rowData);

            // 🔥 Only matching DB columns, minus the ones a file may not set.
            $filteredData = array_diff_key(
                array_intersect_key($rowData, array_flip($tableColumns)),
                array_flip(self::FORBIDDEN_IMPORT_COLUMNS)
            );

            // The tenant comes from the caller's token, never the file.
            $filteredData['sub_institute_id'] = $subInstituteId;

            // 🔐 Password hash
            if (isset($filteredData['password']) && !empty($filteredData['password'])) {
                $filteredData['password'] = Hash::make($filteredData['password']);
            }

            // ⏱ timestamps (if exist in table)
            if (in_array('created_at', $tableColumns)) {
                $filteredData['created_at'] = now();
            }

            if (in_array('updated_at', $tableColumns)) {
                $filteredData['updated_at'] = now();
            }

            $data[] = $filteredData;
            $total++;
        }

        fclose($file);

        // Audit Log: ONE event for the whole file (counts and the file name, never a row). The inserts and the event are one transaction, so a file that fails halfway
        // leaves no people and no event of a successful import (before this, the chunks already written stayed). This endpoint only ever creates people: `updated` is 0.
        $auditFile = mb_substr((string) $request->file('file')->getClientOriginalName(), 0, 120);

        try {
            DB::transaction(function () use ($data, $total, $skipped, $subInstituteId, $accessToken, $auditFile) {
                foreach (array_chunk($data, 500) as $chunk) {
                    DB::table('tbluser')->insert($chunk);
                }

                $lastId = $total > 0 ? (int) DB::table('tbluser')->where('sub_institute_id', $subInstituteId)->max('id') : 0;

                // The key is the highest person id after the import: every import creates people with higher ids, so two real imports never share one.
                $event = Audit::event('import.users_imported')->tenant((int) $subInstituteId)->actor((int) $accessToken->tokenable->id)->subject('organisation', (int) $subInstituteId)
                    ->with(['file' => $auditFile, 'created' => $total, 'updated' => 0, 'skipped' => $skipped, 'failed' => 0]);

                if ($lastId > 0) {
                    $event->idempotency('import.users_imported:' . $subInstituteId . ':' . $lastId);
                }

                $event->write();
            });
        } catch (\Throwable $e) {
            // Rolled back: nothing was imported. Said in the log (after the rollback, so the row survives), then the error goes on as it did before.
            Audit::event('import.users_imported')->tenant((int) $subInstituteId)->actor((int) $accessToken->tokenable->id)->subject('organisation', (int) $subInstituteId)
                ->with(['file' => $auditFile, 'created' => 0, 'updated' => 0, 'skipped' => $skipped, 'failed' => $total])
                ->failed('The import was rolled back: nothing was created')
                ->write();

            throw $e;
        }

        if ($writesRoster && $total > 0 && \App\Services\Attendance\ShiftSchema::ready()) {
            try {
                $writer = app(\App\Services\Attendance\RosterWriter::class);
                $newIds = DB::table('tbluser')->where('sub_institute_id', $subInstituteId)->where('id', '>', $maxIdBefore)->pluck('id');

                foreach ($newIds as $newId) {
                    $writer->reconcileFromColumns((int) $subInstituteId, (int) $newId, \App\Services\Attendance\RosterProvenance::IMPORT, (int) $accessToken->tokenable->id);
                }
            } catch (\Throwable $caught) {
                // The people are imported; only their history row is missing, and the next change through the writer records the baseline from the columns.
                \Illuminate\Support\Facades\Log::warning('Could not reconcile the roster of imported people', ['error' => $caught->getMessage()]);
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'CSV imported successfully',
            'total_records' => $total
        ]);
    }
}
