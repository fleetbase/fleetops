import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { CHAT_KINDS, MAX_MESSAGE_LENGTH, chatItems } from '../../utils/order-chat';

const ICONS = { customer: 'user', dispatch: 'truck', group: 'users' };

/**
 * `Order::Chat`: an order's messages with its customer, with its driver and with both. It fills
 * whatever it is put in, and reads the thread on screen while it is there.
 *
 * @arg order
 * @arg onClose Shows a close button
 */
export default class OrderChatComponent extends Component {
    @service orderChats;
    @service orderActions;
    @service abilities;
    @service intl;

    chat = this.orderChats.of(this.args.order);
    maxLength = MAX_MESSAGE_LENGTH;

    constructor() {
        super(...arguments);
        this.chat.show();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.chat.hide();
    }

    get driverName() {
        const { order } = this.args;
        return order.driver_assigned?.name || order.driver_name || null;
    }

    get customerName() {
        const { order } = this.args;
        return order.customer?.name || order.customer_name || null;
    }

    get tabs() {
        return CHAT_KINDS.map((kind) => ({
            kind,
            icon: ICONS[kind],
            label: this.intl.t(`order.chat.${kind}`),
            unread: this.chat.summary?.unread?.[kind] || null,
            isOn: this.chat.kind === kind,
        }));
    }

    /** Who reads the thread on screen. */
    get audience() {
        const customer = this.customerName ?? this.intl.t('order.chat.the-customer');
        const driver = this.driverName ?? this.intl.t('order.chat.the-driver');
        return this.intl.t(`order.chat.${this.chat.kind}-audience`, { customer, driver });
    }

    get items() {
        return chatItems(this.chat.thread?.chat?.messages, { kind: this.chat.kind, today: this.intl.t('order.chat.today'), yesterday: this.intl.t('order.chat.yesterday') });
    }

    get problem() {
        return this.chat.problems[this.chat.kind] ?? null;
    }

    get cannotLoad() {
        return this.problem === 'load' && !this.chat.thread;
    }

    /** Why the thread is empty and what to do about it, or null. */
    get empty() {
        const { thread } = this.chat;
        if (!thread || this.items.length) {
            return null;
        }
        const reason = thread.can_write ? 'not_started' : thread.reason;
        const key = { driver_not_assigned: 'no-driver', no_customer: 'no-customer', customer_without_account: 'no-account', closed: 'closed-empty' }[reason] ?? 'empty';
        return {
            title: this.intl.t(`order.chat.${key}`),
            hint: key === 'closed-empty' ? null : this.intl.t(`order.chat.${key}-hint`),
            canAssign: key === 'no-driver' && this.abilities.can('fleet-ops assign-driver-for order'),
        };
    }

    /** Why a thread with messages takes no more, or null. */
    get refusal() {
        const { thread } = this.chat;
        if (!thread || !this.items.length) {
            return null;
        }
        if (thread.can_write) {
            return this.mayWrite ? null : this.intl.t('order.chat.no-permission');
        }
        const key = { closed: 'closed', driver_not_assigned: 'no-driver-hint', customer_without_account: 'no-account-hint', no_customer: 'no-customer-hint' }[thread.reason] ?? 'closed';
        return this.intl.t(`order.chat.${key}`);
    }

    get mayWrite() {
        return this.abilities.can('fleet-ops update order') || this.abilities.can('fleet-ops dispatch order');
    }

    get canWrite() {
        return Boolean(this.chat.thread?.can_write) && this.mayWrite;
    }

    get isSending() {
        return Boolean(this.chat.sending);
    }

    get cannotSend() {
        return this.isSending || !this.chat.draft.trim();
    }

    get placeholder() {
        return this.intl.t(`order.chat.${this.chat.kind}-placeholder`, {
            customer: this.customerName ?? this.intl.t('order.chat.the-customer'),
            driver: this.driverName ?? this.intl.t('order.chat.the-driver'),
        });
    }

    roleOf = (message) => this.intl.t(`order.chat.role-${message.sender?.role === 'customer' || message.sender?.role === 'driver' ? message.sender.role : 'store'}`);

    isPicture = (attachment) => String(attachment.type ?? '').startsWith('image/');

    @action reload() {
        this.chat.load();
        this.chat.refresh();
    }

    @action write(event) {
        this.chat.write(event.target.value);
    }

    @action onKeydown(event) {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing) {
            return;
        }
        event.preventDefault();
        this.send();
    }

    @action send(event) {
        event?.preventDefault?.();
        this.chat.send();
    }

    @action assignDriver() {
        this.orderActions.assignDriver(this.args.order);
    }

    @action toEnd(element) {
        element.scrollTop = element.scrollHeight;
    }
}
