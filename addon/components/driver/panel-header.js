import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, onlinePill, pills, relationPill, statusPill } from '../../utils/sheet-pills';
import relationValue from '../../utils/relation-value';

export default class DriverPanelHeaderComponent extends SheetPanelHeaderComponent {
    get vehicleName() {
        const vehicle = relationValue(this.args.resource, 'vehicle');

        return vehicle?.displayName || vehicle?.display_name || vehicle?.name || this.args.resource?.vehicle_name || vehicle?.plate_number;
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(r?.phone, r?.email);
    }

    get sheetPills() {
        const r = this.args.resource;
        return pills(onlinePill(r?.online), relationPill('vehicle', 'Vehicle', this.vehicleName), statusPill(r?.status));
    }
}
