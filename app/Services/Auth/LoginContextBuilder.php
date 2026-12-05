<?php

namespace App\Services\Auth;

use App\Models\auth\tbluserModel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The organisation / academic-year / profile half of a sign-in, moved out of authController::index UNCHANGED so the group "enter a branch" switch can build the
 * very same context for a delegate user. Quirks are kept on purpose and are pinned by tests/Feature/LoginResponseCharacterizationTest (golden files in
 * tests/Feature/Golden/login/); a deliberate change to one of them must re-record the golden file in the same commit.
 *
 * What it does, in the order the original did it:
 *   1. writes `client_id`, `is_admin`, `user_id`, `user_profile_id`, `user_profile_name` to the web session (the first two hold MODEL OBJECTS, not ids — as before);
 *   2. builds `sessionData` from the user's organisation, year row and profile;
 *   3. administrators (`is_admin` 1 or 2) take the "multi-institute" branch: the term window is read from the FIRST school of the user's client, falling back to
 *      the user's own organisation when the client has no school; their academicTerms / academicYears stay EMPTY; everybody else gets both populated;
 *   4. if no academic term covers today the context is "expired" and the caller refuses the sign-in (the session writes made so far STAY — see the test);
 *   5. otherwise `sessionData` is put into the web session.
 *
 * The `is_admin == 2` branches use hard-coded client and school ids from an older deployment. They are retained verbatim; no such user exists on dev or on live
 * (measured 2026-11-30: is_admin is only 0 or 1 on both), so they are dead in practice, and removing them is a separate decision.
 *
 * Two lookups the original made and never used (the client's short code/logo and the institutes list) are not carried over; they influenced nothing.
 */
final class LoginContextBuilder
{
    public function forUser(tbluserModel $user, Session $session): LoginContext
    {
        $user->loadMissing(['organization', 'client', 'yearData', 'userProfile']);

        // Get organization details through the relationship
        $orgDetails = $user->organization;

        // Get client details through the organization relationship
        $clientDetails = $orgDetails->client ?? null;

        // Get year data through the relationship
        $yearDetails = $user->yearData;

        // Get profile data through the relationship
        $profileDetails = $user->userProfile ?? [];

        $session->put('client_id', $orgDetails);
        $session->put('is_admin', $clientDetails);
        $session->put('user_id', $user->id);
        $session->put('user_profile_id', $user->user_profile_id);
        $session->put('user_profile_name', $profileDetails->name);

        $sessionData = [
            'user_id' => $user->id,
            'user_name' => $user->first_name . ' ' . $user->last_name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'user_email' => $user->email,
            'user_image' => $user->image,
            'user_profile_name' => $profileDetails->name,
            'user_profile_id' => $user->user_profile_id,
            /*
             * F-104. The frontend had only the DISPLAY NAME to work with, so it guessed the role by substring: name.includes('admin') => admin,
             * includes('manager') => dept-head. That promoted every Reporting Manager, collapsed Auditor, Executive and Recruiter to Employee, and turned
             * "rename a profile to contain the word admin" into a privilege escalation.
             *
             * role_key (D-010) is the stable identifier the backend has authorised on since RequireProfile; sending it is what lets the frontend stop
             * guessing. Null for the 13 legacy profiles that predate role_key - mapProfileNameToRole() still resolves those by an exact name match, never a
             * substring.
             */
            'role_key' => $profileDetails->role_key ?? null,
            'sub_institute_id' => $user->sub_institute_id,
            'birthdate' => $user->birthdate,
            'employee_no' => $user->employee_no,
            'org_name' => $orgDetails->SchoolName,
            'org_id' => $orgDetails->id,
            'org_short_code' => $orgDetails->ShortCode,
            'org_logo' => $orgDetails->Logo,
            'org_type' => $orgDetails->institute_type,
            'year_title' => $yearDetails->title ?? null,
            'syear' => $yearDetails->syear ?? null,
            'start_date' => $yearDetails->start_data ?? null,
            'end_date' => $yearDetails->end_date ?? null,
            'org_user' => strtoupper(substr($user->first_name, 0, 1)) . strtoupper(substr($user->last_name, 0, 1)),
        ];

        $userprofiledetails = DB::table('tbluserprofilemaster')->where(['id' => $user->user_profile_id])->get()->toArray();
        $session->put('user_profile_id', $user->user_profile_id);

        $getAcademicTerms = $getAcademicYear = [];

        // MULTI-INSTITUTE (administrators)
        if ($user->is_admin == 1 || $user->is_admin == 2) {
            if ($user['is_admin'] == 2) {
                $getMultiInst = DB::table('tblclient')->get()->toArray();
            } else {
                $getMultiInst = DB::table('tblclient')->where(['id' => $user['client_id']])->get()->toArray();
            }
            if (isset($getMultiInst['0']->multischool)) {
                $session->put('multiSchool', $getMultiInst['0']->multischool);
            }
            if ($user['is_admin'] == 2) {
                $schools = DB::table('school_setup')->whereIn('client_id', [2, 11, 20, 34, 81])->get()->toArray();
            } else {
                $schools = DB::table('school_setup')->where(['client_id' => $user->client_id])
                    ->get()->toArray();
            }
            $client_sub_institute_id = '';
            if (count($schools) > 0) {
                $client_sub_institute_id = isset($schools[0]) ? $schools[0]->id : '';
                $session->put('syear', isset($schools[0]) ? $schools[0]->syear : '');
            }
            if (empty($client_sub_institute_id) && !empty($user['sub_institute_id'])) {
                $client_sub_institute_id = $user['sub_institute_id'];
                $fallbackSchool = DB::table('school_setup')->where('id', $user['sub_institute_id'])->first();
                if ($fallbackSchool) {
                    $session->put('syear', $fallbackSchool->syear ?? '');
                }
            }
            if ($user['is_admin'] == 2) {
                $getTermId = DB::table('academic_year')->whereIn('sub_institute_id', [254, 195, 47, 72, 1])
                    ->where('syear', $session->get('syear'))
                    ->get()->toArray();
            } else {
                $getTermId = DB::table('academic_year')->where(['sub_institute_id' => $client_sub_institute_id])
                    ->whereRaw('"' . date('Y-m-d') . '" ' . 'between start_date and end_date')
                    ->get()->toArray();
                // when academic end date
                if (empty($getTermId)) {
                    return $this->expired($sessionData);
                }
                $session->put('syear', $getTermId[0]->syear);
            }
        } else {
            $schoolData = DB::table('school_setup')->where(['id' => $user['sub_institute_id']])->get()->toArray();
            if (isset($schoolData[0]->client_id)) {
                $getMultiInst = DB::table('tblclient')->where(['id' => $schoolData[0]->client_id])->get()->toArray();
                if (isset($getMultiInst['0']->multischool)) {
                    $session->put('multiSchool', $getMultiInst['0']->multischool);
                }
            }
            $getTermId = DB::table('academic_year')->where(['sub_institute_id' => $user['sub_institute_id']])
                ->whereRaw('"' . date('Y-m-d') . '" ' . 'between start_date and end_date')
                ->get()->toArray();
            // when academic end date
            if (empty($getTermId)) {
                return $this->expired($sessionData);
            }

            $getAcademicTerms = DB::table('academic_year')
                ->where('sub_institute_id', $user['sub_institute_id'])
                ->where('syear', $getTermId[0]->syear)
                ->orderBy('sort_order')
                ->get()->toArray();

            $getAcademicYear = DB::table('academic_year')
                ->select('syear', DB::raw('MAX(id) as id')) // Adjust columns as needed
                ->where('sub_institute_id', $user['sub_institute_id'])
                ->groupBy('syear')
                ->get()
                ->toArray();
        }

        /*
         * The second factor is checked by the CALLER before this runs (authController::index), and for the group switch the caller has already proved
         * the home user's identity: nothing usable for authentication exists before that point.
         */
        $session->put($sessionData);

        return new LoginContext($sessionData, $getAcademicTerms, $getAcademicYear, $userprofiledetails[0]->name, false);
    }

    private function expired(array $sessionData): LoginContext
    {
        return new LoginContext($sessionData, [], [], null, true);
    }
}
