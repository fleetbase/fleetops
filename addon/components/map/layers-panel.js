import MapServiceAreasPanelComponent from './service-areas-panel';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/** Menu actions that work on the map itself, so the panel steps out of their way. */
const MAP_ACTIONS = ['boundary', 'zone'];

/**
 * `Map::LayersPanel` — what the live map shows (Q1), opened from the control column's
 * Layers button. It replaces the legacy toolbar's visibility and service area menus.
 *
 * Fleet: drivers, vehicles and places, each shown or hidden; drivers and vehicles
 * narrowed to all, online or offline (the `map-layers` service keeps the choice).
 * Service areas: each area and its zones, focused on click and shown or hidden with
 * the eye, and edited from its ⋯ menu, as in the service areas panel, whose rows and
 * menu it shares. "+ Area" draws a new one. What needs the map (drawing, a boundary
 * edit) closes the panel first; what opens a dialog leaves it open.
 */
export default class MapLayersPanelComponent extends MapServiceAreasPanelComponent {
    @service mapLayers;

    get fleet() {
        const layers = this.mapLayers;
        return [
            { layer: 'drivers', icon: 'id-card', filterable: true },
            { layer: 'vehicles', icon: 'car', filterable: true },
            { layer: 'places', icon: 'building', filterable: false },
        ].map((row) => {
            const state = layers.state[row.layer];
            return {
                ...row,
                label: this.intl.t(`map.layers-panel.${row.layer}`),
                visible: state.visible,
                filter: state.filter,
                count: layers.countOf(row.layer),
                filters: ['all', 'online', 'offline'].map((filter) => ({
                    filter,
                    label: this.intl.t(`map.layers-panel.${filter}`),
                    pressed: state.filter === filter,
                })),
            };
        });
    }

    @action addArea() {
        this.args.onClose?.();
        this.geofence.createServiceArea();
    }

    @action runMenuItem(item) {
        if (MAP_ACTIONS.includes(item?.id)) {
            this.args.onClose?.();
        }
        return super.runMenuItem(item);
    }

    @action toggleAutohide() {
        this.mapLayers.setAutohideControls(!this.mapLayers.autohideControls);
    }
}
