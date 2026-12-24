<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Support\AiModelClient;
use App\Domain\AI\Support\AiNotConfiguredException;
use App\Domain\AI\Support\AiQuotaExceededException;
use App\Domain\AI\Templates\DesignTemplateAiEditor;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Design templates — the visual (Craft.js) documents managed from Template
 * Management. Same contract as LMS K-12's document-templates API so one
 * gallery/designer codebase serves both products.
 *
 * The organisation is never read from input: it comes from the AiContextHydrator
 * scope, so a caller cannot name another organisation's rows.
 */
class AiDesignTemplateController extends AiController
{
    public const CATEGORIES = [
        'certificate' => 'Certificates',
        'id_card' => 'ID cards',
        'fees' => 'Fee receipts and notices',
        'admission' => 'Admission letters and forms',
        'exam' => 'Exam and result documents',
        'circular' => 'Circulars and notices',
        'ai' => 'AI templates',
        'general' => 'General documents',
    ];

    public function __construct(
        private readonly AiModelClient $models,
        private readonly DesignTemplateAiEditor $editor,
    ) {
    }

    /**
     * "Edit with AI": take the user's instruction and the current document, return the
     * changed document. Nothing is saved here — the caller applies it to the open editor
     * (or saves it) only once it has the result, so a failed or refused edit leaves the
     * template exactly as it was.
     */
    public function aiEdit(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $data = $request->validate([
                'instruction' => 'required|string|min:3|max:1000',
                'content' => 'required|string|max:400000',
            ]);

            $result = $this->editor->edit($this->models, $data['instruction'], $data['content'], $scope->selectedInstituteId, $scope->userId);

            return $this->success('Design updated.', $result);
        } catch (AiNotConfiguredException $e) {
            return $this->failure($e->getMessage(), 503);
        } catch (AiQuotaExceededException $e) {
            return $this->failure($e->getMessage(), 429);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // The model provider did not answer in time (seen: Gemini accepting the request and
            // sending nothing for 45 s). Nothing was changed; trying again usually works.
            report($e);

            return $this->failure('The AI service did not respond in time. Your template was not changed — please try again in a moment.', 504);
        } catch (\RuntimeException $e) {
            // The model's answer could not be used. Say so plainly; the document is untouched.
            return $this->failure($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    private function present(DocumentTemplate $t, bool $withContent = true): array
    {
        $row = [
            'id' => $t->id,
            'name' => $t->name,
            'category' => $t->category,
            'description' => $t->description,
            'status' => $t->status,
            'version' => $t->version,
            'syear' => $t->syear,
            'created_at' => optional($t->created_at)->toDateTimeString(),
            'updated_at' => optional($t->updated_at)->toDateTimeString(),
        ];
        if ($withContent) {
            $row['content'] = $t->content;
        }

        return $row;
    }

    private function find(Request $request, $id): ?DocumentTemplate
    {
        return DocumentTemplate::forTenant($this->scope($request)->selectedInstituteId)->find($id);
    }

    public function index(Request $request)
    {
        try {
            $query = DocumentTemplate::forTenant($this->scope($request)->selectedInstituteId)
                ->select(['id', 'name', 'category', 'description', 'status', 'version', 'syear', 'created_at', 'updated_at']);

            if ($c = $request->query('category')) {
                $query->where('category', $c);
            }
            if ($s = $request->query('status')) {
                $query->where('status', $s);
            }
            if ($q = trim((string) $request->query('q'))) {
                $query->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('description', 'like', "%{$q}%"));
            }

            return $this->success('Templates resolved.', [
                'templates' => $query->orderByDesc('updated_at')->get()->map(fn ($t) => $this->present($t, false))->all(),
                'categories' => self::CATEGORIES,
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function show(Request $request, $id)
    {
        try {
            $t = $this->find($request, $id);

            return $t ? $this->success('Template resolved.', ['template' => $this->present($t)])
                : $this->failure('Template not found.', 404);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function store(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $data = $request->validate([
                'name' => 'required|string|max:255',
                'category' => ['nullable', Rule::in(array_keys(self::CATEGORIES))],
                'description' => 'nullable|string|max:500',
                'content' => 'required|string',
                'status' => ['nullable', Rule::in(['draft', 'published', 'archived'])],
            ]);

            $t = DocumentTemplate::create([
                'sub_institute_id' => $scope->selectedInstituteId,
                'name' => $data['name'],
                'category' => $data['category'] ?? 'general',
                'description' => $data['description'] ?? null,
                'content' => $data['content'],
                'status' => $data['status'] ?? 'draft',
                'version' => 1,
                'created_by' => $scope->userId,
                'updated_by' => $scope->userId,
            ]);

            return $this->success('Template created.', ['template' => $this->present($t)], 201);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function update(Request $request, $id)
    {
        try {
            $scope = $this->scope($request);
            $t = $this->find($request, $id);
            if (! $t) {
                return $this->failure('Template not found.', 404);
            }

            $data = $request->validate([
                'name' => 'sometimes|required|string|max:255',
                'category' => ['sometimes', Rule::in(array_keys(self::CATEGORIES))],
                'description' => 'nullable|string|max:500',
                'content' => 'sometimes|required|string',
                'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            ]);

            DB::transaction(function () use ($t, $data, $scope) {
                // Snapshot what is being replaced so any save can be rolled back.
                DocumentTemplateVersion::create([
                    'document_template_id' => $t->id,
                    'sub_institute_id' => $t->sub_institute_id,
                    'name' => $t->name,
                    'content' => $t->content,
                    'version' => $t->version,
                    'created_by' => $scope->userId,
                ]);
                $t->fill($data);
                if (array_key_exists('content', $data)) {
                    $t->version = $t->version + 1;
                }
                $t->updated_by = $scope->userId;
                $t->save();
            });

            return $this->success('Template saved.', ['template' => $this->present($t->fresh())]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $t = $this->find($request, $id);
            if (! $t) {
                return $this->failure('Template not found.', 404);
            }
            $t->delete();

            return $this->success('Template deleted.');
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function duplicate(Request $request, $id)
    {
        try {
            $scope = $this->scope($request);
            $t = $this->find($request, $id);
            if (! $t) {
                return $this->failure('Template not found.', 404);
            }

            $copy = DocumentTemplate::create([
                'sub_institute_id' => $t->sub_institute_id,
                'name' => mb_substr($t->name . ' (copy)', 0, 255),
                'category' => $t->category,
                'description' => $t->description,
                'content' => $t->content,
                'status' => 'draft',
                'version' => 1,
                'syear' => $t->syear,
                'created_by' => $scope->userId,
                'updated_by' => $scope->userId,
            ]);

            return $this->success('Template duplicated.', ['template' => $this->present($copy, false)], 201);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function versions(Request $request, $id)
    {
        try {
            $t = $this->find($request, $id);
            if (! $t) {
                return $this->failure('Template not found.', 404);
            }

            $rows = $t->versions()->orderByDesc('version')->get(['id', 'version', 'name', 'created_at']);

            return $this->success('Versions resolved.', ['current_version' => $t->version, 'versions' => $rows->map(fn ($v) => [
                'id' => $v->id, 'version' => $v->version, 'name' => $v->name,
                'created_at' => optional($v->created_at)->toDateTimeString(),
            ])->all()]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function restore(Request $request, $id, $version)
    {
        try {
            $scope = $this->scope($request);
            $t = $this->find($request, $id);
            $v = $t ? $t->versions()->where('version', (int) $version)->first() : null;
            if (! $t || ! $v) {
                return $this->failure('Version not found.', 404);
            }

            DB::transaction(function () use ($t, $v, $scope) {
                DocumentTemplateVersion::create([
                    'document_template_id' => $t->id,
                    'sub_institute_id' => $t->sub_institute_id,
                    'name' => $t->name,
                    'content' => $t->content,
                    'version' => $t->version,
                    'created_by' => $scope->userId,
                ]);
                $t->content = $v->content;
                $t->name = $v->name;
                $t->version = $t->version + 1;
                $t->updated_by = $scope->userId;
                $t->save();
            });

            return $this->success('Version restored.', ['template' => $this->present($t->fresh())]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
