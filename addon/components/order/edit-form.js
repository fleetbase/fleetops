import OrderNewFormComponent from './new-form';
import { cached, tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, get } from '@ember/object';
import { next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import SubjectCustomFields from '@fleetbase/ember-core/library/subject-custom-fields';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import orderDraft from '../../utils/order-draft';
import missingCustomFields from '../../utils/missing-custom-fields';
import { draftChanges, draftInput, readDraft, toldLine } from '../../utils/order-changes';
import { draftRouteStops } from '../../utils/route-draft';

const blank = (value) => String(value ?? '').trim();
const isFile = (value) => /^(file:|data:|\{)/.test(blank(value));
const fieldLine = (value) => (isFile(value) ? 'A file' : blank(value) || 'Empty');

/**
 * `Order::EditForm`: an order in the new order's form, filled in, in place of its details. It
 * works on a copy: a changed field says what it was and can be put back, the bar at the bottom
 * has them all, and one save takes everything that changed and nothing else.
 *
 * What the order's status locks is the server's to say (`orders/{id}/edit`), with its reason. A
 * finished order shows all of it locked, but for its files and metadata.
 *
 * - `@resource`: the order; `@stops`: its rows (`stopRows`)
 * - `@details`: the details controller, which lends the map and closes this
 */
export default class OrderEditFormComponent extends OrderNewFormComponent {
    @service orderActions;
    @service modalsManager;
    @service notifications;
    @tracked rules = null;
    @tracked isListing = false;
    @tracked hasMap = false;
    /** Whose values the custom fields start with: another one draws them afresh. */
    @tracked fieldSubject = { custom_field_values: [] };

    constructor() {
        super(...arguments);
        const { resource, stops, details } = this.args;
        this.source = resource;
        this.rowsWere = [...stops];
        this.driven = details.driven;
        this.draft = orderDraft(resource, this.rowsWere);
        this.before = readDraft(this.draft, this.rowsWere);
        this.isMultiple = true;
        this.valuesWere = Object.fromEntries([...(resource.custom_field_values ?? [])].map((record) => [record.custom_field_uuid, { value: record.value, value_type: record.value_type }]));
        this.load.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        if (this.hasMap) {
            this.args.details.returnMap();
        }
        const made = [...this.draft.payload.entities, ...this.before.items.map(({ record }) => record)].filter((item) => item.isNew);
        next(() => made.forEach((item) => !item.isDestroyed && item.unloadRecord?.()));
    }

    @task *load() {
        try {
            const rules = yield this.orderActions.editRules(this.source);
            this.hasMap = rules.stage !== 'terminal' && this.args.details.borrowMap();
            this.rules = rules;
            if (this.draft.order_config) {
                yield this.loadCustomFields(this.draft.order_config);
            }
        } catch (error) {
            this.notifications.serverError(error);
            if (!this.rules) {
                this.args.details.endOrderEdit();
            }
        }
    }

    /** Fields of their own, not the ones a new order of this type may be filling in. */
    @action async loadCustomFields(orderConfig) {
        const manager = new SubjectCustomFields({ owner: this, subject: orderConfig });
        manager.setProperties(Object.entries(this.valuesWere).map(([fieldId, value]) => ({ fieldId, ...value })));
        await manager.load({ group: true });
        if (!this.isDestroying && orderConfig === this.draft.order_config) {
            this.customFields = manager;
            this.showFieldValues();
        }
    }

    showFieldValues() {
        this.fieldSubject = {
            custom_field_values: Object.entries(this.customFields.getProperties()).map(([custom_field_uuid, { value, value_type }]) => ({ custom_field_uuid, value, value_type })),
        };
    }

    // -------------------------------------------------------------------------
    // The order as the form reads it
    // -------------------------------------------------------------------------

    get order() {
        return this.draft;
    }

    get stops() {
        return draftRouteStops(this.draft, this.rowsWere);
    }

    get title() {
        return this.source.tracking ?? this.source.public_id;
    }

    // -------------------------------------------------------------------------
    // What is locked
    // -------------------------------------------------------------------------

    get isOver() {
        return this.rules?.stage === 'terminal';
    }

    get locked() {
        return this.rules?.locked ?? {};
    }

    /** In a sentence, before anyone tries. */
    get banner() {
        const { rules } = this;
        const driver = this.source.driver_assigned?.name;
        if (this.isOver) {
            return { title: this.locked.notes, text: 'You can still add files and metadata, comment on it, or correct its activity.' };
        }
        if (rules?.stage === 'in_transit') {
            return {
                title: driver ? `${driver} has this order.` : 'This order is on its way.',
                text: `Items and the schedule are locked. The route, customer and notes can still change${driver ? `, and ${driver.split(' ')[0]} is told` : ''}.`,
            };
        }
        if (rules?.stage === 'ready') {
            return { title: 'This order is ready.', text: 'Items can only be taken off, and its dispatch time only moved earlier.' };
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // What changed
    // -------------------------------------------------------------------------

    get draftChanges() {
        return draftChanges(this.before, this.draft);
    }

    get fieldChanges() {
        const manager = this.customFields;
        return Object.entries(manager?.values ?? {})
            .filter(([id, { value }]) => blank(value) !== blank(this.valuesWere[id]?.value))
            .map(([id, { value }]) => ({
                key: `field:${id}`,
                label: manager.getFields().find((field) => field.id === id)?.label ?? 'Custom field',
                was: fieldLine(this.valuesWere[id]?.value),
                now: fieldLine(value),
                undo: () => {
                    manager.setField(id, this.valuesWere[id]?.value ?? '', this.valuesWere[id]?.value_type);
                    this.showFieldValues();
                },
            }));
    }

    get quoteWas() {
        const quote = get(this.source, 'purchase_rate.service_quote.content') ?? null;
        return quote ? formatCurrency(quote.amount, quote.currency) : 'None';
    }

    get quoteLine() {
        const quote = this.selectedQuote;
        return quote ? formatCurrency(quote.amount, quote.currency) : this.quoteWas;
    }

    get quoteChanges() {
        if (!this.draft.service_quote_uuid) {
            return [];
        }
        const undo = () => this.draft.setProperties({ service_quote_uuid: null, servicable: false });
        return [{ key: 'quote', label: 'Service Quote', was: this.quoteWas, now: this.quoteLine, undo }];
    }

    /** Listed and undone one by one. Putting back a stop, or when they start, draws the route again. */
    @cached
    get changes() {
        return [...this.draftChanges.filter(({ isQuiet }) => !isQuiet), ...this.quoteChanges, ...this.fieldChanges].map((change) => ({
            ...change,
            undo: () => {
                change.undo();
                if (change.isRoute || change.key === 'customer') {
                    this.routeForm?.changed();
                }
            },
        }));
    }

    get was() {
        return Object.fromEntries(this.changes.map((change) => [change.key, change]));
    }

    get fieldsWere() {
        return this.changes.filter(({ key }) => key.startsWith('field:'));
    }

    get itemsWere() {
        return this.changes.filter(({ key }) => key === 'items');
    }

    get quotesWere() {
        return this.changes.filter(({ key }) => key === 'quote');
    }

    get changesLine() {
        const count = this.changes.length;
        return count ? `${count} ${count === 1 ? 'change' : 'changes'}` : null;
    }

    get told() {
        return toldLine(this.draftChanges, this.before, this.draft);
    }

    get missing() {
        if (this.isOver) {
            return null;
        }
        const place = this.stops.find((stop) => !stop.place);
        const labels = [
            place ? `a place for stop ${place.label}` : null,
            this.draft.pod_required && !this.draft.pod_method ? 'a proof method' : null,
            ...missingCustomFields(this.customFields),
        ];
        const left = labels.filter(Boolean);
        return left.length ? `Still needed: ${left.join(', ')}` : null;
    }

    get canSave() {
        return this.changes.length > 0 && !this.missing;
    }

    @action toggleList() {
        this.isListing = !this.isListing;
    }

    // -------------------------------------------------------------------------
    // Leaving it
    // -------------------------------------------------------------------------

    @action discard() {
        const { details } = this.args;
        if (!this.changes.length) {
            details.endOrderEdit();
            return;
        }
        this.modalsManager.confirm({
            title: `Discard ${this.changesLine}?`,
            body: 'The order stays as it was.',
            acceptButtonText: 'Discard',
            acceptButtonType: 'danger',
            confirm: (modal) => {
                modal.done();
                details.endOrderEdit();
            },
        });
    }

    get input() {
        const { fieldChanges } = this;
        const values = this.customFields?.getProperties() ?? {};
        return {
            ...draftInput(this.before, this.draft, this.source),
            ...(fieldChanges.length
                ? { custom_field_values: fieldChanges.map(({ key }) => ({ custom_field_uuid: key.slice('field:'.length), ...values[key.slice('field:'.length)] })) }
                : {}),
            ...(this.draft.service_quote_uuid ? { service_quote_uuid: this.draft.service_quote_uuid } : {}),
        };
    }

    @task({ drop: true }) *save() {
        const { told } = this;
        try {
            yield this.orderActions.saveEdit(this.source, this.input);
            yield this.args.details.orderSaved(told?.replace(' is told', ' was told'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Another order like this one. */
    @action duplicate() {
        this.orderCreation.startFrom = this.source;
        this.args.details.openNewOrder();
    }

    @action correct() {
        this.args.details.endOrderEdit();
        this.args.details.showFlyout('update');
    }
}
