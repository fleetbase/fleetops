<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells dispatch a driver reached a drivers' hours limit (driving with no break,
 * driving for the day, or time on duty), as the Navigator app counts them. The
 * people it reaches are chosen in the console's notification settings.
 */
class DriverHoursLimitReached extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Driver Hours Limit Reached';
    public static string $description = 'Notify when a driver reaches a drivers\' hours limit: driving with no break, driving for the day, or time on duty.';
    public static string $package     = 'fleet-ops';

    public function __construct(public Driver $driver, public array $context = [])
    {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject(($this->driver->name ?? 'A driver') . ' reached a drivers\' hours limit')
            ->line($this->sentence())
            ->line('The count comes from the driver\'s phone and is a guide, not a tachograph record.');
    }

    public function toArray($notifiable): array
    {
        return [
            'event'       => 'driver.hours_limit_reached',
            'driver_id'   => $this->driver->public_id,
            'driver_uuid' => $this->driver->uuid,
            'context'     => $this->context,
            'message'     => $this->sentence(),
        ];
    }

    protected function sentence(): string
    {
        $name = $this->driver->name ?? $this->driver->public_id;

        return match ($this->context['limit'] ?? 'break') {
            'day'   => "{$name} has driven the day's limit.",
            'duty'  => "{$name} has been on duty for the day's limit.",
            default => "{$name} has driven the limit without a break.",
        };
    }
}
