<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Illuminate\Console\Command;

/**
 * Backfill for route optimisation phase 0: manifests built with one drop-off stop per
 * order become one stop per point (pickup, each waypoint, drop-off).
 *
 * Only open days are touched: manifests that are not completed or cancelled and are
 * scheduled for today or later (in their driver's timezone). Past days are history and
 * are left as they were. Safe to run again: a manifest whose stops all have a role is
 * skipped. Run by the phase 0 migration; can be run by hand.
 */
class RebuildOpenManifests extends Command
{
    protected $signature = 'fleetops:rebuild-manifests {--company= : Only this company (uuid)} {--dry : Say what would be rebuilt without changing anything}';

    protected $description = 'Rebuild open drop-off-only manifests into one stop per waypoint (route optimisation phase 0 backfill).';

    public function handle(): int
    {
        $builder = app(ManifestBuilder::class);

        $query = Manifest::whereIn('status', Manifest::OPEN_STATUSES)
            ->whereExists(fn ($q) => $q->from('manifest_stops')->whereColumn('manifest_stops.manifest_uuid', 'manifests.uuid')->whereNull('manifest_stops.role')->whereNull('manifest_stops.deleted_at'))
            ->when($this->option('company'), fn ($q, $company) => $q->where('company_uuid', $company));

        $rebuilt = 0;
        $skipped = 0;
        $added   = 0;

        $query->orderBy('scheduled_date')->chunkById(100, function ($manifests) use ($builder, &$rebuilt, &$skipped, &$added) {
            foreach ($manifests as $manifest) {
                $driver = $manifest->driver_uuid ? Driver::where('uuid', $manifest->driver_uuid)->first() : null;
                $today  = ManifestBuilder::today($driver);
                $day    = $manifest->scheduled_date?->toDateString();

                if ($day && $day < $today) {
                    $skipped++;
                    continue;
                }

                if ($this->option('dry')) {
                    $this->line(sprintf('would rebuild %s (%s, %d stops)', $manifest->public_id, $day ?? 'no date', ManifestStop::where('manifest_uuid', $manifest->uuid)->count()));
                    $rebuilt++;
                    continue;
                }

                $added += $builder->rebuild($manifest, ManifestEvents::SOURCE_BACKFILL);
                $rebuilt++;
            }
        }, 'uuid');

        $this->info(sprintf('%s %d manifest(s), %d stop(s) added, %d past manifest(s) left as they were.', $this->option('dry') ? 'Would rebuild' : 'Rebuilt', $rebuilt, $added, $skipped));

        return self::SUCCESS;
    }
}
