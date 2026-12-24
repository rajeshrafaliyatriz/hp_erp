REVIEW = "app/Http/Controllers/Api/Performance/PerformanceReviewController.php"
ROWS = ["tests/Feature/Performance/ReviewRowSelfReviewFieldsTest.php"]

SCALE_LINE = r'''            'rating_scale'    => $scales[(int) $row->cycle_id] ?? RatingScale::DEFAULT_POINTS,'''
FLAG_LINE = r'''            'can_self_review' => $callerId > 0 && (int) $row->user_id === $callerId && $row->stage === self::SELF_REVIEW_STAGE,'''

MUTANTS = [
    {
        "id": "C2-a",
        "guard": "the points of the cycles are looked up for the whole page in one query (not once per row)",
        "file": REVIEW,
        "old": SCALE_LINE,
        "new": r'''            'rating_scale'    => $this->ratingScaleOf((int) $row->cycle_id), // MUTANT C2-a: one query per row''',
        "run": ROWS,
    },
    {
        "id": "C2-b",
        "guard": "a row with no cycle to look up is rated on five points",
        "file": REVIEW,
        "old": SCALE_LINE,
        "new": r'''            'rating_scale'    => $scales[(int) $row->cycle_id] ?? 10, // MUTANT C2-b: wrong default''',
        "run": ROWS,
    },
    {
        "id": "C2-c",
        "guard": "can_self_review needs the self-review stage",
        "file": REVIEW,
        "old": FLAG_LINE,
        "new": r'''            'can_self_review' => $callerId > 0 && (int) $row->user_id === $callerId, // MUTANT C2-c: any stage''',
        "run": ROWS,
    },
    {
        "id": "C2-d",
        "guard": "can_self_review needs the caller to be the person the review is about",
        "file": REVIEW,
        "old": FLAG_LINE,
        "new": r'''            'can_self_review' => $callerId > 0 && $row->stage === self::SELF_REVIEW_STAGE, // MUTANT C2-d: anybody''',
        "run": ROWS,
    },
    {
        "id": "C2-e",
        "guard": "the sidebar (show) carries the two keys",
        "file": REVIEW,
        "old": r'''        $base = $this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $this->ratingScalesOf([$row->cycle_id]));''',
        "new": r'''        $base = $this->presentRowFor($row, $context); // MUTANT C2-e: the sidebar carries neither''',
        "run": ROWS,
    },
    {
        "id": "C2-f",
        "guard": "the list (index) carries the two keys",
        "file": REVIEW,
        "old": r'''            $rows->map(fn ($row) => $this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $scales))->all(),''',
        "new": r'''            $rows->map(fn ($row) => $this->presentRowFor($row, $context))->all(), // MUTANT C2-f: the list carries neither''',
        "run": ROWS,
    },
    {
        "id": "C2-g",
        "guard": "exactly two keys are added (a third key is refused)",
        "file": REVIEW,
        "old": FLAG_LINE + r'''
        ];''',
        "new": FLAG_LINE + r'''
            'can_edit'        => true, // MUTANT C2-g: a third key
        ];''',
        "run": ROWS,
    },
    {
        "id": "C2-h",
        "guard": "rating_scale is a number, not text",
        "file": REVIEW,
        "old": SCALE_LINE,
        "new": r'''            'rating_scale'    => (string) ($scales[(int) $row->cycle_id] ?? RatingScale::DEFAULT_POINTS), // MUTANT C2-h: text''',
        "run": ROWS,
    },
    {
        "id": "C2-i",
        "guard": "can_self_review is a yes/no, not a number",
        "file": REVIEW,
        "old": FLAG_LINE,
        "new": r'''            'can_self_review' => (int) ($callerId > 0 && (int) $row->user_id === $callerId && $row->stage === self::SELF_REVIEW_STAGE), // MUTANT C2-i: a number''',
        "run": ROWS,
    },
]
