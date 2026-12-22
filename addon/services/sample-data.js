import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Sample data: a small fleet that drives on the map so a new organization can
 * see FleetOps work (server/src/Support/SampleData.php). Everything in it is
 * marked `meta.sample`; it stays until an administrator removes it.
 *
 * Adding or removing it triggers `fleet-ops.sample-data.changed`, which the live
 * map answers by loading its drivers again.
 */
export default class SampleDataService extends Service {
    @service fetch;
    @service universe;
    @service gettingStarted;
    @service leafletMapManager;
    @service currentUser;
    @service hostRouter;
    @service notifications;

    @tracked status = null;

    get added() {
        return (this.status ?? this.gettingStarted.data?.sample)?.added === true;
    }

    get counts() {
        return (this.status ?? this.gettingStarted.data?.sample)?.counts ?? { drivers: 0, vehicles: 0, orders: 0, customers: 0 };
    }

    /** Administrators add and remove it: it changes what everyone in the organization sees. */
    get canChange() {
        return Boolean(this.currentUser.isAdmin || this.currentUser.roleName === 'Administrator');
    }

    @task({ drop: true }) *load() {
        try {
            this.status = yield this.fetch.get('fleet-ops/sample-data');
        } catch {
            // The getting-started status carries the same answer.
        }
        return this.status;
    }

    /** Adds it around the map's centre, or the server's choice when there is no map. */
    @task({ drop: true }) *add() {
        const center = this.#mapCenter();
        this.status = yield this.fetch.post('fleet-ops/sample-data', center ?? {});
        this.#changed();
        return this.status;
    }

    @task({ drop: true }) *remove() {
        this.status = yield this.fetch.delete('fleet-ops/sample-data');
        this.#changed();
        return this.status;
    }

    /** The link on an empty list (E): adds the sample, then shows the list again with it. */
    @action async fillFromEmptyList() {
        try {
            await this.add.perform();
            this.notifications.success('Sample data added: 3 drivers, 3 vehicles and 6 orders, tagged Sample.');
            this.hostRouter.refresh();
        } catch {
            this.notifications.error('The sample data did not load. Nothing was added.');
        }
    }

    /** The empty lists offer it to administrators while it is not there. */
    get offerOnEmptyLists() {
        return this.canChange && !this.added;
    }

    /** Whether a record is sample data. */
    isSample(record) {
        const meta = record?.meta ?? record?.get?.('meta');
        return meta?.sample === true;
    }

    #changed() {
        this.universe.trigger('fleet-ops.sample-data.changed', this.status);
        this.gettingStarted.load.perform();
    }

    #mapCenter() {
        try {
            const center = this.leafletMapManager.map?.getCenter?.();
            if (center && Number.isFinite(center.lat) && Number.isFinite(center.lng) && !(center.lat === 0 && center.lng === 0)) {
                return { latitude: center.lat, longitude: center.lng };
            }
        } catch {
            // No map: the server places it.
        }
        return null;
    }
}
