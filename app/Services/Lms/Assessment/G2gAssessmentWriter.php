<?php

namespace App\Services\Lms\Assessment;

use App\Domain\AI\Core\Contracts\ContentWriter;
use App\Services\Competency\AssessmentGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Turns one pending job role into a DRAFT competency assessment, through AssessmentGenerator. Never publishes. A role
 * that got a test since it was listed is left alone (nothing generated, nothing written).
 */
class G2gAssessmentWriter implements ContentWriter
{
    public function __construct(private readonly ?AssessmentGenerator $generator = null, private readonly int $actorId = 0)
    {
    }

    public function process(int $tenantId, array $item, bool $forceRecreate = false): array
    {
        $jobroleId = (int) ($item['jobrole_id'] ?? 0);
        if ($tenantId <= 0 || $jobroleId <= 0) {
            return ['status' => 'failed', 'action' => 'none', 'message' => 'The item needs a job role.', 'jobrole_id' => $jobroleId];
        }

        $existing = DB::table('competency_assessment_test')
            ->where('sub_institute_id', $tenantId)->where('jobrole_id', $jobroleId)->whereNull('deleted_at')->value('id');
        if ($existing && ! $forceRecreate) {
            return ['status' => 'completed', 'action' => 'verified_existing', 'message' => "A test (#{$existing}) already exists for this role.", 'jobrole_id' => $jobroleId, 'test_id' => (int) $existing];
        }

        $res = ($this->generator ?? app(AssessmentGenerator::class))->generate($tenantId, $this->actorId, $jobroleId);

        return [
            'status' => $res['status'],
            'action' => $res['status'] === 'completed' ? 'generated_assessment' : 'none',
            'message' => $res['message'],
            'jobrole_id' => $jobroleId,
            'test_id' => $res['test_id'],
            'questions_saved' => $res['questions_saved'],
            'questions_dropped' => $res['questions_dropped'],
        ];
    }
}
