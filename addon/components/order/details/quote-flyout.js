import Component from '@glimmer/component';
import { get } from '@ember/object';

/** What an order costs: its service quote, and the way to its invoice when an extension has one. */
export default class OrderDetailsQuoteFlyoutComponent extends Component {
    /** `service_quote` is an async relation, so a proxy that throws on a plain read. */
    get quote() {
        return get(this.args.order, 'purchase_rate.service_quote.content') ?? null;
    }

    get invoicePage() {
        return this.args.pages?.find(({ slug }) => slug === 'invoice') ?? null;
    }
}
