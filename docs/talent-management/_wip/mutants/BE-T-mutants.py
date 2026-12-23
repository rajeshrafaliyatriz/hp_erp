# The mutants of BET-T. Each: file, old (must occur exactly once), new, the phpunit arguments that must go red.
# Raw strings: PHP backslashes stay as written.

P = "app/Support/Performance/PerformanceTeam.php"
TRAIT = "app/Http/Controllers/Api/Performance/Concerns/ResolvesPerformanceContext.php"
REV = "app/Http/Controllers/Api/Performance/PerformanceReviewController.php"
ACT = "app/Http/Controllers/Api/Performance/PerformanceActivityController.php"
OVW = "app/Http/Controllers/Api/Performance/PerformanceOverviewController.php"
CYC = "app/Http/Controllers/Api/Performance/PerformanceCycleController.php"
GOAL = "app/Http/Controllers/Api/Performance/PerformanceGoalController.php"
MOBO = "app/Http/Controllers/Api/Mobility/MobilityOverviewController.php"
MOBP = "app/Http/Controllers/Api/Mobility/MobilityPromotionController.php"
MOBC = "app/Http/Controllers/Api/Mobility/Concerns/ResolvesMobilityContext.php"

T_TEAM = ["tests/Feature/Performance/PerformanceTeamTest.php"]
T_MATRIX = "tests/Feature/Performance/TeamScopeRouteMatrixTest.php"
T_LISTS = "tests/Feature/Performance/TeamScopeListsTest.php"
T_MOB = ["tests/Feature/Performance/TeamScopeMobilityTest.php"]

M = {}

# ---- the class -------------------------------------------------------------------------------------------------------------------------------------------------------------
M["C1"] = dict(guard="the team is the team (not the organisation)", file=P,
    old=r"""        return self::walk($callerId, $tenantId);
    }

    /** Is this person one the caller reaches?""",
    new=r"""        return null;   // MUTANT: the team widened to the organisation
    }

    /** Is this person one the caller reaches?""", args=T_TEAM)
M["C2"] = dict(guard="depth cap of the reporting line", file=P,
    old=r"""        for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {
            $next = [];

            foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                $ids = DB::table('tbluser')""",
    new=r"""        for ($level = 1; $level <= 1000 && $frontier !== []; $level++) {
            $next = [];

            foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                $ids = DB::table('tbluser')""", args=T_TEAM)
M["C3"] = dict(guard="depth cap of the department tree", file=P,
    old=r"""            for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {
                $next = [];

                foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                    $ids = DB::table('hrms_departments')""",
    new=r"""            for ($level = 1; $level <= 1000 && $frontier !== []; $level++) {
                $next = [];

                foreach (array_chunk($frontier, self::CHUNK) as $chunk) {
                    $ids = DB::table('hrms_departments')""", args=T_TEAM)
M["C4"] = dict(guard="the departments a person heads (deletion)", file=P,
    old=r"""        foreach (self::inHeadedDepartments($managerId, $tenantId) as $id) {
            $team[$id] = true;
        }""",
    new=r"""        // MUTANT: the department rule removed""", args=T_TEAM)
M["C5"] = dict(guard="sub-departments are followed", file=P,
    old=r"""        if (ColumnExists::has('hrms_departments', 'parent_id')) {""",
    new=r"""        if (false && ColumnExists::has('hrms_departments', 'parent_id')) {""", args=T_TEAM)
M["C6"] = dict(guard="visited set of the reporting line", file=P,
    old=r"""                    if ($id > 0 && !isset($seen[$id])) {""",
    new=r"""                    if ($id > 0) {""", args=T_TEAM)
M["C7"] = dict(guard="visited set of the department tree", file=P,
    old=r"""                        if ($id > 0 && !isset($departments[$id])) {""",
    new=r"""                        if ($id > 0) {""", args=T_TEAM)
M["C8"] = dict(guard="HR-level callers are not narrowed", file=P,
    old=r"""        if (SubjectAuthority::roleSatisfies($role, SubjectAuthority::HR_ELEVATED)) {
            return null;
        }

        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {
            return [$callerId];""",
    new=r"""        if (SubjectAuthority::roleSatisfies($role, SubjectAuthority::RECORD_OWNERS)) {
            return null;
        }

        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {
            return [$callerId];""", args=T_TEAM)
M["C9"] = dict(guard="same organisation, reporting line", file=P,
    old=r"""                $ids = DB::table('tbluser')
                    ->where('sub_institute_id', $tenantId)
                    ->whereIn('reporting_manager_id', $chunk)""",
    new=r"""                $ids = DB::table('tbluser')
                    // MUTANT: the organisation filter of the reporting-line walk removed
                    ->whereIn('reporting_manager_id', $chunk)""", args=T_TEAM)
M["C10"] = dict(guard="the caller belongs to the organisation asked about", file=P,
    old=r"""        return $caller !== null && (int) $caller->sub_institute_id === $tenantId ? $caller : null;""",
    new=r"""        return $caller;""", args=T_TEAM)
M["C11"] = dict(guard="a deleted department is not headed", file=P,
    old=r"""            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('head_user_id', $managerId)""",
    new=r"""            ->where('sub_institute_id', $tenantId)
            // MUTANT: the deleted-department filter removed
            ->where('head_user_id', $managerId)""", args=T_TEAM)
M["C12"] = dict(guard="the walk does not pass through a deleted sub-department", file=P,
    old=r"""                        ->where('sub_institute_id', $tenantId)
                        ->whereNull('deleted_at')
                        ->whereIn('parent_id', $chunk)""",
    new=r"""                        ->where('sub_institute_id', $tenantId)
                        // MUTANT: the deleted-sub-department filter removed
                        ->whereIn('parent_id', $chunk)""", args=T_TEAM)
M["C13"] = dict(guard="a wide level is asked for in chunks", file=P,
    old=r"""    private const CHUNK = 500;""", new=r"""    private const CHUNK = 100000;""", args=T_TEAM)
M["C14"] = dict(guard="same organisation, people of a department", file=P,
    old=r"""DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('department_id', $chunk)->pluck('id')""",
    new=r"""DB::table('tbluser')->whereIn('department_id', $chunk)->pluck('id')""", args=T_TEAM)

# ---- single records in Performance -----------------------------------------------------------------------------------------------------------------------------------------
M["R1"] = dict(guard="a review is opened and rated inside the team", file=REV,
    old=r""" && $this->performanceReaches($context, (int) $review->user_id);
        $isHr         = $this->performanceElevated""",
    new=r""";
        $isHr         = $this->performanceElevated""", args=[T_MATRIX, "--filter", "test_every_caller_against_every_review"])
M["R2"] = dict(guard="the manager a review names keeps that review", file=TRAIT,
    old=r"""        if ($callerId > 0 && (int) ($review->manager_id ?? 0) === $callerId) {
            return true;
        }

        return $this->performanceReaches($context, (int) ($review->user_id ?? 0));""",
    new=r"""        // MUTANT: the named-manager rule removed
        return $this->performanceReaches($context, (int) ($review->user_id ?? 0));""", args=[T_MATRIX, "--filter", "test_the_manager_a_review_names|test_a_goal_is_not_written"])
M["R3"] = dict(guard="advance moves a review of the team only", file=REV,
    old=r"""        if (!$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }

        // a rating is from 0 up to the scale of the cycle this review belongs to (3 to 10 points, 5 unless the cycle chose another)
        $scale = $this->ratingScaleOf($review->cycle_id !== null ? (int) $review->cycle_id : null);

        $request->validate([
            'stage'""",
    new=r"""        // MUTANT: the team check of advance removed
        // a rating is from 0 up to the scale of the cycle this review belongs to (3 to 10 points, 5 unless the cycle chose another)
        $scale = $this->ratingScaleOf($review->cycle_id !== null ? (int) $review->cycle_id : null);

        $request->validate([
            'stage'""", args=[T_MATRIX, "--filter", "test_every_caller_against_every_review|test_a_line_manager_outside_their_team"])
M["R4"] = dict(guard="a reminder is for the team only", file=REV,
    old=r"""        if (!$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }

        $review->last_reminder_at = now();""",
    new=r"""        // MUTANT: the team check of the reminder removed
        $review->last_reminder_at = now();""", args=[T_MATRIX, "--filter", "test_every_caller_against_every_review|test_a_line_manager_outside_their_team"])
M["R5"] = dict(guard="notes and attachments of a review are read and written inside the team", file=ACT,
    old=r"""            return $this->performanceReaches($context, (int) ($review->user_id ?? 0)) ? null : $this->performanceOutsideTeam();""",
    new=r"""            return null;""", args=[T_MATRIX, "--filter", "test_every_caller_against_every_review|test_a_line_manager_outside_their_team"])
M["R6"] = dict(guard="a note or an attachment of somebody else is changed inside the team", file=ACT,
    old=r"""            if ($this->performanceReaches($context, (int) ($row->user_id ?? 0))) {
                return null;
            }""",
    new=r"""            if (true) {
                return null;
            }""", args=[T_MATRIX, "--filter", "test_the_notes_and_the_attachments"])
M["R7"] = dict(guard="the manager a review names changes its notes and attachments", file=ACT,
    old=r"""            return $callerId > 0 && $namedManager === $callerId ? null : $this->performanceOutsideTeam();""",
    new=r"""            return $this->performanceOutsideTeam();""", args=[T_MATRIX, "--filter", "test_the_notes_and_the_attachments"])
M["R8"] = dict(guard="a goal is created for a person the caller reaches (and of the organisation)", file=GOAL,
    old=r"""        $owner = $this->performanceSubject($context, $validated['user_id_target']);
        if (!is_int($owner)) {
            return $owner;
        }

        $ownerId = $owner;""",
    new=r"""        $ownerId = (int) $validated['user_id_target'];""", args=[T_MATRIX, "--filter", "test_the_goals_of_somebody_else|test_another_organisation|test_a_line_manager_outside_their_team"])
M["R9"] = dict(guard="a goal is changed inside the team", file=GOAL,
    old=r"""        // The goal of a person outside the caller's team is not theirs to change: a reporting manager or a department head reaches their team only (23 Dec 2026).
        if (!$this->performanceReaches($context, (int) $goal->user_id)) {
            return $this->performanceOutsideTeam();
        }
""",
    new=r"""        // MUTANT: the team check of a goal update removed
""", args=[T_MATRIX, "--filter", "test_the_goals_of_somebody_else|test_a_line_manager_outside_their_team"])
M["R10"] = dict(guard="a goal is removed inside the team", file=GOAL,
    old=r"""        // The goal of a person outside the caller's team is not theirs to remove (23 Dec 2026).
        if (!$this->performanceReaches($context, (int) $goal->user_id)) {
            return $this->performanceOutsideTeam();
        }
""",
    new=r"""        // MUTANT: the team check of a goal removal removed
""", args=[T_MATRIX, "--filter", "test_the_goals_of_somebody_else|test_a_line_manager_outside_their_team"])
M["R11"] = dict(guard="a goal is not written into the review of somebody outside the reach", file=GOAL,
    old=r"""        if ($review && !$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }
""",
    new=r"""        // MUTANT: the review link guard removed
""", args=[T_MATRIX, "--filter", "test_a_goal_is_not_written"])
M["R12"] = dict(guard="404 of another organisation comes before the team question", file=TRAIT,
    old=r"""        $subjectId = (int) $requestedId;

        $verdict = SubjectAuthority::verdict(""",
    new=r"""        $subjectId = (int) $requestedId;

        if ($subjectId > 0 && !$this->performanceReaches($context, $subjectId)) {
            return $this->performanceOutsideTeam();   // MUTANT: the team question asked before the organisation's 404
        }

        $verdict = SubjectAuthority::verdict(""", args=[T_MATRIX, "--filter", "test_another_organisation|test_the_goals_of_somebody_else"])
M["R13"] = dict(guard="the team question is asked after the verdict says yes", file=TRAIT,
    old=r"""            return $this->performanceReaches($context, $subjectId) ? $subjectId : $this->performanceOutsideTeam();""",
    new=r"""            return $subjectId;""", args=[T_MATRIX, "--filter", "test_the_goals_of_somebody_else|test_a_line_manager_outside_their_team"])

# ---- lists, figures and the feed --------------------------------------------------------------------------------------------------------------------------------------------
M["L1"] = dict(guard="the review list gives a line manager the team", file=REV,
    old=r"""        $this->scopePerformanceToReach($query, $context, 'r.user_id', 'r.manager_id');

        $total = (clone $query)->count('r.id');""",
    new=r"""        $this->scopePerformanceToSelf($query, $context, 'r.user_id');

        $total = (clone $query)->count('r.id');""", args=[T_LISTS, "--filter", "test_the_list_of_reviews"])
M["L2"] = dict(guard="the review board gives a line manager the team", file=REV,
    old=r"""        $scoped = function ($query) use ($context) {
            $this->scopePerformanceToReach($query, $context, 'r.user_id', 'r.manager_id');""",
    new=r"""        $scoped = function ($query) use ($context) {
            $this->scopePerformanceToSelf($query, $context, 'r.user_id');""", args=[T_LISTS, "--filter", "test_the_review_board"])
M["L3"] = dict(guard="the goals list gives a line manager the team", file=GOAL,
    old=r"""        $this->scopePerformanceToReach($query, $context, 'g.user_id');
        $total = (clone $query)->count('g.id');""",
    new=r"""        $this->scopePerformanceToSelf($query, $context, 'g.user_id');
        $total = (clone $query)->count('g.id');""", args=[T_LISTS, "--filter", "test_the_list_of_goals"])
M["L4"] = dict(guard="the goals summary counts the same rows", file=GOAL,
    old=r"""        $this->scopePerformanceToReach($scope, $context, 'g.user_id');""",
    new=r"""        $this->scopePerformanceToSelf($scope, $context, 'g.user_id');""", args=[T_LISTS, "--filter", "test_the_list_of_goals"])
M["L5"] = dict(guard="the reviews that name a line manager are in their list", file=TRAIT,
    old=r"""            if ($managerColumn !== null) {
                $rows->orWhere($managerColumn, $callerId);
            }""",
    new=r"""            // MUTANT: the named-manager column ignored""", args=[T_LISTS, "--filter", "test_the_list_of_reviews|test_the_review_board"])
M["L6"] = dict(guard="the feed is narrowed to the team for a line manager", file=ACT,
    old=r"""        if (PerformanceTeam::isLineManager($me)) {
            $team = PerformanceTeam::teamOf($me, (int) $tenant);""",
    new=r"""        if (false && PerformanceTeam::isLineManager($me)) {
            $team = PerformanceTeam::teamOf($me, (int) $tenant);""", args=[T_LISTS, "--filter", "test_the_feed|test_the_audit_trail|test_a_line_manager_cannot_search"])
M["L7"] = dict(guard="a line manager no longer reads the whole organisation's feed", file=ACT,
    old=r"""        if ($this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);

        if (PerformanceTeam::isLineManager($me)) {""",
    new=r"""        if ($this->performanceElevated($context, SubjectAuthority::RECORD_READERS)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);

        if (PerformanceTeam::isLineManager($me)) {""", args=[T_LISTS, "--filter", "test_the_feed|test_the_audit_trail|test_a_line_manager_cannot_search"])
M["L8"] = dict(guard="goal, appraisal, pay and bonus lines of the team are in the feed", file=ACT,
    old=r"""                foreach (self::PERSON_ROW_TABLES as $type => $table) {""",
    new=r"""                foreach ([] as $type => $table) {""", args=[T_LISTS, "--filter", "test_the_feed_gives_a_line_manager"])
M["L9"] = dict(guard="reviews that name a line manager are in their feed", file=ACT,
    old=r"""                            ->where(fn ($theirs) => $theirs->whereIn('user_id', $team)->orWhere('manager_id', $me));""",
    new=r"""                            ->where(fn ($theirs) => $theirs->whereIn('user_id', $team));""", args=[T_LISTS, "--filter", "test_the_feed_gives_a_line_manager"])
M["L10"] = dict(guard="the overview counts the team", file=OVW,
    old=r"""        $team = $this->performanceLineManagerTeam($context);
        $callerId = (int) ($context['user_id'] ?? 0);

        /* 1. Active Review Cycles""",
    new=r"""        $team = null;
        $callerId = (int) ($context['user_id'] ?? 0);

        /* 1. Active Review Cycles""", args=[T_LISTS, "--filter", "test_the_overview"])
M["L11"] = dict(guard="the filter lists name the team", file=OVW,
    old=r"""        $team = $this->performanceLineManagerTeam($context);
        $callerId = (int) ($context['user_id'] ?? 0);
        $reviewsInReach""",
    new=r"""        $team = null;
        $callerId = (int) ($context['user_id'] ?? 0);
        $reviewsInReach""", args=[T_LISTS, "--filter", "test_the_filter_lists|test_the_department_and_job_role"])
M["L12"] = dict(guard="the employee picker is the team", file=OVW,
    old=r"""            ->when($team !== null, fn ($q) => $q->whereIn('id', $team))
            ->orderBy('first_name')""",
    new=r"""            // MUTANT: the team narrowing of the picker removed
            ->orderBy('first_name')""", args=[T_LISTS, "--filter", "test_the_filter_lists"])
M["L13"] = dict(guard="the team comparison compares the team", file=OVW,
    old=r"""        $team = $this->performanceLineManagerTeam($context);
        if ($team !== null) {
            $this->narrowPerformanceToTeam($scope,""",
    new=r"""        $team = null;
        if ($team !== null) {
            $this->narrowPerformanceToTeam($scope,""", args=[T_LISTS, "--filter", "test_the_team_comparison"])
M["L14"] = dict(guard="the timeline counts the team", file=OVW,
    old=r"""        $team = $this->performanceLineManagerTeam($context);
        if ($team !== null) {
            $this->narrowPerformanceToTeam($stageQuery,""",
    new=r"""        $team = null;
        if ($team !== null) {
            $this->narrowPerformanceToTeam($stageQuery,""", args=[T_LISTS, "--filter", "test_the_timeline_and_the_cycles"])
M["L15"] = dict(guard="the cycles count the team", file=CYC,
    old=r"""        $team = $this->performanceLineManagerTeam($context);

        if ($team !== null) {""",
    new=r"""        $team = null;

        if ($team !== null) {""", args=[T_LISTS, "--filter", "test_the_timeline_and_the_cycles|test_one_cycle"])
M["L16a"] = dict(guard="the appraisals list is not widened for a line manager", file="app/Http/Controllers/Api/Performance/PerformanceAppraisalController.php",
    old=r"""$this->scopePerformanceToSelf($query, $context, 'a.user_id');""", new=r"""$this->scopePerformanceToReach($query, $context, 'a.user_id');""",
    args=[T_LISTS, "--filter", "test_the_lists_of_appraisals_pay_revisions_and_bonuses"])
M["L16b"] = dict(guard="the pay revisions list is not widened for a line manager", file="app/Http/Controllers/Api/Performance/PerformanceCompensationController.php",
    old=r"""$this->scopePerformanceToSelf($query, $context, 'cr.user_id');""", new=r"""$this->scopePerformanceToReach($query, $context, 'cr.user_id');""",
    args=[T_LISTS, "--filter", "test_the_lists_of_appraisals_pay_revisions_and_bonuses"])
M["L16c"] = dict(guard="the bonuses list is not widened for a line manager", file="app/Http/Controllers/Api/Performance/PerformanceBonusController.php",
    old=r"""$this->scopePerformanceToSelf($query, $context, 'b.user_id');""", new=r"""$this->scopePerformanceToReach($query, $context, 'b.user_id');""",
    args=[T_LISTS, "--filter", "test_the_lists_of_appraisals_pay_revisions_and_bonuses"])

# ---- Mobility ---------------------------------------------------------------------------------------------------------------------------------------------------------------------
M["B1"] = dict(guard="the Mobility employee picker is the team", file=MOBO,
    old=r"""            ->when($team !== null, fn ($query) => $query->whereIn('id', $team))
""",
    new=r"""            // MUTANT: the team narrowing of the Mobility picker removed
""", args=T_MOB + ["--filter", "test_the_employee_picker"])
M["B2"] = dict(guard="promotion readiness is read inside the team", file=MOBP,
    old=r"""        if (!PerformanceTeam::includes((int) ($context['user_id'] ?? 0), $sid, (int) $promo->user_id)) {
            return $this->mobilityError('You can only open the records of the people in your team.', 403);
        }""",
    new=r"""        // MUTANT: the team check of the readiness removed""", args=T_MOB + ["--filter", "test_the_readiness"])
M["B3"] = dict(guard="the hiring side of a job is for its hiring manager and HR-level callers", file=MOBC,
    old=r"""        return !PerformanceTeam::isLineManager($userId) || (int) ($job->hiring_manager_id ?? 0) === $userId;""",
    new=r"""        return true;""", args=T_MOB + ["--filter", "test_the_hiring_side"])

# ---- HR-level callers narrowed by mistake (lists, feed, Mobility) ------------------------------------------------------------------------------------------------------------------
M["L17"] = dict(guard="HR-level callers are not narrowed to their own rows in a list", file=TRAIT,
    old=r"""        if ($this->performanceElevated($context, $tier ?? SubjectAuthority::HR_ELEVATED)) {
            return false;
        }""",
    new=r"""        if ($this->performanceElevated($context, $tier ?? SubjectAuthority::RECORD_OWNERS)) {
            return false;
        }""", args=[T_LISTS, "--filter", "test_the_list_of_reviews|test_the_list_of_goals"])
M["L18"] = dict(guard="HR-level callers read the whole feed", file=ACT,
    old=r"""        if ($this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);

        if (PerformanceTeam::isLineManager($me)) {""",
    new=r"""        if ($this->performanceElevated($context, SubjectAuthority::RECORD_OWNERS)) {
            return;
        }

        $me = (int) ($context['user_id'] ?? 0);

        if (PerformanceTeam::isLineManager($me)) {""", args=[T_LISTS, "--filter", "test_the_feed_of_everybody_who_reads"])
M["B4"] = dict(guard="HR-level callers are offered everybody in Mobility", file=MOBC,
    old=r"""        return PerformanceTeam::isLineManager($userId)
            ? PerformanceTeam::teamOf($userId, (int) ($context['sub_institute_id'] ?? 0))
            : null;""",
    new=r"""        return $userId > 0
            ? PerformanceTeam::teamOf($userId, (int) ($context['sub_institute_id'] ?? 0))
            : null;""", args=T_MOB + ["--filter", "test_the_employee_picker"])

# ---- two more, for the tests added last ----------------------------------------------------------------------------------------------------------------------------------------
M["C15"] = dict(guard="the role decides: a person named head of a department, or with reports, is not a line manager", file=P,
    old=r"""        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {
            return [$callerId];""",
    new=r"""        if (false && !SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {
            return [$callerId];""", args=T_TEAM)
M["L19"] = dict(guard="the overview's coverage is measured against the people the figures are about", file=OVW,
    old=r"""        $peopleInReach = $team === null ? null : array_values(array_unique(array_merge(
            $team,
            DB::table('s_performance_reviews')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('manager_id', $callerId)->pluck('user_id')->map(fn ($id) => (int) $id)->all()
        )));""",
    new=r"""        $peopleInReach = $team;   // MUTANT: the people of the reviews that name the caller left out""", args=[T_LISTS, "--filter", "test_the_overview_counts"])
