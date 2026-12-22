<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Jobs\DispatchTelematicsRetentionJobs;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Orchestration\Support\OrchestratorSettings;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderDescriptor;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderRegistry;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderSettings;
use Fleetbase\FleetOps\Support\Geocoding\OrganizationGeocoderSettings;
use Fleetbase\FleetOps\Support\Routing\HostPolicy;
use Fleetbase\FleetOps\Support\Routing\OsrmConnection;
use Fleetbase\FleetOps\Support\Routing\RoutingEngineResolver;
use Fleetbase\FleetOps\Support\Routing\RoutingProviderPolicy;
use Fleetbase\FleetOps\Support\Telematics\Retention\RetentionPolicy;
use Fleetbase\FleetOps\Support\Telematics\Telemetry\Queue;
use Fleetbase\FleetOps\Support\TrackingPage\TrackingPageConfig;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Setting;
use Fleetbase\Services\SmsService;
use Fleetbase\Support\Auth;
use Fleetbase\Support\NotificationRegistry;
use Geocoder\Query\GeocodeQuery;
use Geocoder\StatefulGeocoder;
use GuzzleHttp\Client;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Psr\Http\Client\ClientInterface;

/**
 * Class SettingController.
 */
class SettingController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'saveEntityEditingSettings'               => 'update navigator-settings',
            'savedDriverOnboardSettings'              => 'update navigator-settings',
            'rotateDriverJoinCode'                    => 'update navigator-settings',
            'saveNavigatorAppSettings'                => 'update navigator-settings',
            'saveCustomerEnabledOrderConfigs'         => 'update order-config',
            'saveCustomerPortalPaymentConfig'         => 'update payments',
            'saveNotificationSettings'                => 'update notification-settings',
            'saveRoutingSettings'                     => 'update routing-settings',
            'saveTrackingSettings'                    => 'update tracking-settings',
            'getAdminTrackingSettings'                => 'admin',
            'getAdminRoutingProviders'                => 'admin',
            'saveAdminRoutingProviders'               => 'admin',
            'getAdminOsrmSettings'                    => 'admin',
            'saveAdminOsrmSettings'                   => 'admin',
            'getAdminGeocoderSettings'                => 'admin',
            'saveAdminGeocoderSettings'               => 'admin',
            'testAdminGeocoder'                       => 'admin',
            'getGeocoderSettings'                     => ['view geocoder-settings', 'update geocoder-settings'],
            'saveGeocoderSettings'                    => 'update geocoder-settings',
            'clearGeocoderSettings'                   => 'update geocoder-settings',
            'testGeocoder'                            => 'update geocoder-settings',
            'getOsrmSettings'                         => ['view routing-settings', 'update routing-settings'],
            'saveOsrmSettings'                        => 'update routing-settings',
            'saveAdminTrackingSettings'               => 'admin',
            'saveMapSettings'                         => 'update map-settings',
            'getAdminMapSettings'                     => 'admin',
            'saveAdminMapSettings'                    => 'admin',
            'saveSchedulingSettings'                  => 'update scheduling-settings',
            'saveOrchestratorSettings'                => 'update routing-settings',
            'saveOrchestratorCardFields'              => 'update routing-settings',
            'getAdminTelematicsSettings'              => 'admin',
            'saveAdminTelematicsSettings'             => 'admin',
            'getTelematicsSettings'                   => 'view telematics-settings',
            'saveTelematicsSettings'                  => 'update telematics-settings',
            'getTelematicsStorageUsage'               => 'admin',
            'runTelematicsRetention'                  => 'admin',
            'getTrackingPageSettings'                 => 'view tracking-page-settings',
            'saveTrackingPageSettings'                => 'update tracking-page-settings',
            'validateTrackingPageSlug'                => 'update tracking-page-settings',
            'getAdminTrackingPageSettings'            => 'admin',
            'saveAdminTrackingPageSettings'           => 'admin',
            'getAdminNavigatorAppVersion'             => 'admin',
            'saveAdminNavigatorAppVersion'            => 'admin',
            'saveNavigatorAppVersion'                 => 'update navigator-settings',
        ]);
    }

    /**
     * Save entity editing settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveEntityEditingSettings(Request $request)
    {
        // The setting is one platform-wide map keyed by order config id. Only this
        // company's order configs may be written, and other companies' entries are kept.
        $ownKeys  = $this->companyOrderConfigKeys();
        $incoming = array_intersect_key((array) $request->input('entityEditingSettings', []), array_flip($ownKeys));
        $existing = (array) ($this->settingValue('fleet-ops.entity-editing-settings') ?? []);
        $merged   = array_merge(array_diff_key($existing, array_flip($ownKeys)), $incoming);

        $this->configureSetting('fleet-ops.entity-editing-settings', $merged);

        return response()->json(['entityEditingSettings' => $incoming]);
    }

    /**
     * Retrieve entity editing settings for this company's order configs.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEntityEditingSettings()
    {
        $entityEditingSettings = (array) ($this->settingValue('fleet-ops.entity-editing-settings') ?? []);
        $entityEditingSettings = array_intersect_key($entityEditingSettings, array_flip($this->companyOrderConfigKeys()));

        return response()->json(['entityEditingSettings' => $entityEditingSettings]);
    }

    /**
     * Ids (uuid and public id) of the session company's order configs.
     */
    protected function companyOrderConfigKeys(): array
    {
        return \Fleetbase\FleetOps\Models\OrderConfig::where('company_uuid', session('company'))
            ->get(['uuid', 'public_id'])
            ->flatMap(fn ($config) => array_filter([$config->uuid, $config->public_id]))
            ->values()
            ->all();
    }

    /**
     * Retrieve driver onboard settings for the session company.
     *
     * The route still carries a company id for backwards compatibility, but only
     * the session company's settings are ever returned.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getDriverOnboardSettings($companyId = null)
    {
        $driverOnboardSettings  = $this->settingValue('fleet-ops.driver-onboard-settings.' . session('company'));
        if (!$driverOnboardSettings) {
            $driverOnboardSettings = [];
        }

        return response()->json(['driverOnboardSettings' => $driverOnboardSettings]);
    }

    /**
     * Save driver onboard settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function savedDriverOnboardSettings(Request $request)
    {
        $driverOnboardSettings              = $request->inputArray('driverOnboardSettings', []);
        $driverOnboardSettings['companyId'] = session('company');

        if (empty($driverOnboardSettings['enableDriverOnboardFromApp'])) {
            $driverOnboardSettings['driverMustProvideOnboardDocuments'] = false;
            $driverOnboardSettings['requiredOnboardDocuments']          = [];
            $driverOnboardSettings['driverOnboardAppMethod']            = '';
            $driverOnboardSettings['enableDriverOnboardFromApp']        = false;
        }

        // No documents are required unless the organization asks for them and names at least one.
        $documents = array_values(array_filter(array_map(fn ($name) => is_string($name) ? trim($name) : '', (array) ($driverOnboardSettings['requiredOnboardDocuments'] ?? []))));
        if (empty($driverOnboardSettings['driverMustProvideOnboardDocuments'])) {
            $documents                                                  = [];
            $driverOnboardSettings['driverMustProvideOnboardDocuments'] = false;
        }
        $driverOnboardSettings['requiredOnboardDocuments'] = $documents;
        unset($driverOnboardSettings['driverMustProvideOnboardDoucments']);

        // The join code is the server's: it survives a save and is never taken from the form.
        $stored = $this->settingValue('fleet-ops.driver-onboard-settings.' . $driverOnboardSettings['companyId']);
        $stored = is_array($stored) ? $stored : [];
        unset($driverOnboardSettings['joinCode']);
        if (!empty($stored['joinCode'])) {
            $driverOnboardSettings['joinCode'] = $stored['joinCode'];
        }

        $this->configureSetting('fleet-ops.driver-onboard-settings.' . $driverOnboardSettings['companyId'], $driverOnboardSettings);

        // Self sign-up needs a code for new drivers to name the organization with.
        // Read back after, since that may have just written the code.
        if (\Fleetbase\FleetOps\Support\DriverOnboarding::allowsSelfSignUp($driverOnboardSettings)) {
            \Fleetbase\FleetOps\Support\DriverOnboarding::ensureJoinCode($driverOnboardSettings['companyId']);
            $driverOnboardSettings = \Fleetbase\FleetOps\Support\DriverOnboarding::settings($driverOnboardSettings['companyId']);
        }

        return response()->json(['driverOnboardSettings' => $driverOnboardSettings]);
    }

    /**
     * What the organization shows its drivers in the Navigator app.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getNavigatorAppSettings()
    {
        return response()->json(['navigatorAppSettings' => \Fleetbase\FleetOps\Support\NavigatorSettings::get(session('company'))]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveNavigatorAppSettings(Request $request)
    {
        $settings = \Fleetbase\FleetOps\Support\NavigatorSettings::save(session('company'), $request->inputArray('navigatorAppSettings', []));

        return response()->json(['navigatorAppSettings' => $settings]);
    }

    /**
     * The organization's join code for new drivers, with the link and QR code that carry it.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getDriverJoinCode()
    {
        return response()->json($this->driverJoinCodePayload(session('company')));
    }

    /**
     * Replaces the join code. The old one, and any QR code printed with it, stops working.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function rotateDriverJoinCode()
    {
        \Fleetbase\FleetOps\Support\DriverOnboarding::rotateJoinCode(session('company'));

        return response()->json($this->driverJoinCodePayload(session('company')));
    }

    protected function driverJoinCodePayload(string $companyUuid): array
    {
        $settings = \Fleetbase\FleetOps\Support\DriverOnboarding::settings($companyUuid);
        $allowed  = \Fleetbase\FleetOps\Support\DriverOnboarding::allowsSelfSignUp($settings);
        $code     = $allowed ? \Fleetbase\FleetOps\Support\DriverOnboarding::ensureJoinCode($companyUuid) : \Fleetbase\FleetOps\Support\DriverOnboarding::joinCode($companyUuid);
        $joinLink = $code ? app(NavigatorController::class)->joinLink($code) : null;

        return [
            'selfSignUp' => $allowed,
            'joinCode'   => $code,
            // Scanning this connects the app to this server and starts sign-up for this organization.
            'joinLink'   => $joinLink,
            'qrCode'     => $joinLink ? \Fleetbase\Support\Barcode::qrCodeDataUri($joinLink, 'M') : null,
            'qrCodeSvg'  => $joinLink ? \Fleetbase\Support\Barcode::qrCodeSvg($joinLink, 'M') : null,
        ];
    }

    public function saveCustomerEnabledOrderConfigs(Request $request)
    {
        $enabledOrderConfigs = array_values($request->inputArray('enabledOrderConfigs'));
        $this->configureCompanySetting('fleet-ops.customer-enabled-order-configs', $enabledOrderConfigs);

        return response()->json($enabledOrderConfigs);
    }

    public function getCustomerEnabledOrderConfigs()
    {
        $enabledOrderConfigs = $this->lookupFromCompanySetting('fleet-ops.customer-enabled-order-configs', []);

        return response()->json(array_values($enabledOrderConfigs));
    }

    public function saveCustomerPortalPaymentConfig(Request $request)
    {
        $paymentsConfig = $request->inputArray('paymentsConfig');
        $this->configureCompanySetting('fleet-ops.customer-payments-configs', $paymentsConfig);

        return response()->json($paymentsConfig);
    }

    public function getCustomerPortalPaymentConfig()
    {
        $paymentsConfig = $this->lookupFromCompanySetting('fleet-ops.customer-payments-configs', ['paymentsEnabled' => false]);

        if (is_array($paymentsConfig)) {
            // check if payments have been onboard
            $company                                    = $this->currentCompany();
            $paymentsConfig['paymentsOnboardCompleted'] = $company && isset($company->stripe_connect_id);
        }

        return response()->json($paymentsConfig);
    }

    /**
     * Get list of all valid notifiables.
     *
     * @return \Illuminate\Http\JsonResponse The JSON response
     */
    public function getNotifiables()
    {
        return response()->json($this->notificationNotifiables());
    }

    /**
     * Get list of all valid notifiables.
     *
     * @return \Illuminate\Http\JsonResponse The JSON response
     */
    public function getNotificationRegistry()
    {
        return response()->json($this->notificationsByPackage('fleet-ops'));
    }

    /**
     * Save user notification settings.
     *
     * @param Request $request the HTTP request object containing the notification settings data
     *
     * @return \Illuminate\Http\JsonResponse a JSON response
     *
     * @throws \Exception if the provided notification settings data is not an array
     */
    public function saveNotificationSettings(Request $request)
    {
        $notificationSettings = $request->input('notificationSettings');
        if (!is_array($notificationSettings)) {
            throw new \Exception('Invalid notification settings data.');
        }
        $currentNotificationSettings = $this->lookupCompanySetting('notification_settings', []);
        $this->configureCompanySetting('notification_settings', array_merge($currentNotificationSettings, $notificationSettings));

        return response()->json([
            'status'  => 'ok',
            'message' => 'Notification settings succesfully saved.',
        ]);
    }

    /**
     * Retrieve and return the notification settings for the user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getNotificationSettings()
    {
        $notificationSettings = $this->lookupCompanySetting('notification_settings');

        return response()->json([
            'status'               => 'ok',
            'message'              => 'Notification settings successfully fetched.',
            'notificationSettings' => $notificationSettings,
        ]);
    }

    /**
     * How adhoc orders are offered by default: the ping radius, the strategy and the offer
     * timeout, kept in the company's Fleet-Ops options. Orders and order configs can override them.
     */
    public function getAdhocDispatchSettings()
    {
        $company = $this->currentCompany();

        return response()->json([
            'adhoc_distance'      => (int) ($company?->getOption('fleetops.adhoc_distance') ?? 6000),
            'adhoc_strategy'      => AdhocDispatch::companyDefault($company),
            'adhoc_offer_timeout' => (int) ($company?->getOption('fleetops.adhoc_offer_timeout') ?? AdhocDispatch::OFFER_TIMEOUT),
            'strategies'          => AdhocDispatch::describe(),
        ]);
    }

    public function saveAdhocDispatchSettings(Request $request)
    {
        $distance = $request->input('adhoc_distance');
        $strategy = $request->input('adhoc_strategy');
        $timeout  = $request->input('adhoc_offer_timeout');
        if (!is_numeric($distance) || $distance < 100 || $distance > 100000) {
            return response()->error('Choose a ping radius between 100 m and 100 km.', 422);
        }
        if (!AdhocDispatch::has($strategy)) {
            return response()->error('Choose a dispatch strategy.', 422);
        }
        if (!is_numeric($timeout) || $timeout < AdhocDispatch::MIN_OFFER_TIMEOUT || $timeout > AdhocDispatch::MAX_OFFER_TIMEOUT) {
            return response()->error('Choose an offer time between ' . AdhocDispatch::MIN_OFFER_TIMEOUT . ' and ' . AdhocDispatch::MAX_OFFER_TIMEOUT . ' seconds.', 422);
        }

        $company = $this->currentCompany();
        if (!$company) {
            return response()->error('No organization found.', 404);
        }

        $company->setOption('fleetops.adhoc_distance', (int) $distance);
        $company->setOption('fleetops.adhoc_strategy', $strategy);
        $company->setOption('fleetops.adhoc_offer_timeout', (int) $timeout);
        $company->save();

        return response()->json(['status' => 'ok', 'message' => 'Dispatch settings saved.']);
    }

    /**
     * The adhoc dispatch strategies an order, order config or company can use.
     */
    public function getAdhocDispatchStrategies()
    {
        return response()->json(['strategies' => AdhocDispatch::describe()]);
    }

    /**
     * Save routing settings.
     *
     * @param Request $request the HTTP request object containing the routing settings data
     *
     * @return \Illuminate\Http\JsonResponse a JSON response
     */
    public function saveRoutingSettings(Request $request)
    {
        $displayEngine      = $request->input('display_engine', $request->input('router', RoutingProviderPolicy::defaultDisplayEngine()));
        $optimizationEngine = $request->input('optimization_engine', $displayEngine);
        $unit               = $request->input('unit', 'km');

        foreach ([$displayEngine, $optimizationEngine] as $engine) {
            if (!RoutingProviderPolicy::allows($engine, $this->policyCompanyUuid())) {
                return response()->error($this->providerDisabledMessage($engine), 422);
            }
        }

        $this->configureCompanySetting('routing', [
            'router'                      => $displayEngine,
            'display_engine'              => $displayEngine,
            'optimization_engine'         => $optimizationEngine,
            'routing_display_engine'      => $displayEngine,
            'routing_optimization_engine' => $optimizationEngine,
            'unit'                        => $unit,
        ]);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Routing settings succesfully saved.',
        ]);
    }

    /**
     * Retrieve and return the routing settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getRoutingSettings()
    {
        $companyUuid       = $this->policyCompanyUuid();
        $defaultDisplay    = RoutingProviderPolicy::defaultDisplayEngine();
        $defaultOptimizing = RoutingProviderPolicy::defaultOptimizationEngine();
        $routingSettings   = $this->lookupCompanySetting('routing', ['unit' => 'km']);
        $savedDisplay      = data_get($routingSettings, 'display_engine', data_get($routingSettings, 'routing_display_engine', data_get($routingSettings, 'router')));
        $savedOptimizing   = data_get($routingSettings, 'optimization_engine', data_get($routingSettings, 'routing_optimization_engine', $savedDisplay));

        // Platform defaults fill in what the organization never chose, and replace an engine the administrator switched off
        $displayEngine                                  = RoutingProviderPolicy::engineFor($savedDisplay, $defaultDisplay, $companyUuid);
        $optimizationEngine                             = RoutingProviderPolicy::engineFor($savedOptimizing, $defaultOptimizing, $companyUuid);
        $routingSettings['allowed_providers']           = RoutingProviderPolicy::allowedProviders($companyUuid);
        $routingSettings['router']                      = $displayEngine;
        $routingSettings['display_engine']              = $displayEngine;
        $routingSettings['optimization_engine']         = $optimizationEngine;
        $routingSettings['routing_display_engine']      = $displayEngine;
        $routingSettings['routing_optimization_engine'] = $optimizationEngine;

        // always default to km if no unit is set
        if (!isset($routingSettings['unit'])) {
            $routingSettings['unit'] = 'km';
        }

        // The OSRM server the console draws OSRM routes with (not a secret)
        $osrm                                = OsrmConnection::resolve($companyUuid);
        $routingSettings['osrm_host']        = $osrm['host'];
        $routingSettings['osrm_host_source'] = $osrm['source'];

        return response()->json($routingSettings);
    }

    /**
     * The system OSRM server (Admin -> Fleet-Ops -> Routing): the saved host, the
     * OSRM_HOST starting value, and the server in use for organizations without
     * their own.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminOsrmSettings()
    {
        return response()->json([
            'api_host'         => data_get($this->lookupSetting(OsrmConnection::SETTING_KEY, []), 'api_host'),
            'environment_host' => config('fleetops.osrm.host'),
            'host'             => OsrmConnection::host(),
        ]);
    }

    /**
     * Save the system OSRM server. Administrators may use private addresses; the
     * host must still be an http(s) URL without credentials. Blank clears it.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminOsrmSettings(Request $request)
    {
        $host = $this->submittedOsrmHost($request, true);
        if (!is_string($host) && $host !== null) {
            return $host;
        }

        $this->configureSetting(OsrmConnection::SETTING_KEY, ['api_host' => $host]);
        OsrmConnection::forget();

        return $this->getAdminOsrmSettings();
    }

    /**
     * The organization's own OSRM server, if any, and the server it otherwise uses.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOsrmSettings()
    {
        return response()->json([
            'api_host'    => data_get($this->lookupCompanySetting(OsrmConnection::SETTING_KEY, []), 'api_host'),
            'system_host' => OsrmConnection::host(),
        ]);
    }

    /**
     * Save the organization's own OSRM server. The host must be a public address
     * (unless OSRM_ALLOW_PRIVATE_HOSTS is set). Blank clears it.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveOsrmSettings(Request $request)
    {
        $host = $this->submittedOsrmHost($request, OsrmConnection::allowsPrivateHosts());
        if (!is_string($host) && $host !== null) {
            return $host;
        }

        $this->configureCompanySetting(OsrmConnection::SETTING_KEY, ['api_host' => $host]);
        OsrmConnection::forget($this->policyCompanyUuid());

        return $this->getOsrmSettings();
    }

    /**
     * The submitted OSRM host without a trailing slash, null when blank, or a
     * 422 response when the host policy refuses it.
     */
    protected function submittedOsrmHost(Request $request, bool $allowPrivateHosts): mixed
    {
        $host = rtrim(trim((string) $request->input('api_host')), '/');
        if ($host === '') {
            return null;
        }

        $violation = HostPolicy::violation($host, $allowPrivateHosts);
        if ($violation !== null) {
            return response()->error($violation, 422);
        }

        return $host;
    }

    /**
     * Save order tracking intelligence settings.
     *
     * @param Request $request the HTTP request object containing tracking settings
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveTrackingSettings(Request $request)
    {
        // The provider is the organization's routing engine; only tracking behaviour is saved here
        $config = $this->trackingDefaults();

        $this->configureCompanySetting('tracking', [
            'traffic_enabled'                  => $request->boolean('traffic_enabled', data_get($config, 'traffic_enabled', true)),
            'cache_ttl_seconds'                => (int) $request->input('cache_ttl_seconds', data_get($config, 'cache_ttl_seconds', 60)),
            'route_cache_ttl_seconds'          => (int) $request->input('route_cache_ttl_seconds', data_get($config, 'route_cache_ttl_seconds', 600)),
            'stale_location_threshold_seconds' => (int) $request->input('stale_location_threshold_seconds', data_get($config, 'stale_location_threshold_seconds', 300)),
            'default_vehicle_speed_kph'        => (float) $request->input('default_vehicle_speed_kph', data_get($config, 'default_vehicle_speed_kph', 35)),
            'alerts'                           => $this->normalizeTrackingAlertSettings((array) $request->input('alerts', data_get($config, 'alerts', []))),
        ]);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Tracking settings succesfully saved.',
        ]);
    }

    /**
     * Retrieve order tracking intelligence settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTrackingSettings()
    {
        $config           = $this->trackingDefaults();
        $trackingSettings = $this->lookupCompanySetting('tracking', [
            'traffic_enabled'                  => data_get($config, 'traffic_enabled', true),
            'cache_ttl_seconds'                => data_get($config, 'cache_ttl_seconds', 60),
            'route_cache_ttl_seconds'          => data_get($config, 'route_cache_ttl_seconds', 600),
            'stale_location_threshold_seconds' => data_get($config, 'stale_location_threshold_seconds', 300),
            'default_vehicle_speed_kph'        => data_get($config, 'default_vehicle_speed_kph', 35),
            'alerts'                           => data_get($config, 'alerts', $this->trackingAlertDefaults()),
        ]);
        // Provider choices saved before tracking followed the routing engine are no longer used
        unset($trackingSettings['provider'], $trackingSettings['fallbacks']);
        $trackingSettings['alerts']         = $this->normalizeTrackingAlertSettings(data_get($trackingSettings, 'alerts', []));
        $trackingSettings['routing_engine'] = RoutingEngineResolver::resolve($this->policyCompanyUuid());

        return response()->json($trackingSettings);
    }

    /**
     * The routing provider policy: which providers organizations may use, the
     * platform's default engines and per-organization exceptions.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminRoutingProviders()
    {
        return response()->json(array_merge(RoutingProviderPolicy::settings(), [
            'available_providers' => collect(RoutingProviderPolicy::PROVIDERS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values()->all(),
        ]));
    }

    /**
     * Save the routing provider policy. Takes effect on every worker within
     * RoutingProviderPolicy::CACHE_TTL seconds.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminRoutingProviders(Request $request)
    {
        $this->saveRoutingProviderPolicy($request->only(['providers', 'defaults', 'server_routing', 'exceptions']));

        return $this->getAdminRoutingProviders();
    }

    /**
     * The geocoder (Admin -> Platform -> Maps and routing): the chosen provider,
     * each provider's settings without its secrets, and every registered
     * provider with its availability, capabilities and settings schema.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminGeocoderSettings()
    {
        return response()->json(GeocoderSettings::forConsole($this->geocoderProviders()));
    }

    /**
     * Save the geocoder choice. Takes effect on every worker within
     * GeocoderSettings::CACHE_TTL seconds. A secret submitted empty keeps the
     * saved one.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminGeocoderSettings(Request $request)
    {
        $input     = $request->only(['provider', 'providers', 'timeout', 'google_fallback', 'organizations']);
        $violation = GeocoderSettings::violation($input, $this->geocoderProviders());
        if ($violation !== null) {
            return response()->error($violation, 422);
        }

        GeocoderSettings::save($input, $this->geocoderProviders());

        return $this->getAdminGeocoderSettings();
    }

    /**
     * Look one address up with the submitted settings, saved or not, and
     * answer with the first result or the provider's error. Google is not
     * asked as a fallback, so the answer is the chosen provider's own.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function testAdminGeocoder(Request $request)
    {
        $address = trim((string) $request->input('address'));
        if ($address === '') {
            return response()->error('Enter an address to look up.', 422);
        }

        $registry  = $this->geocoderProviders();
        $key       = strtolower(trim((string) $request->input('provider')));
        $submitted = (array) $request->input('settings', []);
        $violation = GeocoderSettings::violation(['provider' => $key, 'providers' => [$key => $submitted]], $registry);
        if ($violation !== null) {
            return response()->error($violation, 422);
        }

        $descriptor = $registry->findByKey($key);
        $timeout    = GeocoderSettings::normalize(['timeout' => $request->input('timeout')])['timeout'];

        return $this->geocoderTestResponse($descriptor, $address, fn () => $descriptor->make(
            GeocoderSettings::submittedSettings($descriptor, $submitted),
            $this->geocoderHttpClient($key === GeocoderProviderRegistry::GOOGLE ? null : $timeout)
        ));
    }

    /**
     * The organization's own geocoder: whether it may have one, its choice and
     * settings without the secrets, the providers it may choose, and the
     * geocoder in effect. Nothing of the system's settings is returned.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getGeocoderSettings()
    {
        $company = $this->policyCompanyUuid();
        if (!$company) {
            return response()->error('No organization to read geocoder settings for.', 400);
        }

        return response()->json(OrganizationGeocoderSettings::forConsole($company, $this->geocoderProviders()));
    }

    /**
     * Save the organization's own geocoder. Refused unless the administrator
     * allows organizations that provider; every URL must be a public address
     * (unless GEOCODER_ALLOW_PRIVATE_HOSTS is set). A secret submitted empty
     * keeps the saved one.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveGeocoderSettings(Request $request)
    {
        $company = $this->policyCompanyUuid();
        if (!$company) {
            return response()->error('No organization to save geocoder settings for.', 400);
        }

        $input     = $request->only(['provider', 'providers']);
        $violation = OrganizationGeocoderSettings::violation($company, $input, $this->geocoderProviders());
        if ($violation !== null) {
            return response()->error($violation, 422);
        }

        OrganizationGeocoderSettings::save($company, $input, $this->geocoderProviders());

        return $this->getGeocoderSettings();
    }

    /**
     * Remove the organization's own geocoder and its settings, so it uses the
     * system geocoder again. Allowed whatever the administrator's policy is.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function clearGeocoderSettings()
    {
        $company = $this->policyCompanyUuid();
        if (!$company) {
            return response()->error('No organization to clear geocoder settings for.', 400);
        }

        OrganizationGeocoderSettings::clear($company);

        return $this->getGeocoderSettings();
    }

    /**
     * Look one address up with the organization's submitted settings, saved or
     * not, under the same checks as saving them. Neither the system geocoder
     * nor Google is asked, so the answer is the organization's provider's own.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function testGeocoder(Request $request)
    {
        $company = $this->policyCompanyUuid();
        if (!$company) {
            return response()->error('No organization to test a geocoder for.', 400);
        }

        $address = trim((string) $request->input('address'));
        if ($address === '') {
            return response()->error('Enter an address to look up.', 422);
        }

        $registry  = $this->geocoderProviders();
        $key       = strtolower(trim((string) $request->input('provider')));
        $submitted = (array) $request->input('settings', []);
        $violation = OrganizationGeocoderSettings::violation($company, ['provider' => $key, 'providers' => [$key => $submitted]], $registry);
        if ($violation !== null) {
            return response()->error($violation, 422);
        }

        $descriptor = $registry->findByKey($key);

        return $this->geocoderTestResponse($descriptor, $address, fn () => $descriptor->make(
            OrganizationGeocoderSettings::submittedSettings($company, $descriptor, $submitted),
            $this->geocoderHttpClient(GeocoderSettings::settings()['timeout'], true)
        ));
    }

    /**
     * The answer to a test lookup: the first result for the address, or the
     * provider's error.
     *
     * @param callable(): \Geocoder\Provider\Provider $make
     *
     * @return \Illuminate\Http\JsonResponse
     */
    protected function geocoderTestResponse(GeocoderProviderDescriptor $descriptor, string $address, callable $make)
    {
        $key = $descriptor->key;

        try {
            $found = (new StatefulGeocoder($make(), Geocoding::getLocale()))->geocodeQuery(GeocodeQuery::create($address)->withLimit(1));
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'provider' => $key, 'error' => $e->getMessage()]);
        }

        if ($found->isEmpty()) {
            return response()->json(['status' => 'error', 'provider' => $key, 'error' => 'No result for this address.']);
        }

        $place       = Place::getAddressArray($found->first());
        $coordinates = $found->first()->getCoordinates();

        return response()->json([
            'status'   => 'ok',
            'provider' => $key,
            'result'   => [
                'address'     => implode(', ', array_filter([$place['street1'] ?? null, $place['city'] ?? null, $place['province'] ?? null, $place['postal_code'] ?? null, $place['country'] ?? null])),
                'latitude'    => $coordinates?->getLatitude(),
                'longitude'   => $coordinates?->getLongitude(),
            ],
        ]);
    }

    public function getAdminTrackingSettings()
    {
        return response()->json($this->trackingDefaults());
    }

    public function saveAdminTrackingSettings(Request $request)
    {
        $config = config('fleetops.tracking', []);

        $this->configureSetting('fleet-ops.tracking-settings', [
            'traffic_enabled'                  => $request->boolean('traffic_enabled', data_get($config, 'traffic_enabled', true)),
            'cache_ttl_seconds'                => (int) $request->input('cache_ttl_seconds', data_get($config, 'cache_ttl_seconds', 60)),
            'route_cache_ttl_seconds'          => (int) $request->input('route_cache_ttl_seconds', data_get($config, 'route_cache_ttl_seconds', 600)),
            'stale_location_threshold_seconds' => (int) $request->input('stale_location_threshold_seconds', data_get($config, 'stale_location_threshold_seconds', 300)),
            'default_vehicle_speed_kph'        => (float) $request->input('default_vehicle_speed_kph', data_get($config, 'default_vehicle_speed_kph', 35)),
            'alerts'                           => $this->normalizeTrackingAlertSettings((array) $request->input('alerts', data_get($config, 'alerts', []))),
        ]);

        return response()->json($this->getAdminTrackingSettings()->getData(true));
    }

    /**
     * Retrieve and return the map provider settings for the current company.
     *
     * The Google Maps API key is sourced exclusively from the system-level
     * services configuration managed by the core-api admin settings panel
     * (services.google_maps.api_key). FleetOps never stores or manages the
     * key independently — it simply reads it from the shared system config
     * and passes it to the frontend so the Google Maps adapter can initialise.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getMapSettings()
    {
        $defaults = [
            'mapProvider'                 => 'leaflet',
            'mapTheme'                    => 'auto',
            'leafletTilePreset'           => '',
            'stadiaApiKey'                => '',
            'maptilerApiKey'              => '',
            'leafletTileUrl'              => '',
            'leafletDarkTileUrl'          => '',
            'googleMapsMapType'           => 'roadmap',
            'showGoogleMapsTrafficLayer'  => false,
            'showGoogleMapsTransitLayer'  => false,
            'defaultMapLatitude'          => null,
            'defaultMapLongitude'         => null,
            'defaultMapZoom'              => null,
            'fitMapToVehicles'            => false,
        ];

        $systemMapSettings          = $this->lookupSetting('fleet-ops.map-settings', []);
        $mapSettings                = $this->lookupFromCompanySetting('fleet-ops.map-settings', $defaults);
        $mapSettings['mapProvider'] = data_get($mapSettings, 'mapProvider') ?: data_get($systemMapSettings, 'mapProvider', 'leaflet');
        $mapSettings                = $this->normalizeCompanyMapSettings($mapSettings);

        // Source the Google Maps API key from the system-level services config
        // that is managed by the core-api admin settings panel. This ensures a
        // single source of truth and avoids duplicating key management.
        $mapSettings['googleMapsApiKey'] = $this->googleMapsApiKey();
        $mapSettings['googleMapsMapId']  = data_get($systemMapSettings, 'googleMapsMapId', '');

        // Last-resort starting point for the live map when the company has no
        // configured default view and the browser cannot locate the user: the
        // centre of the company's country, so a fresh account opens in the
        // right part of the world instead of a hardcoded city.
        $mapSettings['companyMapCenter'] = $this->companyMapCenter();

        return response()->json($mapSettings);
    }

    /**
     * Persist the map provider settings for the current company.
     *
     * The Google Maps API key is managed entirely through the core-api admin
     * settings panel (Settings → Services → Google Maps) and is therefore
     * never accepted or stored by this endpoint. Only the provider selection
     * and display preferences are persisted here.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveMapSettings(Request $request)
    {
        $settings = $request->input('settings', []);

        // The API key is managed at the system level via core-api — strip it
        // from the payload in case a client accidentally sends it.
        unset($settings['googleMapsApiKey']);

        // Derived server-side on every read, never persisted.
        unset($settings['companyMapCenter']);

        // Validate provider value
        $settings = $this->normalizeCompanyMapSettings($settings);

        $this->configureCompanySetting('fleet-ops.map-settings', $settings);

        return response()->json($this->getMapSettings()->getData(true));
    }

    public function getAdminMapSettings()
    {
        $defaults = [
            'mapProvider'     => 'leaflet',
            'googleMapsMapId' => '',
        ];

        return response()->json($this->lookupSetting('fleet-ops.map-settings', $defaults));
    }

    public function saveAdminMapSettings(Request $request)
    {
        $allowedProviders = ['leaflet', 'google'];
        $mapProvider      = $request->input('mapProvider', 'leaflet');
        if (!in_array($mapProvider, $allowedProviders)) {
            $mapProvider = 'leaflet';
        }

        $settings = [
            'mapProvider'     => $mapProvider,
            'googleMapsMapId' => (string) $request->input('googleMapsMapId', ''),
        ];

        $this->configureSetting('fleet-ops.map-settings', $settings);

        return response()->json($this->getAdminMapSettings()->getData(true));
    }

    protected function normalizeCompanyMapSettings(array $settings): array
    {
        $allowedProviders = ['leaflet', 'google'];
        $mapProvider      = data_get($settings, 'mapProvider', 'leaflet');
        if (!in_array($mapProvider, $allowedProviders)) {
            $mapProvider = 'leaflet';
        }

        $allowedGoogleMapTypes = ['roadmap', 'satellite', 'hybrid', 'terrain'];
        $googleMapsMapType     = data_get($settings, 'googleMapsMapType', 'roadmap');
        if (!in_array($googleMapsMapType, $allowedGoogleMapTypes)) {
            $googleMapsMapType = 'roadmap';
        }

        $mapTheme = data_get($settings, 'mapTheme', 'auto');
        if (!in_array($mapTheme, ['auto', 'light', 'dark'], true)) {
            $mapTheme = 'auto';
        }

        $leafletTilePreset = data_get($settings, 'leafletTilePreset', '');
        if (!in_array($leafletTilePreset, ['osm', 'stadia', 'maptiler', 'custom'], true)) {
            $leafletTilePreset = '';
        }

        return [
            ...$settings,
            'mapProvider'                => $mapProvider,
            'mapTheme'                   => $mapTheme,
            'leafletTilePreset'          => $leafletTilePreset,
            'stadiaApiKey'               => $this->sanitizeTileApiKey(data_get($settings, 'stadiaApiKey', '')),
            'maptilerApiKey'             => $this->sanitizeTileApiKey(data_get($settings, 'maptilerApiKey', '')),
            'leafletTileUrl'             => $this->sanitizeTileUrl(data_get($settings, 'leafletTileUrl', '')),
            'leafletDarkTileUrl'         => $this->sanitizeTileUrl(data_get($settings, 'leafletDarkTileUrl', '')),
            'googleMapsMapType'          => $googleMapsMapType,
            'showGoogleMapsTrafficLayer' => filter_var(data_get($settings, 'showGoogleMapsTrafficLayer', false), FILTER_VALIDATE_BOOLEAN),
            'showGoogleMapsTransitLayer' => filter_var(data_get($settings, 'showGoogleMapsTransitLayer', false), FILTER_VALIDATE_BOOLEAN),
            ...$this->normalizeDefaultMapView($settings),
        ];
    }

    /**
     * Normalize the company's default live map view. A centre is only kept as
     * a valid latitude/longitude pair — half a coordinate would send the map
     * to the equator or the meridian — and the zoom is clamped to the range
     * both map providers support.
     */
    protected function normalizeDefaultMapView(array $settings): array
    {
        $latitude  = $this->normalizeCoordinate(data_get($settings, 'defaultMapLatitude'), 90);
        $longitude = $this->normalizeCoordinate(data_get($settings, 'defaultMapLongitude'), 180);
        $hasCenter = $latitude !== null && $longitude !== null;
        $zoom      = filter_var(data_get($settings, 'defaultMapZoom'), FILTER_VALIDATE_INT);

        return [
            'defaultMapLatitude'  => $hasCenter ? $latitude : null,
            'defaultMapLongitude' => $hasCenter ? $longitude : null,
            'defaultMapZoom'      => $zoom === false ? null : max(1, min(20, $zoom)),
            'fitMapToVehicles'    => filter_var(data_get($settings, 'fitMapToVehicles', false), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    protected function normalizeCoordinate($value, float $limit): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        $value = (float) $value;

        return abs($value) <= $limit ? $value : null;
    }

    /**
     * Resolve the centre of the current company's country, from its country
     * code or, when none was recorded, the country of its timezone.
     */
    protected function companyMapCenter(): ?array
    {
        $company = $this->currentCompany();
        $country = $this->normalizeCountryCode(data_get($company, 'country')) ?? $this->countryFromTimezone(data_get($company, 'timezone'));
        if ($country === null) {
            return null;
        }

        $coordinates = data_get($this->countryData($country), 'coordinates', []);
        $latitude    = $this->normalizeCoordinate(data_get($coordinates, 'latitude'), 90);
        $longitude   = $this->normalizeCoordinate(data_get($coordinates, 'longitude'), 180);
        if ($latitude === null || $longitude === null || ($latitude == 0 && $longitude == 0)) {
            return null;
        }

        return [
            'country'   => $country,
            'latitude'  => $latitude,
            'longitude' => $longitude,
        ];
    }

    protected function normalizeCountryCode($country): ?string
    {
        return is_string($country) && preg_match('/^[A-Za-z]{2}$/', $country) ? strtoupper($country) : null;
    }

    protected function countryFromTimezone($timezone): ?string
    {
        if (!is_string($timezone) || $timezone === '') {
            return null;
        }

        try {
            $location = (new \DateTimeZone($timezone))->getLocation();
        } catch (\Throwable $e) {
            return null;
        }

        // UTC and other non-geographic zones report the country code "??".
        return $this->normalizeCountryCode(data_get($location, 'country_code'));
    }

    protected function countryData(string $country): ?array
    {
        try {
            return Utils::getCountryData($country);
        } catch (\Throwable $e) {
            // The countries package throws for codes it does not know.
            return null;
        }
    }

    /**
     * Sanitize a Leaflet XYZ tile URL template — only http(s) URLs are accepted,
     * anything else is discarded so the frontend falls back to the default tiles.
     */
    /**
     * A tile provider API key the organisation entered: letters, digits, '-' and '_' only,
     * as Stadia Maps and MapTiler issue them. Anything else is dropped, since the key ends
     * up in tile URLs.
     */
    protected function sanitizeTileApiKey($key): string
    {
        if (!is_string($key)) {
            return '';
        }

        $key = trim($key);

        return preg_match('/^[A-Za-z0-9_-]{1,128}$/', $key) ? $key : '';
    }

    protected function sanitizeTileUrl($url): string
    {
        if (!is_string($url)) {
            return '';
        }

        $url = trim($url);
        if ($url === '' || !preg_match('/^https?:\/\//i', $url)) {
            return '';
        }

        return $url;
    }

    /**
     * Retrieve driver scheduling settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getSchedulingSettings()
    {
        $defaults = [
            'horizon_days'                   => 60,
            'default_shift_duration'         => 8,
            'hos_daily_limit'                => 11,
            'hos_weekly_limit'               => 70,
            'auto_activate_schedule'         => true,
            'notify_drivers_on_shift_change' => false,
        ];
        $settings = $this->lookupFromCompanySetting('fleet-ops.scheduling-settings', $defaults);

        return response()->json($settings);
    }

    /**
     * Save driver scheduling settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveSchedulingSettings(Request $request)
    {
        $settings = [
            'horizon_days'                   => (int) $request->input('horizon_days', 60),
            'default_shift_duration'         => (int) $request->input('default_shift_duration', 8),
            'hos_daily_limit'                => (int) $request->input('hos_daily_limit', 11),
            'hos_weekly_limit'               => (int) $request->input('hos_weekly_limit', 70),
            'auto_activate_schedule'         => (bool) $request->input('auto_activate_schedule', true),
            'notify_drivers_on_shift_change' => (bool) $request->input('notify_drivers_on_shift_change', false),
        ];
        $this->configureCompanySetting('fleet-ops.scheduling-settings', $settings);

        return response()->json($settings);
    }

    /**
     * Retrieve order allocation settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOrchestratorSettings()
    {
        $settings = $this->lookupFromCompanySetting(OrchestratorSettings::KEY, OrchestratorSettings::defaults());

        return response()->json($settings);
    }

    /**
     * Save order allocation settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveOrchestratorSettings(Request $request)
    {
        $settings = [
            'allocation_engine'           => $request->input('allocation_engine', OrchestratorSettings::DEFAULT_ENGINE),
            'auto_allocate_on_create'     => (bool) $request->input('auto_allocate_on_create', false),
            'auto_reallocate_on_complete' => (bool) $request->input('auto_reallocate_on_complete', false),
            'max_travel_time_seconds'     => (int) $request->input('max_travel_time_seconds', 3600),
            'balance_workload'            => (bool) $request->input('balance_workload', false),
        ];
        $this->configureCompanySetting(OrchestratorSettings::KEY, $settings);

        return response()->json($settings);
    }

    /**
     * Retrieve orchestrator order card field settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOrchestratorCardFields()
    {
        $defaults = [
            'standard'  => ['tracking', 'status', 'scheduled_at', 'customer', 'dropoff'],
            'byConfig'  => (object) [],
            'meta'      => [],
        ];
        $settings = $this->lookupFromCompanySetting('fleet-ops.orchestrator-card-fields', $defaults);

        return response()->json(['settings' => $settings]);
    }

    /**
     * Save orchestrator order card field settings for the current company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveOrchestratorCardFields(Request $request)
    {
        $settings = $request->input('settings', []);

        $normalized = [
            'standard'  => $settings['standard'] ?? ['tracking', 'status', 'scheduled_at', 'customer', 'dropoff'],
            'byConfig'  => $settings['byConfig'] ?? [],
            'meta'      => $settings['meta'] ?? [],
        ];
        $this->configureCompanySetting('fleet-ops.orchestrator-card-fields', $normalized);

        return response()->json([
            'status'   => 'ok',
            'message'  => 'Orchestrator card fields saved.',
            'settings' => $normalized,
        ]);
    }

    protected function trackingDefaults(): array
    {
        $config         = config('fleetops.tracking', []);
        $systemSettings = $this->lookupSetting('fleet-ops.tracking-settings', []);

        $defaults = array_merge($config, is_array($systemSettings) ? $systemSettings : []);
        unset($defaults['provider'], $defaults['fallbacks']);
        $defaults['alerts'] = $this->normalizeTrackingAlertSettings(data_get($defaults, 'alerts', []));

        return $defaults;
    }

    protected function trackingAlertDefaults(): array
    {
        return [
            'late_departures' => [
                'enabled'              => true,
                'grace_period_minutes' => 15,
            ],
            'route_deviations' => [
                'enabled'                    => true,
                'distance_threshold_meters'  => 500,
            ],
            'prolonged_stoppages' => [
                'enabled'                    => true,
                'duration_threshold_minutes' => 30,
            ],
        ];
    }

    protected function normalizeTrackingAlertSettings(array $alerts): array
    {
        $defaults = $this->trackingAlertDefaults();

        return [
            'late_departures' => [
                'enabled'              => (bool) data_get($alerts, 'late_departures.enabled', data_get($defaults, 'late_departures.enabled')),
                'grace_period_minutes' => max(0, (int) data_get($alerts, 'late_departures.grace_period_minutes', data_get($defaults, 'late_departures.grace_period_minutes'))),
            ],
            'route_deviations' => [
                'enabled'                   => (bool) data_get($alerts, 'route_deviations.enabled', data_get($defaults, 'route_deviations.enabled')),
                'distance_threshold_meters' => max(0, (int) data_get($alerts, 'route_deviations.distance_threshold_meters', data_get($defaults, 'route_deviations.distance_threshold_meters'))),
            ],
            'prolonged_stoppages' => [
                'enabled'                    => (bool) data_get($alerts, 'prolonged_stoppages.enabled', data_get($defaults, 'prolonged_stoppages.enabled')),
                'duration_threshold_minutes' => max(0, (int) data_get($alerts, 'prolonged_stoppages.duration_threshold_minutes', data_get($defaults, 'prolonged_stoppages.duration_threshold_minutes'))),
            ],
        ];
    }

    /**
     * Retrieve customer history preferences for the current company.
     *
     * Company values fall back to the system defaults (admin setting over
     * package config); the response carries both so the UI can show them.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTelematicsSettings()
    {
        if (!$this->currentCompany()) {
            return response()->error('No company session.', 401);
        }

        return response()->json($this->telematicsCompanySettings((array) $this->lookupFromCompanySetting(RetentionPolicy::SETTING_KEY, [])));
    }

    /**
     * Save customer history preferences within the administrator's policy.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveTelematicsSettings(Request $request)
    {
        $company = $this->currentCompany();
        if (!$company) {
            return response()->error('No company session.', 401);
        }

        $request->validate([
            'event_retention_days'    => ['nullable', 'integer', 'min:0', 'max:3650'],
            'position_retention_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        $saved = $this->withTelematicsPolicyLock(function () use ($request) {
            $preferences = RetentionPolicy::constrainCompanyPreferences($request->only(RetentionPolicy::HISTORY_KEYS), $this->telematicsDefaults());

            return $this->configureCompanySetting(RetentionPolicy::SETTING_KEY, $preferences);
        });
        if ($saved === false) {
            return response()->error('Unable to save telematics history preferences.', 500);
        }
        RetentionPolicy::flush($company->uuid);

        return response()->json(array_merge($this->getTelematicsSettings()->getData(true), [
            'status'  => 'ok',
            'message' => 'Telematics history preferences successfully saved.',
        ]));
    }

    /**
     * Retrieve the system-wide telematics retention defaults.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminTelematicsSettings()
    {
        return response()->json(array_merge($this->telematicsDefaults(), [
            'limits' => RetentionPolicy::LIMITS,
        ]));
    }

    /**
     * Save the system-wide telematics retention defaults.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminTelematicsSettings(Request $request)
    {
        $request->validate([
            'max_event_retention_days'    => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'max_position_retention_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
        ]);

        try {
            $settings = $this->withTelematicsPolicyLock(function () use ($request) {
                $settings = RetentionPolicy::normalize($request->only(RetentionPolicy::keys()), $this->telematicsDefaults());
                $this->configureSetting(RetentionPolicy::SETTING_KEY, $settings);

                return $settings;
            });
            $this->reconcileTelematicsCompanyPreferences($settings);
        } finally {
            RetentionPolicy::flush();
        }

        return response()->json($this->getAdminTelematicsSettings()->getData(true));
    }

    /**
     * Report system-wide telematics storage, including data without an owner.
     *
     * Use table statistics for MySQL/MariaDB instead of scanning every tenant's
     * history. Oldest-row lookups and fallback counts have a database deadline.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTelematicsStorageUsage()
    {
        $ageColumns = [
            'device_events'        => 'created_at',
            'positions'            => 'created_at',
            'telematic_deliveries' => 'received_at',
            'telematic_sync_runs'  => 'created_at',
        ];
        $statistics = $this->storageTableStatistics(array_keys($ageColumns));
        $allRows    = fn ($query) => $query;
        $tables     = [];
        foreach ($ageColumns as $table => $ageColumn) {
            $tables[$table] = isset($statistics[$table])
                ? array_merge($statistics[$table], ['oldest' => $this->tableOldest($table, $allRows, $ageColumn)])
                : $this->tableUsage($table, $allRows, $ageColumn);
        }

        // Payload details require reading JSON-bearing rows, so they are opt-in
        // and omitted if they cannot be counted within the database deadline.
        if (request()->boolean('include_payload_counts', false)) {
            try {
                $rawPayloadRows  = $this->tableCount('device_events', fn ($query) => $query->whereNotNull('payload'));
                $compactAfter    = (int) $this->telematicsDefaults()['event_compact_after_days'];
                $compactableRows = $compactAfter > 0
                    ? $this->tableCount('device_events', fn ($query) => $query->whereNotNull('payload')->where('created_at', '<', now()->subDays($compactAfter)->toDateTimeString()))
                    : 0;

                $tables['device_events']['raw_payload_rows'] = $rawPayloadRows;
                $tables['device_events']['compactable_rows'] = $compactableRows;
            } catch (QueryException $exception) {
                if (!$this->isStorageUsageTimeout($exception)) {
                    throw $exception;
                }
            }
        }

        return response()->json([
            'tables'       => $tables,
            'scope'        => 'system',
            'generated_at' => now()->toISOString(),
        ]);
    }

    /**
     * Queue retention for all companies and orphaned data, independent of session company.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function runTelematicsRetention()
    {
        $connection = (string) config('queue.default', 'sync');
        $driver     = config('queue.connections.' . $connection . '.driver', $connection);
        if (in_array($driver, ['sync', 'null'], true)) {
            return response()->error('System-wide telematics cleanup requires an asynchronous queue connection and a running queue worker.', 503);
        }

        $this->dispatchTelematicsPrune();

        return response()->json([
            'status'  => 'queued',
            'scope'   => 'system',
            'message' => 'System-wide telematics cleanup has been queued.',
        ], 202);
    }

    /**
     * System-wide retention defaults: package config overridden by the admin setting.
     */
    protected function telematicsDefaults(): array
    {
        $config = array_intersect_key((array) config('telematics.telemetry', []), RetentionPolicy::FALLBACKS);

        return RetentionPolicy::normalize((array) $this->lookupSetting(RetentionPolicy::SETTING_KEY, []), RetentionPolicy::normalize($config, RetentionPolicy::FALLBACKS));
    }

    /**
     * Customer responses expose history choices and constraints, never internal
     * ingestion, cleanup, storage or activity logging configuration.
     */
    protected function telematicsCompanySettings(array $stored, ?array $defaults = null): array
    {
        $defaults    = $defaults ?? $this->telematicsDefaults();
        $history     = array_flip(RetentionPolicy::HISTORY_KEYS);
        $preferences = RetentionPolicy::constrainCompanyPreferences($stored, $defaults);
        $effective   = RetentionPolicy::fromCompanyPreferences($preferences, $defaults)->toArray();
        $inherited   = RetentionPolicy::fromCompanyPreferences([], $defaults)->toArray();

        return array_merge(array_intersect_key($effective, $history), [
            'preferences' => array_merge(array_fill_keys(RetentionPolicy::HISTORY_KEYS, null), $preferences),
            'defaults'    => array_intersect_key($inherited, $history),
            'policy'      => array_intersect_key($defaults, array_flip(array_values(RetentionPolicy::MAXIMUMS))),
            'limits'      => array_intersect_key(RetentionPolicy::LIMITS, $history),
        ]);
    }

    /**
     * Serialize policy changes with a customer's policy lookup and preference
     * write, so a request cannot save an old unlimited choice after a new cap.
     * The empty row is only a lock anchor and keeps config fallbacks intact.
     */
    protected function withTelematicsPolicyLock(\Closure $callback): mixed
    {
        $setting = new Setting();
        if (!$setting->newQuery()->where('key', RetentionPolicy::SETTING_KEY)->exists()) {
            $setting->newQuery()->insertOrIgnore(['key' => RetentionPolicy::SETTING_KEY, 'value' => '[]']);
        }

        return $setting->getConnection()->transaction(function () use ($setting, $callback) {
            $setting->newQuery()->where('key', RetentionPolicy::SETTING_KEY)->lockForUpdate()->firstOrFail();

            return $callback();
        }, 3);
    }

    /**
     * A newly imposed maximum replaces existing unlimited or longer explicit
     * choices for every organization. Keep inherited preferences absent so they
     * continue following future system defaults. Process settings in bounded
     * batches rather than loading every organization or its telemetry history.
     */
    protected function reconcileTelematicsCompanyPreferences(array $defaults): void
    {
        $maximums = array_intersect_key($defaults, array_flip(array_values(RetentionPolicy::MAXIMUMS)));
        if (!array_filter($maximums, fn ($maximum) => $maximum > 0)) {
            return;
        }

        Setting::query()
            ->where('key', 'like', 'company.%.' . RetentionPolicy::SETTING_KEY)
            ->select('id')
            ->chunkById(200, function ($settings) {
                foreach ($settings as $setting) {
                    // Lock policy then company, as customer saves do. Reread
                    // both so a later admin change or customer preference is
                    // never overwritten using an earlier batch's snapshot.
                    $this->withTelematicsPolicyLock(function () use ($setting) {
                        $current = Setting::query()->whereKey($setting->getKey())->lockForUpdate()->first();
                        if (!$current) {
                            return;
                        }

                        $stored      = (array) $current->value;
                        $preferences = RetentionPolicy::companyPreferences($stored);
                        $constrained = RetentionPolicy::constrainCompanyPreferences($preferences, $this->telematicsDefaults());
                        if ($preferences === $constrained) {
                            return;
                        }

                        $current->value = array_replace($stored, $constrained);
                        $current->save();
                    });
                }
            });
    }

    protected function tableUsage(string $table, \Closure $scope, string $ageColumn): array
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [
                'rows'   => $this->tableCount($table, $scope),
                'oldest' => $this->tableOldest($table, $scope, $ageColumn),
            ];
        }

        $query = $scope(DB::table($table));
        $query->selectRaw('COUNT(*) AS row_count, MIN(' . $query->getGrammar()->wrap($ageColumn) . ') AS oldest');

        try {
            $usage = $this->storageUsageSelect($query->toSql(), $query->getBindings())[0];

            return [
                'rows'   => (int) $usage->row_count,
                'oldest' => $usage->oldest === null ? null : (string) $usage->oldest,
            ];
        } catch (QueryException $exception) {
            if (!$this->isStorageUsageTimeout($exception)) {
                throw $exception;
            }
        }

        // EXPLAIN does not execute the history scan. The caller's scope is
        // preserved when metadata is unavailable and a count reaches its deadline.
        $estimate = null;
        $query    = $scope(DB::table($table))->select($ageColumn);
        try {
            $plan = $this->storageUsageSelect($query->toSql(), $query->getBindings(), true)[0] ?? null;
            if (isset($plan->rows)) {
                $estimate = max(0, (int) round((float) $plan->rows * (float) ($plan->filtered ?? 100) / 100));
            }
        } catch (QueryException $exception) {
            if (!$this->isStorageUsageTimeout($exception)) {
                throw $exception;
            }
        }

        return ['rows' => $estimate, 'oldest' => null, 'rows_estimated' => true];
    }

    protected function tableCount(string $table, \Closure $scope): int
    {
        $query = $scope(DB::table($table))->selectRaw('COUNT(*) AS row_count');
        $usage = $this->storageUsageSelect($query->toSql(), $query->getBindings())[0];

        return (int) $usage->row_count;
    }

    protected function tableOldest(string $table, \Closure $scope, string $column): ?string
    {
        $query = $scope(DB::table($table));
        $query->selectRaw('MIN(' . $query->getGrammar()->wrap($column) . ') AS oldest');
        try {
            $oldest = $this->storageUsageSelect($query->toSql(), $query->getBindings())[0]->oldest ?? null;
        } catch (QueryException $exception) {
            if (!$this->isStorageUsageTimeout($exception)) {
                throw $exception;
            }

            return null;
        }

        return $oldest ? (string) $oldest : null;
    }

    /**
     * Bound each MySQL/MariaDB scan to one second without changing persistent
     * connection settings. A browser abort alone leaves database work running.
     */
    protected function storageUsageSelect(string $sql, array $bindings = [], bool $explain = false): array
    {
        $connection = DB::connection();
        $driver     = $connection->getDriverName();
        $isMariaDb  = $driver === 'mariadb';

        if ($connection instanceof MySqlConnection) {
            $isMariaDb = stripos((string) $connection->getReadPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false;
        }

        if ($isMariaDb) {
            $sql = 'SET STATEMENT max_statement_time=1 FOR ' . ($explain ? 'EXPLAIN ' : '') . $sql;
        } else {
            if ($driver === 'mysql') {
                $sql = preg_replace('/^select\b/i', 'SELECT /*+ MAX_EXECUTION_TIME(1000) */', $sql, 1);
            }
            if ($explain) {
                $sql = 'EXPLAIN ' . $sql;
            }
        }

        return $connection->select($sql, $bindings);
    }

    protected function isStorageUsageTimeout(QueryException $exception): bool
    {
        return in_array((int) ($exception->errorInfo[1] ?? 0), [3024, 1969], true);
    }

    /**
     * Whole-table row estimates and allocated data/index bytes. Empty on other drivers.
     *
     * @return array<string, array<string, int|bool|null>>
     */
    protected function storageTableStatistics(array $tables): array
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [];
        }

        $prefix       = $connection->getTablePrefix();
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        try {
            $rows = $this->storageUsageSelect(
                'SELECT TABLE_NAME AS name, TABLE_ROWS AS row_count, DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')',
                array_map(fn ($table) => $prefix . $table, $tables)
            );
        } catch (QueryException $exception) {
            if (!$this->isStorageUsageTimeout($exception)) {
                throw $exception;
            }

            return [];
        }

        $statistics = [];
        foreach ($rows as $row) {
            $statistics[substr($row->name, strlen($prefix))] = [
                'rows'            => $row->row_count === null ? null : (int) $row->row_count,
                'rows_estimated'  => true,
                'estimated_bytes' => $row->data_bytes === null || $row->index_bytes === null ? null : (int) $row->data_bytes + (int) $row->index_bytes,
            ];
        }

        return $statistics;
    }

    /**
     * The company's customer tracking page settings, with what the settings screen needs to
     * explain them: whether the slug is usable, whether SMS can be sent, and whether the
     * customer portal is there for sign-in.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getTrackingPageSettings()
    {
        return response()->json($this->trackingPageView($this->trackingPageConfig()));
    }

    /**
     * Save the company's tracking page settings.
     *
     * The slug is indexed so the public page can find the company in one read. A slug that
     * is invalid, reserved or taken can't be saved while the organization page is on; while
     * it is off, the slug is kept but not indexed.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveTrackingPageSettings(Request $request)
    {
        $previous   = $this->trackingPageConfig();
        $config     = TrackingPageConfig::sanitize((array) $request->input('trackingPage', []), $this->trackingPageAdminConfig(), $this->trackingPageCompanyName());
        $slug       = $config['org_page']['slug'];
        $validation = $this->trackingPageSlugValidation($slug);

        if ($config['org_page']['enabled'] && !$validation['valid']) {
            return response()->error($validation['message'], 422);
        }

        if ($validation['valid']) {
            $previousSlug = $previous['org_page']['slug'];
            if ($previousSlug !== $slug && $this->trackingPageSlugOwner($previousSlug) === $this->trackingPageCompanyUuid()) {
                $this->configureSetting(TrackingPageConfig::SLUG_INDEX_PREFIX . $previousSlug, null);
            }

            $this->configureSetting(TrackingPageConfig::SLUG_INDEX_PREFIX . $slug, $this->trackingPageCompanyUuid());
        }

        $this->configureCompanySetting(TrackingPageConfig::SETTING_KEY, $config);

        return response()->json($this->trackingPageView($config));
    }

    /**
     * Check a slug while it is typed.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function validateTrackingPageSlug(Request $request)
    {
        $slug = strtolower(trim((string) $request->input('slug', '')));

        return response()->json(array_merge(['slug' => $slug], $this->trackingPageSlugValidation($slug)));
    }

    /**
     * Instance-wide defaults for the generic tracking page.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminTrackingPageSettings()
    {
        return response()->json($this->trackingPageAdminConfig());
    }

    /**
     * Save the instance-wide defaults for the generic tracking page.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminTrackingPageSettings(Request $request)
    {
        $config = TrackingPageConfig::sanitizeAdmin((array) $request->input('trackingPage', []));
        $this->configureSetting(TrackingPageConfig::ADMIN_SETTING_KEY, $config);

        return response()->json($config);
    }

    /**
     * The instance's Navigator app versions (system admin): the oldest still accepted per
     * platform, the newest, from when the update is required, where to get it, and what's new.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getAdminNavigatorAppVersion()
    {
        return response()->json(['navigatorAppVersion' => \Fleetbase\FleetOps\Support\NavigatorAppVersion::instance()]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveAdminNavigatorAppVersion(Request $request)
    {
        $saved = \Fleetbase\FleetOps\Support\NavigatorAppVersion::saveInstance($request->input('navigatorAppVersion', []));

        return response()->json(['navigatorAppVersion' => $saved]);
    }

    /**
     * The organization's own Navigator app versions: any field filled in here replaces the
     * instance's for its drivers. The instance's values come along to show what applies.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getNavigatorAppVersion()
    {
        return response()->json([
            'navigatorAppVersion' => \Fleetbase\FleetOps\Support\NavigatorAppVersion::forCompany(session('company')),
            'instance'            => \Fleetbase\FleetOps\Support\NavigatorAppVersion::instance(),
        ]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveNavigatorAppVersion(Request $request)
    {
        $saved = \Fleetbase\FleetOps\Support\NavigatorAppVersion::saveForCompany(session('company'), $request->input('navigatorAppVersion', []));

        return response()->json([
            'navigatorAppVersion' => $saved,
            'instance'            => \Fleetbase\FleetOps\Support\NavigatorAppVersion::instance(),
        ]);
    }

    protected function trackingPageConfig(): array
    {
        return TrackingPageConfig::sanitize(
            (array) $this->lookupCompanySetting(TrackingPageConfig::SETTING_KEY, []),
            $this->trackingPageAdminConfig(),
            $this->trackingPageCompanyName()
        );
    }

    protected function trackingPageAdminConfig(): array
    {
        return TrackingPageConfig::sanitizeAdmin((array) $this->lookupSetting(TrackingPageConfig::ADMIN_SETTING_KEY, []));
    }

    /**
     * The saved config plus the read-only facts the settings screen shows beside it.
     */
    protected function trackingPageView(array $config): array
    {
        $accent = $config['branding']['accent'];

        return array_merge($config, [
            'slug_validation'           => $this->trackingPageSlugValidation($config['org_page']['slug']),
            'accent_ink'                => TrackingPageConfig::inkFor($accent),
            'accent_contrast'           => TrackingPageConfig::contrastRatio($accent, TrackingPageConfig::inkFor($accent)),
            'sms_available'             => $this->smsProviderConfigured(),
            'customer_portal_installed' => $this->customerPortalInstalled(),
            'admin'                     => $this->trackingPageAdminConfig(),
        ]);
    }

    /**
     * @return array{valid: bool, code: string, message: string}
     */
    protected function trackingPageSlugValidation(string $slug): array
    {
        $error = TrackingPageConfig::slugError($slug);
        if ($error === 'invalid') {
            return ['valid' => false, 'code' => 'invalid', 'message' => 'Use 3 to 40 lowercase letters, numbers and single hyphens, starting and ending with a letter or number.'];
        }

        if ($error === 'reserved') {
            return ['valid' => false, 'code' => 'reserved', 'message' => 'This address is reserved. Please choose another.'];
        }

        $owner = $this->trackingPageSlugOwner($slug);
        if ($owner !== null && $owner !== $this->trackingPageCompanyUuid()) {
            return ['valid' => false, 'code' => 'taken', 'message' => 'Another organization already uses this address.'];
        }

        return ['valid' => true, 'code' => 'available', 'message' => 'This address is available.'];
    }

    protected function trackingPageSlugOwner(string $slug): ?string
    {
        $owner = $this->lookupSetting(TrackingPageConfig::SLUG_INDEX_PREFIX . $slug);

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    protected function trackingPageCompanyUuid(): ?string
    {
        return data_get($this->currentCompany(), 'uuid');
    }

    protected function trackingPageCompanyName(): ?string
    {
        return data_get($this->currentCompany(), 'name');
    }

    /**
     * Whether the instance can send SMS. Twilio is listed as always available, so it counts
     * only with credentials; other providers report their own configuration.
     */
    protected function smsProviderConfigured(): bool
    {
        if (filled(config('services.twilio.sid')) && filled(config('services.twilio.token'))) {
            return true;
        }

        return collect($this->smsProviders())
            ->except(SmsService::PROVIDER_TWILIO)
            ->contains(fn ($provider) => (bool) data_get($provider, 'available'));
    }

    protected function smsProviders(): array
    {
        // @codeCoverageIgnoreStart
        // Reads the live SMS provider configuration; tests replace this seam.
        return (new SmsService())->getAvailableProviders();
        // @codeCoverageIgnoreEnd
    }

    protected function customerPortalInstalled(): bool
    {
        return collect($this->installedFleetbaseExtensions())
            ->contains(fn ($package) => data_get($package, 'name') === 'fleetbase/customer-portal-api');
    }

    protected function installedFleetbaseExtensions(): array
    {
        // @codeCoverageIgnoreStart
        // Reads the installed composer packages; tests replace this seam.
        return Utils::getInstalledFleetbaseExtensions();
        // @codeCoverageIgnoreEnd
    }

    protected function dispatchTelematicsPrune(): void
    {
        Queue::dispatch(new DispatchTelematicsRetentionJobs());
    }

    protected function configureSetting(string $key, mixed $value): mixed
    {
        return Setting::configure($key, $value);
    }

    protected function configureCompanySetting(string $key, mixed $value): mixed
    {
        return Setting::configureCompany($key, $value);
    }

    protected function settingValue(string $key): mixed
    {
        return Setting::where('key', $key)->value('value');
    }

    protected function lookupSetting(string $key, mixed $defaultValue = null): mixed
    {
        return Setting::lookup($key, $defaultValue);
    }

    protected function lookupFromCompanySetting(string $key, mixed $defaultValue = null): mixed
    {
        return Setting::lookupFromCompany($key, $defaultValue);
    }

    protected function lookupCompanySetting(string $key, mixed $defaultValue = null): mixed
    {
        return Setting::lookupCompany($key, $defaultValue);
    }

    protected function currentCompany(): mixed
    {
        return Auth::getCompany();
    }

    protected function notificationNotifiables(): array
    {
        return NotificationRegistry::getNotifiables();
    }

    protected function notificationsByPackage(string $package): array
    {
        return NotificationRegistry::getNotificationsByPackage($package);
    }

    protected function geocoderProviders(): GeocoderProviderRegistry
    {
        return app(GeocoderProviderRegistry::class);
    }

    /**
     * The HTTP client a geocoding provider is tested with, as it is built for
     * every lookup: Google's without a timeout, the others with the
     * administrator's, an organization's without following redirects.
     */
    protected function geocoderHttpClient(?int $timeout, bool $forOrganization = false): ClientInterface
    {
        return Geocoding::httpClient($timeout, $forOrganization);
    }

    protected function saveRoutingProviderPolicy(array $input): array
    {
        return RoutingProviderPolicy::save($input);
    }

    protected function policyCompanyUuid(): ?string
    {
        return session('company');
    }

    protected function providerDisabledMessage(string $provider): string
    {
        return 'The ' . $provider . ' provider has been switched off by the administrator.';
    }

    protected function googleMapsApiKey(): string
    {
        return config('services.google_maps.api_key', env('GOOGLE_MAPS_API_KEY', ''));
    }
}
