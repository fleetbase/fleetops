import OperationsMonitor from './operations-monitor';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/** Where the menu remembers that Live operations is folded. */
export const FOLDED_STORAGE_KEY = 'fleetops-live-operations-folded';

/** How long what is listed is shown before opening the menu again asks for it anew, in ms. */
export const REFRESH_AFTER = 30 * 1000;

function readFolded() {
    try {
        return window.localStorage.getItem(FOLDED_STORAGE_KEY) === 'true';
    } catch {
        return false;
    }
}

/**
 * Live operations in the Fleet-Ops menu: who and what is online, and the fleets,
 * drivers and vehicles to find on the map. It is the classic sidebar's monitor
 * (`OperationsMonitor`, whose data, search and actions it keeps) as a section of
 * the dock's menu, below the pages: one line each, under a heading that folds it.
 *
 * The menu is in the page while it is closed, so nothing is asked for until the
 * section is seen.
 */
export default class LayoutFleetOpsSidebarLiveOperationsComponent extends OperationsMonitor {
    @tracked isFolded = readFolded();
    loadedAt = null;

    /** Only once the section is on screen (`scheduleListHeightUpdate`). */
    loadInitially() {}

    /** The monitor measures its list when it is resized, shown or hidden; here the stylesheet sizes it, and being shown is what matters. */
    @action scheduleListHeightUpdate() {
        const isShown = this.monitorElement?.offsetParent !== null && this.monitorElement?.offsetHeight > 0;
        if (isShown && !this.loadFallbackResources.isRunning && (this.loadedAt === null || Date.now() - this.loadedAt > REFRESH_AFTER)) {
            this.loadedAt = Date.now();
            this.loadFallbackResources.perform();
        }
    }

    get isLoadingFirst() {
        return this.loadFallbackResources.isRunning && !this.driverSource.length && !this.vehicleSource.length && !this.fleets.length;
    }

    /** The rows of the open tab, a fleet's members indented under it. */
    get rows() {
        if (this.activeTab === 'fleets') {
            return this.fleetRows.map((row) => this.describeRow(row.type, row[row.type], row.depth));
        }

        const type = this.activeTab === 'drivers' ? 'driver' : 'vehicle';
        return this[this.activeTab].map((record) => this.describeRow(type, record, 0));
    }

    describeRow(type, record, depth) {
        const row = { key: `${type}:${depth}:${this.fleetKey(record)}`, type, record, name: this.displayName(record), depth: Math.min(depth, 3) };
        if (type === 'fleet') {
            return { ...row, isFleet: true, detail: this.fleetSize(record), hasChildren: this.fleetHasChildren(record), isExpanded: this.hasQuery || this.isFleetExpanded(record) };
        }
        return { ...row, isOnline: Boolean(record.online), detail: record.online ? 'Online' : 'Offline' };
    }

    /** "2 drivers · 8 vehicles", naming only what the fleet has. */
    fleetSize(fleet) {
        const counts = [
            [this.fleetDriverCount(fleet), 'driver'],
            [this.fleetVehicleCount(fleet), 'vehicle'],
        ];
        return counts
            .filter(([count]) => count > 0)
            .map(([count, noun]) => `${count} ${noun}${count === 1 ? '' : 's'}`)
            .join(' · ');
    }

    @action toggleFolded() {
        this.isFolded = !this.isFolded;
        try {
            window.localStorage.setItem(FOLDED_STORAGE_KEY, String(this.isFolded));
        } catch {
            // Private mode or a full quota: it still folds for this visit.
        }
    }

    /** A fleet opens or folds; a driver or vehicle is shown on the map. */
    @action openRow(row) {
        if (row.type === 'fleet') {
            this.toggleFleet(row.record);
        } else if (row.type === 'driver') {
            this.locateDriver(row.record);
        } else {
            this.locateVehicle(row.record);
        }
    }
}
