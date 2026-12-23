import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, priorityPill, statusPill } from '../../utils/sheet-pills';

export default class IssuePanelHeaderComponent extends SheetPanelHeaderComponent {
    get resource() {
        return this.args.resource;
    }

    get title() {
        return this.resource?.title || `Issue reported on ${this.resource?.createdAt || 'unknown date'}`;
    }

    get tags() {
        return Array.isArray(this.resource?.tags) ? this.resource.tags.filter(Boolean) : [];
    }

    get subtitle() {
        return [this.resource?.type, this.resource?.category]
            .filter(Boolean)
            .map((value) => value.replace(/[-_]/g, ' '))
            .join(' / ');
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.public_id, this.subtitle);
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(priorityPill(r?.priority), statusPill(r?.status));
    }
}
