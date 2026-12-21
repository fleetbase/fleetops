import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { majorUnits, minorUnits } from '../../utils/carrier-format';

/**
 * An overflow rule in a sheet: which orders, after how long without a driver of one's own, to which carrier
 * accounts, and how much it may spend without asking.
 *
 * `@rule` when changing one, `@accounts` the organization's accounts, `@onClose(saved)`.
 */
export default class CarrierRuleFormComponent extends Component {
    @service carrierDispatch;
    @service notifications;
    @service store;

    @tracked draft = this.fresh();
    @tracked error = null;
    @tracked isSaving = false;
    @tracked orderTypes = [];

    constructor() {
        super(...arguments);
        this.loadOrderTypes();
    }

    fresh() {
        const { rule } = this.args;
        const only = rule?.conditions ?? {};
        return {
            name: rule?.name ?? '',
            wait_minutes: String(rule?.wait_minutes ?? 15),
            order_types: [...(only.order_types ?? [])],
            max_weight: only.max_weight ? String(only.max_weight) : '',
            from: only.from ?? '',
            until: only.until ?? '',
            accounts: [...(rule?.accounts ?? [])],
            pick: rule?.pick ?? 'cheapest',
            asks: rule ? rule.approval_limit === null : false,
            approval_limit: rule && rule.approval_limit !== null ? majorUnits(rule.approval_limit) : '',
            daily_budget: rule && rule.daily_budget !== null ? majorUnits(rule.daily_budget) : '',
            currency: rule?.currency ?? '',
        };
    }

    async loadOrderTypes() {
        try {
            const configs = await this.store.query('order-config', { limit: 100 });
            this.orderTypes = [...configs].map((config) => ({ key: config.key, name: config.name })).filter((type) => type.key);
        } catch {
            this.orderTypes = [];
        }
    }

    get title() {
        return this.args.rule ? `Change “${this.args.rule.name}”` : 'New overflow rule';
    }

    get types() {
        const known = new Map(this.orderTypes.map((type) => [type.key, type.name]));
        this.draft.order_types.forEach((key) => known.has(key) || known.set(key, key));
        return [...known].map(([key, name]) => ({ key, name, isOn: this.draft.order_types.includes(key) }));
    }

    get accounts() {
        return (this.args.accounts ?? [])
            .filter((account) => !account.is_missing && (account.capabilities ?? []).includes('book'))
            .map((account) => ({ id: account.id, name: account.name, carrier: account.carrier_name, isOn: this.draft.accounts.includes(account.id), isOff: !account.is_usable }));
    }

    get picks() {
        return [
            { id: 'cheapest', label: 'The cheapest', sub: 'Of every price the carriers give' },
            { id: 'fastest', label: 'The fastest', sub: 'The soonest arrival; the cheaper of two equal ones' },
            { id: 'first', label: 'The first that can', sub: 'The accounts in the order ticked; the first one’s best price' },
        ].map((pick) => ({ ...pick, isOn: pick.id === this.draft.pick }));
    }

    /** The rule in one sentence, as it will behave. */
    get sentence() {
        const { draft } = this;
        const limit = minorUnits(draft.approval_limit);
        const spend =
            draft.asks || limit === null
                ? 'asks a dispatcher before every booking'
                : `books by itself up to ${draft.currency ? `${draft.currency.toUpperCase()} ` : ''}${(limit / 100).toFixed(2)} an order and asks above it`;
        return `An order nobody of your own took within ${draft.wait_minutes || 0} minutes goes to ${draft.pick === 'first' ? 'the first carrier that can take it' : `the ${draft.pick} carrier`}. The rule ${spend}.`;
    }

    set(key, value) {
        this.draft = { ...this.draft, [key]: value };
        this.error = null;
    }

    @action type(key, event) {
        this.set(key, event.target.value);
    }

    @action check(key, event) {
        this.set(key, event.target.checked);
    }

    @action pick(id) {
        this.set('pick', id);
    }

    @action toggle(key, id) {
        const list = this.draft[key];
        this.set(key, list.includes(id) ? list.filter((one) => one !== id) : [...list, id]);
    }

    @action cancel() {
        this.args.onClose?.(false);
    }

    @action async save(event) {
        event?.preventDefault();
        const { draft } = this;
        const limit = minorUnits(draft.approval_limit);
        const budget = minorUnits(draft.daily_budget);
        if (!draft.name.trim()) {
            this.error = 'Give the rule a name.';
            return;
        }
        if (!draft.asks && limit === null) {
            this.error = 'Say how much the rule may spend on an order without asking, or let it ask every time.';
            return;
        }
        if (draft.daily_budget !== '' && budget === null) {
            this.error = 'The day’s budget is an amount of 0 or more, or empty.';
            return;
        }
        const data = {
            name: draft.name.trim(),
            wait_minutes: draft.wait_minutes === '' ? 0 : draft.wait_minutes,
            pick: draft.pick,
            accounts: draft.accounts,
            approval_limit: draft.asks ? null : limit,
            daily_budget: budget,
            currency: draft.currency || null,
            conditions: { order_types: draft.order_types, max_weight: draft.max_weight || null, from: draft.from || null, until: draft.until || null },
        };
        this.isSaving = true;
        try {
            await this.carrierDispatch.saveRule(data, this.args.rule?.id ?? null);
            this.notifications.success(`The rule “${data.name}” is saved.`);
            this.args.onClose?.(true);
        } catch (error) {
            this.error = this.carrierDispatch.reason(error);
        } finally {
            this.isSaving = false;
        }
    }
}
