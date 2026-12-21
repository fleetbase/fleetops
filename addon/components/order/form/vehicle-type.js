import Component from '@glimmer/component';
import { action } from '@ember/object';
import { vehicleTypes } from '../../../utils/fleet-ops-options';

/** The type of vehicle an order needs: those a vehicle can be given, as drivers are matched on it. */
export default class OrderFormVehicleTypeComponent extends Component {
    get value() {
        return this.args.resource.required_vehicle_type || '';
    }

    /** One typed before there was a list is kept. */
    get options() {
        const { value } = this;
        return !value || vehicleTypes.some((type) => type.value === value) ? vehicleTypes : [{ label: value, value }, ...vehicleTypes];
    }

    @action choose({ target }) {
        this.args.resource.required_vehicle_type = target.value || null;
    }
}
