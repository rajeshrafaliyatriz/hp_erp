<?php

namespace App\Services\Lms\Content;

use App\Domain\AI\Core\Contracts\ContentWriter;
use App\Domain\AI\Configuration\ModuleDeepSeekModel;
use App\Services\DeepSeekService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns one pending competency (see G2gPendingCompetencySource) into a DRAFT course.
 *
 * What it does, in order, and nothing more:
 *   1. skips a competency a course already develops (nothing written, nothing generated);
 *   2. asks the AI for an outline, the same way the Build-with-AI screen does (same provider, same metering, same
 *      tenant model binding), and refuses to write anything if the outline has no slides;
 *   3. in ONE transaction, writes the course (`sub_std_map`, status 0 = draft, so learners never see it), its module
 *      and lessons (`chapter_master`, `content_master`), its settings (`lms_course_settings`) and the competency it
 *      develops (`course_competency_map`). Any failure rolls all of it back.
 *
 * It never publishes, never touches an existing course, and never runs on its own: it writes only when a caller (the
 * batch, or a person) invokes it. The Build-with-AI controller is untouched.
 */
class G2gContentWriter implements ContentWriter
{
    private const DEFAULT_SLIDES = 8;

    public function __construct(private readonly ?DeepSeekService $deepSeek = null)
    {
    }

    public function process(int $tenantId, array $item, bool $forceRecreate = false): array
    {
        $competencyId = (int) ($item['competency_id'] ?? 0);
        $departmentId = (int) ($item['department_id'] ?? 0);
        $name = trim((string) ($item['competency_name'] ?? ''));

        if ($tenantId <= 0 || $competencyId <= 0 || $departmentId <= 0 || $name === '') {
            return $this->result('failed', 'none', 'The item needs a competency and a department.');
        }

        // A course already develops this competency: leave it alone.
        $existing = DB::table('course_competency_map')
            ->where('sub_institute_id', $tenantId)
            ->where('competency_id', $competencyId)
            ->value('course_id');
        if ($existing && ! $forceRecreate) {
            return $this->result('completed', 'verified_existing', "A course (#{$existing}) already develops this competency.", (int) $existing);
        }

        try {
            $outline = $this->normalise($this->generate($tenantId, $item), self::DEFAULT_SLIDES);
        } catch (Throwable $e) {
            return $this->result('failed', 'none', 'The AI outline could not be generated: ' . $e->getMessage());
        }

        if ($outline['slides'] === []) {
            return $this->result('failed', 'none', 'The AI returned an outline with no slides, so nothing was saved.');
        }

        $title = $outline['title'] !== '' && $outline['title'] !== 'Untitled course' ? $outline['title'] : $name;

        $duplicate = DB::table('sub_std_map')
            ->where('sub_institute_id', $tenantId)
            ->where('display_name', $title)
            ->where('standard_id', $departmentId)
            ->whereNull('deleted_at')
            ->exists();
        if ($duplicate) {
            return $this->result('failed', 'none', "A course named \"{$title}\" already exists in that department, so nothing was saved.");
        }

        try {
            $courseId = DB::transaction(function () use ($tenantId, $item, $outline, $title, $departmentId, $competencyId) {
                return $this->save($tenantId, $item, $outline, $title, $departmentId, $competencyId);
            });
        } catch (Throwable $e) {
            return $this->result('failed', 'none', 'The course could not be saved (nothing was kept): ' . $e->getMessage());
        }

        return $this->result(
            'completed',
            'generated_content',
            "Created draft course #{$courseId} for \"{$name}\". It stays hidden until someone publishes it.",
            $courseId,
            ['competency_id' => $competencyId, 'course_title' => $title, 'slides' => count($outline['slides'])]
        );
    }

    /** The AI call. A method of its own so a test can replace it without a network. @return array<string,mixed> */
    protected function generate(int $tenantId, array $item): array
    {
        $deepSeek = $this->deepSeek ?? app(DeepSeekService::class);

        $model = null;
        try {
            $model = app(ModuleDeepSeekModel::class)->modelFor('lms_content_ai', $tenantId, ['lms_course_builder', 'lms_learning_catalog']);
        } catch (Throwable) {
            // The tenant has no binding: the provider default decides, as it does on the authoring screen.
        }

        return $deepSeek->chatJson(
            [
                ['role' => 'system', 'content' => 'You are an expert instructional designer and L&D specialist. '
                    . 'You design competency-based corporate training. Reply with a single JSON object and nothing else.'],
                ['role' => 'user', 'content' => $this->prompt($item, self::DEFAULT_SLIDES)],
            ],
            ['meter' => ['module' => 'lms_content_ai', 'institute' => $tenantId, 'related_type' => 'course_outline'], 'model' => $model]
        );
    }

    /** Same structure as the authoring screen's prompt, filled from the competency instead of a form. */
    protected function prompt(array $item, int $slideCount): string
    {
        $kasba = array_values(array_map(
            static fn ($k) => trim(($k['type'] ?? '') . ': ' . ($k['label'] ?? ''), ': '),
            (array) ($item['kasba'] ?? [])
        ));

        return json_encode([
            'instruction' => "You are an expert instructional designer and L&D specialist. "
                . "Create a structured {$slideCount}-slide course based on the provided context.",
            'input_variables' => [
                'departments' => [$item['department_name'] ?? '-'],
                'job_roles' => (array) ($item['jobrole_names'] ?? []) ?: ['-'],
                'capabilities_to_develop' => array_values(array_filter([
                    (string) ($item['competency_name'] ?? ''),
                    ...$kasba,
                ])) ?: ['-'],
                'competency_description' => $item['competency_description'] ?? '-',
                'proficiency' => isset($item['required_proficiency']) ? (string) $item['required_proficiency'] : '-',
                'preferred_title' => $item['competency_name'] ?? null,
            ],
            'output_format' => [
                'total_slides' => $slideCount,
                'bullet_points_per_slide' => '3-5 (under 40 words each)',
                'style' => 'Formal, structured, competency-based',
                'tone' => 'Direct, learner-led tone',
            ],
            'response_schema' => [
                'title' => 'string - the course title',
                'summary' => 'string - 2 sentence overview',
                'learning_objectives' => 'array of 3-5 strings',
                'slides' => 'array of exactly ' . $slideCount . ' objects, each '
                    . '{slide_number:int, title:string, bullets:array of 3-5 strings, speaker_notes:string}',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /** The same gap-filling the authoring screen applies to a model's JSON. @return array<string,mixed> */
    protected function normalise(array $outline, int $slideCount): array
    {
        $slides = $outline['slides'] ?? $outline['Slides'] ?? [];
        $slides = is_array($slides) ? $slides : [];

        $clean = [];
        foreach (array_values($slides) as $i => $slide) {
            if (! is_array($slide)) {
                continue;
            }
            $bullets = $slide['bullets'] ?? $slide['bullet_points'] ?? $slide['points'] ?? [];
            if (is_string($bullets)) {
                $bullets = array_filter(array_map('trim', explode("\n", $bullets)));
            }
            $clean[] = [
                'title' => (string) ($slide['title'] ?? 'Slide ' . ($i + 1)),
                'bullets' => array_values(array_map('strval', (array) $bullets)),
                'speaker_notes' => (string) ($slide['speaker_notes'] ?? $slide['notes'] ?? ''),
            ];
        }

        return [
            'title' => (string) ($outline['title'] ?? 'Untitled course'),
            'summary' => (string) ($outline['summary'] ?? ''),
            'slides' => $clean,
            'requested_slide_count' => $slideCount,
        ];
    }

    /** Runs inside the caller's transaction. Returns the new course id. */
    private function save(int $tenantId, array $item, array $outline, string $title, int $departmentId, int $competencyId): int
    {
        $now = now();
        $roleNames = array_values(array_filter((array) ($item['jobrole_names'] ?? [])));

        $courseId = (int) DB::table('sub_std_map')->insertGetId([
            'display_name' => $title,
            'standard_id' => $departmentId,
            'subject_category' => null,
            'subject_type' => 'Self-paced course',
            'jobrole' => $roleNames[0] ?? null,
            'sort_order' => 1,
            'status' => 0, // draft: hidden from learners until published
            'sub_institute_id' => $tenantId,
            'allow_grades' => 'Yes',
            'allow_content' => 'Yes',
            'elective_subject' => 'No',
            'add_content' => 'chapterwise',
            'created_at' => $now,
        ]);

        $chapterId = (int) DB::table('chapter_master')->insertGetId([
            'subject_id' => $courseId,
            'chapter_name' => 'Course content',
            'chapter_desc' => 'Generated from the competency "' . ($item['competency_name'] ?? '') . '".',
            'sort_order' => 1,
            'sub_institute_id' => $tenantId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sort = 0;
        foreach ($outline['slides'] as $slide) {
            $bullets = array_filter((array) $slide['bullets']);
            DB::table('content_master')->insert([
                'subject_id' => $courseId,
                'chapter_id' => $chapterId,
                'title' => $slide['title'],
                'description' => implode("\n", $bullets)
                    . ($slide['speaker_notes'] !== '' ? "\n\n" . $slide['speaker_notes'] : ''),
                'file_type' => 'link',
                'url' => null,
                'content_category' => 'Reading',
                'sort_order' => ++$sort,
                'sub_institute_id' => $tenantId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('lms_course_settings')->updateOrInsert(
            ['course_id' => $courseId],
            [
                'sub_institute_id' => $tenantId,
                'sequential_unlock' => 0,
                'description' => $outline['summary'] !== '' ? $outline['summary'] : null,
                'language' => 'English',
                'is_mandatory' => 0,
                'discussion_enabled' => 0,
                'visibility' => 'restricted',
                'restrict_departments' => json_encode([$departmentId]),
                'restrict_roles' => $roleNames ? json_encode($roleNames) : null,
                'issue_certificate' => 1,
                'recert_alerts' => 0,
                'enrollment_rule' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        DB::table('course_competency_map')->updateOrInsert(
            ['sub_institute_id' => $tenantId, 'course_id' => $courseId, 'competency_id' => $competencyId],
            [
                'proficiency_level' => ((int) ($item['required_proficiency'] ?? 0)) > 0 ? (int) $item['required_proficiency'] : 3,
                'is_primary' => 1,
                'updated_at' => $now,
            ]
        );

        return $courseId;
    }

    /** @return array<string,mixed> */
    private function result(string $status, string $action, string $message, ?int $courseId = null, array $extra = []): array
    {
        return array_merge([
            'status' => $status,
            'action' => $action,
            'content_id' => $courseId,
            'course_id' => $courseId,
            'message' => $message,
        ], $extra);
    }
}
