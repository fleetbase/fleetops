import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { next } from '@ember/runloop';

/**
 * Settings > Sample data: what it adds, who sees it, and adding or removing it.
 * The welcome card and the sample banner use the same service.
 */
export default class SettingsSampleDataComponent extends Component {
    @service sampleData;
    @service gettingStarted;
    @service modalsManager;
    @service notifications;

    constructor() {
        super(...arguments);
        // After this render: the load changes task state that this render may already have read.
        next(this, () => {
            if (!this.isDestroying && !this.isDestroyed) {
                this.sampleData.load.perform();
            }
        });
    }

    get rows() {
        const counts = this.sampleData.added ? this.sampleData.counts : { drivers: 3, vehicles: 3, orders: 6, customers: 2 };
        return [
            { label: 'Drivers', value: counts.drivers, sub: 'They drive on the map, with no phones and no sign-in' },
            { label: 'Vehicles', value: counts.vehicles, sub: 'One for each driver' },
            { label: 'Orders', value: counts.orders, sub: 'Done, on the way, waiting and not yet assigned' },
            { label: 'Customers', value: counts.customers, sub: 'Nobody gets texts or emails' },
        ];
    }

    @action showSetup() {
        this.gettingStarted.showSetup();
        this.notifications.success('The set-up list is back, under the top bar in Fleet-Ops.');
    }

    @action async add() {
        try {
            await this.sampleData.add.perform();
            this.notifications.success('Sample data added. Open the map to watch it move.');
        } catch (error) {
            this.notifications.error('The sample data did not load. Nothing was added.');
        }
    }

    @action confirmRemove() {
        const counts = this.sampleData.counts;
        this.modalsManager.confirm({
            title: 'Remove the sample data?',
            body: `${counts.drivers} drivers, ${counts.vehicles} vehicles, ${counts.orders} orders, ${counts.customers} customers and their history go. Everything you made stays.`,
            acceptButtonText: 'Remove sample data',
            acceptButtonType: 'danger',
            declineButtonText: 'Keep it for now',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.sampleData.remove.perform();
                    this.notifications.success('Sample data removed');
                    modal.done();
                } catch (error) {
                    modal.stopLoading();
                    this.notifications.serverError(error);
                }
            },
        });
    }
}
