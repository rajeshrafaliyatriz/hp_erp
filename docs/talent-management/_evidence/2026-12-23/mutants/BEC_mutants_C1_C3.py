REVIEW = "app/Http/Controllers/Api/Performance/PerformanceReviewController.php"
TRAIT = "app/Http/Controllers/Api/Performance/Concerns/ResolvesPerformanceContext.php"
WINDOW = ["tests/Feature/Performance/SelfReviewWindowTest.php"]

MUTANTS = [
    {
        "id": "C1-a",
        "guard": "the window itself: reviewWritableFields() no longer empties the list once the self-review stage is over",
        "file": REVIEW,
        "old": r'''        return $this->selfReviewIsClosedFor($context, $review) ? [] : $this->reviewFieldsOfCaller($context, $review);''',
        "new": r'''        // MUTANT C1-a: the window is gone
        return $this->reviewFieldsOfCaller($context, $review);''',
        "run": WINDOW,
    },
    {
        "id": "C1-b",
        "guard": "update() answers the closed review in its own sentence",
        "file": REVIEW,
        "old": r'''            if ($this->selfReviewIsClosedFor($context, $review)) {
                return $this->performanceError('Your self-review is closed: your manager has your review now.', 403, [
                    'ignored' => array_keys($validated),
                ]);
            }''',
        "new": r'''            // MUTANT C1-b: no sentence of its own for the closed review''',
        "run": WINDOW,
    },
    {
        "id": "C1-b2",
        "guard": "the closed answer names what was sent (`ignored`)",
        "file": REVIEW,
        "old": r'''                    'ignored' => array_keys($validated),''',
        "new": r'''                    'ignored' => [], // MUTANT C1-b2: what was sent is not named''',
        "run": WINDOW,
    },
    {
        "id": "C1-c",
        "guard": "show() asks who the caller is to the review, not what the stage lets them write (opening is not writing)",
        "file": REVIEW,
        "old": r'''        if ($this->reviewFieldsOfCaller($context, $row) === []) {''',
        "new": r'''        if ($this->reviewWritableFields($context, $row) === []) { // MUTANT C1-c''',
        "run": WINDOW,
    },
    {
        "id": "C1-d",
        "guard": "HR_ELEVATED keeps every key of their own review at every stage (the exemption in the shared predicate)",
        "file": TRAIT,
        "old": r'''            && (int) $ownerId === $callerId
            && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);''',
        "new": r'''            && (int) $ownerId === $callerId;
        // MUTANT C1-d: the exemption of HR is gone''',
        "run": WINDOW,
    },
    {
        "id": "C1-e",
        "guard": "the window closes AFTER the self-review stage, not at it",
        "file": REVIEW,
        "old": r'''            && ($review->stage ?? null) !== self::SELF_REVIEW_STAGE;''',
        "new": r'''            && ($review->stage ?? null) === self::SELF_REVIEW_STAGE; // MUTANT C1-e: inverted''',
        "run": WINDOW,
    },
    {
        "id": "C1-f",
        "guard": "the draft flag of a people manager's OWN review closes with the rest (the role gave it to them at every stage)",
        "file": REVIEW,
        "old": r'''        return $this->selfReviewIsClosedFor($context, $review) ? [] : $this->reviewFieldsOfCaller($context, $review);''',
        "new": r'''        $fields = $this->reviewFieldsOfCaller($context, $review);

        return $this->selfReviewIsClosedFor($context, $review) ? array_values(array_diff($fields, ['self_rating', 'self_comments'])) : $fields; // MUTANT C1-f: is_draft survives''',
        "run": WINDOW,
    },
    {
        "id": "C1-g",
        "guard": "the window is for the person the review is about, nobody else (the manager and a colleague are not told it is closed)",
        "file": REVIEW,
        "old": r'''        return $this->performanceIsOwnRecordOfNonHr($context, $review->user_id)
            && ($review->stage ?? null) !== self::SELF_REVIEW_STAGE;''',
        "new": r'''        return !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED) // MUTANT C1-g: everybody who is not HR
            && ($review->stage ?? null) !== self::SELF_REVIEW_STAGE;''',
        "run": WINDOW,
    },
    {
        "id": "C3-a",
        "guard": "self_comments has a limit",
        "file": REVIEW,
        "old": r'''            'self_comments'    => 'nullable|string|max:' . self::SELF_COMMENTS_LIMIT,''',
        "new": r'''            'self_comments'    => 'nullable|string', // MUTANT C3-a: no limit''',
        "run": WINDOW,
    },
    {
        "id": "C3-b",
        "guard": "the limit is refused in a plain sentence",
        "file": REVIEW,
        "old": r'''        ], $this->ratingMessages(['self_rating', 'manager_rating', 'overall_rating', 'potential_rating'], $scale) + [
            'self_comments.max' => 'Your comments can have at most ' . number_format(self::SELF_COMMENTS_LIMIT) . ' characters.',
        ]);''',
        "new": r'''        ], $this->ratingMessages(['self_rating', 'manager_rating', 'overall_rating', 'potential_rating'], $scale)); // MUTANT C3-b: no plain sentence''',
        "run": WINDOW,
    },
    {
        "id": "C3-c1",
        "guard": "the limit is exactly 5,000 (one too low)",
        "file": REVIEW,
        "old": r'''    private const SELF_COMMENTS_LIMIT = 5000;''',
        "new": r'''    private const SELF_COMMENTS_LIMIT = 4999; // MUTANT C3-c1''',
        "run": WINDOW,
    },
    {
        "id": "C3-c2",
        "guard": "the limit is exactly 5,000 (one too high)",
        "file": REVIEW,
        "old": r'''    private const SELF_COMMENTS_LIMIT = 5000;''',
        "new": r'''    private const SELF_COMMENTS_LIMIT = 5001; // MUTANT C3-c2''',
        "run": WINDOW,
    },
]
