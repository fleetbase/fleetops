import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { schedule } from '@ember/runloop';
import { task } from 'ember-concurrency';
import { setOrderCustomer } from '../../utils/order-customers';
import { draftAttributes, kindsFor } from '../../utils/create-draft';

/**
 * `Order::ProfileForm` — the form of an order type with an extension presentation profile, on the
 * canvas: the profile's `form.sections` in one scroll beside an index of them, and a footer that
 * creates or saves. The sections are the same components as in the classic panel, so the data,
 * defaults and validation are the same.
 *
 * - `@resource`: the order
 * - `@profile`: the presentation profile applying to it
 * - New order: `@onCreate(order)` and `@isCreating` (the new order sheet)
 * - Existing order: `@details`, the order details controller (`orderSaved`, `endOrderEdit`)
 *
 * The profile may label its index (`form.titles`) and its buttons (`form.labels.create`,
 * `form.labels.save`), add a line to the footer (`form.note`), and leave out of a new order the
 * sections that only apply once it exists (`form.skipWhenNew`: native names or component paths).
 * A section may carry a short line beside its heading (`form.subtitles`, by the same names).
 *
 * On the canvas the native route section is the new order form's (`Order::Form::CanvasRoute`): a
 * stop opens beside the sheet with Pick on map, and a customer, a facilitator or a place is made in
 * the same fly-out as there (`Order::Form::CreateFlyout`), also from the window's menu
 * (`startCreateFor`, through `@onReady(form)`).
 *
 * The form draws each section's heading itself; the classic panels inside lose their own header.
 * The index marks each section: ✓ when it holds anything, ○ when it is still empty, – when it has
 * nothing to fill.
 */
const MARKS = { done: '✓', open: '○', none: '–' };
const FILL_LABELS = { done: 'filled', open: 'empty', none: 'nothing to fill' };
const FIELDS = 'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]), textarea, select, .ember-power-select-trigger';

export default class OrderProfileFormComponent extends Component {
    @service orderPresentation;
    @service orderValidation;
    @service notifications;
    @service modalsManager;
    @service events;
    @service canvasShell;
    @service abilities;
    @service store;
    @service orderCreation;
    /** What is open beside the sheet: a stop (`{ kind: 'stop', stop }`) or something being made (`{ kind: 'create', … }`). */
    @tracked flyout = null;
    routeForm = null;
    /** The section the index marks: the one last jumped to, else the first. */
    @tracked current = null;
    body = null;
    /** What the order had changed once the form had opened (a profile's defaults), so Cancel asks only about the user's own changes. */
    opened = null;
    /** Each section's state for the index, by anchor: done, open or none. */
    @tracked fill = {};
    scanTimer = null;

    /** Editing on the order's sheet: whether the order's route made room on the map for this one, once asked (after render). */
    @tracked hasMap = false;
    @tracked mapAsked = false;

    constructor() {
        super(...arguments);
        this.args.onReady?.(this);
        if (this.args.details && this.canvasShell.isCanvas) {
            // The details controller's map state is read while this renders: it is borrowed once that is done.
            schedule('afterRender', () => {
                if (this.isDestroying || this.isDestroyed) {
                    return;
                }
                this.hasMap = this.args.details.borrowMap?.() === true;
                this.mapAsked = true;
            });
        } else {
            this.mapAsked = true;
        }
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.args.onReady?.(null);
        if (this.hasMap) {
            this.args.details.returnMap();
        }
    }

    get order() {
        return this.args.resource;
    }

    /**
     * The route as in the new order form: stops beside the sheet, picked on the map. On the order's sheet
     * only with the map to itself; else (a minimized window) the classic route section.
     */
    get isCanvasRoute() {
        return Boolean(this.canvasShell.isCanvas) && (!this.args.details || this.hasMap);
    }

    /** Until the map is asked for, the route section waits rather than show the classic one for a moment. */
    get isRouteWaiting() {
        return !this.mapAsked;
    }

    @action setRouteForm(form) {
        this.routeForm = form;
    }

    @action openStop(stop) {
        this.flyout = this.flyout?.kind === 'stop' && this.flyout.stop === stop ? null : { kind: 'stop', stop };
    }

    /** Back to the stop something was being made for, or to the sheet. */
    @action closeFlyout() {
        this.flyout = this.flyout?.back ?? null;
    }

    get createLabels() {
        const label = (what) => (kindsFor(what, (permission) => this.abilities.can(permission)).length ? what : null);
        return { customer: label('customer'), facilitator: label('facilitator'), place: label('place') };
    }

    /** Makes a customer, a facilitator or a place beside the order; `use(record)` takes the saved one. */
    @action startCreate({ what, use, saveLabel = null }, term = '') {
        const [{ key, model }] = kindsFor(what, (permission) => this.abilities.can(permission));
        const record = this.store.createRecord(model, draftAttributes(what, key, term));
        const back = this.flyout?.kind === 'create' ? this.flyout.back : this.flyout;
        this.flyout = { kind: 'create', what, back, use, request: { what, kind: key, record, saveLabel } };
    }

    /** From the window's menu. Whether it opened. */
    startCreateFor(what) {
        if (!this.isCanvasRoute || !this.createLabels[what]) {
            return false;
        }
        const use = {
            customer: (record) => setOrderCustomer(this.order, record),
            facilitator: (record) => {
                this.order.setProperties({ facilitator: record, driver: null });
                this.orderCreation.requestServiceQuoteRefresh('details.facilitator.changed', this.order);
            },
            place: (record) => this.routeForm?.takePlace(record),
        }[what];
        this.startCreate({ what, use });
        return true;
    }

    @action useCreated(record) {
        const { use } = this.flyout;
        this.closeFlyout();
        use(record);
    }

    get profile() {
        return this.args.profile ?? this.orderPresentation.profileFor(this.order);
    }

    get isNew() {
        return this.order?.isNew !== false;
    }

    get hiddenFields() {
        return this.orderPresentation.hiddenFieldsFor(this.order);
    }

    get sections() {
        const { profile } = this;
        // A section that has nothing to show before the order exists (`form.skipWhenNew`) is left out of a new one.
        const skip = this.isNew ? (profile?.form?.skipWhenNew ?? []) : [];
        const nameOf = (section) => (section.native ? section.name : (section.component?.path ?? section.component?.name));
        const subtitles = profile?.form?.subtitles ?? {};
        return this.orderPresentation
            .renderableSectionsFor(profile, 'form')
            .filter((section) => !skip.includes(nameOf(section)))
            .map((section) => ({
                ...section,
                title: this.orderPresentation.formTitleFor(profile, section),
                subtitle: subtitles[nameOf(section)] ?? null,
                anchor: section.key.replace(/[^a-z0-9-]+/gi, '-'),
            }));
    }

    get currentKey() {
        return this.current ?? this.sections[0]?.key ?? null;
    }

    get labels() {
        const labels = this.profile?.form?.labels ?? {};
        return { create: labels.create ?? 'Create order', save: labels.save ?? 'Save changes' };
    }

    get note() {
        return this.profile?.form?.note ?? null;
    }

    get canCreate() {
        return this.orderValidation.validate(this.order, null) && !this.args.isCreating;
    }

    fillOf = (anchor) => this.fill[anchor] ?? 'open';
    markOf = (anchor) => MARKS[this.fillOf(anchor)];
    fillLabelOf = (anchor) => `, ${FILL_LABELS[this.fillOf(anchor)]}`;

    @action setBody(element) {
        this.body = element;
        element.addEventListener('input', this.scanSoon);
        element.addEventListener('change', this.scanSoon);
        element.addEventListener('click', this.scanSoon);
        setTimeout(() => {
            this.opened = this.changes();
            this.scan();
        }, 600);
        // Sections from an engine arrive after the form; look again once they have.
        setTimeout(() => this.scan(), 2000);
    }

    @action unsetBody(element) {
        element.removeEventListener('input', this.scanSoon);
        element.removeEventListener('change', this.scanSoon);
        element.removeEventListener('click', this.scanSoon);
        clearTimeout(this.scanTimer);
        this.body = null;
    }

    @action scanSoon() {
        clearTimeout(this.scanTimer);
        this.scanTimer = setTimeout(() => this.scan(), 250);
    }

    /** Which sections hold anything: a field with a value or a choice made. */
    scan() {
        if (!this.body || this.isDestroying || this.isDestroyed) {
            return;
        }
        const fill = {};
        for (const section of this.body.querySelectorAll('[data-profile-section]')) {
            const fields = [...section.querySelectorAll(FIELDS)];
            if (!fields.length) {
                fill[section.dataset.profileSection] = 'none';
                continue;
            }
            const held = fields.some((field) =>
                field.classList.contains('ember-power-select-trigger')
                    ? Boolean(field.querySelector('.ember-power-select-selected-item, .ember-power-select-multiple-option'))
                    : String(field.value ?? '').trim() !== ''
            );
            fill[section.dataset.profileSection] = held ? 'done' : 'open';
        }
        this.fill = fill;
    }

    changes() {
        try {
            return JSON.stringify(this.order?.changedAttributes?.() ?? {});
        } catch {
            return null;
        }
    }

    @action jump(section) {
        this.current = section.key;
        const target = this.body?.querySelector(`[data-profile-section="${section.anchor}"]`);
        const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        target?.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' });
    }

    @action create() {
        if (this.canCreate) {
            this.args.onCreate?.(this.order);
        }
    }

    @task({ drop: true }) *save() {
        try {
            yield this.order.save();
            this.events.trackResourceUpdated?.(this.order);
            yield this.args.details?.orderSaved();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action cancel() {
        const { details } = this.args;
        const leave = () => {
            this.order.rollbackAttributes?.();
            this.orderPresentation.discard(this.order);
            details?.endOrderEdit();
        };

        if (!this.order?.hasDirtyAttributes || (this.opened !== null && this.changes() === this.opened)) {
            leave();
            return;
        }

        this.modalsManager.confirm({
            title: 'Discard your changes?',
            body: 'The order stays as it was.',
            acceptButtonText: 'Discard',
            acceptButtonType: 'danger',
            confirm: (modal) => {
                modal.done();
                leave();
            },
        });
    }
}
