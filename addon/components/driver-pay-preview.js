import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, timeout } from 'ember-concurrency';
import { formatMoney } from '../utils/driver-pay-format';

/**
 * The sticky Preview beside the pay plan editor: what a real finished order would pay under
 * the rule being edited. Asks POST fleet-ops/driver-pay/preview again (debounced) whenever the
 * rule changes; "Try another order" takes an order id or tracking number.
 *
 * @argument {Object} rule the rule being edited (replaced, never mutated, on every change)
 * @argument {String} currency the pay currency
 */
export default class DriverPayPreviewComponent extends Component {
    @service fetch;
    @service intl;

    @tracked result = null;
    @tracked failed = false;
    @tracked orderRef = null;
    @tracked orderInput = '';
    @tracked choosingOrder = false;

    constructor() {
        super(...arguments);
        this.load.perform(0);
    }

    get currency() {
        return this.args.currency || 'USD';
    }

    get order() {
        return this.result?.order ?? null;
    }

    get orderFacts() {
        const order = this.order;
        if (!order) {
            return '';
        }
        const parts = [];
        parts.push(this.intl.t('driver-pay.preview-fee', { amount: formatMoney(order.fee ?? 0, order.currency || this.currency) }));
        if (order.distance_m !== null && order.distance_m !== undefined) {
            parts.push(this.intl.t('driver-pay.preview-km', { km: (Number(order.distance_m) / 1000).toFixed(1) }));
        }
        if (order.waypoints !== null && order.waypoints !== undefined) {
            parts.push(this.intl.t('driver-pay.preview-waypoints', { count: order.waypoints }));
        }
        if (order.items !== null && order.items !== undefined) {
            parts.push(this.intl.t('driver-pay.preview-items', { count: order.items }));
        }
        return parts.join(' · ');
    }

    get lines() {
        return (this.result?.lines ?? []).map((line) => {
            const isLimit = line.key === 'min' || line.key === 'max';
            return {
                ...line,
                isLimit,
                amountText: isLimit && !Number(line.amount) ? this.intl.t('driver-pay.preview-met') : formatMoney(line.amount ?? 0, this.currency),
            };
        });
    }

    get totalText() {
        return formatMoney(this.result?.total ?? 0, this.currency);
    }

    get hasNoFee() {
        return (this.result?.notes ?? []).includes('no_fee');
    }

    get noFeeText() {
        const min = Number(this.args.rule?.limits?.min) || 0;
        const zero = formatMoney(0, this.currency);
        return min > 0
            ? this.intl.t('driver-pay.preview-no-fee', { zero, min: formatMoney(min, this.currency) })
            : this.intl.t('driver-pay.preview-no-fee-no-min', { zero });
    }

    get otherCurrency() {
        const orderCurrency = this.order?.currency ? String(this.order.currency).toUpperCase() : null;
        return orderCurrency && orderCurrency !== String(this.currency).toUpperCase() ? orderCurrency : null;
    }

    get hasNothing() {
        return this.result && !this.order && (this.result.lines ?? []).length === 0;
    }

    @action ruleChanged() {
        this.load.perform();
    }

    @action toggleChooser() {
        this.choosingOrder = !this.choosingOrder;
    }

    @action setOrderInput(event) {
        this.orderInput = event.target.value;
    }

    @action tryOrder(event) {
        event?.preventDefault?.();
        const value = String(this.orderInput ?? '').trim();
        this.orderRef = value || null;
        this.choosingOrder = false;
        this.load.perform(0);
    }

    @task({ restartable: true }) *load(wait = 450) {
        if (wait) {
            yield timeout(wait);
        }
        try {
            const payload = { rule: this.args.rule };
            if (this.orderRef) {
                payload.order = this.orderRef;
            }
            this.result = yield this.fetch.post('fleet-ops/driver-pay/preview', payload);
            this.failed = false;
        } catch (error) {
            this.failed = true;
        }
    }
}
