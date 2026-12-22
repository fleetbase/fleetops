import { isArray } from '@ember/array';

/**
 * The tabs other extensions registered for a customer's or contact's details.
 *
 * A tab may carry a `permission` (`my-extension list thing`): without it the tab is left out. Its
 * `badge` may be a function, `(resource) => Promise<Number>`, for a count of its own.
 *
 * @param {Object} services `{ menuService, abilities, contactSummary }`
 * @param {String} registry
 * @param {Object} resource
 * @returns {Array}
 */
export default function extensionTabs({ menuService, abilities, contactSummary }, registry, resource) {
    const tabs = menuService?.getMenuItems?.(registry);

    return (isArray(tabs) ? tabs : [])
        .filter((tab) => tab && (!tab.permission || abilities.can(tab.permission)))
        .map((tab) => (typeof tab.badge === 'function' ? { ...tab, badge: contactSummary.read(resource, `tab:${tab.slug ?? tab.id}`, () => tab.badge(resource)) } : tab));
}
