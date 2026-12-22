import { buildSharedResourceDescriptors, guardOrder } from '@fleetbase/fleetops-data/utils/resource-descriptors';
import { first, lookupService, panelOpener } from './helpers';
import { pointOf } from '../map-in-view';

/** What each of these has a place for on the map, and the header menu its card shares. */
const LOCATED = ['driver', 'vehicle', 'place'];

/**
 * The descriptors `@fleetbase/fleetops-data` shares with every extension,
 * opened through this engine's own action services instead of through a
 * lazy engine load: inside FleetOps the services are already here, and the
 * registry keeps these richer versions over the shared ones.
 */
export function sharedDescriptors(owner, keys) {
    const byKey = Object.fromEntries(buildSharedResourceDescriptors(owner).map((descriptor) => [descriptor.key, descriptor]));

    return keys.map((key) => {
        // An order opens as its own window, as it does from the orders table.
        const open = panelOpener(owner, `${key}-actions`, { mode: key === 'order' ? 'transition' : 'panel' });

        return {
            ...byKey[key],
            canOpen: undefined,
            open: key === 'order' ? guardOrder(open) : open,
            hydrate: loadWhole,
            actions: (record) => [LOCATED.includes(key) ? locateAction(owner, key, record) : null, callAction(record)],
            // The card has its own button for showing it on the map.
            menu: (record) => (lookupService(owner, `${key}-actions`)?.detailsMenuItems?.(record) ?? []).filter(({ id }) => id !== 'locate'),
        };
    });
}

/** A list sends a short version of each record; the card asks for the rest. */
function loadWhole(record) {
    return record?.meta?._index_resource && typeof record.reload === 'function' ? record.reload() : record;
}

function locateAction(owner, key, record) {
    if (!pointOf(record)) {
        return null;
    }

    return {
        key: 'locate',
        labelKey: 'resource-summary.show-on-map',
        icon: 'location-dot',
        permission: `fleet-ops view ${key}`,
        fn: () => lookupService(owner, `${key}-actions`)?.locate(record, { openCard: true }),
    };
}

function callAction(record) {
    const phone = first(record, 'phone');

    return phone ? { key: 'call', labelKey: 'resource-summary.call', icon: 'phone', href: `tel:${String(phone).replace(/[^+\d]/g, '')}` } : null;
}
