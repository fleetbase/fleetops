import Service, { inject as service } from '@ember/service';
import { isArray } from '@ember/array';

/**
 * Resolves an extension-owned presentation profile for an order.
 *
 * A profile lets an extension compose the order form, details and actions for orders
 * whose Order Config opts in via `order_config.meta.presentation_profile`. When no
 * profile applies every consumer renders the standard Fleet-Ops presentation.
 *
 * Extensions register profiles through the registry service so registration does not
 * depend on the Fleet-Ops engine having loaded:
 *
 *   registryService.register('fleet-ops:order-presentation', 'profiles', 'my-profile', {
 *       id: 'my-profile',
 *       isEnabled() { return true; },
 *       form: { sections: ['details', 'route', new ExtensionComponent('@org/engine', 'my-section'), 'notes'] },
 *       details: { sections: [...] },
 *       hidden: { fields: ['driver', 'dispatch'], actions: ['dispatch', 'assign-driver'] },
 *       prepare(order) {},
 *   });
 *
 * Native section names — form: details, route, payload, service-rate, notes, documents,
 * orchestrator-constraints, metadata, custom-fields. Details: activity, delivery-attempts, detail,
 * custom-fields, purchase-rate, tracking, proof, notes, route, payload,
 * documents, comments, metadata.
 *
 * `hidden.actions` takes built-in action ids, the same ids the order table and details use in
 * the resource view registries: dispatch, assign-driver, unassign-driver, offer-again,
 * edit-order-details, update-activity, view-label, listen-to-socket-channel, view-metadata,
 * cancel, delete.
 *
 * The window UI (canvas) reads two more keys:
 *
 *   sheet: {
 *       actions: ExtensionComponent,     // before the order sheet's own action buttons
 *       sections: [ExtensionComponent],  // at the top of the sheet's scroll
 *       hidden: ['progress', 'assigned'], // native blocks left out of the sheet (SHEET_BLOCKS)
 *       launchers: ['activity'],         // the sheet's own fly-out buttons kept (default: all)
 *       labels: { proof: 'Files', edit: 'Edit loan' }, // other words for its buttons
 *       header(order) {},                // { title, line, code }: the sheet's title, the line under it, false to leave out the QR code
 *       menu(order) {},                  // [{ id, text, icon, class, disabled, permission, fn }]: first in the ⋯ menu
 *   },
 *   form: { titles: { details: 'Loan', '<extension path>': 'Customer' } }, // the form's section index
 *   discard(order) {},                    // an edit was abandoned: drop the extension's unsaved values
 *
 * Without `sheet` a profiled order's sheet is the standard one. The form (new and edit) is the
 * profile's `form.sections` beside an index, on the canvas as in the classic panel.
 */
export const ORDER_PRESENTATION_REGISTRY = 'fleet-ops:order-presentation';

/** Native blocks of the canvas order sheet a profile can leave out (`sheet.hidden`). */
export const SHEET_BLOCKS = ['progress', 'stops', 'assigned', 'customers', 'facts', 'codes', 'proof', 'custom-fields', 'tracking', 'notes', 'comments', 'metadata'];

const NATIVE_FORM_TITLES = {
    details: 'Details',
    route: 'Route',
    payload: 'Items',
    'service-rate': 'Service rate',
    notes: 'Notes',
    documents: 'Documents',
    'custom-fields': 'Custom fields',
    metadata: 'Metadata',
};

export default class OrderPresentationService extends Service {
    @service('universe/registry-service') registryService;

    get profiles() {
        return this.registryService.getRegistry(ORDER_PRESENTATION_REGISTRY, 'profiles') ?? [];
    }

    /**
     * Returns the presentation profile applying to an order or order config, or null.
     *
     * @param {Object} orderOrConfig an order (with `order_config`) or an order-config
     * @returns {Object|null}
     */
    profileFor(orderOrConfig) {
        const orderConfig = this.#resolveOrderConfig(orderOrConfig);
        const profileId = orderConfig?.meta?.presentation_profile;
        if (!profileId) {
            return null;
        }

        const profile = this.profiles.find((candidate) => candidate?.id === profileId);
        if (!profile) {
            return null;
        }

        if (typeof profile.isEnabled === 'function' && profile.isEnabled(orderConfig) !== true) {
            return null;
        }

        return profile;
    }

    /**
     * Returns the ordered sections of a profile surface ("form" or "details").
     */
    sectionsFor(profile, surface) {
        const sections = profile?.[surface]?.sections;
        return isArray(sections) ? sections : [];
    }

    /**
     * Returns renderable section descriptors for a surface ("form" or "details").
     * Native sections resolve to `order/<surface>/<name>`; anything else is an ExtensionComponent.
     */
    renderableSectionsFor(profile, surface) {
        return this.sectionsFor(profile, surface).map((section, index) => {
            if (typeof section === 'string') {
                return { key: `native:${section}`, native: true, name: section, componentName: `order/${surface}/${section}` };
            }

            return { key: `extension:${section?.path ?? section?.name ?? index}`, native: false, component: section };
        });
    }

    /**
     * Determines if a field or action is hidden by the profile applying to the subject.
     *
     * @param {Object} orderOrConfig
     * @param {String} group "fields" or "actions"
     * @param {String} key a field key, or a built-in action id
     */
    isHidden(orderOrConfig, group, key) {
        const profile = this.profileFor(orderOrConfig);
        const hidden = profile?.hidden?.[group];
        return isArray(hidden) && hidden.includes(key);
    }

    hiddenFieldsFor(orderOrConfig) {
        const hidden = this.profileFor(orderOrConfig)?.hidden?.fields;
        return isArray(hidden) ? hidden : [];
    }

    /**
     * The canvas sheet of the profile applying to an order, or null: `{ actions, sections, hidden, launchers, labels, header, menu }`.
     */
    sheetFor(orderOrConfig) {
        const sheet = this.profileFor(orderOrConfig)?.sheet;
        if (!sheet || typeof sheet !== 'object') {
            return null;
        }

        return {
            actions: sheet.actions ?? null,
            sections: isArray(sheet.sections) ? sheet.sections : [],
            hidden: isArray(sheet.hidden) ? sheet.hidden : [],
            launchers: isArray(sheet.launchers) ? sheet.launchers : null,
            labels: sheet.labels ?? {},
            header: typeof sheet.header === 'function' ? sheet.header : null,
            menu: typeof sheet.menu === 'function' ? sheet.menu : null,
        };
    }

    /** The label of a form section in the profile's section index. */
    formTitleFor(profile, section) {
        const titles = profile?.form?.titles ?? {};
        if (section.native) {
            return titles[section.name] ?? NATIVE_FORM_TITLES[section.name] ?? section.name;
        }
        const path = section.component?.path ?? section.component?.name;
        return titles[path] ?? path?.split('/').pop()?.replace(/-/g, ' ') ?? 'Section';
    }

    /** Lets the profile drop its unsaved values when an edit of the order is abandoned. */
    discard(order) {
        const profile = this.profileFor(order);
        if (profile && typeof profile.discard === 'function') {
            profile.discard(order);
        }
    }

    /**
     * Lets the profile normalize an order when it starts to apply (e.g. clear dispatch-only values).
     */
    prepare(order) {
        const profile = this.profileFor(order);
        if (profile && typeof profile.prepare === 'function') {
            profile.prepare(order);
        }
        return profile;
    }

    #resolveOrderConfig(orderOrConfig) {
        if (!orderOrConfig) {
            return null;
        }

        // An order-config has a flow; an order references its config.
        if (orderOrConfig.flow !== undefined && orderOrConfig.order_config === undefined) {
            return orderOrConfig;
        }

        return orderOrConfig.order_config ?? null;
    }
}
