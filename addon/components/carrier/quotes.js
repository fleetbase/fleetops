import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { guidFor } from '@ember/object/internals';
import { draftKey, offerRows, orderDraft } from '../../utils/carrier-format';

/** Whose number a stop answers on. A place's own comes first; then the organization at the pickup, the customer at a drop-off. */
const WHOSE = { place: "the place's own", organization: "your organization's: the place has none", customer: "the customer's: the place has none" };

/**
 * What each carrier would charge for an order, side by side: every service of every account that is on,
 * the cheapest first, and why an account cannot take it.
 *
 * `@order`; `@chosenKey` the row that is chosen (`account:service`); `@onPick(row)`; `@pickLabel`;
 * `@onSelect(row)` makes the rows a choice of one, with no button of their own;
 * `@busyKey` the row being booked; `@limit` shows only that many rows; `@onLoaded(rows, refusals)`.
 */
export default class CarrierQuotesComponent extends Component {
    @service carrierDispatch;

    @tracked offers = null;
    /** Who the carrier's driver would call at each stop, and whose number each one is. */
    @tracked contacts = [];
    @tracked error = null;

    radioName = `${guidFor(this)}-quote`;

    /** The places and items the prices are for: asked again when they change. */
    get key() {
        const { order } = this.args;
        return order?.isNew || !order?.id ? draftKey(orderDraft(order)) : `${order.id}:${this.carrierDispatch.version}`;
    }

    get rows() {
        const rows = offerRows(this.offers).map((row) => ({ ...row, isChosen: row.key === this.args.chosenKey, isBusy: row.key === this.args.busyKey }));
        return this.args.limit ? rows.slice(0, this.args.limit) : rows;
    }

    get more() {
        return this.args.limit ? Math.max(0, offerRows(this.offers).length - this.args.limit) : 0;
    }

    get refusals() {
        return (this.offers ?? []).filter((offer) => offer.cannot);
    }

    /** The short list says why nobody can take it only when it has no price to show. */
    get showsRefusals() {
        return !this.args.limit || !this.rows.length;
    }

    get isEmpty() {
        return this.offers !== null && !this.offers.length;
    }

    @task({ restartable: true }) *load() {
        this.error = null;
        try {
            const { offers, contacts } = yield this.carrierDispatch.quotes(this.args.order);
            this.offers = offers ?? [];
            this.contacts = (contacts ?? []).map((contact) => ({ ...contact, whose: WHOSE[contact.from] ?? 'add one to the place' }));
            this.args.onLoaded?.(offerRows(this.offers), this.refusals, this.contacts);
        } catch (error) {
            this.offers = [];
            this.error = this.carrierDispatch.reason(error, 'The carriers could not be asked.');
        }
    }

    @action pick(row) {
        this.args.onPick?.(row);
    }

    @action select(row) {
        this.args.onSelect?.(row);
    }
}
