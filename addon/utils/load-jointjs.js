/**
 * Loads JointJS and its directed-graph layout on first use.
 *
 * Only the order config's activity flow draws with JointJS (`<JointGraph>`), so
 * the ~470 KB of scripts load when a graph is first set up rather than on every
 * Fleet-Ops boot. The layout plugin extends the `joint` global, so it loads after it.
 */
const SCRIPTS = ['/engines-dist/joint.min.js', '/engines-dist/DirectedGraph.min.js'];

let loading = null;

function loadScript(src) {
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        script.addEventListener('load', () => resolve(script), { once: true });
        script.addEventListener('error', () => reject(new Error(`Failed to load ${src}`)), { once: true });
        document.body.appendChild(script);
    });
}

/** Forget a finished load, so a test can load again. */
export function resetJointJsLoaderForTesting() {
    loading = null;
}

/**
 * @return {Promise<Object>} the `joint` global
 */
export default function loadJointJs() {
    if (window.joint?.dia) {
        return Promise.resolve(window.joint);
    }

    loading ??= SCRIPTS.reduce((previous, src) => previous.then(() => loadScript(src)), Promise.resolve())
        .then(() => window.joint)
        .catch((error) => {
            // A failed load can be retried the next time a graph is set up.
            loading = null;
            throw error;
        });

    return loading;
}
