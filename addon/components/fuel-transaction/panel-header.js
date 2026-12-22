import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills } from '../../utils/sheet-pills';
import { transactionStatuses } from '../../utils/fuel-transaction';
import { fuelDate } from '../../utils/fuel-integration-format';

const TONES = { success: 'ok', warning: 'warn', error: 'critical', info: 'info', default: 'neutral' };

/** A fuel purchase's sheet header: its bill number, provider · when, and its matching status. */
export default class FuelTransactionPanelHeaderComponent extends SheetPanelHeaderComponent {
    get title() {
        return `Fuel purchase ${this.args.resource?.provider_transaction_id ?? ''}`.trim();
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.provider, r?.transaction_at ? fuelDate(r.transaction_at) : null);
    }

    get sheetPills() {
        const status = transactionStatuses[this.args.resource?.sync_status];
        return pills(status ? { key: 'status', label: status.label, tone: TONES[status.tone] ?? 'neutral' } : null);
    }
}
