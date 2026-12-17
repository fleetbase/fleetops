import OrderFormDetailsComponent from './details';
import { action } from '@ember/object';

/**
 * W1 · Driver & schedule: when it goes, the window it must land in, how urgent
 * it is, and who takes it, or that it is offered to nearby drivers (ad-hoc).
 */
export default class OrderFormCanvasScheduleComponent extends OrderFormDetailsComponent {
    get vehicleNote() {
        const driver = this.args.resource.driver_assigned;
        const vehicle = this.args.resource.vehicle_assigned;
        if (driver && vehicle) {
            return `${vehicle.displayName ?? vehicle.display_name ?? vehicle.plate_number ?? 'Vehicle'} comes with ${driver.name}`;
        }
        return null;
    }

    /** Same rule as the classic Orchestrator constraints: a time picked alone lands on the order's scheduled date. */
    @action setTimeWindow(field, value) {
        const resource = this.args.resource;
        if (!value) {
            resource[field] = null;
            return;
        }
        const picked = value instanceof Date ? value : new Date(value);
        if (isNaN(picked.getTime())) {
            resource[field] = value;
            return;
        }
        const isEpochDate = picked.getUTCFullYear() === 1970 && picked.getUTCMonth() === 0 && picked.getUTCDate() === 1;
        if (isEpochDate) {
            const raw = resource.scheduled_at ?? resource.created_at ?? new Date();
            const merged = new Date(raw instanceof Date ? raw : new Date(raw));
            merged.setHours(picked.getHours(), picked.getMinutes(), picked.getSeconds(), 0);
            resource[field] = merged;
            return;
        }
        resource[field] = picked;
    }

    @action clearDriver() {
        this.args.resource.set('driver_assigned', null);
    }
}
