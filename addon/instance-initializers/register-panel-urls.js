import { panelUrlResolver } from '../utils/panel-urls';

/**
 * Tells the canvas sheet stack where FleetOps records live as pages, so a
 * record panel's ↗ can open it in a workspace tab. A host whose ember-ui
 * predates `addUrlResolver` keeps panels without ↗.
 */
export function initialize(engineInstance) {
    let panels;
    let router;

    try {
        panels = engineInstance.lookup('service:resource-context-panel');
        router = engineInstance.lookup('service:host-router') ?? engineInstance.lookup('service:router');
    } catch {
        panels = null;
    }

    if (!panels || typeof panels.addUrlResolver !== 'function') {
        return;
    }

    panels.addUrlResolver(panelUrlResolver(router, engineInstance.mountPoint ?? 'console.fleet-ops'));
}

export default {
    name: 'register-panel-urls',
    initialize,
};
