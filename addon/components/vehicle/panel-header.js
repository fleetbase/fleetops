import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import relationValue from '../../utils/relation-value';
import { humanizeStatus } from '../../utils/orders-canvas-context';

const QUIET_STATUSES = ['available', 'active'];
const WARN_STATUSES = ['maintenance', 'in_maintenance', 'in_service', 'out_of_service'];
const CRITICAL_STATUSES = ['inactive', 'retired', 'decommissioned', 'disposed', 'sold', 'stolen'];

/**
 * The vehicle panel's header. On the canvas it follows the B2 detail sheet: a
 * vehicle tile, the name with a muted meta line (plate · year make model · vendor),
 * then online, driver and status pills. The classic layout keeps the avatar header.
 */
export default class VehiclePanelHeaderComponent extends Component {
    @service canvasShell;

    get isCanvas() {
        return this.canvasShell?.isCanvas === true;
    }

    get driverName() {
        const driver = relationValue(this.args.resource, 'driver');

        return driver?.name || this.args.resource?.driver_name;
    }

    get meta() {
        const vehicle = this.args.resource;
        const yearMakeModel = [vehicle?.year, vehicle?.make, vehicle?.model].filter(Boolean).join(' ');
        return [vehicle?.plate_number, yearMakeModel, vehicle?.vendor_name].filter(Boolean).join(' · ');
    }

    get onlineLabel() {
        const vehicle = this.args.resource;
        if (!vehicle?.online) {
            return 'Offline';
        }
        const speed = Math.round(Number(vehicle.speed));
        return speed > 0 ? `● Online · ${speed} km/h` : '● Online';
    }

    /** Only a status that needs attention earns a pill; "available" goes unsaid. */
    get status() {
        const status = String(this.args.resource?.status ?? '').toLowerCase();
        if (!status || QUIET_STATUSES.includes(status)) {
            return null;
        }
        const tone = WARN_STATUSES.includes(status) ? 'warn' : CRITICAL_STATUSES.includes(status) ? 'critical' : 'info';
        return { label: humanizeStatus(status), tone };
    }
}
