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
 * `form.labels.save`), and add a line to the footer (`form.note`).
 */
export default class OrderProfileFormComponent extends Component {
    @service orderPresentation;
    @service orderValidation;
    @service notifications;
    @service modalsManager;
    @service events;
    /** The section the index marks: the one last jumped to, else the first. */
    @tracked current = null;
    body = null;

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
        return this.orderPresentation.renderableSectionsFor(profile, 'form').map((section) => ({
            ...section,
            title: this.orderPresentation.formTitleFor(profile, section),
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

    @action setBody(element) {
        this.body = element;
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

        if (!this.order?.hasDirtyAttributes) {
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
