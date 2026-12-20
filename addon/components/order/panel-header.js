import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { humanizeStatus } from '../../utils/orders-canvas-context';
import { pills, relationPill } from '../../utils/sheet-pills';

/**
 * The order panel's header. On the canvas it follows the B2 detail sheet: the
 * order tile, the tracking number with a muted meta line, then status, driver
 * and dispatch pills.
 * The classic layout keeps the QR code header.
 */
export default class OrderPanelHeaderComponent extends SheetPanelHeaderComponent {
    @service hostRouter;

    /** The messages are beside the order's story: go there from one of its extension pages. */
    @action showOverview() {
        const overview = 'console.fleet-ops.operations.orders.index.details.index';
        if (!this.hostRouter.isActive(overview)) {
            this.hostRouter.transitionTo(overview, this.args.resource.public_id);
        }
    }

    get driverName() {
        const order = this.args.resource;
        return order?.driver_assigned?.name || order?.driver_name || null;
    }

    get statusTone() {
        const status = String(this.args.resource?.status ?? '').toLowerCase();
        if (status === 'completed') {
            return 'ok';
        }
        if (['canceled', 'cancelled', 'failed', 'attempt_failed', 'expired'].includes(status)) {
            return 'critical';
        }
        return status === 'created' ? 'neutral' : 'info';
    }

    get statusLabel() {
        return humanizeStatus(this.args.resource?.status);
    }

    /** The order's QR code as an image source: the tracking number's, else the order's own. */
    get qrCode() {
        const code = this.args.resource?.tracking_number?.qr_code ?? this.args.resource?.qr_code;
        if (!code) {
            return null;
        }
        return String(code).startsWith('data:') ? code : `data:image/png;base64,${code}`;
    }

    /** The order type's name (its order config), else the humanized type. */
    get typeName() {
        const order = this.args.resource;
        return order?.order_config?.name ?? humanizeStatus(order?.type) ?? null;
    }

    get meta() {
        const order = this.args.resource;
        return [humanizeStatus(order?.type), order?.createdAt].filter(Boolean).join(' · ');
    }

    get sheetPills() {
        const order = this.args.resource;
        return pills(
            order?.status ? { key: 'status', label: `● ${this.statusLabel}`, tone: this.statusTone } : null,
            relationPill('driver', 'Driver', this.driverName),
            order?.dispatched_at ? { key: 'dispatched', label: `Dispatched ${order.dispatchedAt}`, tone: 'neutral' } : null
        );
    }
}
