import { tracked } from '@glimmer/tracking';

// Defined in extension.js, which the console copies into the host and so must stay self-contained.
export { LIVE_MAP_BACKDROP, LIVE_MAP_BACKDROP_ROUTES } from '../extension';

/**
 * Map layer categories the live map backdrop shows when no route has asked for any.
 *
 * @type {String[]}
 */
export const DEFAULT_LIVE_MAP_LAYERS = ['drivers', 'vehicles'];

/**
 * A request for none of the live map's own layers: a tool (the Orchestrator, the
 * Routes page) shows only what it draws, with no other drivers, vehicles or places.
 *
 * @type {String[]}
 */
export const CONTEXT_ONLY_LAYERS = ['context'];

/** Backdrop owners of the map tools, shared by each tool's route and its component. */
export const ORCHESTRATOR_BACKDROP_OWNER = 'fleetops:orchestrator';
export const ROUTES_BACKDROP_OWNER = 'fleetops:routes';

/**
 * Every layer category the live map backdrop manages visibility for.
 *
 * @type {String[]}
 */
export const MANAGED_LIVE_MAP_LAYERS = ['drivers', 'vehicles', 'places'];

/**
 * Value of the console's `layout` user option for the canvas shell.
 *
 * @type {String}
 */
export const CANVAS_LAYOUT = 'canvas';

/** sessionStorage key of the console's `?layout=` override. */
export const LAYOUT_OVERRIDE_KEY = 'fleetbase:console-layout';

/** The console's canvas root element. */
export const CANVAS_ROOT_SELECTOR = '[data-console-layout="canvas"]';

/**
 * Look a registration up without throwing: older hosts lack the canvas services,
 * and some lookups assert instead of returning undefined.
 *
 * @param {Object} owner Owner (engine instance, application instance)
 * @param {String} fullName e.g. 'service:backdrop'
 * @returns {*} The instance, or null
 */
export function lookupOptional(owner, fullName) {
    if (!owner || typeof owner.lookup !== 'function') {
        return null;
    }

    try {
        return owner.lookup(fullName) ?? null;
    } catch {
        return null;
    }
}

/**
 * Whether a component is registered with (or resolvable by) an owner.
 *
 * @param {Object} owner Owner
 * @param {String} name Component name, e.g. 'sheet' or 'layout/view-switch'
 * @returns {Boolean}
 */
export function hasComponent(owner, name) {
    if (!owner || typeof owner.factoryFor !== 'function') {
        return false;
    }

    try {
        return Boolean(owner.factoryFor(`component:${name}`));
    } catch {
        return false;
    }
}

/**
 * Whether a service looks like ember-core's backdrop service.
 *
 * @param {*} backdrop
 * @returns {Boolean}
 */
export function isBackdropService(backdrop) {
    return Boolean(backdrop) && typeof backdrop.request === 'function' && typeof backdrop.release === 'function';
}

/**
 * Whether a backdrop layer group asks to be the only one shown: one of its
 * layers is an object with `exclusive: true` (`exclusiveLayers`).
 *
 * @param {Object} group `{ owner, layers }`
 * @returns {Boolean}
 */
function isExclusiveGroup(group) {
    return Array.isArray(group?.layers) && group.layers.some((layer) => typeof layer === 'object' && layer?.exclusive === true);
}

/**
 * The layer groups of a backdrop state that count. A record view that is about
 * one thing (an order's details: its route, its stops, its driver) asks for its
 * layers exclusively, and while it does the other owners' layers (the orders
 * map's drivers and vehicles, say) are set aside; they come back when it
 * releases. The latest exclusive request wins.
 *
 * @param {Object|null} state `backdrop.state`
 * @returns {Array<Object>} `[{ owner, layers }]`
 */
export function effectiveLayerGroups(state) {
    const groups = Array.isArray(state?.layers) ? state.layers : [];
    const exclusive = groups.filter(isExclusiveGroup);
    return exclusive.length ? [exclusive[exclusive.length - 1]] : groups;
}

/**
 * Layers that show only what a record view is about, setting every other owner's
 * layers aside while requested. `driverIds` narrows the drivers to those (none
 * when empty); vehicles and places are hidden.
 *
 * @param {Object} [options]
 * @param {Array<String>} [options.driverIds] Driver ids (or public ids) to keep on the map
 * @returns {Array<Object>}
 */
export function exclusiveLayers({ driverIds = [] } = {}) {
    return [{ id: 'drivers', ids: driverIds.filter(Boolean), exclusive: true }];
}

/**
 * The layer categories to show for a backdrop state: the union of every owner's
 * requested layers, or the defaults when nobody has asked for any.
 *
 * A layer is a string (`'drivers'`) or an object with an `id` or `type`.
 *
 * @param {Object|null} state `backdrop.state`
 * @returns {String[]}
 */
export function requestedLayerIds(state) {
    const groups = effectiveLayerGroups(state);
    const ids = new Set();

    for (const group of groups) {
        for (const layer of Array.isArray(group?.layers) ? group.layers : []) {
            const id = typeof layer === 'string' ? layer : (layer?.id ?? layer?.type);
            if (typeof id === 'string' && id) {
                ids.add(id);
            }
        }
    }

    return ids.size ? [...ids] : [...DEFAULT_LIVE_MAP_LAYERS];
}

/**
 * What the live map shows of each managed category for a backdrop state, when an
 * owner asked for something: `false` hides the category, `null` shows all of it,
 * a Set shows only those ids. A layer may be `{ id: 'drivers', ids: [...] }` to
 * narrow a category to the resources a tool is about (the Orchestrator's chosen
 * drivers, the Routes page's drivers). A request naming no managed category,
 * e.g. `['context']`, hides them all. Null when nobody asked: show everything.
 *
 * @param {Object|null} state `backdrop.state`
 * @returns {Object|null} `{ drivers, vehicles, places }`
 */
export function requestedLayerFilter(state) {
    const groups = effectiveLayerGroups(state);
    if (!groups.some((group) => Array.isArray(group?.layers) && group.layers.length)) {
        return null;
    }

    const filter = Object.fromEntries(MANAGED_LIVE_MAP_LAYERS.map((category) => [category, false]));
    for (const group of groups) {
        for (const layer of Array.isArray(group?.layers) ? group.layers : []) {
            const id = typeof layer === 'string' ? layer : (layer?.id ?? layer?.type);
            if (!(id in filter) || filter[id] === null) {
                continue;
            }
            const ids = typeof layer === 'object' && Array.isArray(layer?.ids) ? layer.ids : null;
            if (ids === null) {
                filter[id] = null;
            } else {
                filter[id] = new Set([...(filter[id] || []), ...ids.filter(Boolean)]);
            }
        }
    }

    return filter;
}

/**
 * The resources of one category a layer filter lets through.
 *
 * @param {Array} records
 * @param {Object|null} filter From `requestedLayerFilter`
 * @param {String} category
 * @returns {Array}
 */
export function filterLayerRecords(records, filter, category) {
    const rule = filter ? filter[category] : null;
    if (rule === null || rule === undefined) {
        return records;
    }
    if (rule === false) {
        return [];
    }
    return (records ?? []).filter((record) => rule.has(record?.id) || rule.has(record?.public_id));
}

/**
 * Holds the element the live map backdrop component renders, so the engine's
 * own render tree can portal the map into it.
 *
 * The backdrop component is rendered by the host (ember-ui's backdrop host), so
 * anything it rendered itself would resolve the host's copies of Fleet-Ops
 * services, not the engine's: the orders routes would then drive a different
 * `mapManager` than the one holding the map. The engine's application template
 * renders the map with `in-element` instead, keeping every service engine-owned.
 * A module-level holder is shared by both owners because it is one JS module.
 */
export class BackdropTarget {
    @tracked element = null;

    set(element) {
        this.element = element ?? null;
    }

    clear(element) {
        if (!element || this.element === element) {
            this.element = null;
        }
    }
}

export const liveMapBackdropTarget = new BackdropTarget();

const paneTargets = new WeakMap();

/**
 * The holder for one application instance. The main instance uses
 * `liveMapBackdropTarget`; a split view's pane (ember-ui `utils/split-pane`, a
 * second instance of the console registering `config:split-pane`) gets one of
 * its own, so each pane's engine portals its map into its own backdrop.
 *
 * @param {ApplicationInstance} owner The application instance (not an engine's)
 * @returns {BackdropTarget}
 */
export function backdropTargetFor(owner) {
    let pane = null;
    try {
        pane = typeof owner?.lookup === 'function' && !owner.isDestroyed ? owner.lookup('config:split-pane') : null;
    } catch {
        pane = null;
    }

    if (!pane) {
        return liveMapBackdropTarget;
    }

    let target = paneTargets.get(owner);
    if (!target) {
        target = new BackdropTarget();
        paneTargets.set(owner, target);
    }
    return target;
}
