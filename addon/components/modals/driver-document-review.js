import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * Reviewing one driver document: the file on the left, what it is on the right,
 * Approve as the one primary action. Send back asks for the reason in the same window.
 * Opened from Driver::Documents; `@options.decide(decision, note)` resolves true once
 * the server has the decision, and the window then closes.
 */
export default class ModalsDriverDocumentReviewComponent extends Component {
    @service modalsManager;
    @tracked sendingBack = false;
    @tracked note = '';
    @tracked busy = null;

    constructor() {
        super(...arguments);
        this.sendingBack = this.args.options?.sendingBack === true;
    }

    get document() {
        return this.args.options?.document ?? {};
    }

    get file() {
        return this.document.file ?? null;
    }

    get contentType() {
        return String(this.file?.content_type ?? '').toLowerCase();
    }

    get fileName() {
        return this.file?.original_filename ?? '';
    }

    get isImage() {
        return this.contentType.startsWith('image/') || /\.(png|jpe?g|webp|gif)$/i.test(this.fileName);
    }

    get isPdf() {
        return this.contentType === 'application/pdf' || /\.pdf$/i.test(this.fileName);
    }

    get canApprove() {
        return Boolean(this.file?.url) && ['submitted', 'rejected'].includes(this.document.status);
    }

    get canReject() {
        return Boolean(this.file?.url) && ['submitted', 'approved'].includes(this.document.status);
    }

    get cannotSendBack() {
        return !this.note.trim() || this.busy !== null;
    }

    @action openFile() {
        if (this.file?.url) {
            window.open(this.file.url, '_blank', 'noopener');
        }
    }

    @action startSendingBack() {
        this.sendingBack = true;
    }

    @action cancelSendingBack() {
        this.sendingBack = false;
        this.note = '';
    }

    @action async approve() {
        await this.decide('approved');
    }

    @action async sendBack() {
        if (this.cannotSendBack) {
            return;
        }
        await this.decide('rejected', this.note.trim());
    }

    async decide(decision, note) {
        this.busy = decision;
        let done = false;
        try {
            done = await this.args.options.decide(decision, note);
        } finally {
            this.busy = null;
        }
        if (done) {
            this.modalsManager.done(this.args.modalId);
        }
    }
}
