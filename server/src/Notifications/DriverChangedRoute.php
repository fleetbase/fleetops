<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\Support\Utils;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells dispatch a driver changed their route from the app (reordered it, optimised it,
 * pinned a waypoint, added or removed a stop of their own), or proposed a change for
 * approval when the organisation holds drivers' route changes. The people it reaches are
 * chosen in the console's notification settings. It links to the route's panel under
 * Operations › Routes.
 */
class DriverChangedRoute extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Driver Changed Route';
    public static string $description = 'Notify when a driver changes the order of their route, or proposes a change for approval.';
    public static string $package     = 'fleet-ops';

    public function __construct(public Manifest $manifest, public array $context = [])
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $proposal = (bool) ($this->context['proposal'] ?? false);

        return [
            'event'       => 'manifest.driver_changed',
            'subject'     => $proposal ? 'Driver proposed a route change' : 'Driver changed route',
            'message'     => $this->sentence(),
            'summary'     => $this->context['summary'] ?? null,
            'reason'      => $this->context['reason'] ?? null,
            'moved_count' => (int) ($this->context['moved'] ?? 0),
            'proposal'    => $proposal,
            'manifest_id' => $this->manifest->public_id,
            'driver'      => $this->context['driver'] ?? null,
            'route'       => 'console.fleet-ops.operations.routes.index',
            'query'       => ['manifest' => $this->manifest->public_id],
            'url'         => static::panelUrl($this->manifest),
        ];
    }

    public static function panelUrl(Manifest $manifest): ?string
    {
        try {
            return Utils::consoleUrl('fleet-ops/operations/routes', ['manifest' => $manifest->public_id, 'date' => $manifest->scheduled_date?->toDateString()]);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function sentence(): string
    {
        $driver  = $this->context['driver'] ?? 'A driver';
        $summary = $this->context['summary'] ?? null;

        // The summary names the driver already ("Ana Lima reordered the route · 3 waypoints moved").
        return $summary ?: $driver . ' changed their route.';
    }
}
