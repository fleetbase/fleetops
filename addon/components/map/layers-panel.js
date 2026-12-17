import MapServiceAreasPanelComponent from './service-areas-panel';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { MAP_THEMES } from '@fleetbase/ember-ui/utils/map-theme';
import { tilePresetName } from '@fleetbase/ember-ui/utils/map-tile-presets';

/** Menu actions that work on the map itself, so the panel steps out of their way. */
const MAP_ACTIONS = ['boundary', 'zone'];

/** A tile URL Leaflet can draw: http(s), with the {z}, {x} and {y} it fills in. */
export function isTileUrl(url) {
    return /^https?:\/\/\S+$/i.test(url) && ['{z}', '{x}', '{y}'].every((part) => url.includes(part));
}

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
    @service mapSettings;

    /** The custom tile URL fields holding something that is not a tile URL. */
    @tracked invalidUrls = {};

    /**
     * Map style: the user's own theme, provider and tiles over the company's (map-settings
     * keeps them for this user). Google Maps is offered when the company has a key for it,
     * Stadia Maps and MapTiler when it has theirs.
     */
    get mapStyle() {
        const settings = this.mapSettings;
        const view = settings.viewSettings;
        const company = settings.settings;
        const preset = tilePresetName(view);
        const option = (field, value, pressed) => ({ field, value, pressed, label: this.intl.t(`map.layers-panel.${field}-${value}`) });

        return {
            themes: MAP_THEMES.map((theme) => option('theme', theme, settings.mapTheme === theme)),
            providers: settings.googleMapsApiKey ? ['leaflet', 'google'].map((provider) => option('provider', provider, settings.mapProvider === provider)) : null,
            isLeaflet: settings.mapProvider !== 'google',
            presets: ['osm', company.stadiaApiKey && 'stadia', company.maptilerApiKey && 'maptiler', 'custom'].filter(Boolean).map((name) => option('tiles', name, preset === name)),
            isCustom: preset === 'custom',
            lightUrl: view.leafletTileUrl ?? '',
            darkUrl: view.leafletDarkTileUrl ?? '',
        };
    }

    @action setMapStyle(field, value) {
        const fields = { theme: 'mapTheme', provider: 'mapProvider', tiles: 'leafletTilePreset' };
        this.mapSettings.setViewOverride({ [fields[field]]: value });
    }

    /** A custom tile URL, saved when it is one (or empty, back to the company's). */
    @action setTileUrl(field, event) {
        const url = String(event?.target?.value ?? '').trim();
        const valid = !url || isTileUrl(url);
        this.invalidUrls = { ...this.invalidUrls, [field]: !valid };
        if (valid) {
            this.mapSettings.setViewOverride({ [field]: url });
        }
    }

    @action resetMapStyle() {
        this.invalidUrls = {};
        this.mapSettings.resetViewOverride();
    }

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
