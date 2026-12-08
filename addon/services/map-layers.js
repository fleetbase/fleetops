import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/** The fleet layers the Layers panel controls, and which of them can be filtered by online. */
export const FLEET_LAYERS = ['drivers', 'vehicles', 'places'];
export const ONLINE_FILTERS = ['all', 'online', 'offline'];

/**
 * Whether a record shows on the map, given its layer's state.
 *
 * @param {Object} record A driver, vehicle or place
 * @param {{visible: Boolean, filter: String}} state
 * @returns {Boolean}
 */
export function isShown(record, state) {
    if (!state?.visible) {
        return false;
    }

    if (!state.filter || state.filter === 'all') {
        return true;
    }

    return Boolean(record?.online) === (state.filter === 'online');
}

/** Where the control column's auto-hide choice is kept. */
export const AUTOHIDE_KEY = 'map:controls:autohide';

function defaultState() {
    return {
        drivers: { visible: true, filter: 'all' },
        vehicles: { visible: true, filter: 'all' },
        places: { visible: true, filter: 'all' },
    };
}

/**
 * `map-layers` — what the live map shows, for the canvas Layers panel (Q1).
 *
 * Each fleet layer (drivers, vehicles, places) is shown or hidden, and drivers and
 * vehicles can be narrowed to those online or offline. The state lives here, not in
 * the panel, so closing and reopening the panel keeps it; applying it shows or hides
 * each record's marker through the leaflet layer visibility manager.
 */
export default class MapLayersService extends Service {
    @service mapManager;
    @service leafletLayerVisibilityManager;
    @service appCache;

    @tracked state = defaultState();

    /** The control column hides at the map's edge until the pointer reaches its corner. */
    @tracked autohideControls = Boolean(this.appCache?.get?.(AUTOHIDE_KEY, false));

    get livemap() {
        return this.mapManager.livemap ?? {};
    }

    recordsOf(layer) {
        return Array.from(this.livemap[layer] ?? []);
    }

    countOf(layer) {
        const state = this.state[layer];
        return this.recordsOf(layer).filter((record) => isShown(record, { ...state, visible: true })).length;
    }

    /** Nothing hidden and nothing filtered. */
    get isDefault() {
        return FLEET_LAYERS.every((layer) => this.state[layer].visible && this.state[layer].filter === 'all');
    }

    @action setVisible(layer, visible) {
        this.#update(layer, { visible: Boolean(visible) });
    }

    @action toggle(layer) {
        this.setVisible(layer, !this.state[layer]?.visible);
    }

    @action setFilter(layer, filter) {
        if (!ONLINE_FILTERS.includes(filter)) {
            return;
        }
        // Choosing who to show shows the layer.
        this.#update(layer, { filter, visible: true });
    }

    @action setAutohideControls(autohide) {
        this.autohideControls = Boolean(autohide);
        this.appCache?.set?.(AUTOHIDE_KEY, this.autohideControls);
    }

    @action reset() {
        this.state = defaultState();
        FLEET_LAYERS.forEach((layer) => this.apply(layer));
    }

    /** Show or hide each of the layer's markers to match its state. */
    @action apply(layer) {
        const state = this.state[layer];
        const manager = this.leafletLayerVisibilityManager;
        if (!state || !manager) {
            return;
        }

        for (const record of this.recordsOf(layer)) {
            if (isShown(record, state)) {
                manager.showModelLayer?.(record);
            } else {
                manager.hideModelLayer?.(record);
            }
        }
    }

    #update(layer, changes) {
        if (!this.state[layer]) {
            return;
        }

        this.state = { ...this.state, [layer]: { ...this.state[layer], ...changes } };
        this.apply(layer);
    }
}
