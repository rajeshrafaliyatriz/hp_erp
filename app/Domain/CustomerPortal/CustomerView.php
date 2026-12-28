<?php

namespace App\Domain\CustomerPortal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * THE ONLY READER OF LIFECYCLE DATA FOR CUSTOMERS (docs/customer-portal/CONTRACT.md section 6). The portal API and the staff "View as customer" both use it,
 * so what a team previews is exactly what the customer reads.
 *
 * DEFAULT DENY (section 3): a row is returned only when it belongs to this tenant AND this organisation AND it is published: a product with `portal_visible`,
 * an item with `customer_visible`, an update with `published_at`. Anything else is simply not there: `product()` answers null, which a caller turns into a 404,
 * never a 403. Every query names its columns and every answer is built key by key, so an internal column added later (notes, owner, task, assignee) cannot
 * reach a customer by being picked up along the way.
 *
 * Shapes. Ids are strings, dates are `Y-m-d` or null.
 *   Summary  id, productName, status, statusLabel, purchasedOn, startDate, promisedDate, targetDate, wentLiveOn, delayReason (only while the expected date is
 *            later than the promised one), progress{done,total,percent}, nextStep{title,dueDate}|null, waitingOnYou (how many visible steps wait for the
 *            customer), latestUpdate{title,date}|null
 *   Detail   Summary + steps[{id,title,note,state,startDate,dueDate,doneOn,needsYou}], updates[Update]; startDate is null when the step has no window (only a date)
 *   Update   id, kind (update|date_change), title, body, date, productName
 */
final class CustomerView
{
    private const LIMIT = 200;

    /** @return list<array<string, mixed>> Summary[], newest purchase first */
    public static function products(int $tenant, int $organizationId): array
    {
        $rows = self::published($tenant, $organizationId)->orderByDesc('cp.purchased_on')->orderByDesc('cp.id')->limit(self::LIMIT)->get()->all();

        return self::summaries($tenant, $organizationId, $rows, self::visibleItems($tenant, $rows));
    }

    /** @return array<string, mixed>|null Detail; null = not theirs, hidden or gone */
    public static function product(int $tenant, int $organizationId, int $id): ?array
    {
        $row = self::published($tenant, $organizationId)->where('cp.id', $id)->first();
        if ($row === null) {
            return null;
        }
        $items = self::visibleItems($tenant, [$row]);
        [$summary] = self::summaries($tenant, $organizationId, [$row], $items);
        $open = ! CustomerProducts::isOver((string) $row->status);

        $steps = array_map(fn (object $item) => [
            'id' => (string) $item->id,
            'title' => self::title($item),
            'note' => self::text($item->customer_note),
            'state' => $item->state,
            'startDate' => $item->start,
            'dueDate' => $item->due,
            'doneOn' => $item->done_on,
            'needsYou' => $open && self::needsCustomer($item),
        ], $items[(int) $row->id] ?? []);

        return $summary + ['steps' => array_values($steps), 'updates' => self::updates($tenant, $organizationId, (int) $row->id)];
    }

    /** @return list<array<string, mixed>> Update[], newest first. With a product: that product's updates only, and none when the product is not the customer's to see. */
    public static function updates(int $tenant, int $organizationId, ?int $customerProductId = null, int $limit = 20): array
    {
        $query = self::publishedUpdates($tenant, $organizationId);
        if ($customerProductId !== null) {
            $query->where('up.customer_product_id', $customerProductId);
        }

        return $query->orderByDesc('up.published_at')->orderByDesc('up.id')->limit(max(1, min($limit, self::LIMIT)))
            ->get(['up.id', 'up.kind', 'up.title', 'up.body', 'up.published_at', 'pm.name as product_name'])
            ->map(fn (object $u) => [
                'id' => (string) $u->id,
                'kind' => (string) $u->kind,
                'title' => (string) $u->title,
                'body' => (string) $u->body,
                'date' => substr((string) $u->published_at, 0, 10),
                'productName' => $u->product_name,
            ])->all();
    }

    // ── what is published ────────────────────────────────────────────────────────

    /** The products this organisation may see, with only the columns a customer may read. */
    private static function published(int $tenant, int $organizationId): Builder
    {
        return DB::table('crm_customer_products as cp')
            ->leftJoin('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'cp.product_master_id')->on('pm.sub_institute_id', '=', 'cp.sub_institute_id'))
            ->where('cp.sub_institute_id', $tenant)
            ->where('cp.organization_id', $organizationId)
            ->where('cp.portal_visible', 1)
            ->whereNull('cp.deleted_at')
            ->select('cp.id', 'cp.status', 'cp.purchased_on', 'cp.start_date', 'cp.promised_date', 'cp.target_date', 'cp.went_live_on', 'cp.delay_reason', 'pm.name as product_name');
    }

    /** The published updates of this organisation. One about a product is only as visible as the product: about a hidden, removed or foreign one, it is not there. */
    private static function publishedUpdates(int $tenant, int $organizationId): Builder
    {
        return DB::table('crm_customer_updates as up')
            ->leftJoin('crm_customer_products as cp', fn ($join) => $join->on('cp.id', '=', 'up.customer_product_id')->on('cp.sub_institute_id', '=', 'up.sub_institute_id'))
            ->leftJoin('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'cp.product_master_id')->on('pm.sub_institute_id', '=', 'cp.sub_institute_id'))
            ->where('up.sub_institute_id', $tenant)
            ->where('up.organization_id', $organizationId)
            ->whereNotNull('up.published_at')
            ->whereNull('up.deleted_at')
            ->where(fn ($q) => $q->whereNull('up.customer_product_id')
                ->orWhere(fn ($own) => $own->where('cp.organization_id', $organizationId)->where('cp.portal_visible', 1)->whereNull('cp.deleted_at')));
    }

    /** @param list<object> $rows @return array<int, list<object>> customer product id => its visible items, in plan order */
    private static function visibleItems(int $tenant, array $rows): array
    {
        $items = Implementation::itemsFor($tenant, array_map(fn (object $row) => (int) $row->id, $rows));
        $out = [];
        foreach ($items as $item) {
            if ((int) $item->customer_visible === 1) {
                $out[(int) $item->customer_product_id][] = $item;
            }
        }

        return $out;
    }

    /**
     * @param  list<object>  $rows
     * @param  array<int, list<object>>  $items
     * @return list<array<string, mixed>>
     */
    private static function summaries(int $tenant, int $organizationId, array $rows, array $items): array
    {
        if ($rows === []) {
            return [];
        }
        $latest = self::publishedUpdates($tenant, $organizationId)
            ->whereIn('up.customer_product_id', array_map(fn (object $row) => (int) $row->id, $rows))
            ->orderByDesc('up.published_at')->orderByDesc('up.id')
            ->get(['up.customer_product_id', 'up.title', 'up.published_at'])
            ->unique('customer_product_id')->keyBy('customer_product_id');

        return array_map(function (object $row) use ($items, $latest) {
            $mine = $items[(int) $row->id] ?? [];
            $open = ! CustomerProducts::isOver((string) $row->status);
            $done = count(array_filter($mine, fn (object $item) => $item->state === 'done'));
            $next = null;
            foreach ($open ? $mine : [] as $item) {
                if ($item->state !== 'done') {
                    $next = ['title' => self::title($item), 'dueDate' => $item->due];
                    break;
                }
            }
            $promised = self::day($row->promised_date);
            $target = self::day($row->target_date);
            $update = $latest->get($row->id);

            return [
                'id' => (string) $row->id,
                'productName' => $row->product_name,
                'status' => (string) $row->status,
                'statusLabel' => CustomerProducts::statusLabel((string) $row->status),
                'purchasedOn' => self::day($row->purchased_on),
                'startDate' => self::day($row->start_date),
                'promisedDate' => $promised,
                'targetDate' => $target,
                'wentLiveOn' => self::day($row->went_live_on),
                'delayReason' => $promised !== null && $target !== null && $target > $promised ? self::text($row->delay_reason) : null,
                'progress' => CustomerProducts::ratio($done, count($mine)),
                'nextStep' => $next,
                'waitingOnYou' => $open ? count(array_filter($mine, fn (object $item) => self::needsCustomer($item))) : 0,
                'latestUpdate' => $update === null ? null : ['title' => (string) $update->title, 'date' => substr((string) $update->published_at, 0, 10)],
            ];
        }, $rows);
    }

    // ── one item, as a customer reads it ─────────────────────────────────────────

    /** The wording written for the customer when there is one. */
    private static function title(object $item): string
    {
        $label = trim((string) $item->customer_label);

        return $label !== '' ? $label : (string) $item->title;
    }

    private static function needsCustomer(object $item): bool
    {
        return (int) $item->needs_customer === 1 && $item->state !== 'done';
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    private static function day(mixed $value): ?string
    {
        return CustomerProducts::day($value);
    }
}
