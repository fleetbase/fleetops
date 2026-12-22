import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * A contact's overview: how to reach them first, then who they belong to and the orders they handle.
 *
 * Other extensions add a `fleetops-facts-block` through `fleet-ops:component:contact:details:overview`,
 * given `@resource`.
 */
export default class ContactDetailsComponent extends Component {
    @service contactActions;
    @service notifications;
    @service placeActions;
    @tracked copied = null;

    get place() {
        return this.args.resource?.belongsTo?.('place').value() ?? null;
    }

    @action async copy(name, value) {
        try {
            await navigator.clipboard.writeText(value);
            this.copied = name;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action edit() {
        this.contactActions.transition.edit(this.args.resource);
    }

    @action showOnMap() {
        this.placeActions.locate(this.place);
    }
}
