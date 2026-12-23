const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

/**
 * A value as text that is safe inside an HTML string, for the map libraries that take markup
 * (tooltips, popups, menu items). Names, addresses and the like are typed by people, drivers
 * and customers included, so they must never reach the page as markup.
 *
 * @param {*} value
 * @returns {String} Empty for null and undefined
 */
export default function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (character) => ENTITIES[character]);
}
