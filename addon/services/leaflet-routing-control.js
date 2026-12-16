import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { underscore } from '@ember/string';
import isRoutingProviderAllowed from '../utils/routing-providers';
import { debug } from '@ember/debug';

export class RoutingControlRegistry {
    @tracked routers = {};
    /** Routers whose extension loads on first use: name → loader. */
    loaders = new Map();
}

export class RoutingControl {
    @tracked name;
    @tracked router;
    @tracked formatter;

    constructor(init) {
        const { name, router, formatter } = typeof init === 'function' ? init() : init;
        this.name = name;
        this.router = router;
        this.formatter = formatter;
    }
}

export default class LeafletRoutingControlService extends Service {
    @service universe;
    @service currentUser;
    registry = this.#initializeRegistry();

    get availableEngines() {
        return Object.keys(this.registry.routers).map(underscore);
    }

    get availableServices() {
        return Object.entries(this.registry.routers).map(([key, control]) => ({
            key,
            name: control.name ?? key,
        }));
    }

    register(name, getter) {
        this.registry.routers = {
            ...this.registry.routers,
            [underscore(name)]: getter,
        };
    }

    /**
     * Register a router whose extension loads on first use. `load` loads the
     * extension, which registers its router (see `ensure`).
     *
     * @param {String} name
     * @param {Function} load
     */
    registerLazy(name, load) {
        this.registry.loaders.set(underscore(name), load);
    }

    /**
     * Load the router `get(name)` would pick, when its extension has not loaded yet.
     * Call it before `get()`; a router that fails to load leaves `get()` its fallback.
     *
     * @param {String} [name]
     * @return {Promise}
     */
    async ensure(name) {
        name = name ?? this.getRouter();
        if (!isRoutingProviderAllowed(name, this.currentUser.getOption('routing', {})?.allowed_providers)) {
            name = this.getRouter();
        }

        const { routers, loaders } = this.registry;
        const key = underscore(name);
        // `get()` falls back to Valhalla for a router it does not know.
        const wanted = routers[key] ? null : loaders.has(key) ? key : routers.valhalla ? null : 'valhalla';
        if (!wanted || !loaders.has(wanted)) {
            return;
        }

        try {
            await loaders.get(wanted)();
        } catch (error) {
            debug(`[leaflet-routing-control] loading the ${wanted} router: ${error.message}`);
        }
    }

    /* eslint-disable no-unused-vars */
    unregister(name) {
        let key = underscore(name);
        let { [key]: _, ...rest } = this.registry.routers;
        this.registry.routers = rest;
    }

    get(name) {
        name = name ?? this.getRouter();
        // A switched-off engine is never used, even when named explicitly
        if (!isRoutingProviderAllowed(name, this.currentUser.getOption('routing', {})?.allowed_providers)) {
            name = this.getRouter();
        }
        let router = this.registry.routers[underscore(name)];
        if (!router) {
            // Fall back to Valhalla (the platform's routing engine), then OSRM
            router = this.registry.routers.valhalla ?? this.registry.routers.osrm;
        }

        return router;
    }

    getRouter(fallback = 'valhalla') {
        const routingSettings = this.currentUser.getOption('routing', { router: fallback ?? 'valhalla' });
        return routingSettings.router;
    }

    #initializeRegistry() {
        const registry = 'registry:routing-controls';
        const application = this.universe.getApplicationInstance();
        if (!application.hasRegistration(registry)) {
            application.register(registry, new RoutingControlRegistry(), { instantiate: false });
        }

        return application.resolveRegistration(registry);
    }
}
