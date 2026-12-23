import Service, { inject as service } from '@ember/service';
import OrderChat from '../utils/order-chat';

/** Each order's chats, one for all that show them; see utils/order-chat. */
export default class OrderChatsService extends Service {
    @service fetch;
    @service socket;
    @service currentUser;

    #chats = new Map();

    /** @param {Object} order The order model */
    of(order) {
        const id = order.public_id;
        if (!this.#chats.has(id)) {
            this.#chats.set(id, new OrderChat({ order, fetch: this.fetch, socket: this.socket, companyId: this.currentUser.companyId }));
        }

        return this.#chats.get(id);
    }
}
