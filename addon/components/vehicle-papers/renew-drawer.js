import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import PaperForm from '../../utils/vehicle-paper-form';
import { PAPERS_ENDPOINTS, formatPaperDate, dateLocale } from '../../utils/vehicle-papers';

/**
 * Renew or add one paper from Maintenance › Papers, in a drawer, so the page stays where
 * it was. Reads the vehicle's papers (`GET vehicles/{id}/documents`) for the slot the
 * cell stands for; renewing keeps the current paper as history (`replaces`).
 */
export default class VehiclePapersRenewDrawerComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked form = null;
    @tracked slot = null;
    @tracked loadFailed = false;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get vehicle() {
        return this.args.vehicle;
    }

    get locale() {
        return dateLocale(this.intl);
    }

    get kindName() {
        return this.slot?.kind?.name ?? this.args.kind?.name ?? '';
    }

    get inSentence() {
        const name = this.kindName;
        return name.length > 1 && name[1] === name[1].toLowerCase() ? name[0].toLowerCase() + name.slice(1) : name;
    }

    get isRenewal() {
        return Boolean(this.slot?.paper);
    }

    get title() {
        return this.isRenewal ? this.intl.t('vehicle-papers.form.renew-title', { name: this.inSentence }) : this.intl.t('vehicle-papers.form.add-title', { name: this.inSentence });
    }

    get dropTitle() {
        return this.isRenewal ? this.intl.t('vehicle-papers.form.drop-new', { name: this.inSentence }) : this.intl.t('vehicle-papers.form.drop-title');
    }

    get renewNote() {
        const paper = this.slot?.paper;
        if (!paper) {
            return null;
        }
        const date = paper.expires_at ? formatPaperDate(paper.expires_at, this.locale) : null;
        return this.intl.t(date ? 'vehicle-papers.form.renew-note' : 'vehicle-papers.form.renew-note-no-end', { name: this.inSentence, number: paper.number || '—', date });
    }

    get vehicleLine() {
        return [this.vehicle?.name, this.vehicle?.type].filter(Boolean).join(' · ');
    }

    @task *load() {
        try {
            const response = yield this.fetch.get(PAPERS_ENDPOINTS.vehicle(this.vehicle.id), {}, { namespace: 'int/v1' });
            const kindId = this.args.kind?.id;
            this.slot = (response.slots ?? []).find((slot) => slot.kind?.id === kindId) ?? { kind: this.args.kind, paper: null, status: 'missing' };
            const kind = (response.kinds ?? []).find((item) => item.id === kindId) ?? this.slot.kind;
            this.form = new PaperForm({
                vehicle: this.vehicle,
                mode: this.slot.paper ? 'renew' : 'add',
                kind,
                kinds: response.kinds ?? [],
                paper: this.slot.paper,
            });
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        }
    }

    @task *save() {
        if (!this.form?.canSave) {
            return;
        }
        try {
            yield this.form.save(this.fetch);
            this.notifications.success(this.isRenewal ? this.intl.t('vehicle-papers.form.renewed', { name: this.inSentence }) : this.intl.t('vehicle-documents.saved'));
            yield this.args.onSaved?.();
        } catch (error) {
            if (error?.message !== 'upload-failed') {
                this.notifications.serverError(error);
            }
        }
    }

    @action close() {
        this.form?.discard();
        this.args.onClose?.();
    }
}
