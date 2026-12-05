import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

const DEFAULT_COLOR = '#3388ff';

/**
 * `Map::ServiceAreasPanel` — the canvas "Service areas" panel (E1).
 *
 * A floating card over the live map that lists the company's service areas,
 * each with its zones indented beneath it. Choosing a row focuses it on the
 * map; the eye shows or hides it. "+ Area" draws a new service area and "+"
 * on an area draws a zone inside it, with the map's drawing toolbar. It opens
 * from the map toolbar's service areas button.
 */
export default class MapServiceAreasPanelComponent extends Component {
    @service geofence;
    @service serviceAreaActions;
    @service intl;

    get rows() {
        const rows = [];
        for (const serviceArea of Array.from(this.serviceAreaActions.serviceAreas ?? [])) {
            const zones = Array.from(serviceArea.zones ?? []);
            const hidden = this.geofence.isHidden(serviceArea);
            rows.push({
                kind: 'area',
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
}

function capitalize(text) {
    return String(text).charAt(0).toUpperCase() + String(text).slice(1);
}
