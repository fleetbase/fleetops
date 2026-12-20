import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * `Order::ChatButton`: opens and closes an order's chat (`Order::Chat`) and counts its unread
 * messages. Whoever lays out the order shows the chat while `orderChats.of(order).isOpen`.
 *
 * @arg order
 * @arg onOpen Called when it opens the chat, to go where the chat is shown
 */
export default class OrderChatButtonComponent extends Component {
    @service orderChats;
    @service intl;

    chat = this.orderChats.of(this.args.order);

    constructor() {
        super(...arguments);
        this.chat.hold();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.chat.letGo();
    }

    get label() {
        const { unread } = this.chat;
        return unread ? this.intl.t('order.chat.messages-unread', { count: unread }) : this.intl.t('order.chat.messages');
    }

    get count() {
        return this.chat.unread > 99 ? '99+' : this.chat.unread;
    }

    @action toggle() {
        if (this.chat.isOpen) {
            this.chat.close();
            return;
        }
        this.chat.open();
        this.args.onOpen?.();
    }
}
