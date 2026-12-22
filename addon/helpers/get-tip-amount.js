import { helper } from '@ember/component/helper';
import formatCurrency from '@fleetbase/ember-ui/utils/format-currency';
import numbersOnly from '@fleetbase/ember-ui/utils/numbers-only';
import calculatePercentage from '@fleetbase/ember-core/utils/calculate-percentage';

/**
 * A tip as money: a fixed amount, or a percentage ("15%") of the subtotal.
 *
 * Storefront's order summary renders inside the order page through the
 * `fleet-ops:component:order:details` registry, so its templates resolve
 * helpers here; this matches Storefront's own `get-tip-amount`.
 */
export function getTipAmount([tip, subtotal, currency]) {
    let amount = tip;
    if (typeof tip === 'string' && tip.endsWith('%')) {
        amount = calculatePercentage(numbersOnly(tip), subtotal);
    }

    amount = parseInt(amount);
    amount = isNaN(amount) ? 0 : amount;

    return formatCurrency(amount, currency);
}

export default helper(getTipAmount);
