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
