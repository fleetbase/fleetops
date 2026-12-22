import OrderFormServiceRateComponent from './service-rate';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { carrierMoney } from '../../../utils/carrier-format';
import { hasCustomerPerStop, setBillTo, stopCustomers } from '../../../utils/order-customers';

/**
 * F1 · The Service Quote: the rate it comes from, who is billed when stops have different
 * customers, and what it adds up to. It stays mounted while its section is closed, so the quote
 * follows the route.
 */
export default class OrderFormCanvasQuoteComponent extends OrderFormServiceRateComponent {
    @service carrierDispatch;

    /** The carrier chosen in the assign step: its price and what the account adds make the Service Quote. */
    get carrierQuote() {
        const chosen = this.carrierDispatch.chosenFor(this.args.resource);
        if (!chosen) {
            return null;
        }
        return {
            name: `${chosen.carrierName} · ${chosen.serviceName}`,
            cost: carrierMoney(chosen.seen, chosen.currency),
            added: carrierMoney(chosen.quote - chosen.seen, chosen.currency),
            total: carrierMoney(chosen.quote, chosen.currency),
            isReplaced: Boolean(this.args.resource.service_quote_uuid),
        };
    }

    get customers() {
        return stopCustomers(this.args.resource);
    }

    get hasCustomerPerStop() {
        return hasCustomerPerStop(this.args.resource);
    }

    get billToId() {
        const customer = this.args.resource.customer;
        return customer?.uuid ?? customer?.id;
    }

    get hasSeveralQuotes() {
        return this.serviceQuotes.length > 1;
    }

    @action billTo({ target }) {
        const entry = this.customers.find(({ id }) => id === target.value);
        if (entry) {
            setBillTo(this.args.resource, entry.customer);
        }
    }

    /** One quote is the quote; several are a choice. */
    async loadServiceQuotes(serviceRate) {
        await super.loadServiceQuotes(serviceRate);
        if (this.serviceQuotes.length === 1 && !this.args.resource.service_quote_uuid) {
            const [quote] = this.serviceQuotes;
            this.args.resource.service_quote_uuid = quote.uuid ?? quote.id;
        }
    }
}
