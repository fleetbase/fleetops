import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { colorForId } from '../../utils/route-colors';

const VEHICLE_FILTERS = ['all', 'available', 'no-driver'];
const DRIVER_FILTERS = ['all', 'online', 'offline', 'on-job'];

function clock(value) {
    const match = String(value ?? '').match(/(\d{1,2}):(\d{2})/);
    return match ? `${match[1].padStart(2, '0')}:${match[2]}` : null;
}

function skillNames(skills) {
    if (!Array.isArray(skills)) return [];
    return skills.map((skill) => (typeof skill === 'string' ? skill : (skill?.name ?? skill?.label ?? skill?.key ?? ''))).filter(Boolean);
}

function hasPosition(resource) {
    if (resource?.hasValidCoordinates === true) return true;
    const lat = parseFloat(resource?.latitude);
    const lng = parseFloat(resource?.longitude);
    return isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0);
}

function position(resource) {
    const lat = parseFloat(resource?.latitude);
    const lng = parseFloat(resource?.longitude);
    return `${lat.toFixed(4)}, ${lng.toFixed(4)}`;
}

function initials(name) {
    return (
        String(name ?? '')
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0].toUpperCase())
            .join('') || '•'
    );
}

/**
 * Orchestrator::ResourcesStep
 *
 * The canvas window's second step (O2b): the vehicles and drivers a run
 * takes. Tick boxes with Select all / None, search and filters per tab, and
 * on each row what the engine reads: position (a vehicle without one is left
 * out), driver, plate, capacity, skills, shift and where its route starts.
 *
 * @arg vehicles / drivers
 * @arg selectedVehicleIds / selectedDriverIds   - Sets of public ids
 * @arg isLoading
 * @arg startAt                                  - 'current_location' | 'home_hub'
 * @arg orderCount / runVehicleCount / runDriverCount / capacityKg
 * @arg onToggleVehicle(vehicle) / onToggleDriver(driver)
 * @arg onSetVehicles(ids) / onSetDrivers(ids) / onSetStartAt(value)
 * @arg onBack() / onNext()
 */
export default class OrchestratorResourcesStepComponent extends Component {
    @service intl;

    @tracked tab = 'vehicles';
    @tracked vehicleQuery = '';
    @tracked vehicleFilter = 'all';
    @tracked driverQuery = '';
    @tracked driverFilter = 'all';

    get isVehicles() {
        return this.tab === 'vehicles';
    }

    get filters() {
        const list = this.isVehicles ? VEHICLE_FILTERS : DRIVER_FILTERS;
        const current = this.isVehicles ? this.vehicleFilter : this.driverFilter;
        return list.map((id) => ({ id, label: this.intl.t(`orchestrator.canvas.filter-${id}`), active: current === id }));
    }

    get query() {
        return this.isVehicles ? this.vehicleQuery : this.driverQuery;
    }

    get vehicleRows() {
        const q = this.vehicleQuery.trim().toLowerCase();
        const selected = this.args.selectedVehicleIds ?? new Set();
        const startHome = this.args.startAt === 'home_hub';
        return (this.args.vehicles ?? [])
            .filter((v) => {
                if (this.vehicleFilter === 'available' && v.status !== 'available') return false;
                if (this.vehicleFilter === 'no-driver' && (v.driver?.id || v.driver_name)) return false;
                if (!q) return true;
                return [v.display_name, v.plate_number, v.call_sign, v.driver?.name, v.driver_name].some((value) =>
                    String(value ?? '')
                        .toLowerCase()
                        .includes(q)
                );
            })
            .map((v) => {
                const driverName = v.driver?.name ?? v.driver_name ?? null;
                const located = hasPosition(v);
                const weight = parseFloat(v.payload_capacity);
                const volume = parseFloat(v.payload_capacity_volume);
                const capacity = [isFinite(weight) && weight > 0 ? `${weight.toLocaleString()} kg` : null, isFinite(volume) && volume > 0 ? `${volume.toLocaleString()} m³` : null]
                    .filter(Boolean)
                    .join(' · ');
                const shiftStart = clock(v.time_window_start);
                const shiftEnd = clock(v.time_window_end);
                return {
                    vehicle: v,
                    id: v.public_id,
                    title: [v.call_sign || v.plate_number, [v.make, v.model].filter(Boolean).join(' ') || v.display_name].filter(Boolean).join(' · '),
                    status: v.status,
                    online: Boolean(v.online ?? v.driver?.online),
                    photo: v.photo_url,
                    located,
                    position: located ? position(v) : null,
                    driverName,
                    plate: v.plate_number,
                    callSign: v.call_sign,
                    capacity,
                    skills: skillNames(v.skills),
                    shift: shiftStart && shiftEnd ? `${shiftStart} – ${shiftEnd}` : null,
                    maxTasks: v.max_tasks || null,
                    startLabel: located ? (startHome ? this.intl.t('orchestrator.canvas.start-home') : this.intl.t('orchestrator.canvas.start-here')) : null,
                    selected: selected.has(v.public_id),
                };
            });
    }

    get driverRows() {
        const q = this.driverQuery.trim().toLowerCase();
        const selected = this.args.selectedDriverIds ?? new Set();
        return (this.args.drivers ?? [])
            .filter((d) => {
                if (this.driverFilter === 'online' && !d.online) return false;
                if (this.driverFilter === 'offline' && d.online) return false;
                if (this.driverFilter === 'on-job' && !(d.current_job_id || d.current_job_uuid)) return false;
                if (!q) return true;
                return [d.name, d.phone, d.email, d.vehicle_name].some((value) =>
                    String(value ?? '')
                        .toLowerCase()
                        .includes(q)
                );
            })
            .map((d) => ({
                driver: d,
                id: d.public_id,
                name: d.name ?? d.public_id,
                initials: initials(d.name),
                color: colorForId(d.vehicle_id ?? d.public_id ?? ''),
                online: Boolean(d.online),
                located: hasPosition(d),
                position: hasPosition(d) ? position(d) : null,
                vehicleName: d.vehicle_name,
                hasVehicle: Boolean(d.vehicle_id),
                phone: d.phone,
                email: d.email,
                selected: selected.has(d.public_id),
            }));
    }

    get rows() {
        return this.isVehicles ? this.vehicleRows : this.driverRows;
    }

    get selectedInView() {
        return this.rows.filter((row) => row.selected).length;
    }

    get allState() {
        const shown = this.rows.length;
        const ticked = this.selectedInView;
        return ticked === 0 ? 'none' : ticked === shown ? 'all' : 'some';
    }

    /** Ticked vehicles with no position: the engine drops them. */
    get unlocated() {
        const selected = this.args.selectedVehicleIds ?? new Set();
        const vehicles = this.args.vehicles ?? [];
        const pool = selected.size ? vehicles.filter((v) => selected.has(v.public_id)) : vehicles;
        return pool.filter((v) => !hasPosition(v)).map((v) => v.call_sign || v.plate_number || v.display_name || v.public_id);
    }

    get vehicleCount() {
        return this.args.selectedVehicleIds?.size ?? 0;
    }

    get driverCount() {
        return this.args.selectedDriverIds?.size ?? 0;
    }

    get capacityLabel() {
        const kg = this.args.capacityKg ?? 0;
        return kg ? `${Math.round(kg).toLocaleString()} kg` : null;
    }

    @action setTab(tab) {
        this.tab = tab;
    }

    @action setFilter(filter) {
        if (this.isVehicles) {
            this.vehicleFilter = filter;
        } else {
            this.driverFilter = filter;
        }
    }

    @action search(event) {
        if (this.isVehicles) {
            this.vehicleQuery = event.target.value;
        } else {
            this.driverQuery = event.target.value;
        }
    }

    @action toggleRow(row) {
        if (this.isVehicles) {
            this.args.onToggleVehicle?.(row.vehicle);
        } else {
            this.args.onToggleDriver?.(row.driver);
        }
    }

    /** Select all shown (keeping ticks hidden by the filter), or none of them. */
    @action selectAll() {
        const shown = this.rows.map((row) => row.id);
        if (this.isVehicles) {
            this.args.onSetVehicles?.([...new Set([...(this.args.selectedVehicleIds ?? []), ...shown])]);
        } else {
            this.args.onSetDrivers?.([...new Set([...(this.args.selectedDriverIds ?? []), ...shown])]);
        }
    }

    @action selectNone() {
        const shown = new Set(this.rows.map((row) => row.id));
        if (this.isVehicles) {
            this.args.onSetVehicles?.([...(this.args.selectedVehicleIds ?? [])].filter((id) => !shown.has(id)));
        } else {
            this.args.onSetDrivers?.([...(this.args.selectedDriverIds ?? [])].filter((id) => !shown.has(id)));
        }
    }

    @action toggleAll() {
        return this.allState === 'all' ? this.selectNone() : this.selectAll();
    }

    @action clearSelection() {
        this.args.onSetVehicles?.([]);
        this.args.onSetDrivers?.([]);
    }
}
