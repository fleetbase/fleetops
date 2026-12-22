import Component from '@glimmer/component';
import { action } from '@ember/object';
import { vehicleTypes } from '../../../utils/fleet-ops-options';

/**
 * The types of vehicle that can take an order: any of those chosen, or every type when none is.
 * Drivers are matched on the type of their vehicle. The order keeps them parted by commas.
 */
export default class OrderFormVehicleTypeComponent extends Component {
    get values() {
        return String(this.args.resource.required_vehicle_type ?? '')
            .split(',')
            .map((type) => type.trim())
            .filter(Boolean);
    }

    /** One typed before there was a list is kept. */
    get options() {
        const typed = this.values.filter((value) => !vehicleTypes.some((type) => type.value === value));
        return [...typed.map((value) => ({ label: value, value })), ...vehicleTypes];
    }

    get selected() {
        return this.values.map((value) => this.options.find((option) => option.value === value));
    }

    @action choose(types) {
        this.args.resource.required_vehicle_type = types.map(({ value }) => value).join(',') || null;
    }
}
