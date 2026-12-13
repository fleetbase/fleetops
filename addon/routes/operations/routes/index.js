import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { DEFAULT_LIVE_MAP_LAYERS } from '../../../utils/canvas-shell';

/**
 * On the canvas (S1) the Routes page draws on the shared live map: while it is open it asks
 * for the map's default layers, which also points the map services back at the backdrop map
 * when another page had mounted a map of its own.
 */
export default class OperationsRoutesIndexRoute extends Route {
    @service canvasShell;

    activate() {
        super.activate(...arguments);
        this.canvasShell.requestLayers?.(this, { layers: DEFAULT_LIVE_MAP_LAYERS });
    }

    deactivate() {
        super.deactivate(...arguments);
        this.canvasShell.releaseLayers?.(this);
    }
}
