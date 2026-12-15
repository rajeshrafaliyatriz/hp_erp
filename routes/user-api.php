<?php

use App\Http\Controllers\user\tblmenumasterG2gController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| ROLE & PERMISSIONS — TOKEN-AUTHENTICATED, AT THE /user PREFIX
|--------------------------------------------------------------------------
|
| WHY THIS FILE EXISTS AT ALL:
|
| routes/user.php is registered in bootstrap/app.php wrapped in
| ['web','auth','session','menu'] — Laravel's WEB SESSION guard, applied to the
| WHOLE FILE. Nothing declared inside it can opt out. The Next.js frontend calls
| these four endpoints with a Bearer token and no session cookie, so `auth`
| rejected the request and returned 403 BEFORE the controller ran. That is the
| 403 an admin saw when saving the rights matrix.
|
| An earlier attempt moved the routes to the bottom of user.php with their own
| middleware. THAT CHANGED NOTHING — the file-level wrapper still applied, and
| the extra middleware simply ran after the guard that was already refusing.
| A route cannot escape a group by being declared further down inside it.
|
| THE CONTROLLER WAS ALWAYS WRITTEN FOR TOKENS: its guard() reads `token`, calls
| PersonalAccessToken::findToken(), and returns 401 on failure. The controller
| expected token auth and the registration enforced session auth. The
| registration won, because it wraps.
|
| THE URL IS UNCHANGED — still /user/... — so the frontend needs no edit. This
| file is registered BEFORE routes/user.php so these definitions win.
|
| `profile:admin` ON THE WRITES, and it is not tidiness. The controller checks
| the token and the tenant but NEVER checks who is calling. Without this, any
| authenticated employee could rewrite any profile's rights, including their
| own. Changing who can see what is an administrator action.
|
| The reads stay `api.token` at the route, but the CONTROLLER now refuses anyone who
| is neither an administrator nor holding View on the Role & Permissions screen,
| and answers 404 for a profile of another organisation (RP-002, 14 Dec 2026).
| Before that, "HR legitimately needs to read it" was true of every signed-in
| employee of every organisation.
*/

Route::prefix('user')->group(function () {
    Route::get('ajax_groupwiserights_g2g',
        [tblmenumasterG2gController::class, 'displayGroupwiseRightsG2g'])
        ->middleware('api.token')->name('ajax_groupwiserights_g2g');

    Route::get('ajax_user_profiles_g2g',
        [tblmenumasterG2gController::class, 'displayUserProfilesG2g'])
        ->middleware('api.token')->name('ajax_user_profiles_g2g');

    // What CAN the caller see, not what some named profile can - identity is
    // the token's own, unlike ajax_groupwiserights_g2g's editable profile_id.
    // Answers for the frontend what routes/platform.php + platformright now
    // actually enforce, so the avatar menu shows exactly what will not 403.
    Route::get('ajax_platform_services_rights_g2g',
        [tblmenumasterG2gController::class, 'displayPlatformServicesRightsG2g'])
        ->middleware('api.token')->name('ajax_platform_services_rights_g2g');

    // D10. The screens of the content map the caller's role does not hold View on, for the shell's "no access" screen. The caller's own identity only.
    Route::get('ajax_screen_access_g2g',
        [tblmenumasterG2gController::class, 'displayScreenAccessG2g'])
        ->middleware('api.token')->name('ajax_screen_access_g2g');

    Route::post('save_groupwiserights_g2g',
        [tblmenumasterG2gController::class, 'storeGroupwiseRightsG2g'])
        ->middleware('profile:admin')->name('save_groupwiserights_g2g');

    Route::post('save_user_profile_g2g',
        [tblmenumasterG2gController::class, 'storeUserProfileG2g'])
        ->middleware('profile:admin')->name('save_user_profile_g2g');

    // RP-013. Rename or describe a role, and delete one. Administrator only, like creating one: a role decides privilege.
    Route::put('update_user_profile_g2g/{id}',
        [tblmenumasterG2gController::class, 'updateUserProfileG2g'])
        ->whereNumber('id')->middleware('profile:admin')->name('update_user_profile_g2g');

    Route::delete('delete_user_profile_g2g/{id}',
        [tblmenumasterG2gController::class, 'deleteUserProfileG2g'])
        ->whereNumber('id')->middleware('profile:admin')->name('delete_user_profile_g2g');
});
