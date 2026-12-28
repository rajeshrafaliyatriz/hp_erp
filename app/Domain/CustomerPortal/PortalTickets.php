<?php

namespace App\Domain\CustomerPortal;

use App\Domain\Crm\Support\TicketStatusLedger;
use App\Domain\CustomerPortal\Auth\PortalSession;
use App\Http\Controllers\Api\TaskManagement\NotificationController;
use App\Support\TaskManagement\ApiTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The customer's side of Support (docs/customer-portal/CONTRACT.md sections 3 and 5). A ticket exists for them only when it is their organisation's AND shown to
 * the portal; inside it only comments and files marked `customer`. Support stays the one place for tickets: what is raised here is an ordinary crm_tickets row
 * that staff work like any other.
 */
final class PortalTickets
{
    public const PRIORITIES = ['Normal', 'High', 'Urgent'];

    private const STATUS_LABELS = ['Open' => 'Open', 'Wait For Response' => 'Waiting for your reply', 'Closed' => 'Closed'];

    private const WAITING = 'Wait For Response';

    private const CLOSED = 'Closed';

    private const LIMIT = 200;

    /** @return list<array<string, mixed>> TicketSummary[], newest first. $status: `open`, `closed`, anything else = all. */
    public static function list(PortalSession $session, string $status): array
    {
        $query = self::visible($session);

        if ($status === 'open') {
            $query->where('status', '!=', self::CLOSED);
        } elseif ($status === 'closed') {
            $query->where('status', self::CLOSED);
        }

        return self::summaries($session, $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LIMIT)->get()->all());
    }

    public static function openCount(PortalSession $session): int
    {
        return self::visible($session)->where('status', '!=', self::CLOSED)->count();
    }

    /** The tickets that wait for the customer to answer, the oldest first. */
    public static function waiting(PortalSession $session, int $limit = 20): array
    {
        return self::summaries($session, self::visible($session)->where('status', self::WAITING)->orderBy('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    /** The ticket when this customer may see it, else null. */
    public static function find(PortalSession $session, int $ticketId): ?object
    {
        return self::visible($session)->where('id', $ticketId)->first();
    }

    /** @return array<string, mixed> TicketDetail of a ticket find() returned */
    public static function detail(PortalSession $session, object $ticket): array
    {
        [$summary] = self::summaries($session, [$ticket]);

        $comments = DB::table('crm_ticket_comments')
            ->where('sub_institute_id', $session->tenant)->where('ticket_id', $ticket->id)->where('visibility', TicketConversation::CUSTOMER)
            ->orderBy('created_at')->orderBy('id')->get(['id', 'comment', 'created_by', 'contact_id', 'created_at']);

        $ticketFiles = [];
        $messageFiles = [];
        foreach (TicketConversation::filesFor($session->tenant, (int) $ticket->id, true) as $file) {
            $shape = ['id' => $file['id'], 'name' => $file['name'], 'size' => $file['size']];
            if ($file['commentId'] === null) {
                $ticketFiles[] = $shape;
            } else {
                $messageFiles[$file['commentId']][] = $shape;
            }
        }

        [$contacts, $staff] = self::authors($session, $comments->all());
        $team = PortalProfile::supplierName($session->tenant) . ' support';
        $messages = $comments->map(function (object $comment) use ($session, $contacts, $staff, $team, $messageFiles) {
            $contactId = $comment->contact_id === null ? null : (int) $comment->contact_id;

            return [
                'id' => (string) $comment->id,
                'from' => $contactId === null ? 'support' : ($contactId === $session->contactId ? 'you' : 'colleague'),
                'authorName' => $contactId === null ? ($staff[(int) $comment->created_by] ?? $team) : ($contacts[$contactId] ?? 'A colleague'),
                'body' => (string) $comment->comment,
                'createdAt' => ApiTime::iso($comment->created_at),
                'files' => $messageFiles[(string) $comment->id] ?? [],
            ];
        })->all();

        return $summary + ['description' => (string) $ticket->description, 'files' => $ticketFiles, 'messages' => $messages];
    }

    /**
     * A new ticket from the customer (section 3: Open, from the portal, shown to them, given to the owner of the product it is about).
     *
     * @param  array<int, UploadedFile>  $files  already checked with TicketConversation::fileProblem()
     * @return int|null the ticket id; null when the product named is not this customer's
     */
    public static function create(PortalSession $session, string $subject, string $description, string $priority, ?int $customerProductId, array $files): ?int
    {
        $product = null;
        if ($customerProductId !== null) {
            $product = self::ownProducts($session)->where('cp.id', $customerProductId)->first(['cp.id', 'cp.owner_id']);
            if ($product === null) {
                return null;
            }
        }

        $owner = $product && $product->owner_id && CustomerProducts::isStaff($session->tenant, (int) $product->owner_id) ? (int) $product->owner_id : null;
        $number = 'TT-' . Str::upper(Str::random(8));

        // One transaction: a ticket must not be left behind without the files the customer attached to it.
        $ticketId = DB::transaction(function () use ($session, $subject, $description, $priority, $product, $owner, $number, $files) {
            $ticketId = DB::table('crm_tickets')->insertGetId([
                'sub_institute_id' => $session->tenant,
                'ticket_no' => $number,
                'title' => $subject,
                'description' => $description,
                'priority' => $priority,
                'status' => 'Open',
                'organization_id' => $session->organizationId,
                'contact_id' => $session->contactId,
                'customer_product_id' => $product?->id,
                'assigned_to' => $owner,
                'created_by' => null,
                'source' => 'portal',
                'portal_visible' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            TicketConversation::storeFiles($session->tenant, $ticketId, null, $files, TicketConversation::CUSTOMER, $session->contactId, null);

            return $ticketId;
        });

        self::tell($session, $owner, "New portal ticket {$number}: {$subject}", PortalProfile::personName($session->contact) . ' raised a ticket from the customer portal.');

        return $ticketId;
    }

    /**
     * A reply from the customer. A ticket that was waiting for them, or already closed, is open again (section 3).
     *
     * @param  array<int, UploadedFile>  $files  already checked with TicketConversation::fileProblem()
     */
    public static function reply(PortalSession $session, object $ticket, string $message, array $files): void
    {
        DB::transaction(function () use ($session, $ticket, $message, $files) {
            $commentId = DB::table('crm_ticket_comments')->insertGetId([
                'sub_institute_id' => $session->tenant,
                'ticket_id' => $ticket->id,
                'comment' => $message,
                'created_by' => null,
                'contact_id' => $session->contactId,
                'visibility' => TicketConversation::CUSTOMER,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            TicketConversation::storeFiles($session->tenant, (int) $ticket->id, $commentId, $files, TicketConversation::CUSTOMER, $session->contactId, null);

            DB::table('crm_tickets')->where('sub_institute_id', $session->tenant)->where('id', $ticket->id)
                ->update(['last_customer_reply_at' => now(), 'updated_at' => now()]);

            if (in_array($ticket->status, [self::WAITING, self::CLOSED], true)) {
                TicketStatusLedger::change($session->tenant, (int) $ticket->id, 'Open', 0);
            }
        });

        self::tell(
            $session,
            $ticket->assigned_to ? (int) $ticket->assigned_to : null,
            "Customer reply on {$ticket->ticket_no}: {$ticket->title}",
            PortalProfile::personName($session->contact) . ' replied from the customer portal.',
        );
    }

    /** Only this organisation's tickets that are shown to the portal. */
    private static function visible(PortalSession $session): Builder
    {
        return DB::table('crm_tickets')
            ->where('sub_institute_id', $session->tenant)
            ->where('organization_id', $session->organizationId)
            ->where('portal_visible', 1)
            ->whereNull('deleted_at');
    }

    /** The products this customer may name: their organisation's, shown to the portal. */
    private static function ownProducts(PortalSession $session): Builder
    {
        return DB::table('crm_customer_products as cp')
            ->where('cp.sub_institute_id', $session->tenant)
            ->where('cp.organization_id', $session->organizationId)
            ->where('cp.portal_visible', 1)
            ->whereNull('cp.deleted_at');
    }

    /** @param list<object> $rows */
    private static function summaries(PortalSession $session, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(fn (object $row) => (int) $row->id, $rows);
        $replies = DB::table('crm_ticket_comments')->where('sub_institute_id', $session->tenant)->whereIn('ticket_id', $ids)
            ->where('visibility', TicketConversation::CUSTOMER)->groupBy('ticket_id')->selectRaw('ticket_id, MAX(created_at) as last_at')->pluck('last_at', 'ticket_id');
        // A change of status is something the customer sees; an internal note is not, so `updated_at` of the ticket itself is not used.
        $moves = DB::table('crm_ticket_status_history')->whereIn('ticket_id', $ids)->groupBy('ticket_id')->selectRaw('ticket_id, MAX(created_at) as last_at')->pluck('last_at', 'ticket_id');

        $named = array_values(array_filter(array_map(fn (object $row) => (int) ($row->customer_product_id ?? 0), $rows)));
        $products = $named === [] ? collect() : self::ownProducts($session)
            ->join('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'cp.product_master_id')->on('pm.sub_institute_id', '=', 'cp.sub_institute_id'))
            ->whereIn('cp.id', $named)->pluck('pm.name', 'cp.id');

        return array_map(function (object $row) use ($replies, $moves, $products) {
            $status = (string) $row->status;
            $moments = array_filter([(string) $row->created_at, (string) ($replies[$row->id] ?? ''), (string) ($moves[$row->id] ?? '')]);

            return [
                'id' => (string) $row->id,
                'number' => (string) $row->ticket_no,
                'subject' => (string) $row->title,
                'status' => $status,
                'statusLabel' => self::STATUS_LABELS[$status] ?? $status,
                'priority' => (string) ($row->priority ?: 'Normal'),
                'productName' => $products[(int) ($row->customer_product_id ?? 0)] ?? null,
                'createdAt' => ApiTime::iso($row->created_at),
                'updatedAt' => ApiTime::iso($moments === [] ? null : max($moments)),
                'lastReplyAt' => ApiTime::iso($replies[$row->id] ?? null),
                'needsYou' => $status === self::WAITING,
            ];
        }, $rows);
    }

    /**
     * The names of the people who wrote the messages: contacts of this tenant (kept after removal, their old messages stay signed) and staff.
     *
     * @param  list<object>  $comments
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private static function authors(PortalSession $session, array $comments): array
    {
        $contactIds = array_values(array_unique(array_filter(array_map(fn (object $c) => (int) ($c->contact_id ?? 0), $comments))));
        $userIds = array_values(array_unique(array_filter(array_map(fn (object $c) => (int) ($c->created_by ?? 0), $comments))));

        $contacts = $contactIds === [] ? [] : DB::table('crm_contacts')->where('sub_institute_id', $session->tenant)->whereIn('id', $contactIds)
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn (object $c) => [(int) $c->id => CustomerProducts::personName($c->first_name, $c->last_name) ?? 'A colleague'])->all();
        $staff = $userIds === [] ? [] : DB::table('tbluser')->where('sub_institute_id', $session->tenant)->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name'])->mapWithKeys(fn (object $u) => [(int) $u->id => CustomerProducts::personName($u->first_name, $u->last_name)])
            ->filter()->all();

        return [$contacts, $staff];
    }

    /** Tells the staff member who has the ticket. A failed notice never turns the customer's request into an error: the ticket is already saved. */
    private static function tell(PortalSession $session, ?int $userId, string $title, string $body): void
    {
        if (! $userId) {
            return;
        }

        try {
            NotificationController::notify($session->tenant, $userId, 'portal_ticket', $title, $body);
        } catch (\Throwable $e) {
            Log::warning('Customer Portal notice could not be written.', ['tenant' => $session->tenant, 'error' => $e::class]);
        }
    }
}
