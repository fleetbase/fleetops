import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';

export default class ManagementVendorsIndexDetailsController extends Controller {
    @service hostRouter;
    @service('universe/menu-service') menuService;

    get tabs() {
        const registeredTabs = this.menuService.getMenuItems('fleet-ops:component:vendor:details');

        return [
            {
                route: 'management.vendors.index.details.index',
                label: 'Overview',
            },
            {
                route: 'management.vendors.index.details.personnel',
                label: 'Personnel',
            },
            ...(isArray(registeredTabs) ? registeredTabs : []),
        ];
    }

    @tracked actionButtons = [
        {
            icon: 'pencil',
            fn: () => this.hostRouter.transitionTo('console.fleet-ops.management.vendors.index.edit', this.model),
        },
    ];
}
