/**
 * A route with no road line, for stops the routing engine found no way between: the map draws the
 * stops where they are and shows them all.
 *
 * @param {Array<[number, number]>} coordinates `[[latitude, longitude], ...]`
 * @returns {Object} what `mapManager.addRoutingControl` takes as `options.route`
 */
export default function bareRoute(coordinates) {
    const latitudes = coordinates.map(([latitude]) => latitude);
    const longitudes = coordinates.map(([, longitude]) => longitude);
    const bounds = [
        [Math.min(...latitudes), Math.min(...longitudes)],
        [Math.max(...latitudes), Math.max(...longitudes)],
    ];

    return { engine: null, waypoints: coordinates, coordinates: [], bounds, summary: {}, legs: [] };
}
