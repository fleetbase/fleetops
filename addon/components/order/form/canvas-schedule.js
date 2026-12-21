import OrderFormDetailsComponent from './details';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { format, isToday, isValid } from 'date-fns';
import { kmBetween, moveToDay, timeOnDay } from '../../../utils/route-plan';
import { pointOf } from '../../../utils/map-in-view';
import { itemTotals } from '../../../utils/item-quantity';
import { driverSkills } from '../../../utils/fleet-ops-options';

const CANDIDATES = 3;
const SEARCH_METRES = 25000;

export function clock(value) {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? format(date, 'HH:mm') : '';
}

/**
 * F1 · Who takes it, and when: the nearest drivers, the vehicle and whether the load fits it;
 * then the dispatch time, the delivery window and the rules a driver must meet.
 *
 * `@section`, `@onToggle(section)`: which of its two sections is open. `@startsAt`: the first stop.
 */
export default class OrderFormCanvasScheduleComponent extends OrderFormDetailsComponent {
    @service store;
    @service carrierDispatch;
    @tracked nearby = [];
    @tracked isChoosing = false;

    get driver() {
        return this.args.resource.driver_assigned ?? null;
    }

    get vehicle() {
        return this.args.resource.vehicle_assigned ?? null;
    }

    vehicleName(vehicle) {
        return vehicle?.displayName ?? vehicle?.display_name ?? vehicle?.plate_number ?? null;
    }

    /** The carrier chosen for the order instead of a driver of one's own. */
    get carrier() {
        return this.carrierDispatch.chosenFor(this.args.resource);
    }

    get driverLine() {
        if (this.carrier) {
            return `${this.carrier.carrierName} · ${this.carrier.serviceName}`;
        }
        return [this.driver?.name, this.vehicleName(this.vehicle)].filter(Boolean).join(' · ') || 'No driver yet';
    }

    /** The nearest drivers to the first stop, with the chosen one among them. */
    get candidates() {
        const chosen = this.driver;
        const list = this.nearby.filter(({ driver }) => driver.id !== chosen?.id).slice(0, chosen ? CANDIDATES - 1 : CANDIDATES);
        const own = chosen ? [this.nearby.find(({ driver }) => driver.id === chosen.id) ?? this.candidateFor(chosen)] : [];
        return [...own, ...list].map((entry) => ({ ...entry, isChosen: entry.driver.id === chosen?.id }));
    }

    candidateFor(driver) {
        const from = pointOf(driver);
        const to = pointOf(this.args.startsAt);
        const km = from && to ? kmBetween([from.lat, from.lng], [to.lat, to.lng]) : null;
        return {
            driver,
            km,
            distance: km === null ? null : `${km.toFixed(1)} km away`,
            line: [driver.vehicle_name, driver.current_job_id || driver.current_job_uuid ? 'On a job' : driver.online ? 'Free' : 'Offline'].filter(Boolean).join(' · '),
            initials: String(driver.name ?? '')
                .split(/\s+/)
                .slice(0, 2)
                .map((part) => part.charAt(0).toUpperCase())
                .join(''),
        };
    }

    @task({ restartable: true }) *findNearby() {
        const point = pointOf(this.args.startsAt);
        if (!point) {
            this.nearby = [];
            return;
        }
        try {
            const drivers = yield this.store.query('driver', { nearby: `${point.lat},${point.lng}`, radius: SEARCH_METRES, limit: 10 });
            this.nearby = [...drivers].map((driver) => this.candidateFor(driver)).sort((a, b) => (a.km ?? Infinity) - (b.km ?? Infinity));
        } catch {
            this.nearby = [];
        }
    }

    @action chooseDriver(driver) {
        this.isChoosing = false;
        if (!driver) {
            this.clearDriver();
            return;
        }
        // one's own driver takes it: no carrier
        this.carrierDispatch.choose(this.args.resource, null);
        this.selectDriver.perform(driver);
    }

    @action clearDriver() {
        this.isChoosing = false;
        this.args.resource.set('driver_assigned', null);
        this.args.resource.set('vehicle_assigned', null);
    }

    @action setVehicle(vehicle) {
        this.args.resource.set('vehicle_assigned', vehicle ?? null);
    }

    @action toggleChoosing() {
        this.isChoosing = !this.isChoosing;
    }

    /** What the items weigh against what the vehicle carries; null when either is not known. */
    get load() {
        const { kg } = itemTotals(this.args.resource.payload?.entities);
        const capacity = Number(this.vehicle?.payload_capacity);
        if (!kg || !Number.isFinite(capacity) || capacity <= 0) {
            return null;
        }
        const percent = Math.round((kg / capacity) * 100);
        return { line: `${Number(kg.toFixed(1)).toLocaleString()} of ${capacity.toLocaleString()} kg`, percent: Math.min(100, percent), isOver: percent > 100 };
    }

    // Schedule and rules

    get day() {
        return this.args.resource.scheduled_at ?? new Date();
    }

    get earliest() {
        return clock(this.args.resource.time_window_start);
    }

    get latest() {
        return clock(this.args.resource.time_window_end);
    }

    get scheduleLine() {
        const { scheduled_at: scheduled, required_skills: skills } = this.args.resource;
        const date = scheduled ? new Date(scheduled) : null;
        const when = date && isValid(date) ? format(date, isToday(date) ? "'Today' HH:mm" : 'd MMM HH:mm') : this.args.isDispatched ? 'Now' : null;
        const window = this.earliest || this.latest ? `${this.earliest || '…'}–${this.latest || '…'}` : null;
        const skill = [...(skills ?? [])][0];
        return [when, window, skill ? (driverSkills.find(({ value }) => value === (skill.value ?? skill))?.label ?? null) : null].filter(Boolean).join(' · ') || 'Not set';
    }

    /** The typed times stay the times they were, on the new day. */
    @action setScheduledAt(value) {
        super.setScheduledAt(value);
        if (!value) {
            return;
        }
        const { resource } = this.args;
        for (const record of [resource, ...(resource.payload?.waypoints ?? [])]) {
            for (const key of ['time_window_start', 'time_window_end']) {
                if (record[key]) {
                    record.set(key, moveToDay(record[key], value));
                }
            }
        }
    }

    @action setTimeWindow(field, { target }) {
        this.args.resource.set(field, timeOnDay(target.value, this.day));
    }
}
