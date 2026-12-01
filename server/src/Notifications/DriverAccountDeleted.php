<?php

namespace Fleetbase\FleetOps\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A driver deleted their own account from the Navigator app. Sent to the
 * organization's administrators, so they know the driver profile is gone and
 * any work it held needs someone else.
 *
 * Carries plain values, not models: the driver and possibly the user are
 * already deleted by the time a queued copy runs.
 */
class DriverAccountDeleted extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Driver Account Deleted';
    public static string $description = 'Notify the organization\'s administrators when a driver deletes their own account from the Navigator app.';
    public static string $package     = 'fleet-ops';

    public function __construct(
        public string $driverId,
        public ?string $driverName,
        public ?string $driverEmail,
        public ?string $driverPhone,
        public string $organizationName,
        public bool $userDeleted,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $who     = $this->driverName ?: $this->driverId;
        $contact = implode(', ', array_filter([$this->driverEmail, $this->driverPhone]));

        $mail = (new MailMessage())
            ->subject("{$who} deleted their driver account")
            ->line("{$who}" . ($contact ? " ({$contact})" : '') . " deleted their driver account in {$this->organizationName} from the Navigator app.")
            ->line('Their driver profile and their membership of the organization have been removed, and they were signed out. Orders they were assigned to are now unassigned.');

        if ($this->userDeleted) {
            $mail->line('They belonged to no other organization, so their Fleetbase account was deleted as well.');
        }

        return $mail;
    }

    public function toArray($notifiable): array
    {
        return [
            'event'        => 'driver.account_deleted',
            'driver_id'    => $this->driverId,
            'driver_name'  => $this->driverName,
            'user_deleted' => $this->userDeleted,
            'message'      => sprintf('%s deleted their driver account from the Navigator app.', $this->driverName ?: $this->driverId),
        ];
    }
}
