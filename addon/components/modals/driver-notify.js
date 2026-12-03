import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * Sending a driver a notification by hand: a title and a message, to one phone or to
 * every phone the driver is signed in on. Opened from Driver::Devices;
 * `@options.send(title, message)` resolves true once it went, and the window then closes.
 */
export default class ModalsDriverNotifyComponent extends Component {
    @service modalsManager;
    @tracked title = '';
    @tracked message = '';
    @tracked busy = false;

    get cannotSend() {
        return this.busy || !this.title.trim() || !this.message.trim();
    }

    @action async send() {
        if (this.cannotSend) {
            return;
        }
        this.busy = true;
        let done = false;
        try {
            done = await this.args.options.send(this.title.trim(), this.message.trim());
        } finally {
            this.busy = false;
        }
        if (done) {
            this.modalsManager.done(this.args.modalId);
        }
    }
}
