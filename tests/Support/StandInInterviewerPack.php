<?php

namespace Tests\Support;

/**
 * A stand-in for App\Services\Talent\CandidatePack in the scorecard tests (slice S4): the container hands it out wherever `app(CandidatePack::class)` is asked, so no test world has to build a
 * candidate's tests and sittings to get a pack. It answers the pack it was given for the interviewer audience, a copy with `audience` = hr for the HR audience, and records what it was asked.
 */
class StandInInterviewerPack
{
    /** @var list<array{0:int, 1:int, 2:string, 3:?int}> */
    public array $calls = [];

    /** @param  array<string, mixed>|null  $pack */
    public function __construct(private ?array $pack)
    {
    }

    /** @param  array<string, mixed>|null  $pack */
    public function use(?array $pack): void
    {
        $this->pack = $pack;
    }

    public function for(int $applicationId, int $tenantId, string $audience, ?int $viewerUserId = null): ?array
    {
        $this->calls[] = [$applicationId, $tenantId, $audience, $viewerUserId];

        if ($this->pack === null) {
            return null;
        }

        return ['audience' => $audience] + $this->pack;
    }

    /**
     * A pack with the pieces the scorecard code reads: the tests' competencies (none by default: the role has no map), the shortlist decision and the interviews.
     *
     * @param  list<array<string, mixed>>  $competencies
     * @return array<string, mixed>
     */
    public static function pack(int $applicationId, array $competencies = [], ?array $verdict = null): array
    {
        return [
            'pack_version' => 1,
            'generated_at' => '2027-03-10T10:00:00+00:00',
            'application' => [
                'id' => $applicationId, 'name' => 'Aarav Shah', 'job_title' => 'Mathematics Teacher', 'department' => 'Science', 'applied_on' => '2027-03-01', 'stage' => 'Interview',
                'profile' => ['experience' => '6 years', 'education' => 'M.Sc.', 'skills' => ['Algebra'], 'certifications' => [], 'current_location' => 'Surat', 'employment_type' => 'Full-Time'],
            ],
            'resume' => ['has_file' => false],
            'screening' => ['summary' => ['strengths' => [], 'gaps' => []]],
            'assessment' => [
                'rounds_total' => $competencies === [] ? 0 : 1, 'complete' => $competencies !== [],
                'rounds' => $competencies === [] ? [] : [[
                    'round_no' => 1, 'name' => 'Subject test', 'kind' => 'competency', 'state' => 'graded', 'band' => 'meets', 'competencies' => $competencies, 'probes' => [],
                ]],
            ],
            'verdict' => $verdict ?? ['value' => null, 'label' => 'No decision yet', 'reason' => null],
            'interviews' => [],
        ];
    }
}
