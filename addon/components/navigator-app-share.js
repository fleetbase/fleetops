import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Share with drivers (NV3): sends the Navigator link to some or all of this organization's
 * drivers, by email where the driver has one and by text otherwise (`navigator/share-link`,
 * up to 200 drivers). Moved here from System admin, where it already acted on the admin's
 * own organization.
 */
export default class NavigatorAppShareComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked isOpen = false;
    @tracked selectedDrivers = [];
    @tracked lastShare;

    get hasSelectedDrivers() {
        return this.selectedDrivers.length > 0;
    }

    @action toggle() {
        this.isOpen = !this.isOpen;
    }

    @action addDriver(driver) {
        if (!driver || this.selectedDrivers.some((selected) => selected.id === driver.id)) {
            return;
        }
        this.selectedDrivers = [...this.selectedDrivers, driver];
    }

    @action removeDriver(driver) {
        this.selectedDrivers = this.selectedDrivers.filter((selected) => selected.id !== driver.id);
    }

    @task *sendToSelected() {
        yield this.share.perform({ drivers: this.selectedDrivers.map((driver) => driver.id) });
    }

    @task *sendToAll() {
        yield this.share.perform({ all: true });
    }

    @task *share(body) {
        try {
            const result = yield this.fetch.post('fleet-ops/navigator/share-link', body);
            const sent = result?.sent?.length ?? 0;
            const failed = result?.failed?.length ?? 0;

            this.lastShare = result;
            this.selectedDrivers = [];

            if (sent > 0) {
                this.notifications.success(this.intl.t('navigator-app-link.sent', { count: sent }));
            }
            if (failed > 0) {
                this.notifications.warning(this.intl.t('navigator-app-link.not-sent', { count: failed }));
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
