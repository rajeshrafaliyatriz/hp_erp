<?php

namespace App\Http\Controllers\Api\Organization;

use App\Domain\Audit\Audit;
use App\Domain\OrgProfile\OrgLogo;
use App\Domain\OrgProfile\SisterCompanies;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * ONE SISTER COMPANY AT A TIME, BY ITS ID (docs/organization-management/CONTRACT.md section 6).
 *
 *   POST   api/organization/sister-companies          add          201  data.item
 *   POST   api/organization/sister-companies/{id}     change       200  data.item     (POST, not PUT: the logo travels as a multipart file, which PHP only reads on POST)
 *   DELETE api/organization/sister-companies/{id}     remove       200
 *
 * The routes sit behind `api.token` and `profile:admin,hr` (routes/org_profile.php): no token is 401, a profile that is not an administrator or HR is 403 (the middleware's own answer).
 *
 * WHO IS CALLING AND WHICH ORGANISATION come from the token and from nothing the request says. A row that belongs to another organisation is answered exactly like a row that does
 * not exist (404), so an id cannot be used to find out what another organisation holds.
 *
 * WHAT A CHANGE KEEPS. Every key is optional. A key that is not sent leaves its column alone; a key that is sent (even empty) sets it. The stored logo stays unless a new file comes
 * with the request (it replaces the old one) or `remove_logo` is sent. A file that is replaced or removed is left on the disk. Both together: the new file wins.
 *
 * WHAT A REMOVAL CHECKS. `SisterCompanies::dependencies()` lists what still refers to the row. Not empty: 409, one sentence naming them, nothing deleted. Empty: the row is deleted for
 * good (the table has no soft delete).
 *
 * Every success writes one audit entry inside the same transaction, naming the legal name and nothing else (`organization.sister_company_added|changed|removed`).
 * Answers: success `{status: 1, message, data}`, refusal `{status: 0, message}` with one plain sentence. A refusal for a bad value also carries `errors`, the message of each field.
 */
class SisterCompanyController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly SisterCompanies $sisters) {}

    /** POST /api/organization/sister-companies */
    public function store(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $actor = (int) $identity['user_id'];

        $validator = Validator::make($request->all(), SisterCompanies::rules(), SisterCompanies::messages(), SisterCompanies::attributes());

        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $data = $validator->validated();

        // A sister company belongs to the organisation's profile; without one there is nothing to attach it to, and this route does not make one up.
        $orgId = DB::table('org_details')->where('sub_institute_id', $tenant)->value('id');

        if ($orgId === null) {
            return $this->refuse('Save your organization details first, then add the sister company.', 409);
        }

        $logo = $request->hasFile('logo') ? OrgLogo::store($request->file('logo')) : null;

        $row = [
            'org_id' => (int) $orgId,
            'sub_institute_id' => $tenant,
            'logo' => $logo,
            'created_by' => $actor,
            'updated_by' => $actor,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        foreach (SisterCompanies::FIELDS as $field) {
            $row[$field] = $data[$field] ?? ($field === 'country_code' ? '+91' : null);
        }

        $id = DB::transaction(function () use ($row, $tenant, $actor) {
            $id = (int) DB::table(SisterCompanies::TABLE)->insertGetId($row);

            Audit::event('organization.sister_company_added')
                ->tenant($tenant)->actor($actor)
                ->subject('sister_company', $id, (string) $row['legal_name'])
                ->idempotency('organization.sister_company_added:'.$id)
                ->write();

            return $id;
        });

        return response()->json([
            'status' => 1,
            'message' => 'Sister company added.',
            'data' => ['item' => $this->item($tenant, $id)],
        ], 201);
    }

    /** POST /api/organization/sister-companies/{id} */
    public function update(Request $request, string $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $actor = (int) $identity['user_id'];

        $stored = $this->own($tenant, $id);

        if ($stored === null) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), SisterCompanies::rules(change: true), SisterCompanies::messages(), SisterCompanies::attributes());

        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $data = $validator->validated();
        $write = ['updated_by' => $actor, 'updated_at' => now()];

        foreach (SisterCompanies::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $write[$field] = $field === 'country_code' ? ($data[$field] ?? '+91') : $data[$field];
            }
        }

        // The stored logo is kept unless a new file arrives (it replaces it) or the person asked for it to go.
        if ($request->hasFile('logo')) {
            $write['logo'] = OrgLogo::store($request->file('logo'));
        } elseif ($request->boolean('remove_logo')) {
            $write['logo'] = null;
        }

        $legalName = (string) ($write['legal_name'] ?? $stored->legal_name);

        DB::transaction(function () use ($stored, $write, $tenant, $actor, $legalName) {
            DB::table(SisterCompanies::TABLE)->where('id', $stored->id)->where('sub_institute_id', $tenant)->update($write);

            Audit::event('organization.sister_company_changed')
                ->tenant($tenant)->actor($actor)
                ->subject('sister_company', (int) $stored->id, $legalName)
                ->write();
        });

        return response()->json([
            'status' => 1,
            'message' => 'Sister company saved.',
            'data' => ['item' => $this->item($tenant, (int) $stored->id)],
        ]);
    }

    /** DELETE /api/organization/sister-companies/{id} */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $tenant = (int) $identity['sub_institute_id'];
        $actor = (int) $identity['user_id'];

        $stored = $this->own($tenant, $id);

        if ($stored === null) {
            return $this->notFound();
        }

        $holding = $this->sisters->dependencies((int) $stored->id);

        if ($holding !== []) {
            return $this->refuse(SisterCompanies::inUseSentence((string) $stored->legal_name, $holding), 409);
        }

        DB::transaction(function () use ($stored, $tenant, $actor) {
            DB::table(SisterCompanies::TABLE)->where('id', $stored->id)->where('sub_institute_id', $tenant)->delete();

            Audit::event('organization.sister_company_removed')
                ->tenant($tenant)->actor($actor)
                ->subject('sister_company', (int) $stored->id, (string) $stored->legal_name)
                ->idempotency('organization.sister_company_removed:'.$stored->id)
                ->write();
        });

        return response()->json(['status' => 1, 'message' => 'Sister company removed.']);
    }

    /** The row, when the id is a whole number and the row is the caller's organisation's. */
    private function own(int $tenant, string $id): ?object
    {
        return ctype_digit($id) && (int) $id > 0 ? $this->sisters->find($tenant, (int) $id) : null;
    }

    /** @return array<string, mixed> */
    private function item(int $tenant, int $id): array
    {
        $row = (array) $this->sisters->find($tenant, $id);

        // The same shape the profile read returns for a sister: the stored row, and the address of its logo (the table keeps only the file name).
        return $row + ['logo_url' => OrgLogo::url($row['logo'] ?? null)];
    }

    private function notFound(): JsonResponse
    {
        return $this->refuse('The sister company was not found.', 404);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $message], $status);
    }

    private function invalid(\Illuminate\Validation\Validator $validator): JsonResponse
    {
        return response()->json([
            'status' => 0,
            'message' => (string) $validator->errors()->first(),
            'errors' => $validator->errors()->toArray(),
        ], 422);
    }
}
