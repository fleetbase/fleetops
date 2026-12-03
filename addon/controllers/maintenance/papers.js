import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/** Maintenance › Papers keeps its filter, search and page in the address, so a link reopens the same view. */
export default class MaintenancePapersController extends Controller {
    queryParams = ['filter', 'query', 'page'];

    @tracked filter = 'all';
    @tracked query = '';
    @tracked page = 1;

    @action changeParams(params = {}) {
        Object.entries(params).forEach(([key, value]) => {
            this[key] = value;
        });
    }
}
