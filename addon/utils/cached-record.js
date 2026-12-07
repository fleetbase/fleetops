/**
 * A record page's model, without waiting on the network when it can.
 *
 * Record pages are opened by `public_id`, but the store keys records by id, so
 * `findRecord(model, public_id)` always asks the server — even for the row the
 * list just showed, which made opening or switching to a record tab wait on a
 * request. When the store already holds the record it is returned at once and
 * `load` refreshes it in the background (its response updates the same
 * record); otherwise `load` is the model, as before.
 *
 * @param {Object} store
 * @param {String} modelName
 * @param {String} publicId The route's `public_id` (an id is accepted too)
 * @param {Function} load Fetches the record: `() => store.findRecord(…)`
 * @returns {Object|Promise} The cached record, or `load()`'s promise
 */
export default function cachedRecord(store, modelName, publicId, load) {
    const cached = publicId ? store.peekAll(modelName).find((record) => record.public_id === publicId || record.id === publicId) : null;
    if (!cached || cached.isDeleted || cached.isDestroying || cached.isDestroyed) {
        return load();
    }

    Promise.resolve()
        .then(load)
        .catch(() => {
            // The page has the cached copy; a failed refresh leaves it as it was.
        });
    return cached;
}
