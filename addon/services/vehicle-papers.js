import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { task } from 'ember-concurrency';
import { PAPERS_ENDPOINTS } from '../utils/vehicle-papers';

/**
 * How many papers need seeing to across the fleet: ended plus missing, from
 * `GET vehicle-documents/count`. The sidebar shows it beside Maintenance › Papers and
 * hides it at nought; the papers screens ask for it again after every save.
 */
export default class VehiclePapersService extends Service {
    @service fetch;
    @service abilities;

    @tracked count = 0;

    @task({ restartable: true }) *loadCount() {
        if (this.abilities.cannot('fleet-ops view vehicle')) {
            this.count = 0;
            return;
        }

        try {
            const response = yield this.fetch.get(PAPERS_ENDPOINTS.count, {}, { namespace: 'int/v1' });
            this.count = Math.max(0, parseInt(response?.count, 10) || 0);
        } catch (error) {
            // The badge is a hint: if the count can't be read, show none rather than a wrong one.
            this.count = 0;
        }
    }

    refreshCount() {
        return this.loadCount.perform();
    }
}
