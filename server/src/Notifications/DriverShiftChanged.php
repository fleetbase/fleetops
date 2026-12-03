<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverAlerts;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Push\Concerns\PushesToApps;
use Fleetbase\Push\Contracts\SendsToPushApps;
use Fleetbase\Push\PushAppChannel;
use Fleetbase\Support\PushNotification;
use Fleetbase\Support\Utils;
use Illuminate\Broadcasting\Channel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Tells a driver a shift was added to their schedule, moved or cancelled.
 *
 * It reaches the Navigator app (push, and live on the driver's channel) unless
 * the driver switched off "new work" alerts; it is also emailed when the
 * organization turned on "notify drivers on shift change" in its scheduling
 * settings.
 */
class DriverShiftChanged extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Driver Shift Changed';
    public static string $description = 'Notify a driver when their shift schedule is created or updated.';
    public static string $package     = 'fleet-ops';

    public ScheduleItem $scheduleItem;
    public bool $isNew;
    public bool $sendMail;
    public ?string $driverUuid     = null;
    public ?string $driverPublicId = null;
    public string $title;
    public string $message;
    public array $data = [];

    public function __construct(ScheduleItem $scheduleItem, bool $isNew = true, ?Driver $driver = null, bool $sendMail = false)
    {
        $this->scheduleItem   = $scheduleItem;
        $this->isNew          = $isNew;
        $this->sendMail       = $sendMail;
        $this->driverUuid     = $driver?->uuid;
        $this->driverPublicId = $driver?->public_id;

        $timezone = $driver ? DriverShifts::timezone($driver) : config('app.timezone', 'UTC');
        $local    = fn ($moment) => $moment ? $moment->copy()->setTimezone($timezone) : null;
        $start    = $local($scheduleItem->start_at);
        $end      = $local($scheduleItem->end_at);
        $hours    = ($start ? $start->format('H:i') : '—') . '–' . ($end ? $end->format('H:i') : '—');
        $day      = $start ? $start->format('D j M') : '';

        $change   = data_get($scheduleItem->meta, 'dispatch_change');
        $wasStart = is_array($change) && !empty($change['from_start_at']) ? $local(Carbon::parse($change['from_start_at'])) : null;
        $wasEnd   = is_array($change) && !empty($change['from_end_at']) ? $local(Carbon::parse($change['from_end_at'])) : null;

        if ($isNew) {
            $this->title   = 'New shift: ' . $day;
            $this->message = "You're on {$day}, {$hours}.";
        } elseif ($scheduleItem->status === 'cancelled') {
            $this->title   = 'Shift cancelled: ' . $day;
            $this->message = "Dispatch cancelled your shift on {$day}, {$hours}.";
        } else {
            $this->title   = 'Shift changed: ' . $day;
            $this->message = $wasStart && $wasEnd
                ? "Now {$hours}, was " . $wasStart->format('H:i') . '–' . $wasEnd->format('H:i') . '.'
                : "Your shift on {$day} is now {$hours}.";
        }

        $this->data = [
            'id'       => $scheduleItem->public_id,
            'type'     => 'driver_shift_changed',
            'is_new'   => $isNew,
            'status'   => $scheduleItem->status,
            'start_at' => $scheduleItem->start_at?->toIso8601String(),
            'end_at'   => $scheduleItem->end_at?->toIso8601String(),
        ];
    }

    public function via($notifiable): array
    {
        $channels = ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class];
        if ($this->sendMail && data_get($notifiable, 'email')) {
            $channels[] = 'mail';
        }

        return DriverAlerts::channels($notifiable, 'new_work', $channels);
    }

    public function broadcastType()
    {
        return 'driver.shift_changed';
    }

    public function broadcastOn()
    {
        return array_values(array_filter([
            $this->driverUuid ? new Channel('driver.' . $this->driverUuid) : null,
            $this->driverPublicId ? new Channel('driver.' . $this->driverPublicId) : null,
        ]));
    }

    public function toMail($notifiable): MailMessage
    {
        $message = (new MailMessage())
            ->subject($this->title)
            ->line($this->message);

        $notes = data_get($this->scheduleItem->meta, 'notes');
        if ($notes) {
            $message->line('Notes: ' . $notes);
        }

        $message->action('View Schedule', Utils::consoleUrl('fleet-ops/operations/scheduler'));

        return $message;
    }

    public function toArray($notifiable = null): array
    {
        return [
            'event' => 'driver.shift_changed',
            'title' => $this->title,
            'body'  => $this->message,
            'data'  => $this->data,
        ];
    }

    public function toBroadcast($notifiable)
    {
        return new BroadcastMessage([
            'id'          => uniqid('event_'),
            'api_version' => config('api.version'),
            'event'       => 'driver.shift_changed',
            'created_at'  => now()->toDateTimeString(),
            'data'        => $this->data + ['title' => $this->title, 'body' => $this->message],
        ]);
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'driver_shift_changed');
    }
}
