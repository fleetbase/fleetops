import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { getLeafletTileUrl } from '../utils/leaflet-tile-url';
import { MAP_THEMES, resolveMapTheme } from '@fleetbase/ember-ui/utils/map-theme';
import { defaultMapCenter, companyCountryCenter } from '../utils/map-default-view';

const DEFAULT_SETTINGS = {
    mapProvider: 'leaflet',
    mapTheme: 'auto',
    leafletTilePreset: '',
    stadiaApiKey: '',
    maptilerApiKey: '',
    leafletTileUrl: '',
    leafletDarkTileUrl: '',
    googleMapsApiKey: '',
    googleMapsMapId: '',
    googleMapsMapType: 'roadmap',
    showGoogleMapsTrafficLayer: false,
    showGoogleMapsTransitLayer: false,
    defaultMapLatitude: null,
    defaultMapLongitude: null,
    defaultMapZoom: null,
    fitMapToVehicles: false,
    companyMapCenter: null,
};

export default class MapSettingsService extends Service {
    @service fetch;
    @tracked settings = { ...DEFAULT_SETTINGS };
    @tracked isLoaded = false;
    // Internal request deduplication state is not rendered. Keeping this tracked
    // makes load() read and then dirty the same tag when called during component
    // construction, which Ember correctly rejects as a render-time mutation.
    loadPromise = null;

    get mapProvider() {
        return this.settings.mapProvider ?? 'leaflet';
    }

    get googleMapsApiKey() {
        return this.settings.googleMapsApiKey ?? '';
    }

    get googleMapsMapId() {
        return this.settings.googleMapsMapId ?? '';
    }

    get googleMapsMapType() {
        return this.settings.googleMapsMapType ?? 'roadmap';
    }

    get showGoogleMapsTrafficLayer() {
        return Boolean(this.settings.showGoogleMapsTrafficLayer);
    }

    get showGoogleMapsTransitLayer() {
        return Boolean(this.settings.showGoogleMapsTransitLayer);
    }

    /**
     * The company's configured default centre for the live map, or null.
     *
     * @return {{latitude: Number, longitude: Number, zoom: Number}|null}
     */
    get defaultMapCenter() {
        return defaultMapCenter(this.settings);
    }

    /**
     * The centre of the company's country, used when nothing better is known.
     *
     * @return {{latitude: Number, longitude: Number, zoom: Number}|null}
     */
    get companyCountryCenter() {
        return companyCountryCenter(this.settings);
    }

    get fitMapToVehicles() {
        return Boolean(this.settings.fitMapToVehicles);
    }

    /**
     * The company's map theme: 'auto' (follow the console), 'light' or 'dark'.
     *
     * @return {String}
     */
    get mapTheme() {
        return MAP_THEMES.includes(this.settings.mapTheme) ? this.settings.mapTheme : 'auto';
    }

    /**
     * The light or dark look the maps have now.
     *
     * @return {String} 'light' or 'dark'
     */
    get resolvedMapTheme() {
        return resolveMapTheme(this.mapTheme);
    }

    /**
     * What a `layers.themed-tile` needs to draw the company's tiles: the preset, its key,
     * the custom URLs and the theme setting. A new object each time the settings change.
     *
     * @return {Object}
     */
    get tileSource() {
        const { leafletTilePreset, stadiaApiKey, maptilerApiKey, leafletTileUrl, leafletDarkTileUrl } = this.settings;
        return { leafletTilePreset, stadiaApiKey, maptilerApiKey, leafletTileUrl, leafletDarkTileUrl, mapTheme: this.mapTheme };
    }

    get isGoogleMaps() {
        return this.mapProvider === 'google';
    }

    get leafletTileUrl() {
        return this.getLeafletTileUrl('light');
    }

    get leafletDarkTileUrl() {
        return this.getLeafletTileUrl('dark');
    }

    /**
     * Resolve the Leaflet tile URL for a theme, preferring the company's
     * configured custom tile provider and falling back to the keyless default.
     *
     * @param {String} theme 'light' or 'dark'
     * @return {String}
     */
    getLeafletTileUrl(theme = 'light') {
        return getLeafletTileUrl(this.settings, theme);
    }

    async load({ force = false } = {}) {
        if (!force && this.isLoaded) {
            return this.settings;
        }

        if (!force && this.loadPromise) {
            return this.loadPromise;
        }

        this.loadPromise = this.fetch
            .get('fleet-ops/settings/map')
            .then((settings) => this.applySettings(settings))
            .catch(() => {
                this.settings = { ...DEFAULT_SETTINGS };
                this.isLoaded = true;
                return this.settings;
            })
            .finally(() => {
                this.loadPromise = null;
            });

        return this.loadPromise;
    }

    applySettings(settings = {}) {
        this.settings = {
            ...DEFAULT_SETTINGS,
            ...settings,
        };
        this.isLoaded = true;
        return this.settings;
    }

    setMapProvider(mapProvider = 'leaflet') {
        this.settings = {
            ...this.settings,
            mapProvider,
        };

        this.isLoaded = true;
        return this.settings;
    }
}
