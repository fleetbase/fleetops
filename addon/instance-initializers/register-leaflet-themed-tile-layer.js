import { registerThemedTileLayer } from '@fleetbase/ember-ui/instance-initializers/register-leaflet-themed-tile-layer';

/** Makes `layers.themed-tile` available inside the engine's Leaflet maps. */
export function initialize(owner) {
    registerThemedTileLayer(owner);
}

export default {
    initialize,
};
