<?php

namespace Fleetbase\FleetOps\Observers;

use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Support\DriverIssues;

/**
 * Tells the driver who reported an issue when somebody else moves it to another
 * status (Navigator: an "Issue update" push and an `issue.updated` socket event).
 */
class IssueObserver
{
    public function updated(Issue $issue): void
    {
        if (!$issue->wasChanged('status')) {
            return;
        }

        $actor = session('user');
        DriverIssues::notifyStatusChanged($issue, $issue->getOriginal('status'), $issue->status, is_string($actor) ? $actor : null);
    }
}
