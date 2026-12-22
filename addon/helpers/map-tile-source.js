import Helper from '@ember/component/helper';
import { inject as service } from '@ember/service';

/**
 * The company's tile settings for a themed tile layer:
 *
 *   <layers.themed-tile @source={{(map-tile-source)}} />
 *
 * The layer then follows the company's map theme (or the console theme) by itself.
 * Recomputes when the map settings load or change.
 */
export default class MapTileSourceHelper extends Helper {
    @service mapSettings;

    compute() {
        return this.mapSettings.tileSource;
    }
}
