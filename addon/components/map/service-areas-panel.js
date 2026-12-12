import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';

const DEFAULT_COLOR = '#3388ff';

/**
 * `Map::ServiceAreasPanel` — the canvas "Service areas" panel (E1).
 *
 * A floating card over the live map that lists the company's service areas,
 * each with its zones indented beneath it. Choosing a row focuses it on the
 * map; the eye shows or hides it. "+ Area" draws a new service area and "+"
 * on an area draws a zone inside it, with the map's drawing toolbar. Each row's
 * ⋯ menu edits its details or its boundary, or deletes it. It opens from the
 * Layers panel's "Edit areas".
 */
export default class MapServiceAreasPanelComponent extends Component {
    @service geofence;
    @service serviceAreaActions;
    @service abilities;
    @service intl;

    /** The row whose ⋯ menu is open, and where the menu sits in the panel. */
    @tracked menu = null;

    #panel = null;

    willDestroy() {
        super.willDestroy(...arguments);
        this.#unlistenMenu();
    }

    get rows() {
        const rows = [];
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

    get menuStyle() {
        return htmlSafe(`top: ${this.menu?.top ?? 0}px`);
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

    @action openMenu(row, event) {
        event?.stopPropagation();
        if (this.menu?.row.key === row.key) {
            return this.closeMenu();
        }

        const panel = this.#panel?.getBoundingClientRect();
        const rect = event?.currentTarget?.getBoundingClientRect?.();
        this.menu = { row, top: panel && rect ? Math.round(rect.bottom - panel.top + 4) : 0 };
        document.addEventListener('mousedown', this.onOutside, true);
        document.addEventListener('keydown', this.onMenuKeydown);
    }

    @action closeMenu() {
        this.menu = null;
        this.#unlistenMenu();
    }

    @action focusMenu(element) {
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
        if (!event.target?.closest?.('[data-test-service-areas-actions], [data-test-service-areas-menu]')) {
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

function capitalize(text) {
    return String(text).charAt(0).toUpperCase() + String(text).slice(1);
}
