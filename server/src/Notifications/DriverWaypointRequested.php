<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells dispatch a driver asked to add a waypoint to an order (Navigator, "Ask to add a
 * waypoint"; on only when the organisation turned on allowDriverAddOrderWaypoints). The
 * order is unchanged until dispatch approves. The people it reaches are chosen in the
 * console's notification settings.
 */
class DriverWaypointRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public static string $name        = 'Driver Waypoint Requested';
    public static string $description = 'Notify when a driver asks to add a waypoint to an order. The order is not changed until dispatch approves.';
    public static string $package     = 'fleet-ops';

    public function __construct(public Order $order, public array $context = [])
    {
    }

    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        $mail = (new MailMessage())
            ->subject($this->sentence())
            ->line($this->sentence());
        if (!empty($this->context['address'])) {
            $mail->line('Where: ' . $this->context['address']);
        }
        if (!empty($this->context['note'])) {
            $mail->line('Note: ' . $this->context['note']);
        }

        return $mail->line(!empty($this->context['applied']) ? 'It is on the order and the driver\'s route now.' : 'The order is unchanged until you approve the request.');
    }

    public function toArray($notifiable): array
    {
        return [
            'event'      => !empty($this->context['applied']) ? 'order.waypoint_added' : 'order.waypoint_requested',
            'subject'    => 'Driver asked to add a waypoint',
            'order_id'   => $this->order->public_id,
            'order_uuid' => $this->order->uuid,
            'request_id' => $this->context['request_id'] ?? null,
            'address'    => $this->context['address'] ?? null,
            'note'       => $this->context['note'] ?? null,
            'message'    => $this->sentence(),
            // The approval is on the route's panel (Operations › Routes).
            'manifest_id' => $this->context['manifest_id'] ?? null,
            'route'       => 'console.fleet-ops.operations.routes.index',
            'query'       => array_filter(['manifest' => $this->context['manifest_id'] ?? null]),
            'url'         => !empty($this->context['manifest_id']) ? \Fleetbase\Support\Utils::consoleUrl('fleet-ops/operations/routes', ['manifest' => $this->context['manifest_id']]) : null,
        ];
    }

    protected function sentence(): string
    {
        $driver = $this->context['driver'] ?? 'A driver';
        $number = $this->order->trackingNumber?->tracking_number ?? $this->order->public_id;

        return !empty($this->context['applied'])
            ? "{$driver} added a waypoint to order {$number}."
            : "{$driver} asked to add a waypoint to order {$number}.";
    }
}
