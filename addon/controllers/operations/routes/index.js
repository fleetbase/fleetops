import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * Operations › Routes: the day's drivers' routes on the map (RoutesBoard) and, with
 * `?manifest=`, one route's panel (ManifestPanel). The "Driver changed route" and "Driver
 * asked to add a waypoint" notifications link here with `?manifest=…&date=…`.
 */
export default class OperationsRoutesIndexController extends Controller {
    queryParams = ['date', 'manifest'];

    @tracked date = null;
    @tracked manifest = null;
    @tracked leafletMap;
    @tracked liveMap;

    @action setMapReference({ target }) {
        this.leafletMap = target;
        this.liveMap = target.liveMap;
    }

    @action setDate(date) {
        this.date = date;
    }

    @action selectManifest(id) {
        this.manifest = id;
    }
}
