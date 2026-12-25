<?php

namespace App\Domain\CustomerPortal;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;

/**
 * Which Task Management projects build or serve a product (crm_product_projects). A customer's implementation project is NOT one of these: it hangs off
 * its crm_customer_products row. docs/customer-portal/CONTRACT.md section 4.1. Staff only; nothing here is shown to a customer.
 */
final class ProductProjects
{
    /** @return list<array<string, mixed>> the projects linked to a product, with task progress in percent */
    public static function forProduct(int $tenant, int $productId): array
    {
        $rows = DB::table('crm_product_projects as l')
            ->join('task_management_projects as p', fn ($join) => $join->on('p.id', '=', 'l.project_id')->on('p.sub_institute_id', '=', 'l.sub_institute_id'))
            ->where('l.sub_institute_id', $tenant)->where('l.product_master_id', $productId)
            ->orderByDesc('l.id')
            ->get(['l.id', 'p.id as project_id', 'p.name', 'p.code', 'p.status', 'p.start_date', 'p.due_date']);

        $work = [];
        if ($rows->isNotEmpty()) {
            $tasks = DB::table('task_management_project_tasks as pt')->join('task as t', 't.id', '=', 'pt.task_id')
                ->whereIn('pt.project_id', $rows->pluck('project_id')->all())->where('t.sub_institute_id', $tenant)->whereNull('t.deleted_at')
                ->whereRaw(LinkedTaskService::notOngoingSql('t'))->get(['pt.project_id', 't.status']);
            foreach ($tasks as $task) {
                $work[(int) $task->project_id] ??= [0, 0];
                $work[(int) $task->project_id][0] += strtoupper((string) $task->status) === 'COMPLETED' ? 1 : 0;
                $work[(int) $task->project_id][1]++;
            }
        }

        return $rows->map(fn (object $row) => [
            'id' => (string) $row->id,
            'projectId' => (string) $row->project_id,
            'projectName' => $row->name,
            'projectCode' => $row->code,
            'status' => $row->status,
            'progress' => CustomerProducts::ratio(...($work[(int) $row->project_id] ?? [0, 0]))['percent'],
            'startDate' => CustomerProducts::day($row->start_date),
            'dueDate' => CustomerProducts::day($row->due_date),
        ])->values()->all();
    }

    /**
     * What a project has to do with products: the products it builds, and the customer it implements one for.
     *
     * @return array{products: list<array<string, string|null>>, implementation: ?array<string, ?string>}
     */
    public static function forProject(int $tenant, int $projectId): array
    {
        $products = DB::table('crm_product_projects as l')
            ->join('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'l.product_master_id')->on('pm.sub_institute_id', '=', 'l.sub_institute_id'))
            ->where('l.sub_institute_id', $tenant)->where('l.project_id', $projectId)
            ->orderBy('pm.name')
            ->get(['l.id', 'pm.id as product_id', 'pm.name'])
            ->map(fn (object $row) => ['id' => (string) $row->id, 'productId' => (string) $row->product_id, 'productName' => $row->name])
            ->values()->all();

        $record = DB::table('crm_customer_products as cp')
            ->leftJoin('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'cp.product_master_id')->on('pm.sub_institute_id', '=', 'cp.sub_institute_id'))
            ->leftJoin('crm_organizations as o', fn ($join) => $join->on('o.id', '=', 'cp.organization_id')->on('o.sub_institute_id', '=', 'cp.sub_institute_id'))
            ->where('cp.sub_institute_id', $tenant)->where('cp.project_id', $projectId)->whereNull('cp.deleted_at')
            ->orderByDesc('cp.id')
            ->first(['cp.id', 'cp.organization_id', 'pm.name as product_name', 'o.name as organization_name']);

        return ['products' => $products, 'implementation' => $record === null ? null : [
            'customerProductId' => (string) $record->id,
            'productName' => $record->product_name,
            'organizationId' => (string) $record->organization_id,
            'organizationName' => $record->organization_name,
        ]];
    }

    /**
     * Safe to repeat (the table has no unique key, so a product merge can move rows: the check is here).
     *
     * @return array{ok: bool, code: int, message: string, data?: array<string, string>}
     */
    public static function link(int $tenant, int $actorId, int $productId, int $projectId): array
    {
        return DB::transaction(function () use ($tenant, $actorId, $productId, $projectId) {
            // Locking the product row makes two presses of the same link wait for each other.
            if (DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $productId)->lockForUpdate()->value('id') === null) {
                return ['ok' => false, 'code' => 422, 'message' => 'Product not found.'];
            }
            if (! DB::table('task_management_projects')->where('sub_institute_id', $tenant)->where('id', $projectId)->exists()) {
                return ['ok' => false, 'code' => 422, 'message' => 'Project not found.'];
            }
            if (DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('project_id', $projectId)->whereNull('deleted_at')->exists()) {
                return ['ok' => false, 'code' => 422, 'message' => 'That project is one customer\'s implementation, not a project of the product.'];
            }

            $id = DB::table('crm_product_projects')->where('sub_institute_id', $tenant)->where('product_master_id', $productId)->where('project_id', $projectId)->value('id');
            $code = 200;
            if ($id === null) {
                $code = 201;
                $id = DB::table('crm_product_projects')->insertGetId([
                    'sub_institute_id' => $tenant, 'product_master_id' => $productId, 'project_id' => $projectId,
                    'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return ['ok' => true, 'code' => $code, 'message' => 'Project linked.', 'data' => ['id' => (string) $id, 'productId' => (string) $productId, 'projectId' => (string) $projectId]];
        });
    }

    public static function unlink(int $tenant, int $id): bool
    {
        return (bool) DB::table('crm_product_projects')->where('sub_institute_id', $tenant)->where('id', $id)->delete();
    }
}
