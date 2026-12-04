import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, statusPill } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';
export default class EquipmentPanelHeaderComponent extends SheetPanelHeaderComponent {
    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.serial_number, humanizeStatus(r?.type));
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(statusPill(r?.status));
    }
}
