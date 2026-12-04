import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, statusPill } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';

export default class TrailerPanelHeaderComponent extends SheetPanelHeaderComponent {
    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.plate_number, r?.code, humanizeStatus(r?.type));
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(statusPill(r?.status), r?.isAttached ? { key: 'attached', label: 'Attached', tone: 'info' } : null);
    }
}
