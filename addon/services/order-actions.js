import ResourceActionService, { service } from '@fleetbase/ember-core/services/resource-action';
import { action, get } from '@ember/object';
import config from 'ember-get-config';
import { isArray } from '@ember/array';
import { debug } from '@ember/debug';
import { task } from 'ember-concurrency';
import { format } from 'date-fns';
import { rescheduleOrders, dayFrom } from '../utils/reschedule-orders';

export default class OrderActionsService extends ResourceActionService {
    @service store;
    @service orderPresentation;
    modelNamePath = 'tracking';

    constructor() {
        super(...arguments);
        this.initialize('order', {
            defaultAttributes: {
                meta: {},
            },
        });
    }

    createNewInstance(attributes = {}) {
        const payload = attributes.payload ?? this.store.createRecord('payload');

        return super.createNewInstance({ ...attributes, payload });
    }

    transition = {
        view: (order) => this.transitionTo('operations.orders.index.details', order),
        edit: (order) => this.transitionTo('operations.orders.index.edit', order),
        create: () => this.transitionTo('operations.orders.index.new'),
    };

    panel = {
        create: (attributes = {}, options = {}) => {
            const order = this.createNewInstance(attributes);
            return this.resourceContextPanel.open({
                content: 'order/form',
                title: this.intl.t('common.create-a-new-resource', { resource: this.intl.t('resource.order') }),
                saveOptions: {
                    callback: this.refresh,
                },
                useDefaultSaveTask: true,
                order,
                ...options,
            });
        },
        edit: (order, options = {}) => {
            return this.resourceContextPanel.open({
                content: 'order/form',
                title: this.intl.t('common.edit-resource-name', { resourceName: order.tracking }),
                useDefaultSaveTask: true,
                order,
                ...options,
            });
        },
        view: (order, options = {}) => {
            return this.resourceContextPanel.open({
                registry: this.detailsRegistry,
                order,
                tabs: [
                    {
                        label: this.intl.t('common.overview'),
                        component: 'order/details',
                    },
                ],
                ...options,
            });
        },
    };

    modal = {
        create: (attributes = {}, options = {}, saveOptions = {}) => {
            const order = this.createNewInstance(attributes);
            return this.modalsManager.show('modals/resource', {
                resource: order,
                title: this.intl.t('common.create-a-new-resource', { resource: this.intl.t('resource.order') }),
                acceptButtonText: this.intl.t('common.create-resource', { resource: this.intl.t('resource.order') }),
                component: 'order/form',
                confirm: (modal) => this.modalTask.perform(modal, 'saveTask', order, { refresh: true, ...saveOptions }),
                ...options,
            });
        },
        edit: (order, options = {}, saveOptions = {}) => {
            return this.modalsManager.show('modals/resource', {
                resource: order,
                title: this.intl.t('common.edit-resource-name', { resourceName: order.tracking }),
                acceptButtonText: this.intl.t('common.save-changes'),
                saveButtonIcon: 'save',
                component: 'order/form',
                confirm: (modal) => this.modalTask.perform(modal, 'saveTask', order, { refresh: true, ...saveOptions }),
                ...options,
            });
        },
        view: (order, options = {}) => {
            return this.modalsManager.show('modals/resource', {
                resource: order,
                title: order.tracking,
                component: 'order/details',
                ...options,
            });
        },
    };

    @task *saveRoute(order, saveOptions = {}) {
        const { payload } = order;

        try {
            const updatedOrder = yield this.fetch.patch(
                `orders/route/${order.id}`,
                {
                    pickup: payload.pickup,
                    dropoff: payload.dropoff,
                    return: payload.return,
                    waypoints: this.#serializeWaypoints(payload.waypoints),
                },
                {
                    normalizeToEmberData: true,
                    normalizeModelType: 'order',
                }
            );

            if (saveOptions?.closePanel === true) {
                this.resourceContextPanel.close(saveOptions.overlay.id);
            }

            if (saveOptions?.refresh === true) {
                yield this.hostRouter.refresh();
            }

            return updatedOrder;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Saves a whole route, as `routeInput` gives it. */
    /** What may be changed in an order at its status, and why not the rest. */
    editRules(order) {
        return this.fetch.get(`orders/${order.id}/edit`);
    }

    /** Everything changed in its form, in one save. */
    saveEdit(order, input) {
        return this.fetch.post(`orders/${order.id}/edit`, input);
    }

    putRoute(order, input) {
        return this.fetch.patch(`orders/route/${order.id}`, input);
    }

    @action cancel(order, options = {}) {
        this.modalsManager.confirm({
            title: this.intl.t('order.prompts.cancel-title'),
            body: this.intl.t('order.prompts.cancel-body'),
            acceptButtonText: this.intl.t('order.actions.cancel-order'),
            acceptButtonType: 'danger',
            acceptButtonIcon: 'ban',
            order,
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.fetch.patch('orders/cancel', { order: order.id });
                    order.set('status', 'canceled');
                    this.notifications.success(this.intl.t('order.prompts.cancel-success', { orderId: order.tracking }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            ...options,
        });
    }

    /**
     * Whether the order can be dispatched straight from the orders table or the details panel:
     * it is still `created` and has not been dispatched yet.
     */
    canQuickDispatch(order) {
        return Boolean(order && order.status === 'created' && !order.dispatched && !order.dispatched_at && order.canBeDispatched);
    }

    @action dispatch(order, options = {}) {
        this.modalsManager.confirm({
            title: this.intl.t('order.prompts.dispatch-title'),
            body: this.intl.t('order.prompts.dispatch-body'),
            acceptButtonScheme: 'primary',
            acceptButtonText: this.intl.t('order.actions.dispatch-order'),
            acceptButtonIcon: 'paper-plane',
            order,
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.fetch.patch('orders/dispatch', { order: order.id });
                    order.set('status', 'dispatched');
                    this.notifications.success(this.intl.t('order.prompts.dispatch-success', { orderId: order.tracking }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            ...options,
        });
    }

    /**
     * Whether the order can be offered to nearby drivers again: an adhoc order that was
     * dispatched and still has no driver, and has not ended.
     */
    canOfferAgain(order) {
        return Boolean(order?.adhoc && order?.dispatched && !order?.has_driver_assigned && !['canceled', 'completed'].includes(order?.status));
    }

    /**
     * Offer an adhoc order to nearby drivers again, after nobody took it. Says how many
     * drivers were offered it.
     */
    @action offerAgain(order, options = {}) {
        this.modalsManager.confirm({
            title: this.intl.t('order.prompts.offer-again-title'),
            body: this.intl.t('order.prompts.offer-again-body'),
            acceptButtonScheme: 'primary',
            acceptButtonText: this.intl.t('order.actions.offer-again'),
            acceptButtonIcon: 'arrows-rotate',
            order,
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    const { offered } = await this.fetch.post(`orders/${order.id}/offer-again`);
                    const count = Number(offered) || 0;
                    if (count > 0) {
                        this.notifications.success(this.intl.t('order.prompts.offer-again-success', { orderId: order.tracking, count }));
                    } else {
                        this.notifications.warning(this.intl.t('order.prompts.offer-again-none', { orderId: order.tracking }));
                    }
                    // The "no driver found" outcome is cleared on the server; show the order as it now is.
                    if (typeof order.reload === 'function') {
                        await order.reload().catch(() => {});
                    }
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            ...options,
        });
    }

    /**
     * Move the selected orders to another day (and time): each keeps its own time of day unless
     * one is set for all, and its time window moves with it. Orders on a route for their old
     * day leave it (the scheduler's endpoint). See utils/reschedule-orders.
     */
    @action bulkReschedule(selected = []) {
        const orders = [...new Set([...(isArray(selected) ? selected : []), ...(this.tableContext?.getSelectedRows?.() ?? [])])].filter(Boolean);
        if (!orders.length) return;
        let choice = null;

        return this.modalsManager.show('modals/bulk-reschedule-orders', {
            title: this.intl.t('orchestrator.reschedule.title', { count: orders.length }),
            acceptButtonText: this.intl.t('orchestrator.reschedule.apply', { count: orders.length }),
            acceptButtonIcon: 'calendar-check',
            acceptButtonScheme: 'primary',
            acceptButtonDisabled: true,
            orders,
            day: dayFrom(1),
            onChange: (next) => {
                choice = next;
                this.modalsManager.setOption('acceptButtonDisabled', !next);
            },
            confirm: async (modal) => {
                if (!choice) return;
                modal.startLoading();
                const { done, failed } = await rescheduleOrders(this.fetch, orders, choice);
                const day = format(new Date(`${choice.day}T12:00:00`), 'EEE d MMM');
                if (failed.length) {
                    this.notifications.warning(this.intl.t('orchestrator.reschedule.partly', { done: done.length, failed: failed.length, day }));
                    modal.stopLoading();
                    return;
                }
                this.notifications.success(this.intl.t('orchestrator.reschedule.done', { count: done.length, day }));
                this.tableContext?.untoggleSelectAll?.();
                modal.done();
                try {
                    await this.hostRouter.refresh();
                } catch (error) {
                    debug('Could not refresh the orders after rescheduling: ' + error?.message);
                }
            },
        });
    }

    @action bulkCancel(selected = []) {
        selected = [...(isArray(selected) ? selected : []), ...this.tableContext.getSelectedRows()];
        if (!selected) return;

        return this.crud.bulkAction('cancel', selected, {
            acceptButtonText: this.intl.t('common.bulk-cancel-resource', { resource: this.intl.t('resource.orders') }),
            acceptButtonScheme: 'danger',
            acceptButtonIcon: 'ban',
            actionPath: 'orders/bulk-cancel',
            actionMethod: 'PATCH',
            resolveModelName: (model) => `${model.get('tracking_number.tracking_number')} - ${model.get('public_id')}`,
            withSelected: (orders) => {
                orders.forEach((order) => {
                    order.set('status', 'canceled');
                });
            },
            onSuccess: async () => {
                this.tableContext.untoggleSelectAll();
                await this.hostRouter.refresh();
            },
        });
    }

    @action bulkDispatch(selected = []) {
        selected = [...(isArray(selected) ? selected : []), ...this.tableContext.getSelectedRows()];
        if (!selected) return;

        return this.crud.bulkAction('dispatch', selected, {
            acceptButtonText: this.intl.t('order.actions.dispatch-orders'),
            acceptButtonScheme: 'magic',
            acceptButtonIcon: 'rocket',
            actionPath: 'orders/bulk-dispatch',
            actionMethod: 'POST',
            resolveModelName: (model) => `${model.get('tracking_number.tracking_number')} - ${model.get('public_id')}`,
            withSelected: (orders) => {
                orders.forEach((order) => {
                    order.set('status', 'dispatched');
                });
            },
            onSuccess: async () => {
                this.tableContext.untoggleSelectAll();
                await this.hostRouter.refresh();
            },
        });
    }

    @action bulkAssignDriver(selected = []) {
        selected = [...(isArray(selected) ? selected : []), ...this.tableContext.getSelectedRows()];
        if (!selected) return;

        const updateFetchParams = (key, value) => {
            const current = this.modalsManager.getOption('fetchParams') ?? {};
            const next = value === undefined ? Object.fromEntries(Object.entries(current).filter(([k]) => k !== key)) : { ...current, [key]: value };

            this.modalsManager.setOption('fetchParams', next);
        };

        return this.crud.bulkAction('assign driver', selected, {
            template: 'modals/bulk-assign-driver',
            acceptButtonText: this.intl.t('order.actions.assign-driver-to-orders'),
            acceptButtonScheme: 'magic',
            acceptButtonIcon: 'user-plus',
            acceptButtonDisabled: true,
            actionPath: 'orders/bulk-assign-driver',
            actionMethod: 'PATCH',
            driverAssigned: null,
            notifyDriver: true,
            fetchParams: {},
            resolveModelName: (model) => `${model.get('tracking_number.tracking_number')} - ${model.get('public_id')}`,
            selectDriver: (driver) => {
                this.modalsManager.setOptions({
                    driverAssigned: driver,
                    acceptButtonDisabled: driver ? false : true,
                });

                updateFetchParams('driver', driver?.id);
            },
            toggleNotifyDriver: (checked) => {
                this.modalsManager.setOption('notifyDriver', checked);
                updateFetchParams('silent', !checked);
            },
            withSelected: (orders) => {
                const driverAssigned = this.modalsManager.getOption('driverAssigned');
                orders.forEach((order) => {
                    order.set('driver_assigned', driverAssigned);
                });
            },
            onSuccess: async () => {
                this.tableContext.untoggleSelectAll();
                await this.hostRouter.refresh();
            },
        });
    }

    @action optimizeOrderRoutes(selected = []) {
        // The orders given, else the orders table's selection (an order's own page has no table).
        const given = isArray(selected) ? selected : [];
        const orders = given.length ? given : this.tableContext.table ? this.tableContext.getSelectedRows() : [];
        if (!orders.length) return;

        return this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index.new', {
            queryParams: {
                // The routes page reads their public ids, comma separated.
                selectedOrders: orders.map((order) => order.public_id).join(','),
            },
        });
    }

    @action editRoute(order) {
        this.resourceContextPanel.open({
            content: 'order/route-editor',
            title: this.intl.t('order.actions.edit-order-route'),
            panelContentClass: 'py-2 px-4',
            resource: order,
            saveTask: this.saveRoute,
            saveDisabled: false,
            saveOptions: {
                closePanel: true,
                refresh: true,
            },
        });
    }

    @action updateActivity(order, options = {}) {
        return this.modalsManager.show('modals/update-order-activity', {
            title: this.intl.t('order.actions.update-order-activity'),
            order: order,
            acceptButtonText: this.intl.t('order.actions.submit-new-activity'),
            ...options,
        });
    }

    @action editOrderDetails(order, options = {}) {
        options = options === null ? {} : options;

        // Orders with a presentation profile are edited in the profiled order form, not the fixed modal.
        if (this.orderPresentation.profileFor(order)) {
            return this.panel.edit(order, options);
        }

        this.modalsManager.show('modals/order-form', {
            title: this.intl.t('order.actions.edit-order-details'),
            acceptButtonText: this.intl.t('common.save-changes'),
            acceptButtonIcon: 'save',
            setOrderFacilitator: (model) => {
                order.set('facilitator', model);
                order.set('facilitator_type', `fleet-ops:${model.facilitator_type}`);
                order.set('driver', null);

                if (model) {
                    this.modalsManager.setOptions('driversQuery', {
                        facilitator: model.id,
                    });
                }
            },
            setOrderCustomer: (model) => {
                order.set('customer', model);
                order.set('customer_type', `fleet-ops:${model.customer_type}`);
            },
            setDriver: (driver) => {
                order.set('driver_assigned', driver);
                if (driver && driver.vehicle) {
                    order.set('vehicle_assigned', driver.vehicle);
                }

                if (!driver) {
                    order.set('driver_assigned_uuid', null);
                }
            },
            setVehicle: (vehicle) => {
                order.set('vehicle_assigned', vehicle);
                if (!vehicle) {
                    order.set('vehicle_assigned_uuid', null);
                }
            },
            scheduleOrder: (dateInstance) => {
                order.scheduled_at = dateInstance;
            },
            driversQuery: {},
            order,
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await order.save();
                    this.notifications.success(options.successNotification || this.intl.t('fleet-ops.operations.orders.index.view.update-success', { orderId: order.public_id }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
            decline: () => {
                order.payload.rollbackAttributes();
                this.modalsManager.done();
            },
            ...options,
        });
    }

    /**
     * Gives the order to a driver, a vehicle or a facilitator (or takes it from them, with null),
     * saving nothing else of it. `relation` is `driver_assigned`, `vehicle_assigned` or
     * `facilitator`; `record` is the one the order shows afterwards.
     */
    async assign(order, relation, record, type = null) {
        await this.fetch.put(
            `orders/${order.id}`,
            { [`${relation}_uuid`]: record?.id ?? null, ...(record && type ? { [`${relation}_type`]: type } : {}) },
            { normalizeToEmberData: true, normalizeModelType: 'order' }
        );
        // The answer leaves out what is no longer there.
        order.set(relation, record ?? null);
    }

    @action async assignDriver(order) {
        if (order.canLoadDriver) {
            await order.loadDriver();
        }

        this.modalsManager.show(`modals/order-assign-driver`, {
            title: order.driver_assigned_uuid ? this.intl.t('order.actions.change-driver') : this.intl.t('order.actions.assign-driver'),
            acceptButtonText: this.intl.t('common.save-changes'),
            order,
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await order.save();
                    this.notifications.success(this.intl.t('order.prompts.assign-driver-success', { driverName: order.driver_assigned?.name, orderId: order.tracking }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                    modal.stopLoading();
                }
            },
        });
    }

    @action unassignDriver(order, options = {}) {
        if (!order.driver_assigned) return this.notifications.warning(this.intl.t('order.prompts.no-driver-assigned-error'));

        this.modalsManager.confirm({
            title: this.intl.t('order.prompts.unassign-driver-title', { driverName: order.driver_assigned.name }),
            body: this.intl.t('order.prompts.unassign-driver-body'),
            order,
            confirm: async (modal) => {
                modal.startLoading();

                order.setProperties({
                    driver_assigned: null,
                    driver_assigned_uuid: null,
                });

                try {
                    await order.save();
                    this.notifications.success(this.intl.t('order.prompts.unassign-driver-success'));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                } finally {
                    modal.stopLoading();
                }
            },
            ...options,
        });
    }

    @action viewMetadata(order, options = {}) {
        this.modalsManager.show('modals/view-metadata', {
            title: this.intl.t('order.fields.order-metadata'),
            acceptButtonText: this.intl.t('common.done'),
            hideDeclineButton: true,
            metadata: order.meta,
            ...options,
        });
    }

    @action editMetadata(order, options = {}) {
        this.modalsManager.show('modals/edit-metadata', {
            title: this.intl.t('order.actions.edit-order-metadata'),
            acceptButtonText: this.intl.t('common.save-changes'),
            acceptButtonIcon: 'save',
            actionsWrapperClass: 'px-3',
            metadata: order.meta,
            onChange: (meta) => {
                order.set('meta', meta);
            },
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await order.save();
                    this.notifications.success(this.intl.t('common.field-saved', { field: this.intl.t('common.metadata') }));
                    modal.done();
                } catch (error) {
                    this.notifications.serverError(error);
                } finally {
                    modal.stopLoading();
                }
            },
            ...options,
        });
    }

    /** Every stop's label, or every item's, in one file: `what` is `stops` or `items`. */
    @action viewEveryLabel(order, what) {
        return this.viewLabel(order, { title: what === 'stops' ? 'Labels of the stops' : 'Labels of the items', every: what });
    }

    /**
     * Sends a photo as proof of a stop, or of the whole order when there is no `subject`.
     *
     * @returns {Promise<Object>} the proof
     */
    async uploadProof(order, subject, file, { receivedBy = '', remarks = 'Verified by Photo' } = {}) {
        const headers = this.fetch.getHeaders();
        delete headers['Content-Type'];
        const url = [get(config, 'API.host'), get(config, 'API.namespace'), `orders/${order.id}/capture-photo`, subject].filter(Boolean).join('/');
        const response = await file.upload(url, {
            data: receivedBy ? { remarks: `Received by ${receivedBy}`, 'data[received_by]': receivedBy } : { remarks },
            headers,
            withCredentials: true,
        });
        const body = await response.json();
        return body.proof ?? body.data ?? body;
    }

    @action async viewLabel(order, { title, every } = {}) {
        // render dialog to display label within
        this.modalsManager.show(`modals/order-label`, {
            title: title ?? this.intl.t('order.fields.order-label'),
            modalClass: 'modal-xl',
            acceptButtonText: this.intl.t('common.done'),
            hideDeclineButton: true,
            order,
        });

        try {
            // load the pdf label from base64
            // eslint-disable-next-line no-undef
            const fileReader = new FileReader();
            const { data: pdfStream } = await this.fetch.get(`orders/label/${order.public_id}?format=base64${every ? `&every=${every}` : ''}`);
            // eslint-disable-next-line no-undef
            const base64 = await fetch(`data:application/pdf;base64,${pdfStream}`);
            const blob = await base64.blob();
            // load into file reader
            fileReader.onload = (event) => {
                const data = event.target.result;
                this.modalsManager.setOption('data', data);
            };
            fileReader.readAsDataURL(blob);
        } catch (err) {
            this.notifications.error(this.intl.t('order.prompts.failed-to-load-order-label'));
            debug('Error loading order label data: ' + err.message);
        }
    }

    // ── Import orders ─────────────────────────────────────────────────────
    // Opens the three-step orchestrator import modal. Accepts an optional
    // onImportComplete callback that is called after a successful import.
    @action importOrders(options = {}) {
        return this.modalsManager.show('modals/orchestrator-import', {
            title: this.intl.t('orchestrator.import-orders'),
            modalClass: 'modal-xl fleetops-order-import',
            modalHeaderClass: 'import-modal-header',
            hideAcceptButton: true,
            onImportComplete: options.onImportComplete ?? this.refresh,
            onImportTemplate: options.onImportTemplate,
            ...options,
        });
    }

    #serializeWaypoints(waypoints = []) {
        if (!waypoints) return [];

        waypoints = typeof waypoints.toArray === 'function' ? waypoints.toArray() : Array.from(waypoints);
        return waypoints.map((waypoint) => {
            const json = waypoint.serialize();
            // if place is serialized just send it back
            if (json.place) return json;

            // set id for place_uuid
            json.place_uuid = waypoint.place ? waypoint.place.id : waypoint.place_uuid;
            return json;
        });
    }
}
