import { debug } from '@ember/debug';
import ensureLeafletPluginsReady from '../utils/leaflet-plugin-loader';

export function initialize() {
    // Waits for Leaflet itself, then loads the Draw and contextmenu plugins.
    ensureLeafletPluginsReady().catch((error) => {
        debug(error.message);
    });
}

export default {
    initialize,
};
