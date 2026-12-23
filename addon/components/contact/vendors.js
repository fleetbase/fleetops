import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import consoleRouter from '../../utils/console-router';

/**
 * The vendors a contact is personnel of, with their role there. `@hideWhenEmpty` leaves the
 * block out for someone who belongs to none.
 */
export default class ContactVendorsComponent extends Component {
    @service abilities;
    @service contactSummary;
    /** Wherever this is rendered: in the engine, or in a panel the console renders. */
    get hostRouter() {
        return consoleRouter(this);
    }

    get vendors() {
        return this.contactSummary.vendors(this.args.resource);
    }

    get isShown() {
        return this.vendors?.length > 0 || (Boolean(this.vendors) && !this.args.hideWhenEmpty);
    }

    get canOpen() {
        return this.abilities.can('fleet-ops view vendor');
    }

    @action open(vendor) {
        this.hostRouter.transitionTo('console.fleet-ops.management.vendors.index.details', vendor.public_id);
    }
}
