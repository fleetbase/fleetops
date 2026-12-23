import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { get } from '@ember/object';
import { htmlSafe } from '@ember/template';
import { compassPoint, elapsed, readingOf, speedLabel } from '../../../utils/live-readings';

const joined = (parts) => parts.filter(Boolean).join(' · ') || null;

/**
 * `Map::MarkerCard::Label`: a marker's name and the one line that matters now. Moving: speed,
 * heading and who; stopped: for how long; offline: since when; a place: its street; a zone: where
 * it belongs.
 *
 * @arg entry  `{ type, record }`, or `{ card }`
 * @arg count  How many markers lie here, when more than one
 * @arg inline A row of the list of stacked markers
 */
export default class MapMarkerCardLabelComponent extends Component {
    @service intl;

    get record() {
        return this.args.entry.record;
    }

    /** What a marker that is no record of its own says; see utils/marker-cards. */
    get card() {
        return this.args.entry.card ?? null;
    }

    get isPlace() {
        return this.args.entry.type === 'place';
    }

    get isZone() {
        return this.args.entry.type === 'zone' || this.args.entry.type === 'service-area';
    }

    get icon() {
        if (this.card) return this.card.icon ?? null;
        if (this.isPlace) return 'location-dot';
        return this.isZone ? 'draw-polygon' : null;
    }

    get dotStyle() {
        const color = this.card?.color;
        return /^#[0-9a-f]{3,8}$/i.test(color ?? '') ? htmlSafe(`background: ${color}`) : null;
    }

    get name() {
        const { record } = this;
        if (this.card) return this.card.labelName ?? this.card.name;
        return record.displayName || record.name || record.address || record.public_id;
    }

    get tone() {
        if (this.card) return this.card.tone ?? 'off';
        if (!this.record.online) return 'off';
        return readingOf(this.record).isStopped ? 'stopped' : 'on';
    }

    get line() {
        if (this.args.count > 1) {
            return this.intl.t('live-map.card.stack', { count: this.args.count });
        }
        if (this.card) {
            return this.card.line || null;
        }
        if (this.isZone) {
            const isZone = this.args.entry.type === 'zone';
            // A zone's service area is loaded when asked for, so it is read through `get`.
            return joined([this.intl.t(isZone ? 'live-map.zone' : 'live-map.service-area'), isZone ? get(this.record, 'service_area.name') : this.record.country]);
        }
        if (this.isPlace) {
            const { street1, address } = this.record;
            const street = street1 || address;
            return street === this.name ? this.record.city : street;
        }

        const { record } = this;
        const isDriver = this.args.entry.type === 'driver';
        const reading = readingOf(record);
        const now = Date.now();

        if (!record.online) {
            const seen = elapsed(reading.at, now);
            return joined([this.intl.t('live-map.card.offline'), seen && this.intl.t(`live-map.card.seen-${seen.key}`, { count: seen.count })]);
        }

        const partner = isDriver ? record.vehicle_name || this.intl.t('live-map.card.no-vehicle') : record.driver_name || null;
        if (reading.speed === null) {
            return joined([this.intl.t('live-map.card.online'), partner]);
        }
        if (reading.isStopped) {
            const since = elapsed(reading.stoppedAt, now);
            const stopped = since && since.key !== 'now' ? this.intl.t(`live-map.card.stopped-${since.key}`, { count: since.count }) : this.intl.t('live-map.card.stopped');
            return joined([stopped, partner]);
        }

        return joined([[speedLabel(reading.speed), compassPoint(reading.heading)].filter(Boolean).join(' '), partner]);
    }
}
