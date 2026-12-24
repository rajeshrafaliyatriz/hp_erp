"""
BE-A mutant runner. One mutant at a time: apply a one-line break of a guard to a file, run the tests that must notice it, restore the file,
and prove the restore is byte for byte (sha256 against the copy taken before the first mutant).

usage: python BEA_mutants.py [ids...]      (no ids = all)
"""
import hashlib
import json
import os
import shutil
import subprocess
import sys
import time

REPO = "C:/Users/MILAN/Downloads/hp_erp"
SCR = "C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/bea"
OUT = SCR + "/BEA_mutant_results.json"

P = "app/Http/Controllers/Api/Performance/"
TRAIT = P + "Concerns/ResolvesPerformanceContext.php"
REVIEW = P + "PerformanceReviewController.php"
ACTIVITY = P + "PerformanceActivityController.php"
APPRAISAL = P + "PerformanceAppraisalController.php"
COMP = P + "PerformanceCompensationController.php"
BONUS = P + "PerformanceBonusController.php"
GOAL = P + "PerformanceGoalController.php"
OVERVIEW = P + "PerformanceOverviewController.php"
PROMO = "app/Http/Controllers/Api/Mobility/MobilityPromotionController.php"

T = "tests/Feature/Performance/"
MASK = T + "OwnReviewMaskEveryPathTest.php"
NOTES = T + "OwnReviewNotesAndAttachmentsTest.php"
PENDING = T + "OwnPendingRowsHiddenTest.php"
UPLOAD = T + "PerformanceAttachmentUploadTest.php"
TEAM = T + "TeamComparisonSmallGroupTest.php"
READY = T + "MobilityPromotionReadinessAccessTest.php"

# (id, defect, file, old text, new text, test file, description)
MUTANTS = [
    ("M01", "A1/A3", TRAIT, "        return $this->performanceWaitsForDecision($context);\n    }\n\n    /**\n     * A review row, or a list item",
     "        return false;\n    }\n\n    /**\n     * A review row, or a list item", MASK, "reviewIsHeldBack() never holds anything back (the rule off everywhere)"),
    ("M02", "A1", REVIEW, "return $this->reviewIsHeldBack($context, (int) $row->user_id, $item->stage) ? $this->withoutHeldBackReviewFields($listed) : $listed;",
     "return $listed;", MASK, "review_history is not masked"),
    ("M03", "A1", ACTIVITY, "if (is_array($changes) && $row->review_id && in_array((int) $row->review_id, $held, true)) {",
     "if (false) {", MASK, "activity entries keep the changes of a held-back review"),
    ("M04", "A1", ACTIVITY, "        if ($held === []) {\n            return [];\n        }\n\n        return DB::table('s_performance_activity_log')",
     "        if (true) {\n            return [];\n        }\n\n        return DB::table('s_performance_activity_log')", MASK, "audit entries with nothing left to show stay on the audit trail"),
    ("M05", "A1", ACTIVITY, "                if ($held !== []) {\n                    $any->orWhere(fn ($entry) => $entry->where('h.subject_type', 'calibration')",
     "                if (false) {\n                    $any->orWhere(fn ($entry) => $entry->where('h.subject_type', 'calibration')", MASK, "calibration entries stay in the subject's feed"),
    ("M06", "A1", REVIEW, "if ($this->reviewIsHeldBack($context, (int) ($review['employee']['id'] ?? 0), $review['stage'] ?? null)) {",
     "if (false) {", MASK, "narrative() sends the manager rating of the goals"),
    ("M07", "A1", GOAL, "&& $this->reviewIsHeldBack($context, (int) $row->user_id, $row->review_stage);", "&& false;", MASK, "goals list sends the manager rating and comment"),
    ("M08", "A1", GOAL, "$heldBack = $context !== null && ($row->review_stage ?? null) !== null\n            && $this->reviewIsHeldBack",
     "$heldBack = $context !== null\n            && $this->reviewIsHeldBack", MASK, "a goal that belongs to no review is held back too"),
    ("M09", "A1", TRAIT, "        return array_values(array_filter($changes, fn ($change) => !in_array($change['field'] ?? null, self::HELD_BACK_REVIEW_FIELDS, true)));",
     "        return array_values($changes);", MASK, "withoutHeldBackChanges() removes nothing"),
    ("M10", "A2", REVIEW, "                $query->whereRaw('NOT ' . $heldBack);", "                // mutant: no guard", MASK, "an own unfinished review matches a rating filter"),
    ("M11", "A2", REVIEW, "return $heldBack === null ? 'r.overall_rating' : DB::raw('CASE WHEN ' . $heldBack . ' THEN NULL ELSE r.overall_rating END');",
     "return 'r.overall_rating';", MASK, "the sort follows the hidden rating"),
    ("M12", "A2", TRAIT, "return sprintf(\"(%s.user_id = %d AND %s.stage <> 'completed')\", $alias, (int) $context['user_id'], $alias);",
     "return sprintf(\"(%s.user_id = %d)\", $alias, (int) $context['user_id'], $alias);", MASK, "a completed review of their own is hidden from the filter and the sort too"),
    ("M13", "A3", TRAIT, "            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);\n    }\n\n    /**\n     * Are the ratings",
     "            && $this->performanceIsOrdinaryEmployee($context);\n    }\n\n    /**\n     * Are the ratings", MASK, "a manager or department head is no longer held back from their own review (the old rule)"),
    ("M14", "A3", TRAIT, "            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);\n    }\n\n    /**\n     * Are the ratings",
     "            && true;\n    }\n\n    /**\n     * Are the ratings", MASK, "HR, executives and auditors are held back from their own review too"),
    ("M15", "A4", ACTIVITY, "        return $this->refuseUnlessReviewIsTheirs($context, $review, true) ?? $review;", "        return $review;", NOTES, "notes and attachments are open to any employee of the tenant again"),
    ("M16", "A4", ACTIVITY, "        $review = $this->reviewToRead($context, $reviewId);\n        if ($review instanceof JsonResponse) {\n            return $review;\n        }\n\n        $rows = DB::table('s_performance_attachments')",
     "        $review = $this->reviewToRead($context, $reviewId);\n        if (false) {\n            return $review;\n        }\n\n        $rows = DB::table('s_performance_attachments')", NOTES, "attachments() ignores the refusal"),
    ("M17", "A4", ACTIVITY, "        $review = $this->reviewToRead($context, $reviewId);\n        if ($review instanceof JsonResponse) {\n            return $review;\n        }\n\n        $noteType",
     "        $review = $this->reviewToRead($context, $reviewId);\n        if (false) {\n            return $review;\n        }\n\n        $noteType", NOTES, "notes() ignores the refusal"),
    ("M18", "A4", TRAIT, "$readable = $me > 0 && (int) $review->user_id === $me ? ['all'] : ['all', 'manager'];", "$readable = ['all', 'manager', 'hr', 'private'];", NOTES, "every visibility is readable"),
    ("M19", "A4", TRAIT, "$readable = $me > 0 && (int) $review->user_id === $me ? ['all'] : ['all', 'manager'];", "$readable = ['all', 'manager'];", NOTES, "the person the review is about reads the manager notes"),
    ("M20", "A4", TRAIT, "$notes->whereIn($prefix . 'visibility', $readable)->orWhere($prefix . 'author_id', $me);", "$notes->whereIn($prefix . 'visibility', $readable);", NOTES, "an author no longer reads their own private note"),
    ("M21", "A4", ACTIVITY, "if ($reading && $this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {", "if (false) {", NOTES, "auditors and executives cannot read notes and attachments"),
    ("M22", "A4", ACTIVITY, "        $this->restrictNotesToWhatCallerMayRead($counted, $context, $review);\n", "", NOTES, "notes() counts the notes the caller may not read"),
    ("M23", "A4", REVIEW, "            $this->restrictNotesToWhatCallerMayRead($query, $context, $row);\n", "", NOTES, "show() counts the notes the caller may not read"),
    ("M24", "A4", ACTIVITY, "            ->where('sub_institute_id', $context['sub_institute_id'])\n            ->whereNull('deleted_at')\n            ->find($reviewId);",
     "            ->where('sub_institute_id', $context['sub_institute_id'])\n            ->find($reviewId);", NOTES, "a removed review can still be read"),
    ("M25", "A5", APPRAISAL, "        $this->leaveOutOwnUndecidedRows($query, $context, 'a.user_id', 'a.status', self::DECIDED_STATUSES['appraisal']);\n", "", PENDING, "appraisals list sends the undecided rows"),
    ("M26", "A5", COMP, "        $this->leaveOutOwnUndecidedRows($query, $context, 'cr.user_id', 'cr.status', self::DECIDED_STATUSES['compensation']);\n", "", PENDING, "compensation list sends the undecided rows"),
    ("M27", "A5", BONUS, "        $this->leaveOutOwnUndecidedRows($query, $context, 'b.user_id', 'b.status', self::DECIDED_STATUSES['bonus']);\n", "", PENDING, "bonus list sends the undecided rows"),
    ("M28", "A5", TRAIT, "        'bonus'        => ['approved', 'paid'],", "        'bonus'        => ['approved'],", PENDING, "a paid bonus is not decided"),
    ("M29", "A5", REVIEW, "        $this->leaveOutOwnUndecidedRows($compQuery, $context, 'user_id', 'status', self::DECIDED_STATUSES['compensation']);\n", "", PENDING, "show() counts the undecided pay revisions"),
    ("M30", "A5", REVIEW, "        $this->leaveOutOwnUndecidedRows($bonusQuery, $context, 'user_id', 'status', self::DECIDED_STATUSES['bonus']);\n", "", PENDING, "show() counts the undecided bonuses"),
    ("M31", "A5", TRAIT, "$rows->where($ownerColumn, '<>', $me)->orWhereIn($statusColumn, $decided);", "$rows->where($ownerColumn, '=', $me)->orWhereIn($statusColumn, $decided);", PENDING, "the rule is turned round (hides other people's rows, shows own)"),
    ("M32", "A5", TRAIT, "        if (!$this->performanceWaitsForDecision($context)) {\n            return;\n        }\n\n        $me = (int) $context['user_id'];\n\n        $query->where(function ($rows)",
     "        $me = (int) $context['user_id'];\n\n        $query->where(function ($rows)", PENDING, "HR is held to the rule for their own undecided rows too"),
    ("M33", "A5", ACTIVITY, "foreach (self::DECIDED_TABLES as $type => $table) {", "foreach ([] as $type => $table) {", PENDING, "the feed tells the person about undecided appraisals, revisions and bonuses"),
    ("M34", "A6", ACTIVITY, "return in_array($found, self::ATTACHMENT_EXTENSIONS, true) ? $found : null;", "return strtolower($file->getClientOriginalExtension());", UPLOAD, "the extension on disk is the client's, any kind accepted"),
    ("M35", "A6", ACTIVITY, "private const ATTACHMENT_EXTENSIONS = ['pdf',", "private const ATTACHMENT_EXTENSIONS = ['php', 'html', 'pdf',", UPLOAD, "php and html are in the allow-list"),
    ("M36", "A6", ACTIVITY, "            if ($extension === null) {\n                return $this->performanceError('That kind of file", "            if (false) {\n                return $this->performanceError('That kind of file", UPLOAD, "no 422 for a refused kind"),
    ("M37", "A6", ACTIVITY, "        if ($found === 'txt' && strtolower($file->getClientOriginalExtension()) === 'csv') {\n            return 'csv';\n        }\n", "", UPLOAD, "a CSV is stored as .txt"),
    ("M38", "A6", ACTIVITY, "$stored = 'performance_attachments/' . $tenant . '/' . uniqid('perf_', true) . '.' . $extension;",
     "$stored = 'performance_attachments/' . $tenant . '/' . uniqid('perf_', true) . '.' . $file->getClientOriginalExtension();", UPLOAD, "the stored extension is the one in the client's file name"),
    ("M39", "A7", PROMO, "        if ($verdict !== SubjectAuthority::OK) {\n            return $this->mobilityError('You may only view your own promotion readiness.', 403);\n        }",
     "        if (false) {\n            return $this->mobilityError('You may only view your own promotion readiness.', 403);\n        }", READY, "readiness is open to every employee of the tenant again"),
    ("M40", "A7", PROMO, "$sid, SubjectAuthority::RECORD_READERS);", "$sid, SubjectAuthority::HR_ELEVATED);", READY, "the line-management roles are refused"),
    ("M41", "A7", PROMO, "$sid, SubjectAuthority::RECORD_READERS);", "$sid, ['administrator']);", READY, "only administrators (and the person) may read"),
    ("M42", "A8", OVERVIEW, "< self::MIN_RATED_PEOPLE_TO_COMPARE;", "< 0;", TEAM, "a one-person group still has an average"),
    ("M43", "A8", OVERVIEW, "        $small = !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)\n            && ", "        $small = true\n            && ", TEAM, "HR is refused the figures of a small group too"),
    ("M44", "A8", OVERVIEW, "&& (clone $rated)->distinct()->count('user_id') < self::MIN_RATED_PEOPLE_TO_COMPARE;", "&& $ratedCount < self::MIN_RATED_PEOPLE_TO_COMPARE;", TEAM, "reviews are counted, not people"),
    ("M45", "A8", OVERVIEW, "private const MIN_RATED_PEOPLE_TO_COMPARE = 3;", "private const MIN_RATED_PEOPLE_TO_COMPARE = 2;", TEAM, "the minimum is two people"),
    ("M46", "A8", OVERVIEW, "                'count' => $shown ? $inBand->count() : 0,", "                'count' => $ratedCount > 0 ? $inBand->count() : 0,", TEAM, "the band distribution of a small group is sent"),
    ("M47", "A1", TRAIT, "            ->where('user_id', (int) $context['user_id'])\n            ->where('stage', '<>', 'completed')\n            ->pluck('id')",
     "            ->where('stage', '<>', 'completed')\n            ->pluck('id')", MASK, "the feed holds back the unfinished reviews of the whole organisation from a manager, not only their own"),
    ("M48", "A5", ACTIVITY, "        $this->leaveOutWhatIsStillBeingDecided($actorQuery, $context, $tenant, $held);\n", "", PENDING, "the feed's actor options name the people behind undecided entries"),
    ("M49", "A5", ACTIVITY, "        $this->leaveOutWhatIsStillBeingDecided($moduleQuery, $context, $tenant, $held);\n", "", PENDING, "the feed's module options list the modules of undecided entries"),
]


def sha(path):
    return hashlib.sha256(open(path, "rb").read()).hexdigest()


def main():
    os.chdir(REPO)
    if sys.argv[1:2] == ["--check"]:
        bad = 0
        for mid, defect, path, old, new, test, what in MUTANTS:
            count = open(path, "rb").read().decode("utf-8").count(old)
            if count != 1:
                bad += 1
                print(mid, "old text found", count, "times in", path)
            if old == new:
                bad += 1
                print(mid, "does not change anything")
        print("checked", len(MUTANTS), "mutants,", bad, "problems")
        return

    wanted = set(sys.argv[1:])
    files = sorted({m[2] for m in MUTANTS})

    # a copy of every file a mutant touches, as it is NOW (the fixed code), and its fingerprint
    keep = SCR + "/BEA_fixed"
    os.makedirs(keep, exist_ok=True)
    before = {}
    for path in files:
        shutil.copyfile(path, keep + "/" + path.replace("/", "__"))
        before[path] = sha(path)

    results = []
    if os.path.exists(OUT):
        results = [r for r in json.load(open(OUT)) if not wanted or r["id"] not in wanted]

    for mid, defect, path, old, new, test, what in MUTANTS:
        if wanted and mid not in wanted:
            continue
        original = open(path, "rb").read()
        text = original.decode("utf-8")
        count = text.count(old)
        if count != 1:
            results.append({"id": mid, "defect": defect, "file": path, "test": test, "what": what, "outcome": "NOT APPLIED (old text found %d times)" % count})
            print(mid, "NOT APPLIED", count, flush=True)
            continue

        started = time.time()
        try:
            open(path, "wb").write(text.replace(old, new).encode("utf-8"))
            run = subprocess.run(
                ["php", "vendor/phpunit/phpunit/phpunit", "-c", "phpunit.xml", "--stop-on-failure", test],
                cwd=REPO, capture_output=True, text=True, timeout=900,
            )
            output = run.stdout + run.stderr
            failed_line = ""
            for line in output.splitlines():
                if line.startswith("Tests:") or "FAILURES" in line or "ERRORS" in line or line.startswith("OK"):
                    failed_line = line
            names = [line.strip() for line in output.splitlines() if line.strip()[:2] in ("1)", "2)")][:2]
            outcome = "KILLED" if run.returncode != 0 else "SURVIVED"
            results.append({
                "id": mid, "defect": defect, "file": path, "test": test, "what": what, "outcome": outcome,
                "first_failure": names[0] if names else "", "summary": failed_line.strip(), "seconds": round(time.time() - started, 1),
            })
        finally:
            open(path, "wb").write(original)

        restored = sha(path) == before[path]
        results[-1]["restored_exactly"] = restored
        print(mid, defect, results[-1]["outcome"], "restored" if restored else "!!! NOT RESTORED !!!", "|", what, flush=True)
        json.dump(results, open(OUT, "w"), indent=1)
        if not restored:
            print("STOPPING: a file was not restored", path, flush=True)
            break

    json.dump(results, open(OUT, "w"), indent=1)
    # final proof: every touched file equals its copy of the fixed code
    for path in files:
        same = sha(path) == before[path]
        print("FINAL", path, "identical to the fixed code" if same else "!!! DIFFERENT !!!", flush=True)


main()
