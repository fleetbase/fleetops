import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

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
    /** The section the index marks: the one last jumped to, else the first. */
    @tracked current = null;
    body = null;
    /** What the order had changed once the form had opened (a profile's defaults), so Cancel asks only about the user's own changes. */
    opened = null;
    /** Each section's state for the index, by anchor: done, open or none. */
    @tracked fill = {};
    scanTimer = null;

    get order() {
        return this.args.resource;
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
