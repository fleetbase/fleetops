import ContactActionsService from './contact-actions';
import { PANEL_DEFAULTS, registeredPanelTabs } from '../utils/context-panel';

export default class CustomerActionsService extends ContactActionsService {
    constructor() {
        super(...arguments);
        this.initialize('contact', {
            defaultAttributes: { type: 'customer', status: 'active' },
            registryResource: 'customer',
            exportOptions: { exportEndpoint: 'contacts/export?type=customer', title: this.intl.t('customer.export-title') },
            importOptions: { importEndpoint: 'contacts/import?type=customer', title: this.intl.t('customer.import-title') },
        });
    }

    transition = {
        view: (customer) => this.transitionTo('management.customers.index.details', customer),
        edit: (customer) => this.transitionTo('management.customers.index.edit', customer),
        create: () => this.transitionTo('management.customers.index.new'),
    };

    panel = {
        create: (attributes = {}, options = {}) => {
            const customer = this.createNewInstance(attributes);
            return this.resourceContextPanel.open({
                content: 'customer/form',
                title: this.intl.t('common.create-a-new-resource', { resource: this.intl.t('resource.customer')?.toLowerCase() }),
                useDefaultSaveTask: true,
                saveOptions: {
                    callback: this.refresh,
                },
                customer,
                ...options,
            });
        },
        edit: (customer, options = {}) => {
            return this.resourceContextPanel.open({
                content: 'customer/form',
                title: this.intl.t('common.edit-resource-name', { resourceName: customer.name }),
                useDefaultSaveTask: true,
                customer,
                ...options,
            });
        },
        view: (customer, options = {}) => {
            return this.resourceContextPanel.open({
                registry: this.detailsRegistry,
                customer,
                title: customer?.name,
                header: 'contact/panel-header',
                actionButtons: this.panelActionButtons(customer),
                tabs: [
                    { key: 'overview', label: this.intl.t('common.overview'), component: 'customer/details' },
                    ...this.ordersPanelTab,
                    ...registeredPanelTabs(this.menuService, 'fleet-ops:component:customer:details').filter((tab) => !tab.permission || this.abilities.can(tab.permission)),
                ],
                ...PANEL_DEFAULTS,
                ...options,
            });
        },
    };

    modal = {
        create: (attributes = {}, options = {}, saveOptions = {}) => {
            const customer = this.createNewInstance(attributes);
            return this.modalsManager.show('modals/resource', {
                resource: customer,
                title: this.intl.t('common.create-a-new-resource', { resource: this.intl.t('resource.customer')?.toLowerCase() }),
                acceptButtonText: this.intl.t('common.create-resource', { resource: this.intl.t('resource.customer') }),
                component: 'customer/form',
                confirm: (modal) => this.modalTask.perform(modal, 'saveTask', customer, { refresh: true, ...saveOptions }),
                ...options,
            });
        },
        edit: (customer, options = {}, saveOptions = {}) => {
            return this.modalsManager.show('modals/resource', {
                resource: customer,
                title: this.intl.t('common.edit-resource-name', { resourceName: customer.name }),
                acceptButtonText: this.intl.t('common.save-changes'),
                saveButtonIcon: 'save',
                component: 'customer/form',
                confirm: (modal) => this.modalTask.perform(modal, 'saveTask', customer, { refresh: true, ...saveOptions }),
                ...options,
            });
        },
        view: (customer, options = {}) => {
            return this.modalsManager.show('modals/resource', {
                resource: customer,
                title: customer.name,
                component: 'customer/details',
                ...options,
            });
        },
    };

    /** A first address becomes the customer's primary one; later ones are saved beside it. */
    addAddress(customer) {
        if (!customer.has_place) {
            return this.createPlace(customer);
        }

        return this.placeActions.modal.create(
            {},
            {},
            {
                callback: async (place) => {
                    try {
                        await this.fetch.put(`places/${place.id}`, { place: { owner_uuid: customer.id, owner_type: 'fleet-ops:contact' } });
                        await customer.reload();
                    } catch (error) {
                        this.notifications.serverError(error);
                    }
                },
            }
        );
    }

    /** Start an order with this customer filled in. */
    async createOrder(customer) {
        await this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.new');

        const order = this.orderCreation.order;
        if (!order) {
            return;
        }

        const { id, public_id, name, email, phone, photo_url } = customer;
        const record = this.store.push({
            data: { id, type: 'customer-contact', attributes: { uuid: id, public_id, name, email, phone, photo_url, type: 'customer', customer_type: 'contact' } },
        });
        order.setProperties({ customer: record, customer_uuid: id, customer_type: 'fleet-ops:contact' });
    }
}
