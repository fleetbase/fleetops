import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, priorityPill, relationPill, statusPill } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';
export default class WorkOrderPanelHeaderComponent extends SheetPanelHeaderComponent {
    get sheetTitle() {
        return this.args.resource?.subject || this.args.resource?.code;
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.code, humanizeStatus(r?.type));
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(priorityPill(r?.priority), statusPill(r?.status), relationPill('assignee', 'Assignee', r?.assignee?.name || r?.assignee_name, { missing: null }));
    }
}
