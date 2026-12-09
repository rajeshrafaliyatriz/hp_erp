<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLmsIdentity;
use App\Http\Controllers\Controller;
use App\Services\Lms\CourseVersions;
use App\Services\Lms\LmsAudit;
use App\Support\MenuRight;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * COURSE VERSIONS AND THE PUBLISH GATE (S2, owner decision D1, 9 Dec 2026; register LMS-001, 005, 198). The rules are in App\Services\Lms\CourseVersions; this class is the door.
 *
 *   POST /api/lms/courses/{id}/publish          publish (or, with ?preview=1, a dry run); admin / HR or the Course Builder EDIT right
 *   GET  /api/lms/courses/{id}/versions         the version log of one course; the same people
 *   GET  /api/lms/learning/course-versions      the signed-in learner's own picture of every course they are on
 *   POST /api/lms/learning/courses/{id}/refresher   the learner re-opens THEIR OWN completed enrolment on a newer version
 *
 * WHO MAY AUTHOR. The routes carry `anyaccess:admin+hr,/module/lms/administration/course-builder@edit` (the same gate as PUT /lms/courses/{id}); the controller asks the same question again from
 * the caller's own token, so it still refuses when it is reached without the route (a test, a future route that forgets the middleware). The profile in a request is data, never a credential.
 *
 * IDENTITY comes from the token (ResolvesLmsIdentity): the organisation, the user and the profile are never read from the request. A course or an enrolment of another organisation answers 404.
 */
class LmsCourseVersionController extends Controller
{
    use ResolvesLmsIdentity;

    /** The page the Course Builder's rights are held on (the same link the PUT /lms/courses/{id} route names). */
    private const BUILDER_LINK = '/module/lms/administration/course-builder';

    public function __construct(private readonly CourseVersions $versions)
    {
    }

    /**
     * POST /api/lms/courses/{id}/publish
     *
     * Body (only when a material change is being published): change_note (5 to 500 characters), after_completion (none | refresher | require), due_in_days (1 to 365, default 30).
     * `?preview=1` answers the dry run and writes nothing.
     */
    public function publish(Request $request, $id)
    {
        [$identity, $refusal] = $this->author($request);
        if ($refusal) {
            return $refusal;
        }

        $dryRun = filter_var($request->query('preview', $request->input('preview', false)), FILTER_VALIDATE_BOOLEAN);

        $result = $this->versions->publish(
            $identity['sub_institute_id'],
            (int) $id,
            $identity['user_id'],
            $request->only(['change_note', 'after_completion', 'due_in_days']),
            $dryRun
        );

        return $this->respond($result, true);
    }

    /** GET /api/lms/courses/{id}/versions */
    public function versions(Request $request, $id)
    {
        [$identity, $refusal] = $this->author($request);
        if ($refusal) {
            return $refusal;
        }

        $history = $this->versions->history($identity['sub_institute_id'], (int) $id, $identity['user_id']);
        if ($history === null) {
            return response()->json(['status' => false, 'message' => 'Course not found'], 404);
        }

        return response()->json(['status' => true, 'data' => $history]);
    }

    /** GET /api/lms/learning/course-versions — the caller's own enrolments only; nothing here can be asked about anybody else. */
    public function learnerVersions(Request $request)
    {
        $identity = $this->lmsIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        return response()->json([
            'status' => true,
            'data' => $this->versions->learnerVersions($identity['sub_institute_id'], $identity['user_id']),
        ]);
    }

    /** POST /api/lms/learning/courses/{courseId}/refresher — the caller's own completed enrolment, and nobody else's: the user is the token's. */
    public function refresher(Request $request, $courseId)
    {
        $identity = $this->lmsIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = $identity['sub_institute_id'];
        $userId = $identity['user_id'];

        $result = $this->versions->takeRefresher($tenant, $userId, (int) $courseId, $userId);

        if ($result['ok']) {
            LmsAudit::record(
                $request,
                $tenant,
                $userId,
                'enrolment',
                $result['data']['enrolment_id'],
                'refresher_taken',
                ['from' => ['status' => 'completed', 'version' => $result['data']['from_version']], 'to' => ['status' => $result['data']['completed'] ? 'completed' : 'in-progress', 'version' => $result['data']['content_version']]],
                null
            );
        }

        return $this->respond($result, false);
    }

    // ------------------------------------------------------------------ private

    /**
     * The caller, when they may author courses (administrator or HR, or the EDIT right on the Course Builder page); otherwise the refusal to return.
     *
     * @return array{0: ?array{user:object, user_id:int, sub_institute_id:int, profile_name:string}, 1: ?JsonResponse}
     */
    private function author(Request $request): array
    {
        $identity = $this->lmsIdentity($request);
        if (! is_array($identity)) {
            return [null, $identity];
        }

        if ($this->lmsRoleMatches($identity['user'], ['admin', 'hr'])) {
            return [$identity, null];
        }

        $profileId = (int) ($identity['user']->user_profile_id ?? 0);
        try {
            $menuId = MenuRight::idForAccessLink(self::BUILDER_LINK);
            if ($profileId > 0 && $menuId !== null && MenuRight::can($profileId, (int) $menuId, $identity['sub_institute_id'], 'edit')) {
                return [$identity, null];
            }
        } catch (\Throwable) {
            // a database without the rights tables grants nothing
        }

        return [null, response()->json(['status' => false, 'message' => 'Your profile is not permitted to publish courses.'], 403)];
    }

    /**
     * The service's answer as this API's JSON. A dry run also carries its four headline keys at the top level (`changed`, `completed_learners`, `lesson_count`, `version_next`), as the
     * spec describes them, with everything in `data`.
     *
     * @param  array<string,mixed>  $result
     */
    private function respond(array $result, bool $mirror)
    {
        if (! $result['ok']) {
            return response()->json(['status' => false, 'message' => $result['message']] + ($result['errors'] ? ['errors' => $result['errors']] : []), $result['http']);
        }

        $body = ['status' => true, 'message' => $result['message']];
        if ($mirror && isset($result['data']['version_next'])) {
            $body += array_intersect_key($result['data'], array_flip(['changed', 'completed_learners', 'lesson_count', 'version_next']));
        }

        return response()->json($body + ['data' => $result['data']], $result['http']);
    }
}
