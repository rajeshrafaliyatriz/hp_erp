<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;

/**
 * A reporting manager or a department head reaches only the people of their own team (23 Dec 2026, the owner's "team nu"), on every route of the Performance centre that is about ONE person.
 *
 * Real requests over the real route table (the gates of the routes run), each caller against each person of the world (TeamScopeWorldTestCase): an administrator, HR, an executive and an auditor
 * (who reach everybody of the organisation, as before), a department head (Development, Platform, Platform QA), a reporting manager (a line three levels deep), another reporting manager, a
 * reporting manager with no team, and an Employee. What each caller must be answered is written below BY HAND, as the people say it, and not computed by the engine under test.
 *
 * The first test makes the table complete: every route under /api/performance has a line in ROUTES, so a route added tomorrow fails here until somebody says what it does about people.
 */
class TeamScopeRouteMatrixTest extends TeamScopeWorldTestCase
{
    /** What each person reaches by the TEAM rule, themself included. The administrator, HR, the executive and the auditor reach everybody of organisation 6 and are not in this table. */
    private const TEAM = [
        'meera' => ['meera', 'asha', 'ravi', 'nila'],
        'dhruv' => ['dhruv', 'dev1', 'plat1', 'qa1'],
        'maya'  => ['maya', 'omar'],
        'nina'  => ['nina'],
        'eve'   => ['eve'],
    ];

    /** The reviews that name the caller as their manager although their person is not in the caller's team (HR named Meera on Lena's review). */
    private const NAMED = ['meera' => ['lena']];

    private const EVERYBODY_READERS = ['adam', 'hema', 'xavier', 'arun'];

    private const CALLERS = ['adam', 'hema', 'xavier', 'arun', 'dhruv', 'meera', 'maya', 'nina', 'eve'];

    /**
     * One person of each kind of relation to a caller, each with a review and a goal: a direct report (Asha), a report three levels down (Nila), a manager (Meera, Dhruv: themselves), a person of a
     * headed department (Dev) and of a sub-department two levels below it (Qa), another manager's report (Omar), a person only a review's manager reaches (Lena), a person nobody's line reaches
     * (Eve), a person in a retired department (Ghost), HR (Hema), and a person of another organisation (Olga).
     */
    private const SUBJECTS = ['asha', 'nila', 'meera', 'dhruv', 'dev1', 'qa1', 'omar', 'lena', 'eve', 'ghost', 'hema', 'olga'];

    /** The same, a little shorter, for the ten routes about a review (each caller against each of them is a real request: 90 per route): the other kinds of person are in the tests of the notes and the goals. */
    private const REVIEW_SUBJECTS = ['asha', 'nila', 'meera', 'dev1', 'qa1', 'omar', 'lena', 'eve', 'olga'];

    /**
     * The routes the gate lets each caller through, by hand. `null` means no gate on the route.
     * (subject:people_managers is administrator, hr_manager, hr_executive, reporting_manager and department_head: since 24 Dec 2026 `advance` is on the same tier as the reminder and the goals, so a department head advances the reviews of their team; an executive and an auditor never.)
     */
    private const GATE = [
        'advance'  => ['adam', 'hema', 'meera', 'dhruv', 'maya', 'nina'],
        'reminder' => ['adam', 'hema', 'meera', 'dhruv', 'maya', 'nina'],
        'goals'    => ['adam', 'hema', 'meera', 'dhruv', 'maya', 'nina'],
    ];

    /**
     * Every route under /api/performance and what the team rule does about it.
     *   review    one person, through the id of their review      row   one person, through the id of a note, an attachment or a goal
     *   target    one person, named in the request body            list  people in a list or a feed        figure  a figure counted over people
     *   hr_only   the gate does not admit a reporting manager or a department head     own  not about people
     */
    private const ROUTES = [
        'GET api/performance/overview' => 'figure', 'GET api/performance/filters' => 'list', 'GET api/performance/team-comparison' => 'figure', 'GET api/performance/timeline' => 'figure',
        'GET api/performance/cycles' => 'figure', 'POST api/performance/cycles' => 'hr_only', 'GET api/performance/cycles/{id}' => 'figure', 'PUT api/performance/cycles/{id}' => 'hr_only',
        'POST api/performance/cycles/{id}/launch' => 'hr_only', 'POST api/performance/cycles/{id}/close' => 'hr_only', 'POST api/performance/cycles/{id}/reopen' => 'hr_only', 'DELETE api/performance/cycles/{id}' => 'hr_only',
        'GET api/performance/reviews/board' => 'list', 'POST api/performance/reviews/bulk' => 'hr_only', 'GET api/performance/reviews' => 'list', 'GET api/performance/reviews/{id}' => 'review',
        'GET api/performance/reviews/{id}/narrative' => 'review', 'GET api/performance/reviews/{id}/explain' => 'review', 'PUT api/performance/reviews/{id}' => 'review',
        'POST api/performance/reviews/{id}/advance' => 'review', 'POST api/performance/reviews/{id}/send-to-manager' => 'own', 'POST api/performance/reviews/{id}/reminder' => 'review',
        'DELETE api/performance/reviews/{id}' => 'hr_only',
        'GET api/performance/reviews/{reviewId}/notes' => 'review', 'POST api/performance/reviews/{reviewId}/notes' => 'review', 'PUT api/performance/notes/{id}' => 'row', 'DELETE api/performance/notes/{id}' => 'row',
        'GET api/performance/reviews/{reviewId}/attachments' => 'review', 'POST api/performance/reviews/{reviewId}/attachments' => 'review', 'DELETE api/performance/attachments/{id}' => 'row',
        'GET api/performance/goals' => 'list', 'POST api/performance/goals' => 'target', 'PUT api/performance/goals/{id}' => 'row', 'DELETE api/performance/goals/{id}' => 'row',
        'GET api/performance/appraisals' => 'list', 'POST api/performance/appraisals/bulk' => 'hr_only', 'POST api/performance/appraisals' => 'hr_only', 'PUT api/performance/appraisals/{id}' => 'hr_only',
        'PUT api/performance/appraisals/{id}/decision' => 'hr_only', 'DELETE api/performance/appraisals/{id}' => 'hr_only',
        'GET api/performance/compensation' => 'list', 'POST api/performance/compensation/bulk' => 'hr_only', 'POST api/performance/compensation' => 'hr_only', 'PUT api/performance/compensation/{id}' => 'hr_only',
        'PUT api/performance/compensation/{id}/decision' => 'hr_only', 'DELETE api/performance/compensation/{id}' => 'hr_only',
        'GET api/performance/bonus' => 'list', 'POST api/performance/bonus/bulk' => 'hr_only', 'POST api/performance/bonus' => 'hr_only', 'PUT api/performance/bonus/{id}' => 'hr_only',
        'PUT api/performance/bonus/{id}/decision' => 'hr_only', 'DELETE api/performance/bonus/{id}' => 'hr_only',
        'GET api/performance/calibration-sessions' => 'hr_only', 'GET api/performance/calibration-sessions/{id}/grid' => 'hr_only', 'POST api/performance/calibration-sessions' => 'hr_only',
        'PUT api/performance/calibration-sessions/{id}/calibrate' => 'hr_only', 'POST api/performance/calibration-sessions/{id}/lock' => 'hr_only', 'PUT api/performance/calibration-sessions/{id}' => 'hr_only',
        'DELETE api/performance/calibration-sessions/{id}' => 'hr_only',
        'GET api/performance/activity/filters' => 'list', 'GET api/performance/activity' => 'list',
        'GET api/performance/saved-views' => 'own', 'POST api/performance/saved-views' => 'own', 'PUT api/performance/saved-views/{id}' => 'own', 'DELETE api/performance/saved-views/{id}' => 'own',
    ];

    /** @var array<string, int> name => user id */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $this->id = [
            'adam' => $this->adam, 'hema' => $this->hema, 'xavier' => $this->xavier, 'arun' => $this->arun, 'dhruv' => $this->dhruv, 'meera' => $this->meera, 'maya' => $this->maya,
            'nina' => $this->nina, 'eve' => $this->eve, 'asha' => $this->asha, 'ravi' => $this->ravi, 'nila' => $this->nila, 'dev1' => $this->dev1, 'plat1' => $this->plat1, 'qa1' => $this->qa1,
            'ghost' => $this->ghost, 'omar' => $this->omar, 'lena' => $this->lena, 'olga' => $this->olga,
        ];
    }

    /* ------------------------------------------------------------------ helpers */

    /** One real request as a person (by the name the world gives them); the body is JSON. @param array<string, mixed> $body */
    private function asCaller(string $caller, string $method, string $uri, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->api($this->id[$caller], $method, '/performance' . $uri, $body);
    }

    private function gateAdmits(string $route, string $caller): bool
    {
        return !isset(self::GATE[$route]) || in_array($caller, self::GATE[$route], true);
    }

    /** Does the caller reach this person's records by being HR-level, by the team rule, or (only for a review) by being named as its manager? */
    private function reaches(string $caller, string $subject, bool $named = false): bool
    {
        return in_array($caller, self::EVERYBODY_READERS, true)
            || in_array($subject, self::TEAM[$caller] ?? [], true)
            || ($named && in_array($subject, self::NAMED[$caller] ?? [], true));
    }

    /** @param array<int, string> $failures */
    private function assertNoFailures(array $failures, string $what): void
    {
        $this->assertSame([], $failures, $what . ': ' . count($failures) . " answer(s) differ from the table:\n" . implode("\n", array_slice($failures, 0, 25)));
    }

    /* ------------------------------------------------------------------ the route table */

    public function test_every_route_under_performance_has_a_line_in_the_matrix_and_none_is_left_over(): void
    {
        $found = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (!str_starts_with($route->uri(), 'api/performance')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found[] = $method . ' ' . $route->uri();
            }
        }
        sort($found);
        $listed = array_keys(self::ROUTES);
        sort($listed);

        $this->assertSame([], array_values(array_diff($found, $listed)), 'a route with no line in the team-scope matrix: say what it does about people');
        $this->assertSame([], array_values(array_diff($listed, $found)), 'a line of the matrix for a route that does not exist');
    }

    public function test_the_gates_the_matrix_assumes_are_the_gates_the_routes_have(): void
    {
        $gates = ['advance' => 'subject:people_managers', 'reminder' => 'subject:people_managers', 'goals' => 'subject:people_managers'];
        $uris = ['advance' => 'POST /api/performance/reviews/1/advance', 'reminder' => 'POST /api/performance/reviews/1/reminder', 'goals' => 'POST /api/performance/goals'];

        foreach ($uris as $key => $line) {
            [$method, $uri] = explode(' ', $line);
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create($uri, $method));
            $this->assertContains($gates[$key], $route->gatherMiddleware(), $line);
        }
        foreach (['GET api/performance/reviews/{id}', 'PUT api/performance/reviews/{id}', 'GET api/performance/reviews/{reviewId}/notes', 'GET api/performance/reviews'] as $open) {
            [$method, $uri] = explode(' ', $open);
            $route = collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));
            $this->assertSame([], array_values(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && (str_starts_with($m, 'profile:') || str_starts_with($m, 'subject:')))), $open . ' has no role gate: the controller decides');
        }
    }

    /* ------------------------------------------------------------------ one person, through the id of their review */

    /** @return array<string, array{0: string, 1: string, 2: string}> the route key of the matrix, the HTTP method and a template of the path */
    public static function reviewRoutes(): array
    {
        return [
            'show'         => ['GET', '/reviews/%d', 'show'],
            'narrative'    => ['GET', '/reviews/%d/narrative', 'narrative'],
            'explain'      => ['GET', '/reviews/%d/explain', 'explain'],
            'update'       => ['PUT', '/reviews/%d', 'update'],
            'advance'      => ['POST', '/reviews/%d/advance', 'advance'],
            'reminder'     => ['POST', '/reviews/%d/reminder', 'reminder'],
            'notes read'   => ['GET', '/reviews/%d/notes', 'notes.get'],
            'notes write'  => ['POST', '/reviews/%d/notes', 'notes.post'],
            'files read'   => ['GET', '/reviews/%d/attachments', 'attachments.get'],
            'files write'  => ['POST', '/reviews/%d/attachments', 'attachments.post'],
        ];
    }

    /** What the caller is answered on one review route, by hand. */
    private function expectedOnReview(string $key, string $caller, string $subject): int
    {
        $gate = ['advance' => 'advance', 'reminder' => 'reminder'][$key] ?? null;
        if ($gate !== null && !$this->gateAdmits($gate, $caller)) {
            return 403;                                                   // the route's own gate, before the controller
        }
        if ($subject === 'olga') {
            return 404;                                                   // another organisation's review: not found, before any question of reach
        }

        $hrWrites = in_array($caller, ['adam', 'hema'], true);
        $reaches = $this->reaches($caller, $subject, true);

        return match ($key) {
            'show', 'narrative', 'notes.get', 'attachments.get' => $reaches ? 200 : 403,
            // the competency gap is the PERSON's record, not the review's: the manager who is only NAMED on a review of somebody outside their reach does not get it (CR-6, cold review 24 Dec 2026)
            'explain' => $this->reaches($caller, $subject) ? 200 : 403,
            'notes.post', 'attachments.post' => $hrWrites ? 201 : (in_array($caller, ['xavier', 'arun'], true) ? ($caller === $subject ? 201 : 403) : ($reaches ? 201 : 403)),   // an executive or an auditor writes only on their own review
            'update' => $hrWrites ? 200 : (($caller !== $subject && !in_array($caller, ['xavier', 'arun', 'eve'], true) && $reaches) ? 200 : 403),
            'advance' => $hrWrites ? 200 : (($caller !== $subject && $reaches) ? 200 : 403),
            'reminder' => $hrWrites ? 200 : ($reaches ? 200 : 403),
        };
    }

    /** @return array<string, mixed> */
    private function bodyFor(string $key): array
    {
        return match ($key) {
            'update' => ['manager_comments' => 'A comment from the matrix'],
            'notes.post' => ['body' => 'A note from the matrix', 'note_type' => 'comment'],
            'attachments.post' => ['file_name' => 'matrix.pdf', 'file_path' => 'performance_attachments/6/matrix.pdf'],
            default => [],
        };
    }

    public function test_every_caller_against_every_review_on_the_routes_about_a_review(): void
    {
        $failures = [];

        foreach (self::reviewRoutes() as $label => [$method, $template, $key]) {
            foreach (self::CALLERS as $caller) {
                foreach (self::REVIEW_SUBJECTS as $subject) {
                    $review = $this->reviewOf[$this->id[$subject]];
                    // every call starts from a review at the manager's stage, so the one before it does not change what the next may do
                    DB::table('s_performance_reviews')->where('id', $review)->update(['stage' => 'manager_review', 'status' => 'in_progress', 'deleted_at' => null]);

                    $status = $this->asCaller($caller, $method, sprintf($template, $review), $this->bodyFor($key))->getStatusCode();
                    $expected = $this->expectedOnReview($key, $caller, $subject);

                    if ($status !== $expected) {
                        $failures[] = sprintf('%-11s %-7s on the review of %-6s: answered %d, expected %d', $label, $caller, $subject, $status, $expected);
                    }
                }
            }
        }

        $this->assertNoFailures($failures, 'the routes about a review');
    }

    /* ------------------------------------------------------------------ one person, through the id of a note, an attachment or a goal */

    public function test_the_notes_and_the_attachments_of_somebody_else_are_changed_only_inside_the_callers_reach(): void
    {
        $failures = [];

        foreach (self::CALLERS as $caller) {
            foreach (self::SUBJECTS as $subject) {
                $subjectId = $this->id[$subject];
                $review = $this->reviewOf[$subjectId];
                $tenant = $subject === 'olga' ? self::OTHER_ORG : self::ORG;
                $note = DB::table('s_performance_notes')->insertGetId([
                    'sub_institute_id' => $tenant, 'review_id' => $review, 'user_id' => $subjectId, 'note_type' => 'comment', 'visibility' => 'all', 'body' => 'Written by HR',
                    'author_id' => $this->hema, 'author_name' => 'Hema Test', 'created_by' => $this->hema, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
                ]);
                $file = DB::table('s_performance_attachments')->insertGetId([
                    'sub_institute_id' => $tenant, 'review_id' => $review, 'user_id' => $subjectId, 'title' => 'Letter', 'file_name' => 'letter.pdf', 'file_path' => 'performance_attachments/6/letter.pdf',
                    'document_type' => 'other', 'uploaded_by' => $this->hema, 'uploaded_by_name' => 'Hema Test', 'created_by' => $this->hema, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
                ]);

                // the creator (HR, Hema), the administrator and a people manager who reaches the person change it; an executive, an auditor and an Employee do not; another organisation's is not found
                $creatorOrAdmin = in_array($caller, ['hema', 'adam'], true);
                // on the review that is ABOUT them a line manager changes only what they wrote themselves, like an Employee (24 Dec 2026, ClosureBe3OwnReviewWritesTest): they reach themself, and HR's note is not theirs
                $manager = in_array($caller, ['dhruv', 'meera', 'maya', 'nina'], true) && $caller !== $subject && $this->reaches($caller, $subject, true);
                $expected = $subject === 'olga' ? 404 : (($creatorOrAdmin || $manager) ? 200 : 403);

                foreach ([['PUT', '/notes/' . $note, ['body' => 'Edited']], ['DELETE', '/notes/' . $note, []], ['DELETE', '/attachments/' . $file, []]] as [$method, $uri, $body]) {
                    $status = $this->asCaller($caller, $method, $uri, $body)->getStatusCode();
                    if ($status !== $expected) {
                        $failures[] = sprintf('%-6s %-24s %-7s on the review of %-6s: answered %d, expected %d', $method, $uri, $caller, $subject, $status, $expected);
                    }
                    // put the row back for the next caller (a delete is a soft delete)
                    DB::table('s_performance_notes')->where('id', $note)->update(['deleted_at' => null, 'body' => 'Written by HR']);
                    DB::table('s_performance_attachments')->where('id', $file)->update(['deleted_at' => null]);
                }
            }
        }

        $this->assertNoFailures($failures, 'the routes about a note or an attachment');
    }

    public function test_the_goals_of_somebody_else_are_changed_and_created_only_inside_the_callers_reach(): void
    {
        $failures = [];

        foreach (self::CALLERS as $caller) {
            foreach (self::SUBJECTS as $subject) {
                $goal = $this->goalOf[$this->id[$subject]];
                $tenantOf = fn () => $subject === 'olga';
                DB::table('s_performance_goals')->where('id', $goal)->update(['deleted_at' => null, 'title' => 'Goal']);

                $passes = $this->gateAdmits('goals', $caller);
                $reaches = $this->reaches($caller, $subject);                       // goals are reached by the team only: being named on a review gives nothing here
                $hr = in_array($caller, ['adam', 'hema'], true);

                // create a goal FOR the person
                $created = $this->asCaller($caller, 'POST', '/goals', ['title' => 'A goal from the matrix', 'user_id_target' => $this->id[$subject]])->getStatusCode();
                $expectedCreate = !$passes ? 403 : ($tenantOf() ? 404 : ($reaches ? 201 : 403));
                if ($created !== $expectedCreate) {
                    $failures[] = sprintf('POST goals for %-6s by %-7s: answered %d, expected %d', $subject, $caller, $created, $expectedCreate);
                }

                // change it
                $updated = $this->asCaller($caller, 'PUT', '/goals/' . $goal, ['title' => 'Edited'])->getStatusCode();
                $expectedUpdate = !$passes ? 403 : ($tenantOf() ? 404 : ($reaches ? 200 : 403));
                if ($updated !== $expectedUpdate) {
                    $failures[] = sprintf('PUT goal of %-6s by %-7s: answered %d, expected %d', $subject, $caller, $updated, $expectedUpdate);
                }

                // remove it (a person who is not HR does not remove their OWN goal)
                $deleted = $this->asCaller($caller, 'DELETE', '/goals/' . $goal)->getStatusCode();
                $expectedDelete = !$passes ? 403 : ($tenantOf() ? 404 : ($hr ? 200 : (($reaches && $caller !== $subject) ? 200 : 403)));
                if ($deleted !== $expectedDelete) {
                    $failures[] = sprintf('DELETE goal of %-6s by %-7s: answered %d, expected %d', $subject, $caller, $deleted, $expectedDelete);
                }
            }
        }

        $this->assertNoFailures($failures, 'the routes about a goal');
    }

    /* ------------------------------------------------------------------ the routes a line manager is not admitted to, and the words of a refusal */

    public function test_the_routes_the_gate_keeps_from_a_line_manager_still_do(): void
    {
        $failures = [];
        $probe = ['POST api/performance/cycles' => [], 'PUT api/performance/cycles/{id}' => [], 'POST api/performance/cycles/{id}/launch' => [], 'POST api/performance/cycles/{id}/close' => [],
            'DELETE api/performance/cycles/{id}' => [], 'POST api/performance/reviews/bulk' => ['ids' => [1], 'action' => 'remind'], 'DELETE api/performance/reviews/{id}' => [],
            'POST api/performance/appraisals' => [], 'POST api/performance/compensation' => [], 'POST api/performance/bonus' => [], 'PUT api/performance/appraisals/{id}' => [],
            'GET api/performance/calibration-sessions' => [], 'GET api/performance/calibration-sessions/{id}/grid' => [], 'POST api/performance/calibration-sessions' => []];

        foreach ($probe as $line => $body) {
            [$method, $uri] = explode(' ', $line);
            $path = str_replace(['{id}', 'api/performance'], ['1', ''], $uri);
            foreach (['dhruv', 'meera', 'maya', 'nina', 'eve'] as $caller) {
                $status = $this->asCaller($caller, $method, $path, $body)->getStatusCode();
                if ($status !== 403) {
                    $failures[] = sprintf('%-45s %-6s answered %d, expected 403 at the gate', $line, $caller, $status);
                }
            }
        }

        $this->assertNoFailures($failures, 'the HR-only routes');
    }

    public function test_a_line_manager_outside_their_team_is_told_so_in_plain_words_and_nothing_is_written(): void
    {
        $review = $this->reviewOf[$this->dev1];       // Dhruv's person, not Meera's
        $before = [
            DB::table('s_performance_reviews')->where('id', $review)->first(),
            DB::table('s_performance_notes')->count(), DB::table('s_performance_attachments')->count(), DB::table('s_performance_goals')->count(),
            DB::table('s_performance_activity_log')->count(),
        ];

        $refused = [
            $this->asCaller('meera', 'GET', '/reviews/' . $review),
            $this->asCaller('meera', 'PUT', '/reviews/' . $review, ['manager_rating' => 1.5, 'manager_comments' => 'Not mine to rate']),
            $this->asCaller('meera', 'POST', '/reviews/' . $review . '/advance'),
            $this->asCaller('meera', 'POST', '/reviews/' . $review . '/reminder'),
            $this->asCaller('meera', 'GET', '/reviews/' . $review . '/notes'),
            $this->asCaller('meera', 'POST', '/reviews/' . $review . '/notes', ['body' => 'Not mine']),
            $this->asCaller('meera', 'GET', '/reviews/' . $review . '/attachments'),
            $this->asCaller('meera', 'POST', '/reviews/' . $review . '/attachments', ['file_name' => 'x.pdf', 'file_path' => 'x/x.pdf']),
            $this->asCaller('meera', 'POST', '/goals', ['title' => 'Not mine', 'user_id_target' => $this->dev1]),
            $this->asCaller('meera', 'PUT', '/goals/' . $this->goalOf[$this->dev1], ['title' => 'Not mine']),
            $this->asCaller('meera', 'DELETE', '/goals/' . $this->goalOf[$this->dev1]),
        ];

        foreach ($refused as $index => $response) {
            $this->assertSame(403, $response->getStatusCode(), 'request ' . $index);
            $this->assertSame('You can only open the records of the people in your team.', $response->json('message'), 'request ' . $index);
        }

        $this->assertEquals($before[0], DB::table('s_performance_reviews')->where('id', $review)->first(), 'the review is exactly as it was');
        $this->assertSame([$before[1], $before[2], $before[3], $before[4]], [
            DB::table('s_performance_notes')->count(), DB::table('s_performance_attachments')->count(), DB::table('s_performance_goals')->count(), DB::table('s_performance_activity_log')->count(),
        ], 'no note, attachment, goal or activity line was written');
    }

    public function test_another_organisation_is_a_404_before_the_question_of_the_team_and_for_everybody(): void
    {
        $olgasReview = $this->reviewOf[$this->olga];

        foreach (['adam', 'hema', 'xavier', 'arun', 'dhruv', 'meera', 'maya', 'nina', 'eve'] as $caller) {
            $this->assertSame(404, $this->asCaller($caller, 'GET', '/reviews/' . $olgasReview)->getStatusCode(), $caller . ' opening the review of a person of another organisation');
            $this->assertSame(404, $this->asCaller($caller, 'GET', '/reviews/' . $olgasReview . '/notes')->getStatusCode(), $caller . ' on its notes');
        }
        foreach (['adam', 'hema', 'dhruv', 'meera', 'maya', 'nina'] as $caller) {
            $response = $this->asCaller($caller, 'POST', '/goals', ['title' => 'Across the border', 'user_id_target' => $this->olga]);
            $this->assertSame(404, $response->getStatusCode(), $caller . ' naming a person of another organisation');
            $this->assertSame('Employee not found', $response->json('message'));
        }
        $this->assertSame(0, DB::table('s_performance_goals')->where('title', 'Across the border')->count());
    }

    public function test_a_goal_is_not_written_into_the_review_of_somebody_the_caller_does_not_reach(): void
    {
        // Meera may write a goal for Asha (her report); naming the review of Dev (Dhruv's) as the one it belongs to would put it in front of Dev and HR: refused, and nothing is written
        $before = DB::table('s_performance_goals')->count();
        $refused = $this->asCaller('meera', 'POST', '/goals', ['title' => 'Into Dev review', 'user_id_target' => $this->asha, 'review_id' => $this->reviewOf[$this->dev1]]);

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame('You can only open the records of the people in your team.', $refused->json('message'));
        $this->assertSame($before, DB::table('s_performance_goals')->count());

        // the review of Asha (her team) and the review that names her as its manager (Lena's) are hers to write into; HR may write into any
        $this->assertSame(201, $this->asCaller('meera', 'POST', '/goals', ['title' => 'Into Asha review', 'user_id_target' => $this->asha, 'review_id' => $this->reviewOf[$this->asha]])->getStatusCode());
        $this->assertSame(201, $this->asCaller('meera', 'POST', '/goals', ['title' => 'Into Lena review', 'user_id_target' => $this->asha, 'review_id' => $this->reviewOf[$this->lena]])->getStatusCode());
        $this->assertSame(201, $this->asCaller('hema', 'POST', '/goals', ['title' => 'Into Dev review', 'user_id_target' => $this->dev1, 'review_id' => $this->reviewOf[$this->dev1]])->getStatusCode());
    }

    public function test_the_manager_a_review_names_keeps_that_review_whoever_its_person_is_and_nothing_else_of_theirs(): void
    {
        // HR named Meera as the manager of Lena's review: the review, its notes, attachments and activity are Meera's; Lena's goals and everything else are not
        $review = $this->reviewOf[$this->lena];

        $this->assertSame(200, $this->asCaller('meera', 'GET', '/reviews/' . $review)->getStatusCode());
        $this->assertSame(200, $this->asCaller('meera', 'PUT', '/reviews/' . $review, ['manager_comments' => 'Mine to write'])->getStatusCode());
        $this->assertSame(201, $this->asCaller('meera', 'POST', '/reviews/' . $review . '/notes', ['body' => 'Mine'])->getStatusCode());
        $this->assertSame(200, $this->asCaller('meera', 'POST', '/reviews/' . $review . '/advance')->getStatusCode());
        $this->assertSame(403, $this->asCaller('meera', 'PUT', '/goals/' . $this->goalOf[$this->lena], ['title' => 'Not mine'])->getStatusCode(), 'the goals of the person stay out of reach');
        $this->assertSame(403, $this->asCaller('meera', 'POST', '/goals', ['title' => 'Not mine', 'user_id_target' => $this->lena])->getStatusCode());
        $this->assertSame(403, $this->asCaller('dhruv', 'GET', '/reviews/' . $review)->getStatusCode(), 'another department head is not the named manager');
    }
}
