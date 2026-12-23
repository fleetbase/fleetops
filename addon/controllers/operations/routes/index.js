import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';

/**
 * Operations › Routes: the day's drivers' routes on the map (RoutesBoard) and, with
 * `?manifest=`, one route's panel (ManifestPanel). The "Driver changed route" and "Driver
 * asked to add a waypoint" notifications link here with `?manifest=…&date=…`.
 *
 * On the canvas (S1) the page has no map of its own: RoutesBoard draws on the shared live
 * map behind it, with the day's routes in a rail and the chosen route in a sheet.
 */
export default class OperationsRoutesIndexController extends Controller {
    @service canvasShell;

    queryParams = ['date', 'manifest'];

    @tracked date = null;
    @tracked manifest = null;
    @tracked leafletMap;

    /** The canvas layout with the shared live map behind the page. */
    get isCanvas() {
        return Boolean(this.canvasShell?.usesBackdrop);
    }

    @action setMapReference({ target }) {
        this.leafletMap = target;
    }

    @action setDate(date) {
        this.date = date;
    }

    @action selectManifest(id) {
        this.manifest = id;
    }
}
