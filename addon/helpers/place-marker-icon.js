import { helper } from '@ember/component/helper';
import leafletIcon from '@fleetbase/ember-core/utils/leaflet-icon';
import placeMarkerIcon from '../utils/place-marker-icon';

/** `{{place-marker-icon place size=40 scale=1.5}}` — a Leaflet icon for a place's marker. */
export default helper(function placeMarkerIconHelper([place], { size, scale } = {}) {
    return leafletIcon(placeMarkerIcon(place, { size, scale }));
});
