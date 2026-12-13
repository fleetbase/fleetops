import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { CONTEXT_ONLY_LAYERS, ROUTES_BACKDROP_OWNER } from '../../../utils/canvas-shell';

/**
 * On the canvas (S1) the Routes page draws on the shared live map: while it is open the map
 * shows none of its own drivers, vehicles or places (the board then asks for the day's route
 * drivers), and the map services point back at the backdrop map when another page had
 * mounted a map of its own.
 */
export default class OperationsRoutesIndexRoute extends Route {
    @service canvasShell;

    activate() {
        super.activate(...arguments);
        this.canvasShell.requestLayers?.(ROUTES_BACKDROP_OWNER, { layers: CONTEXT_ONLY_LAYERS });
    }

    deactivate() {
        super.deactivate(...arguments);
        this.canvasShell.releaseLayers?.(ROUTES_BACKDROP_OWNER);
    }
}
