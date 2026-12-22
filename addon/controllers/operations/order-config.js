import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import isModel from '@fleetbase/ember-core/utils/is-model';

export default class OperationsOrderConfigController extends Controller {
    @tracked tab = 'details';
    @tracked config;
    @tracked context;
    @tracked contextModel;
    /** What the list pane's search narrows the configs to. */
    @tracked configQuery = '';
    queryParams = ['tab', 'config', 'context', 'contextModel'];

    @action setConfigQuery(event) {
        this.configQuery = event.target.value;
    }

    /** The configs the list pane shows: those whose name or key holds the search. */
    @action visibleConfigs(configs) {
        const query = this.configQuery.trim().toLowerCase();
        const list = Array.from(configs ?? []);
        return query ? list.filter((config) => `${config.name ?? ''} ${config.key ?? ''}`.toLowerCase().includes(query)) : list;
    }

    /**
     * Handle tab change.
     *
     * @param {string} tab
     * @memberof OperationsOrderConfigController
     */
    @action onTabChanged(tab) {
        this.tab = tab;
    }

    /**
     * Handle order config change.
     *
     * @param {*} config
     * @memberof OperationsOrderConfigController
     */
    @action onConfigChanged(config) {
        this.config = isModel(config) ? config.id : null;
    }

    /**
     * Handle order config change.
     *
     * @param {*} config
     * @memberof OperationsOrderConfigController
     */
    @action onContextChanged(context, contextModel) {
        this.context = context;
        this.contextModel = contextModel;
    }
}
