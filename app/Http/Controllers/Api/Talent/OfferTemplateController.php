<?php

namespace App\Http\Controllers\Api\Talent;

use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\OfferLetterMarkup;
use App\Services\Talent\OfferLetterRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Administration > Templates: the offer letter text of the caller's organisation (22 Dec 2026, Offer templates; contract: Docs/talent-management/OFFER-TEMPLATES-CONTRACT.md).
 *
 * WHO MAY DO WHAT is decided by the routes (routes/api.php): reading is `subject:hr_elevated` (administrator, HR, executive, auditor may look), writing is
 * `subject:record_owners` (administrator and HR only) because a template changes what candidates receive. This class decides nothing about roles; it decides WHOSE rows:
 *
 *   - the organisation is the token owner's (resolveApiIdentity), never a request field, and every query below carries it. A template of another organisation is a 404 on
 *     show, update, archive and restore, never a 403: the answer must not confirm that the id exists somewhere else;
 *   - `created_by` is the token owner, never `created_by`/`user_id` from the request body.
 *
 * WHAT IS STORED. `html_content` is canonical safe HTML produced by OfferLetterMarkup::toHtml() from the text the author wrote; the editor gets the text back through
 * toBody(). The author never submits HTML, so there is nothing to sanitise on the way in and nothing to trust on the way out (the renderer sanitises again anyway).
 *
 * There is no delete. Archiving (`status` 0) hides a template from the offer picker only: an offer that already chose it keeps rendering from it. Editing changes only the
 * letters made afterwards; a letter already sent is a stored PDF and never changes. The table has no `deleted_at` and no version column (checked with SHOW COLUMNS on dev
 * and live), which is why neither exists here.
 */
class OfferTemplateController extends Controller
{
    use ResolvesTalentContext;

    /** talent_offer_templates.module_name of every template made here. */
    public const MODULE = 'offer_letter';

    public const MAX_TITLE = 191;

    public const MAX_BODY = 20000;

    /**
     * GET /api/talent/admin/offer-templates
     * Every template of the organisation, active ones first (then by sort_order, then title).
     */
    public function index(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $rows = DB::table('talent_offer_templates')
            ->where('sub_institute_id', $sid)
            ->get(['id', 'title', 'status', 'sort_order', 'created_by', 'updated_at']);

        // one grouped query for how many offers chose each template; template_id is a varchar on talent_offers
        $usage = DB::table('talent_offers')
            ->where('sub_institute_id', $sid)
            ->whereNotNull('template_id')
            ->groupBy('template_id')
            ->selectRaw('template_id, COUNT(*) as used')
            ->pluck('used', 'template_id');

        $authors = $this->authorNames($sid, $rows->pluck('created_by')->filter()->unique()->all());

        $data = $rows->map(fn ($row) => [
            'id'              => (int) $row->id,
            'title'           => (string) $row->title,
            'status'          => $this->statusName($row->status),
            'sort_order'      => $row->sort_order === null ? 0 : (int) $row->sort_order,
            'used_by_offers'  => (int) ($usage[(string) $row->id] ?? 0),
            'updated_at'      => $row->updated_at,
            'created_by_name' => $row->created_by ? ($authors[(int) $row->created_by] ?? null) : null,
        ])->all();

        usort($data, fn (array $a, array $b) => [$a['status'] === 'active' ? 0 : 1, $a['sort_order'], mb_strtolower($a['title']), $a['id']]
            <=> [$b['status'] === 'active' ? 0 : 1, $b['sort_order'], mb_strtolower($b['title']), $b['id']]);

        return $this->talentResponse($data, 'Templates retrieved successfully!');
    }

    /** GET /api/talent/admin/offer-templates/placeholders: the details a letter can carry. */
    public function placeholders(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $data = [];
        foreach (OfferLetterMarkup::PLACEHOLDERS as $key => $meta) {
            $data[] = ['key' => $key, 'token' => '{' . $key . '}', 'label' => $meta['label'], 'sample' => $meta['sample']];
        }

        return $this->talentResponse($data, 'Success');
    }

    /** GET /api/talent/admin/offer-templates/{id} */
    public function show(Request $request, $id): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $row = $this->findOwn($context['sub_institute_id'], $id);

        return $row === null ? $this->notFound() : $this->talentResponse($this->present($row), 'Success');
    }

    /**
     * POST /api/talent/admin/offer-templates/preview
     * The WHOLE letter (the real view) with the sample values, for an iframe `srcdoc`. Writes nothing.
     */
    public function preview(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make(['body' => $request->input('body')], [
            'body' => ['required', 'string', 'max:' . self::MAX_BODY],
        ], ['body.required' => 'Write the letter text first.', 'body.string' => 'Write the letter text first.', 'body.max' => 'The letter text is too long (the limit is ' . number_format(self::MAX_BODY) . ' characters).']);
        if ($validator->fails()) {
            return $this->talentError($validator->errors()->first(), 422);
        }

        $body = (string) $request->input('body');
        if (OfferLetterMarkup::toHtml($body) === '') {
            return $this->talentError('Write the letter text first.', 422);
        }

        return $this->talentResponse(OfferLetterRenderer::preview($body), 'Success');
    }

    /** POST /api/talent/admin/offer-templates */
    public function store(Request $request): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $input = $this->cleanInput($request);
        $problem = $this->validationProblem($input, true) ?? $this->titleTaken($sid, $input['title'], null) ?? $this->bodyProblem($input['body']);
        if ($problem !== null) {
            return $problem;
        }

        $now = now();
        $id = DB::table('talent_offer_templates')->insertGetId([
            'sub_institute_id' => $sid,
            'module_name'      => self::MODULE,
            'title'            => $input['title'],
            'html_content'     => OfferLetterMarkup::toHtml($input['body']),
            'sort_order'       => (int) ($input['sort_order'] ?? 0),
            'status'           => 1,
            // the caller, from the token. Never a field of the request.
            'created_by'       => $context['user_id'],
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);

        return $this->talentResponse($this->present($this->findOwn($sid, $id)), 'Template created.', 201);
    }

    /** PUT /api/talent/admin/offer-templates/{id}: any of title, body, sort_order. */
    public function update(Request $request, $id): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findOwn($sid, $id);
        if ($row === null) {
            return $this->notFound();
        }

        $input = $this->cleanInput($request);
        $problem = $this->validationProblem($input, false);
        if ($problem === null && array_key_exists('title', $input)) {
            $problem = $this->titleTaken($sid, $input['title'], (int) $row->id);
        }
        if ($problem === null && array_key_exists('body', $input)) {
            $problem = $this->bodyProblem($input['body']);
        }
        if ($problem !== null) {
            return $problem;
        }

        $changes = [];
        if (array_key_exists('title', $input)) {
            $changes['title'] = $input['title'];
        }
        if (array_key_exists('body', $input)) {
            $changes['html_content'] = OfferLetterMarkup::toHtml($input['body']);
        }
        if (array_key_exists('sort_order', $input) && $input['sort_order'] !== null) {
            $changes['sort_order'] = (int) $input['sort_order'];
        }

        if ($changes !== []) {
            DB::table('talent_offer_templates')
                ->where('id', $row->id)
                ->where('sub_institute_id', $sid)
                ->update($changes + ['updated_at' => now()]);
        }

        return $this->talentResponse($this->present($this->findOwn($sid, $row->id)), 'Template updated.');
    }

    /** POST /api/talent/admin/offer-templates/{id}/archive: hides it from the offer picker. Idempotent. */
    public function archive(Request $request, $id): JsonResponse
    {
        return $this->setStatus($request, $id, 0, 'Template archived. Offers that already use it keep using it.');
    }

    /** POST /api/talent/admin/offer-templates/{id}/restore: offers it in the picker again. Idempotent. */
    public function restore(Request $request, $id): JsonResponse
    {
        return $this->setStatus($request, $id, 1, 'Template restored.');
    }

    // ── internals ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function setStatus(Request $request, $id, int $status, string $message): JsonResponse
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $row = $this->findOwn($sid, $id);
        if ($row === null) {
            return $this->notFound();
        }

        if ((int) $row->status !== $status) {
            DB::table('talent_offer_templates')
                ->where('id', $row->id)
                ->where('sub_institute_id', $sid)
                ->update(['status' => $status, 'updated_at' => now()]);
        }

        return $this->talentResponse($this->present($this->findOwn($sid, $row->id)), $message);
    }

    /** The template, only if it belongs to the organisation. */
    private function findOwn(int $sid, $id): ?object
    {
        if (!is_numeric($id)) {
            return null;
        }

        return DB::table('talent_offer_templates')
            ->where('id', (int) $id)
            ->where('sub_institute_id', $sid)
            ->first();
    }

    private function notFound(): JsonResponse
    {
        return $this->talentError('Template not found', 404);
    }

    private function statusName($status): string
    {
        return (int) $status === 1 ? 'active' : 'archived';
    }

    /** @return array{id:int, title:string, body:string, status:string, sort_order:int, updated_at:mixed} */
    private function present(object $row): array
    {
        return [
            'id'         => (int) $row->id,
            'title'      => (string) $row->title,
            'body'       => OfferLetterMarkup::toBody((string) $row->html_content),
            'status'     => $this->statusName($row->status),
            'sort_order' => $row->sort_order === null ? 0 : (int) $row->sort_order,
            'updated_at' => $row->updated_at,
        ];
    }

    /**
     * The fields of the request this endpoint reads, nothing else (an `id`, `created_by`, `status` or `sub_institute_id` in the body is never looked at). A title is
     * trimmed and stripped of control characters; a field that was not sent is absent from the result.
     *
     * @return array<string, mixed>
     */
    private function cleanInput(Request $request): array
    {
        $input = [];

        if ($request->has('title')) {
            $title = $request->input('title');
            $input['title'] = is_string($title) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $title)) : $title;
        }
        if ($request->has('body')) {
            $input['body'] = $request->input('body');
        }
        if ($request->has('sort_order')) {
            $input['sort_order'] = $request->input('sort_order');
        }

        return $input;
    }

    /**
     * 422 for a field that is missing, the wrong type or too long; the first message is `message`, as in the sibling controllers.
     *
     * @param array<string, mixed> $input
     */
    private function validationProblem(array $input, bool $creating): ?JsonResponse
    {
        $required = $creating ? ['required'] : ['sometimes', 'required'];

        $validator = Validator::make($input, [
            'title'      => [...$required, 'string', 'max:' . self::MAX_TITLE],
            'body'       => [...$required, 'string', 'max:' . self::MAX_BODY],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'title.required'    => 'Give the template a title.',
            'title.string'      => 'Give the template a title.',
            'title.max'         => 'The title is too long (the limit is ' . self::MAX_TITLE . ' characters).',
            'body.required'     => 'Write the letter text.',
            'body.string'       => 'Write the letter text.',
            'body.max'          => 'The letter text is too long (the limit is ' . number_format(self::MAX_BODY) . ' characters).',
            'sort_order.integer' => 'The order must be a whole number.',
            'sort_order.min'    => 'The order must be between 0 and 9999.',
            'sort_order.max'    => 'The order must be between 0 and 9999.',
        ]);

        return $validator->fails() ? $this->talentError($validator->errors()->first(), 422) : null;
    }

    /** 422 when another template of the organisation (active or archived) already has this title, ignoring case. */
    private function titleTaken(int $sid, string $title, ?int $exceptId): ?JsonResponse
    {
        $query = DB::table('talent_offer_templates')
            ->where('sub_institute_id', $sid)
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)]);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return $query->exists() ? $this->talentError('Another template already has this title.', 422) : null;
    }

    /** 422 when the text is empty once converted, or names a detail the letter cannot fill in. */
    private function bodyProblem(string $body): ?JsonResponse
    {
        if (OfferLetterMarkup::toHtml($body) === '') {
            return $this->talentError('Write the letter text.', 422);
        }

        $unknown = OfferLetterMarkup::unknownPlaceholders($body);
        if ($unknown !== []) {
            return $this->talentError(
                'These details are not recognised: ' . implode(', ', array_map(fn (string $k) => '{' . $k . '}', $unknown)) . '. Choose them from "Insert a detail".',
                422,
                ['unknown_placeholders' => $unknown]
            );
        }

        return null;
    }

    /**
     * Display names of the people who made templates, from this organisation's own people only.
     *
     * @param  list<int|string> $ids
     * @return array<int, string>
     */
    private function authorNames(int $sid, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', $sid)->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $user) {
            $names[(int) $user->id] = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        }

        return $names;
    }
}
