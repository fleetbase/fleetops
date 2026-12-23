import { getOwner } from '@ember/application';

/**
 * The console's router, for a component that may be rendered either by this engine or by the console itself.
 * Inside the engine it is the `hostRouter` service; a record's panel opened over another page is rendered by the
 * console, which has no service of that name, only its own router. Injecting `hostRouter` there throws.
 *
 * @param {Object} context A component or service
 * @returns {Object} A router service
 */
export default function consoleRouter(context) {
    const owner = getOwner(context);
    const name = ['service:hostRouter', 'service:host-router'].find((one) => owner.hasRegistration?.(one));
    return owner.lookup(name ?? 'service:router');
}
