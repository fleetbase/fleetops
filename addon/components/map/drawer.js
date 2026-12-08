import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { isArray } from '@ember/array';

/** The page each Scope tab opens as a window (↗), by tab title. */
export const TAB_PAGES = {
    Routes: 'console.fleet-ops.operations.routes.index',
    Vehicles: 'console.fleet-ops.management.vehicles.index',
    Drivers: 'console.fleet-ops.management.drivers.index',
    Places: 'console.fleet-ops.management.places.index',
    Events: 'console.fleet-ops.connectivity.events.index',
};

/**
 * `Map::Drawer` — the live map's drawer of listings; on the canvas, Scope (Q2).
 *
 * On the canvas it is a bottom sheet whose header is one row, as in the mockup: the tabs
 * as pills with their counts, then the open tab's own toolbar (its filters and search
 * render into `mapDrawer.toolbarSlot`), ↗ to open the tab's page as a window and × to
 * close. Dragged shorter than `CLOSE_BELOW` by its handle, it folds away (`mapDrawer`).
 * The classic layout keeps the drawer as it was.
 */
export default class MapDrawerComponent extends Component {
    @service mapDrawer;
    @service mapManager;
    @service universe;
    @service canvasShell;
    @service workspace;
    @service intl;
    @service('universe/menu-service') menuService;

    get isCanvas() {
        return Boolean(this.canvasShell?.usesBackdrop);
    }

    get tabs() {
        const registeredTabs = this.menuService.getMenuItems('fleet-ops:component:map:drawer');
        const tabs = [
            // Every route of the day, stop by stop (fleetbase/fleetbase#377).
            this.universe._createMenuItem('Routes', null, { icon: 'route', component: 'map/drawer/route-listing' }),
            this.universe._createMenuItem('Vehicles', null, { icon: 'car', component: 'map/drawer/vehicle-listing' }),
            this.universe._createMenuItem('Drivers', null, { icon: 'id-card', component: 'map/drawer/driver-listing' }),
            this.universe._createMenuItem('Places', null, { icon: 'building', component: 'map/drawer/place-listing' }),
            this.universe._createMenuItem('Positions', null, { icon: 'map-marker', component: 'map/drawer/position-listing' }),
            this.universe._createMenuItem('Geofences', null, { icon: 'map-pin', component: 'map/drawer/geofence-event-listing' }),
            this.universe._createMenuItem('Events', null, { icon: 'stream', component: 'map/drawer/device-event-listing' }),
            ...(isArray(registeredTabs) ? registeredTabs : []),
        ];

        if (!this.isCanvas) {
            return tabs;
        }

        const counts = this.counts;
        return tabs.map((tab) => (counts[tab.title] ? { ...tab, badge: counts[tab.title] } : tab));
    }

    /** What each tab counts: the fleet the live map holds, and what the open tabs report. */
    get counts() {
        const livemap = this.mapManager.livemap ?? {};
        const size = (records) => (records ? Array.from(records).length : 0);
        return {
            Vehicles: size(livemap.vehicles),
            Drivers: size(livemap.drivers),
            Places: size(livemap.places),
            ...this.mapDrawer.counts,
        };
    }

    /**
     * The open tab's id: the one last chosen while it is still a tab, else the first. The
     * tabs change as their counts come in, and TabNavigation follows this id each time, so
     * it must never be empty.
     */
    get activeTabId() {
        const ids = this.tabs.map((tab) => tab.id ?? tab.route ?? tab.key);
        const chosen = this.mapDrawer.activeTabId;
        return ids.includes(chosen) ? chosen : ids[0];
    }

    get activeTab() {
        const id = this.activeTabId;
        return this.tabs.find((tab) => (tab.id ?? tab.route ?? tab.key) === id) ?? this.tabs[0];
    }

    get activePage() {
        return TAB_PAGES[this.activeTab?.title] ?? null;
    }

    @action setDrawerContext(drawerContextApi) {
        this.mapDrawer.setDrawer(drawerContextApi, this);
    }

    @action onResizeStart(context) {
        this.mapDrawer.handleResizeStart(context);
        this.args.onResizeStart?.(context);
    }

    @action openAsWindow() {
        if (this.activePage && typeof this.workspace?.openTab === 'function') {
            return this.workspace.openTab(this.activePage, { title: this.activeTab.title });
        }
    }

    @action close() {
        return this.mapDrawer.minimize();
    }
}
