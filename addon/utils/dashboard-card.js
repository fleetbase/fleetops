import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { task } from 'ember-concurrency';
import config from '../config/environment';

/**
 * Base for the dashboard's cards (S2, C2_Dashboard): loads `endpoint` once,
 * again when the dashboard's period changes (`reload`, wired to `@metricPeriod`
 * in each template), and names engine routes from either side of the mount —
 * dashboard widgets render under the host's owner, outside the engine.
 */
export default class DashboardCardComponent extends Component {
    @service fetch;
    @tracked data = null;
    @tracked error = null;

    /**
     * The analytics endpoint, under `fleet-ops/analytics/`. Subclasses override these as
     * getters: the constructor starts the load, before a subclass's class fields are set.
     */
    get endpoint() {
        return null;
    }

    /** The full path to load from; a card that is not backed by analytics overrides it. */
    get url() {
        return `fleet-ops/analytics/${this.endpoint}`;
    }

    /** Whether the card's figures follow the dashboard's period. */
    get followsPeriod() {
        return false;
    }

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get params() {
        return this.followsPeriod ? { period: this.args.metricPeriod ?? 'today' } : {};
    }

    engineRoute(route) {
        return getOwner(this).mountPoint ? route : `${config.mountedEngineRoutePrefix}.${route}`;
    }

    @task({ restartable: true }) *load() {
        try {
            this.data = yield this.fetch.get(this.url, this.params);
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Failed to load';
        }
    }

    @action reload() {
        this.load.perform();
    }
}
