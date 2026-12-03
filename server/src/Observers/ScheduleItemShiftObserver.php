<?php

namespace Fleetbase\FleetOps\Observers;

use Fleetbase\FleetOps\Listeners\NotifyDriverOnShiftChange;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;

/**
 * Marks a driver's shift that dispatch changed, and tells the driver.
 *
 * The console's scheduler saves shifts straight through the resource API,
 * which raises no ScheduleItem events, so the change is caught here:
 *   - when a shift's times or status change, what it was and who changed it is
 *     kept on the shift (`meta.dispatch_change`) until the driver has seen it
 *     ("Changed by dispatch" in the app);
 *   - a shift added by hand, or one changed, is told to the driver
 *     (Listeners\NotifyDriverOnShiftChange). Shifts made in bulk from a
 *     recurring template are not each announced.
 */
class ScheduleItemShiftObserver
{
    protected const WATCHED = ['start_at', 'end_at', 'status'];

    public function updating(ScheduleItem $item): void
    {
        if (!$item->assignee_uuid || !$item->isDirty(static::WATCHED) || static::byDriver()) {
            return;
        }

        $meta = is_array($item->meta) ? $item->meta : [];
        $was  = fn (string $key) => ($value = $item->getOriginal($key)) ? Carbon::parse($value)->toIso8601String() : null;

        $userUuid                = session('user') ?: auth()->id();
        $meta['dispatch_change'] = [
            'at'            => Carbon::now()->toIso8601String(),
            'by'            => $userUuid ? User::where('uuid', $userUuid)->value('name') : null,
            'by_uuid'       => $userUuid,
            'from_start_at' => $was('start_at'),
            'from_end_at'   => $was('end_at'),
            'from_status'   => $item->getOriginal('status'),
            'seen_at'       => null,
        ];
        $item->meta = $meta;
    }

    public function updated(ScheduleItem $item): void
    {
        if (!$item->assignee_uuid || !$item->wasChanged(static::WATCHED) || static::byDriver()) {
            return;
        }

        static::tell($item, false);
    }

    public function created(ScheduleItem $item): void
    {
        // A template's occurrences are made many at a time; only a shift added on its own is announced.
        if (!$item->assignee_uuid || $item->template_uuid) {
            return;
        }

        static::tell($item, true);
    }

    protected static function tell(ScheduleItem $item, bool $isNew): void
    {
        try {
            NotifyDriverOnShiftChange::deliver($item, $isNew);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected static function byDriver(): bool
    {
        try {
            return DriverToken::isPersonToken() && DriverToken::driver() !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
