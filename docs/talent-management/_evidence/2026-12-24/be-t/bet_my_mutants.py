"""The lead's OWN mutants of BE-T (24 Dec 2026), independent of the builder's 53 (they target guards the builder's list names only in groups, or not at all).
Runs in the CLEAN scratch tree D:/dev/push-scratch-bet (origin/Milan-2 + the BE-T patch), never in the main tree. Each mutant: the text to change must occur EXACTLY once (no silent skips), the file is
restored from a byte copy and the sha256 is compared. A deletion is replaced by a comment, never by nothing. A mutant that survives its focused test file is run again against the whole Performance folder.

  python bet_my_mutants.py            all mutants
  python bet_my_mutants.py M03 M07    some of them
"""
import hashlib
import re
import subprocess
import sys
import time

REPO = 'D:/dev/push-scratch-bet'
LOG = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/bet_my_mutants.log'
CTRL = 'app/Http/Controllers/Api/'
OVW = CTRL + 'Performance/PerformanceOverviewController.php'
ACT = CTRL + 'Performance/PerformanceActivityController.php'
CYC = CTRL + 'Performance/PerformanceCycleController.php'
REV = CTRL + 'Performance/PerformanceReviewController.php'
TRAIT = CTRL + 'Performance/Concerns/ResolvesPerformanceContext.php'
MJOB = CTRL + 'Mobility/MobilityJobController.php'
TEAM = 'app/Support/Performance/PerformanceTeam.php'
LISTS = ['tests/Feature/Performance/TeamScopeListsTest.php']
CLASS_ = ['tests/Feature/Performance/PerformanceTeamTest.php']
MOB = ['tests/Feature/Performance/TeamScopeMobilityTest.php']
FOLDER = ['tests/Feature/Performance']

UNSCOPED_REVIEWS = "DB::table('s_performance_reviews')->where('sub_institute_id', $tenant)->whereNull('deleted_at')"

M = [
    ('M01', 'filters: the departments on the reviews are the team\'s', OVW,
     "        $reviewDepartmentIds = $reviewsInReach()\n            ->whereNotNull('department_id')",
     "        $reviewDepartmentIds = " + UNSCOPED_REVIEWS + "   // MUTANT: not narrowed\n            ->whereNotNull('department_id')", LISTS),
    ('M02', 'filters: the managers named on the reviews are the team\'s', OVW,
     "        $managerIds = $reviewsInReach()\n            ->whereNotNull('manager_id')",
     "        $managerIds = " + UNSCOPED_REVIEWS + "   // MUTANT: not narrowed\n            ->whereNotNull('manager_id')", LISTS),
    ('M03', 'filters: the job roles on the reviews are the team\'s', OVW,
     "        $jobroles = $reviewsInReach()\n            ->whereNotNull('jobrole')",
     "        $jobroles = " + UNSCOPED_REVIEWS + "   // MUTANT: not narrowed\n            ->whereNotNull('jobrole')", LISTS),
    ('M04', 'filters: the employee picker is the team', OVW,
     "            ->when($team !== null, fn ($q) => $q->whereIn('id', $team))\n            ->orderBy('first_name')",
     "            // MUTANT: the picker is not narrowed\n            ->orderBy('first_name')", LISTS),
    ('M05', 'overview: the pending pay revisions are the team\'s', OVW,
     "            ->when($team !== null, fn ($q) => $q->whereIn('user_id', $team))\n            ->count();\n\n        $bonusPending = ",
     "            // MUTANT: not narrowed\n            ->count();\n\n        $bonusPending = ", LISTS),
    ('M06', 'overview: the pending bonuses are the team\'s', OVW,
     "            ->when($team !== null, fn ($q) => $q->whereIn('user_id', $team))\n            ->count();\n\n        return $this->performanceResponse([",
     "            // MUTANT: not narrowed\n            ->count();\n\n        return $this->performanceResponse([", LISTS),
    ('M07', 'feed: the goals of the team are in a line manager\'s feed', ACT,
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];",
     "    private const PERSON_ROW_TABLES = [\n        // MUTANT: no goal\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];", LISTS),
    ('M08', 'feed: the appraisals of the team are in a line manager\'s feed', ACT,
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];",
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        // MUTANT: no appraisal\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];", LISTS),
    ('M09', 'feed: the pay revisions of the team are in a line manager\'s feed', ACT,
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];",
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        // MUTANT: no pay revision\n        'bonus'        => 's_performance_bonus_awards',\n    ];", LISTS),
    ('M10', 'feed: the bonuses of the team are in a line manager\'s feed', ACT,
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        'bonus'        => 's_performance_bonus_awards',\n    ];",
     "    private const PERSON_ROW_TABLES = [\n        'goal'         => 's_performance_goals',\n        'appraisal'    => 's_performance_appraisals',\n        'compensation' => 's_performance_compensation_revisions',\n        // MUTANT: no bonus\n    ];", LISTS),
    ('M11', 'feed: a line manager keeps the entries of their own actions', ACT,
     "            $query->where(function ($q) use ($me, $tenant, $team) {\n                $q->where('l.user_id', $me)\n                    ->orWhereIn('l.review_id',",
     "            $query->where(function ($q) use ($me, $tenant, $team) {\n                $q->whereRaw('1 = 0')   // MUTANT: own actions are not in the feed\n                    ->orWhereIn('l.review_id',", LISTS),
    ('M12', 'depth cap of the reporting line is exactly 12 levels', TEAM,
     "        $frontier = [$managerId];\n\n        for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {",
     "        $frontier = [$managerId];\n\n        for ($level = 1; $level < self::MAX_DEPTH && $frontier !== []; $level++) {   // MUTANT: 11 levels", CLASS_),
    ('M13', 'depth cap of the department tree is exactly 12 levels', TEAM,
     "        if (ColumnExists::has('hrms_departments', 'parent_id')) {\n            for ($level = 1; $level <= self::MAX_DEPTH && $frontier !== []; $level++) {",
     "        if (ColumnExists::has('hrms_departments', 'parent_id')) {\n            for ($level = 1; $level < self::MAX_DEPTH && $frontier !== []; $level++) {   // MUTANT: 11 levels", CLASS_),
    ('M14', 'mobility: the hiring side of the job LIST is for the hiring manager only', MJOB,
     "            if (!$this->mobilityMaySeeHiringSide($context, $item)) {",
     "            if ($this->mobilityIsOrdinaryEmployee($context)) {   // MUTANT: the old rule in the list", MOB),
    ('M15', 'mobility: the hiring side of ONE job is for the hiring manager only', MJOB,
     "        if (!$this->mobilityMaySeeHiringSide($context, $job)) {",
     "        if ($this->mobilityIsOrdinaryEmployee($context)) {   // MUTANT: the old rule in the detail", MOB),
    ('M16', 'cycle detail: the completed count is the team\'s', CYC,
     "        $completed = $participants()->where('stage', 'completed')->count();",
     "        $completed = DB::table('s_performance_reviews')->where('cycle_id', $cycle->id)->whereNull('deleted_at')->where('stage', 'completed')->count();   // MUTANT: not narrowed", LISTS),
    ('M17', 'lists: everybody who is not a line manager is still narrowed to their own rows', TRAIT,
     "        if ($team === null) {\n            return $this->scopePerformanceToSelf($query, $context, $userColumn);\n        }",
     "        if ($team === null) {\n            return false;   // MUTANT: an Employee's list is not narrowed to their own rows\n        }", FOLDER),
    ('M18', 'the review detail tells a line manager "your team", not "your own review"', REV,
     "                ? $this->performanceOutsideTeam()\n                : $this->performanceError('You may only view your own review.', 403);",
     "                ? $this->performanceError('You may only view your own review.', 403)   // MUTANT: wrong sentence\n                : $this->performanceError('You may only view your own review.', 403);", FOLDER),
    ('M19', 'class: anybody who is not a line manager or HR reaches themself only', TEAM,
     "        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {\n            return [$callerId];\n        }",
     "        if (!SubjectAuthority::roleSatisfies($role, self::LINE_MANAGER_ROLES)) {\n            return null;   // MUTANT: everybody else reaches everybody\n        }", CLASS_),
    ('M20', 'class: a caller who cannot be named reaches nobody', TEAM,
     "        if ($caller === null) {\n            return [];\n        }",
     "        if ($caller === null) {\n            return null;   // MUTANT: a caller who cannot be named reaches everybody\n        }", CLASS_),
]


def sha(data):
    return hashlib.sha256(data).hexdigest()


def phpunit(args):
    run = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '-c', 'phpunit.xml'] + args, cwd=REPO, capture_output=True, text=True, timeout=1500)
    out = re.sub(r'\x1b\[[0-9;]*m', '', run.stdout + run.stderr)
    ok = re.search(r'OK \((\d+) tests?, (\d+) assertions?\)', out)
    bad = re.search(r'Tests: (\d+), Assertions: (\d+)(?:, Errors: (\d+))?(?:, Failures: (\d+))?', out)
    if ok:
        return 'SURVIVED', 'all %s tests passed' % ok.group(1)
    if bad:
        return 'KILLED', '%s tests, %s errors, %s failures' % (bad.group(1), bad.group(3) or 0, bad.group(4) or 0)
    return 'UNKNOWN', out.strip()[-200:].replace('\n', ' ')


wanted = sys.argv[1:]
for mid, guard, rel, old, new, args in M:
    if wanted and mid not in wanted:
        continue
    path = REPO + '/' + rel
    original = open(path, 'rb').read()
    before = sha(original)
    text = original.decode('utf-8')
    n = text.count(old)
    if n != 1:
        line = '%s | %s | NOT RUN: the text to mutate occurs %d times' % (mid, guard, n)
        print(line, flush=True)
        open(LOG, 'a').write(line + '\n')
        continue
    started = time.time()
    try:
        open(path, 'wb').write(text.replace(old, new).encode('utf-8'))
        lint = subprocess.run(['php', '-l', path], capture_output=True, text=True)
        if 'No syntax errors' not in lint.stdout:
            verdict, summary = 'INVALID', 'does not parse: ' + lint.stdout.strip()[:120]
        else:
            verdict, summary = phpunit(args)
            if verdict == 'SURVIVED' and args != FOLDER:
                v2, s2 = phpunit(FOLDER)
                verdict, summary = (v2 if v2 != 'SURVIVED' else 'SURVIVED'), 'focused test: ' + summary + '; whole Performance folder: ' + s2
    finally:
        open(path, 'wb').write(original)
    restored = 'yes' if sha(open(path, 'rb').read()) == before else 'NO !!!'
    line = '%s | %s | %s | %s | restored byte for byte: %s | %.0f s' % (mid, guard, verdict, summary, restored, time.time() - started)
    print(line, flush=True)
    open(LOG, 'a').write(line + '\n')
