<?php

namespace App\Http\Controllers\Api\Mobility;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Models\Mobility\MobilityTalentPool;
use App\Models\Mobility\MobilityTalentPoolMember;
use App\Http\Controllers\Api\Mobility\Concerns\ResolvesMobilityContext;
use App\Services\Events\EventRecorder;

class MobilityTalentPoolController extends Controller
{
    use ResolvesMobilityContext;

    public function index(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $paging = $this->mobilityPaging($request, 10);

        $query = MobilityTalentPool::where('sub_institute_id', $subInstituteId);

        if ($status = $request->input('status')) {
            if (strtolower($status) !== 'all') {
                $query->where('status', $status);
            }
        }

        $total = $query->count();
        $items = $query->orderBy('name', 'asc')
            ->offset(($paging['page'] - 1) * $paging['per_page'])
            ->limit($paging['per_page'])
            ->get();

        // Load member counts
        foreach ($items as $item) {
            $item->members_count = DB::table('s_mobility_talent_pool_members')
                ->where('pool_id', $item->id)
                ->count();
        }

        return $this->mobilityResponse($items, 'Success', 200, [
            'total' => $total,
            'page' => $paging['page'],
            'per_page' => $paging['per_page'],
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $actorId = $context['user_id'];

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:191',
            'description' => 'nullable|string',
            'status' => 'required|string|in:Active,Inactive',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $pool = MobilityTalentPool::create([
            'sub_institute_id' => $subInstituteId,
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'status' => $request->input('status'),
            'created_by' => $actorId,
        ]);

        return $this->mobilityResponse($pool, 'Talent pool created successfully', 201);
    }

    public function members(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $pool = MobilityTalentPool::where('sub_institute_id', $subInstituteId)->find($id);

        if (!$pool) {
            return $this->mobilityError('Talent pool not found', 404);
        }

        $members = MobilityTalentPoolMember::where('pool_id', $id)->get();
        $userIds = $members->pluck('user_id')->all();
        $directory = $this->mobilityDirectory($subInstituteId, $userIds);

        foreach ($members as $member) {
            $member->user_details = $directory[$member->user_id] ?? null;
        }

        return $this->mobilityResponse($members);
    }

    public function addMember(Request $request, $id)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $pool = MobilityTalentPool::where('sub_institute_id', $subInstituteId)->find($id);

        if (!$pool) {
            return $this->mobilityError('Talent pool not found', 404);
        }

        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return $this->mobilityError($validator->errors()->first(), 422);
        }

        $userId = $request->input('user_id');

        // Check duplicate member
        $exists = MobilityTalentPoolMember::where('pool_id', $id)
            ->where('user_id', $userId)
            ->exists();

        if ($exists) {
            return $this->mobilityError('Employee is already a member of this talent pool', 400);
        }

        $member = MobilityTalentPoolMember::create([
            'pool_id' => $id,
            'user_id' => $userId,
            'added_on' => now()->toDateString(),
            'created_by' => $context['user_id'],
        ]);

        // Graph projection (Phase 9, item 6) - pool membership, deterministic
        // only, no LLM layer per the governing doc. entity_id is the MEMBER
        // (Neo4jProjector::projectTalentPoolMember()'s entity-is-the-person
        // convention), not the pool.
        app(EventRecorder::class)->record(
            'talent_pool_member.changed',
            $subInstituteId,
            'employee',
            (int) $userId,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            ['action' => 'add', 'pool_id' => (int) $pool->id, 'pool_name' => $pool->name]
        );

        return $this->mobilityResponse($member, 'Member added to pool successfully', 201);
    }

    public function removeMember(Request $request, $id, $userId)
    {
        $context = $this->mobilityContext($request);
        if ($context instanceof \Illuminate\Http\JsonResponse) {
            return $context;
        }

        $subInstituteId = $context['sub_institute_id'];
        $pool = MobilityTalentPool::where('sub_institute_id', $subInstituteId)->find($id);

        if (!$pool) {
            return $this->mobilityError('Talent pool not found', 404);
        }

        $member = MobilityTalentPoolMember::where('pool_id', $id)
            ->where('user_id', $userId)
            ->first();

        if (!$member) {
            return $this->mobilityError('Member not found in this pool', 404);
        }

        $member->delete();

        app(EventRecorder::class)->record(
            'talent_pool_member.changed',
            $subInstituteId,
            'employee',
            (int) $userId,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            ['action' => 'remove', 'pool_id' => (int) $pool->id]
        );

        return $this->mobilityResponse(null, 'Member removed from pool successfully');
    }
}
