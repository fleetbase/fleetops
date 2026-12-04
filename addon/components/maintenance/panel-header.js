import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, priorityPill, statusPill } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';
export default class MaintenancePanelHeaderComponent extends SheetPanelHeaderComponent {
    get sheetTitle() {
        return this.args.resource?.summary || humanizeStatus(this.args.resource?.type) || 'Maintenance';
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(humanizeStatus(r?.type), r?.scheduled_at ? `Scheduled ${r.scheduled_at}` : null);
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(priorityPill(r?.priority), statusPill(r?.status));
    }
}
