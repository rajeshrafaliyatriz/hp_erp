# Two findings for the owners of other modules (from the Audit Log work, 15 Dec 2026)

Found while adding audit events to 20 routes. Neither is fixed by the Audit Log work, on purpose. Ready to paste.

## 1. Leave: bulk decision sends no notice (AU-019). Owner of the Leave module

**English.** `POST /api/leave/requests/bulk-decision` (`LeaveRequestApiController::bulkDecision`, which calls `applyDecision`) approves or rejects many requests but never calls the notifier, so the employees get no message. The single-decision route (`POST /api/leave/requests/{id}/decision`) writes the `leave.decided` event, which `NotificationDispatcher` turns into a notice. Decide: should a bulk decision notify too? If yes, the safest way is to write the same `leave.decided` event per request (the Audit Log uses `leave.request_decided`, which notifies nobody, on purpose). Nothing was changed, because fixing it would start messaging real employees.

**Gujarati (saral).** Leave ma "bulk decision" thi manager ghani leave ek sathe approve/reject kare chhe, pan **employee ne message jatu nathi**. Ek-ek leave ni decision ma message jay chhe. Tame nakki karo: bulk ma pan message jay? Hova to kaho, hu (ke tame) ek-ek leave mate te j event lakhshe. Mein kai badlyu nathi, kem ke badalu to asli employees ne message jase.

## 2. Signup: deleting a user also deletes the organisation's academic years (AU-020). Owner of the signup / platform-owner tools

**English.** `DELETE /api/user-signup/{id}` (`UserSignupController::destroy`, platform owner only) deletes the user AND every academic year of that user's organisation (`academicSectionModel::where('sub_institute_id', ...)->delete()`). The code and the message ("User and academic year deleted successfully") show it is on purpose: a signup creates a user and an academic year, and this undoes both. The risk: if the organisation has other users, their academic years go too. Decide: should it delete the academic years only when this was the organisation's last user? The route now also writes a `user.deleted` audit event (fails closed). Nothing was changed.

**Gujarati (saral).** Signup ma user delete karo to te organisation na **badha academic years pan delete thay**. Aa jaanibujhi lakhyu chhe (signup user + academic year banave, aa tene pacho kare), fakt platform-owner mate. Jokham: organisation ma **bija users** hoy to pan academic years jase. Tame nakki karo: "fakt jyare aa organisation no chhello user hoy tyare j academic years delete karo" evi shart joiye? Mein kai badlyu nathi.

## Already fixed by the Audit Log work (for information)

AU-018: `POST /api/import-users` returned a 500 when a CSV line had a different number of cells than the header (PHP 8 `array_combine`); the line is now skipped and counted as "skipped".
