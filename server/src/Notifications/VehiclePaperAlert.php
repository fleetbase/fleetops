<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Tells dispatch, once, that a paper a vehicle needs ends soon (it reached its
 * kind's warning days) or has ended. Sent by fleetops:watch-vehicle-papers to
 * the people chosen in Settings › Vehicle papers.
 *
 * `$paper`: kind_name, vehicle, vehicle_id, plate_number, paper_id, expires_at, days_left.
 */
class VehiclePaperAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Vehicle Paper Ending';
    public static string $description = 'Notify when a paper a vehicle needs ends soon, or has ended. Who is told is chosen in Settings › Vehicle papers.';
    public static string $package     = 'fleet-ops';

    /**
     * @param string $state `expiring` or `expired`
     */
    public function __construct(public string $state, public array $paper = [], public bool $email = true)
    {
    }

    public function via($notifiable): array
    {
        return $this->email ? ['database', 'mail'] : ['database'];
    }

    public function title(): string
    {
        return ($this->state === 'expired' ? 'Ended: ' : 'Ends soon: ') . ($this->paper['kind_name'] ?? 'A paper') . ' for ' . $this->vehicle();
    }

    public function sentence(): string
    {
        $kind = $this->paper['kind_name'] ?? 'A paper';
        $date = static::day($this->paper['expires_at'] ?? null);
        if ($this->state === 'expired') {
            return "{$kind} for {$this->vehicle()} ended {$date}. Renew it before the vehicle goes out.";
        }
        $days = (int) ($this->paper['days_left'] ?? 0);

        return "{$kind} for {$this->vehicle()} ends in {$days} " . ($days === 1 ? 'day' : 'days') . ", on {$date}.";
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject($this->title())
            ->line($this->sentence())
            ->action('Open Papers in Fleet-Ops', Utils::consoleUrl('fleet-ops/maintenance/papers'))
            ->line('You get this because you are chosen in Settings › Vehicle papers.');
    }

    public function toArray($notifiable): array
    {
        return [
            'event'      => $this->state === 'expired' ? 'vehicle_paper.ended' : 'vehicle_paper.ending',
            'state'      => $this->state,
            'title'      => $this->title(),
            'message'    => $this->sentence(),
            'paper_id'   => $this->paper['paper_id'] ?? null,
            'vehicle_id' => $this->paper['vehicle_id'] ?? null,
            'paper'      => $this->paper,
        ];
    }

    /** The vehicle's name and plate, as dispatch reads it: "Van 12 WD68 KXR". */
    protected function vehicle(): string
    {
        return trim(($this->paper['vehicle'] ?? 'a vehicle') . ' ' . ($this->paper['plate_number'] ?? ''));
    }

    public static function day(?string $date): string
    {
        return $date ? Carbon::parse($date)->format('j M Y') : 'with no date';
    }
}
