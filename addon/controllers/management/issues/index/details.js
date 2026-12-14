import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';

export default class ManagementIssuesIndexDetailsController extends Controller {
    @service hostRouter;
    @service('universe/menu-service') menuService;
    @service issueActions;

    get tabs() {
        const registeredTabs = this.menuService.getMenuItems('fleet-ops:component:issue:details');

        return [
            {
                route: 'management.issues.index.details.index',
                label: 'Overview',
            },
            ...(isArray(registeredTabs) ? registeredTabs : []),
        ];
    }

    get actionButtons() {
        return [
            {
                icon: 'pencil',
                fn: () => this.hostRouter.transitionTo('console.fleet-ops.management.issues.index.edit', this.model),
            },
            {
                id: 'more',
                icon: 'ellipsis',
                type: 'default',
                items: this.issueActions.workflowItems(this.model, () => this.refreshIssue()),
            },
        ];
    }

    refreshIssue() {
        return this.model?.reload?.();
    }
}
