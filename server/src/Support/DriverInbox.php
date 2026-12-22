<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\Notification as StoredNotification;
use Fleetbase\Support\SocketCluster\SocketClusterService;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the Navigator app lists under Notifications (the bell on Home) and Me › Activity.
 *
 * Every notification a driver is sent is also kept, once, in core's `notifications` table
 * against the driver's profile in the organization (notifiable = the Driver, so a driver who
 * works for two organizations sees each one's own list, and nothing reaches a console user's
 * bell). {@see \Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel} writes the rows;
 * `GET v1/drivers/{id}/notifications` reads them.
 *
 * A row's `data` is the same shape whichever notification wrote it:
 *
 *   kind     order | issue | document | shift | message | money | vehicle | other — the chip it files under
 *   event    the notification's own type (`order_assigned`, `issue_updated`, …)
 *   title    the push's title, body the push's body
 *   subject  { type, id, label, detail } — what it is about (an order, an issue, a document…)
 *   link     { screen, id } — where opening it takes the driver, or null
 *   meta     what the app needs to word the row (tracking number, waypoint count, times…)
 *
 * Chat is not kept here (it lives in Chat), nor are offers (they close by themselves).
 * A notification nobody wrote a description for is still kept, from its `type`, `id`,
 * `title` and `message`, so a new driver notification shows up without a change here.
 */
class DriverInbox
{
    /** Rows older than this drop off by themselves. */
    public const KEEP_DAYS = 30;

    /** The chips the app filters by. */
    public const KINDS = ['order', 'issue', 'document', 'shift', 'message', 'money', 'vehicle', 'other'];

    /** Notification types that are never kept: chat lives in Chat, offers close by themselves. */
    protected const SKIP = ['order_ping', 'chat_message_received', 'push_app_test'];

    /**
     * Keeps the notification for the driver. Never throws: a row that cannot be written
     * must not stop the push it accompanies.
     */
    public static function store(Driver $driver, Notification $notification): ?StoredNotification
    {
        try {
            $entry = static::describe($notification, $driver);
            if (!$entry) {
                return null;
            }

            $id = is_string($notification->id ?? null) && $notification->id !== '' ? $notification->id : (string) Str::uuid();

            // The same notification sent twice (a retried job) is kept once.
            $existing = StoredNotification::where('id', $id)->first();
            if ($existing) {
                return $existing;
            }

            $row = new StoredNotification();
            $row->forceFill([
                'id'              => $id,
                'type'            => get_class($notification),
                'notifiable_type' => $driver->getMorphClass(),
                'notifiable_id'   => $driver->uuid,
                'data'            => $entry,
                'read_at'         => null,
            ]);
            $row->save();

            static::announce($driver, $row);

            return $row;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The driver-facing description of a notification, or null when it is not kept.
     */
    public static function describe(Notification $notification, ?Driver $driver = null): ?array
    {
        $data  = static::dataOf($notification);
        $event = (string) ($data['type'] ?? Str::snake(class_basename($notification)));
        if (in_array($event, static::SKIP, true)) {
            return null;
        }

        $title = static::stringOf($notification, 'title') ?? (is_string($data['title'] ?? null) ? $data['title'] : null);
        $body  = static::stringOf($notification, 'message') ?? static::stringOf($notification, 'body') ?? (is_string($data['body'] ?? null) ? $data['body'] : null);

        $kind    = static::kindOf($event, $data);
        $subject = null;
        $link    = null;
        $meta    = [];

        switch (str_starts_with($event, 'route_') ? 'route' : $kind) {
            case 'route':
                // Opens Jobs › Route (the manifest named by `manifest`).
                $manifestId = is_string($data['manifest'] ?? null) ? $data['manifest'] : (is_string($data['id'] ?? null) ? $data['id'] : null);
                $subject    = $manifestId ? ['type' => 'manifest', 'id' => $manifestId] : null;
                $link       = ['screen' => 'route', 'id' => $manifestId];
                $meta       = array_filter([
                    'reason'      => $data['reason'] ?? null,
                    'decision'    => $data['decision'] ?? null,
                    'change'      => $data['change'] ?? null,
                    'moved_count' => isset($data['moved_count']) ? (int) $data['moved_count'] : null,
                    'note'        => is_string($data['reason'] ?? null) && ($data['decision'] ?? null) === 'declined' ? $data['reason'] : null,
                ], fn ($value) => $value !== null && $value !== '');
                break;

            case 'order':
                $orderId = static::orderIdOf($notification, $data);
                $order   = $orderId ? Order::where('public_id', $orderId)->with(['payload.pickup', 'payload.dropoff', 'trackingNumber'])->withoutGlobalScopes()->first() : null;
                $meta    = static::orderMeta($order);
                $subject = $orderId ? array_filter(['type' => 'order', 'id' => $orderId, 'label' => $meta['tracking_number'] ?? null, 'detail' => $meta['route'] ?? null]) : null;
                $link    = $orderId ? ['screen' => 'order', 'id' => $orderId] : null;
                if (isset($data['changes']) && is_array($data['changes'])) {
                    $meta['changes'] = array_values(array_filter($data['changes'], 'is_string'));
                }
                if (isset($data['waypoint']) || ($event === 'waypoint_completed' && isset($data['id']))) {
                    $meta['waypoint'] = $data['waypoint'] ?? $data['id'];
                }
                if (is_string($data['reason'] ?? null)) {
                    $meta['reason'] = $data['reason'];
                }
                break;

            case 'issue':
                $issueId = $data['issue'] ?? $data['id'] ?? null;
                $issue   = is_string($issueId) ? Issue::where('public_id', $issueId)->with('vehicle')->withoutGlobalScopes()->first() : null;
                $heading = $issue ? DriverIssues::heading($issue) : null;
                $meta    = array_filter([
                    'heading'    => $heading,
                    'change'     => $data['change'] ?? null,
                    'status'     => $data['status'] ?? null,
                    'group'      => $data['group'] ?? null,
                    'actor_name' => $data['actor_name'] ?? null,
                    'note'       => static::quotedNote($body, $heading),
                    'vehicle'    => $issue ? data_get($issue, 'vehicle.display_name') : null,
                    'plate'      => $issue ? data_get($issue, 'vehicle.plate_number') : null,
                ], fn ($value) => $value !== null && $value !== '');
                $subject = is_string($issueId) ? array_filter(['type' => 'issue', 'id' => $issueId, 'label' => $heading, 'detail' => $meta['vehicle'] ?? null]) : null;
                $link    = is_string($issueId) ? ['screen' => 'issue', 'id' => $issueId] : null;
                break;

            case 'document':
                $document = is_string($data['document'] ?? null) ? $data['document'] : null;
                $meta     = array_filter([
                    'document' => $document,
                    'decision' => $data['decision'] ?? null,
                    'released' => isset($data['released']) ? (bool) $data['released'] : null,
                    'note'     => ($data['decision'] ?? null) === DriverDocuments::REJECTED ? $body : null,
                    'company'  => $driver ? data_get($driver, 'company.name') : null,
                ], fn ($value) => $value !== null && $value !== '');
                $subject = array_filter(['type' => 'document', 'id' => $document ? Str::slug($document) : 'documents', 'label' => $document]);
                $link    = ['screen' => 'documents', 'id' => null];
                break;

            case 'shift':
                // A moved shift says what it was (the scheduler keeps it on the item as `dispatch_change`).
                $item   = property_exists($notification, 'scheduleItem') ? $notification->scheduleItem : null;
                $change = $item ? data_get($item, 'meta.dispatch_change') : null;
                if (is_array($change)) {
                    $data['was_start_at'] = $data['was_start_at'] ?? ($change['from_start_at'] ?? null);
                    $data['was_end_at']   = $data['was_end_at'] ?? ($change['from_end_at'] ?? null);
                }
                $meta = array_filter([
                    'status'       => is_string($data['status'] ?? null) ? $data['status'] : null,
                    'alert'        => ($data['type'] ?? null) === 'driver_shift_alert' && is_string($data['kind'] ?? null) ? $data['kind'] : null,
                    'is_new'       => isset($data['is_new']) ? (bool) $data['is_new'] : null,
                    'start_at'     => static::isoOf($data['start_at'] ?? null),
                    'end_at'       => static::isoOf($data['end_at'] ?? null),
                    'was_start_at' => static::isoOf($data['was_start_at'] ?? null),
                    'was_end_at'   => static::isoOf($data['was_end_at'] ?? null),
                ], fn ($value) => $value !== null);
                $subject = ['type' => 'shift', 'id' => is_string($data['id'] ?? null) ? $data['id'] : 'shifts'];
                $link    = ['screen' => 'shifts', 'id' => is_string($data['id'] ?? null) ? $data['id'] : null];
                break;

            case 'message':
                $meta    = array_filter(['sent_by' => $data['sent_by'] ?? null]);
                $subject = ['type' => 'message', 'id' => 'dispatch'];
                $link    = ['screen' => 'message', 'id' => null];
                break;

            default:
                $id      = is_string($data['id'] ?? null) ? $data['id'] : null;
                $subject = $id ? ['type' => $kind, 'id' => $id] : null;
                $link    = $kind === 'vehicle' ? ['screen' => 'vehicle', 'id' => $id] : ($kind === 'money' ? ['screen' => 'money', 'id' => $id] : null);
                foreach (['amount', 'currency', 'status', 'due_at'] as $key) {
                    if (isset($data[$key]) && is_scalar($data[$key])) {
                        $meta[$key] = $data[$key];
                    }
                }
        }

        return [
            'kind'    => $kind,
            'event'   => $event,
            'title'   => $title,
            'body'    => $body,
            'subject' => $subject ?: null,
            'link'    => $link,
            'meta'    => $meta ?: (object) [],
        ];
    }

    /** The chip a notification type files under. */
    public static function kindOf(string $event, array $data = []): string
    {
        return match (true) {
            str_starts_with($event, 'issue_')                                                                                                                                          => 'issue',
            str_starts_with($event, 'driver_document') || str_starts_with($event, 'document_')                                                                                         => 'document',
            str_contains($event, 'shift') || str_starts_with($event, 'schedule_')                                                                                                      => 'shift',
            $event === 'driver_message'                                                                                                                                                => 'message',
            str_contains($event, 'cash') || str_contains($event, 'handover') || str_contains($event, 'hand_over') || str_contains($event, 'earning') || str_contains($event, 'payout') => 'money',
            str_starts_with($event, 'work_order') || str_starts_with($event, 'vehicle_') || str_starts_with($event, 'maintenance')                                                     => 'vehicle',
            // The driver's route (manifest) changed, or dispatch decided a change they proposed: filed with their work.
            str_starts_with($event, 'route_')                                                                                                        => 'order',
            str_starts_with($event, 'order') || str_starts_with($event, 'waypoint') || static::looksLikeOrder($data['order'] ?? $data['id'] ?? null) => 'order',
            default                                                                                                                                  => 'other',
        };
    }

    /**
     * The stored rows of a driver, newest first, within the last {@see KEEP_DAYS} days.
     */
    public static function query(Driver $driver)
    {
        return StoredNotification::where('notifiable_type', $driver->getMorphClass())
            ->where('notifiable_id', $driver->uuid)
            ->where('created_at', '>=', Carbon::now()->subDays(static::KEEP_DAYS))
            ->orderByDesc('created_at');
    }

    /** Unread counts, overall and by kind. */
    public static function unread(Driver $driver): array
    {
        $byKind = array_fill_keys(static::KINDS, 0);
        $rows   = static::query($driver)->whereNull('read_at')->get(['id', 'data']);
        foreach ($rows as $row) {
            $kind = data_get(static::dataArray($row), 'kind', 'other');
            $byKind[isset($byKind[$kind]) ? $kind : 'other']++;
        }

        return ['total' => array_sum($byKind), 'by_kind' => $byKind];
    }

    /**
     * A stored row as the app reads it. `openable` says whether the order it is about is
     * still the driver's: a row about an order taken off them reads, it does not open.
     *
     * @param array<string, bool> $ownOrders public id => still the driver's
     */
    public static function present(StoredNotification $row, array $ownOrders = []): array
    {
        $data     = static::dataArray($row);
        $subject  = $data['subject'] ?? null;
        $openable = true;
        if (($subject['type'] ?? null) === 'order') {
            $openable = (bool) ($ownOrders[$subject['id'] ?? ''] ?? false);
        }

        return [
            'id'         => $row->id,
            'kind'       => $data['kind'] ?? 'other',
            'event'      => $data['event'] ?? null,
            'title'      => $data['title'] ?? null,
            'body'       => $data['body'] ?? null,
            'subject'    => $subject,
            'link'       => $openable ? ($data['link'] ?? null) : null,
            'openable'   => $openable && !empty($data['link']),
            'meta'       => (object) ($data['meta'] ?? []),
            'read'       => $row->read_at !== null,
            'read_at'    => $row->read_at ? Carbon::parse($row->read_at)->toIso8601String() : null,
            'created_at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
        ];
    }

    /**
     * Which of these orders are still the driver's and still to do: assigned to them and
     * neither canceled nor taken back. A completed order still opens; it is the driver's.
     *
     * @param string[] $orderIds
     *
     * @return array<string, bool>
     */
    public static function ownOrders(Driver $driver, array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter($orderIds, 'is_string')));
        if (!$orderIds) {
            return [];
        }

        $own = Order::withoutGlobalScopes()
            ->whereIn('public_id', $orderIds)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->whereNotIn('status', ['canceled'])
            ->whereNull('deleted_at')
            ->pluck('public_id')
            ->all();

        return array_fill_keys($own, true);
    }

    /** Drops this driver's rows older than {@see KEEP_DAYS} days. */
    public static function prune(Driver $driver): void
    {
        try {
            StoredNotification::where('notifiable_type', $driver->getMorphClass())
                ->where('notifiable_id', $driver->uuid)
                ->where('created_at', '<', Carbon::now()->subDays(static::KEEP_DAYS))
                ->delete();
        } catch (\Throwable $e) {
            // Pruning is housekeeping; the list is filtered by age anyway.
        }
    }

    /**
     * Tells the driver's app that its list grew, with the new unread count, so the bell
     * moves at once even for a notification that is not broadcast itself (an unassignment,
     * a shift change).
     */
    public static function announce(Driver $driver, StoredNotification $row): void
    {
        try {
            $data    = static::dataArray($row);
            $payload = [
                'event' => 'driver.notification',
                'data'  => [
                    'id'           => $driver->public_id,
                    'notification' => $row->id,
                    'kind'         => $data['kind'] ?? 'other',
                    'type'         => $data['event'] ?? null,
                    'unread'       => static::unread($driver)['total'],
                ],
            ];
            foreach (array_filter([$driver->uuid, $driver->public_id]) as $id) {
                SocketClusterService::publish('driver.' . $id, $payload);
            }
        } catch (\Throwable $e) {
            // The app also refetches when the notification's own push or event arrives.
        }
    }

    /* -- Reading a notification ------------------------------------------------------- */

    protected static function dataOf(Notification $notification): array
    {
        $data = property_exists($notification, 'data') && is_array($notification->data) ? $notification->data : [];
        if (!$data && method_exists($notification, 'toArray')) {
            try {
                $array = $notification->toArray(null);
                $data  = is_array($array['data'] ?? null) ? $array['data'] : (is_array($array) ? $array : []);
            } catch (\Throwable $e) {
                $data = [];
            }
        }

        return $data;
    }

    protected static function stringOf(Notification $notification, string $property): ?string
    {
        if (!property_exists($notification, $property)) {
            return null;
        }
        $value = $notification->{$property};

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected static function orderIdOf(Notification $notification, array $data): ?string
    {
        foreach (['order', 'order_id'] as $key) {
            if (static::looksLikeOrder($data[$key] ?? null)) {
                return $data[$key];
            }
        }
        if (static::looksLikeOrder($data['id'] ?? null)) {
            return $data['id'];
        }
        $order = property_exists($notification, 'order') ? $notification->order : null;

        return $order instanceof Order ? $order->public_id : null;
    }

    protected static function looksLikeOrder($id): bool
    {
        return is_string($id) && str_starts_with($id, 'order_');
    }

    protected static function orderMeta(?Order $order): array
    {
        if (!$order) {
            return [];
        }

        try {
            $payload   = $order->payload;
            $waypoints = $payload ? $payload->waypoints()->count() : 0;
            $pickup    = $payload ? (data_get($payload, 'pickup.name') ?: data_get($payload, 'pickup.street1')) : null;
            $dropoff   = $payload ? (data_get($payload, 'dropoff.name') ?: data_get($payload, 'dropoff.street1')) : null;
            if (!$waypoints && $payload) {
                $waypoints = count(array_filter([$payload->pickup_uuid, $payload->dropoff_uuid]));
            }

            return array_filter([
                'tracking_number' => data_get($order, 'trackingNumber.tracking_number'),
                'waypoints'       => $waypoints ?: null,
                'pickup'          => $pickup,
                'dropoff'         => $dropoff,
                'route'           => $pickup && $dropoff ? $pickup . ' → ' . $dropoff : ($dropoff ?: $pickup),
                'scheduled_at'    => static::isoOf($order->scheduled_at),
            ], fn ($value) => $value !== null && $value !== '');
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The note in an issue update's body (`Heading: "note"`), without the heading and the quotes. */
    protected static function quotedNote(?string $body, ?string $heading): ?string
    {
        if (!$body || !preg_match('/"(.+)"\s*$/s', $body, $match)) {
            return null;
        }

        return trim($match[1]);
    }

    protected static function isoOf($value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function dataArray(StoredNotification $row): array
    {
        $data = $row->data;
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : [];
    }
}
