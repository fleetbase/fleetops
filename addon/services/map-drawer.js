import Service from '@ember/service';
import Evented from '@ember/object/evented';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/** A drag that leaves the drawer shorter than this closes it. */
export const CLOSE_BELOW = 120;

/** The height the drawer opens at when it has none worth keeping. */
export const DEFAULT_HEIGHT = 320;

/** How long the drawer takes to fold away, in ms; matches the stylesheet. */
export const CLOSE_MS = 180;

export default class MapDrawerService extends Service.extend(Evented) {
    @service appCache;
    @tracked drawer;
    @tracked drawerComponent;
    @tracked drawerHeight = this.appCache.get('map:drawer:height');
    @tracked activeTabId = this.appCache.get('map:drawer:tab');
    @tracked isMinimized = this.appCache.get('map:drawer:minimized', true);
    /** Where the toolbar of the open tab goes on the canvas: the sheet's header row. */
    @tracked toolbarSlot = null;
    /** Counts the open tabs report for their names in the canvas header, by tab title. */
    @tracked counts = {};
    #heightAtStart = null;

    @action setDrawer(drawer, drawerComponent) {
        this.drawer = drawer;
        this.drawerComponent = drawerComponent;
        this.trigger('ready', { drawer, drawerComponent });
    }

    @action setActiveTab(tab) {
        this.activeTabId = tab.id;
        this.appCache.set('map:drawer:tab', tab.id);
        this.trigger('tab.changed', tab);
    }

    @action setMinimized(minimized) {
        this.isMinimized = minimized;
        this.appCache.set('map:drawer:minimized', minimized);
    }

    @action setDrawerHeight(height) {
        this.drawerHeight = height;
        this.appCache.set('map:drawer:height', height);
    }

    @action setToolbarSlot(element) {
        this.toolbarSlot = element;
    }

    @action clearToolbarSlot() {
        this.toolbarSlot = null;
    }

    @action setCount(tab, count) {
        if (this.counts[tab] !== count) {
            this.counts = { ...this.counts, [tab]: count };
        }
    }

    @action handleResizeStart({ drawerPanelNode }) {
        this.#heightAtStart = drawerPanelNode?.getBoundingClientRect().height ?? null;
    }

    /**
     * A drag that ends with the drawer shorter than CLOSE_BELOW closes it: it folds away
     * instead of staying a bar at the bottom, and opens again at the height it had before
     * the drag (or DEFAULT_HEIGHT).
     */
    @action handleResizeEnd({ drawerPanelNode }) {
        const height = drawerPanelNode.getBoundingClientRect().height;

        if (height < CLOSE_BELOW) {
            const restore = this.#heightAtStart >= CLOSE_BELOW ? this.#heightAtStart : this.drawerHeight >= CLOSE_BELOW ? this.drawerHeight : DEFAULT_HEIGHT;
            this.#heightAtStart = null;
            return this.foldAway(drawerPanelNode, restore);
        }

        this.#heightAtStart = null;
        this.setDrawerHeight(height);
        this.setMinimized(false);
    }

    /** Folded away or opened by its own handle, which no method here did. */
    @action handleToggle(context) {
        this.setMinimized(context.isMinimized);
        this.trigger('toggled', context);
    }

    foldAway(panel, restore) {
        panel.style.transition = `height ${CLOSE_MS}ms ease-in`;
        panel.style.height = '0px';
        const done = () => {
            panel.style.removeProperty('transition');
            if (this.drawer) {
                this.minimize();
            } else {
                this.setMinimized(true);
            }
            // Opened again, it has its height back.
            panel.style.height = `${restore}px`;
            this.setDrawerHeight(restore);
        };
        const reduced = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        if (reduced) {
            done();
        } else {
            setTimeout(done, CLOSE_MS);
        }
    }

    @action toggle(options = {}) {
        this.drawer.toggleMinimize({
            onToggle: (context) => {
                if (!this.drawerComponent) return;
                this.setMinimized(context.isMinimized);
                this.trigger('toggled', context);
            },
            ...options,
        });
    }

    @action minimize(options = {}) {
        this.drawer.minimize({
            onMinimize: (context) => {
                if (!this.drawerComponent) return;
                this.setMinimized(true);
                this.trigger('minimized', context);
            },
            ...options,
        });
    }

    @action maximize(options = {}) {
        this.drawer.maximize({
            onMaximize: (context) => {
                if (!this.drawerComponent) return;
                this.setMinimized(false);
                this.trigger('maximized', context);
            },
            ...options,
        });
    }
}
