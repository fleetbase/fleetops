<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Events\ManifestChanged;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Notifications\DriverChangedRoute;
use Fleetbase\FleetOps\Notifications\DriverRouteChanged;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tells everyone a manifest changed, once per change.
 *
 * Every path that changes a route bumps its revision (Manifest::bumpRevision) and writes
 * its history (ManifestEvents::record); both report here. What a request (or a queued job,
 * or a command) changed is collected per manifest and sent when it ends, so a burst — an
 * optimise that renumbers, recomputes and records, an order assigned with five points —
 * is one `manifest.changed`, not ten.
 *
 * Then, from what was collected:
 *   - `manifest.changed` on the driver's and the company's channels (ManifestChanged);
 *   - the driver is told (push, and their notifications list) when someone other than
 *     the driver changed the shape of the route: dispatch reordered it, locked a waypoint,
 *     added or removed a stop of no order (an order's points coming and going are told
 *     by the order's own notifications);
 *   - dispatch is told "Driver changed route" (DriverChangedRoute, to whoever the
 *     notification settings name) when the driver did, at most every few minutes per route.
 */
class ManifestBroadcasts
{
    /** What changed the shape of the route (not a stop finished, not the status). */
    public const SHAPE_TYPES = [
        ManifestEvents::TYPE_SEQUENCED,
        ManifestEvents::TYPE_STOP_ADDED,
        ManifestEvents::TYPE_STOP_REMOVED,
        ManifestEvents::TYPE_STOP_MOVED,
        ManifestPins::TYPE_STOP_PINNED,
        ManifestPins::TYPE_STOP_UNPINNED,
    ];

    /** Which reason names a burst, most telling first. */
    protected const REASON_ORDER = [
        'proposal_approved', 'proposal_declined', 'reverted',
        ManifestEvents::TYPE_SEQUENCED, ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::TYPE_STOP_REMOVED, ManifestEvents::TYPE_STOP_MOVED,
        ManifestPins::TYPE_STOP_PINNED, ManifestPins::TYPE_STOP_UNPINNED, ManifestEvents::TYPE_REBUILT,
        'proposed', ManifestEvents::TYPE_STOP_STATUS, ManifestEvents::TYPE_STATUS, ManifestEvents::TYPE_CREATED,
    ];

    /** Seconds between two "Driver changed route" notifications about one route. */
    public const DISPATCH_NOTICE_EVERY = 120;

    /** @var array<string, array{manifest: Manifest, bumped: bool, events: ManifestEvent[], reason: ?string, by: ?string}> */
    protected static array $pending = [];

    /** The application the flush is hooked to (spl_object_id). */
    protected static ?int $hookedApp = null;

    /** Turned off by tests and by commands that rewrite many routes at once. */
    public static bool $enabled = true;

    public static function bumped(Manifest $manifest): void
    {
        static::entry($manifest)['bumped'] = true;
        static::schedule();
    }

    public static function noted(Manifest $manifest, ManifestEvent $event): void
    {
        static::entry($manifest)['events'][] = $event;
        static::schedule();
    }

    /** Name the reason of what is being sent (an approval, a revert), whatever the events were. */
    public static function reason(Manifest $manifest, string $reason, ?string $by = null): void
    {
        $entry           = &static::entry($manifest);
        $entry['reason'] = $reason;
        if ($by) {
            $entry['by'] = $by;
        }
        static::schedule();
    }

    protected static function &entry(Manifest $manifest): array
    {
        $key = $manifest->uuid;
        if (!isset(static::$pending[$key])) {
            static::$pending[$key] = ['manifest' => $manifest, 'bumped' => false, 'events' => [], 'reason' => null, 'by' => null];
        }

        return static::$pending[$key];
    }

    protected static function schedule(): void
    {
        if (!static::$enabled) {
            return;
        }
        // Sent when the application this runs in ends its request or command. Octane hands each
        // request an application of its own; a queue worker keeps one, and flushes after each
        // job instead (ManifestHooks), so it is hooked once.
        $app = spl_object_id(app());
        if (static::$hookedApp === $app) {
            return;
        }
        static::$hookedApp = $app;
        try {
            app()->terminating(fn () => static::flush());
        } catch (\Throwable) {
            static::flush();
        }
    }

    /** Send what was collected. Queued jobs call this when they finish (FleetOpsServiceProvider). */
    public static function flush(): void
    {
        $pending         = static::$pending;
        static::$pending = [];
        if (!static::$enabled) {
            return;
        }

        foreach ($pending as $entry) {
            try {
                static::send($entry);
            } catch (\Throwable $e) {
                Log::warning('manifest.changed could not be sent', ['manifest' => $entry['manifest']->public_id ?? null, 'error' => $e->getMessage()]);
            }
        }
    }

    protected static function send(array $entry): void
    {
        /** @var Manifest $manifest */
        $manifest = $entry['manifest'];
        $events   = $entry['events'];
        if (!$entry['bumped'] && !$events && !$entry['reason']) {
            return;
        }

        $fresh = Manifest::withTrashed()->where('uuid', $manifest->uuid)->first() ?? $manifest;

        $types  = array_map(fn (ManifestEvent $event) => $event->type, $events);
        $reason = $entry['reason'];
        if (!$reason) {
            foreach (static::REASON_ORDER as $candidate) {
                if (in_array($candidate, $types, true)) {
                    $reason = $candidate;
                    break;
                }
            }
        }
        $reason ??= 'changed';

        $by = $entry['by'];
        if (!$by) {
            foreach ($events as $event) {
                if (in_array($event->source, [ManifestEvents::SOURCE_DRIVER, ManifestEvents::SOURCE_DISPATCH, ManifestEvents::SOURCE_ORCHESTRATOR], true)) {
                    $by = ManifestHistory::byOf($event->source);
                    break;
                }
            }
            $by ??= $events ? ManifestHistory::byOf($events[0]->source) : ManifestHistory::byOf(ManifestEvents::requestSource());
        }

        $moved = 0;
        foreach ($events as $event) {
            if ($event->type === ManifestEvents::TYPE_SEQUENCED && is_numeric(data_get($event->meta, 'moved'))) {
                $moved = max($moved, (int) data_get($event->meta, 'moved'));
            }
        }

        // The event that names the burst, for its words.
        $main = null;
        foreach ($events as $event) {
            if ($event->type === $reason) {
                $main = $event;
                break;
            }
        }
        $main ??= $events[0] ?? null;
        $names = $main ? ManifestHistory::namesFor([$main]) : [];
        $name  = $main ? ManifestHistory::nameOf((array) ($main->after ?? $main->before ?? []), $names) : null;

        // An order's points coming and going: the order's own notifications tell the driver.
        $shape       = array_values(array_filter($events, fn (ManifestEvent $event) => in_array($event->type, static::SHAPE_TYPES, true)));
        $orderPoints = array_filter($shape, fn (ManifestEvent $event) => in_array($event->type, [ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::TYPE_STOP_REMOVED], true)
            && (data_get($event->after, 'order') || data_get($event->before, 'order')));
        $orderOnly   = $shape && count($orderPoints) === count($shape);
        // Only a route the driver is on (opened or started): a draft they have not seen yet is news when they open it.
        $notice      = in_array($by, ['dispatch', 'orchestrator'], true) && $shape && !$orderOnly && !str_starts_with($reason, 'proposal_')
            && in_array($fresh->status, ['active', 'in_progress'], true);

        $summary = match (true) {
            $reason === 'proposal_withdrawn'      => 'The driver withdrew a route change',
            $by === 'driver'                      => $main ? ManifestHistory::summary($main, $names) : 'The driver changed the route',
            str_starts_with($reason, 'proposal_') => $reason === 'proposal_approved' ? 'Dispatch approved your route change' : 'Dispatch declined your route change',
            default                               => ManifestHistory::driverLine($reason === 'reverted' ? ($main?->type ?? ManifestEvents::TYPE_SEQUENCED) : $reason, $by, $moved, $name),
        };

        $data = [
            'manifest_id'       => $fresh->public_id,
            'revision'          => (int) $fresh->revision,
            'reason'            => $reason,
            'by'                => $by,
            'moved_count'       => $moved,
            'summary'           => $summary,
            'notice'            => $notice,
            'deleted'           => $fresh->trashed(),
            'pending_proposals' => ManifestApprovals::pendingCount($fresh),
            'driver_id'         => $fresh->driver_uuid ? Driver::where('uuid', $fresh->driver_uuid)->withoutGlobalScopes()->value('public_id') : null,
        ];

        event(new ManifestChanged($fresh, $data));

        if ($notice && $fresh->driver_uuid && !$fresh->trashed()) {
            static::tellDriver($fresh, $data);
        }

        $driverShape = $by === 'driver' && ($shape || in_array('proposed', $types, true));
        // A driver's request to add a waypoint to an order tells dispatch itself (DriverWaypointRequested).
        $onlyWaypointRequest = $types === ['proposed'] && data_get($events[0]->meta, 'change') === 'order_waypoint';
        if ($driverShape && !$onlyWaypointRequest && !$fresh->trashed()) {
            static::tellDispatch($fresh, $data, in_array('proposed', $types, true));
        }
    }

    protected static function tellDriver(Manifest $manifest, array $data): void
    {
        try {
            $driver = Driver::where('uuid', $manifest->driver_uuid)->withoutGlobalScopes()->first();
            $driver?->notify(new DriverRouteChanged($manifest, $data));
        } catch (\Throwable $e) {
            Log::warning('The driver could not be told their route changed', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
        }
    }

    protected static function tellDispatch(Manifest $manifest, array $data, bool $proposal): void
    {
        try {
            // Not every drag: once in a while per route, with the latest words.
            if (!$proposal && !Cache::add('manifest_dispatch_notice:' . $manifest->uuid, 1, static::DISPATCH_NOTICE_EVERY)) {
                return;
            }
            $driver = $manifest->driver_uuid ? Driver::where('uuid', $manifest->driver_uuid)->withoutGlobalScopes()->first() : null;
            NotificationRegistry::notify(DriverChangedRoute::class, $manifest, [
                'driver'   => $driver?->name ?? $driver?->public_id,
                'summary'  => $data['summary'],
                'reason'   => $data['reason'],
                'proposal' => $proposal,
                'moved'    => $data['moved_count'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Dispatch could not be told a driver changed their route', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
        }
    }
}
