import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';

export default class ContactPanelHeaderComponent extends SheetPanelHeaderComponent {
    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(humanizeStatus(r?.type), r?.email, r?.phone);
    }

    get sheetPills() {
        return pills();
    }
}
