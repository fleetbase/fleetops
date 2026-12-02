import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * Adding, renewing or correcting one vehicle paper: the file on the left, what it says
 * on the right, the number field named by its kind. Opened from the vehicle's Papers tab
 * (Vehicle::Details::Documents). `@options.form` is a PaperForm; `@options.confirm` saves it.
 */
export default class ModalsVehiclePaperFormComponent extends Component {
    get form() {
        return this.args.options.form;
    }

    @action decline(...params) {
        this.form?.discard();
        return this.args.onDecline?.(...params);
    }
}
