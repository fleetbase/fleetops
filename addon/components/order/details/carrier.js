import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task, rawTimeout, didCancel } from 'ember-concurrency';
import { bookingStatus, carrierMoney, carrierTime } from '../../../utils/carrier-format';

const REFRESH_MS = 30000;
const DONE = ['completed', 'canceled', 'cancelled'];

/**
 * F1 · The order's booking with a carrier, in the order sheet: who has it, the driver the carrier sent, what
 * it costs and what the carrier said so far. An order nobody has yet can be sent to a carrier from here.
 *
 * `@order`.
 */
export default class OrderDetailsCarrierComponent extends Component {
    @service carrierDispatch;
    @service notifications;
    @service modalsManager;
    @service abilities;

    @tracked bookings = null;
    @tracked isComparingAlone = false;
    @tracked isShowingAll = false;
    @tracked detailsToggled = null;
    @tracked isBusy = false;

    constructor() {
        super(...arguments);
        this.carrierDispatch.loadUsable();
        this.poll.perform();
    }

    get order() {
        return this.args.order;
    }

    /** Asked again when the order moved or a booking was made elsewhere. */
    get key() {
        return `${this.order?.id}:${this.order?.status}:${this.carrierDispatch.version}`;
    }

    @task({ restartable: true }) *load() {
        if (!this.order?.id) {
            return;
        }
        try {
            const { bookings } = yield this.carrierDispatch.ofOrder(this.order.id);
            this.bookings = bookings ?? [];
        } catch {
            this.bookings = this.bookings ?? [];
        }
    }

    /** A booking moves by itself while it is open. */
    @task *poll() {
        while (true) {
            // rawTimeout: a plain timer, so a test's settled() does not wait on the next refresh
            yield rawTimeout(REFRESH_MS);
            if (this.open && !document.hidden) {
                // the carrier itself is asked, not only what is kept of it: the sheet then moves without a
                // webhook or the scheduled follow-up (a carrier that cannot be reached leaves what is shown)
                try {
                    if (this.open.reference) {
                        yield this.carrierDispatch.refresh(this.open.id);
                    }
                } catch {
                    // the next round asks again
                }
                yield this.load.perform();
            }
        }
    }

    get canBook() {
        return this.abilities.can('fleet-ops book-with carrier');
    }

    get open() {
        return (this.bookings ?? []).find((booking) => booking.is_open) ?? null;
    }

    get proposal() {
        return (this.bookings ?? []).find((booking) => booking.is_proposal) ?? null;
    }

    /** Reads the bookings again. A read that a newer one replaced (the order changed meanwhile) is not a failure. */
    async reload() {
        try {
            await this.load.perform();
        } catch (error) {
            if (!didCancel(error)) {
                throw error;
            }
        }
    }

    /** The booking the card is about: the open one, else the last one a carrier really had. */
    get booking() {
        const booking = this.open ?? (this.bookings ?? []).find((one) => one.reference && one.status !== 'skipped') ?? null;
        if (!booking) {
            return null;
        }
        const status = bookingStatus(booking.status, booking);
        const { driver } = booking;
        return {
            ...booking,
            statusLabel: status.label,
            tone: status.tone,
            money: [
                { label: "Carrier's price", value: carrierMoney(booking.cost, booking.currency) },
                { label: 'Added', value: carrierMoney(booking.margin, booking.currency) },
                { label: 'Service Quote', value: carrierMoney(booking.customer_price, booking.currency), isTotal: true },
            ],
            facts: [
                { label: 'Service', value: booking.service_name ?? booking.service ?? null },
                { label: 'Arrives', value: carrierTime(booking.arrives_at) || null },
                driver?.name ? { label: 'Driver', value: [driver.name, driver.phone].filter(Boolean).join(' · ') } : null,
                driver?.plate || driver?.vehicle ? { label: 'Vehicle', value: [driver.vehicle, driver.plate].filter(Boolean).join(' · ') } : null,
                { label: 'Booked', value: `${carrierTime(booking.created_at)} · ${booking.booked_by === 'rule' ? 'by a rule' : 'by a dispatcher'}` },
            ].filter((fact) => fact?.value),
        };
    }

    @action async copyReference() {
        const { reference } = this.booking ?? {};
        try {
            await navigator.clipboard.writeText(String(reference));
            this.notifications.success("The carrier's reference is copied.");
        } catch {
            this.notifications.warning(`The browser did not allow copying. Select ${reference} and copy it.`);
        }
    }

    get events() {
        const events = [...(this.booking?.events ?? [])].reverse().map((event, index) => ({
            key: event.key ?? `${event.at}:${index}`,
            time: carrierTime(event.at),
            text: event.description ?? bookingStatus(event.status).label,
            where: event.location ?? '',
        }));
        return this.isShowingAll ? events : events.slice(0, 3);
    }

    get moreEvents() {
        return Math.max(0, (this.booking?.events ?? []).length - 3);
    }

    /** Whether the order can still go to a carrier: nobody has it and it is not over. */
    get canSend() {
        const { order } = this;
        return (
            this.canBook &&
            Boolean(this.carrierDispatch.usable) &&
            this.bookings !== null &&
            !this.open &&
            !order?.driver_assigned &&
            !order?.driver_assigned_uuid &&
            !DONE.includes(order?.status)
        );
    }

    /** The carrier chosen while the order was written did not take it: said here until one does. */
    get failure() {
        return this.open ? null : this.carrierDispatch.failureFor(this.order?.id);
    }

    get isShown() {
        return Boolean(this.booking || this.proposal || this.canSend || this.failure);
    }

    /** Brought into view: the section sits well down the sheet, and this is what the dispatcher has to see. */
    @action reveal(element) {
        element.scrollIntoView?.({ block: 'center' });
    }

    @action dismissFailure() {
        this.carrierDispatch.setFailure(this.order.id, null);
    }

    get proposalLine() {
        const { proposal } = this;
        return proposal
            ? `${proposal.carrier_name} · ${proposal.service_name ?? proposal.service} for ${carrierMoney(proposal.cost, proposal.currency)}, Service Quote ${carrierMoney(proposal.customer_price, proposal.currency)}. ${proposal.status_note ?? ''}`
            : null;
    }

    /** In the order's sheet the window is one of its fly-outs (`@controller`), beside the sheet; elsewhere a sheet of its own. */
    get isBeside() {
        return typeof this.args.controller?.showFlyout === 'function';
    }

    get isComparing() {
        return this.isBeside ? this.args.controller.openFlyoutKey === 'carrier' : this.isComparingAlone;
    }

    @action compare() {
        if (this.isBeside) {
            this.args.controller.showFlyout('carrier');
        } else {
            this.isComparingAlone = true;
        }
    }

    @action closeCompare() {
        if (this.isBeside) {
            if (this.isComparing) {
                this.args.controller.closeFlyout();
            }
        } else {
            this.isComparingAlone = false;
        }
    }

    /** What the row says under the carrier's name. */
    get line() {
        const { booking } = this;
        if (!booking) {
            return this.failure ? 'Carrier · the one chosen did not take it' : 'Carrier · one can take this order';
        }
        return ['Carrier', booking.service_name ?? booking.service, booking.reference].filter(Boolean).join(' · ');
    }

    /** A booking that is still moving shows what the carrier said; one that is over is a row until asked. */
    get showsDetails() {
        return this.detailsToggled ?? Boolean(this.open);
    }

    @action toggleDetails() {
        this.detailsToggled = !this.showsDetails;
    }

    @action toggleEvents() {
        this.isShowingAll = !this.isShowingAll;
    }

    async after(message) {
        this.notifications.success(message);
        this.carrierDispatch.changed();
        await this.reload();
        await this.order.reload?.();
    }

    /** The window booked it: the card reads the booking, and the order its new state. */
    @action async booked() {
        this.carrierDispatch.setFailure(this.order.id, null);
        await this.reload();
    }

    @action async refresh() {
        this.isBusy = true;
        try {
            await this.carrierDispatch.refresh(this.booking.id);
            await this.reload();
        } catch (error) {
            this.notifications.error(this.carrierDispatch.reason(error));
        } finally {
            this.isBusy = false;
        }
    }

    @action cancel() {
        const { booking } = this;
        this.modalsManager.confirm({
            title: `Cancel the booking with ${booking.carrier_name}?`,
            body: 'The carrier is told to call it off. It may charge a fee when a driver is on the way already. The order goes back to waiting for a driver.',
            acceptButtonText: 'Cancel booking',
            acceptButtonScheme: 'danger',
            declineButtonText: 'Keep it',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.carrierDispatch.cancel(booking.id);
                    await this.after(`The booking with ${booking.carrier_name} is cancelled.`);
                } catch (error) {
                    this.notifications.error(this.carrierDispatch.reason(error));
                }
                modal.done();
            },
        });
    }

    @action async approve() {
        this.isBusy = true;
        try {
            await this.carrierDispatch.approve(this.proposal.id);
            await this.after(`Sent to ${this.proposal.carrier_name}.`);
        } catch (error) {
            if (error?.price_changed) {
                this.notifications.warning('The price went up since this was proposed. Nothing was booked: say yes again to book at the new price.');
                await this.reload();
            } else {
                this.notifications.error(this.carrierDispatch.reason(error));
            }
        } finally {
            this.isBusy = false;
        }
    }

    @action async skip() {
        this.isBusy = true;
        try {
            await this.carrierDispatch.skip(this.proposal.id);
            await this.reload();
        } catch (error) {
            this.notifications.error(this.carrierDispatch.reason(error));
        } finally {
            this.isBusy = false;
        }
    }
}
