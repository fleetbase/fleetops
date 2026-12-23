import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import extensionTabs from '../../../../utils/extension-tabs';

export default class ManagementCustomersIndexDetailsController extends Controller {
    @service('universe/menu-service') menuService;
    @service customerActions;
    @service abilities;
    @service contactSummary;
    @service hostRouter;
    @service intl;

    get tabs() {
        return [
            {
                route: 'management.customers.index.details.index',
                label: this.intl.t('common.overview'),
                icon: 'user',
            },
            ...(this.contactSummary.canListOrders
                ? [
                      {
                          route: 'management.customers.index.details.orders',
                          label: this.intl.t('resource.orders'),
                          icon: 'box',
                          badge: this.contactSummary.orders(this.model, 'customer')?.total,
                      },
                  ]
                : []),
            ...extensionTabs(this, 'fleet-ops:component:customer:details', this.model),
        ];
    }

    get actionButtons() {
        const buttons = [
            {
                icon: 'pencil',
                fn: () => this.hostRouter.transitionTo('console.fleet-ops.management.customers.index.edit', this.model),
            },
        ];

        const accountActionButton = this.customerActions.accountActionButton(this.model);
        if (accountActionButton) {
            buttons.push(accountActionButton);
        }

        return buttons;
    }
}
