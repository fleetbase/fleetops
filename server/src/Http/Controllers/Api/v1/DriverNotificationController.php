<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverInbox;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A driver's own notifications, as the Navigator app lists them (the bell on Home and
 * Me › Activity). Everything a driver is sent except chat and offers is kept here, for
 * 30 days; see {@see DriverInbox}.
 *
 *   GET    /v1/drivers/{id}/notifications                    ?kind=order|issue|document|shift|message|money|vehicle  &unread=1  &page=1  &limit=50
 *   POST   /v1/drivers/{id}/notifications/read               { ids: [] } | { subject: "order_…" } | { kind } | { all: true }
 *   POST   /v1/drivers/{id}/notifications/unread             { ids: [] }   (undoing "mark all read")
 *   POST   /v1/drivers/{id}/notifications/clear              { ids: [] } | { all: true }
 *   DELETE /v1/drivers/{id}/notifications/{notification}
 *
 * Every answer carries `meta.unread` (the bell's number) and `meta.unread_by_kind` (the chips').
 * A driver's own token reaches only their own list; an organization's API key reaches any
 * of its drivers'.
 */
class DriverNotificationController extends Controller
{
    use ResolvesOwnDriver;

    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT     = 100;

    public function index(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        DriverInbox::prune($driver);

        $limit = max(1, min(static::MAX_LIMIT, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));

        $query = DriverInbox::query($driver);
        $kind  = $request->input('kind');
        if (is_string($kind) && in_array($kind, DriverInbox::KINDS, true)) {
            $query->where('data->kind', $kind);
        }
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }

        $total = (clone $query)->count();
        $rows  = $query->skip(($page - 1) * $limit)->take($limit + 1)->get();
        $more  = $rows->count() > $limit;
        $rows  = $rows->take($limit);

        $orderIds = $rows->map(fn ($row) => data_get($row->data, 'subject.type') === 'order' ? data_get($row->data, 'subject.id') : null)->filter()->all();
        $own      = DriverInbox::ownOrders($driver, $orderIds);

        return response()->json([
            'data' => $rows->map(fn ($row) => DriverInbox::present($row, $own))->values(),
            'meta' => array_merge($this->counts($driver), [
                'total'     => $total,
                'page'      => $page,
                'limit'     => $limit,
                'has_more'  => $more,
                'keep_days' => DriverInbox::KEEP_DAYS,
                'as_of'     => Carbon::now()->toIso8601String(),
            ]),
        ]);
    }

    public function read(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $query = DriverInbox::query($driver)->whereNull('read_at');
        if (!$this->narrow($query, $request, true)) {
            return response()->apiError('Say which to mark read: ids, subject, kind or all.', 422);
        }

        $ids     = (clone $query)->pluck('id')->all();
        $changed = $ids ? DriverInbox::query($driver)->whereIn('id', $ids)->update(['read_at' => Carbon::now()]) : 0;

        return response()->json(['marked' => $changed, 'ids' => $ids, 'meta' => $this->counts($driver)]);
    }

    public function unread(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $ids = $this->ids($request);
        if (!$ids) {
            return response()->apiError('Say which to mark unread: ids.', 422);
        }

        $changed = DriverInbox::query($driver)->whereIn('id', $ids)->update(['read_at' => null]);

        return response()->json(['marked' => $changed, 'meta' => $this->counts($driver)]);
    }

    public function clear(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $query = DriverInbox::query($driver);
        if (!$this->narrow($query, $request, false)) {
            return response()->apiError('Say which to clear: ids or all.', 422);
        }

        $cleared = $query->delete();

        return response()->json(['cleared' => $cleared, 'meta' => $this->counts($driver)]);
    }

    public function destroy(string $id, string $notification)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        // Clearing what is already gone is not an error: an offline clear replays after a second phone cleared it.
        $cleared = DriverInbox::query($driver)->where('id', $notification)->delete();

        return response()->json(['cleared' => $cleared, 'meta' => $this->counts($driver)]);
    }

    /** Narrows a query to what the request names; false when it names nothing. */
    protected function narrow($query, Request $request, bool $bySubject): bool
    {
        $ids = $this->ids($request);
        if ($ids) {
            $query->whereIn('id', $ids);

            return true;
        }

        $subject = $request->input('subject');
        if ($bySubject && is_string($subject) && $subject !== '') {
            $query->where('data->subject->id', $subject);

            return true;
        }

        $kind = $request->input('kind');
        if ($bySubject && is_string($kind) && in_array($kind, DriverInbox::KINDS, true)) {
            $query->where('data->kind', $kind);

            return true;
        }

        return $request->boolean('all');
    }

    protected function ids(Request $request): array
    {
        $ids = $request->input('ids', $request->input('notifications', []));
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        return array_values(array_filter((array) $ids, fn ($value) => is_string($value) && $value !== ''));
    }

    protected function counts(Driver $driver): array
    {
        $unread = DriverInbox::unread($driver);

        return ['unread' => $unread['total'], 'unread_by_kind' => $unread['by_kind']];
    }
}
