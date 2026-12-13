import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills, statusPill } from '../../utils/sheet-pills';

/** A provider connection's sheet header: its provider logo, provider · id, and its status. */
export default class TelematicPanelHeaderComponent extends SheetPanelHeaderComponent {
    get title() {
        const r = this.args.resource;
        return r?.name ?? r?.provider_descriptor?.label ?? r?.provider;
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.provider_descriptor?.label, r?.public_id);
    }

    get sheetPills() {
        return pills(statusPill(this.args.resource?.status, { quiet: [] }));
    }
}
