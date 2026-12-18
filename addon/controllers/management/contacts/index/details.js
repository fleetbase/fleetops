import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import extensionTabs from '../../../../utils/extension-tabs';

export default class ManagementContactsIndexDetailsController extends Controller {
    @service('universe/menu-service') menuService;
    @service contactActions;
    @service abilities;
    @service contactSummary;
    @service hostRouter;
    @service intl;

    get tabs() {
        return [
            {
                route: 'management.contacts.index.details.index',
                label: this.intl.t('common.overview'),
                icon: 'user',
            },
            ...(this.contactSummary.canListOrders
                ? [
                      {
                          route: 'management.contacts.index.details.orders',
                          label: this.intl.t('resource.orders'),
                          icon: 'box',
                          badge: this.contactSummary.orders(this.model, 'facilitator')?.total,
                      },
                  ]
                : []),
            ...extensionTabs(this, 'fleet-ops:component:contact:details', this.model),
        ];
    }

    get actionButtons() {
        const buttons = [
            {
                icon: 'pencil',
                fn: () => this.hostRouter.transitionTo('console.fleet-ops.management.contacts.index.edit', this.model),
            },
        ];

        const accountActionButton = this.contactActions.accountActionButton(this.model);
        if (accountActionButton) {
            buttons.push(accountActionButton);
        }

        return buttons;
    }
}
