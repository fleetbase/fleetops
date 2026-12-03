<?php

namespace Fleetbase\FleetOps\Listeners;

use Fleetbase\Events\CommentCreated;
use Fleetbase\FleetOps\Support\DriverIssues;

/**
 * A note written on an issue reaches the driver who reported it (Navigator: an
 * "Issue update" push and an `issue.updated` socket event), unless it is an
 * internal note or the driver's own.
 */
class NotifyDriverOfIssueComment
{
    public function handle(CommentCreated $event): void
    {
        DriverIssues::notifyCommented($event->comment);
    }
}
