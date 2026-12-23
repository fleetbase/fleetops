import { debug } from '@ember/debug';
import { whenLeafletReady } from '../utils/leaflet-plugin-loader';

export function polyfillBoundsIntersects(leaflet) {
    leaflet.Bounds.prototype.intersects = function (bounds) {
        var min = this.min,
            max = this.max,
            min2 = bounds.min,
            max2 = bounds.max,
            xIntersects = max2.x >= min.x && min2.x <= max.x,
            yIntersects = max2.y >= min.y && min2.y <= max.y;

        return xIntersects && yIntersects;
    };
}

export function initialize() {
    whenLeafletReady()
        .then(polyfillBoundsIntersects)
        .catch((error) => {
            debug(error.message);
        });
}

export default {
    initialize,
};
