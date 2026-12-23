/**
 * A routing provider whose extension engine loads on first use (A6).
 *
 * VROOM and Valhalla used to load their engines on every Fleet-Ops boot just to
 * register a service. They now register this stand-in instead: it carries the
 * provider's name, so the provider lists in settings read the same, and its
 * methods load the engine on the first call and hand over to the real service.
 * `load` resolves with that service (and should register it in place of the
 * stand-in); a failed load is retried on the next call.
 *
 * @param {Object} options
 * @param {String} options.name the provider's display name, as the real service's `name`
 * @param {Function} options.load loads the engine and resolves with the real service
 * @param {String[]} options.methods the async methods to forward, e.g. `['optimize']`
 * @return {Object}
 */
export default function lazyRouteProvider({ name, load, methods = [] }) {
    let loading = null;

    const provider = {
        name,
        isLazy: true,

        load() {
            loading ??= Promise.resolve()
                .then(load)
                .then((service) => {
                    if (!service) {
                        throw new Error(`The ${name} routing service is not available`);
                    }
                    return service;
                })
                .catch((error) => {
                    loading = null;
                    throw error;
                });

            return loading;
        },
    };

    for (const method of methods) {
        provider[method] = async (...args) => {
            const service = await provider.load();
            return service[method](...args);
        };
    }

    return provider;
}
