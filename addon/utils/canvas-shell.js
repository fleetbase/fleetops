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
 * The layer categories to show for a backdrop state: the union of every owner's
 * requested layers, or the defaults when nobody has asked for any.
 *
 * A layer is a string (`'drivers'`) or an object with an `id` or `type`.
 *
 * @param {Object|null} state `backdrop.state`
 * @returns {String[]}
 */
export function requestedLayerIds(state) {
    const groups = Array.isArray(state?.layers) ? state.layers : [];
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
