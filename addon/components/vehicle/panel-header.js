import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import relationValue from '../../utils/relation-value';
import { metaLine, onlinePill, pills, relationPill, statusPill } from '../../utils/sheet-pills';

/**
 * The vehicle panel's header. On the canvas it follows the B2 detail sheet: a
 * vehicle tile, the name with a muted meta line (plate · year make model · vendor),
 * then online, driver and status pills. The classic layout keeps the avatar header.
 */
export default class VehiclePanelHeaderComponent extends SheetPanelHeaderComponent {
    get driverName() {
        const driver = relationValue(this.args.resource, 'driver');

        return driver?.name || this.args.resource?.driver_name;
    }

    get sheetMeta() {
        const vehicle = this.args.resource;
        return metaLine(vehicle?.plate_number, [vehicle?.year, vehicle?.make, vehicle?.model].filter(Boolean).join(' '), vehicle?.vendor_name);
    }

    get sheetPills() {
        const vehicle = this.args.resource;
        const speed = Math.round(Number(vehicle?.speed));
        return pills(onlinePill(vehicle?.online, speed > 0 ? `${speed} km/h` : null), relationPill('driver', 'Driver', this.driverName), statusPill(vehicle?.status));
    }
}
