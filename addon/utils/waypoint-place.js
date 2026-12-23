/**
 * The saved place of a loaded order's stop. The server sends such a stop as its place, with the
 * stop's own fields added; a new stop needs the place as a record of its own.
 */
export default function waypointPlace(store, waypoint) {
    if (!waypoint || waypoint.place) {
        return waypoint?.place ?? null;
    }
    const known = store.peekRecord('place', waypoint.id);
    if (known) {
        return known;
    }
    const attributes = {};
    store.modelFor('place').eachAttribute((name) => {
        attributes[name] = waypoint[name];
    });
    // `type` is the stop's: pickup or drop-off.
    delete attributes.type;
    return store.push({ data: { id: waypoint.id, type: 'place', attributes } });
}
