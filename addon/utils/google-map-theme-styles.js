import { darkMapPalette, toHex } from '@fleetbase/ember-ui/utils/map-theme';

/**
 * Google Maps JSON styles for the dark map theme, built from the console's dark
 * `--fb-map-*` tokens so the Google map matches the Leaflet one and the windows above it.
 *
 * JSON styles only work on maps without a Map ID (a Map ID map takes its light/dark look
 * from `colorScheme` and its cloud style instead), and on satellite and hybrid they would
 * only recolour labels and roads over the imagery, so the theme leaves those alone.
 */

/** The map types the theme applies to. */
export const THEMED_MAP_TYPES = ['roadmap', 'terrain'];

/**
 * Whether a map type takes the map theme.
 *
 * @param {String} mapTypeId
 * @return {Boolean}
 */
export function isThemedMapType(mapTypeId) {
    return THEMED_MAP_TYPES.includes(mapTypeId);
}

/**
 * The dark JSON styles.
 *
 * @param {Object} palette `[r, g, b]` land, water, road, park, label, halo and border
 * @return {Array<Object>}
 */
export default function googleDarkMapStyles(palette = darkMapPalette()) {
    const color = (name) => [{ color: toHex(palette[name]) }];

    return [
        // Each kind of area by name: a bare `elementType: 'geometry'` rule also paints the tile
        // edges, drawing a faint grid across the map.
        { featureType: 'landscape', elementType: 'geometry', stylers: color('land') },
        { featureType: 'poi', elementType: 'geometry', stylers: color('land') },
        { featureType: 'transit', elementType: 'geometry', stylers: color('road') },
        { elementType: 'labels.text.fill', stylers: color('label') },
        { elementType: 'labels.text.stroke', stylers: color('halo') },
        { featureType: 'administrative', elementType: 'geometry.stroke', stylers: color('border') },
        { featureType: 'administrative.locality', elementType: 'geometry', stylers: [{ visibility: 'off' }] },
        { featureType: 'administrative.neighborhood', elementType: 'geometry', stylers: [{ visibility: 'off' }] },
        { featureType: 'poi.park', elementType: 'geometry', stylers: color('park') },
        { featureType: 'road', elementType: 'geometry', stylers: color('road') },
        { featureType: 'road', elementType: 'geometry.stroke', stylers: color('halo') },
        { featureType: 'road.highway', elementType: 'geometry', stylers: color('border') },
        { featureType: 'water', elementType: 'geometry', stylers: color('water') },
        { featureType: 'water', elementType: 'labels.text.fill', stylers: color('label') },
    ];
}
