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
            ['menu.radar', 'satellite-dish', 'management.index', 'fleet-ops list driver'],
            ['menu.drivers', 'id-card', 'management.drivers', 'fleet-ops list driver'],
            ['menu.vehicles', 'truck', 'management.vehicles', 'fleet-ops list vehicle'],
            ['menu.trailers', 'trailer', 'management.trailers', 'fleet-ops list trailer'],
            ['menu.fleets', 'user-group', 'management.fleets', 'fleet-ops list fleet'],
            ['menu.vendors', 'warehouse', 'management.vendors', 'fleet-ops list vendor'],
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
            ['Maintenance Hub', 'wrench', 'maintenance.index', 'fleet-ops list work-order'],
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
            ['Settings Hub', 'sliders', 'settings.index', null],
            ['menu.navigator-app', 'location-arrow', 'settings.navigator-app', 'fleet-ops view navigator-settings'],
            ['menu.customer-apps', 'mobile-screen-button', 'settings.customer-apps', 'fleet-ops view customer-app-settings'],
            ['menu.map', 'map', 'settings.map', 'fleet-ops view map-settings'],
            ['menu.payments', 'cash-register', 'settings.payments', 'fleet-ops view payments'],
            ['menu.notifications', 'bell', 'settings.notifications', 'fleet-ops view notification-settings'],
            ['menu.push-apps', 'mobile-screen', 'settings.push-apps', 'fleet-ops view notification-settings'],
            ['menu.routing', 'route', 'settings.routing', 'fleet-ops view routing-settings'],
            ['menu.dispatch', 'paper-plane', 'settings.dispatch', 'fleet-ops view routing-settings'],
            ['menu.orchestrator', 'circle-nodes', 'settings.orchestrator', 'fleet-ops view routing-settings'],
            ['menu.scheduling', 'calendar-days', 'settings.scheduling', 'fleet-ops view scheduling-settings'],
            ['tracking-page.settings.menu', 'magnifying-glass-location', 'settings.tracking-page', 'fleet-ops view tracking-page-settings'],
            ['menu.telematics-settings', 'satellite-dish', 'settings.telematics', 'fleet-ops view telematics-settings'],
            ['menu.custom-fields', 'pen-to-square', 'settings.custom-fields', 'fleet-ops list custom-field'],
            ['menu.avatars', 'icons', 'settings.avatars', 'fleet-ops list avatar'],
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
export function buildFleetOpsPagePanels(t) {
    return FLEET_OPS_PAGE_SECTIONS.map((section, sectionIndex) => ({
        title: translate(t, section.title),
        slug: `fleet-ops-${section.slug}`,
        icon: section.icon,
        open: true,
        priority: sectionIndex,
        _isMenuPanel: true,
        [CANVAS_PAGES_FLAG]: true,
        items: section.items.map(([label, icon, route, permission], index) => ({
            id: `fleet-ops:${route}`,
            title: translate(t, label),
            icon,
            route: `${ROUTE_PREFIX}${route}`,
            permission,
            priority: index,
            section: section.slug,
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
