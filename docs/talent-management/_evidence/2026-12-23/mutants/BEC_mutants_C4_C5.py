GOAL = "app/Http/Controllers/Api/Performance/PerformanceGoalController.php"
TRAIT = "app/Http/Controllers/Api/Performance/Concerns/ResolvesPerformanceContext.php"
GOALS = ["tests/Feature/Performance/OwnGoalManagerSideTest.php"]
WINDOW = ["tests/Feature/Performance/SelfReviewWindowTest.php"]
NOTES = ["tests/Feature/Performance/SubjectManagerOwnReviewNotesTest.php"]

UPDATE_BLOCK = r'''        $ignored = [];
        if ($this->performanceIsOwnRecordOfNonHr($context, $goal->user_id)) {
            $ignored = array_values(array_intersect(array_keys($validated), self::MANAGER_SIDE));
            $validated = array_diff_key($validated, array_flip($ignored));

            if ($ignored !== [] && $validated === []) {
                return $this->performanceError('You may not rate your own goal.', 403, ['ignored' => $ignored]);
            }
        }'''

DELETE_BLOCK = r'''        if ($this->performanceIsOwnRecordOfNonHr($context, $goal->user_id)) {
            return $this->performanceError('You may not delete your own goal.', 403);
        }'''

EXEMPTION = r'''            && (int) $ownerId === $callerId
            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);'''

MUTANTS = [
    {
        "id": "C4-a",
        "guard": "update() ignores the manager's side of one's own goal (the whole rule)",
        "file": GOAL,
        "old": UPDATE_BLOCK,
        "new": r'''        $ignored = []; // MUTANT C4-a: the rule for the manager's side of one's own goal is gone''',
        "run": GOALS,
    },
    {
        "id": "C4-b",
        "guard": "update() refuses (403 'You may not rate your own goal.') when nothing but the manager's side was sent",
        "file": GOAL,
        "old": r'''            if ($ignored !== [] && $validated === []) {
                return $this->performanceError('You may not rate your own goal.', 403, ['ignored' => $ignored]);
            }''',
        "new": r'''            // MUTANT C4-b: no refusal when only the manager's side was sent''',
        "run": GOALS,
    },
    {
        "id": "C4-c",
        "guard": "update() names what was ignored when it saved the rest",
        "file": GOAL,
        "old": r'''        return $this->performanceResponse($this->presentModel($tenant, $goal, $context), 'Goal updated', 200, $ignored ? ['ignored' => $ignored] : []);''',
        "new": r'''        return $this->performanceResponse($this->presentModel($tenant, $goal, $context), 'Goal updated', 200, []); // MUTANT C4-c: ignored is not named''',
        "run": GOALS,
    },
    {
        "id": "C4-d",
        "guard": "destroy() refuses to delete one's own goal",
        "file": GOAL,
        "old": DELETE_BLOCK,
        "new": r'''        // MUTANT C4-d: a manager may delete their own goal''',
        "run": GOALS,
    },
    {
        "id": "C4-e1",
        "guard": "update(): the rule is about the caller's OWN goal (a manager rating somebody else's goal is unchanged)",
        "file": GOAL,
        "old": r'''        if ($this->performanceIsOwnRecordOfNonHr($context, $goal->user_id)) {
            $ignored = array_values(''',
        "new": r'''        if ($this->performanceIsOwnRecordOfNonHr($context, $context['user_id'])) { // MUTANT C4-e1: every goal, not just their own
            $ignored = array_values(''',
        "run": GOALS,
    },
    {
        "id": "C4-e2",
        "guard": "destroy(): the rule is about the caller's OWN goal (a manager deleting somebody else's goal is unchanged)",
        "file": GOAL,
        "old": DELETE_BLOCK,
        "new": r'''        if ($this->performanceIsOwnRecordOfNonHr($context, $context['user_id'])) { // MUTANT C4-e2: every goal, not just their own
            return $this->performanceError('You may not delete your own goal.', 403);
        }''',
        "run": GOALS,
    },
    {
        "id": "C4-f",
        "guard": "the people who keep every key of their own goal are HR_ELEVATED (the exemption of HR is gone from the shared predicate)",
        "file": TRAIT,
        "old": EXEMPTION,
        "new": r'''            && (int) $ownerId === $callerId;
        // MUTANT C4-f: the exemption of HR is gone''',
        "run": GOALS,
    },
    {
        "id": "C4-g",
        "guard": "the exemption is HR_ELEVATED and not the wider people-managers tier (a manager is NOT exempt on their own goal)",
        "file": TRAIT,
        "old": EXEMPTION,
        "new": r'''            && (int) $ownerId === $callerId
            && !$this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS); // MUTANT C4-g: wrong tier''',
        "run": GOALS,
    },
    {
        "id": "C4-g2",
        "guard": "the same tier mutation, seen by the self-review window of C1",
        "file": TRAIT,
        "old": EXEMPTION,
        "new": r'''            && (int) $ownerId === $callerId
            && !$this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS); // MUTANT C4-g2: wrong tier''',
        "run": WINDOW,
    },
    {
        "id": "C4-h",
        "guard": "both halves of the manager's side are covered (the comment as well as the rating)",
        "file": GOAL,
        "old": r'''    private const MANAGER_SIDE = ['manager_rating', 'manager_comments'];''',
        "new": r'''    private const MANAGER_SIDE = ['manager_rating']; // MUTANT C4-h: the comment is left out''',
        "run": GOALS,
    },
    {
        "id": "C4-i",
        "guard": "store() takes no rating (unchanged): a creation that starts taking one is caught",
        "file": GOAL,
        "old": r'''            'user_id_target' => 'required|integer',
        ]);''',
        "new": r'''            'user_id_target' => 'required|integer',
            'manager_rating' => 'nullable|numeric|min:0|max:10', // MUTANT C4-i: create takes a rating
        ]);''',
        "run": GOALS,
    },
    {
        "id": "C5-a",
        "guard": "the person a review is about reads what was written for everybody and what they wrote, not what was written for managers (whatever their role)",
        "file": TRAIT,
        "old": r'''        $readable = $me > 0 && (int) $review->user_id === $me ? ['all'] : ['all', 'manager'];''',
        "new": r'''        $readable = ['all', 'manager']; // MUTANT C5-a: the subject reads what managers read''',
        "run": NOTES,
    },
]
