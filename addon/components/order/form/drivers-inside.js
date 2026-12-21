import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { restartableTask, timeout } from 'ember-concurrency';
import { pointOf } from '../../../utils/map-in-view';

const TYPING_MS = 400;
const MOST = 100;

/** How many drivers are within `@metres` of `@point` now, and how many of them could take an order. */
export default class OrderFormDriversInsideComponent extends Component {
    @service store;
    @tracked drivers = null;

    get line() {
        if (!pointOf(this.args.point)) {
            return 'Set the pickup first';
        }
        if (!this.drivers) {
            return this.count.isRunning ? 'Counting…' : 'Not known';
        }
        const free = this.drivers.filter((driver) => driver.online && !driver.current_job_id && !driver.current_job_uuid).length;
        const others = this.drivers.length - free;
        return this.drivers.length ? [`${free} free`, others ? `${others} busy or offline` : null].filter(Boolean).join(', ') : 'None';
    }

    @restartableTask *count() {
        const point = pointOf(this.args.point);
        const metres = Number(this.args.metres);
        if (!point || !(metres > 0)) {
            this.drivers = null;
            return;
        }
        yield timeout(TYPING_MS);
        try {
            this.drivers = [...(yield this.store.query('driver', { nearby: `${point.lat},${point.lng}`, radius: metres, limit: MOST }))];
        } catch {
            this.drivers = null;
        }
    }
}
