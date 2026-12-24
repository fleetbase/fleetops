import Controller, { inject as controller } from '@ember/controller';
import { getOwner } from '@ember/application';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { cancel, later, next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import { colorForId, routeColorForStatus, routeStyleForStatus } from '../../../../utils/route-colors';
import { buildRoutePointMarkerPresentation, buildRoutePointsFromPayload, describeRoutePoint } from '../../../../utils/route-visualization';
import { orderStopCard } from '../../../../utils/marker-card-content';
import { orderDetailsChips, orderDetailsCrumbs } from '../../../../utils/orders-canvas-context';
import { exclusiveLayers } from '../../../../utils/canvas-shell';
import { OrderDispatch, humanize } from '../../../../utils/order-dispatch';
import { driverCaption, stopMarker, stopRows } from '../../../../utils/order-details';
import { stopWords } from '../../../../utils/manifest-fit';
import { drivenPart } from '../../../../utils/route-plan';
import bareRoute from '../../../../utils/bare-route';
import layoutMarkerCaptions from '../../../../utils/marker-captions';
import { MAP_OBSTACLES } from '../../../../services/map-manager';
import { trackingPath } from '../../../../components/tracking-page';

/** The order window's width on the canvas (V1), and that of a fly-out beside it with the gaps. */
const ORDER_SHEET_WIDTH = 460;
const FLYOUT_WIDTH = 372 + 24;
/** The least map worth keeping free beside both; with less, the route fits beside the window alone. */
const LEAST_MAP = 380;
const STOP_ZOOM = 16;
const ROUTE_COLOR = '#2563eb';
const DRIVEN_COLOR = '#15803d';
const MUTED_COLOR = '#64748b';
/** Windows and controls, and the live bar: no caption goes under them. */
const CAPTION_OBSTACLES = `${MAP_OBSTACLES}, .fleetops-map-hud`;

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
    /** What is open beside the order, `{ orderId, key }`; see `openFlyoutKey`. */
    @tracked flyout = null;
    /** The route being edited in the stops list: `{ orderId, optimizes }`. */
    @tracked routeEdit = null;
    /** The order being edited in place of its details: its id. */
    @tracked orderEdit = null;
    /** What was just saved, and how to take it back: `{ orderId, title, text, undo }`. */
    @tracked saved = null;
    /** A fly-out has the map. */
    @tracked isMapBorrowed = false;
    /** What the driver has behind them, as it is drawn. */
    @tracked driven = null;
    /** The map shows one stop rather than the whole route. */
    @tracked isZoomedToStop = false;

    /** True while the window showing this order is minimized: the map is everyone's again until it comes back. */
    @tracked mapSuspended = false;
    /** The tag of the route this controller last drew (or is drawing). */
    #drawnRouteTag = null;
    #drawnRoute = null;
    #windowListeners = null;
    /** What the markers on the map say, to redraw them only when that changes. */
    #refit = null;
    #drivenLine = null;
    #captionedDriver = null;
    #markerSignature = null;
    #isRedrawing = false;
    #captionEvents = false;
    #shownWith = [];

    get sheetWidth() {
        return `${ORDER_SHEET_WIDTH}px`;
    }

    // -------------------------------------------------------------------------
    // What is open beside the order (V1): a fly-out of its own, or an extension's page
    // -------------------------------------------------------------------------

    /** The pages extensions add to an order, each a route below this one. */
    get extensionPages() {
        const items = this.menuService.getMenuItems('fleet-ops:component:order:details');
        return (isArray(items) ? items : []).map((item) => ({
            key: `page:${item.slug}`,
            slug: item.slug,
            view: item.view,
            label: item.label ?? item.title,
            icon: item.icon,
            route: item.route,
            permission: item.permission,
        }));
    }

    /** The page the URL names, or null on the order itself. */
    get page() {
        if (!this.canvasShell.isCanvas) {
            return null;
        }
        const current = this.hostRouter.currentRouteName;
        if (current === `${ORDER_DETAILS_ROUTE}.activity`) {
            return { key: 'activity', label: 'Activity' };
        }
        if (current !== `${ORDER_DETAILS_ROUTE}.virtual`) {
            return null;
        }
        const slug = this.hostRouter.currentRoute?.params?.slug;
        return this.extensionPages.find((page) => page.slug === slug) ?? { key: `page:${slug}`, slug, label: slug };
    }

    /** `chat`, `activity`, `comments`, `items`, `proof`, `quote`, `assign:<what>` or `stop:<key>`. Another order opens with none. */
    get openFlyoutKey() {
        const { flyout } = this;
        return flyout && flyout.orderId === this.model?.id && !this.page ? flyout.key : null;
    }

    get hasFlyout() {
        return Boolean(this.openFlyoutKey || this.page);
    }

    get showsLiveBar() {
        return this.canvasShell.usesBackdrop && !this.mapSuspended && !this.isEditingRoute && !this.isMapBorrowed;
    }

    get isEditingRoute() {
        return Boolean(this.routeEdit) && this.routeEdit.orderId === this.model?.id;
    }

    get isEditingOrder() {
        return Boolean(this.orderEdit) && this.orderEdit === this.model?.id;
    }

    get notice() {
        return this.saved?.orderId === this.model?.id ? this.saved : null;
    }

    /** The stops list becomes the editor, and the map shows the route being edited instead of the order's. */
    @action editRoute({ optimizes = false } = {}) {
        if (!this.canvasShell.isCanvas) {
            this.orderActions.editRoute(this.model);
            return;
        }
        if (this.openFlyoutKey?.startsWith('stop:')) {
            this.closeFlyout();
        }
        const { driven } = this;
        this.saved = null;
        this.routeEdit = { orderId: this.model.id, optimizes: optimizes === true };
        this.teardownRoutingControls();
        this.driven = driven;
        this.syncMapContext();
    }

    /** Its form takes the place of its details; an order type with a presentation profile shows the profile's form there. */
    @action editOrder() {
        if (!this.canvasShell.isCanvas) {
            this.orderActions.editOrderDetails(this.model);
            return;
        }
        if (this.openFlyoutKey) {
            this.closeFlyout();
        }
        if (this.page) {
            this.closePage();
        }
        this.saved = null;
        this.routeEdit = null;
        this.orderEdit = this.model.id;
    }

    @action endOrderEdit() {
        this.orderEdit = null;
    }

    @action async orderSaved(told) {
        await this.refreshDetails();
        this.endOrderEdit();
        this.say({ title: 'Changes saved.', text: told ?? null });
    }

    @action openNewOrder() {
        this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.new');
    }

    @action optimizeRoute() {
        this.editRoute({ optimizes: true });
    }

    @action endRouteEdit() {
        this.routeEdit = null;
        if (!this.mapSuspended && this.isDetailsRouteCurrent) {
            this.syncRoutingControl();
        }
    }

    /** `input` is the route as it was, for Undo. */
    @action async routeSaved(input) {
        const { model } = this;
        await this.refreshDetails();
        this.endRouteEdit();
        const driver = model.driver_assigned?.name;
        this.say({ title: 'Route saved.', text: driver ? `${driver} has the new route.` : null, undo: () => this.orderActions.putRoute(model, input) });
    }

    /** Says what was just done above the stops, with the way back from it. */
    say(notice) {
        this.saved = { orderId: this.model.id, ...notice };
    }

    @action dismissNotice() {
        this.saved = null;
    }

    @task({ drop: true }) *undoLast() {
        try {
            yield this.notice.undo();
            this.saved = null;
            yield this.refreshDetails();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** A fly-out draws something of its own on the map: the order's route makes room. False when there is no map to have. */
    @action borrowMap() {
        if (!this.canvasShell.usesBackdrop || this.mapSuspended || this.isEditingRoute) {
            return false;
        }
        if (!this.isMapBorrowed) {
            this.isMapBorrowed = true;
            this.teardownRoutingControls();
            this.syncMapContext();
        }
        return true;
    }

    @action returnMap() {
        if (this.isMapBorrowed && !this.isDestroying) {
            next(() => {
                this.isMapBorrowed = false;
                if (!this.mapSuspended && this.isDetailsRouteCurrent) {
                    this.syncRoutingControl();
                }
            });
        }
    }

    @action async addedToManifest({ before, manifest, stops }) {
        const { model } = this;
        const isDraft = manifest.status === 'draft';
        this.closeFlyout();
        await this.refreshDetails();
        this.say({
            title: `${before.manifest ? 'Moved' : 'Added'} to ${manifest.driver_name ?? 'the'}${manifest.driver_name ? '’s' : ''} manifest.`,
            text: `${humanize(stopWords(stops))}. ${isDraft ? 'It is a draft, so nobody is told yet.' : 'The driver is told.'}`,
            undo: () => this.fetch.post(`orders/${model.id}/manifest/undo`, { before }),
        });
    }

    @action openManifest(manifest) {
        this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index', { queryParams: { manifest: manifest.id, date: manifest.date } });
    }

    @action showFlyout(key, stopKey = null) {
        const wasStop = this.openFlyoutKey?.startsWith('stop:');
        this.flyout = { orderId: this.model.id, key, stopKey: typeof stopKey === 'string' ? stopKey : null };
        if (this.page) {
            this.closePage();
        }
        if (wasStop || key.startsWith('stop:')) {
            this.refreshMarkers();
        }
        this.refitRoute();
    }

    @action closeFlyout() {
        const wasStop = this.openFlyoutKey?.startsWith('stop:');
        this.flyout = null;
        if (wasStop) {
            this.refreshMarkers();
        }
        this.refitRoute();
    }

    @action toggleFlyout(key) {
        if (this.openFlyoutKey === key) {
            this.closeFlyout();
        } else if (this.page?.key === key) {
            this.closePage();
        } else {
            this.showFlyout(key);
        }
    }

    /** Opens a stop beside the order and takes the map to it. */
    @action showStop(stop) {
        this.showFlyout(`stop:${stop.key}`);
        // Once the fly-out is there: the stop goes in the middle of what it leaves in view.
        next(() => {
            if (!this.isDestroying && this.mapManager.showInView(stop.place, { zoom: STOP_ZOOM })) {
                this.isZoomedToStop = true;
            }
        });
    }

    @action toggleStop(stop) {
        if (this.openFlyoutKey === `stop:${stop.key}`) {
            this.closeFlyout();
        } else {
            this.showStop(stop);
        }
    }

    @action togglePage(page) {
        if (this.page?.key === page.key) {
            this.closePage();
            return;
        }
        this.flyout = null;
        this.hostRouter.transitionTo(`console.fleet-ops.${page.route}`, this.model.public_id, page.slug, { queryParams: { view: page.view } });
        this.refitRoute();
    }

    @action closePage() {
        this.hostRouter.transitionTo(`${ORDER_DETAILS_ROUTE}.index`, this.model.public_id);
        this.refitRoute();
    }

    /** Points a fly-out has on the map (who could take the order): the route is shown together with them. */
    @action showWith(points = []) {
        const had = this.#shownWith.length;
        this.#shownWith = points;
        if (had || points.length) {
            this.refitRoute();
        }
    }

    @action showWholeRoute() {
        this.isZoomedToStop = false;
        const route = this.routingControl?.route;
        if (route && this.#shownWith.length) {
            this.mapManager.positionWaypoints([...route.waypoints, ...this.#shownWith], this.routeFitOptions);
        } else if (route) {
            this.mapManager.positionWaypoints(route.bounds ?? route.waypoints, { ...this.routeFitOptions, isBounds: Boolean(route.bounds) });
        }
    }

    /**
     * The whole route moves to what a fly-out or the window's new size leaves of the map, once
     * that has settled. A map taken to one stop stays there.
     */
    @action refitRoute() {
        cancel(this.#refit);
        this.#refit = later(() => {
            if (!this.isDestroying && this.canvasShell.usesBackdrop && this.routingControl && !this.isZoomedToStop && !this.mapSuspended) {
                this.showWholeRoute();
                this.layoutCaptions();
            }
        }, 220);
    }

    /** The stop a fly-out was opened for. */
    get flyoutStopKey() {
        return this.openFlyoutKey ? (this.flyout.stopKey ?? null) : null;
    }

    @action updateStop(stop) {
        this.showFlyout('update', stop?.key);
    }

    @action updateActivity() {
        if (this.canvasShell.isCanvas) {
            return this.toggleFlyout('update');
        }
        return this.orderActions.updateActivity(this.model, { onFinish: this.handleActivityModalFinish });
    }

    get routePoints() {
        return buildRoutePointsFromPayload(this.model?.payload);
    }

    get routeMarkerFactory() {
        const routeColor = colorForId(this.model.public_id ?? this.model.id ?? 'order-route');
        // Only the canvas has the stops to open and room for what they say.
        const stops = this.canvasShell.isCanvas ? this.stops : [];

        return (_waypoint, index) => {
            const routePoint = this.routePoints[index];
            const { label } = describeRoutePoint(routePoint, routeColor);
            const stop = this.#stopAt(stops, routePoint, label);
            // Read again whenever it is shown: the stop's times come in after the route is drawn.
            const card = () => ({ ...orderStopCard(this.intl, routePoint, label, this.model), ...(stop ? { onClick: () => this.toggleStop(stop) } : {}) });
            return {
                ...buildRoutePointMarkerPresentation(routePoint, routeColor, { card }),
                ...(stop ? stopMarker(stop, { isOpen: this.openFlyoutKey === `stop:${stop.key}` }) : {}),
            };
        };
    }

    get stops() {
        return stopRows(this.model, new OrderDispatch(this.model));
    }

    /** A place can be two stops of an order: its number tells them apart. */
    #stopAt(stops, { role, place }, label) {
        return stops.find((stop) => stop.role === role && stop.label === label && stop.place?.id === place?.id) ?? null;
    }

    get routeMarkerWaypoints() {
        return this.routePoints.map(({ place }) => [place.latitude, place.longitude]);
    }

    get routeStatus() {
        return this.model.status ?? 'created';
    }

    get routePolylineOptions() {
        if (this.canvasShell.isCanvas) {
            // As a new order's route is drawn: a white edge, so it reads on every map theme.
            const color = this.model.status === 'canceled' ? MUTED_COLOR : ROUTE_COLOR;
            const line = (tone, weight) => ({ color: tone, weight, opacity: 1, lineCap: 'round', lineJoin: 'round' });
            return { color, weight: 5, opacity: 1, styles: [line('#ffffff', 9), line(color, 5)] };
        }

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
        const left = 110;
        const free = window.innerWidth - left - ORDER_SHEET_WIDTH - 60;
        const beside = ORDER_SHEET_WIDTH + 60 + (this.hasFlyout && free - FLYOUT_WIDTH >= LEAST_MAP ? FLYOUT_WIDTH : 0);
        // Keep at least 160px of map between the paddings, or the map cannot fit anything at all.
        const right = Math.max(40, Math.min(beside, window.innerWidth - left - 160));
        return { paddingTopLeft: [left, 110], paddingBottomRight: [right, 170] };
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

    /** Over, as `OrderConfig::getTerminalActivityCodes()` has it. Its activity can still be corrected. */
    get isFinished() {
        return this.isClosed || (!this.model.order_config?.meta?.lifecycle && ['completed', 'returned'].includes(this.model.status));
    }

    /** An order nobody has yet, and that is offered to nobody: a driver comes before dispatch. */
    get needsDriver() {
        return this.canvasShell.isCanvas && this.orderActions.canQuickDispatch(this.model) && !this.model.has_driver_assigned && !this.model.driver_assigned && !this.model.adhoc;
    }

    get actionButtons() {
        const isHidden = (id) => this.orderPresentation.isHidden(this.model, 'actions', id);
        const canvasItems = this.canvasMenuItems;
        const hasFirst = (this.needsDriver && !isHidden('assign-driver')) || (!this.needsDriver && this.orderActions.canQuickDispatch(this.model) && !isHidden('dispatch'));

        return [
            // Quick dispatch: a created order that has not been dispatched yet, after a confirmation.
            this.needsDriver && !isHidden('assign-driver')
                ? {
                      id: 'assign-driver-first',
                      type: 'primary',
                      size: 'sm',
                      icon: 'user-plus',
                      text: 'Assign driver',
                      permission: 'fleet-ops assign-driver-for order',
                      onClick: () => this.showFlyout('assign:driver'),
                  }
                : null,
            this.orderActions.canQuickDispatch(this.model) && !this.needsDriver && !isHidden('dispatch')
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
            // V1: on the canvas, Update activity, Edit and Label are buttons of their own beside the ⋯ menu.
            this.canvasShell.isCanvas && !isHidden('update-activity')
                ? {
                      id: 'update-activity',
                      type: hasFirst ? undefined : 'primary',
                      size: 'sm',
                      icon: 'wave-square',
                      text: 'Update activity',
                      disabled: this.model.status === 'canceled',
                      permission: 'fleet-ops update order',
                      onClick: () => this.updateActivity(),
                  }
                : null,
            this.canvasShell.isCanvas && !isHidden('edit-order-details')
                ? {
                      id: 'edit-order-details',
                      size: 'sm',
                      icon: 'pencil',
                      text: this.orderPresentation.sheetFor(this.model)?.labels?.edit ?? 'Edit',
                      disabled: this.isClosed && Boolean(this.orderPresentation.profileFor(this.model)),
                      permission: 'fleet-ops update order',
                      onClick: this.editOrder,
                  }
                : null,
            // Beside a first button of its own there is no room for it: it is in the menu then.
            this.canvasShell.isCanvas && !isHidden('view-label') && !hasFirst
                ? {
                      id: 'view-label',
                      size: 'sm',
                      icon: 'print',
                      text: 'Label',
                      permission: 'fleet-ops view order',
                      onClick: () => this.orderActions.viewLabel(this.model),
                  }
                : null,
            {
                items: [
                    this.canvasShell.isCanvas
                        ? null
                        : {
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
                    ...this.profileMenuItems,
                    ...canvasItems.route,
                    ...canvasItems.driver,
                    {
                        id: this.model.has_driver_assigned ? 'unassign-driver' : 'assign-driver',
                        text: this.model.has_driver_assigned ? 'Unassign driver' : 'Assign driver',
                        icon: this.model.has_driver_assigned ? 'user-xmark' : 'edit',
                        permission: 'fleet-ops assign-driver-for order',
                        disabled: this.model.has_driver_assigned ? !this.model.hasActiveStatus || !this.model.driver_assigned : !this.model.hasActiveStatus,
                        fn: () =>
                            this.model.has_driver_assigned
                                ? this.orderActions.unassignDriver(this.model)
                                : this.canvasShell.isCanvas
                                  ? this.showFlyout('assign:driver')
                                  : this.orderActions.assignDriver(this.model),
                    },
                    ...canvasItems.manifest,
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
                    this.canvasShell.isCanvas && !hasFirst
                        ? null
                        : {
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
                    fn: () => this.editRoute(),
                }),
                ...when(open && new OrderDispatch(order).stops.length > 2, {
                    id: 'optimize-route',
                    text: 'Optimize route',
                    icon: 'wand-magic-sparkles',
                    permission: 'fleet-ops optimize order',
                    fn: () => this.optimizeRoute(),
                }),
                { separator: true },
            ],
            driver: when(open && order.has_driver_assigned, {
                id: 'reassign-driver',
                text: 'Reassign driver',
                icon: 'user-pen',
                permission: 'fleet-ops assign-driver-for order',
                fn: () => this.showFlyout('assign:driver'),
            }),
            manifest: when(open, {
                id: 'manifest',
                text: 'Add to a manifest',
                icon: 'clipboard-list',
                permission: 'fleet-ops assign-driver-for order',
                fn: () => this.showFlyout('manifest'),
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

    /** A presentation profile's own items, first in the ⋯ menu (`sheet.menu(order)`), then a rule. */
    get profileMenuItems() {
        const menu = this.canvasShell.isCanvas ? this.orderPresentation.sheetFor(this.model)?.menu : null;
        const items = menu ? (menu(this.model) ?? []) : [];
        return items.length ? [...items, { separator: true }] : [];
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

    /** The route as it would be drawn: another one only when a stop or the status changes. */
    #routeSignature() {
        return JSON.stringify([this.routeControlTag, this.routeStatus, this.model.routeWaypoints, this.routeMarkerWaypoints]);
    }

    async syncRoutingControl() {
        // The route being edited, or a fly-out, has the map.
        if (this.isEditingRoute || this.isMapBorrowed) {
            return;
        }
        const signature = this.canvasShell.isCanvas ? this.#routeSignature() : null;
        const isDrawn = this.routingControl && this.mapManager.routeControls?.has?.(this.routingControl.id);
        if (signature && signature === this.#drawnRoute && isDrawn) {
            // The order loaded again with the same route: the map stays where the user has it.
            this.refreshMarkers();
            return;
        }

        this.routingCompleted = false;
        this.teardownRoutingControls();

        const tag = this.routeControlTag;
        this.#drawnRouteTag = tag;
        this.#drawnRoute = signature;
        this.isZoomedToStop = false;
        this.#markerSignature = this.markerSignature;
        const waypoints = this.model.routeWaypoints;
        const options = this.routingControlOptions;
        let hasFailed = false;
        let control = await this.mapManager.addRoutingControl(waypoints, {
            ...options,
            onRoutingError: (error) => {
                hasFailed = true;
                options.onRoutingError(error);
            },
        });

        if (hasFailed && this.#drawnRouteTag === tag) {
            // The routing engine did not answer: say so, and still show the stops where they are.
            this.notifications.warning(this.intl.t('live-map.route-not-drawn'));
            control = await this.mapManager.addRoutingControl(waypoints, { ...options, route: bareRoute(waypoints) });
        }

        // Closed, minimized or on to another order while the route was computed: it is not wanted any more.
        if (control && this.#drawnRouteTag !== tag) {
            this.mapManager.removeRoutingControl(control);
            return;
        }

        this.routingControl = control;

        if (!this.routingControl) {
            this.routingCompleted = true;
            return;
        }
        this.#listenForCaptions();
        this.#drawDriven();
        this.#captionDriver();
        // The tracker may have answered while the route was computed.
        this.refreshMarkers();
    }

    /** What the driver has behind them goes over the route in green. */
    #drawDriven() {
        const { coordinates } = this.routingControl?.route ?? {};
        if (this.#drivenLine) {
            this.mapManager.removeOverlay(this.#drivenLine);
            this.#drivenLine = null;
        }
        this.driven = null;
        if (!this.canvasShell.isCanvas || !coordinates?.length || this.model.status === 'canceled') {
            return;
        }
        const points = coordinates.map((point) => (isArray(point) ? point : [point.lat, point.lng]));
        const done = this.stops.filter(({ completed }) => completed).map(({ place }) => [place.latitude, place.longitude]);
        const [longitude, latitude] = this.model.driver_assigned?.location?.coordinates ?? [];
        const driven = drivenPart(points, done, Number.isFinite(latitude) && done.length < this.stops.length ? [latitude, longitude] : null);
        if (driven.length > 1) {
            this.driven = driven;
            this.#drivenLine = `order-driven:${this.model.public_id}`;
            this.mapManager.addPolyline(this.#drivenLine, driven, { color: DRIVEN_COLOR, weight: 5, zIndex: 50 });
        }
    }

    /** The driver's marker says who it is and how fresh that is. */
    #captionDriver() {
        const driver = this.model?.driver_assigned;
        if (!this.canvasShell.isCanvas || !driver?.id) {
            return;
        }
        if (this.#captionedDriver && this.#captionedDriver !== driver.id) {
            this.mapManager.setMarkerCaption(this.#captionedDriver, null);
        }
        this.#captionedDriver = driver.id;
        this.mapManager.setMarkerCaption(driver.id, driverCaption(driver, new OrderDispatch(this.model).tracker?.driver));
    }

    /** What the stops' markers say now. */
    get markerSignature() {
        if (!this.canvasShell.isCanvas || !this.model) {
            return null;
        }
        const open = this.openFlyoutKey;
        return JSON.stringify(
            this.stops.map((stop) => [
                stop.key,
                stop.name,
                stop.mark,
                stop.time,
                stop.note === 'in window' ? 1 : stop.noteTone,
                stop.mark === 'late' ? stop.note : null,
                open === `stop:${stop.key}`,
            ])
        );
    }

    /**
     * Draws the stops again when they say something else: a stop done or late, a new arrival time,
     * another one open. The route itself is the one drawn already, and the map stays where it is.
     */
    @action async refreshMarkers() {
        const drawn = this.routingControl;
        if (drawn && !this.mapSuspended) {
            this.#captionDriver();
        }
        const signature = this.markerSignature;
        if (!drawn?.route || !signature || signature === this.#markerSignature || this.#isRedrawing || this.mapSuspended) {
            return;
        }

        this.#isRedrawing = true;
        this.#markerSignature = signature;
        const tag = this.#drawnRouteTag;
        try {
            const control = await this.mapManager.addRoutingControl(this.model.routeWaypoints, { ...this.routingControlOptions, route: drawn.route, position: false });
            if (!control) {
                return;
            }
            // Closed or drawn afresh meanwhile: that one stays.
            if (this.#drawnRouteTag !== tag || this.routingControl !== drawn) {
                this.mapManager.removeRoutingControl(control);
                return;
            }
            this.routingControl = control;
            this.mapManager.removeRoutingControl(drawn);
            this.#drawDriven();
            this.layoutCaptions();
        } finally {
            this.#isRedrawing = false;
            // Whatever changed meanwhile; nothing when it says the same.
            this.refreshMarkers();
        }
    }

    /** Which side of its marker each caption goes on, once the markers are on the page. */
    layoutCaptions = () => {
        requestAnimationFrame(() => {
            if (!this.isDestroying && this.routingControl) {
                layoutMarkerCaptions(CAPTION_OBSTACLES);
            }
        });
    };

    #listenForCaptions() {
        if (!this.canvasShell.isCanvas) {
            return;
        }
        if (!this.#captionEvents) {
            this.#captionEvents = true;
            this.mapManager.on('zoomend', this.layoutCaptions);
            this.mapManager.on('moveend', this.layoutCaptions);
            window.addEventListener('resize', this.refitRoute);
        }
        this.layoutCaptions();
    }

    #stopCaptions() {
        if (this.#captionEvents) {
            this.#captionEvents = false;
            this.mapManager.off('zoomend', this.layoutCaptions);
            this.mapManager.off('moveend', this.layoutCaptions);
            window.removeEventListener('resize', this.refitRoute);
            cancel(this.#refit);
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
        this.#focusDriver(this.model?.driver_assigned?.id);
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
        this.#focusDriver(null);
        this.canvasShell.releaseLayers?.(ORDER_DETAILS_BACKDROP_OWNER);
    }

    /** The driver whose marker is drawn large while this order is open. */
    #focusedDriverId = null;

    /** The order's driver stands out on the map: at its usual size it is a sliver. */
    #focusDriver(id) {
        if (this.#focusedDriverId === (id ?? null)) {
            return;
        }
        this.mapManager.setMarkerFocus?.(this.#focusedDriverId, false);
        this.#focusedDriverId = id ?? null;
        this.mapManager.setMarkerFocus?.(this.#focusedDriverId, true);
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
        this.flyout = null;
        this.routeEdit = null;
        this.orderEdit = null;
        this.saved = null;
        this.isMapBorrowed = false;
        this.isZoomedToStop = false;
    }

    teardownRoutingControls() {
        // Opening another order swaps the model first, so the route on the map may be the last order's.
        if (this.#drawnRouteTag && this.#drawnRouteTag !== this.routeControlTag) {
            this.mapManager.clearRoutingControlsByTag(this.#drawnRouteTag);
        }
        this.#drawnRouteTag = null;
        this.#drawnRoute = null;
        this.#markerSignature = null;
        if (this.#drivenLine) {
            this.mapManager.removeOverlay(this.#drivenLine);
            this.#drivenLine = null;
        }
        if (this.#captionedDriver) {
            this.mapManager.setMarkerCaption(this.#captionedDriver, null);
            this.#captionedDriver = null;
        }
        this.#stopCaptions();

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
