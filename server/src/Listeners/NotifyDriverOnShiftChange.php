<?php

namespace Fleetbase\FleetOps\Listeners;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Notifications\DriverShiftChanged;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Models\Setting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Listener: NotifyDriverOnShiftChange.
 *
 * Tells the driver a shift of theirs was created, moved or cancelled. Fires on
 * the core ScheduleItemCreated / ScheduleItemUpdated events, and from
 * Observers\ScheduleItemShiftObserver for shifts the console saves directly
 * (which raise no event). The same change is told once whichever path it came by.
 *
 * The driver hears it in the Navigator app (push and socket); the email goes
 * out only when the organization turned on `notify_drivers_on_shift_change` in
 * its scheduling settings.
 */
class NotifyDriverOnShiftChange implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * @param object $event Either ScheduleItemCreated or ScheduleItemUpdated
     */
    public function handle($event): void
    {
        $scheduleItem = $event->scheduleItem ?? null;
        if (!$scheduleItem instanceof ScheduleItem) {
            return;
        }

        static::deliver($scheduleItem, $event instanceof \Fleetbase\Events\ScheduleItemCreated);
    }

    public static function deliver(ScheduleItem $scheduleItem, bool $isNew): void
    {
        $driver = static::driverOf($scheduleItem);
        if (!$driver) {
            return;
        }

        // A shift that is already over is history, not news.
        if ($scheduleItem->end_at && $scheduleItem->end_at->isPast()) {
            return;
        }

        // The observer and the event can both report one save.
        $stamp = $scheduleItem->updated_at ? $scheduleItem->updated_at->getTimestamp() : 0;
        if (!Cache::add('fleetops:shift-changed:' . $scheduleItem->uuid . ':' . $stamp . ':' . ($isNew ? 'new' : 'changed'), 1, 120)) {
            return;
        }

        $settings = static::schedulingSettings($scheduleItem->company_uuid ?? $driver->company_uuid);
        $sendMail = (bool) data_get($settings, 'notify_drivers_on_shift_change', false);

        $driver->notify(new DriverShiftChanged($scheduleItem, $isNew, $driver, $sendMail));
    }

    /** The driver the shift is assigned to, else the driver whose schedule it is on. */
    public static function driverOf(ScheduleItem $scheduleItem): ?Driver
    {
        if ($scheduleItem->assignee_uuid) {
            $driver = Driver::where('uuid', $scheduleItem->assignee_uuid)->first();
            if ($driver) {
                return $driver;
            }
        }

        $schedule = $scheduleItem->schedule()->with('subject')->first();

        return $schedule && $schedule->subject instanceof Driver ? $schedule->subject : null;
    }

    protected static function schedulingSettings(?string $companyUuid): array
    {
        try {
            $settings = Setting::lookupForCompany($companyUuid, 'fleet-ops.scheduling-settings', []);
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($settings) ? $settings : [];
    }
}
