<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An in-app notice written by the ENGINE itself (a workflow paused, a workflow failed too often), as opposed to the `notify` step a person put in a workflow.
 *
 * In-app only, never mail: the bell is the product telling you something in your own workspace. It is idempotent the same way a `notify` step is: one event per
 * fact (the event store's UNIQUE idempotency key), and `g2g_notification` has UNIQUE(event_id, user_id, channel), so a repeat of the same fact writes nothing.
 * A failure here is logged and swallowed: telling someone must never be what stops the engine.
 */
final class Notices
{
    /**
     * @param  list<int>  $userIds
     * @return int how many notices were newly written
     */
    public static function send(int $tenant, array $userIds, string $eventType, string $subject, string $body, string $factKey, ?string $url = null, ?int $automationId = null): int
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($userIds === []) {
            return 0;
        }

        try {
            $eventId = Audit::record($eventType, $tenant, $automationId, null, ['subject' => $subject], 'automation:notice:' . $factKey);
            if ($eventId === null) {
                // The same fact was recorded before: use that event, so the notices below are absorbed by the unique key.
                $eventId = (int) DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('idempotency_key', 'automation:notice:' . $factKey)->value('id') ?: null;
            }
            if ($eventId === null) {
                return 0;
            }

            $written = 0;
            foreach ($userIds as $userId) {
                $written += DB::table('g2g_notification')->insertOrIgnore([
                    'sub_institute_id' => $tenant,
                    'user_id' => $userId,
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'channel' => 'inapp',
                    'subject' => mb_substr($subject, 0, 255),
                    'body' => mb_substr($body, 0, 2000),
                    'action_url' => $url === null ? null : mb_substr($url, 0, 255),
                    'recipient_reason' => 'workflow',
                    'created_at' => Utc::str(Utc::now()),
                ]);
            }

            return $written;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** The owner and every administrator of the organisation, once each. @return list<int> */
    public static function ownerAndAdministrators(int $tenant, int $ownerId): array
    {
        $admins = (new TargetResolver())->peopleWithRole($tenant, 'administrator');

        return array_values(array_unique(array_merge([$ownerId], $admins)));
    }
}
