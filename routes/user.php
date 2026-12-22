<?php

use App\Http\Controllers\user\mobileapp_menu_rightsController;
use App\Http\Controllers\user\tblgroupwise_rightsController;
use App\Http\Controllers\user\tblindividual_rightsController;
use App\Http\Controllers\user\tbluserController;
use App\Http\Controllers\user\tbluserPastEducationController;
use App\Http\Controllers\user\tbluserprofilemasterController;
use App\Http\Controllers\user\userReportController;
use App\Http\Controllers\user\tbluserProfileWiseMenuController;
use App\Http\Controllers\user\tblmobileAppMenuRightsController;
use App\Http\Controllers\user\tblmenumasterG2gController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\user\UserRatingDetailController;

/*
 * RP-005 (Roles and Permissions review, 14 Dec 2026). THE LEGACY ROLE AND RIGHTS EDITORS ARE FOR ADMINISTRATORS.
 *
 * `auth` accepts a Blade session OR any valid token, and `menu` hands a `type=API` request straight on, so until now every route below was a door for ANY signed-in person:
 * the legacy profile editor (rename a role, delete a role, null its organisation), the legacy rights editors and the mobile-app rights editors, all taking their ids and their
 * organisation from the request. `hrit.role` is the gate that serves both surfaces (a token's role, or the session user's), so the Blade screens keep working for the
 * administrators they were built for. Nothing in g2gv0 calls any of these: the Next.js screens use /user/*_g2g (routes/user-api.php) and /api/employees-management.
 * `ajax_sidebar_menu_g2g`, past education and ratings below stay open to a signed-in person, as before: they answer for the caller.
 */
$legacyRightsEditors = 'hrit.role:admin';

// all persmissions
Route::group(['prefix' => 'user', 'middleware' => ['auth','session','menu']], function () use ($legacyRightsEditors) {
    Route::resource('add_groupwise_rights', tblgroupwise_rightsController::class)->middleware($legacyRightsEditors);
    Route::resource('add_mobileapp_menu_rights', mobileapp_menu_rightsController::class)->middleware($legacyRightsEditors);
    Route::resource('add_user_past_education', tbluserPastEducationController::class);
    Route::resource('user_profile_wise_menu_rights', tbluserProfileWiseMenuController::class)->middleware($legacyRightsEditors);

    // Removed: tbluserContactDetails does not exist - no such controller
    // anywhere. This resource declared 7 routes that all threw on dispatch and
    // broke route:cache. Nothing referenced `user_contact_details`.
    
    Route::get('mobile_app_menu_rights', [tblmobileAppMenuRightsController::class, 'create'])->name("mobile_app_menu_rights")->middleware($legacyRightsEditors);
    Route::post('mobile_app_menu_rights/store', [tblmobileAppMenuRightsController::class, 'store'])->name("mobile_app_menu_rights.store")->middleware($legacyRightsEditors);
    Route::post('mobile_app_menu_rights/update', [tblmobileAppMenuRightsController::class, 'store'])->name("mobile_app_menu_rights.update")->middleware($legacyRightsEditors);
    Route::get('ajax_groupwiserights',
        [tblgroupwise_rightsController::class, 'displayGroupwiseRights'])->name('ajax_groupwiserights')->middleware($legacyRightsEditors);
    Route::get('ajax_pasteducation',
        [tbluserPastEducationController::class, 'addUpdateUserPastEducation'])->name('ajax_pasteducation');
    Route::resource('add_individual_rights', tblindividual_rightsController::class)->middleware($legacyRightsEditors);
    Route::get('ajax_profileWiseUsers',
        [tblindividual_rightsController::Class, 'profileWiseUsers'])->name('ajax_profileWiseUsers')->middleware($legacyRightsEditors);
    Route::get('ajax_individualrights',
        [tblindividual_rightsController::class, 'displayIndividualRights'])->name('ajax_individualrights')->middleware($legacyRightsEditors);
    Route::get('ajax_user_profile_wise_rights',
        [tbluserProfileWiseMenuController::class, 'displayUserProfileWiseRights'])->name('ajax_user_profile_wise_rights')->middleware($legacyRightsEditors);
    Route::get('ajax_mobile_app_menu_rights',
        [tblmobileAppMenuRightsController::class, 'displayMobileAppMenuRights'])->name('ajax_mobile_app_menu_rights')->middleware($legacyRightsEditors);
    Route::get('ajax_sidebar_menu_g2g',
        [tblmenumasterG2gController::class, 'displaySidebarMenu'])->name('ajax_sidebar_menu_g2g');
    Route::resource('user_rating_details', UserRatingDetailController::class);


});
// chek permission
Route::group(['prefix' => 'user', 'middleware' => ['auth','session','menu']], function () use ($legacyRightsEditors) {
    Route::resource('add_user_profile', tbluserprofilemasterController::class)->middleware($legacyRightsEditors);
    Route::post('ajax_userProfile_Data_Create',[tblgroupwise_rightsController::class, 'ajax_userProfile_Data_Create'])->name('ajax_userProfile_Data_Create')->middleware($legacyRightsEditors);
    Route::resource('add_user', tbluserController::class);
    Route::post('show_user_report', [userReportController::class, 'searchUser'])->name("show_user_report");
    Route::resource('user_report', userReportController::Class);
    Route::post('user_document/{id}',[tbluserController::class, 'addUserDocument'])->name('user_document');
    Route::get('employee_report', [userReportController::class,'employeeReport'])->name('employee_report');
});

// Was reachable with no login check at all, and the token check that used to
// exist here was commented out (see the method itself) rather than removed.
// api.token restores the same login requirement every neighboring group above
// already has.
Route::post('/teacherListAPI', [tbluserController::class, 'teacherListAPI'])->middleware('api.token');
