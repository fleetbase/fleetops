<?php

namespace Fleetbase\FleetOps\Providers;

use Brick\Geo\Engine\GeometryEngineRegistry;
use Brick\Geo\Engine\GEOSEngine;
use Fleetbase\FleetOps\Support\CustomerAppReview;
use Fleetbase\FleetOps\Support\NavigatorReview;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Support\NotificationRegistry;
use Fleetbase\Support\Utils;
use Illuminate\Database\Eloquent\Relations\Relation;

// Never taken in any environment that can run this file: core-api is a hard
// composer dependency, so the class is always present by the time the package
// autoloads. It exists to give a readable failure to anyone assembling the
// package tree by hand.
// @codeCoverageIgnoreStart
if (!Utils::classExists(CoreServiceProvider::class)) {
    throw new \Exception('FleetOps cannot be loaded without `fleetbase/core-api` installed!');
}
// @codeCoverageIgnoreEnd

/**
 * FleetOps service provider.
 */
class FleetOpsServiceProvider extends CoreServiceProvider
{
    /**
     * The observers registered with the service provider.
     *
     * @var array
     */
    public $observers = [
        \Fleetbase\FleetOps\Models\Order::class                  => \Fleetbase\FleetOps\Observers\OrderObserver::class,
        \Fleetbase\FleetOps\Models\Payload::class                => \Fleetbase\FleetOps\Observers\PayloadObserver::class,
        \Fleetbase\FleetOps\Models\Place::class                  => \Fleetbase\FleetOps\Observers\PlaceObserver::class,
        \Fleetbase\FleetOps\Models\ServiceRate::class            => \Fleetbase\FleetOps\Observers\ServiceRateObserver::class,
        \Fleetbase\FleetOps\Models\PurchaseRate::class           => \Fleetbase\FleetOps\Observers\PurchaseRateObserver::class,
        \Fleetbase\FleetOps\Models\ServiceArea::class            => \Fleetbase\FleetOps\Observers\ServiceAreaObserver::class,
        \Fleetbase\FleetOps\Models\Zone::class                   => \Fleetbase\FleetOps\Observers\ZoneObserver::class,
        \Fleetbase\FleetOps\Models\TrackingNumber::class         => \Fleetbase\FleetOps\Observers\TrackingNumberObserver::class,
        \Fleetbase\FleetOps\Models\Driver::class                 => \Fleetbase\FleetOps\Observers\DriverObserver::class,
        \Fleetbase\FleetOps\Models\Vehicle::class                => \Fleetbase\FleetOps\Observers\VehicleObserver::class,
        \Fleetbase\FleetOps\Models\Fleet::class                  => \Fleetbase\FleetOps\Observers\FleetObserver::class,
        \Fleetbase\FleetOps\Models\Contact::class                => \Fleetbase\FleetOps\Observers\ContactObserver::class,
        \Fleetbase\Models\User::class                            => \Fleetbase\FleetOps\Observers\UserObserver::class,
        \Fleetbase\Models\Company::class                         => \Fleetbase\FleetOps\Observers\CompanyObserver::class,
        \Fleetbase\Models\CompanyUser::class                     => \Fleetbase\FleetOps\Observers\CompanyUserObserver::class,
        \Fleetbase\Models\Category::class                        => \Fleetbase\FleetOps\Observers\CategoryObserver::class,
        \Fleetbase\FleetOps\Models\WorkOrder::class              => \Fleetbase\FleetOps\Observers\WorkOrderObserver::class,
        \Fleetbase\FleetOps\Models\Issue::class                  => \Fleetbase\FleetOps\Observers\IssueObserver::class,
        // Marks a driver's shift dispatch changed, and tells the driver (the console saves shifts without events).
        \Fleetbase\Models\ScheduleItem::class                    => \Fleetbase\FleetOps\Observers\ScheduleItemShiftObserver::class,
    ];

    /**
     * The console commands registered with the service provider.
     *
     * @var array
     */
    public $commands = [
        \Fleetbase\FleetOps\Console\Commands\DispatchAdhocOrders::class,
        \Fleetbase\FleetOps\Console\Commands\FollowCarrierBookings::class,
        \Fleetbase\FleetOps\Console\Commands\OverflowToCarriers::class,
        \Fleetbase\FleetOps\Console\Commands\DispatchOrders::class,
        \Fleetbase\FleetOps\Console\Commands\MoveSampleFleet::class,
        \Fleetbase\FleetOps\Console\Commands\CreateOrderConfig::class,
        \Fleetbase\FleetOps\Console\Commands\TrackOrderDistanceAndTime::class,
        \Fleetbase\FleetOps\Console\Commands\FixDriverCompanies::class,
        \Fleetbase\FleetOps\Console\Commands\FixCustomerCompanies::class,
        \Fleetbase\FleetOps\Console\Commands\FixLegacyOrderConfigs::class,
        \Fleetbase\FleetOps\Console\Commands\FixInvalidPolymorphicRelationTypeNamespaces::class,
        \Fleetbase\FleetOps\Console\Commands\AssignDriverRoles::class,
        \Fleetbase\FleetOps\Console\Commands\AssignCustomerRoles::class,
        \Fleetbase\FleetOps\Console\Commands\AuditCustomerUserConflicts::class,
        \Fleetbase\FleetOps\Console\Commands\SimulateOrderRouteNavigation::class,
        \Fleetbase\FleetOps\Console\Commands\DebugOrderTracker::class,
        \Fleetbase\FleetOps\Console\Commands\PurgeUnpurchasedServiceQuotes::class,
        \Fleetbase\FleetOps\Console\Commands\SendDriverNotification::class,
        \Fleetbase\FleetOps\Console\Commands\ReplayVehicleLocations::class,
        \Fleetbase\FleetOps\Console\Commands\SimulateGeofenceEvents::class,
        \Fleetbase\FleetOps\Console\Commands\TestEmail::class,
        \Fleetbase\FleetOps\Console\Commands\ProcessMaintenanceTriggers::class,
        \Fleetbase\FleetOps\Console\Commands\SendMaintenanceReminders::class,
        \Fleetbase\FleetOps\Console\Commands\ProcessOperationalAlerts::class,
        \Fleetbase\FleetOps\Console\Commands\SyncTelematics::class,
        \Fleetbase\FleetOps\Console\Commands\DrainTelematicInbox::class,
        \Fleetbase\FleetOps\Console\Commands\PruneTelematicsData::class,
        \Fleetbase\FleetOps\Console\Commands\WatchDriverHours::class,
        \Fleetbase\FleetOps\Console\Commands\RebuildOpenManifests::class,
        \Fleetbase\FleetOps\Console\Commands\WatchVehiclePapers::class,
    ];

    /**
     * Register any application services.
     *
     * Within the register method, you should only bind things into the
     * service container. You should never attempt to register any event
     * listeners, routes, or any other piece of functionality within the
     * register method.
     *
     * More information on this can be found in the Laravel documentation:
     * https://laravel.com/docs/8.x/providers
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);
        $this->app->register(ReportSchemaServiceProvider::class);

        // Register the GeofenceIntersectionService as a singleton so that
        // the same instance is reused across the request lifecycle, avoiding
        // repeated instantiation on high-frequency location update calls.
        $this->app->singleton(
            \Fleetbase\FleetOps\Support\GeofenceIntersectionService::class,
            fn () => new \Fleetbase\FleetOps\Support\GeofenceIntersectionService()
        );

        // Register the OrchestrationEngineRegistry as a singleton so that engines
        // registered from any service provider share the same instance.
        $this->app->singleton(
            \Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry::class,
            fn () => new \Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry()
        );

        // Register the TrackingProviderRegistry as a singleton so FleetOps core
        // and third-party extensions can share tracking intelligence providers.
        $this->app->singleton(
            \Fleetbase\FleetOps\Tracking\TrackingProviderRegistry::class,
            fn () => new \Fleetbase\FleetOps\Tracking\TrackingProviderRegistry()
        );

        // Register the fuel provider registry as a singleton so FleetOps core
        // and third-party extensions can share fuel card and fuel billing
        // providers. Extensions can register providers from their own service
        // providers with callAfterResolving(FuelProviderRegistry::class, ...).
        $this->app->singleton(
            \Fleetbase\FleetOps\Support\FuelProviders\FuelProviderRegistry::class,
            fn () => new \Fleetbase\FleetOps\Support\FuelProviders\FuelProviderRegistry()
        );

        // Register the geocoder provider registry as a singleton so the system
        // administrator can choose between Google and the geocoders extensions
        // add. Extensions register providers from their own service providers
        // with callAfterResolving(GeocoderProviderRegistry::class, ...).
        $this->app->singleton(
            \Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderRegistry::class,
            fn () => new \Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderRegistry()
        );
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     *
     * @throws \Exception if the `fleetbase/core-api` package is not installed
     */
    public function boot()
    {
        $this->registerMorphMap();
        $this->registerObservers();
        // Drivers' manifests follow their orders (route optimisation, phase 0).
        \Fleetbase\FleetOps\Support\Manifests\ManifestHooks::register();
        $this->registerCommands();

        // Carriers tell Fleetbase about their bookings; the ones Fleet-Ops made are its own to follow.
        \Fleetbase\Carriers\Carriers::listen(\Fleetbase\FleetOps\Support\CarrierDispatch::MODULE, [\Fleetbase\FleetOps\Support\CarrierDispatch::class, 'heard']);

        // What a driver's own token may do on the public API (core asks for every request
        // signed with a person's token). Every FleetOps v1 action must be listed in
        // RestrictDriverToken::RULES, or a driver's token is refused it.
        if (class_exists(\Fleetbase\Http\Middleware\GatePersonalAccessToken::class)) {
            \Fleetbase\Http\Middleware\GatePersonalAccessToken::register('fleetops.driver-token', [\Fleetbase\FleetOps\Http\Middleware\RestrictDriverToken::class, 'gate']);
        }
        $this->scheduleCommands(function ($schedule) {
            $schedule->command('fleetops:dispatch-orders')->everyMinute()->withoutOverlapping()->storeOutputInDb();
            $schedule->command('fleetops:dispatch-adhoc')->everyMinute()->withoutOverlapping()->storeOutputInDb();
            // Runs for about a minute, moving sample drivers every 10 seconds; in the
            // background so the scheduler's other commands are not held up behind it.
            $schedule->command('fleetops:move-sample-fleet')->everyMinute()->withoutOverlapping(2)->runInBackground();
            $schedule->command('fleetops:update-estimations')->everyTenMinutes()->withoutOverlapping();
            $schedule->command('fleetops:purge-service-quotes')->daily()->withoutOverlapping();
            $schedule->command('fleetops:follow-carrier-bookings')->everyMinute()->withoutOverlapping(5);
            $schedule->command('fleetops:overflow-to-carriers')->everyMinute()->withoutOverlapping(5);
            $schedule->command('fleetops:process-maintenance-triggers')->daily()->withoutOverlapping()->storeOutputInDb();
            $schedule->command('fleetops:send-maintenance-reminders')->daily()->withoutOverlapping()->storeOutputInDb();
            $schedule->command('fleetops:process-operational-alerts')->everyMinute()->withoutOverlapping()->storeOutputInDb();
            // These commands dispatch bounded jobs. A scheduler restart must not
            // leave the default 24-hour overlap lease blocking telemetry recovery.
            $schedule->command('fleetops:sync-telematics')->everyMinute()->withoutOverlapping(2)->storeOutputInDb();
            $schedule->command('fleetops:drain-telematic-inbox')->everyMinute()->withoutOverlapping(2);
            // Bounded batches per company and table; a capped run simply continues on the next tick.
            $schedule->command('fleetops:prune-telematics-data')->everyFifteenMinutes()->withoutOverlapping(14)->storeOutputInDb();
            // Drivers' hours warnings (break due, limit reached) and shift-starting reminders.
            $schedule->command('fleetops:watch-driver-hours')->everyFiveMinutes()->withoutOverlapping(10);
            // Vehicle papers that end soon or have ended, told once; the summary on Mondays.
            $schedule->command('fleetops:watch-vehicle-papers')->dailyAt('07:00')->withoutOverlapping(60)->storeOutputInDb();
        });
        $this->registerNotifications();
        $this->registerAiCapabilities();
        $this->registerSocketChannels();
        $this->registerAppReviewTypes();
        $this->registerExpansionsFrom(__DIR__ . '/../Expansions');

        // Register built-in orchestration engines.
        // Third-party engines can register themselves by resolving the
        // OrchestrationEngineRegistry singleton from their own service providers.
        $this->app->resolving(
            \Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry::class,
            function (\Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry $registry) {
                if (!$registry->has('vroom')) {
                    $registry->register(new \Fleetbase\FleetOps\Orchestration\Engines\VroomOrchestrationEngine());
                }
                if (!$registry->has('greedy')) {
                    $registry->register(new \Fleetbase\FleetOps\Orchestration\Engines\GreedyOrchestrationEngine());
                }
                if (!$registry->has('capacity')) {
                    $registry->register(new \Fleetbase\FleetOps\Orchestration\Engines\CapacityAllocationEngine());
                }
            }
        );

        // Register built-in tracking providers. Third-party extensions can
        // register additional providers from their own service providers.
        $this->app->resolving(
            \Fleetbase\FleetOps\Tracking\TrackingProviderRegistry::class,
            function (\Fleetbase\FleetOps\Tracking\TrackingProviderRegistry $registry) {
                if (!$registry->has('google_routes')) {
                    $registry->register(new \Fleetbase\FleetOps\Tracking\Providers\GoogleRoutesTrackingProvider());
                }
                if (!$registry->has('osrm')) {
                    $registry->register(new \Fleetbase\FleetOps\Tracking\Providers\OsrmTrackingProvider());
                }
                if (!$registry->has('valhalla')) {
                    $registry->register(new \Fleetbase\FleetOps\Tracking\Providers\ValhallaTrackingProvider());
                }
                if (!$registry->has('calculated')) {
                    $registry->register(new \Fleetbase\FleetOps\Tracking\Providers\CalculatedTrackingProvider());
                }
            }
        );
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'fleetops');
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'fleetops');
        $this->mergeConfigFrom(__DIR__ . '/../../config/fleetops.php', 'fleetops');
        $this->mergeConfigFrom(__DIR__ . '/../../config/telematics.php', 'telematics');
        $this->mergeConfigFrom(__DIR__ . '/../../config/afaqy.php', 'telematics.afaqy');
        $this->mergeConfigFrom(__DIR__ . '/../../config/safee.php', 'telematics.safee');
        $this->mergeConfigFrom(__DIR__ . '/../../config/telemetry.php', 'telematics.telemetry');
        $this->mergeConfigFrom(__DIR__ . '/../../config/fuel-providers.php', 'fuel-providers');
        $this->mergeConfigFrom(__DIR__ . '/../../config/api.php', 'api');
        $this->mergeConfigFrom(__DIR__ . '/../../config/cache.stores.php', 'cache.stores');
        $this->mergeConfigFrom(__DIR__ . '/../../config/geocoder.php', 'geocoder');
        $this->mergeConfigFrom(__DIR__ . '/../../config/dompdf.php', 'dompdf');

        // Register the GeometryEngine for GEOSEngine
        //
        // The geos extension is installed neither locally nor in CI, so this
        // registration cannot be exercised here. Tests inject an engine through
        // GeometryEngineRegistry directly instead.
        // @codeCoverageIgnoreStart
        if (extension_loaded('geos')) {
            GeometryEngineRegistry::set(new GEOSEngine());
        }
        // @codeCoverageIgnoreEnd
    }

    /**
     * Every name Fleet-Ops types are stored under, registered once at boot so
     * every worker can read every one of them. Order and Equipment used to add
     * theirs only when one of them first loaded, so an Octane worker that had
     * loaded an Equipment wrote a driver as "fleet-ops:driver", and a worker
     * that hadn't could not read it back (Class "fleet-ops:driver" not found).
     *
     * A type is written under its first name in the map, and each registration
     * moves its names to the front, so Order and Equipment register this same
     * list: whatever loads, the order keeps what is already stored (drivers,
     * contacts, vendors and vehicles as "Fleetbase\Models\…").
     */
    public function registerMorphMap(): void
    {
        Relation::morphMap(static::morphAliases());
    }

    /**
     * @return array<string, class-string>
     */
    public static function morphAliases(): array
    {
        return [
            'Fleetbase\\Models\\Vehicle'    => \Fleetbase\FleetOps\Models\Vehicle::class,
            '\\Fleetbase\\Models\\Vehicle'  => \Fleetbase\FleetOps\Models\Vehicle::class,
            'fleet-ops:vehicle'             => \Fleetbase\FleetOps\Models\Vehicle::class,
            'Fleetbase\\Models\\Driver'     => \Fleetbase\FleetOps\Models\Driver::class,
            '\\Fleetbase\\Models\\Driver'   => \Fleetbase\FleetOps\Models\Driver::class,
            'fleet-ops:driver'              => \Fleetbase\FleetOps\Models\Driver::class,
            'Fleetbase\\Models\\Contact'    => \Fleetbase\FleetOps\Models\Contact::class,
            '\\Fleetbase\\Models\\Contact'  => \Fleetbase\FleetOps\Models\Contact::class,
            'Fleetbase\\Models\\Vendor'     => \Fleetbase\FleetOps\Models\Vendor::class,
            '\\Fleetbase\\Models\\Vendor'   => \Fleetbase\FleetOps\Models\Vendor::class,
            'fleet-ops:trailer'             => \Fleetbase\FleetOps\Models\Trailer::class,
            // A photo or signature filed with an inspection is a platform file
            // whose subject is the submission. The console names that subject
            // the way Ember names it, so the alias has to resolve here.
            'fleet-ops:inspection-submission' => \Fleetbase\FleetOps\Models\InspectionSubmission::class,
            'fleet-ops:inspection-form'       => \Fleetbase\FleetOps\Models\InspectionForm::class,
        ];
    }

    public function registerNotifications()
    {
        // Register Notifications
        NotificationRegistry::register([
            \Fleetbase\FleetOps\Notifications\OrderAssigned::class,
            \Fleetbase\FleetOps\Notifications\OrderCanceled::class,
            \Fleetbase\FleetOps\Notifications\OrderDispatched::class,
            \Fleetbase\FleetOps\Notifications\OrderDispatchFailed::class,
            \Fleetbase\FleetOps\Notifications\OrderPing::class,
            \Fleetbase\FleetOps\Notifications\OrderFailed::class,
            \Fleetbase\FleetOps\Notifications\OrderCompleted::class,
            \Fleetbase\FleetOps\Notifications\DriverArrivedAtGeofence::class,
            \Fleetbase\FleetOps\Notifications\LateDeparture::class,
            \Fleetbase\FleetOps\Notifications\RouteDeviation::class,
            \Fleetbase\FleetOps\Notifications\ProlongedStoppage::class,
            \Fleetbase\FleetOps\Notifications\UnsafeInspection::class,
            \Fleetbase\FleetOps\Notifications\OrderChanged::class,
            \Fleetbase\FleetOps\Notifications\OrderUnassigned::class,
            \Fleetbase\FleetOps\Notifications\DriverHoursLimitReached::class,
            \Fleetbase\FleetOps\Notifications\DriverWaypointRequested::class,
            \Fleetbase\FleetOps\Notifications\DriverChangedRoute::class,
            \Fleetbase\FleetOps\Notifications\VehiclePaperAlert::class,
            \Fleetbase\FleetOps\Notifications\VehiclePapersSummary::class,
            \Fleetbase\FleetOps\Notifications\ManifestPublished::class,
        ]);

        // Register Notifiables
        NotificationRegistry::registerNotifiable([
            \Fleetbase\FleetOps\Models\Contact::class,
            \Fleetbase\FleetOps\Models\Driver::class,
            \Fleetbase\FleetOps\Models\Vendor::class,
            \Fleetbase\FleetOps\Models\Fleet::class,
            'dynamic:customer',
            'dynamic:driver',
            'dynamic:facilitator',
        ]);
    }

    /**
     * Register who may subscribe to FleetOps realtime channels, and the driver socket principal.
     */
    protected function registerSocketChannels(): void
    {
        $this->callAfterResolving(\Fleetbase\Support\SocketCluster\SocketChannelRegistry::class, function (\Fleetbase\Support\SocketCluster\SocketChannelRegistry $registry) {
            \Fleetbase\FleetOps\Support\SocketChannels::register($registry);
        });
    }

    protected function registerAiCapabilities(): void
    {
        if (!Utils::classExists(\Fleetbase\Ai\Support\AiCapabilityRegistry::class)) {
            return;
        }

        if (Utils::classExists(\Fleetbase\Ai\Support\AiQueryRegistry::class)) {
            $this->callAfterResolving(\Fleetbase\Ai\Support\AiQueryRegistry::class, function (\Fleetbase\Ai\Support\AiQueryRegistry $registry) {
                \Fleetbase\FleetOps\Support\Ai\FleetOpsAiQueryResources::register($registry);
            });
        }

        if (Utils::classExists(\Fleetbase\Ai\Support\Commands\AiCommandRegistry::class)) {
            $this->callAfterResolving(\Fleetbase\Ai\Support\Commands\AiCommandRegistry::class, function ($commands) {
                $commands->registerMany(\Fleetbase\FleetOps\Support\Ai\FleetOpsAiConsoleCommands::all());
            });
        }

        $this->callAfterResolving(\Fleetbase\Ai\Support\AiCapabilityRegistry::class, function (\Fleetbase\Ai\Support\AiCapabilityRegistry $registry) {
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\SearchResourcesCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\OperationalQueryCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\OrderInsightsCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\AssetStatusCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\DocsHelpCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\ConsoleNavigationCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\CreateOrderPreviewCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\OptimizeOrderRouteCapability());
            $registry->register(new \Fleetbase\FleetOps\Support\Ai\Capabilities\ImportOrdersPreviewCapability());

            // Tool-calling versions share their capability keys, so they replace the keyword-driven ones when
            // the installed AI extension supports tools and leave older AI extensions unaffected.
            if (interface_exists(\Fleetbase\Ai\Contracts\AIToolCapabilityInterface::class)) {
                $registry->register(new \Fleetbase\FleetOps\Support\Ai\Tools\SearchResourcesTool());
                $registry->register(new \Fleetbase\FleetOps\Support\Ai\Tools\CreateOrderTool());
                $registry->register(new \Fleetbase\FleetOps\Support\Ai\Tools\OptimizeOrderRouteTool());
                $registry->register(new \Fleetbase\FleetOps\Support\Ai\Tools\ImportOrdersTool());
            }
        });
    }

    /**
     * Registers the organization's Navigator app and customer apps with core-api's App Review
     * access, so its owner can let app store reviewers sign in to them without a texted code.
     */
    public function registerAppReviewTypes(): void
    {
        if (NavigatorReview::isAvailable()) {
            NavigatorReview::register();
        }

        if (CustomerAppReview::isAvailable()) {
            CustomerAppReview::register();
        }
    }
}
