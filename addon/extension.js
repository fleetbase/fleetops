import { MenuItem, Widget, ExtensionComponent } from '@fleetbase/ember-core/contracts';
import { registerWindowSkeleton } from '@fleetbase/ember-ui/utils/window-loading';
import { registerWindowDocs } from '@fleetbase/ember-ui/utils/window-docs';
import { registerPageSizedWindow } from '@fleetbase/ember-ui/utils/window-sizing';

/*
 * IMPORTANT: the console's extensions generator copies this file verbatim into the host app
 * (`@fleetbase/console/extensions/<mount>`), where engines are not loaded yet. It may only
 * import host-available modules (e.g. `@fleetbase/ember-core/*`, `@fleetbase/ember-ui/*`): no relative imports, no
 * `@fleetbase/fleetops-engine/*`. Anything the engine shares with it is defined here and
 * re-exported from the engine's utils.
 */

/** The guide each Fleet-Ops section's window opens (📖), by route under `console.fleet-ops`. */
const WINDOW_DOCS = {
    operations: 'fleet-ops/operations/orders/overview',
    'operations.service-rates': 'fleet-ops/operations/service-rates/overview',
    'management.fleets': 'fleet-ops/resources/fleets/overview',
    'management.vendors': 'fleet-ops/resources/vendors/overview',
    'management.drivers': 'fleet-ops/resources/drivers/overview',
    'management.vehicles': 'fleet-ops/resources/vehicles/overview',
    'management.trailers': 'fleet-ops/resources/trailers/overview',
    'management.places': 'fleet-ops/resources/places/overview',
    'management.contacts': 'fleet-ops/resources/contacts/overview',
    'management.customers': 'fleet-ops/resources/contacts/overview',
    'management.fuel-reports': 'fleet-ops/resources/fuel-reports/overview',
    'management.issues': 'fleet-ops/resources/issues/overview',
    'connectivity.telematics': 'fleet-ops/connectivity/telematics/overview',
    'connectivity.devices': 'fleet-ops/connectivity/devices/overview',
    'connectivity.sensors': 'fleet-ops/connectivity/sensors/overview',
    'connectivity.events': 'fleet-ops/connectivity/events/overview',
    'maintenance.schedules': 'fleet-ops/maintenance/schedules/overview',
    'maintenance.work-orders': 'fleet-ops/maintenance/work-orders/overview',
    'maintenance.equipment': 'fleet-ops/maintenance/equipment/overview',
    'maintenance.parts': 'fleet-ops/maintenance/parts/overview',
    'maintenance.inspection-forms': 'fleet-ops/maintenance/inspections/overview',
    'analytics.reports': 'fleet-ops/analytics/reports/overview',
    'settings.payments': 'fleet-ops/settings/payments',
};

/**
 * Name Fleet-Ops registers its live map under with `universe.registerBackdrop`.
 *
 * @type {String}
 */
export const LIVE_MAP_BACKDROP = 'fleet-ops:live-map';

/**
 * Routes the live map backdrop is shown on.
 *
 * @type {String[]}
 */
export const LIVE_MAP_BACKDROP_ROUTES = ['console.fleet-ops'];

/**
 * Fleet-Ops page tree for the canvas shell's dock flyout.
 *
 * The classic layout renders the same pages through `Layout::FleetOpsSidebar`
 * (yielded into the console sidebar). In the canvas layout the dock flyout
 * reads them declaratively from the `engine:fleet-ops` menu registry, so they
 * are registered as menu panels by `registerFleetOpsPages`.
 *
 * Each item: [translation key or label, icon, route (relative to console.fleet-ops), permission].
 */
export const FLEET_OPS_PAGE_SECTIONS = [
    {
        slug: 'operations',
        title: 'menu.operations',
        icon: 'circle-nodes',
        items: [
            ['menu.orders', 'map-location-dot', 'operations.orders', 'fleet-ops list order'],
            ['menu.routes', 'route', 'operations.routes', 'fleet-ops list route'],
            ['menu.orchestrator', 'circle-nodes', 'operations.orchestrator', 'fleet-ops list order'],
            ['menu.scheduler', 'calendar-day', 'operations.scheduler', 'fleet-ops list order'],
            ['menu.order-config', 'diagram-project', 'operations.order-config', 'fleet-ops list order-config'],
            ['menu.service-rates', 'file-invoice-dollar', 'operations.service-rates', 'fleet-ops list service-rate'],
        ],
    },
    {
        slug: 'resources',
        title: 'menu.resources',
        icon: 'truck',
        items: [
            ['menu.drivers', 'id-card', 'management.drivers', 'fleet-ops list driver'],
            ['menu.vehicles', 'truck', 'management.vehicles', 'fleet-ops list vehicle'],
            ['menu.trailers', 'trailer', 'management.trailers', 'fleet-ops list trailer'],
            ['menu.fleets', 'user-group', 'management.fleets', 'fleet-ops list fleet'],
            ['menu.vendors', 'warehouse', 'management.vendors', 'fleet-ops list vendor'],
            ['resource.customers', 'user-tie', 'management.customers', 'fleet-ops list contact'],
            ['menu.contacts', 'address-book', 'management.contacts', 'fleet-ops list contact'],
            ['menu.places', 'location-dot', 'management.places', 'fleet-ops list place'],
            ['menu.fuel-reports', 'gas-pump', 'management.fuel-reports', 'fleet-ops list fuel-report'],
            ['menu.fuel-transactions', 'credit-card', 'management.fuel-transactions', 'fleet-ops list fuel-provider-transaction'],
            ['menu.issues', 'triangle-exclamation', 'management.issues', 'fleet-ops list issue'],
        ],
    },
    {
        slug: 'maintenance',
        title: 'menu.maintenance',
        icon: 'cog',
        items: [
            ['menu.inspection-forms', 'clipboard-check', 'maintenance.inspection-forms', 'fleet-ops list inspection-form'],
            ['menu.inspections', 'list-check', 'maintenance.inspection-submissions', 'fleet-ops list inspection-submission'],
            ['menu.schedules', 'calendar-alt', 'maintenance.schedules', 'fleet-ops list maintenance-schedule'],
            ['menu.work-orders', 'clipboard-list', 'maintenance.work-orders', 'fleet-ops list work-order'],
            ['menu.maintenances', 'history', 'maintenance.maintenances', 'fleet-ops list maintenance'],
            ['menu.equipment', 'trailer', 'maintenance.equipment', 'fleet-ops list equipment'],
            ['menu.parts', 'cog', 'maintenance.parts', 'fleet-ops list part'],
        ],
    },
    {
        slug: 'connectivity',
        title: 'menu.connectivity',
        icon: 'satellite-dish',
        items: [
            ['menu.telematics', 'satellite-dish', 'connectivity.telematics', 'fleet-ops list telematic'],
            ['menu.fuel-providers', 'gas-pump', 'connectivity.fuel-providers', 'fleet-ops list fuel-provider-connection'],
            ['menu.carriers', 'truck-fast', 'connectivity.carriers', 'fleet-ops list carrier'],
            ['menu.devices', 'hard-drive', 'connectivity.devices', 'fleet-ops list device'],
            ['menu.sensors', 'temperature-full', 'connectivity.sensors', 'fleet-ops list sensor'],
            ['menu.events', 'stream', 'connectivity.events', 'fleet-ops list device-event'],
        ],
    },
    {
        slug: 'analytics',
        title: 'menu.analytics',
        icon: 'chart-line',
        items: [
            ['Dashboard', 'chart-line', 'analytics.index', 'fleet-ops view analytics'],
            ['menu.reports', 'file-import', 'analytics.reports', 'iam list report'],
        ],
    },
    {
        slug: 'settings',
        title: 'menu.settings',
        icon: 'gear',
        items: [
            ['menu.dispatch', 'paper-plane', 'settings.dispatch', 'fleet-ops view routing-settings', 'Operations'],
            ['menu.orchestrator', 'circle-nodes', 'settings.orchestrator', 'fleet-ops view routing-settings', 'Operations'],
            ['menu.routing', 'route', 'settings.routing', 'fleet-ops view routing-settings', 'Operations'],
            ['menu.scheduling', 'calendar-days', 'settings.scheduling', 'fleet-ops view scheduling-settings', 'Operations'],
            ['menu.map', 'map', 'settings.map', 'fleet-ops view map-settings', 'Operations'],
            ['menu.navigator-app', 'location-arrow', 'settings.navigator-app', 'fleet-ops view navigator-settings', 'Drivers'],
            ['driver-pay.menu', 'money-bill-wave', 'settings.driver-pay', 'fleet-ops view navigator-settings', 'Drivers'],
            ['vehicle-papers.menu-settings', 'file-shield', 'settings.vehicle-papers', 'fleet-ops view vehicle', 'Drivers'],
            // Apps: the mobile apps and the public tracking page, and how they reach devices.
            ['menu.customer-apps', 'mobile-screen-button', 'settings.customer-apps', 'fleet-ops view customer-app-settings', 'Apps'],
            ['menu.push-apps', 'mobile-screen', 'settings.push-apps', 'fleet-ops view notification-settings', 'Apps'],
            ['tracking-page.settings.menu', 'magnifying-glass-location', 'settings.tracking-page', 'fleet-ops view tracking-page-settings', 'Apps'],
            // Organization: who is notified of what (drivers, contacts, users…), and how the organization is paid.
            ['menu.notifications', 'bell', 'settings.notifications', 'fleet-ops view notification-settings', 'Organization'],
            ['menu.payments', 'cash-register', 'settings.payments', 'fleet-ops view payments', 'Organization'],
            ['menu.custom-fields', 'pen-to-square', 'settings.custom-fields', 'fleet-ops list custom-field', 'Data'],
            ['menu.avatars', 'icons', 'settings.avatars', 'fleet-ops list avatar', 'Data'],
            ['menu.telematics-settings', 'satellite-dish', 'settings.telematics', 'fleet-ops view telematics-settings', 'Data'],
            ['sample-data.menu', 'flask', 'settings.sample-data', 'fleet-ops view driver', 'Data'],
        ],
    },
];

/** Registry the dock flyout reads Fleet-Ops' pages from (`engine:<header item id>`). */
export const FLEET_OPS_PAGES_REGISTRY = 'engine:fleet-ops';

/** Marks the panels registered here, so the classic sidebar does not list them twice. */
export const CANVAS_PAGES_FLAG = '_fleetOpsCanvasPages';

const ROUTE_PREFIX = 'console.fleet-ops.';

function translate(t, key) {
    if (!key.includes('.') || typeof t !== 'function') {
        return key;
    }

    try {
        const text = t(key);
        return typeof text === 'string' && text && !text.startsWith('Missing translation') ? text : key;
    } catch {
        return key;
    }
}

/**
 * The page tree as menu panels: `{ title, slug, icon, priority, items, _isMenuPanel }`.
 *
 * @param {Function} [t] Translate function, e.g. `(key) => intl.t(key)`
 * @returns {Array<Object>}
 */
/**
 * The model each page lists, so the dock flyout can show how many records it
 * holds (C2_Nav). The counts come in one request to FLEET_OPS_COUNTS_URL,
 * which the server answers from a per-company cache (Support\PageCounts).
 * Pages that list no single model (the orchestrator, the scheduler,
 * analytics, settings) have none.
 */
export const FLEET_OPS_COUNTS_URL = 'fleet-ops/page-counts';

export const FLEET_OPS_PAGE_COUNTS = {
    'operations.orders': 'order',
    'operations.order-config': 'order-config',
    'operations.service-rates': 'service-rate',
    'management.drivers': 'driver',
    'management.vehicles': 'vehicle',
    'management.trailers': 'trailer',
    'management.fleets': 'fleet',
    'management.vendors': 'vendor',
    'management.contacts': 'contact',
    'management.customers': 'customer',
    'management.places': 'place',
    'management.fuel-reports': 'fuel-report',
    'management.fuel-transactions': 'fuel-provider-transaction',
    'management.issues': 'issue',
    'maintenance.inspection-forms': 'inspection-form',
    'maintenance.inspection-submissions': 'inspection-submission',
    'maintenance.schedules': 'maintenance-schedule',
    'maintenance.work-orders': 'work-order',
    'maintenance.maintenances': 'maintenance',
    'maintenance.equipment': 'equipment',
    'maintenance.parts': 'part',
    'connectivity.telematics': 'telematic',
    'connectivity.fuel-providers': 'fuel-provider-connection',
    'connectivity.devices': 'device',
    'connectivity.sensors': 'sensor',
    'connectivity.events': 'device-event',
};

export function buildFleetOpsPagePanels(t) {
    return FLEET_OPS_PAGE_SECTIONS.map((section, sectionIndex) => ({
        title: translate(t, section.title),
        slug: `fleet-ops-${section.slug}`,
        icon: section.icon,
        open: true,
        priority: sectionIndex,
        _isMenuPanel: true,
        [CANVAS_PAGES_FLAG]: true,
        items: section.items.map(([label, icon, route, permission, group], index) => ({
            id: `fleet-ops:${route}`,
            title: translate(t, label),
            icon,
            route: `${ROUTE_PREFIX}${route}`,
            permission,
            ...(FLEET_OPS_PAGE_COUNTS[route] ? { countModel: FLEET_OPS_PAGE_COUNTS[route], countsUrl: FLEET_OPS_COUNTS_URL } : {}),
            priority: index,
            section: section.slug,
            ...(group ? { group: translate(t, group) } : {}),
            _isPanelItem: true,
            [CANVAS_PAGES_FLAG]: true,
        })),
    }));
}

/**
 * Register the page tree in the `engine:fleet-ops` menu registry for the dock flyout.
 *
 * @param {Object} registryService ember-core's universe registry service
 * @param {Function} [t] Translate function
 * @returns {Array<Object>} The panels registered (empty without a registry service)
 */
export function registerFleetOpsPages(registryService, t) {
    if (!registryService || typeof registryService.register !== 'function') {
        return [];
    }

    const panels = buildFleetOpsPagePanels(t);
    for (const panel of panels) {
        registryService.register(FLEET_OPS_PAGES_REGISTRY, 'menu-panel', panel.slug, panel);
    }

    return panels;
}

export default {
    setupExtension(app, universe) {
        const menuService = universe.getService('menu');
        const registryService = universe.getService('registry');
        const widgetService = universe.getService('widget');
        const intlService = app.lookup('service:intl');

        // The orders map is every workspace's home tab: first, pinned, never closed. The
        // orders table and board are other pages: they open in tabs of their own.
        const workspace = app.lookup('service:workspace');
        if (typeof workspace?.registerHome === 'function') {
            workspace.registerHome('console.fleet-ops', { title: 'Orders · Map', within: 'console.fleet-ops.operations.orders', query: { layout: 'map' } });
        }

        // The orders map draws on the map behind the windows, which a split pane can't show:
        // beside another page, Orders opens as its table.
        if (typeof workspace?.registerSplitUrl === 'function') {
            const router = app.lookup('service:router');
            workspace.registerSplitUrl((url) => {
                const name = router?.recognize?.(url)?.name;
                if (name !== 'console.fleet-ops.operations.orders.index' && name !== 'console.fleet-ops.operations.orders.index.index') {
                    return;
                }
                const [path, query = ''] = url.split('?');
                const params = new URLSearchParams(query);
                if ((params.get('layout') ?? 'map') !== 'map') {
                    return;
                }
                params.set('layout', 'table');
                return `${path}?${params.toString()}`;
            });
        }

        // The Orchestrator sizes its window from its step (a column, Review's bottom half),
        // so a sheet beside it (Import, an order) can take the rest of the canvas.
        registerPageSizedWindow('console.fleet-ops.operations.orchestrator');

        // Each window's 📖 opens its section's guide beside it.
        for (const [route, slug] of Object.entries(WINDOW_DOCS)) {
            registerWindowDocs(`console.fleet-ops.${route}`, slug);
        }

        // While a window goes to the scheduler it draws the scheduler's shape, not a table.
        registerWindowSkeleton('console.fleet-ops.operations.scheduler.index', 'timeline');
        registerWindowSkeleton('console.fleet-ops.operations.scheduler.fleet-schedule', 'week');

        // Register header navigation
        menuService.registerHeaderMenuItem('Fleet-Ops', 'console.fleet-ops', {
            icon: 'route',
            priority: 0,
            description: 'Dispatch, fleet management, driver tracking, and logistics operations.',
            shortcuts: [
                {
                    title: 'Orders',
                    description: 'Create, dispatch, and track delivery orders in real time.',
                    icon: 'boxes-stacked',
                    route: 'console.fleet-ops.operations.orders',
                    permission: 'fleet-ops list order',
                },
                {
                    title: 'Places',
                    description: 'Manage saved locations, addresses, and points of interest.',
                    icon: 'location-dot',
                    route: 'console.fleet-ops.management.places',
                    permission: 'fleet-ops list place',
                },
                {
                    title: 'Drivers',
                    description: 'Manage driver profiles, assignments, and live locations.',
                    icon: 'id-card',
                    route: 'console.fleet-ops.management.drivers',
                    permission: 'fleet-ops list driver',
                },
                {
                    title: 'Vehicles',
                    description: 'View and manage your vehicle fleet and telematics.',
                    icon: 'truck',
                    route: 'console.fleet-ops.management.vehicles',
                    permission: 'fleet-ops list vehicle',
                },
                {
                    title: intlService.t('menu.trailers'),
                    description: intlService.t('trailer.navigation-description'),
                    icon: 'trailer',
                    route: 'console.fleet-ops.management.trailers',
                    permission: 'fleet-ops list trailer',
                },
                {
                    title: 'Fleets',
                    description: 'Organise drivers and vehicles into operational fleets.',
                    icon: 'layer-group',
                    route: 'console.fleet-ops.management.fleets',
                    permission: 'fleet-ops list fleet',
                },
                {
                    title: 'Service Rates',
                    description: 'Configure pricing rules and service rate cards.',
                    icon: 'tags',
                    route: 'console.fleet-ops.operations.service-rates',
                    permission: 'fleet-ops list service-rate',
                },
                {
                    title: 'Devices',
                    description: 'Manage connected telematics devices and their sensor data.',
                    icon: 'microchip',
                    route: 'console.fleet-ops.connectivity.devices',
                    permission: 'fleet-ops list device',
                },
                {
                    title: 'Reports',
                    description: 'Generate and review operational analytics reports.',
                    icon: 'chart-bar',
                    route: 'console.fleet-ops.analytics.reports',
                    permission: 'iam list report',
                },
                {
                    title: 'Orchestrator',
                    description: 'Intelligently allocate and dispatch orders to available drivers.',
                    icon: 'diagram-project',
                    route: 'console.fleet-ops.operations.orchestrator',
                    permission: 'fleet-ops list order',
                },
            ],
        });

        // System admin (SH1). Fleet-Ops joins core groups instead of adding its own: the Navigator app's
        // instance page joins Platform, and its other admin settings are sections in core pages.
        menuService.registerAdminMenuPanel(
            'Platform',
            [
                new MenuItem({
                    title: 'Navigator app',
                    slug: 'navigator-app',
                    icon: 'mobile-screen-button',
                    priority: 55,
                    description: 'One app for this instance: the link drivers scan, and the update policy',
                    keywords: ['navigator', 'driver app', 'mobile app', 'app link', 'qr code', 'app version', 'update policy', 'minimum version'],
                    settings: [
                        { label: 'Navigator app link', section: 'Instance link', keywords: ['qr', 'deep link'] },
                        { label: 'App update policy', section: 'Update policy', keywords: ['minimum version', 'latest version', 'force update'] },
                    ],
                    component: new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/navigator-app'),
                }),
            ],
            { slug: 'platform' }
        );
        registryService.registerRenderableComponent('console:admin:platform:maps-and-routing', new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/map-settings'));
        registryService.registerRenderableComponent('console:admin:platform:maps-and-routing', new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/routing-settings'));
        registryService.registerRenderableComponent('console:admin:platform:maps-and-routing', new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/geocoder-settings'));
        // An organization's own geocoder, on Fleet-Ops Settings › Routing beside the routing extensions' panels
        registryService.registerRenderableComponent('fleet-ops:template:settings:routing', new ExtensionComponent('@fleetbase/fleetops-engine', 'organization/geocoder-settings'));
        registryService.registerRenderableComponent('console:admin:platform:branding', new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/tracking-page-settings'));
        registryService.registerRenderableComponent('console:admin:maintenance:data-retention', new ExtensionComponent('@fleetbase/fleetops-engine', 'admin/telematics-settings'));

        // Links printed or emailed without the public `~/` prefix (/track-order?order=...) land
        // inside the console. Signed-out visitors are sent on to the public route after login;
        // registering the page in the console too shows it to signed-in staff instead of an
        // empty console page.
        for (const slug of ['track', 'track-order']) {
            menuService.registerMenuItem(
                'console',
                new MenuItem({
                    title: 'Track Order',
                    slug,
                    section: null,
                    view: null,
                    component: new ExtensionComponent('@fleetbase/fleetops-engine', 'tracking-page'),
                })
            );
        }

        // Register track order button
        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Track Order',
                route: 'virtual',
                slug: 'track-order',
                icon: 'barcode',
                type: 'default',
                // btn-auth (ember-ui): the sign-in page's neutral button, matching the
                // console's "Continue with ..." provider buttons, hover included.
                wrapperClass: 'btn-block btn-auth',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'tracking-page'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        // The customer tracking page: /~/track/{number} is the shared page.
        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Track',
                route: 'virtual',
                slug: 'track',
                type: 'link',
                wrapperClass: 'hidden',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'tracking-page'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        // A company's own tracking page: /~/t/{slug}/{number}.
        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Company tracking',
                route: 'virtual',
                slug: 't',
                type: 'link',
                wrapperClass: 'hidden',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'tracking-page'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        menuService.registerMenuItem(
            'auth:login',
            new MenuItem({
                title: 'Inspection',
                route: 'virtual',
                slug: 'inspection',
                type: 'link',
                wrapperClass: 'hidden',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'public-inspection'),
                onClick: (menuItem) => {
                    universe.transitionMenuItem('virtual', menuItem);
                },
            })
        );

        // Register widgets
        this.registerWidgets(widgetService);

        // Create registries
        this.createRegistries(registryService);

        // Canvas shell (Map-Canvas+): the live map as the console backdrop, and the
        // Fleet-Ops pages for the dock flyout. Both are no-ops on hosts without them,
        // and the classic layout keeps its yielded sidebar and per-route map.
        this.registerCanvasShell(universe, registryService, intlService);

        // Declare the registries extensions can add table columns, actions and
        // buttons to, e.g. `fleet-ops:driver:table:columns` or `fleet-ops:order:details:menu`.
        universe
            .getService('universe/resource-view-service')
            ?.declare('fleet-ops', [
                'contact',
                'customer',
                'device',
                'device-event',
                'driver',
                'equipment',
                'fleet',
                'fuel-report',
                'fuel-transaction',
                'inspection-form',
                'inspection-submission',
                'issue',
                'maintenance',
                'order',
                'part',
                'place',
                'report',
                'schedule',
                'sensor',
                'service-rate',
                'trailer',
                'vehicle',
                'vendor',
                'work-order',
            ]);
        registryService.registerRenderableComponent('ai:action-preview:fleet-ops.create_order', new ExtensionComponent('@fleetbase/fleetops-engine', 'ai/create-order-preview'));

        // // Register console home guidance
        // this.registerHomeComponents(registryService);

        // Setup customer portal
        const isCustomerPortalInstalled = universe.extensionManager.isInstalled('@fleetbase/customer-portal-engine');
        if (isCustomerPortalInstalled) {
            universe.whenEngineLoaded('@fleetbase/customer-portal-engine', () => {
                universe.extensionManager.ensureEngineLoaded('@fleetbase/fleetops-engine');
            });
        }
    },

    registerCanvasShell(universe, registryService, intlService) {
        if (typeof universe?.registerBackdrop === 'function') {
            universe.registerBackdrop(LIVE_MAP_BACKDROP, new ExtensionComponent('@fleetbase/fleetops-engine', 'map/live-map-backdrop'), {
                routes: LIVE_MAP_BACKDROP_ROUTES,
                keepAlive: true,
            });
        }

        registerFleetOpsPages(registryService, (key) => intlService?.t(key));
    },

    registerWidgets(widgetService) {
        // `order` places a default widget on the default dashboard, which mixes widgets from
        // every extension; the grid fills rows first-fit, lowest order first (widgets without
        // one follow). The default layout follows C2_Dashboard (S2):
        //   5        KPI strip: orders, active, drivers online, unscheduled, stale GPS, full width
        //   41-44    Ledger KPI row: Revenue, Net Income, Outstanding AR, Overdue AR
        //   50-55    Live Fleet Map, two thirds | Needs attention, a third
        //   60-80    Orders by status, Today's schedule, Activity, a third of the width each
        //   150-170  Ledger Recent Financial Activity + Cash Flow Summary | console Blog + GitHub
        const widgets = [
            // Legacy monolithic 13-tile widget — kept registered for one release as
            // users have it pinned to existing dashboards. The new KPI tile widgets
            // below supersede it. Scheduled for removal in the next major.
            new Widget({
                id: 'fleet-ops-key-metrics-widget',
                name: 'Fleet-Ops Metrics (Legacy)',
                description: 'DEPRECATED — replaced by individual KPI tile widgets. Will be removed in the next major release.',
                icon: 'truck',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/fleet-ops-key-metrics'),
                grid_options: { w: 12, h: 8, minW: 8, minH: 6 },
                category: 'Legacy',
                default: false,
            }),

            // The dashboard's KPI row (S2): five cards, full width, first.
            new Widget({
                id: 'fleet-ops-kpi-strip-widget',
                name: 'Fleet-Ops KPIs',
                description: 'Orders in the period, active orders, drivers online, unscheduled orders and stale GPS.',
                icon: 'gauge',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-strip'),
                grid_options: { w: 12, h: 4, minW: 8, minH: 4 },
                category: 'KPI Tiles',
                order: 5,
                default: true,
            }),

            // Small KPI tile widgets — S-tier, each wraps <Widget::KpiTile> with a
            // fixed slug pointing at GET /fleet-ops/metrics/{slug}.
            new Widget({
                id: 'fleet-ops-kpi-earnings-widget',
                name: 'Earnings',
                description: 'Total earnings in the period with trend.',
                icon: 'sack-dollar',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-earnings'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-kpi-aov-widget',
                name: 'Avg Order Value',
                description: 'Average revenue per completed order with trend.',
                icon: 'receipt',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-aov'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-kpi-distance-widget',
                name: 'Distance Travelled',
                description: 'Total distance delivered in the period.',
                icon: 'route',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-distance'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-kpi-active-orders-widget',
                name: 'Active Orders',
                description: 'Live count of orders currently in flight.',
                icon: 'bolt',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-active-orders'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                order: 30,
                // In the KPI strip now; still offered on its own.
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-kpi-drivers-online-widget',
                name: 'Drivers Online',
                description: 'Live count of drivers currently active on a job.',
                icon: 'id-card',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-drivers-online'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                order: 40,
                // In the KPI strip now; still offered on its own.
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-kpi-open-issues-widget',
                name: 'Open Issues',
                description: 'Pending issues across the fleet (lower is better).',
                icon: 'triangle-exclamation',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/kpi-open-issues'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'KPI Tiles',
                default: false,
            }),

            // Analytics widgets — composed visualizations powered by /fleet-ops/analytics/*.
            new Widget({
                id: 'fleet-ops-operations-pulse-widget',
                name: 'Operations Pulse',
                description: 'Live operational snapshot with day-over-day deltas.',
                icon: 'wave-pulse',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/operations-pulse'),
                grid_options: { w: 6, h: 6, minW: 5, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-live-fleet-widget',
                name: 'Live Fleet Map',
                description: 'Real-time driver positions and active routes.',
                icon: 'map-location-dot',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/live-fleet'),
                grid_options: { w: 8, h: 13, minW: 6, minH: 8 },
                category: 'Maps',
                order: 50,
                default: true,
            }),
            // The dashboard's cards (S2, C2_Dashboard): Needs attention beside the map,
            // then Orders by status, Today's schedule and Activity in a row.
            new Widget({
                id: 'fleet-ops-needs-attention-widget',
                name: 'Needs attention',
                description: 'Drivers with stale GPS, orders without a driver and orders without a slot.',
                icon: 'triangle-exclamation',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/needs-attention'),
                grid_options: { w: 4, h: 13, minW: 3, minH: 6 },
                category: 'Operations',
                order: 55,
                default: true,
            }),
            new Widget({
                id: 'fleet-ops-status-bars-widget',
                name: 'Orders by status',
                description: "The period's orders: created, dispatched, en route and completed.",
                icon: 'chart-bar',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/status-bars'),
                grid_options: { w: 4, h: 9, minW: 3, minH: 6 },
                category: 'Operations',
                order: 60,
                default: true,
            }),
            new Widget({
                id: 'fleet-ops-todays-schedule-widget',
                name: "Today's schedule",
                description: 'The next scheduled orders through tonight, with their drivers.',
                icon: 'calendar-day',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/todays-schedule'),
                grid_options: { w: 4, h: 9, minW: 3, minH: 6 },
                category: 'Operations',
                order: 70,
                default: true,
            }),
            new Widget({
                id: 'fleet-ops-activity-feed-widget',
                name: 'Activity',
                description: 'The latest order status changes.',
                icon: 'list',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/activity-feed'),
                grid_options: { w: 4, h: 9, minW: 3, minH: 6 },
                category: 'Operations',
                order: 80,
                default: true,
            }),
            new Widget({
                id: 'fleet-ops-revenue-trend-widget',
                name: 'Revenue Trend',
                description: 'Revenue over time with period comparison.',
                icon: 'chart-line',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/revenue-trend'),
                grid_options: { w: 4, h: 9, minW: 4, minH: 7 },
                category: 'Analytics',
                order: 60,
                // Offered, no longer placed by default: the S2 cards took its row.
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-orders-by-status-widget',
                name: 'Order volume',
                description: 'Orders created each day, stacked by status.',
                icon: 'chart-column',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/orders-by-status'),
                grid_options: { w: 6, h: 6, minW: 5, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-on-time-delivery-widget',
                name: 'On-Time Delivery',
                description: 'Percentage of deliveries completed within the SLA window.',
                icon: 'clock',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/on-time-delivery'),
                grid_options: { w: 3, h: 4, minW: 3, minH: 4 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-top-drivers-widget',
                name: 'Top Drivers',
                description: 'Driver leaderboard sortable by orders, on-time %, or distance.',
                icon: 'medal',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/top-drivers'),
                grid_options: { w: 4, h: 9, minW: 4, minH: 6 },
                category: 'Analytics',
                order: 70,
                // Offered, no longer placed by default: the S2 cards took its row.
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-fuel-efficiency-widget',
                name: 'Fuel Cost & Efficiency',
                description: 'Weekly fuel cost and cost-per-km trend.',
                icon: 'gas-pump',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/fuel-efficiency'),
                grid_options: { w: 6, h: 6, minW: 5, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-fuel-providers-widget',
                name: 'Fuel Integrations',
                description: 'Provider spend, unmatched transactions, and sync health.',
                icon: 'gas-pump',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/fuel-providers'),
                grid_options: { w: 4, h: 5, minW: 4, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-issues-insights-widget',
                name: 'Issues Insights',
                description: 'Open/resolved issues, category breakdown, and average resolution time.',
                icon: 'triangle-exclamation',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/issues-insights'),
                grid_options: { w: 6, h: 6, minW: 5, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-maintenance-overview-widget',
                name: 'Maintenance Overview',
                description: 'Overdue, scheduled, and YTD maintenance spend.',
                icon: 'wrench',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/maintenance-overview'),
                grid_options: { w: 4, h: 9, minW: 4, minH: 6 },
                category: 'Analytics',
                order: 80,
                // Offered, no longer placed by default: the S2 cards took its row.
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-proof-of-delivery-widget',
                name: 'Proof of Delivery',
                description: 'The latest proof of delivery photos, each linking to its order.',
                icon: 'camera',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/proof-of-delivery'),
                grid_options: { w: 4, h: 9, minW: 3, minH: 6 },
                category: 'Operations',
                default: false,
            }),
            new Widget({
                id: 'fleet-ops-geofence-violations-widget',
                name: 'Geofence Violations',
                description: 'Dwell-time outliers and geofence event hotspots.',
                icon: 'location-crosshairs',
                component: new ExtensionComponent('@fleetbase/fleetops-engine', 'widget/geofence-violations'),
                grid_options: { w: 6, h: 6, minW: 5, minH: 5 },
                category: 'Analytics',
                default: false,
            }),
        ];

        // Fleet-Ops' own dashboard has room the console's does not, where every extension adds
        // to one page: the live view first, then the period's volume, then today's work.
        //   KPI strip, full width
        //   Live Fleet Map, two thirds | Needs attention, a third
        //   Order volume, two thirds | Orders by status, a third
        //   Today's schedule, Top Drivers, Activity, a third each
        const fleetOpsLayout = [
            ['fleet-ops-kpi-strip-widget', { w: 12, h: 4 }],
            ['fleet-ops-live-fleet-widget', { w: 8, h: 12 }],
            ['fleet-ops-needs-attention-widget', { w: 4, h: 12 }],
            ['fleet-ops-orders-by-status-widget', { w: 8, h: 9 }],
            ['fleet-ops-status-bars-widget', { w: 4, h: 9 }],
            ['fleet-ops-todays-schedule-widget', { w: 4, h: 8 }],
            ['fleet-ops-top-drivers-widget', { w: 4, h: 8 }],
            ['fleet-ops-activity-feed-widget', { w: 4, h: 8 }],
        ];
        const definitions = new Map(widgets.map((widget) => (typeof widget.toObject === 'function' ? widget.toObject() : widget)).map((definition) => [definition.id, definition]));
        const defaultWidgets = fleetOpsLayout.map(([id, size], index) => {
            const definition = definitions.get(id);

            return {
                ...definition,
                widgetId: definition.widgetId ?? id,
                grid_options: { ...definition.grid_options, ...size },
                order: (index + 1) * 10,
                default: true,
            };
        });

        widgetService.registerWidgets('dashboard', widgets);

        if (typeof widgetService.registerDashboard === 'function') {
            widgetService.registerDashboard('fleet-ops');
        }

        widgetService.registerWidgets('fleet-ops', widgets);

        if (typeof widgetService.registerDefaultWidgets === 'function') {
            widgetService.registerDefaultWidgets('fleet-ops', defaultWidgets);
        }
    },

    registerHomeComponents(registryService) {
        registryService.registerRenderableComponent('console:home:before-dashboard', new ExtensionComponent('@fleetbase/fleetops-engine', 'home/getting-started-guidance'));
    },

    createRegistries(registryService) {
        registryService.createRegistries([
            'engine:fleet-ops',
            'fleet-ops:component:map:drawer',
            'fleet-ops:component:vehicle:details',
            'fleet-ops:component:driver:details',
            'fleet-ops:component:order-config-manager',
            'fleet-ops:component:contact:details',
            'fleet-ops:component:contact:details:overview',
            'fleet-ops:component:contact:header:pills',
            'fleet-ops:component:contact:form',
            'fleet-ops:component:contact:form:details',
            'fleet-ops:component:customer:details',
            'fleet-ops:component:customer:details:overview',
            'fleet-ops:component:customer:header:pills',
            'fleet-ops:component:customer:details:stats',
            'fleet-ops:component:customer:form',
            'fleet-ops:component:customer:form:details',
            'fleet-ops:component:driver:form',
            'fleet-ops:component:driver:form:details',
            'fleet-ops:component:fleet:form',
            'fleet-ops:component:fleet:form:details',
            'fleet-ops:component:place:form',
            'fleet-ops:component:place:form:details',
            'fleet-ops:component:vehicle:form',
            'fleet-ops:component:vehicle:form:details',
            'fleet-ops:component:vehicle:form:after-details',
            'fleet-ops:component:vehicle:form:start',
            'fleet-ops:component:vehicle:form:end',
            'fleet-ops:component:vehicle:card:header:start',
            'fleet-ops:component:vehicle:card:header:end',
            'fleet-ops:component:vehicle:card:footer:start',
            'fleet-ops:component:vehicle:card:footer:end',
            'fleet-ops:component:vendor:form:edit',
            'fleet-ops:component:vendor:form:edit:details',
            'fleet-ops:component:vendor:form:create',
            'fleet-ops:component:vendor:form:create:details',
            'fleet-ops:component:issue:form',
            'fleet-ops:component:issue:form:details',
            'fleet-ops:component:fuel-report:form',
            'fleet-ops:component:fuel-report:form:details',
            'fleet-ops:component:maintenance:form',
            'fleet-ops:component:maintenance:form:details',
            'fleet-ops:component:maintenance:details',
            'fleet-ops:component:inspection-form:form',
            'fleet-ops:component:inspection-form:details',
            'fleet-ops:component:inspection-submission:form',
            'fleet-ops:component:inspection-submission:details',
            'fleet-ops:component:public-inspection',
            'fleet-ops:component:work-order:form',
            'fleet-ops:component:work-order:form:details',
            'fleet-ops:component:work-order:details',
            'fleet-ops:component:equipment:form',
            'fleet-ops:component:equipment:form:details',
            'fleet-ops:component:equipment:details',
            'fleet-ops:component:part:form',
            'fleet-ops:component:part:form:details',
            'fleet-ops:component:part:details',
            'fleet-ops:contextmenu:vehicle',
            'fleet-ops:contextmenu:driver',
            'fleet-ops:component:order:details',
            'fleet-ops:component:order:form',
            'fleet-ops:component:order:form:start',
            'fleet-ops:component:order:form:end',
            'fleet-ops:component:order:form:details',
            'fleet-ops:component:order:form:details:start',
            'fleet-ops:component:order:form:details:end',
            'fleet-ops:component:order:form:details:after-details',
            'fleet-ops:component:order:form:payload:entity',
            'fleet-ops:component:order:form:payload:entity:form',
            'fleet-ops:template:settings:routing',
            'fleet-ops:template:settings:orchestrator',
            'fleet-ops:component:admin:routing-settings',
            'fleet-ops:component:admin:telematics-settings',
        ]);
    },
};
