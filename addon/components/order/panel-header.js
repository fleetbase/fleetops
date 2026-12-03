import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { humanizeStatus } from '../../utils/orders-canvas-context';

/**
 * The order panel's header. On the canvas it follows the B2 detail sheet: the
 * tracking number with a muted meta line, then status and driver pills.
 * The classic layout keeps the QR code header.
 */
export default class OrderPanelHeaderComponent extends Component {
    @service canvasShell;

    get isCanvas() {
        return this.canvasShell?.isCanvas === true;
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

    get meta() {
        const order = this.args.resource;
        return [humanizeStatus(order?.type), order?.createdAt].filter(Boolean).join(' · ');
    }
}
