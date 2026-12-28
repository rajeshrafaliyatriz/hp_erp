<?php

namespace App\Http\Controllers\Api\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\ResumeStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * HR'S SIGNED LINK TO A CANDIDATE'S RESUME (Talent interviewer programme, wave 4, slice S8b, 26 Dec 2026).
 *
 *   GET api/talent/applications/{id}/resume-link   -> `{status: 1, data: {url, expires_at, file_name}}`
 *
 * WHY. Every HR screen that opened a resume used the stored address, which only works while the file is public-read. With a signed address (5 minutes, made on the server) the files CAN be
 * made private without breaking HR's screens: the screens ask here first and open what they are given, and fall back to the stored address only on a server that has no such route.
 *
 * Behind `profile:admin,hr,recruiter` (routes/talent_assessment.php); an employee is refused before this class runs. The organisation is the token owner's and nothing in the request can
 * change it, and the key that is signed is made HERE from the application row (ResumeStore::keyOf), never from anything the request says: an application of another organisation, a deleted
 * one and a number that is not an application all answer the SAME 404; an application with no file on the store answers a 404 with a plain sentence. Never a 500.
 *
 * EVERY address handed out is a typed audit line `recruitment.candidate_resume_opened` (who, when, the application's number; never a name and never the address). A GET is not seen by the audit
 * floor (it records changes), so this class writes the line itself, and only when an address was really handed out. A failed audit write never takes the resume away from the person who needs it
 * (every Talent type fails open): it is reported and the address is still given.
 */
class ApplicationResumeLinkController extends Controller
{
    use ResolvesTalentContext;

    /** An address and a candidate's details must not be kept by a browser cache or a proxy. */
    private const NO_STORE = 'no-store, private';

    public function __construct(private readonly ResumeStore $store)
    {
    }

    /** GET /api/talent/applications/{id}/resume-link */
    public function show(Request $request, int $id): JsonResponse
    {
        $context = $this->talentContext($request);

        if (! is_array($context)) {
            return $context;
        }

        $tenant = (int) $context['sub_institute_id'];

        if (! RecordSchema::hasTable('talent_job_applications')) {
            return $this->fail('Application not found.', 404);
        }

        $application = DB::table('talent_job_applications')
            ->where('id', $id)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first(['id', 'resume_path']);

        if (! $application) {
            return $this->fail('Application not found.', 404);
        }

        $link = $this->store->signedUrl($application->resume_path ?? null);

        if ($link === null) {
            return $this->fail('The resume could not be opened. It may not be on file.', 404);
        }

        $this->audit($tenant, (int) $application->id, $context['user_id'] === null ? null : (int) $context['user_id']);

        return response()->json([
            'status' => 1,
            'data' => [
                'url' => $link['url'],
                'expires_at' => $link['expires_at'],
                'file_name' => basename((string) ResumeStore::keyOf($application->resume_path)),
            ],
        ], 200)->header('Cache-Control', self::NO_STORE);
    }

    /** One typed line: who opened which application's resume. The application's number is the only thing about the candidate it carries. */
    private function audit(int $tenant, int $applicationId, ?int $actorId): void
    {
        try {
            Audit::event('recruitment.candidate_resume_opened')
                ->tenant($tenant)
                ->actor($actorId)
                ->subject('job_application', $applicationId)
                ->with(['application_id' => $applicationId])
                ->write();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function fail(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message, 'data' => null], $code)->header('Cache-Control', self::NO_STORE);
    }
}
