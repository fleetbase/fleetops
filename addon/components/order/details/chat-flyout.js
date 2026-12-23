import Component from '@glimmer/component';
import { inject as service } from '@ember/service';

/** An order's chats beside it, with a call to whoever the thread on screen is with. */
export default class OrderDetailsChatFlyoutComponent extends Component {
    @service orderChats;

    get chat() {
        return this.orderChats.of(this.args.order);
    }

    get phone() {
        const { kind } = this.chat;
        if (kind === 'group') {
            return null;
        }
        if (kind === 'dispatch') {
            return this.args.driver?.phone ?? null;
        }
        return this.args.customers?.find(({ id }) => this.chat.kindFor(id) === kind)?.phone ?? null;
    }
}
