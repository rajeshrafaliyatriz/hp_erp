<?php

namespace App\Services\Organization;

use App\Http\Controllers\Api\signup_api\SchoolSetupController;
use App\Services\Competency\EngineSwitches;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * BRINGS AN ORGANISATION INTO EXISTENCE — all of it, or none of it.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHAT THIS REPLACES
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Creating an organisation was two anonymous POSTs that the caller had to
 * sequence itself, with a database lookup in between:
 *
 *   POST /api/school-setup   tenant + client + 3 profiles + rights.
 *                            Returns the school_setup row and NOT the profile
 *                            ids, so the caller cannot proceed without querying.
 *   POST /api/user-signup    the admin account, given a user_profile_id the
 *                            caller had to find on its own.
 *
 * Neither was transactional, and nothing correlated them. If the second call
 * failed you were left with an organisation nobody could log into, and no
 * cleanup path. That is not hypothetical: dev holds 16 `tblclient` rows against
 * 15 `school_setup` rows, and the tenant ids jump 1000000 → 1000010 → 1000011 →
 * 1000018 → 1000019. Those gaps are ids burned by runs that died partway.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THE FOUR GAPS IT CLOSES
 * ═══════════════════════════════════════════════════════════════════════════
 *
 *   1. ONE TRANSACTION. A failure anywhere leaves no organisation at all, which
 *      is a state somebody can retry. Half an organisation is not.
 *   2. ALL NINE ROLES, not three. Signup created Admin/Employee/HR and left the
 *      other six to a seeder that has never run on live, so `profile:` guards,
 *      the leave matrix and the navigation rules were all written against roles
 *      that did not exist for 10 of 12 organisations.
 *   3. AN `org_details` ROW. Nothing has ever created one - 8 of 12 live
 *      tenants have no organisation profile, and both the setup checklist and
 *      the first-run guidance therefore fail their first step by construction.
 *   4. THE ADMIN ACCOUNT, with the profile id it belongs to, in the same
 *      transaction rather than a second call.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHAT IT DOES NOT DO ITSELF: THE STARTER CONTENT
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * No departments, no job roles, no competencies, no courses are created HERE. An earlier version of signup copied the whole catalogue and produced ~98 departments per tenant with 49
 * duplicate-name groups; that blind copy was removed and is not coming back.
 *
 * What replaced the need for it (26 Dec 2026) is the INDUSTRY PACK: a frozen, cleaned, versioned master per industry that the platform owner offers on the create form, that the owner
 * ticks component by component, and that is copied in AFTER this transaction by App\Services\IndustryPack\IndustryPackApplier, one component per request, with a preview, a ledger and a
 * way back. It is kept out of this transaction on purpose: a failure copying 8,000 rows must not undo an organisation that is otherwise ready, and a half-copied pack is a state the
 * ledger can resume, whereas half an organisation is not. See Docs/industry-packs/README.md.
 *
 * An organisation created without ticking anything still gets exactly what it always did: a working front door that authors its own content.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THE CAPABILITY ENGINE IS SWITCHED ON AT CREATION
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * On 7 Dec 2026 the owner decided (item E1) that the capability engine's three switches are on for every organisation. Organisations 1 to 20 got them through
 * `capability:engine-rollout`; one created after that ran on the code defaults (all off), so it reported a different truth from the other eighteen. A new organisation has no
 * ratings and no requirement rows, so there is nothing to measure and nothing a switch could change: it only sets the policy for the data that arrives later (wave 0 of that
 * rollout). The three rows are written with the engine's own writer, EngineSwitches::save, so they are the rows the Weighting and Configuration screen would write.
 */
class TenantProvisioner
{
    /**
     * The three switches of a new organisation: the target of `capability:engine-rollout` at its default of 180 days. A test holds the two equal so they cannot drift apart.
     *
     * @var array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int}
     */
    public const ENGINE_AT_CREATION = [
        EngineSwitches::NO_TARGET => true,
        EngineSwitches::SELF_RATING => true,
        EngineSwitches::STALE_DAYS => 180,
    ];

    public function __construct(private StandardRoles $roles)
    {
    }

    /**
     * @param  array{name:string, short_code:?string, contact_person:?string,
     *               mobile:?string, email:?string, industry:?string, syear:?string,
     *               parent_sub_institute_id:?int,
     *               admin_first_name:string, admin_last_name:?string,
     *               admin_email:string, admin_password:string,
     *               admin_mobile:?string}  $input
     * @return array{tenant_id:int, client_id:int, profiles:array<string,int>,
     *               admin_user_id:int, rights:int, roles:array{created:int,stamped:int},
     *               engine_switches:array<string,bool|int>}
     */
    public function provision(array $input, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($input, $actorId) {
            $now = now();

            // ── 1. The client, then the tenant ──────────────────────────────
            $clientId = (int) DB::table('tblclient')->insertGetId([
                'client_name' => $input['name'],
                'created_at' => $now,
            ]);

            /*
             * school_setup.id IS the sub_institute_id. It is a plain
             * AUTO_INCREMENT and nothing in the application assigns it.
             *
             * NOTE FOR ANYONE READING THIS EXPECTING 1000000+: that range exists
             * only on the dev database, where somebody bumped the counter by
             * hand. Live is at 15. Never validate or display against it.
             */
            $tenantId = (int) DB::table('school_setup')->insertGetId([
                'SchoolName' => $input['name'],
                'ShortCode' => $input['short_code'],
                'ContactPerson' => $input['contact_person'] ?? null,
                'Mobile' => $input['mobile'] ?? null,
                'Email' => $input['email'] ?? null,
                'client_id' => $clientId,
                'syear' => $input['syear'] ?? (string) $now->year,
                'institute_type' => $input['industry'] ?? null,
                'is_lms' => 'N',
                'SortOrder' => 0,
                'expire_date' => $now->copy()->addYear()->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // ── 1b. A branch of a group ─────────────────────────────────────
            //
            // Inside the transaction on purpose: a refused link (the parent is itself a branch, it does not exist) throws, and the client, the tenant and
            // everything after it roll back together rather than leaving a stand-alone organisation nobody asked for.
            if (! empty($input['parent_sub_institute_id'])) {
                \App\Services\Group\GroupAccess::attach($tenantId, (int) $input['parent_sub_institute_id']);
            }

            // ── 2. All nine roles, in one place ─────────────────────────────
            //
            // The three signup used to create are among the nine, so there is no
            // separate "defaults then extras" step - ensureFor() creates every
            // role this organisation is missing, which for a new one is all of
            // them.
            $roleResult = $this->roles->ensureFor($tenantId);

            $profiles = DB::table('tbluserprofilemaster')
                ->where('sub_institute_id', $tenantId)
                ->whereNotNull('role_key')
                ->pluck('id', 'role_key')
                ->map(fn ($id) => (int) $id)
                ->all();

            // client_id is not set by ensureFor - it is not part of the role
            // model, it is a billing link - so it is stamped here where the
            // client is known.
            DB::table('tbluserprofilemaster')
                ->where('sub_institute_id', $tenantId)
                ->update(['client_id' => $clientId]);

            // ── 3. A sidebar ────────────────────────────────────────────────
            $rights = $this->seedMenuRights($tenantId, $profiles);

            // ── 4. An organisation profile ──────────────────────────────────
            //
            // Seeded, not blank: the name and contact details were just captured
            // on the form and re-typing them would be the product forgetting
            // something it was told 200ms ago. The rest - CIN, GST, PAN,
            // registered address - is genuinely the customer's to enter, and the
            // setup checklist asks for it.
            DB::table('org_details')->insert([
                'legal_name' => $input['name'],
                'industry' => $input['industry'] ?? null,
                'email' => $input['email'] ?? null,
                'mobile_no' => $input['mobile'] ?? null,
                'sub_institute_id' => $tenantId,
                'created_by' => $actorId,
                'updated_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // ── 5. Somebody who can log in ──────────────────────────────────
            $adminProfileId = $profiles['administrator'] ?? null;

            if (!$adminProfileId) {
                // Cannot happen unless ensureFor changed underneath us, and if it
                // did, an organisation with no administrator is not something to
                // hand back as a success.
                throw new \RuntimeException('The administrator profile was not created.');
            }

            $adminId = (int) DB::table('tbluser')->insertGetId([
                'user_name' => $input['admin_email'],
                'password' => Hash::make($input['admin_password']),
                'first_name' => $input['admin_first_name'],
                'last_name' => $input['admin_last_name'] ?? null,
                'email' => $input['admin_email'],
                'mobile' => $input['admin_mobile'] ?? null,
                'user_profile_id' => $adminProfileId,
                'sub_institute_id' => $tenantId,
                // Derived from the profile, never asserted - the same rule
                // UserSignupController now follows.
                'is_admin' => 1,
                'status' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The academic year the rest of the product filters on. Signup wrote
            // this from the SECOND call, so an organisation created by the first
            // alone had none.
            //
            // WITH ITS DATES. Login admits somebody only if today falls between
            // this row's start_date and end_date, and a row with just a syear has
            // both NULL - so the organisation's own administrator was refused on
            // their very first sign-in with "Academic Term Date Expired".
            DB::table('academic_year')->insert(array_merge(
                self::academicTerm($input['syear'] ?? (string) $now->year, $now),
                [
                    'sub_institute_id' => $tenantId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            ));

            // ── 6. The capability engine, on ────────────────────────────────
            $engine = $this->seedEngineSwitches($tenantId, $actorId);

            return [
                'tenant_id' => $tenantId,
                'client_id' => $clientId,
                'profiles' => $profiles,
                'admin_user_id' => $adminId,
                'rights' => $rights,
                'roles' => $roleResult,
                'engine_switches' => $engine,
            ];
        });
    }

    /**
     * Writes this organisation's three engine switches (see the class note) and answers with them as they now stand, or [] when the settings store does not exist on this
     * database (the engine then runs on its code defaults, exactly as it always has there). Only this organisation's rows are touched, and a second call changes nothing.
     *
     * @return array{no_target_is_not_met: bool, self_rating_is_unverified: bool, stale_after_days: int}|array{}
     */
    public function seedEngineSwitches(int $tenantId, ?int $actorId = null): array
    {
        if (! Schema::hasTable(EngineSwitches::STORE)) {
            return [];
        }

        return (new EngineSwitches())->save($tenantId, self::ENGINE_AT_CREATION, $actorId);
    }

    /**
     * The `academic_year` columns for a first term - 1 April to 31 March, named
     * the way every existing tenant's is ("Academic Year 2025-2026", "AY 25-26").
     *
     * The window is stretched, never shortened, so that it always contains the
     * day the organisation is created. Without that, an organisation created in
     * January-March with the default syear (the calendar year) would get a term
     * that has not started yet, and its administrator would be turned away at
     * login exactly as before. A free-text syear that holds no year ("FY-A")
     * falls back to the year of creation rather than refusing to create.
     *
     * Pure on purpose - no database - so the rule is testable on its own.
     *
     * @return array{syear:string,title:string,short_name:string,sort_order:int,start_date:string,end_date:string}
     */
    public static function academicTerm(string $syear, CarbonInterface $now): array
    {
        $year = preg_match('/^\s*(\d{4})\b/', $syear, $m) === 1 ? (int) $m[1] : (int) $now->year;

        $start = Carbon::create($year, 4, 1)->startOfDay();
        $end = Carbon::create($year + 1, 3, 31)->startOfDay();
        $today = Carbon::instance($now)->startOfDay();

        if ($today->lt($start)) {
            $start = $today;
        }
        if ($today->gt($end)) {
            $end = $today->copy()->addYear();
        }

        return [
            'syear' => $syear,
            'title' => sprintf('Academic Year %d-%d', $year, $year + 1),
            'short_name' => sprintf('AY %02d-%02d', $year % 100, ($year + 1) % 100),
            'sort_order' => 1,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ];
    }

    /**
     * A short code derived from the name's initials, made unique.
     *
     * The original derivation collided freely and silently - "Jainam Solutions"
     * and "Jio Systems" both produce JS - so the numeric suffix is what makes
     * this a code rather than a coincidence.
     */
    public function deriveShortCode(string $name): string
    {
        $base = '';

        foreach (preg_split('/[\s\-_]+/', trim($name)) as $word) {
            if ($word === '' || strlen($base) >= 5) {
                continue;
            }

            $base .= strtoupper(substr($word, 0, 1));
        }

        if ($base === '') {
            $base = 'ORG';
        }

        if (!$this->shortCodeTaken($base)) {
            return $base;
        }

        for ($n = 2; $n < 100; $n++) {
            $candidate = substr($base, 0, 4) . $n;

            if (!$this->shortCodeTaken($candidate)) {
                return $candidate;
            }
        }

        // 98 organisations sharing initials is not a case worth more code than
        // this; a timestamp suffix is ugly and correct.
        return substr($base, 0, 3) . substr((string) time(), -3);
    }

    private function shortCodeTaken(string $code): bool
    {
        return DB::table('school_setup')->where('ShortCode', $code)->exists();
    }

    /**
     * The default sidebar, reusing SchoolSetupController's policy verbatim.
     *
     * Referenced, not copied. That constant is the reviewed decision about which
     * menus an organisation starts with, and a second copy here would drift the
     * first time somebody edits one of them - which is exactly how menu 304 came
     * to be granted by a migration and not by signup.
     *
     * @param  array<string,int>  $profiles  role_key => profile id
     */
    private function seedMenuRights(int $tenantId, array $profiles): int
    {
        $grantsByRole = SchoolSetupController::DEFAULT_MENU_RIGHTS;

        $wanted = [];

        foreach ($grantsByRole as $grants) {
            $wanted = array_merge($wanted, array_keys($grants));
        }

        // Only menus that really exist and are active. A hard-coded id is a
        // claim about another table.
        $known = DB::table('tblmenumaster_g2g')
            ->where('status', 1)
            ->whereIn('id', array_values(array_unique($wanted)))
            ->pluck('id')
            ->flip();

        $rows = [];

        foreach ($grantsByRole as $roleKey => $grants) {
            $profileId = $profiles[$roleKey] ?? null;

            if (!$profileId) {
                continue;
            }

            foreach ($grants as $menuId => [$canView, $canAdd, $canEdit, $canDelete]) {
                if (!$known->has($menuId)) {
                    continue;
                }

                $rows[] = [
                    'menu_id' => $menuId,
                    'profile_id' => $profileId,
                    // ALWAYS stamped. 88% of live's rights rows carry a NULL
                    // tenant and are inert for RequireMenuRight; not one more.
                    'sub_institute_id' => $tenantId,
                    'can_view' => $canView,
                    'can_add' => $canAdd,
                    'can_edit' => $canEdit,
                    'can_delete' => $canDelete,
                    'dashboard_right' => 0,
                    'is_mobile' => 0,
                    'created_at' => now(),
                ];
            }
        }

        // Master Setup's row is hidden (status 0) too: the new Administrator gets it here (MasterSetup\Access\ProvisionRights: administrator only; anyone else is granted by an
        // administrator, in Roles and Permissions).
        $rows = array_merge($rows, \App\Domain\MasterSetup\Access\ProvisionRights::rows($tenantId, $profiles['administrator'] ?? null));

        // Onboarding's People row is hidden (status 0) too: the new Administrator gets it here (App\Domain\Onboarding\Visibility\OnboardingProvisionRights: administrator only; anyone else is
        // granted by an administrator, in Roles and Permissions).
        $rows = array_merge($rows, \App\Domain\Onboarding\Visibility\OnboardingProvisionRights::rows($tenantId, $profiles['administrator'] ?? null));

        // Help Guide's row is hidden too: view for every role of the new organisation, add / edit / delete for the administrator (App\Services\Help\HelpGuideProvisionRights).
        $rows = array_merge($rows, \App\Services\Help\HelpGuideProvisionRights::rows($tenantId, $profiles));

        // The library screens sit under the "Capability Model" folder and the sidebar shows a screen only when every ancestor is viewable: the administrator and HR of the new organisation get the folder too (App\Services\IndustryPack\CapabilityFolderRights).
        $rows = array_merge($rows, \App\Services\IndustryPack\CapabilityFolderRights::rows($tenantId, $profiles));

        // Field settings' row is hidden too: the Administrator of a new organisation gets it here (App\Services\Fields\FieldsProvisionRights); anyone else is granted by an administrator in Roles and Permissions.
        $rows = array_merge($rows, \App\Services\Fields\FieldsProvisionRights::rows($tenantId, $profiles['administrator'] ?? null));

        if ($rows !== []) {
            DB::table('tblgroupwise_rights_g2g')->insert($rows);
        }

        return count($rows);
    }
}
