import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action, get } from '@ember/object';
import { scheduleOnce } from '@ember/runloop';
import { buildIdentityStub } from '../../../utils/identity-cell-resource';
import relationValue from '../../../utils/relation-value';
import { ORDERS_BACKDROP_OWNER, ORDERS_INDEX_ROUTE, ORDERS_MAP_LAYERS, ordersChips, ordersCrumbs } from '../../../utils/orders-canvas-context';

export default class OperationsOrdersIndexController extends Controller {
    @service orderActions;
    @service carrierDispatch;
    @service orderPresentation;
    @service driverActions;
    @service vehicleActions;
    @service store;
    @service orderSocketEvents;
    @service leafletMapManager;
    @service mapDrawer;
    @service orderListOverlay;
    @service fetch;
    @service intl;
    @service canvasShell;
    @service geofence;
    @service abilities;
    @service hostRouter;
    @service workspace;
    @service sampleData;

    /** query params */
    @tracked queryParams = this.orderActions.queryParamsFor([
        'page',
        'limit',
        'sort',
        'query',
        'public_id',
        'internal_id',
        'payload',
        'tracking_number',
        'facilitator',
        'customer',
        'driver',
        'vehicle',
        'pickup',
        'dropoff',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
        'scheduled_at',
        'status',
        'type',
        'without_driver',
        'bulk_query',
        'layout',
        'drawerOpen',
        'drawerTab',
        'orderPanelOpen',
    ]);
    @tracked page = 1;
    @tracked limit;
    @tracked sort = '-created_at';
    @tracked public_id;
    @tracked internal_id;
    @tracked tracking;
    @tracked facilitator;
    @tracked customer;
    @tracked driver;
    @tracked vehicle;
    @tracked payload;
    @tracked pickup;
    @tracked dropoff;
    @tracked updated_by;
    @tracked created_by;
    @tracked created_at;
    @tracked updated_at;
    @tracked scheduled_at;
    @tracked without_driver;
    @tracked status;
    @tracked type;
    @tracked orderConfig;
    @tracked boardOrderConfigs = [];
    boardOrderConfigsRequested = false;
    @tracked bulkSearchValue = '';
    /** The orders the "Send to a carrier" window is open for. */
    @tracked carrierOrders = null;

    constructor() {
        super(...arguments);
        // whether a carrier can be booked decides what the rows' menus offer
        this.carrierDispatch.loadUsable();
    }
    @tracked bulk_query = '';
    @tracked _layout = 'map';

    /**
     * The `layout` query param. A change that arrives through the URL alone (the
     * taskbar returning to a saved `?layout=table`, back/forward) does not run
     * `setupController`, so setting it re-syncs the canvas once the render settles.
     */
    get layout() {
        return this._layout;
    }

    set layout(value) {
        if (value === this._layout) {
            return;
        }
        this._layout = value;
        scheduleOnce('afterRender', this, this.syncCanvasOnIndex);
    }

    /** Syncs the canvas unless an order sheet is open: the sheet owns the crumbs then. */
    syncCanvasOnIndex() {
        if (this.isDestroying || this.isDestroyed) {
            return;
        }
        if (String(this.hostRouter.currentRouteName).startsWith(`${ORDERS_INDEX_ROUTE}.details`)) {
            return;
        }
        this.syncCanvas();
    }

    /** action buttons */
    get actionButtons() {
        const buttons = this.tableActionButtons;
        if (!this.canvasShell.isCanvas) {
            return buttons;
        }

        // Canvas (C2_Table): "New" lives in the view switch pill, and the card header
        // keeps compact icon buttons, each named by its tooltip.
        return buttons.filter((button) => button.id !== 'create').map((button) => (button.text ? { ...button, text: undefined, helpText: button.text, wrapperClass: undefined } : button));
    }

    get tableActionButtons() {
        return [
            {
                id: 'refresh',
                icon: 'refresh',
                onClick: this.orderActions.refresh,
                helpText: this.intl.t('common.refresh'),
            },
            {
                id: 'create',
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.orderActions.transition.create,
                permission: 'fleet-ops create order',
            },
            {
                id: 'export',
                text: this.intl.t('common.export'),
                icon: 'long-arrow-up',
                iconClass: 'rotate-icon-45',
                wrapperClass: 'hidden md:flex',
                onClick: this.orderActions.export,
                permission: 'fleet-ops export order',
            },
            {
                id: 'import-orders',
                text: this.intl.t('common.import'),
                icon: 'file-import',
                wrapperClass: 'hidden md:flex',
                onClick: () => this.orderActions.importOrders({ onImportComplete: this.orderActions.refresh }),
                permission: 'fleet-ops import order',
            },
        ];
    }

    /** An order's actions: the table's row menu and the canvas active orders panel (Q2). */
    get rowActions() {
        return this.withPresentationProfile([
            {
                id: 'view',
                label: this.intl.t('common.view-resource', { resource: this.intl.t('resource.order') }),
                icon: 'eye',
                fn: this.viewOrder,
                permission: 'fleet-ops view order',
            },
            {
                id: 'dispatch',
                label: this.intl.t('common.dispatch-order'),
                icon: 'paper-plane',
                fn: this.orderActions.dispatch,
                permission: 'fleet-ops dispatch order',
                isVisible: (order) => this.orderActions.canQuickDispatch(order),
            },
            {
                id: 'offer-again',
                label: this.intl.t('order.actions.offer-again'),
                icon: 'arrows-rotate',
                fn: this.orderActions.offerAgain,
                permission: 'fleet-ops dispatch order',
                isVisible: (order) => this.orderActions.canOfferAgain(order),
            },
            {
                id: 'assign-driver',
                label: this.intl.t('common.assign-driver'),
                icon: 'edit',
                fn: this.orderActions.assignDriver,
                permission: 'fleet-ops update order',
                isVisible: (order) => !order.has_driver_assigned,
            },
            {
                id: 'unassign-driver',
                label: this.intl.t('common.unassign-driver'),
                icon: 'edit',
                fn: this.orderActions.unassignDriver,
                permission: 'fleet-ops update order',
                isVisible: (order) => order.has_driver_assigned,
            },
            {
                id: 'send-to-carrier',
                label: 'Send to a carrier',
                icon: 'truck-fast',
                fn: this.sendOneToCarrier,
                permission: 'fleet-ops book-with carrier',
                isVisible: (order) =>
                    Boolean(this.carrierDispatch.usable) && !order.has_driver_assigned && !order.meta?.carrier && !['completed', 'canceled', 'cancelled'].includes(order.status),
            },
            {
                id: 'cancel',
                label: this.intl.t('common.cancel-resource', { resource: this.intl.t('resource.order') }),
                icon: 'ban',
                fn: this.orderActions.cancel,
                permission: 'fleet-ops cancel order',
            },
            {
                separator: true,
            },
            {
                id: 'delete',
                label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.order') }),
                icon: 'trash',
                fn: this.orderActions.delete,
                permission: 'fleet-ops delete order',
            },
        ]);
    }

    /** From a row's menu: that order alone, whatever else is ticked. */
    @action sendOneToCarrier(order) {
        this.carrierOrders = [order];
    }

    @action sendToCarrier(selected = []) {
        let rows = [];
        try {
            rows = this.orderActions.tableContext?.getSelectedRows?.() ?? [];
        } catch {
            // no table is on screen: only what was handed over counts
        }
        this.carrierOrders = [...new Set([...(Array.isArray(selected) ? selected : []), ...rows])];
    }

    @action closeCarrierSend() {
        this.carrierOrders = null;
        this.hostRouter.refresh?.();
    }

    /** bulk actions */
    /** Assign driver and Dispatch sit on the canvas selection bar; the rest go under More. */
    get bulkActions() {
        return [
            {
                id: 'bulk-cancel',
                label: this.intl.t('common.cancel-resource', { resource: this.intl.t('resource.orders') }),
                icon: 'ban',
                fn: this.orderActions.bulkCancel,
                permission: 'fleet-ops cancel order',
            },
            {
                id: 'bulk-reschedule',
                label: this.intl.t('orchestrator.reschedule.action'),
                icon: 'calendar-day',
                fn: this.orderActions.bulkReschedule,
                permission: 'fleet-ops schedule order',
            },
            {
                id: 'bulk-delete',
                label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.orders') }),
                icon: 'trash',
                class: 'text-red-500',
                fn: this.orderActions.bulkDelete,
                permission: 'fleet-ops delete order',
            },
            {
                id: 'bulk-send-to-carrier',
                label: 'Send to a carrier',
                icon: 'truck-fast',
                fn: this.sendToCarrier,
                permission: 'fleet-ops book-with carrier',
            },
            { separator: true },
            {
                id: 'bulk-assign-driver',
                label: this.intl.t('common.assign-drivers'),
                icon: 'user-plus',
                fn: this.orderActions.bulkAssignDriver,
                permission: 'fleet-ops assign-driver-for order',
                inline: true,
            },
            {
                id: 'bulk-dispatch',
                label: this.intl.t('common.dispatch-orders'),
                icon: 'rocket',
                fn: this.orderActions.bulkDispatch,
                permission: 'fleet-ops dispatch order',
                inline: true,
            },
        ];
    }

    /** columns */
    get columns() {
        return [
            {
                id: 'public-id',
                sticky: true,
                label: this.intl.t('column.id'),
                valuePath: 'public_id',
                cellComponent: 'table/cell/anchor',
                action: this.viewOrder,
                permission: 'fleet-ops view order',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'tracking-number-tracking-number',
                label: this.intl.t('column.tracking'),
                valuePath: 'tracking_number.tracking_number',
                // The tracking number opens the order too, as its ID does.
                cellComponent: 'table/cell/anchor',
                action: this.viewOrder,
                permission: 'fleet-ops view order',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'payload-waypoints-length',
                label: this.intl.t('column.route-type'),
                valuePath: 'payload.waypoints.length',
                cellComponent: 'cell/order-route-type',
                cellClassNames: 'overflow-visible',
                resizable: true,
            },
            {
                id: 'internal-id',
                label: this.intl.t('column.internal-id'),
                valuePath: 'internal_id',
                cellComponent: 'click-to-copy',
                hidden: true,
                resizable: true,
                sortable: true,
                filterable: true,
                // Batch scanning: each scanned or pasted id becomes a chip and all of them match.
                filterComponent: 'filter/multi-input',
                filterComponentPlaceholder: this.intl.t('order.placeholders.filter-internal-id'),
            },
            {
                id: 'payload-public-id',
                label: this.intl.t('column.payload'),
                valuePath: 'payload.public_id',
                cellComponent: 'cell/payload-identity',
                resourcePath: (order) => relationValue(order, 'payload'),
                resizable: true,
                hidden: true,
                filterable: true,
                filterLabel: 'Payload ID',
                filterParam: 'payload',
                filterComponent: 'filter/string',
            },
            {
                id: 'driver-assigned',
                label: this.intl.t('column.driver-assigned'),
                cellComponent: 'cell/driver-identity',
                valuePath: 'driver_assigned',
                permission: 'fleet-ops view driver',
                action: this.driverActions.panel.view,
                resourcePath: (order) =>
                    relationValue(order, 'driver_assigned') ??
                    buildIdentityStub(order, { type: 'driver', load: () => (order.driver_assigned_uuid ? this.store.findRecord('driver', order.driver_assigned_uuid) : null) }),
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select driver for order',
                filterParam: 'driver',
                model: 'driver',
            },
            {
                id: 'carrier',
                label: 'Carrier',
                valuePath: 'meta.carrier.name',
                cellComponent: 'cell/order-carrier',
                width: 140,
                permission: 'fleet-ops list carrier',
                resizable: true,
            },
            {
                id: 'pickup-name',
                label: this.intl.t('column.pickup'),
                valuePath: 'pickupName',
                cellComponent: 'cell/place-identity',
                permission: 'fleet-ops view place',
                resourcePath: (order) => relationValue(relationValue(order, 'payload'), 'pickup') ?? buildIdentityStub(order, { type: 'place', nameKey: 'pickupName' }),
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterOptionLabel: 'address',
                filterComponentPlaceholder: 'Select order pickup location',
                filterParam: 'pickup',
                modelNamePath: 'address',
                model: 'place',
            },
            {
                id: 'dropoff-name',
                label: this.intl.t('column.dropoff'),
                valuePath: 'dropoffName',
                cellComponent: 'cell/place-identity',
                permission: 'fleet-ops view place',
                resourcePath: (order) => relationValue(relationValue(order, 'payload'), 'dropoff') ?? buildIdentityStub(order, { type: 'place', nameKey: 'dropoffName' }),
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order dropoff location',
                filterParam: 'dropoff',
                modelNamePath: 'address',
                model: 'place',
            },
            {
                id: 'customer-name',
                label: this.intl.t('column.customer'),
                valuePath: 'customer.name',
                cellComponent: 'cell/customer-identity',
                resourcePath: (order) => relationValue(order, 'customer') ?? buildIdentityStub(order, { type: order.customer_type ?? 'customer', nameKey: 'customer_name' }),
                resizable: true,
                sortable: true,
                hidden: false,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order customer',
                filterParam: 'customer',
                model: 'customer',
            },
            {
                id: 'vehicle-assigned-display-name',
                label: this.intl.t('column.vehicle-assigned'),
                cellComponent: 'cell/vehicle-identity',
                valuePath: 'vehicle_assigned.display_name',
                permission: 'fleet-ops view vehicle',
                action: this.vehicleActions.panel.view,
                resourcePath: (order) =>
                    relationValue(order, 'vehicle_assigned') ??
                    buildIdentityStub(order, {
                        type: 'vehicle',
                        name: get(order, 'vehicle_assigned.display_name'),
                        load: () => (order.vehicle_assigned_uuid ? this.store.findRecord('vehicle', order.vehicle_assigned_uuid) : null),
                    }),
                hidden: true,
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select vehicle for order',
                filterParam: 'vehicle',
                modelNamePath: 'display_name',
                model: 'vehicle',
            },
            {
                id: 'facilitator-name',
                label: this.intl.t('column.facilitator'),
                valuePath: 'facilitator.name',
                cellComponent: 'cell/facilitator-identity',
                resourcePath: (order) => relationValue(order, 'facilitator') ?? buildIdentityStub(order, { type: order.facilitator_type ?? 'facilitator', nameKey: 'facilitator_name' }),
                resizable: true,
                hidden: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select order facilitator',
                filterParam: 'facilitator',
                model: 'vendor',
            },
            {
                id: 'scheduled-at',
                label: this.intl.t('column.scheduled-at'),
                valuePath: 'scheduledAt',
                sortParam: 'scheduled_at',
                filterParam: 'scheduled_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'item-count',
                label: this.intl.t('column.items'),
                cellComponent: 'table/cell/base',
                valuePath: 'item_count',
                resizable: true,
                hidden: true,
            },
            {
                id: 'transaction-amount',
                label: this.intl.t('column.transaction'),
                cellComponent: 'table/cell/currency',
                valuePath: 'transaction_amount',
                resizable: true,
                hidden: true,
                sortable: true,
            },
            {
                id: 'type',
                label: this.intl.t('column.type'),
                valuePath: 'type',
                resizable: true,
                humanize: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/model',
                model: 'order-config',
                filterComponentPlaceholder: 'Filter by order config',
            },
            {
                id: 'status',
                label: this.intl.t('column.status'),
                valuePath: 'status',
                cellComponent: 'table/cell/status',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/multi-option',
                fetchUri: 'orders/statuses',
            },
            {
                id: 'created-at',
                label: this.intl.t('column.created-at'),
                valuePath: 'createdAt',
                sortParam: 'created_at',
                filterParam: 'created_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'updated-at',
                label: this.intl.t('column.updated-at'),
                valuePath: 'updatedAt',
                sortParam: 'updated_at',
                filterParam: 'updated_at',
                resizable: true,
                sortable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'created-by-name',
                label: this.intl.t('column.created-by'),
                valuePath: 'created_by_name',
                cellComponent: 'table/cell/user-identity',
                resourcePath: (order) => buildIdentityStub(order, { type: 'user', nameKey: 'created_by_name' }),
                resizable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select user',
                filterParam: 'created_by',
                model: 'user',
            },
            {
                id: 'updated-by-name',
                label: this.intl.t('column.updated-by'),
                valuePath: 'updated_by_name',
                cellComponent: 'table/cell/user-identity',
                resourcePath: (order) => buildIdentityStub(order, { type: 'user', nameKey: 'updated_by_name' }),
                resizable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select user',
                filterParam: 'updated_by',
                model: 'user',
            },
            {
                label: '',
                cellComponent: 'table/cell/base',
                filterParam: 'without_driver',
                filterComponent: 'filter/checkbox',
                filterLabel: 'Without Driver Assigned',
                noFilterLabel: true,
                filterable: true,
                hidden: true,
            },
            {
                id: 'row-actions',
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('common.resource-actions', { resource: this.intl.t('resource.order') }),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: this.rowActions,
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
            },
        ];
    }

    /**
     * Hides the row actions an order's presentation profile lists in `hidden.actions`, by id,
     * the same way the details panel does.
     */
    withPresentationProfile(actions) {
        return actions.map((item) => {
            if (!item.id) {
                return item;
            }

            const isVisible = item.isVisible;
            const builtInVisible = (order, ...rest) => (typeof isVisible === 'function' ? isVisible(order, ...rest) : isVisible !== false);
            return {
                ...item,
                isVisible: (order, ...rest) => !this.orderPresentation.isHidden(order, 'actions', item.id) && builtInVisible(order, ...rest),
            };
        });
    }

    /** Whether an order's details are open over the map. */
    get isOrderOpen() {
        return String(this.hostRouter.currentRouteName ?? '').startsWith(`${ORDERS_INDEX_ROUTE}.details`);
    }

    /**
     * Open an order. An order shows on the live map, which is the home tab's: from another tab (the
     * table, the board) it opens on the home tab, the other tab keeping its view.
     */
    @action viewOrder(order) {
        this.#focusHomeTab();
        return this.orderActions.transition.view(order);
    }

    /**
     * An order opening in a tab other than the home tab (by a link): it opens on the home tab's map
     * instead. The transition when it moved, else false.
     */
    moveOrderHome(order) {
        if (!order || !this.#focusHomeTab()) {
            return false;
        }
        return this.orderActions.transition.view(order) ?? true;
    }

    /**
     * A new order started in a tab other than the home tab (the table or board): the form
     * opens over the home tab's map instead, as an order does. Whether it moved.
     */
    moveNewOrderHome() {
        if (!this.#focusHomeTab()) {
            return false;
        }
        this.orderActions.transition.create();
        return true;
    }

    /** On the canvas, from a tab other than the home tab: focus the home tab. Whether it did. */
    #focusHomeTab() {
        const workspace = this.workspace;
        if (!this.canvasShell.isCanvas || typeof workspace?.isHomeTab !== 'function') {
            return false;
        }
        const tab = workspace.activeTab;
        const home = workspace.tabs?.find((open) => workspace.isHomeTab(open));
        if (!tab || !home || tab === home) {
            return false;
        }
        return Boolean(workspace.focusTab(home.id));
    }

    /** New order: over the home tab's map, wherever it was asked for. */
    @action newOrder() {
        if (!this.moveNewOrderHome()) {
            this.orderActions.transition.create();
        }
    }

    @action changeLayout(mode) {
        if (this.#changeLayoutInTabs(mode)) {
            return;
        }

        this.layout = mode;

        if (mode === 'table') {
            this.isSearchVisible = false;
        }

        this.syncCanvas();
    }

    /**
     * On the canvas the map is the home tab's, which stays on it: the table or board
     * chosen there opens in a tab of its own (or the one already on it), and the map
     * chosen in another tab goes back to the home tab. Each tab keeps its view.
     *
     * @param {String} mode
     * @returns {Boolean} Whether the change went to another tab
     */
    #changeLayoutInTabs(mode) {
        const workspace = this.workspace;
        if (!this.canvasShell.isCanvas || typeof workspace?.isHomeTab !== 'function') {
            return false;
        }

        const tab = workspace.activeTab;
        const home = workspace.tabs?.find((open) => workspace.isHomeTab(open));
        if (!tab || !home) {
            return false;
        }

        if (tab === home && mode !== 'map') {
            return Boolean(workspace.openTab(ORDERS_INDEX_ROUTE, { query: { layout: mode } }));
        }

        if (tab !== home && mode === 'map' && this.layout !== 'map') {
            return Boolean(workspace.focusTab(home.id));
        }

        return false;
    }

    /** Views for the canvas shell's floating view switch (`Layout::ViewSwitch`). */
    get canvasViews() {
        return [
            { id: 'map', label: this.intl.t('common.map'), icon: 'map' },
            { id: 'table', label: this.intl.t('common.table'), icon: 'table-list', count: this.model?.meta?.total },
            { id: 'kanban', label: this.intl.t('common.board'), icon: 'table-columns' },
        ];
    }

    /** The view switch's primary action: a new order, for users who may create one. */
    get canvasPrimaryAction() {
        if (this.abilities.cannot('fleet-ops create order')) {
            return null;
        }

        return { label: this.intl.t('common.new'), icon: 'plus', onClick: this.newOrder };
    }

    get canvasViewLabel() {
        return this.canvasViews.find((view) => view.id === this.layout)?.label;
    }

    /**
     * Canvas layout only: put the orders layers on the live map backdrop in map
     * view (and take them off in the others), and set the context bar's crumbs
     * and chips. Does nothing in the classic layout.
     */
    @action syncCanvas() {
        if (!this.canvasShell.isCanvas) {
            return;
        }

        if (this.layout === 'map') {
            this.canvasShell.requestLayers(ORDERS_BACKDROP_OWNER, { layers: ORDERS_MAP_LAYERS, mode: 'live', route: ORDERS_INDEX_ROUTE });
        } else {
            this.canvasShell.releaseLayers(ORDERS_BACKDROP_OWNER);
        }

        let chips = ordersChips(this.model);
        if (this.layout === 'kanban') {
            chips = [this.boardTypeChip, ...chips];
            this.loadBoardOrderConfigs();
        }

        this.canvasShell.setContext(ordersCrumbs(this.intl.t('menu.orders'), this.canvasViewLabel), chips);
    }

    /**
     * The board's order type filter as a context bar menu chip (canvas): the board
     * has no header of its own there (J1).
     */
    get boardTypeChip() {
        const allLabel = this.intl.t('common.all-order-types');
        const selected = this.boardOrderConfigs.find((config) => config.id === this.type);
        const select = (config) => this.selectBoardType(config);

        return {
            label: selected?.name ?? allLabel,
            tone: 'menu',
            menu: [
                { label: allLabel, checked: !selected, action: () => select(null) },
                ...this.boardOrderConfigs.map((config) => ({ label: config.name, checked: config === selected, action: () => select(config) })),
            ],
        };
    }

    /** Filters the board to one order type, or to all of them (`null`). */
    @action selectBoardType(config) {
        this.orderConfig = config ?? null;
        this.type = config?.id ?? null;
        this.syncCanvas();
    }

    /** Loads the order types for the board's filter chip once, then refreshes the context bar. */
    async loadBoardOrderConfigs() {
        if (this.boardOrderConfigsRequested) {
            return;
        }

        this.boardOrderConfigsRequested = true;
        const configs = await this.store.findAll('order-config');
        this.boardOrderConfigs = typeof configs?.toArray === 'function' ? configs.toArray() : [...(configs ?? [])];
        this.syncCanvas();
    }

    /** Take the orders layers off the backdrop (leaving the orders pages). */
    @action releaseCanvas() {
        this.canvasShell.releaseLayers(ORDERS_BACKDROP_OWNER);
    }

    @action importOrders() {
        return this.orderActions.importOrders({ onImportComplete: this.orderActions.refresh });
    }
}
