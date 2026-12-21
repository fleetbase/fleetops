import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { ORDERS_INDEX_ROUTE } from '../../../../utils/orders-canvas-context';
import cachedRecord from '../../../../utils/cached-record';

/**
 * What can name an order in its URL: its public_id (`order_…`) or its id (a UUID).
 * `/fleet-ops/:public_id` matches any other first segment too (`/fleet-ops/management`,
 * a stale workspace tab), which must not run the order query (X-4).
 */
const ORDER_PUBLIC_ID = /^order_[A-Za-z0-9_-]+$/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function isOrderIdentifier(segment) {
    return typeof segment === 'string' && (ORDER_PUBLIC_ID.test(segment) || UUID.test(segment));
}

export default class OperationsOrdersIndexDetailsRoute extends Route {
    @service notifications;
    @service store;
    @service hostRouter;
    @service orderSocketEvents;
    @service mapManager;
    @service abilities;
    @service intl;
    @service sidebar;
    @service canvasShell;
    @service('universe/menu-service') menuService;

    /** Counts `setupController` runs, so one that waited knows a newer one took over. */
    #setups = 0;

    /** Tells the map that the order opening is about to move it; see `mapManager.expectMove`. */
    #mapMoved = null;

    /** The full order while the model hook loads it, and whose: `{ public_id, loaded }`. */
    #fullOrder = null;

    @action willTransition(transition) {
        const fromName = transition.from?.name;
        const toName = transition.to?.name;
        const orderDetailsRoute = 'console.fleet-ops.operations.orders.index.details';
        const isRefreshWithinSameDetailsRoute = fromName?.startsWith(orderDetailsRoute) && toName?.startsWith(orderDetailsRoute) && fromName === toName;

        if (isRefreshWithinSameDetailsRoute) {
            return true;
        }

        // only cleanup when leaving the order details route tree entirely
        const isLeavingOrderDetails = fromName?.startsWith(orderDetailsRoute) && !toName?.startsWith(orderDetailsRoute);
        if (isLeavingOrderDetails) {
            const controller = this.controllerFor('operations.orders.index.details');
            controller.teardownRealtime();
            controller.teardownRoutingControls();
            controller.stopListeningToWindow?.();
            // The map is everyone's again: drivers, vehicles and places come back.
            controller.releaseMapContext?.();
        }

        return true;
    }

    @action error(error) {
        this.notifications.serverError(error);
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
    }

    activate() {
        this.sidebar.hide();
    }

    deactivate(transition) {
        this.sidebar.show();

        // Back on the orders index: its crumbs and chips replace the order's.
        // Leaving the orders pages altogether, the next page sets its own.
        // The leaf is `…orders.index.index` when the sheet closes, so match the index's subtree.
        const toName = transition?.to?.name ?? '';
        if (toName === ORDERS_INDEX_ROUTE || toName.startsWith(`${ORDERS_INDEX_ROUTE}.`)) {
            this.controllerFor('operations.orders.index').syncCanvas?.();
        }
    }

    /**
     * An extension's page in Fleet-Ops' menu (`/fleet-ops/settings/loconav`) reads as an order's page
     * (`/:public_id/:slug`) when its URL is opened directly: the section and slug name the menu item.
     */
    extensionPageAt(transition) {
        const { public_id: section } = transition?.to?.parent?.params ?? {};
        const { slug } = transition?.to?.params ?? {};
        return section && slug && !isOrderIdentifier(section) && this.menuService.lookupMenuItem('engine:fleet-ops', slug, null, section) ? { section, slug } : null;
    }

    beforeModel(transition) {
        const page = this.extensionPageAt(transition);
        if (page) {
            return this.hostRouter.replaceWith('console.fleet-ops.virtual', page.section, page.slug, { queryParams: transition.to.queryParams ?? {} });
        }

        if (this.abilities.cannot('fleet-ops view order')) {
            this.notifications.warning(this.intl.t('common.unauthorized-access'));
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }
    }

    model({ public_id }) {
        // Not an order: back to the orders, without asking the server for one.
        if (!isOrderIdentifier(public_id) && !this.store.peekAll('order').some((order) => order.public_id === public_id || order.id === public_id)) {
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index');
        }

        this.#mapMoved?.();
        this.#mapMoved = this.mapManager.expectMove?.();

        // Started here rather than by `cachedRecord`, so it is known before the order is set up.
        const loaded = this.loadOrder(public_id);
        const fullOrder = (this.#fullOrder = { public_id, loaded });
        // Once it is here, an order that says it is a list's again is one a list refreshed since.
        const settled = () => {
            if (this.#fullOrder === fullOrder) {
                this.#fullOrder = null;
            }
        };
        loaded.then(settled, settled);

        return cachedRecord(this.store, 'order', public_id, () => loaded);
    }

    /** A list's order has only what its row shows: the rest comes with the model hook's load, else with a reload. */
    async completeOrder(model) {
        if (!model.meta?._index_resource) {
            return;
        }

        const { public_id, loaded } = this.#fullOrder ?? {};
        if (loaded && (public_id === model.public_id || public_id === model.id)) {
            try {
                await loaded;
                return;
            } catch {
                // Not loaded: the reload says why.
            }
        }

        await model.reload();
    }

    loadOrder(public_id) {
        return this.store.queryRecord('order', {
            public_id,
            single: true,
            with: [
                'payload',
                'driverAssigned',
                'vehicleAssigned',
                'orderConfig',
                'customer',
                'facilitator',
                'trackingStatuses',
                'trackingNumber',
                'purchaseRate',
                'purchaseRate.serviceQuote',
                'purchaseRate.serviceQuote.items',
                'comments',
                'files',
            ],
        });
    }

    async setupController(controller, model) {
        super.setupController(...arguments);
        const setup = ++this.#setups;
        try {
            await this.setupOrder(controller, model, setup);
        } finally {
            // Moved to the home tab, the order is set up again: that one moves the map.
            if (setup === this.#setups) {
                this.#mapMoved?.();
                this.#mapMoved = null;
            }
        }
    }

    async setupOrder(controller, model, setup) {
        // Opened from another tab (the table, the board): the order opens on the home tab's map.
        const moved = controller.index?.moveOrderHome?.(model);
        if (moved) {
            try {
                await moved;
            } catch {
                // Superseded by a newer transition: the checks below say whether this one still counts.
            }
            // The home tab landing on this same order is no change of route, so nothing sets the
            // order up again: carry on here unless a newer setup did, or the order was left.
            if (setup !== this.#setups || !controller.isDetailsRouteCurrent) {
                return;
            }
        }

        // Change layout to map
        controller.index?.changeLayout?.('map');

        // Canvas layout: Fleet-Ops › Orders › <order>, with its status chips.
        controller.syncCanvasContext();

        // Load the activity and, for a lightweight list payload, the full order side by side:
        // the order's payload carries no tracking statuses, so neither overwrites the other.
        await Promise.all([model.loadTrackingActivity(), this.completeOrder(model)]);

        if (setup !== this.#setups) {
            return;
        }

        await controller.setupDetailsSession();
    }
}
