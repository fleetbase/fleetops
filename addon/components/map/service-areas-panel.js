import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

const DEFAULT_COLOR = '#3388ff';
const MENU_GAP = 4;

/**
 * `Map::ServiceAreasPanel` — the canvas "Service areas" panel (E1).
 *
 * A floating card in the map's bottom left corner, shown while a service area or
 * zone is drawn, that lists the company's service areas, each with its zones
 * indented beneath it; the area a zone is drawn inside is marked. Choosing a row
 * focuses it on the map; the eye shows or hides it. "+ Area" draws a new service
 * area and "+" on an area draws a zone inside it. Each row's ⋯ menu edits its
 * details or its boundary, or deletes it. The Layers panel lists the same rows
 * with the same menu, and is where drawing starts.
 */
export default class MapServiceAreasPanelComponent extends Component {
    @service geofence;
    @service serviceAreaActions;
    @service abilities;
    @service intl;

    /** The row whose ⋯ menu is open. */
    @tracked menu = null;

    #panel = null;
    #menuAnchor = null;
    #clearing = null;

    willDestroy() {
        super.willDestroy(...arguments);
        this.#unlistenMenu();
        if (this.#clearing) {
            window.removeEventListener('resize', this.measureDock);
            this.#clearing = null;
        }
    }

    get rows() {
        const rows = [];
        const target = this.geofence.drawing?.serviceArea ?? null;
        for (const serviceArea of Array.from(this.serviceAreaActions.serviceAreas ?? [])) {
            const zones = Array.from(serviceArea.zones ?? []);
            const hidden = this.geofence.isHidden(serviceArea);
            rows.push({
                kind: 'area',
                key: `area:${serviceArea.id}`,
                model: serviceArea,
                name: serviceArea.name,
                meta: this.intl.t('map.service-areas-panel.zone-count', { count: zones.length }) + (hidden ? ` · ${this.intl.t('map.service-areas-panel.hidden')}` : ''),
                color: serviceArea.stroke_color || serviceArea.color || DEFAULT_COLOR,
                hidden,
                target: target === serviceArea,
            });

            for (const zone of zones) {
                const zoneHidden = this.geofence.isHidden(zone);
                rows.push({
                    kind: 'zone',
                    key: `zone:${zone.id}`,
                    model: zone,
                    parent: serviceArea,
                    name: zone.name,
                    meta: zoneHidden ? this.intl.t('map.service-areas-panel.hidden') : zone.status ? capitalize(zone.status) : '',
                    color: zone.stroke_color || zone.color || DEFAULT_COLOR,
                    hidden: zoneHidden,
                });
            }
        }

        return rows;
    }

    /** While an area is drawn, "+ Area" would only start it over. */
    get isDrawingArea() {
        const mode = this.geofence.drawing?.mode;
        return mode === 'service-area' || mode === 'generic';
    }

    get isLoading() {
        return this.serviceAreaActions.loadAll?.isRunning && this.rows.length === 0;
    }

    /** The open row's actions, those the user may take. */
    get menuItems() {
        const row = this.menu?.row;
        if (!row) {
            return [];
        }

        const resource = row.kind === 'area' ? 'service-area' : 'zone';
        const items = [
            { id: 'edit', icon: 'pencil', label: this.intl.t('map.service-areas-panel.edit-details'), permission: `fleet-ops update ${resource}` },
            { id: 'boundary', icon: 'draw-polygon', label: this.intl.t('map.service-areas-panel.edit-boundary'), permission: `fleet-ops update ${resource}` },
        ];
        if (row.kind === 'area') {
            items.push({ id: 'zone', icon: 'plus', label: this.intl.t('map.service-areas-panel.draw-zone'), permission: 'fleet-ops create zone' });
        }
        items.push({ id: 'delete', icon: 'trash', label: this.intl.t('map.service-areas-panel.delete'), permission: `fleet-ops delete ${resource}`, danger: true });

        const allowed = items.filter((item) => this.abilities.can(item.permission));
        const firstDanger = allowed.findIndex((item) => item.danger);
        if (firstDanger > 0) {
            allowed.splice(firstDanger, 0, { separator: true, id: 'separator' });
        }
        return allowed;
    }

    focus = (row) => {
        if (row.kind === 'area') {
            this.geofence.focusServiceArea(row.model);
        } else {
            this.geofence.focusZone(row.model);
        }
    };

    toggle = (row, event) => {
        event?.stopPropagation();
        if (row.kind === 'area') {
            this.geofence.toggleServiceAreaVisibility(row.model);
        } else {
            this.geofence.toggleZoneVisibility(row.model);
        }
    };

    addZone = (row, event) => {
        event?.stopPropagation();
        this.geofence.createZone(row.model);
    };

    @action registerPanel(element) {
        this.#panel = element;
    }

    /**
     * On the canvas the panel sits in the screen's bottom left corner, as far in as the
     * dock: it keeps below the dock, however tall the dock is (`--fleetops-dock-clearance`).
     */
    @action clearDock(element) {
        this.#clearing = element;
        window.addEventListener('resize', this.measureDock);
        this.measureDock();
    }

    measureDock = () => {
        const element = this.#clearing;
        if (!element) {
            return;
        }
        const dock = document.querySelector('.fb-dock');
        if (!dock || dock.classList.contains('is-right')) {
            element.style.removeProperty('--fleetops-dock-clearance');
            return;
        }
        element.style.setProperty('--fleetops-dock-clearance', `${Math.round(dock.getBoundingClientRect().bottom) + 12}px`);
    };

    @action openMenu(row, event) {
        event?.stopPropagation();
        if (this.menu?.row.key === row.key) {
            return this.closeMenu();
        }

        this.#menuAnchor = event?.currentTarget ?? null;
        this.menu = { row };
        document.addEventListener('mousedown', this.onOutside, true);
        document.addEventListener('keydown', this.onMenuKeydown);
    }

    @action closeMenu() {
        if (this.menu) {
            this.menu = null;
        }
        this.#menuAnchor = null;
        this.#unlistenMenu();
    }

    /**
     * Sets the menu under its ⋯, or over it when the room below (down to the taskbar)
     * is too short and there is room above, then focuses its first item.
     */
    @action placeMenu(element) {
        const panel = this.#panel?.getBoundingClientRect();
        const anchor = this.#menuAnchor?.getBoundingClientRect?.();
        if (panel && anchor) {
            const height = element.offsetHeight;
            const limit = bottomLimit();
            const below = anchor.bottom + MENU_GAP;
            const above = anchor.top - MENU_GAP - height;
            const top = below + height > limit && above >= MENU_GAP ? above : below;
            element.style.top = `${Math.round(top - panel.top)}px`;
        }
        element.querySelector('[role="menuitem"]')?.focus();
    }

    @action runMenuItem(item) {
        const row = this.menu?.row;
        this.closeMenu();
        if (!row) return;

        const isArea = row.kind === 'area';
        switch (item.id) {
            case 'edit':
                return isArea ? this.geofence.editServiceAreaDetails(row.model) : this.geofence.editZoneDetails(row.model);
            case 'boundary':
                return isArea ? this.geofence.editServiceArea(row.model) : this.geofence.editZone(row.model);
            case 'zone':
                return this.geofence.createZone(row.model);
            case 'delete':
                return isArea ? this.geofence.deleteServiceArea(row.model) : this.geofence.deleteZone(row.model);
        }
    }

    onOutside = (event) => {
        if (!event.target?.closest?.('[data-test-service-areas-actions], [data-test-service-areas-menu], [data-test-layers-area-menu]')) {
            this.closeMenu();
        }
    };

    onMenuKeydown = (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            this.closeMenu();
        }
    };

    #unlistenMenu() {
        document.removeEventListener('mousedown', this.onOutside, true);
        document.removeEventListener('keydown', this.onMenuKeydown);
    }
}

/** The lowest a menu may reach: the top of the canvas taskbar, or the window's bottom. */
function bottomLimit() {
    const taskbar = document.querySelector('.fb-taskbar')?.getBoundingClientRect();
    return (taskbar?.height ? taskbar.top : window.innerHeight) - MENU_GAP;
}

function capitalize(text) {
    return String(text).charAt(0).toUpperCase() + String(text).slice(1);
}
