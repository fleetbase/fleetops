<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Notifications\DriverHoursLimitReached;
use Fleetbase\FleetOps\Notifications\DriverShiftAlert;
use Fleetbase\FleetOps\Support\DriverHours;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Warns drivers about their hours and reminds them their shift is starting.
 *
 *   - Online drivers whose organization holds them to a drivers' hours rule
 *     set: a break due in 30 minutes, again at 15, and a limit reached
 *     (driving with no break, driving for the day, time on duty). A limit
 *     reached is also told to dispatch (DriverHoursLimitReached, to whoever
 *     the organization chose in its notification settings).
 *   - Offline drivers whose shift starts in about 15 minutes.
 *
 * Each warning is sent once: for a break, once per stretch of driving since
 * the last break; for a day's limit, once per day of duty; a reminder once per
 * shift.
 */
class WatchDriverHours extends Command
{
    protected $signature = 'fleetops:watch-driver-hours {--dry : Say what would be sent without sending it}';

    protected $description = 'Warn drivers that a break is due or a drivers\' hours limit is reached, and remind them their shift is starting.';

    public function handle(): int
    {
        $lock = Cache::lock('fleetops:watch-driver-hours', 300);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        $dry  = (bool) $this->option('dry');
        $sent = 0;

        try {
            $rulesByCompany = [];
            Driver::query()->withoutGlobalScopes()->where('online', 1)->whereNull('deleted_at')->whereNotNull('company_uuid')
                ->chunkById(200, function ($drivers) use (&$rulesByCompany, $dry, &$sent) {
                    foreach ($drivers as $driver) {
                        $company = $driver->company_uuid;
                        if (!array_key_exists($company, $rulesByCompany)) {
                            $rulesByCompany[$company] = NavigatorSettings::hoursRules($company);
                        }
                        if (!$rulesByCompany[$company]) {
                            continue;
                        }
                        try {
                            $sent += $this->warnAboutHours($driver, $dry);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                });

            $sent += $this->remindShiftsStarting($dry);
        } finally {
            $lock->release();
        }

        $this->info(($dry ? 'Would send ' : 'Sent ') . $sent . ' alert(s).');

        return self::SUCCESS;
    }

    protected function warnAboutHours(Driver $driver, bool $dry): int
    {
        $clocks = DriverHours::clocks($driver);
        if (!$clocks || !$clocks['on_duty'] || $clocks['on_break']) {
            return 0;
        }

        $sent      = 0;
        $dutyStart = $clocks['duty_started_at'];
        // A stretch of driving runs from the last break that counted (or the start of duty).
        $stretch = data_get($clocks, 'break.last.counts') === 'full' || data_get($clocks, 'break.last.counts') === 'second_part'
            ? data_get($clocks, 'break.last.ended_at')
            : $dutyStart;

        $breakLeft = (int) $clocks['break']['left_s'];
        $needed    = (int) round($clocks['break']['needed_s'] / 60);
        $limitText = static::duration($clocks['break']['limit_s']);

        if ($breakLeft <= 0) {
            $sent += $this->once($driver, "break-limit:{$stretch}", $dry, fn () => $this->limit($driver, 'break', "{$limitText} driving with no break", "Stop when it's safe and take {$needed} min. Dispatch has been told."));
        } elseif ($breakLeft <= 15 * 60) {
            $sent += $this->once($driver, "break-15:{$stretch}", $dry, fn () => $driver->notify(new DriverShiftAlert($driver, 'break_due', 'Break due in ' . max(1, (int) ceil($breakLeft / 60)) . ' min', "You have {$needed} min of break to take. Stop when it's safe.", ['minutes' => (int) ceil($breakLeft / 60)])));
        } elseif ($breakLeft <= 30 * 60) {
            $sent += $this->once($driver, "break-30:{$stretch}", $dry, fn () => $driver->notify(new DriverShiftAlert($driver, 'break_due', 'Break due in ' . (int) ceil($breakLeft / 60) . ' min', "Plan a {$needed} min break at your next waypoint.", ['minutes' => (int) ceil($breakLeft / 60)])));
        }

        if ((int) $clocks['day']['left_s'] <= 0) {
            $sent += $this->once($driver, "day-limit:{$dutyStart}", $dry, fn () => $this->limit($driver, 'day', static::duration($clocks['day']['limit_s']) . ' driving today', "That's today's driving. Finish when it's safe. Dispatch has been told."));
        }
        if ((int) $clocks['duty']['left_s'] <= 0) {
            $sent += $this->once($driver, "duty-limit:{$dutyStart}", $dry, fn () => $this->limit($driver, 'duty', static::duration($clocks['duty']['limit_s']) . ' on duty', "That's the most for one day. Finish when it's safe. Dispatch has been told."));
        }

        return $sent;
    }

    protected function limit(Driver $driver, string $limit, string $title, string $body): void
    {
        $driver->notify(new DriverShiftAlert($driver, 'limit_reached', $title, $body, ['limit' => $limit]));
        NotificationRegistry::notify(DriverHoursLimitReached::class, $driver, ['limit' => $limit]);
    }

    protected function remindShiftsStarting(bool $dry): int
    {
        $now   = Carbon::now();
        $sent  = 0;
        $items = ScheduleItem::whereBetween('start_at', [$now->copy()->addMinutes(5), $now->copy()->addMinutes(20)])
            ->whereIn('status', Driver::LIVE_SHIFT_STATUSES)
            ->whereNotNull('assignee_uuid')
            ->get();

        foreach ($items as $item) {
            $driver = Driver::where('uuid', $item->assignee_uuid)->first();
            if (!$driver || $driver->online) {
                continue;
            }
            try {
                if (!(bool) NavigatorSettings::get($driver->company_uuid)['driverShifts']) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue;
            }
            $timezone = DriverShifts::timezone($driver);
            $minutes  = max(1, (int) round($now->diffInSeconds($item->start_at, true) / 60));
            $start    = $item->start_at->copy()->setTimezone($timezone)->format('H:i');
            $sent += $this->once($driver, "shift-starting:{$item->uuid}", $dry, fn () => $driver->notify(new DriverShiftAlert($driver, 'shift_starting', "Your shift starts at {$start}", "In {$minutes} min. Go online when you're ready.", ['shift' => $item->public_id, 'minutes' => $minutes])));
        }

        return $sent;
    }

    protected function once(Driver $driver, string $key, bool $dry, callable $send): int
    {
        $key = 'fleetops:driver-hours-alert:' . $driver->uuid . ':' . $key;
        if ($dry) {
            $this->line(($driver->public_id ?? $driver->uuid) . ' ' . $key . (Cache::has($key) ? ' (already sent)' : ''));

            return Cache::has($key) ? 0 : 1;
        }
        if (!Cache::add($key, 1, now()->addHours(30))) {
            return 0;
        }
        $send();

        return 1;
    }

    protected static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        $hours   = intdiv($minutes, 60);
        $rest    = $minutes % 60;

        return $rest ? sprintf('%d h %02d', $hours, $rest) : "{$hours} h";
    }
}
