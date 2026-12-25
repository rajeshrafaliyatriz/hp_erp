<?php

namespace App\Domain\CustomerPortal;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the team tells a customer (crm_customer_updates), as staff write and read it. `published_at` null is a draft; customers read through CustomerView.
 * docs/customer-portal/CONTRACT.md sections 3 and 4.1.
 */
final class CustomerUpdates
{
    public const KIND_UPDATE = 'update';

    public const KIND_DATE_CHANGE = 'date_change';

    /** @return list<array<string, mixed>> drafts included, newest first */
    public static function forOrganization(int $tenant, int $organizationId): array
    {
        return self::listed(self::query($tenant)->where('up.organization_id', $organizationId));
    }

    /** @return list<array<string, mixed>> */
    public static function forProduct(int $tenant, int $customerProductId): array
    {
        return self::listed(self::query($tenant)->where('up.customer_product_id', $customerProductId));
    }

    /** @return array<string, mixed>|null */
    public static function one(int $tenant, int $id): ?array
    {
        return self::listed(self::query($tenant)->where('up.id', $id))[0] ?? null;
    }

    /**
     * The caller has checked that the organisation is this tenant's.
     *
     * @param  array{title: string, body: string, publish?: bool, customerProductId?: ?int}  $data
     * @return array{ok: bool, code: int, message: string, id?: int}
     */
    public static function create(int $tenant, int $actorId, int $organizationId, array $data): array
    {
        $productId = empty($data['customerProductId']) ? null : (int) $data['customerProductId'];
        if ($productId !== null && (int) (CustomerProducts::find($tenant, $productId)->organization_id ?? 0) !== $organizationId) {
            return ['ok' => false, 'code' => 422, 'message' => 'That product does not belong to this organization.'];
        }

        $id = DB::table('crm_customer_updates')->insertGetId([
            'sub_institute_id' => $tenant,
            'organization_id' => $organizationId,
            'customer_product_id' => $productId,
            'kind' => self::KIND_UPDATE,
            'title' => mb_substr(trim($data['title']), 0, 191),
            'body' => trim($data['body']),
            'published_at' => ! empty($data['publish']) ? now() : null,
            'author_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['ok' => true, 'code' => 201, 'message' => ! empty($data['publish']) ? 'Update published.' : 'Draft saved.', 'id' => $id];
    }

    /** Only the keys present are changed. Publishing again keeps the first publication moment; `publish: false` takes it back. */
    public static function change(int $tenant, int $id, array $data): bool
    {
        $row = DB::table('crm_customer_updates')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')->first();
        if ($row === null) {
            return false;
        }
        $changes = [];
        foreach (['title' => 191, 'body' => null] as $key => $length) {
            if (array_key_exists($key, $data)) {
                $text = trim((string) $data[$key]);
                $changes[$key] = $length === null ? $text : mb_substr($text, 0, $length);
            }
        }
        if (array_key_exists('publish', $data) && $data['publish'] !== null) {
            $changes['published_at'] = $data['publish'] ? ($row->published_at ?? now()) : null;
        }
        if ($changes !== []) {
            DB::table('crm_customer_updates')->where('id', $row->id)->update($changes + ['updated_at' => now()]);
        }

        return true;
    }

    public static function remove(int $tenant, int $id): bool
    {
        return (bool) DB::table('crm_customer_updates')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    /** The published note the customer gets when the expected date of their product moves. */
    public static function announceDateChange(int $tenant, int $actorId, object $record, string $from, string $to, ?string $reason): void
    {
        $product = DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $record->product_master_id)->value('name') ?? 'your product';
        $say = fn (string $day) => Carbon::parse($day)->format('j M Y');

        DB::table('crm_customer_updates')->insert([
            'sub_institute_id' => $tenant,
            'organization_id' => $record->organization_id,
            'customer_product_id' => $record->id,
            'kind' => self::KIND_DATE_CHANGE,
            'title' => mb_substr("New expected date for {$product}: {$say($to)}", 0, 191),
            'body' => "The expected date for {$product} has changed from {$say($from)} to {$say($to)}." . ($reason !== null ? " Reason: {$reason}" : ''),
            'published_at' => now(),
            'author_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private static function query(int $tenant)
    {
        return DB::table('crm_customer_updates as up')
            ->leftJoin('tbluser as u', 'u.id', '=', 'up.author_id')
            ->where('up.sub_institute_id', $tenant)
            ->whereNull('up.deleted_at');
    }

    /** @return list<array<string, mixed>> */
    private static function listed($query): array
    {
        return $query->orderByDesc('up.created_at')->orderByDesc('up.id')
            ->get(['up.id', 'up.organization_id', 'up.customer_product_id', 'up.kind', 'up.title', 'up.body', 'up.published_at', 'u.first_name', 'u.middle_name', 'u.last_name'])
            ->map(fn (object $row) => [
                'id' => (string) $row->id,
                'organizationId' => (string) $row->organization_id,
                'customerProductId' => $row->customer_product_id !== null ? (string) $row->customer_product_id : null,
                'kind' => $row->kind,
                'title' => $row->title,
                'body' => $row->body,
                'publishedAt' => $row->published_at,
                'authorName' => CustomerProducts::personName($row->first_name, $row->middle_name, $row->last_name),
            ])->all();
    }
}
