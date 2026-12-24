<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the six extra standard roles of organisations 6 and 7 appear in Role & Permissions (owner, 23 Dec 2026: "give it to tenant 6 and 7, nobody else").
 *
 * WHAT WAS WRONG: organisations 6 (Scholar Clone) and 7 (Muljibhai Mehta International School) are the only ones whose extra roles - Reporting Manager, Department Head, HR Executive,
 * Executive, Auditor, Recruiter - were created with `status` NULL (seeder rows). Every other organisation that has them holds `status = 1`, which is what `StandardRoles::ensureFor()` and
 * the Roles screen write. The Role & Permissions sidebar (tblmenumasterG2gController::displayUserProfilesG2g: "every live, active profile") asks for `status = 1`, so in 6 and 7 it listed
 * only Admin, Employee and HR. The roles themselves work: they carry rights, and in organisation 7 real people hold them (13 Department Heads, 3 Executives, ...). The Employee
 * Directory dropdown and Organisation > role settings have no status filter and showed all nine all along.
 *
 * WHAT IT DOES: sets `status = 1` (and `updated_at`) on the standard-role rows (the nine role keys) of organisation 6 and 7 whose status is NULL and which are not deleted. Today that is
 * exactly 12 rows on dev and on live (ids 46-51 in organisation 6, 52-57 in organisation 7). Nothing else is touched: no rights, no people, no other organisation (the ten that are short of
 * roles were deliberately left alone), no role that was switched off (status 0), no custom role (no role_key), no deleted row. Running it again changes nothing.
 *
 * WHAT TO EXPECT AFTER: an administrator of organisation 6 or 7 sees all nine roles in Role & Permissions and can edit the rights of the six (until now nobody could, there). On dev the
 * Knowledge Graph sync triggers on tbluserprofilemaster queue one pending row per changed profile in g2g_graph_outbox; that is the app's normal behaviour for any role edit and is not
 * switched off.
 *
 * TO BRING IT BACK: restore from the before-image (Docs/platform-services/shift-schedule/_evidence/db3/ss_roles_activate.php restore). `down()` is empty on purpose: it cannot tell
 * these rows from a role that someone later activated on purpose.
 *
 *   php artisan migrate --force --path=database/migrations/2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7.php
 *   php artisan migrate --force --database=live --path=database/migrations/2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7.php
 */
return new class extends Migration
{
    /** The only organisations the owner asked for. */
    public const TENANTS = [6, 7];

    /** The nine role keys of App\Support\RoleKey::ALL (copied: a migration must not depend on a class that may change). */
    public const ROLE_KEYS = [
        'employee', 'reporting_manager', 'department_head', 'hr_executive', 'hr_manager',
        'administrator', 'executive', 'auditor', 'recruiter',
    ];

    public function up(): void
    {
        if (!$this->tableExists('tbluserprofilemaster')) {
            return;
        }

        DB::table('tbluserprofilemaster')
            ->whereIn('sub_institute_id', self::TENANTS)
            ->whereIn('role_key', self::ROLE_KEYS)
            ->whereNull('status')
            ->whereNull('deleted_at')
            ->update(['status' => 1, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Restore from the before-image (ss_roles_activate.php restore): from here these rows cannot be told from a role someone activated later on purpose.
    }

    /** information_schema directly: live is MariaDB 10.1, where Schema::hasTable() throws. (sqlite, which the tests use, has no information_schema.) */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
