<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\IndustryPack\IndustryPackApplier;
use App\Services\IndustryPack\PackBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The industry packs, as the platform owner's screens use them (contract: Docs/industry-packs/API-CONTRACT.md).
 *
 * Every route here is behind `api.token` + `platform.owner`, like the rest of /api/platform: the answer to anybody else is the deliberately vague 404.
 *
 *   GET  /platform/industry-packs                          what each industry offers (the dropdown of the create form)
 *   GET  /platform/organizations/{id}/industry-pack        what one organisation has received
 *   POST /platform/organizations/{id}/industry-pack/apply  add components of its industry's pack, or preview them
 *
 * Creating an organisation never applies a pack inline (see PlatformOrganizationController::store). The screen applies the components one request at a time, so each
 * request stays short and a closed browser leaves a ledger that can be resumed.
 */
class IndustryPackController extends Controller
{
    use ResolvesApiIdentity;

    /** GET /api/platform/industry-packs */
    public function index(Request $request, IndustryPackApplier $applier)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return response()->json([
            'status' => true,
            'data' => [
                'industries' => array_map(static fn (array $i) => [
                    'industry' => $i['industry'],
                    'pack_id' => $i['pack_id'],
                    'version' => $i['version'],
                    // `{}` and not `[]` when empty: the front end reads it as an object.
                    'components' => (object) $i['components'],
                ], $applier->industries()),
            ],
        ]);
    }

    /** GET /api/platform/organizations/{id}/industry-pack */
    public function show(Request $request, int $id, IndustryPackApplier $applier)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $org = $this->organisation($id);

        if (! $org) {
            return response()->json(['status' => false, 'message' => 'Organisation not found.'], 404);
        }

        $industry = PackBuilder::clean($org->institute_type ?? '');
        $pack = $industry !== '' ? $applier->publishedPack($industry) : null;
        $status = $applier->status($id, $pack);

        return response()->json([
            'status' => true,
            'data' => [
                'tenant_id' => $id,
                'industry' => $industry !== '' ? $industry : null,
                'pack' => $pack ? [
                    'industry' => $pack->industry, 'pack_id' => (int) $pack->id, 'version' => (int) $pack->version,
                    'components' => (object) $applier->components($pack),
                ] : null,
                'applied' => $status['applied'],
                'overall' => $status['overall'],
            ],
        ]);
    }

    /** POST /api/platform/organizations/{id}/industry-pack/apply */
    public function apply(Request $request, int $id, IndustryPackApplier $applier)
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $org = $this->organisation($id);

        if (! $org) {
            return response()->json(['status' => false, 'message' => 'Organisation not found.'], 404);
        }

        $data = $request->validate([
            'components' => ['required'],
            'dry_run' => ['nullable', 'boolean'],
            'industry' => ['nullable', 'string', 'max:191'],
        ]);

        $components = $data['components'];

        if ($components !== 'all' && (! is_array($components) || $components === [] || count(array_filter($components, 'is_string')) !== count($components))) {
            throw ValidationException::withMessages(['components' => ['Choose at least one thing to add, or "all".']]);
        }

        $industry = PackBuilder::clean($data['industry'] ?? $org->institute_type ?? '');

        if ($industry === '') {
            throw ValidationException::withMessages(['industry' => ['This organisation has no industry set. Choose one.']]);
        }

        $pack = $applier->publishedPack($industry);

        if (! $pack) {
            throw ValidationException::withMessages(['industry' => ['There is no starter content for this industry.']]);
        }

        try {
            $ordered = $applier->order($id, $pack, $components);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['components' => [$e->getMessage()]]);
        }

        // 17,000 rows for the biggest packs: a few seconds, but never let the default limit cut a component in half.
        @set_time_limit(300);

        $dry = (bool) ($data['dry_run'] ?? false);
        $results = $applier->apply($id, $pack, $ordered, $identity['user_id'], $dry);

        if (! $dry) {
            foreach ($results as $r) {
                if ($r['status'] !== 'done') {
                    continue;
                }

                try {
                    Audit::event('organization.industry_pack_applied')->tenant($id)->actor($identity['user_id'])->subject('organisation', $id, (string) $org->SchoolName)
                        ->with(['industry' => $pack->industry, 'pack_version' => (int) $pack->version, 'component' => $r['component'], 'created' => $r['created'], 'existing' => $r['existing'], 'collisions' => $r['collisions_total']])
                        ->idempotency('organization.industry_pack_applied:' . $r['run_id'] . ':' . $r['component'])->write();
                } catch (\Throwable $e) {
                    // The audit trail never decides whether an organisation receives its starter content.
                    report($e);
                }
            }
        }

        return response()->json([
            'status' => true,
            'data' => [
                'tenant_id' => $id,
                'industry' => $pack->industry,
                'pack' => ['pack_id' => (int) $pack->id, 'version' => (int) $pack->version],
                'dry_run' => $dry,
                'results' => $results,
            ],
        ]);
    }

    private function organisation(int $id): ?object
    {
        return DB::table('school_setup')->where('id', $id)->whereNull('deleted_at')->first(['id', 'SchoolName', 'institute_type']);
    }
}
