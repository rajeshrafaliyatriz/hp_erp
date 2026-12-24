"""The lead's own mutants, SECOND set (24 Dec 2026): the guards the cold review's findings added (CR-1 to CR-9) and the cycle detail's completed count that the first set found uncovered.
Same runner and rules as bet_my_mutants.py: the clean scratch tree D:/dev/push-scratch-bet with the final code, the text to change occurs EXACTLY once, byte copy + sha256, a deletion is a comment,
a survivor of its focused test file is run again against the whole Performance folder.

  python bet_my_mutants2.py            all
  python bet_my_mutants2.py N03 N12    some of them
"""
import hashlib
import re
import subprocess
import sys
import time

REPO = 'D:/dev/push-scratch-bet'
LOG = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/bet_my_mutants2.log'
CTRL = 'app/Http/Controllers/Api/'
REV = CTRL + 'Performance/PerformanceReviewController.php'
ACT = CTRL + 'Performance/PerformanceActivityController.php'
GOAL = CTRL + 'Performance/PerformanceGoalController.php'
CYC = CTRL + 'Performance/PerformanceCycleController.php'
TRAIT = CTRL + 'Performance/Concerns/ResolvesPerformanceContext.php'
MTRAIT = CTRL + 'Mobility/Concerns/ResolvesMobilityContext.php'
TEAM = 'app/Support/Performance/PerformanceTeam.php'
COLD = ['tests/Feature/Performance/TeamScopeColdReviewTest.php']
CLASS_ = ['tests/Feature/Performance/PerformanceTeamTest.php']
FOLDER = ['tests/Feature/Performance']

HR_ONLY = "    private const HR_ONLY_SUBJECTS = ['appraisal', 'compensation', 'bonus'];"
ARR = '\\ArrayObject'

M = [
    ('N01', 'feed: no appraisal, pay or bonus entry for a line manager', ACT, HR_ONLY, "    private const HR_ONLY_SUBJECTS = [];   // MUTANT: nothing is kept from a line manager's feed", COLD),
    ('N02', 'feed: the appraisal entries are kept from a line manager', ACT, HR_ONLY, "    private const HR_ONLY_SUBJECTS = ['compensation', 'bonus'];   // MUTANT", COLD),
    ('N03', 'feed: the pay-revision entries are kept from a line manager', ACT, HR_ONLY, "    private const HR_ONLY_SUBJECTS = ['appraisal', 'bonus'];   // MUTANT", COLD),
    ('N04', 'feed: the bonus entries are kept from a line manager', ACT, HR_ONLY, "    private const HR_ONLY_SUBJECTS = ['appraisal', 'compensation'];   // MUTANT", COLD),
    ('N05', 'feed: a goal entry that carries a review that names the manager is not in the feed', ACT,
     "                        $entry->whereNotIn('l.subject_type', array_keys(self::PERSON_ROW_TABLES))\n                            ->whereIn('l.review_id', function ($reviews) use ($me, $tenant, $team) {",
     "                        $entry->whereRaw('1 = 1')   // MUTANT: a goal entry that carries a named review is in the feed\n                            ->whereIn('l.review_id', function ($reviews) use ($me, $tenant, $team) {", COLD),
    ('N06', 'named manager: the sidebar lists this review only', REV, "            ->when($onlyNamed, fn ($q) => $q->where('r.id', $row->id))\n", "            // MUTANT: the whole history of the person\n", COLD),
    ('N07', 'named manager: no count of the person\'s pay revisions', REV, '        $compCount = $onlyNamed ? 0 : $compQuery->count();', '        $compCount = $compQuery->count();   // MUTANT', COLD),
    ('N08', 'named manager: no count of the person\'s bonuses', REV, '        $bonusCount = $onlyNamed ? 0 : $bonusQuery->count();', '        $bonusCount = $bonusQuery->count();   // MUTANT', COLD),
    ('N09', 'named manager: no count of the person\'s goals', REV, "        $goalCount = $onlyNamed ? 0 : DB::table('s_performance_goals')", "        $goalCount = DB::table('s_performance_goals')   // MUTANT", COLD),
    ('N10', 'named manager: the narrative carries no goal of the person', REV, "        $goals = $onlyNamed ? [] : DB::table('s_performance_goals')", "        $goals = DB::table('s_performance_goals')   // MUTANT", COLD),
    ('N11', 'named manager: no competency gap of the person (explain)', REV,
     "        if ($this->performanceReachesReviewOnlyByName($context, (int) ($review['employee']['id'] ?? 0), (int) ($review['manager_id'] ?? 0))) {\n            return $this->performanceOutsideTeam();\n        }",
     "        if (false) {   // MUTANT: explain is given to the manager who is only named\n            return $this->performanceOutsideTeam();\n        }", COLD),
    ('N12', 'a note or a file with no person is about the review\'s person', ACT,
     '            $personId = (int) ($row->user_id ?? 0) > 0 ? (int) $row->user_id : (int) ($review->user_id ?? 0);',
     '            $personId = (int) ($row->user_id ?? 0);   // MUTANT: no fallback to the review\'s person', COLD),
    ('N13', 'a row that names nobody is reached by those who reach everybody', TEAM,
     "        if ($reach === null) {\n            return true;\n        }\n\n        return $personId > 0 && in_array($personId, $reach, true);",
     "        if ($reach === null) {\n            return $personId > 0;   // MUTANT: a row about nobody is nobody's\n        }\n\n        return $personId > 0 && in_array($personId, $reach, true);", CLASS_),
    ('N14', 'a goal is not attached to a review of another organisation', GOAL,
     "        if (!empty($validated['review_id']) && !$review) {\n            return $this->performanceError('Review not found', 404);\n        }",
     "        if (false) {   // MUTANT: a foreign review id is stored\n            return $this->performanceError('Review not found', 404);\n        }", COLD),
    ('N15', 'only the people who keep the record name a review\'s manager or move its due date', REV,
     "        if ($this->performanceElevated($context, SubjectAuthority::RECORD_OWNERS)) {\n            $fields = array_merge($fields, ['due_date', 'manager_id']);",
     "        if ($this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {   // MUTANT: the old tier\n            $fields = array_merge($fields, ['due_date', 'manager_id']);", COLD),
    ('N16', 'the team is worked out once for a call', TRAIT,
     "        if ($memo instanceof " + ARR + " && isset($memo[$key])) {\n            return $memo[$key][0];\n        }",
     "        if (false) {   // MUTANT: nothing is remembered\n            return $memo[$key][0];\n        }", COLD),
    ('N17', 'the Mobility job list asks who the caller is once for a call', MTRAIT, "        if ($memo instanceof " + ARR + " && isset($memo['hiring-side'])) {", "        if (false) {   // MUTANT: asked once per job", COLD),
    ('N18', 'only the manager who does NOT reach the person is "only named"', TRAIT,
     '        return $callerId > 0 && $managerId === $callerId && !$this->performanceReaches($context, $personId);',
     '        return $callerId > 0 && $managerId === $callerId;   // MUTANT: every named manager is "only named"', COLD),
    ('N19', 'cycle detail: the completed count is the team\'s', CYC,
     "        $completed = $participants()->where('stage', 'completed')->count();",
     "        $completed = DB::table('s_performance_reviews')->where('cycle_id', $cycle->id)->whereNull('deleted_at')->where('stage', 'completed')->count();   // MUTANT: not narrowed", COLD),
    ('N20', 'a line manager\'s own actions stay in their feed', ACT,
     "            $query->where(function ($q) use ($me, $tenant, $team) {\n                $q->where('l.user_id', $me)\n                    // the review's own entries",
     "            $query->where(function ($q) use ($me, $tenant, $team) {\n                $q->whereRaw('1 = 0')   // MUTANT: own actions are not in the feed\n                    // the review's own entries", COLD),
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
