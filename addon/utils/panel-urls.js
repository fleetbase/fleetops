/**
 * Where a FleetOps record lives as a page, for the canvas sheet's ↗ "Open as
 * tab": the details route of each model, inside the engine.
 */
export const DETAILS_ROUTES = {
    contact: 'management.contacts.index.details',
    customer: 'management.contacts.customers.details',
    device: 'connectivity.devices.index.details',
    'device-event': 'connectivity.events.index.details',
    driver: 'management.drivers.index.details',
    equipment: 'maintenance.equipment.index.details',
    fleet: 'management.fleets.index.details',
    'fuel-report': 'management.fuel-reports.index.details',
    'inspection-form': 'maintenance.inspection-forms.index.details',
    'inspection-submission': 'maintenance.inspection-submissions.index.details',
    'integrated-vendor': 'management.vendors.integrated.details',
    issue: 'management.issues.index.details',
    maintenance: 'maintenance.maintenances.index.details',
    'maintenance-schedule': 'maintenance.schedules.index.details',
    order: 'operations.orders.index.details',
    part: 'maintenance.parts.index.details',
    place: 'management.places.index.details',
    sensor: 'connectivity.sensors.index.details',
    'service-rate': 'operations.service-rates.index.details',
    trailer: 'management.trailers.index.details',
    vehicle: 'management.vehicles.index.details',
    vendor: 'management.vendors.index.details',
    'work-order': 'maintenance.work-orders.index.details',
};

function modelNameOf(resource) {
    return resource?.constructor?.modelName ?? resource?._internalModel?.modelName ?? null;
}

/**
 * A resolver for `resourceContextPanel.addUrlResolver`: the URL of a record's
 * details page, or null for records FleetOps has no page for.
 *
 * @param {Object} router The host router (`urlFor`)
 * @param {String} mountPoint The engine's mount point, e.g. `console.fleet-ops`
 * @returns {Function} `(overlay, resource) => String|null`
 */
export function panelUrlResolver(router, mountPoint) {
    return (overlay, resource) => {
        const route = DETAILS_ROUTES[modelNameOf(resource)];
        if (!route || !router || !resource) {
            return null;
        }

        try {
            return router.urlFor(`${mountPoint}.${route}`, resource);
        } catch {
            return null;
        }
    };
}
