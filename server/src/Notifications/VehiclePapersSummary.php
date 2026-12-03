<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Monday's summary of the fleet's papers: how many have ended, are missing or
 * end soon, and the worst ten. Not sent when everything is in order. Sent by
 * fleetops:watch-vehicle-papers to the people chosen in Settings › Vehicle papers.
 *
 * `$counts` as VehicleDocuments::overview() counts them; `$worst` the first ten of
 * VehicleDocuments::problems().
 */
class VehiclePapersSummary extends Notification implements ShouldQueue
{
    use Queueable;

    public const WORDS = ['expired' => 'Ended', 'missing' => 'Missing', 'expiring' => 'Ends soon'];

    public static string $name        = 'Vehicle Papers Weekly Summary';
    public static string $description = 'A Monday summary of vehicle papers that have ended, are missing or end soon. Not sent when everything is in order.';
    public static string $package     = 'fleet-ops';

    public function __construct(public array $counts = [], public array $worst = [], public bool $email = true)
    {
    }

    public function via($notifiable): array
    {
        return $this->email ? ['database', 'mail'] : ['database'];
    }

    public function title(): string
    {
        return sprintf('Vehicle papers: %d ended, %d missing, %d ending soon', $this->counts['ended'] ?? 0, $this->counts['missing'] ?? 0, $this->counts['ending'] ?? 0);
    }

    public function sentence(): string
    {
        $attention = (int) ($this->counts['attention'] ?? 0);

        return sprintf('%d of your %d vehicles %s a paper seen to.', $attention, $this->counts['total_vehicles'] ?? 0, $attention === 1 ? 'needs' : 'need');
    }

    /** "Ended · MOT certificate · Truck 5 PO67 WNE · ended 28 Nov 2026". */
    public static function line(array $problem): string
    {
        $when = match ($problem['status']) {
            'missing' => 'none on file',
            'expired' => 'ended ' . VehiclePaperAlert::day($problem['expires_at']),
            default   => 'ends ' . VehiclePaperAlert::day($problem['expires_at']),
        };

        return implode(' · ', [static::WORDS[$problem['status']], $problem['kind_name'], trim($problem['vehicle'] . ' ' . $problem['plate_number']), $when]);
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage())->subject($this->title())->line($this->sentence());
        foreach ($this->worst as $problem) {
            $mail->line(static::line($problem));
        }

        return $mail
            ->action('Open Papers in Fleet-Ops', Utils::consoleUrl('fleet-ops/maintenance/papers'))
            ->line('You get this because you are chosen in Settings › Vehicle papers.');
    }

    public function toArray($notifiable): array
    {
        return [
            'event'   => 'vehicle_paper.weekly_summary',
            'title'   => $this->title(),
            'message' => $this->sentence(),
            'counts'  => $this->counts,
            'worst'   => $this->worst,
        ];
    }
}
