<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Support\DriverAlerts;
use Fleetbase\FleetOps\Support\DriverIssues;
use Fleetbase\Models\Comment;
use Fleetbase\Push\Concerns\PushesToApps;
use Fleetbase\Push\Contracts\SendsToPushApps;
use Fleetbase\Push\PushAppChannel;
use Fleetbase\Support\PushNotification;
use Illuminate\Broadcasting\Channel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Tells the driver who reported an issue that dispatch moved it or wrote on it.
 *
 * Title: "Issue update · In progress" (the driver's word for where it now stands).
 * Body: the issue's heading, then what dispatch wrote, or where it moved to.
 * Governed by the driver's "messages" switch: dispatch writing to them.
 */
class IssueUpdated extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public const CHANGE_STATUS = 'status';
    public const CHANGE_NOTE   = 'note';

    public static string $name        = 'Issue Updated';
    public static string $description = 'Notify the driver who reported an issue when dispatch changes its status or writes a note on it.';
    public static string $package     = 'fleet-ops';

    public string $driverUuid;
    public string $driverPublicId;
    public string $title;
    public string $message;
    public array $data = [];

    public function __construct(Driver $driver, Issue $issue, string $change, ?string $from = null, ?Comment $comment = null)
    {
        $this->driverUuid     = (string) $driver->uuid;
        $this->driverPublicId = (string) $driver->public_id;

        $group   = DriverIssues::groupOf($issue->status);
        $heading = DriverIssues::heading($issue);

        $this->title = 'Issue update · ' . DriverIssues::groupLabel($group);

        if ($change === static::CHANGE_NOTE && $comment) {
            $this->message = $heading . ': "' . Str::limit(trim(strip_tags((string) $comment->content)), 140) . '"';
        } else {
            $this->message = $heading . ': now ' . Str::lower(Str::headline((string) ($issue->status ?: 'pending'))) . '.';
        }

        $this->data = array_filter([
            'id'         => $issue->public_id,
            'type'       => 'issue_updated',
            'issue'      => $issue->public_id,
            'issue_id'   => $issue->issue_id,
            'change'     => $change,
            'status'     => $issue->status,
            'from'       => $from,
            'group'      => $group,
            'comment'    => $comment ? ($comment->public_id ?? null) : null,
            'actor_name' => $comment ? data_get($comment, 'author.name') : data_get(\Fleetbase\Models\User::where('uuid', session('user'))->first(), 'name'),
        ], fn ($value) => $value !== null && $value !== '');
    }

    public function via($notifiable)
    {
        return DriverAlerts::channels($notifiable, 'messages', ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class]);
    }

    public function broadcastType()
    {
        return 'issue.updated';
    }

    public function broadcastOn()
    {
        return [
            new Channel('driver.' . $this->driverUuid),
            new Channel('driver.' . $this->driverPublicId),
        ];
    }

    public function toArray()
    {
        return [
            'event' => 'issue.updated',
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
            'event'       => 'issue.updated',
            'created_at'  => now()->toDateTimeString(),
            'data'        => $this->data,
        ]);
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'issue_updated');
    }
}
