import Controller, { inject as controller } from '@ember/controller';
import { getOwner } from '@ember/application';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { task } from 'ember-concurrency';
import { colorForId, routeColorForStatus, routeStyleForStatus } from '../../../../utils/route-colors';
import { buildRoutePointMarkerPresentation, buildRoutePointsFromPayload, describeRoutePoint } from '../../../../utils/route-visualization';
import { orderStopCard } from '../../../../utils/marker-card-content';
import { orderDetailsChips, orderDetailsCrumbs } from '../../../../utils/orders-canvas-context';
import { exclusiveLayers } from '../../../../utils/canvas-shell';
import { OrderDispatch } from '../../../../utils/order-dispatch';
import { trackingPath } from '../../../../components/tracking-page';

/** The order window's width on the canvas (X3); the details template's `@sheetWidth`. */
const ORDER_SHEET_WIDTH = 720;

/** Backdrop owner of an open order's map: only its route, stops and driver show while it is requested. */
export const ORDER_DETAILS_BACKDROP_OWNER = 'fleet-ops:order-details';
const ORDER_DETAILS_ROUTE = 'console.fleet-ops.operations.orders.index.details';

export default class OperationsOrdersIndexDetailsController extends Controller {
    @controller('operations.orders.index') index;
    @service('universe/menu-service') menuService;
    @service orderActions;
    @service orderSocketEvents;
    @service mapManager;
    @service leafletLayerVisibilityManager;
    @service hostRouter;
    @service universe;
    @service sidebar;
    @service orderPresentation;
    @service abilities;
    @service canvasShell;
    @service fetch;
    @service notifications;
    @service intl;
    @service workspace;
    @tracked routingControl;
    @tracked routingCompleted = false;
    @tracked realtimeOrderPublicId = null;
    @tracked proofReloadToken = 0;

    /** True while the window showing this order is minimized: the map is everyone's again until it comes back. */
    mapSuspended = false;
    /** The tag of the route this controller last drew (or is drawing). */
    #drawnRouteTag = null;
    #windowListeners = null;

    get routePoints() {
        return buildRoutePointsFromPayload(this.model?.payload);
    }

    get routeMarkerFactory() {
        const routeColor = colorForId(this.model.public_id ?? this.model.id ?? 'order-route');

        return (_waypoint, index) => {
            const routePoint = this.routePoints[index];
            const { label } = describeRoutePoint(routePoint, routeColor);
            // Read again whenever it is shown: the stop's times come in after the route is drawn.
            return buildRoutePointMarkerPresentation(routePoint, routeColor, { card: () => orderStopCard(this.intl, routePoint, label, this.model) });
        };
    }

    get routeMarkerWaypoints() {
        return this.routePoints.map(({ place }) => [place.latitude, place.longitude]);
    }

    get routeStatus() {
        return this.model.status ?? 'created';
    }

    get routePolylineOptions() {
        const color = routeColorForStatus(this.routeStatus);
        const styles = routeStyleForStatus(this.routeStatus, color);

        return {
            color,
            weight: styles.at(-1)?.weight ?? 4,
            opacity: styles.at(-1)?.opacity ?? 0.85,
            styles,
        };
    }

    get routeControlTag() {
        return this.model?.public_id ? `order-details:${this.model.public_id}` : null;
    }

    get routingControlOptions() {
        return {
            tag: this.routeControlTag,
            color: this.routePolylineOptions.color,
            status: this.routeStatus,
            markerWaypoints: this.routeMarkerWaypoints,
            polylineOptions: this.routePolylineOptions,
            createMarker: this.routeMarkerFactory,
            onRouteFound: this.handleRoutingComplete,
            onRoutingError: this.handleRoutingComplete,
            fitOptions: this.routeFitOptions,
        };
    }

    /** On the canvas the whole route fits in the part of the map the order's window leaves in view. */
    get routeFitOptions() {
        if (!this.canvasShell.usesBackdrop) {
            return {};
        }
        // Keep at least 160px of map between the paddings, or the map cannot fit anything at all.
        const left = 110;
        const right = Math.max(40, Math.min(ORDER_SHEET_WIDTH + 150, window.innerWidth - left - 160));
        return { paddingTopLeft: [left, 100], paddingBottomRight: [right, 120] };
    }

    get tabs() {
        const registeredTabs = this.menuService.getMenuItems('fleet-ops:component:order:details');
        return [
            {
                route: 'operations.orders.index.details.index',
                // Pass the order explicitly: without it the link's href is generated from whatever
                // transition is in flight, and leaving for a shallower route throws in the router.
                model: this.model?.public_id,
                label: 'Overview',
                icon: 'folder-open',
            },
            // K1: on the canvas, the order's changes and comments in one feed.
            ...(this.canvasShell.isCanvas
                ? [
                      {
                          route: 'operations.orders.index.details.activity',
                          model: this.model?.public_id,
                          label: 'Activity',
                          icon: 'comments',
                      },
                  ]
                : []),
            ...(isArray(registeredTabs) ? registeredTabs : []),
        ];
    }

    /** True when the order reached a terminal activity (default or configured lifecycle). */
    get isClosed() {
        const status = this.model.status;
        const lifecycle = this.model.order_config?.meta?.lifecycle;
        if (!lifecycle) {
            return status === 'canceled';
        }

        // Matches OrderConfig::getTerminalActivityCodes(): `terminal` plus the configured completed and canceled codes.
        const terminal = [...(Array.isArray(lifecycle.terminal) ? lifecycle.terminal : []), lifecycle.completed, lifecycle.canceled].filter(Boolean);
        return status === 'canceled' || terminal.includes(status);
    }

    get actionButtons() {
        const isHidden = (id) => this.orderPresentation.isHidden(this.model, 'actions', id);
        const canvasItems = this.canvasMenuItems;

        return [
            // Quick dispatch: a created order that has not been dispatched yet, after a confirmation.
            this.orderActions.canQuickDispatch(this.model) && !isHidden('dispatch')
                ? {
                      id: 'dispatch',
                      type: 'primary',
                      size: 'sm',
                      icon: 'paper-plane',
                      text: this.intl.t('order.actions.dispatch'),
                      permission: 'fleet-ops dispatch order',
                      onClick: () => this.orderActions.dispatch(this.model, { onFinish: () => this.refresh.perform() }),
                  }
                : null,
            // X3: on the canvas, Update activity is a button of its own beside the ⋯ menu.
            this.canvasShell.isCanvas && !isHidden('update-activity')
                ? {
                      id: 'update-activity',
                      size: 'sm',
                      icon: 'signal',
                      text: 'Update activity',
                      disabled: this.isClosed,
                      permission: 'fleet-ops update order',
                      onClick: () => this.orderActions.updateActivity(this.model, { onFinish: this.handleActivityModalFinish }),
                  }
                : null,
            {
                items: [
                    {
                        id: 'edit-order-details',
                        text: 'Edit details',
                        icon: 'pencil',
                        disabled: this.isClosed,
                        permission: 'fleet-ops update order',
                        fn: () => this.orderActions.editOrderDetails(this.model),
                    },
                    this.canvasShell.isCanvas
                        ? null
                        : {
                              id: 'update-activity',
                              text: 'Update activity',
                              icon: 'signal',
                              disabled: this.isClosed,
                              permission: 'fleet-ops update order',
                              fn: () =>
                                  this.orderActions.updateActivity(this.model, {
                                      onFinish: this.handleActivityModalFinish,
                                  }),
                          },
                    ...canvasItems.route,
                    ...canvasItems.driver,
                    {
                        id: this.model.has_driver_assigned ? 'unassign-driver' : 'assign-driver',
                        text: this.model.has_driver_assigned ? 'Unassign driver' : 'Assign driver',
                        icon: this.model.has_driver_assigned ? 'user-xmark' : 'edit',
                        permission: 'fleet-ops assign-driver-for order',
                        disabled: this.model.has_driver_assigned ? !this.model.hasActiveStatus || !this.model.driver_assigned : !this.model.hasActiveStatus,
                        fn: () => (this.model.has_driver_assigned ? this.orderActions.unassignDriver(this.model) : this.orderActions.assignDriver(this.model)),
                    },
                    ...canvasItems.ping,
                    this.orderActions.canOfferAgain(this.model)
                        ? {
                              id: 'offer-again',
                              text: 'Offer again',
                              icon: 'arrows-rotate',
                              permission: 'fleet-ops dispatch order',
                              fn: () => this.orderActions.offerAgain(this.model),
                          }
                        : null,
                    ...canvasItems.divider,
                    {
                        id: 'view-label',
                        text: 'View order label',
                        icon: 'file-invoice',
                        permission: 'fleet-ops view order',
                        fn: () => this.orderActions.viewLabel(this.model),
                    },
                    ...canvasItems.share,
                    {
                        separator: true,
                    },
                    {
                        id: 'listen-to-socket-channel',
                        text: 'Listen to socket channel',
                        icon: 'headphones',
                        fn: () => this.hostRouter.transitionTo('console.developers.sockets.view', `order.${this.model.public_id}`),
                    },
                    {
                        id: 'view-metadata',
                        text: 'View metadata',
                        icon: 'table',
                        fn: () => this.orderActions.viewMetadata(this.model),
                    },
                    {
                        separator: true,
                    },
                    {
                        id: 'cancel',
                        text: 'Cancel order',
                        icon: 'ban',
                        class: 'text-danger',
                        disabled: this.isClosed,
                        permission: 'fleet-ops cancel order',
                        fn: () => this.orderActions.cancel(this.model),
                    },
                    {
                        id: 'delete',
                        text: 'Delete order',
                        icon: 'trash',
                        class: 'text-danger',
                        permission: 'fleet-ops delete order',
                        fn: () =>
                            this.orderActions.delete(this.model, {
                                taskOptions: {
                                    callback: () => {
                                        this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
                                    },
                                },
                            }),
                    },
                ]
                    .filter(Boolean)
                    .filter((item) => !item.id || !isHidden(item.id))
                    .filter((item, index, items) => !(item.separator && (index === 0 || items[index - 1]?.separator))),
            },
        ]
            .filter(Boolean)
            .map((actionButton) => (actionButton.items ? { ...actionButton, items: this.permittedMenuItems(actionButton.items) } : actionButton));
    }

    /**
     * What the ⋯ menu adds on the canvas, by group: the route, the driver and sharing. The
     * classic layout has these on its own panels. With no driver yet, the menu's own Assign
     * driver opens the same modal, so Reassign shows only once there is one to replace.
     */
    get canvasMenuItems() {
        if (!this.canvasShell.isCanvas) {
            return { route: [], driver: [], ping: [], divider: [], share: [] };
        }

        const order = this.model;
        const open = !this.isClosed;
        const hasDriver = Boolean(order.has_driver_assigned || order.driver_assigned);
        const when = (condition, item) => (condition ? [item] : []);

        return {
            route: [
                ...when(open, {
                    id: 'edit-route',
                    text: 'Edit route',
                    icon: 'route',
                    permission: 'fleet-ops update order',
                    fn: () => this.orderActions.editRoute(order),
                }),
                ...when(open && new OrderDispatch(order).stops.length > 2, {
                    id: 'optimize-route',
                    text: 'Optimize route',
                    icon: 'wand-magic-sparkles',
                    permission: 'fleet-ops optimize order',
                    fn: () => this.orderActions.optimizeOrderRoutes([order]),
                }),
                { separator: true },
            ],
            driver: when(open && order.has_driver_assigned, {
                id: 'reassign-driver',
                text: 'Reassign driver',
                icon: 'user-pen',
                permission: 'fleet-ops assign-driver-for order',
                fn: () => this.orderActions.assignDriver(order),
            }),
            ping: when(open && hasDriver, {
                id: 'ping-driver',
                text: 'Ping app',
                icon: 'bell',
                disabled: this.pingDriver.isRunning,
                fn: () => this.pingDriver.perform(),
            }),
            divider: [{ separator: true }],
            share: when(Boolean(order.tracking), {
                id: 'tracking-link',
                text: 'Copy tracking link',
                icon: 'link',
                fn: () => this.copyTrackingLink(),
            }),
        };
    }

    @task *pingDriver() {
        try {
            yield this.fetch.post(`orders/${this.model.id}/ping-driver`);
            this.notifications.success('Driver app ping sent.');
        } catch (error) {
            this.notifications.error(error?.message ?? 'Unable to ping the driver app.');
        }
    }

    async copyTrackingLink() {
        const url = `${window.location.origin}${trackingPath(null, this.model.tracking)}`;
        try {
            await navigator.clipboard.writeText(url);
            this.notifications.success('Tracking link copied.');
        } catch {
            this.notifications.info(url);
        }
    }

    /**
     * The panel header dropdown renders `items` as-is and ignores `permission`, so items the
     * user is not permitted to use are removed here, along with any separators left dangling.
     */
    permittedMenuItems(items = []) {
        const permitted = items.filter((item) => !item.permission || this.abilities.can(item.permission));
        const result = permitted.reduce((list, item) => {
            if (item.separator && (list.length === 0 || list[list.length - 1].separator)) {
                return list;
            }

            list.push(item);
            return list;
        }, []);

        if (result.length && result[result.length - 1].separator) {
            result.pop();
        }

        return result;
    }

    @action handleActivityModalFinish(options) {
        this.refresh.perform();

        if (options?.proofCreated) {
            this.proofReloadToken++;
        }
    }

    @task *refresh() {
        yield this.refreshDetails();
    }

    /**
     * Reload only the order details route. A bare `hostRouter.refresh()` re-runs every route
     * from the application down (console, the engine's application `beforeModel`, the orders
     * list), so a socket event during navigation leaves a slow refresh in flight.
     */
    async refreshDetails() {
        try {
            await getOwner(this).lookup('route:operations.orders.index.details').refresh();
        } catch (error) {
            // A refresh superseded by a newer transition is expected, not an error.
            if (error?.name !== 'TransitionAborted') {
                throw error;
            }
        }
    }

    handleRoutingComplete = () => {
        this.routingCompleted = true;
    };

    async setupRealtime() {
        const currentOrderPublicId = this.model?.public_id;
        if (!currentOrderPublicId) {
            return;
        }

        if (this.realtimeOrderPublicId && this.realtimeOrderPublicId !== currentOrderPublicId) {
            this.orderSocketEvents.stop({ public_id: this.realtimeOrderPublicId });
        }

        this.realtimeOrderPublicId = currentOrderPublicId;

        this.orderSocketEvents.start(
            this.model,
            async (_msg, { reloadable }) => {
                if (reloadable) {
                    await this.refreshDetails();
                }
            },
            { debounceMs: 250 }
        );
    }

    async syncRoutingControl() {
        this.routingCompleted = false;
        this.teardownRoutingControls();

        const tag = this.routeControlTag;
        this.#drawnRouteTag = tag;
        const control = await this.mapManager.addRoutingControl(this.model.routeWaypoints, this.routingControlOptions);

        // Closed, minimized or on to another order while the route was computed: it is not wanted any more.
        if (control && this.#drawnRouteTag !== tag) {
            this.mapManager.removeRoutingControl(control);
            return;
        }

        this.routingControl = control;

        if (!this.routingControl) {
            this.routingCompleted = true;
        }
    }

    /**
     * The map shows only this order: its route and stops (the routing control) and
     * its driver, live. On the canvas that is an exclusive backdrop request, which
     * sets aside the orders map's drivers and vehicles and every place until it is
     * released (details closed, the window minimized, another tab focused). Switching
     * to another order requests again under the same owner, so it swaps in place.
     */
    syncMapContext() {
        if (this.canvasShell.usesBackdrop) {
            const driver = this.model?.driver_assigned;
            this.canvasShell.requestLayers(ORDER_DETAILS_BACKDROP_OWNER, {
                layers: exclusiveLayers({ driverIds: [driver?.id, driver?.public_id] }),
                route: ORDER_DETAILS_ROUTE,
            });
            return;
        }

        this.leafletLayerVisibilityManager.hideCategory('drivers');
        this.leafletLayerVisibilityManager.showModelLayer(this.model.driver_assigned);
    }

    releaseMapContext() {
        this.canvasShell.releaseLayers?.(ORDER_DETAILS_BACKDROP_OWNER);
    }

    /**
     * Minimizing the window that shows this order gives the map back (its route
     * comes off, every marker returns); restoring it puts the order back on.
     * Focusing another tab leaves the details route, which tears down as usual.
     */
    listenToWindow() {
        const workspace = this.workspace;
        if (this.#windowListeners || typeof workspace?.on !== 'function') {
            return;
        }

        const isShown = (tab) => !tab || tab === workspace.activeTab;
        const minimized = (tab) => {
            if (isShown(tab) && this.isDetailsRouteCurrent && !this.mapSuspended) {
                this.mapSuspended = true;
                this.teardownRoutingControls();
                this.releaseMapContext();
            }
        };
        const restored = (tab) => {
            if (isShown(tab) && this.mapSuspended) {
                this.mapSuspended = false;
                if (this.isDetailsRouteCurrent && this.model) {
                    this.syncRoutingControl();
                    this.syncMapContext();
                }
            }
        };

        workspace.on('window.minimized', minimized);
        workspace.on('window.restored', restored);
        this.#windowListeners = { minimized, restored };
    }

    stopListeningToWindow() {
        const listeners = this.#windowListeners;
        if (listeners && typeof this.workspace?.off === 'function') {
            this.workspace.off('window.minimized', listeners.minimized);
            this.workspace.off('window.restored', listeners.restored);
        }
        this.#windowListeners = null;
        this.mapSuspended = false;
    }

    teardownRoutingControls() {
        // Opening another order swaps the model first, so the route on the map may be the last order's.
        if (this.#drawnRouteTag && this.#drawnRouteTag !== this.routeControlTag) {
            this.mapManager.clearRoutingControlsByTag(this.#drawnRouteTag);
        }
        this.#drawnRouteTag = null;

        if (this.routeControlTag) {
            this.mapManager.clearRoutingControlsByTag(this.routeControlTag);
        } else if (this.routingControl) {
            this.mapManager.removeRoutingControl(this.routingControl);
        }

        this.routingControl = undefined;
        this.routingCompleted = false;
    }

    teardownRealtime() {
        if (this.realtimeOrderPublicId) {
            this.orderSocketEvents.stop({ public_id: this.realtimeOrderPublicId });
            this.realtimeOrderPublicId = null;
        }
    }

    /** Canvas layout: Fleet-Ops › Orders › <tracking number>, with the order's status chips. */
    syncCanvasContext() {
        this.canvasShell.setContext(orderDetailsCrumbs(this.intl.t('menu.orders'), this.model), orderDetailsChips(this.model));
    }

    /** Whether the order details route is still the current one (the session starts after the order reloads). */
    get isDetailsRouteCurrent() {
        const current = this.hostRouter?.currentRouteName;
        return typeof current !== 'string' || current.startsWith('console.fleet-ops.operations.orders.index.details');
    }

    async setupDetailsSession() {
        // Closed before the order finished loading: the next page owns the map, the layout and the context bar.
        if (!this.isDetailsRouteCurrent) {
            return;
        }

        // Switching the index to its map view resets the context bar to the index's, so the order's goes on after.
        this.index.changeLayout('map');
        this.syncCanvasContext();
        this.listenToWindow();
        await this.setupRealtime();

        // Minimized while it reloaded (a socket refresh): the map stays everyone's until the window comes back.
        if (this.mapSuspended || !this.isDetailsRouteCurrent) {
            return;
        }

        // Isolate the order on the map first: drawing its route waits for the map, which on a cold load is still starting.
        this.syncMapContext();
        await this.syncRoutingControl();
    }
}
