<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Support\AiModelClient;
use App\Domain\AI\Support\AiNotConfiguredException;
use App\Domain\AI\Support\AiQuotaExceededException;
use App\Domain\AI\Templates\DesignTemplateAiEditor;
use App\Domain\AI\Templates\OrganisationBranding;
use App\Domain\Gtm\Outreach\EmailLayout;
use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use App\Domain\Gtm\Outreach\EmailTemplates;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
        // 31 Dec 2026: the look of the organisation's outreach e-mail. Its `content` is a small JSON text (see EmailTemplates), not a drawing.
        'email' => 'Email templates',
    ];

    public function __construct(
        private readonly AiModelClient $models,
        private readonly DesignTemplateAiEditor $editor,
        private readonly OrganisationBranding $branding,
    ) {
    }

    // -----------------------------------------------------------------------
    // Email templates — the look of the organisation's outreach e-mail
    // -----------------------------------------------------------------------

    /**
     * Every e-mail template the organisation can see (its own and the ready-made samples) as the e-mail itself: HTML with the organisation's real logo and name, ready to be shown
     * in a small frame. Also which template Outreach uses now, so the gallery can say so. Saves nothing.
     */
    public function emailPreviews(Request $request)
    {
        try {
            $tenant = (int) $this->scope($request)->selectedInstituteId;
            $brand = $this->branding->for($tenant);
            $rows = DocumentTemplate::where('category', EmailTemplates::CATEGORY)
                ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhere(fn ($s) => $s->where('sub_institute_id', 0)->where('status', 'published')))
                ->get(['id', 'content']);
            $previews = [];
            foreach ($rows as $row) {
                $previews[$row->id] = EmailTemplates::sample($brand, EmailTemplates::parse($row->content));
            }

            return $this->success('Email previews built.', [
                'previews' => (object) $previews,
                'in_use_template_id' => EmailLayoutSettings::for($tenant)['template_id'],
                'designs' => collect(EmailLayout::DESIGNS)->map(fn (array $d, string $key) => ['key' => $key] + $d)->values()->all(),
                'default_accent' => EmailLayout::DEFAULT_ACCENT,
                'branding' => ['name' => $brand['institute_name'], 'logo_url' => $brand['logo_url']],
            ]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** All four designs in the colour and footer line being edited, so the editor's cards and its large preview come from one answer. Saves nothing. */
    public function emailPreview(Request $request)
    {
        try {
            $data = $request->validate(['accent' => 'nullable|string|max:7', 'footer_note' => 'nullable|string|max:'.EmailTemplates::NOTE_MAX]);
            $brand = $this->branding->for((int) $this->scope($request)->selectedInstituteId);
            $out = [];
            foreach (array_keys(EmailLayout::DESIGNS) as $key) {
                $out[$key] = EmailTemplates::sample($brand, ['design' => $key, 'accent' => EmailLayout::accent($data['accent'] ?? null), 'footer_note' => (string) ($data['footer_note'] ?? '')]);
            }

            return $this->success('Previews built.', ['designs' => $out]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * Chooses the e-mail template Outreach uses for this organisation (or, with null, goes back to the default look). Administrators only, because it changes what every contact of the
     * organisation receives. The template must be one the organisation may use: its own, or a published sample.
     */
    public function setEmailDefault(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
                return $this->failure('Only an administrator can choose the e-mail template used for Outreach.', 403);
            }
            $data = $request->validate(['template_id' => 'nullable|integer|min:1']);
            $tenant = (int) $scope->selectedInstituteId;
            $id = isset($data['template_id']) ? (int) $data['template_id'] : null;
            if ($id !== null) {
                $usable = DocumentTemplate::where('id', $id)->where('category', EmailTemplates::CATEGORY)
                    ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhere(fn ($s) => $s->where('sub_institute_id', 0)->where('status', 'published')))->exists();
                if (! $usable) {
                    return $this->failure('Email template not found.', 404);
                }
            }
            EmailLayoutSettings::setTemplate($tenant, $id);

            return $this->success($id === null ? 'Outreach goes back to the default e-mail look.' : 'Outreach now uses this e-mail template.', ['in_use_template_id' => $id]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** A save of an e-mail template must say no, in words, to a content that is not one. Anything else about the template is validated as for every category. */
    private function checkEmailContent(string $content): void
    {
        $problem = EmailTemplates::problem($content);
        if ($problem !== null) {
            throw ValidationException::withMessages(['content' => $problem]);
        }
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

    // -----------------------------------------------------------------------
    // Merge data — filling a template for one person
    // -----------------------------------------------------------------------

    /** The {{tokens}} a design can use. The preview and the print read the same list. */
    public function mergeFields(Request $request)
    {
        return $this->success('Merge fields resolved.', ['groups' => [
            ['key' => 'organisation', 'label' => 'Organisation', 'fields' => [
                ['token' => 'organisation_name', 'label' => 'Organisation name'],
                ['token' => 'organisation_address', 'label' => 'Address'],
                ['token' => 'organisation_email', 'label' => 'Email'],
                ['token' => 'organisation_phone', 'label' => 'Phone'],
                ['token' => 'organisation_website', 'label' => 'Website'],
                ['token' => 'organisation_logo', 'label' => 'Logo (image)'],
            ]],
            ['key' => 'employee', 'label' => 'Employee', 'fields' => [
                ['token' => 'employee_name', 'label' => 'Full name'],
                ['token' => 'employee_first_name', 'label' => 'First name'],
                ['token' => 'employee_last_name', 'label' => 'Last name'],
                ['token' => 'employee_no', 'label' => 'Employee number'],
                ['token' => 'designation', 'label' => 'Designation'],
                ['token' => 'department', 'label' => 'Department'],
                ['token' => 'employee_email', 'label' => 'Email'],
                ['token' => 'employee_mobile', 'label' => 'Mobile'],
                ['token' => 'employee_address', 'label' => 'Address'],
                ['token' => 'employee_photo', 'label' => 'Photo (image)'],
                ['token' => 'gender', 'label' => 'Gender'],
                ['token' => 'date_of_birth', 'label' => 'Date of birth'],
                ['token' => 'date_of_joining', 'label' => 'Date of joining'],
            ]],
            ['key' => 'document', 'label' => 'Document', 'fields' => [
                ['token' => 'document_date', 'label' => 'Issue date'],
                ['token' => 'reference_no', 'label' => 'Reference number'],
                ['token' => 'issued_by', 'label' => 'Issued by (name)'],
            ]],
        ], 'categories' => self::CATEGORIES]);
    }

    /** Employees to fill a template for. Organisation comes from the scope, never from input. */
    public function people(Request $request)
    {
        try {
            $q = trim((string) $request->query('q'));
            $query = DB::table('tbluser')
                ->where('sub_institute_id', $this->scope($request)->selectedInstituteId)
                ->where(fn ($w) => $w->whereNull('status')->orWhere('status', 1)->orWhere('status', '1'));
            if ($q !== '') {
                $query->where(fn ($w) => $w
                    ->where('first_name', 'like', "%{$q}%")->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('employee_no', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"));
            }

            $rows = $query->orderBy('first_name')->limit(30)
                ->get(['id', 'first_name', 'last_name', 'employee_no', 'jobtitle_id', 'department_id']);
            $jobs = DB::table('s_user_jobrole')->whereIn('id', $rows->pluck('jobtitle_id')->filter())->pluck('jobrole', 'id');
            $depts = DB::table('hrms_departments')->whereIn('id', $rows->pluck('department_id')->filter())->pluck('department', 'id');

            return $this->success('People resolved.', ['people' => $rows->map(fn ($u) => [
                'id' => $u->id,
                'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'employee_no' => (string) ($u->employee_no ?? ''),
                'designation' => (string) ($jobs[$u->jobtitle_id] ?? ''),
                'department' => (string) ($depts[$u->department_id] ?? ''),
            ])->all()]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** Values for every token, for one employee (optional) of the caller's organisation. */
    public function mergeData(Request $request)
    {
        try {
            $scope = $this->scope($request);
            $institute = $scope->selectedInstituteId;

            $org = DB::table('institute_detail')->where('sub_institute_id', $institute)->first();
            $setup = DB::table('school_setup')->where('id', $institute)->first(['SchoolName', 'Logo', 'Email', 'Mobile', 'ReceiptAddress']);
            $logo = trim((string) ($setup->Logo ?? '')) !== ''
                ? Storage::disk('digitalocean')->url('public/hp_logo/' . trim((string) $setup->Logo)) : '';

            $values = [
                'organisation_name' => (string) ($org->organization_name ?? $setup->SchoolName ?? ''),
                'organisation_address' => (string) ($org->address ?? $setup->ReceiptAddress ?? ''),
                'organisation_email' => (string) ($org->organization_email ?? $setup->Email ?? ''),
                'organisation_phone' => (string) ($org->organization_ph_no ?? $setup->Mobile ?? ''),
                'organisation_website' => (string) ($org->organization_website ?? ''),
                'organisation_logo' => $logo,
                'document_date' => now()->format('d M Y'),
                'reference_no' => (string) $request->query('reference_no', ''),
            ];
            foreach (['employee_name', 'employee_first_name', 'employee_last_name', 'employee_no', 'designation', 'department',
                'employee_email', 'employee_mobile', 'employee_address', 'gender', 'date_of_birth', 'date_of_joining', 'issued_by', 'employee_photo'] as $k) {
                $values[$k] = '';
            }

            $issuer = $scope->userId ? DB::table('tbluser')->where('id', $scope->userId)->first(['first_name', 'last_name']) : null;
            $values['issued_by'] = $issuer ? trim(($issuer->first_name ?? '') . ' ' . ($issuer->last_name ?? '')) : '';

            if ($personId = (int) $request->query('person_id')) {
                // Scoped to the caller's organisation: an id from another one resolves to nothing.
                $u = DB::table('tbluser')->where('id', $personId)->where('sub_institute_id', $institute)->first();
                if ($u) {
                    $job = $u->jobtitle_id ? DB::table('s_user_jobrole')->where('id', $u->jobtitle_id)->value('jobrole') : null;
                    $dept = $u->department_id ? DB::table('hrms_departments')->where('id', $u->department_id)->value('department') : null;
                    $fmt = fn ($d) => $d && $d !== '0000-00-00' ? date('d M Y', strtotime((string) $d)) : '';
                    $values = array_merge($values, [
                        'employee_name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                        'employee_first_name' => (string) ($u->first_name ?? ''),
                        'employee_last_name' => (string) ($u->last_name ?? ''),
                        'employee_no' => (string) ($u->employee_no ?? ''),
                        'designation' => (string) ($job ?? ''),
                        'department' => (string) ($dept ?? ''),
                        'employee_email' => (string) ($u->email ?? ''),
                        'employee_mobile' => (string) ($u->mobile ?? ''),
                        'employee_address' => trim(implode(', ', array_filter([$u->address ?? '', $u->city ?? '', $u->state ?? '']))),
                        'employee_photo' => trim((string) ($u->image ?? '')) !== ''
                            ? Storage::disk('digitalocean')->url('public/hp_user/' . trim((string) $u->image)) : '',
                        'gender' => (string) ($u->gender ?? ''),
                        'date_of_birth' => $fmt($u->birthdate ?? null),
                        'date_of_joining' => $fmt($u->joined_date ?? null),
                    ]);
                }
            }

            return $this->success('Merge data resolved.', ['values' => $values]);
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
            // sub_institute_id 0 is the platform: ready-made samples every organisation can copy.
            'is_sample' => (int) $t->sub_institute_id === 0,
            'created_at' => optional($t->created_at)->toDateTimeString(),
            'updated_at' => optional($t->updated_at)->toDateTimeString(),
        ];
        if ($withContent) {
            $row['content'] = $t->content;
        }

        return $row;
    }

    /** The caller's own template. Samples are not returned: they cannot be edited or deleted. */
    private function find(Request $request, $id): ?DocumentTemplate
    {
        return DocumentTemplate::forTenant($this->scope($request)->selectedInstituteId)->find($id);
    }

    /** The caller's own template, or a published platform sample (read-only uses: view, copy). */
    private function findReadable(Request $request, $id): ?DocumentTemplate
    {
        $institute = (int) $this->scope($request)->selectedInstituteId;

        return DocumentTemplate::where('id', $id)
            ->where(fn ($q) => $q->where('sub_institute_id', $institute)
                ->orWhere(fn ($s) => $s->where('sub_institute_id', 0)->where('status', 'published')))
            ->first();
    }

    public function index(Request $request)
    {
        try {
            $institute = (int) $this->scope($request)->selectedInstituteId;
            $query = DocumentTemplate::where(fn ($q) => $q->where('sub_institute_id', $institute)
                ->orWhere(fn ($s) => $s->where('sub_institute_id', 0)->where('status', 'published')))
                ->select(['id', 'sub_institute_id', 'name', 'category', 'description', 'status', 'version', 'syear', 'created_at', 'updated_at']);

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
            $t = $this->findReadable($request, $id);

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
            if (($data['category'] ?? null) === EmailTemplates::CATEGORY) {
                $this->checkEmailContent($data['content']);
            }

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
            // An e-mail template's content is checked whenever the content is sent, or when an existing template is moved into the e-mail category.
            if (($data['category'] ?? $t->category) === EmailTemplates::CATEGORY && (array_key_exists('content', $data) || ($data['category'] ?? $t->category) !== $t->category)) {
                $this->checkEmailContent($data['content'] ?? (string) $t->content);
            }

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
            // A deleted template can no longer be the one Outreach uses: Outreach goes back to the default look rather than keep pointing at nothing.
            if ($t->category === EmailTemplates::CATEGORY && EmailLayoutSettings::templateId((int) $t->sub_institute_id) === (int) $t->id) {
                EmailLayoutSettings::setTemplate((int) $t->sub_institute_id, null);
            }

            return $this->success('Template deleted.');
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function duplicate(Request $request, $id)
    {
        try {
            $scope = $this->scope($request);
            $t = $this->findReadable($request, $id);
            if (! $t) {
                return $this->failure('Template not found.', 404);
            }
            $fromSample = (int) $t->sub_institute_id === 0;

            $copy = DocumentTemplate::create([
                'sub_institute_id' => $scope->selectedInstituteId,
                // A copy of a sample keeps the sample's name; a copy of your own gets "(copy)".
                'name' => $fromSample ? $t->name : mb_substr($t->name . ' (copy)', 0, 255),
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
