import Service, { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { CANVAS_LAYOUT, CANVAS_ROOT_SELECTOR, LAYOUT_OVERRIDE_KEY, LIVE_MAP_BACKDROP, hasComponent, isBackdropService, lookupOptional } from '../utils/canvas-shell';

/**
 * CanvasShellService
 *
 * Fleet-Ops' view of the console's canvas shell (Map-Canvas+). It answers
 * whether the canvas layout is on and which of its pieces the host provides,
 * so templates can take the canvas path or keep the classic one.
 *
 * Every piece is feature-detected: against an ember-core without the backdrop
 * or context-bar service, or an ember-ui without `Sheet` / `Layout::ViewSwitch`,
 * the engine keeps rendering exactly what it rendered before.
 *
 * @class CanvasShellService
 * @extends Service
 */
export default class CanvasShellService extends Service {
    @service currentUser;
    @service universe;

    get owner() {
        return getOwner(this);
    }

    /**
     * Whether the console shows the canvas layout.
     *
     * 1. ember-ui's `shell` service, when the host shares it with engines.
     * 2. The console's choice: the session override (`?layout=`, kept in
     *    sessionStorage under `fleetbase:console-layout`), else the `layout`
     *    user option (`canvas` | `classic`).
     * 3. Neither set: the console defaults to canvas, but an older console has
     *    no canvas at all, so only the canvas root on the page says canvas.
     *
     * Read as a getter: the console can switch layouts without a reload.
     *
     * @computed isCanvas
     * @returns {Boolean}
     */
    get isCanvas() {
        const shell = lookupOptional(this.owner, 'service:shell');
        if (shell && typeof shell.isCanvas === 'boolean') {
            return shell.isCanvas;
        }

        const chosen = this.chosenLayout;
        if (chosen === CANVAS_LAYOUT || chosen === 'classic') {
            return chosen === CANVAS_LAYOUT;
        }

        return typeof document !== 'undefined' && document.querySelector(CANVAS_ROOT_SELECTOR) !== null;
    }

    /**
     * The layout the user or session chose, or null when neither did.
     *
     * @computed chosenLayout
     * @returns {String|null}
     */
    get chosenLayout() {
        try {
            const override = window.sessionStorage?.getItem(LAYOUT_OVERRIDE_KEY);
            if (override) {
                return override;
            }
        } catch {
            // Storage blocked: fall through to the user option.
        }

        try {
            return this.currentUser?.getOption?.('layout') ?? null;
        } catch {
            return null;
        }
    }

    /**
     * The layout name for components that take `@layout` (`Layout::Resource::Panel`).
     *
     * @computed layout
     * @returns {String} `canvas` or `classic`
     */
    get layout() {
        return this.isCanvas ? CANVAS_LAYOUT : 'classic';
    }

    /**
     * ember-core's backdrop service, or null on a host without it.
     *
     * @computed backdrop
     */
    get backdrop() {
        const backdrop = lookupOptional(this.owner, 'service:backdrop');
        return isBackdropService(backdrop) ? backdrop : null;
    }

    /**
     * ember-core's context-bar service, or null on a host without it.
     *
     * @computed contextBar
     */
    get contextBar() {
        const contextBar = lookupOptional(this.owner, 'service:context-bar');
        return contextBar && typeof contextBar.setCrumbs === 'function' ? contextBar : null;
    }

    /**
     * Whether the host can render registered backdrops.
     *
     * @computed supportsBackdrop
     */
    get supportsBackdrop() {
        return typeof this.universe?.registerBackdrop === 'function' && this.backdrop !== null;
    }

    /**
     * Whether the live map is the canvas backdrop: canvas layout on, and the
     * host renders backdrops. Routes then request layers instead of mounting a map.
     *
     * @computed usesBackdrop
     */
    get usesBackdrop() {
        return this.isCanvas && this.supportsBackdrop;
    }

    /**
     * Whether the live map backdrop is the one shown on the current route.
     *
     * @computed liveMapIsActive
     */
    get liveMapIsActive() {
        const backdrop = this.backdrop;
        if (!backdrop) {
            return false;
        }

        return typeof backdrop.isActive === 'function' ? backdrop.isActive(LIVE_MAP_BACKDROP) : backdrop.active?.name === LIVE_MAP_BACKDROP;
    }

    /**
     * Whether ember-ui provides `Layout::ViewSwitch` (floating view switch).
     *
     * @computed hasViewSwitch
     */
    get hasViewSwitch() {
        return this.isCanvas && hasComponent(this.owner, 'layout/view-switch');
    }

    /**
     * Put layers on the backdrop for an owner. No-op without backdrop support.
     *
     * @method requestLayers
     * @param {Object|String} owner Route, controller or key
     * @param {Object} options `{ layers, fitBounds, focus, mode, route }`
     * @returns {Object|null} The backdrop's handle, or null
     */
    requestLayers(owner, options = {}) {
        if (!this.usesBackdrop) {
            return null;
        }

        return this.backdrop.request(owner, options);
    }

    /**
     * Take an owner's layers off the backdrop.
     *
     * @method releaseLayers
     * @param {Object|String} owner
     * @returns {Boolean}
     */
    releaseLayers(owner) {
        const backdrop = this.backdrop;
        return backdrop ? backdrop.release(owner) : false;
    }

    /**
     * Set the context bar's crumbs and chips, in the canvas layout only.
     *
     * @method setContext
     * @param {Array} crumbs `[{ label, route?, models?, query?, menu?, split? }]`
     * @param {Array} [chips] `[{ label, tone }]`
     * @returns {Boolean} Whether the context bar was set
     */
    setContext(crumbs, chips = []) {
        const contextBar = this.isCanvas ? this.contextBar : null;
        if (!contextBar) {
            return false;
        }

        contextBar.setCrumbs(crumbs);
        if (typeof contextBar.setChips === 'function') {
            contextBar.setChips(chips);
        }

        return true;
    }

    /**
     * Set only the context bar's chips, in the canvas layout only.
     *
     * @method setChips
     * @param {Array} chips
     * @returns {Boolean}
     */
    setChips(chips = []) {
        const contextBar = this.isCanvas ? this.contextBar : null;
        if (!contextBar || typeof contextBar.setChips !== 'function') {
            return false;
        }

        contextBar.setChips(chips);
        return true;
    }
}
