<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Notifications\IssueUpdated;
use Fleetbase\Models\Activity;
use Fleetbase\Models\Comment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * An issue as the driver who reported it follows it in the Navigator app.
 *
 * The console has nineteen statuses; a driver reads four words (Open, In
 * progress, Resolved, Closed). This class holds that grouping, the rule for
 * which statuses a driver's own token may set, the "latest word" each issue in
 * the driver's list carries, and the notification that tells the driver when
 * dispatch moves their issue or writes to them.
 */
class DriverIssues
{
    public const GROUP_OPEN        = 'open';
    public const GROUP_IN_PROGRESS = 'in_progress';
    public const GROUP_RESOLVED    = 'resolved';
    public const GROUP_CLOSED      = 'closed';

    /** Statuses read as "In progress". */
    public const IN_PROGRESS = ['in_progress', 'in_review', 'pending_review', 'escalated', 'awaiting_parts', 'awaiting_vendor'];

    /** Statuses read as "Resolved": fixed, whether or not it is still being watched. */
    public const RESOLVED = ['resolved', 'completed', 'monitoring'];

    /** Statuses read as "Closed": nothing more will happen. */
    public const CLOSED = ['closed', 'wont_fix', 'duplicate', 'canceled', 'cancelled'];

    /** What a driver sends to close and to reopen; stored slugged (`re-opened`), compared normalized. */
    public const DRIVER_CLOSE  = 'closed';
    public const DRIVER_REOPEN = 're_opened';

    /**
     * `In Progress`, `in-progress` and `in_progress` are one status (the model slugs
     * whatever it is given, so the console's `in_progress` is stored `in-progress`).
     */
    public static function normalize(?string $status): string
    {
        return is_string($status) ? (string) preg_replace('/[\s_-]+/', '_', strtolower(trim($status))) : '';
    }

    /**
     * The driver's word for a status. Anything not known, a status an organization
     * made up included, is Open, so it can never hide a live issue.
     */
    public static function groupOf(?string $status): string
    {
        $status = static::normalize($status);
        if (in_array($status, static::CLOSED, true)) {
            return static::GROUP_CLOSED;
        }
        if (in_array($status, static::RESOLVED, true)) {
            return static::GROUP_RESOLVED;
        }
        if (in_array($status, static::IN_PROGRESS, true)) {
            return static::GROUP_IN_PROGRESS;
        }

        return static::GROUP_OPEN;
    }

    /**
     * The statuses in a group, as stored (slugged), for filtering a query by the driver's word.
     *
     * @return string[]
     */
    public static function storedStatusesOf(string $group): array
    {
        $statuses = match ($group) {
            static::GROUP_IN_PROGRESS => static::IN_PROGRESS,
            static::GROUP_RESOLVED    => static::RESOLVED,
            static::GROUP_CLOSED      => static::CLOSED,
            default                   => [],
        };

        return array_values(array_unique(array_merge($statuses, array_map(fn ($status) => Str::slug($status), $statuses))));
    }

    /** The driver's word in English, for a push title. */
    public static function groupLabel(string $group): string
    {
        return match ($group) {
            static::GROUP_IN_PROGRESS => 'In progress',
            static::GROUP_RESOLVED    => 'Resolved',
            static::GROUP_CLOSED      => 'Closed',
            default                   => 'Open',
        };
    }

    /**
     * What to call the issue in a notification: its title unless it is the model's
     * default ("Issue reported on …"), else the category, else the start of the report.
     */
    public static function heading(Issue $issue): string
    {
        $title = trim((string) $issue->title);
        if ($title !== '' && !Str::startsWith($title, 'Issue reported on ')) {
            return $title;
        }

        $report = trim(strip_tags((string) $issue->report));
        if ($report !== '') {
            return Str::limit(Str::before($report, "\n"), 60);
        }

        if ($issue->category) {
            return Str::headline((string) $issue->category);
        }

        return 'Your issue';
    }

    /**
     * Why a driver's token may not set this status on this issue, or null when it may.
     *
     * A driver's own token (the Navigator app) may only close an issue they reported
     * once it is resolved, and only when the organization lets drivers close; and only
     * reopen one that is resolved or closed, when it lets drivers reopen. Any other
     * status is dispatch's to set. Sending the status the issue already has is not a
     * change, and API keys and the console are never refused here.
     */
    public static function refusalForDriverStatus(Issue $issue, $status, ?string $userUuid): ?string
    {
        if ($status === null || $status === '') {
            return null;
        }

        $wanted  = static::normalize((string) $status);
        $current = static::normalize($issue->status);
        if ($wanted === $current) {
            return null;
        }

        if (!static::isTheDriversIssue($issue, $userUuid)) {
            return 'Only the driver who reported this issue can change its status from the app.';
        }

        $currentGroup = static::groupOf($current);

        if ($wanted === static::DRIVER_CLOSE) {
            if (!NavigatorSettings::allowsDriverCloseIssues($issue->company_uuid)) {
                return 'Dispatch closes resolved issues.';
            }
            if ($currentGroup !== static::GROUP_RESOLVED) {
                return 'An issue can be closed from the app once it is resolved.';
            }

            return null;
        }

        if ($wanted === static::DRIVER_REOPEN) {
            if (!NavigatorSettings::allowsDriverReopenIssues($issue->company_uuid)) {
                return 'Dispatch reopens issues. Report it again instead.';
            }
            if (!in_array($currentGroup, [static::GROUP_RESOLVED, static::GROUP_CLOSED], true)) {
                return 'Only a resolved or closed issue can be reopened.';
            }

            return null;
        }

        return 'Dispatch sets this status. From the app an issue can only be closed or reopened.';
    }

    /**
     * Whether the request is signed with a user's own token (the Navigator app) rather
     * than an organization's API key. See {@see DriverToken}, the one place that decides.
     */
    public static function isUserTokenRequest($request): bool
    {
        try {
            return DriverToken::isPersonToken($request instanceof \Illuminate\Http\Request ? $request : null);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the issue is the one this user (a driver's user) reported, or is filed against them.
     */
    public static function isTheDriversIssue(Issue $issue, ?string $userUuid): bool
    {
        if (!$userUuid) {
            return false;
        }

        if ($issue->reported_by_uuid && $issue->reported_by_uuid === $userUuid) {
            return true;
        }

        if (!$issue->driver_uuid) {
            return false;
        }

        return Driver::withoutGlobalScopes()->where('uuid', $issue->driver_uuid)->where('user_uuid', $userUuid)->exists();
    }

    /**
     * The newest thing that happened to each issue that the driver would want to read
     * on the list: a note (not an internal one) or a status change, with who and when.
     * Two queries for the whole page, not one per row.
     *
     * @param Collection<int, Issue> $issues
     *
     * @return array<string, array> keyed by issue uuid
     */
    public static function latestUpdates(Collection $issues, ?string $viewerUuid): array
    {
        $uuids = $issues->pluck('uuid')->filter()->values()->all();
        if (!$uuids) {
            return [];
        }

        $latest = [];
        $keep   = function (string $issueUuid, array $update) use (&$latest) {
            $held = $latest[$issueUuid] ?? null;
            // Rows come newest first, so on the same second the first one seen stays.
            if (!$held || (string) $update['created_at'] > (string) $held['created_at']) {
                $latest[$issueUuid] = $update;
            }
        };

        try {
            $comments = Comment::withoutGlobalScopes()
                ->without(['author', 'replies'])
                ->with(['author:uuid,name'])
                ->where('subject_type', Issue::class)
                ->whereIn('subject_uuid', $uuids)
                ->whereNull('deleted_at')
                ->visibleToCustomers()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(500)
                ->get();

            foreach ($comments->groupBy('subject_uuid') as $issueUuid => $rows) {
                $comment = $rows->first();
                $keep($issueUuid, [
                    'type'       => 'note',
                    'text'       => trim(strip_tags((string) $comment->content)),
                    'actor_name' => data_get($comment, 'author.name'),
                    'by_you'     => $viewerUuid !== null && $comment->author_uuid === $viewerUuid,
                    'created_at' => optional($comment->created_at)->toDateTimeString(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to read the latest issue notes', ['error' => $e->getMessage()]);
        }

        try {
            $activities = Activity::with(['causer'])
                ->where('subject_type', Issue::class)
                ->whereIn('subject_id', $uuids)
                ->where('event', 'updated')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(500)
                ->get();

            foreach ($activities as $activity) {
                $from = data_get($activity->properties, 'old.status');
                $to   = data_get($activity->properties, 'attributes.status');
                if ($to === null || $from === $to) {
                    continue;
                }

                $keep($activity->subject_id, [
                    'type'       => 'status',
                    'from'       => $from,
                    'to'         => $to,
                    'actor_name' => data_get($activity, 'causer.name'),
                    'by_you'     => $viewerUuid !== null && $activity->causer_id === $viewerUuid,
                    'created_at' => optional($activity->created_at)->toDateTimeString(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to read the latest issue status changes', ['error' => $e->getMessage()]);
        }

        return $latest;
    }

    /**
     * Tells the driver who reported the issue that dispatch moved it.
     * Nothing is sent for a change the driver made themselves.
     */
    public static function notifyStatusChanged(Issue $issue, ?string $from, ?string $to, ?string $actorUuid): void
    {
        if (static::normalize($from) === static::normalize($to)) {
            return;
        }

        $driver = static::reportingDriver($issue);
        if (!$driver || ($actorUuid && $driver->user_uuid === $actorUuid)) {
            return;
        }

        static::send($driver, new IssueUpdated($driver, $issue, IssueUpdated::CHANGE_STATUS, $from, null));
    }

    /**
     * Tells the driver who reported the issue that someone wrote on it. Internal
     * (console-only) notes and the driver's own notes send nothing.
     */
    public static function notifyCommented(Comment $comment): void
    {
        if ($comment->subject_type !== Issue::class || !$comment->isVisibleToCustomers()) {
            return;
        }

        $issue = Issue::withoutGlobalScopes()->where('uuid', $comment->subject_uuid)->first();
        if (!$issue) {
            return;
        }

        $driver = static::reportingDriver($issue);
        if (!$driver || ($comment->author_uuid && $driver->user_uuid === $comment->author_uuid)) {
            return;
        }

        static::send($driver, new IssueUpdated($driver, $issue, IssueUpdated::CHANGE_NOTE, null, $comment));
    }

    /**
     * The driver who reported the issue: the driver it is filed against when their user
     * is the reporter (the app files it so), or that driver when no reporter is known.
     */
    public static function reportingDriver(Issue $issue): ?Driver
    {
        if (!$issue->driver_uuid) {
            return null;
        }

        $driver = Driver::withoutGlobalScopes()->where('uuid', $issue->driver_uuid)->whereNull('deleted_at')->first();
        if (!$driver || !$driver->user_uuid) {
            return null;
        }

        if ($issue->reported_by_uuid && $issue->reported_by_uuid !== $driver->user_uuid) {
            return null;
        }

        return $driver;
    }

    /** A notification that cannot be sent must never fail the change that caused it. */
    protected static function send(Driver $driver, IssueUpdated $notification): void
    {
        try {
            $driver->notify($notification);
        } catch (\Throwable $e) {
            Log::warning('Unable to notify the driver of an issue update', ['driver' => $driver->public_id, 'error' => $e->getMessage()]);
        }
    }
}
