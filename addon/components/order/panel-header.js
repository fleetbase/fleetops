import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { inject as service } from '@ember/service';
import { humanizeStatus } from '../../utils/orders-canvas-context';
import { dayTime } from '../../utils/order-details';
import { stopCustomers } from '../../utils/order-customers';

/**
 * The order panel's header. On the canvas (V1) the order's QR code leads its tracking number and
 * status, then its type and customer, then when it was dispatched; the actions are below it, in
 * `Order::DetailsView`. The classic layout keeps its own.
 */
export default class OrderPanelHeaderComponent extends SheetPanelHeaderComponent {
    @service orderPresentation;

    /** A presentation profile's own header for its orders (`sheet.header(order)`): `{ title, line, code }`, or null. */
    get profileHead() {
        const order = this.args.resource;
        const header = order ? this.orderPresentation.sheetFor(order)?.header : null;
        if (!header) {
            return null;
        }
        try {
            return header(order) ?? null;
        } catch {
            return null;
        }
    }

    get title() {
        return this.profileHead?.title || this.args.resource?.tracking;
    }

    get showCode() {
        return this.profileHead?.code !== false;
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

    /** Whose order it is: the customer, or how many there are when the stops have their own. */
    get customerLine() {
        const order = this.args.resource;
        const customers = stopCustomers(order);
        return customers.length > 1 ? `${customers.length} customers` : (order?.customer?.name ?? order?.customer_name ?? null);
    }

    get typeLine() {
        if (this.profileHead?.line) {
            return this.profileHead.line;
        }
        return [this.typeName, this.customerLine].filter(Boolean).join(' · ');
    }

    /** When it went out, else when it is meant to, else when it was made. */
    get timeLine() {
        const order = this.args.resource;
        const line = (label, value) => (dayTime(value) ? `${label} ${dayTime(value)}` : null);
        return line('Dispatched', order?.dispatched_at) ?? line('Scheduled', order?.scheduled_at) ?? line('Created', order?.created_at);
    }
}
