import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { getLeafletTileUrl } from '../utils/leaflet-tile-url';
import { MAP_THEMES, resolveMapTheme } from '@fleetbase/ember-ui/utils/map-theme';
import { TILE_PRESET_NAMES, tilePresetName } from '@fleetbase/ember-ui/utils/map-tile-presets';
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

/** Where a user's own map look is kept (the app cache is per user and organisation). */
export const VIEW_OVERRIDE_KEY = 'map:view-override';

/**
 * What of the company's map look a user may set for themself from the map: the provider,
 * the theme, the Leaflet tile preset and the custom tile URLs. The API keys stay the company's.
 */
export const VIEW_OVERRIDE_FIELDS = ['mapProvider', 'mapTheme', 'leafletTilePreset', 'leafletTileUrl', 'leafletDarkTileUrl'];

const MAP_PROVIDERS = ['leaflet', 'google'];

/**
 * The override with only what it may hold, or null when that is nothing.
 *
 * @param {Object|null} override
 * @return {Object|null}
 */
export function cleanViewOverride(override) {
    if (!override || typeof override !== 'object') {
        return null;
    }

    const valid = {
        mapProvider: MAP_PROVIDERS,
        mapTheme: MAP_THEMES,
        leafletTilePreset: TILE_PRESET_NAMES,
    };
    const clean = {};
    for (const field of VIEW_OVERRIDE_FIELDS) {
        const value = typeof override[field] === 'string' ? override[field].trim() : '';
        if (value && (!valid[field] || valid[field].includes(value))) {
            clean[field] = value;
        }
    }

    return Object.keys(clean).length ? clean : null;
}

/**
 * The user's override, shared by every map-settings instance (Fleet-Ops' and the console's),
 * so a change from the map reaches every map at once. Kept on the global object, as the
 * engine's bundle and the console's may each evaluate this module.
 */
class SharedViewOverride {
    @tracked value = null;
    loaded = false;
}

const SHARED_VIEW_OVERRIDE = Symbol.for('fleetops.map-settings.view-override');
const sharedViewOverride = (globalThis[SHARED_VIEW_OVERRIDE] ??= new SharedViewOverride());

/** Forget the override read from the app cache, so the next map-settings reads it again (tests, a new sign-in). */
export function forgetViewOverride() {
    sharedViewOverride.value = null;
    sharedViewOverride.loaded = false;
}

export default class MapSettingsService extends Service {
    @service fetch;
    @service appCache;
    @tracked settings = { ...DEFAULT_SETTINGS };
    @tracked isLoaded = false;
    // Internal request deduplication state is not rendered. Keeping this tracked
    // makes load() read and then dirty the same tag when called during component
    // construction, which Ember correctly rejects as a render-time mutation.
    loadPromise = null;

    constructor() {
        super(...arguments);
        if (!sharedViewOverride.loaded) {
            sharedViewOverride.loaded = true;
            sharedViewOverride.value = cleanViewOverride(this.#readViewOverride());
        }
    }

    /**
     * The map look this user chose from the map over the company's, or null.
     *
     * @return {Object|null}
     */
    get viewOverride() {
        return sharedViewOverride.value;
    }

    get hasViewOverride() {
        return this.viewOverride !== null;
    }

    /**
     * The company's settings with the user's own map look over them. Google Maps only
     * when the company has a key for it.
     *
     * @return {Object}
     */
    get viewSettings() {
        const override = { ...(this.viewOverride ?? {}) };
        if (override.mapProvider === 'google' && !this.googleMapsApiKey) {
            delete override.mapProvider;
        }
        // The user's own light tiles don't take the company's dark ones.
        if (override.leafletTileUrl && !override.leafletDarkTileUrl) {
            override.leafletDarkTileUrl = '';
        }

        return { ...this.settings, ...override };
    }

    /**
     * Set part of the user's own map look; an empty value goes back to the company's.
     *
     * @param {Object} changes
     */
    setViewOverride(changes = {}) {
        const override = { ...(this.viewOverride ?? {}), ...changes };
        // What matches the company's is no override.
        const company = this.companyView;
        for (const field of ['mapProvider', 'mapTheme', 'leafletTilePreset']) {
            if (override[field] === company[field]) {
                delete override[field];
            }
        }

        this.#storeViewOverride(cleanViewOverride(override));
    }

    /**
     * The company's provider, theme and tile preset, as the map would show them.
     *
     * @return {{mapProvider: String, mapTheme: String, leafletTilePreset: String}}
     */
    get companyView() {
        return {
            mapProvider: this.settings.mapProvider ?? 'leaflet',
            mapTheme: MAP_THEMES.includes(this.settings.mapTheme) ? this.settings.mapTheme : 'auto',
            leafletTilePreset: tilePresetName(this.settings),
        };
    }

    /** Back to the company's map look. */
    resetViewOverride() {
        this.#storeViewOverride(null);
    }

    // A cache that can't be read (no user yet) means no override.
    #readViewOverride() {
        try {
            return this.appCache?.get?.(VIEW_OVERRIDE_KEY, null);
        } catch {
            return null;
        }
    }

    #storeViewOverride(override) {
        sharedViewOverride.value = override;
        this.appCache?.set?.(VIEW_OVERRIDE_KEY, override);
    }

    get mapProvider() {
        return this.viewSettings.mapProvider ?? 'leaflet';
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
     * The map theme, the user's own over the company's: 'auto' (follow the console), 'light' or 'dark'.
     *
     * @return {String}
     */
    get mapTheme() {
        return MAP_THEMES.includes(this.viewSettings.mapTheme) ? this.viewSettings.mapTheme : 'auto';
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
     * What a `layers.themed-tile` needs to draw the map's tiles: the preset, its key, the
     * custom URLs and the theme setting (the user's own preset and URLs over the company's;
     * the keys are always the company's). A new object each time the settings change.
     *
     * @return {Object}
     */
    get tileSource() {
        const { leafletTilePreset, stadiaApiKey, maptilerApiKey, leafletTileUrl, leafletDarkTileUrl } = this.viewSettings;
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
        return getLeafletTileUrl(this.viewSettings, theme);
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
