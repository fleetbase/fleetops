import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import formatWhen from '../../utils/driver-panel-date';

const STATUS_BADGE = {
    submitted: { status: 'info', icon: 'hourglass-half' },
    missing: { status: 'danger', icon: 'circle-minus' },
    rejected: { status: 'warning', icon: 'rotate-left' },
    approved: { status: 'success', icon: 'check' },
};

/**
 * The documents the organization asks of a driver, one line each: the name, one grey
 * line saying where it stands, the status, and one action. Approving and sending back
 * happen in a review window beside the file (Modals::DriverDocumentReview).
 * Renders nothing when the organization asks for none.
 */
export default class DriverDocumentsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;

    @tracked documents = [];
    @tracked summary = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get driverId() {
        return this.args.resource?.id;
    }

    get rows() {
        return this.documents.map((document) => {
            const hasFile = Boolean(document.file?.url);
            const isWaiting = document.status === 'submitted';
            const canApprove = hasFile && (isWaiting || document.status === 'rejected');
            const canReject = hasFile && (isWaiting || document.status === 'approved');
            const badge = STATUS_BADGE[document.status] ?? STATUS_BADGE.missing;
            const line = this.lineFor(document);
            return {
                ...document,
                statusLabel: this.intl.t(`driver-documents.status-${document.status}`),
                statusColor: badge.status,
                statusIcon: badge.icon,
                isMissing: document.status === 'missing' || !document.file,
                hasFile,
                isWaiting,
                canApprove,
                canReject,
                line,
                tooltip: [line, document.note].filter(Boolean).join(' · '),
                // The ⋯ menu holds what the one button doesn't already do.
                menuView: isWaiting && hasFile,
                hasMenu: canApprove || canReject,
            };
        });
    }

    get summaryLine() {
        const count = (status) => this.documents.filter((document) => document.status === status).length;
        const parts = [];
        const waiting = count('submitted');
        const back = count('rejected');
        const missing = count('missing');
        if (waiting) {
            parts.push(this.intl.t('driver-documents.summary-waiting', { count: waiting }));
        }
        if (back) {
            parts.push(this.intl.t('driver-documents.summary-back', { count: back }));
        }
        if (missing) {
            parts.push(this.intl.t('driver-documents.summary-missing', { count: missing }));
        }
        if (!parts.length && this.documents.length && count('approved') === this.documents.length) {
            parts.push(this.intl.t('driver-documents.summary-approved'));
        }
        return parts.join(' · ');
    }

    /** The grey line: Sent today, 10:07 / Not sent yet / Sent back 1 Dec by Ana Ruiz / Approved 28 Nov by Ana Ruiz. */
    lineFor(document) {
        if (document.status === 'missing' || !document.file) {
            return this.intl.t('driver-documents.line-missing');
        }
        const by = document.reviewed_by;
        const on = document.reviewed_at ? formatWhen(document.reviewed_at, this.intl, { withTime: false }) : null;
        if ((document.status === 'rejected' || document.status === 'approved') && (on || by)) {
            const key = document.status === 'rejected' ? 'line-back' : 'line-approved';
            if (on && by) {
                return this.intl.t(`driver-documents.${key}-on-by`, { date: on, name: by });
            }
            return on ? this.intl.t(`driver-documents.${key}-on`, { date: on }) : this.intl.t(`driver-documents.${key}-by`, { name: by });
        }
        if (document.submitted_at) {
            return this.intl.t('driver-documents.sent-on', { date: formatWhen(document.submitted_at, this.intl) });
        }
        return this.intl.t(`driver-documents.status-${document.status}`);
    }

    @task *load() {
        if (!this.driverId) {
            return;
        }
        try {
            const { documents, summary } = yield this.fetch.get(`drivers/${this.driverId}/documents`, {});
            this.documents = documents ?? [];
            this.summary = summary ?? null;
        } catch (error) {
            // Nothing to review if the list cannot be read; the panel stays hidden.
            this.documents = [];
        }
    }

    /** Approve or send back one document; true once the server has it. */
    @task *review(document, decision, note) {
        try {
            const result = yield this.fetch.post(`drivers/${this.driverId}/documents/review`, { document: document.key, decision, note });
            this.documents = result.documents ?? this.documents;
            this.summary = result.summary ?? this.summary;
            if (result.status && this.args.resource) {
                this.args.resource.status = result.status;
            }
            this.notifications.success(this.intl.t(result.released ? 'driver-documents.released' : decision === 'approved' ? 'driver-documents.approved' : 'driver-documents.rejected'));
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    @action approve(document) {
        this.review.perform(document, 'approved');
    }

    /** The review window: the file beside what it is, with Approve and Send back. */
    @action openReview(document, sendingBack = false) {
        const resource = this.args.resource;
        this.modalsManager.show('modals/driver-document-review', {
            modalClass: 'modal-xl',
            document,
            driverName: resource?.name || null,
            driverId: resource?.internal_id || resource?.public_id || null,
            held: Boolean(this.summary?.held),
            sentText: document.submitted_at ? formatWhen(document.submitted_at, this.intl) : null,
            sendingBack: sendingBack === true,
            decide: (decision, note) => this.review.perform(document, decision, note),
        });
    }

    @action sendBack(document) {
        this.openReview(document, true);
    }

    @action view(document) {
        if (document.file?.url) {
            window.open(document.file.url, '_blank', 'noopener');
        }
    }
}
