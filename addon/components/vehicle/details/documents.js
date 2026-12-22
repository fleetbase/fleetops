import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import PaperForm from '../../../utils/vehicle-paper-form';
import { PAPERS_ENDPOINTS, STATUS_RANK, formatPaperDate, dateLocale, daysUntil } from '../../../utils/vehicle-papers';

/**
 * A vehicle's papers: one place per kind of paper the vehicle needs (the kinds are set in
 * Settings › Vehicle papers), in the kinds' order, each Valid, Ends soon, Ended or
 * Missing; then the vehicle's other papers. The panel's one primary action is the most
 * urgent place: Renew an ended paper, else Add a missing one, else Renew one ending soon.
 *
 * Adding, renewing and correcting open a modal with the file beside what it says.
 * Renewing keeps the old paper as history, listed under "Earlier papers". Until the
 * organisation has set its kinds, nothing can be missing: the tab shows the papers the
 * vehicle has and a link to set the kinds up.
 *
 * Read from `GET vehicles/{id}/documents`; each write returns the same shape.
 */
export default class VehicleDetailsDocumentsComponent extends Component {
    @service formSheet;
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;
    @service abilities;
    @service vehiclePapers;

    @tracked documents = [];
    @tracked slots = [];
    @tracked other = [];
    @tracked history = [];
    @tracked kinds = [];
    @tracked configured = false;
    @tracked loadFailed = false;
    @tracked openHistory = {};

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get vehicle() {
        return this.args.resource ?? this.args.vehicle;
    }

    get locale() {
        return dateLocale(this.intl);
    }

    get canEdit() {
        return this.abilities.can('fleet-ops update vehicle');
    }

    get driverName() {
        return this.vehicle?.driver_name || this.vehicle?.driver?.name || null;
    }

    get driverFirstName() {
        return this.driverName ? this.driverName.split(' ')[0] : null;
    }

    get vehicleLine() {
        const vehicle = this.vehicle ?? {};
        const makeModel = [vehicle.make, vehicle.model].filter(Boolean).join(' ');
        const parts = [];
        if (makeModel) parts.push({ text: makeModel });
        if (vehicle.plate_number) parts.push({ text: vehicle.plate_number, mono: true });
        const name = vehicle.name || vehicle.display_name;
        if (name && name !== makeModel) parts.push({ text: name });
        return parts.map((part, index) => ({ ...part, last: index === parts.length - 1 }));
    }

    /** The slot to act on first: ended, then missing, then ending soon. */
    get urgentKindId() {
        const urgent = this.slots
            .filter((slot) => ['expired', 'missing', 'expiring'].includes(slot.status))
            .sort((a, b) => STATUS_RANK[a.status] - STATUS_RANK[b.status] || this.slots.indexOf(a) - this.slots.indexOf(b));
        return urgent[0]?.kind?.id ?? null;
    }

    get slotRows() {
        const urgent = this.urgentKindId;
        return this.slots.map((slot) =>
            this.presentRow({ paper: slot.paper, next: slot.next, kind: slot.kind, status: slot.status, needed: true, isUrgent: Boolean(urgent) && slot.kind?.id === urgent })
        );
    }

    /** Before kinds are set every paper is listed here, and nothing can be missing. */
    get otherRows() {
        const papers = this.configured ? this.other : this.documents;
        return papers.map((paper) => this.presentRow({ paper, kind: this.kindOf(paper), status: paper.status, needed: false, isUrgent: false }));
    }

    /** Earlier papers that no listed paper's kind accounts for. */
    get looseHistory() {
        const shownKinds = new Set([...this.slotRows, ...this.otherRows].map((row) => row.kindId).filter(Boolean));
        return this.history.filter((paper) => !paper.kind_id || !shownKinds.has(paper.kind_id)).map((paper) => this.presentHistory(paper));
    }

    get looseHistoryOpen() {
        return Boolean(this.openHistory.__loose);
    }

    get headline() {
        if (!this.configured) {
            return null;
        }
        const count = (status) => this.slots.filter((slot) => slot.status === status).length;
        const parts = [];
        // "food_truck" reads "food truck".
        const type = this.vehicle?.type ? String(this.vehicle.type).replace(/[_-]+/g, ' ') : null;
        parts.push(type ? this.intl.t('vehicle-papers.panel.needed-for-type', { count: this.slots.length, type }) : this.intl.t('vehicle-papers.panel.needed', { count: this.slots.length }));
        if (count('expired')) parts.push(this.intl.t('vehicle-papers.panel.count-ended', { count: count('expired') }));
        if (count('expiring')) parts.push(this.intl.t('vehicle-papers.panel.count-ending', { count: count('expiring') }));
        if (count('missing')) parts.push(this.intl.t('vehicle-papers.panel.count-missing', { count: count('missing') }));
        return parts.join(' · ');
    }

    get isEmpty() {
        return !this.slotRows.length && !this.otherRows.length;
    }

    kindOf(paper) {
        if (!paper?.kind_id) {
            return null;
        }
        return this.kinds.find((kind) => kind.id === paper.kind_id) ?? { id: paper.kind_id, name: paper.kind_name, number_label: paper.number_label ?? null, ends: true };
    }

    fullKind(kind) {
        return this.kinds.find((item) => item.id === kind?.id) ?? kind;
    }

    /** "Needed for every vehicle." / "Needed for HGV and Van over 3.5 t." */
    neededText(kind) {
        const full = this.fullKind(kind);
        if (full?.needed_by === 'types' && (full.vehicle_types ?? []).length) {
            const types = full.vehicle_types.map((type) => String(type).replace(/[_-]+/g, ' '));
            const list = types.length > 1 ? `${types.slice(0, -1).join(', ')} ${this.intl.t('vehicle-papers.and')} ${types[types.length - 1]}` : types[0];
            return this.intl.t('vehicle-papers.panel.needed-for-types', { types: list });
        }
        return this.intl.t('vehicle-papers.panel.needed-for-all');
    }

    /** What the status line says beside the badge. */
    dateText(paper, status) {
        if (!paper) {
            return null;
        }
        const ends = paper.expires_at ? formatPaperDate(paper.expires_at, this.locale) : null;
        const starts = paper.issued_at ? formatPaperDate(paper.issued_at, this.locale) : null;
        if (status === 'expired' && ends) {
            return this.intl.t('vehicle-papers.panel.ended-on', { date: ends });
        }
        if (status === 'expiring' && ends) {
            const days = paper.days_left ?? daysUntil(paper.expires_at);
            return this.intl.t('vehicle-papers.panel.ends-in', { date: ends, count: days });
        }
        if (status === 'valid' && ends) {
            // A renewal filed early shows its whole period.
            if (starts && daysUntil(paper.issued_at) > 0) {
                return `${starts} – ${ends}`;
            }
            return this.intl.t('vehicle-papers.valid-to', { date: ends });
        }
        return null;
    }

    presentRow({ paper, next = null, kind, status, needed, isUrgent }) {
        const kindId = kind?.id ?? paper?.kind_id ?? null;
        const isMissing = status === 'missing' || !paper;
        const name = kind?.name ?? paper?.kind_name ?? paper?.title;
        const numberLabel = kind?.number_label ?? paper?.number_label ?? null;
        const officeOnly = kind?.driver_carries === false;
        const effectiveStatus = isMissing ? 'missing' : status;
        const canRenew = !isMissing && kind?.ends !== false && ['expired', 'expiring', 'valid'].includes(status);
        const history = kindId ? this.history.filter((item) => item.kind_id === kindId).map((item) => this.presentHistory(item)) : [];
        const key = kindId ?? paper?.id;

        let missingText = null;
        if (isMissing) {
            missingText = `${this.intl.t('vehicle-papers.panel.not-on-file')} ${this.neededText(kind)}`;
            if (!officeOnly && this.driverFirstName) {
                missingText = `${missingText} ${this.intl.t('vehicle-papers.panel.driver-sees-missing', { name: this.driverFirstName })}`;
            }
        }

        return {
            key,
            kind,
            kindId,
            paper,
            status: effectiveStatus,
            needed,
            isMissing,
            name,
            title: paper && paper.title && paper.title !== name ? paper.title : null,
            numberLabel: numberLabel || (paper?.number ? this.intl.t('vehicle-documents.field-number') : null),
            officeOnly,
            missingText,
            dateText: this.dateText(paper, status),
            canRenew,
            primaryAdd: isUrgent && isMissing,
            primaryRenew: isUrgent && ['expired', 'expiring'].includes(status),
            showRenewButton: canRenew && ['expired', 'expiring'].includes(status),
            next,
            nextText: next ? this.nextText(next) : null,
            history,
            historyOpen: Boolean(this.openHistory[key]),
        };
    }

    /** A renewal filed before it starts: the current paper stays with the driver until then. */
    nextText(next) {
        const starts = next.issued_at ? formatPaperDate(next.issued_at, this.locale) : null;
        return starts ? this.intl.t('vehicle-papers.panel.next-starts', { date: starts }) : this.intl.t('vehicle-papers.panel.next-waiting');
    }

    presentHistory(paper) {
        const starts = paper.issued_at ? formatPaperDate(paper.issued_at, this.locale) : null;
        const ends = paper.expires_at ? formatPaperDate(paper.expires_at, this.locale) : null;
        const period = starts && ends ? `${starts} – ${ends}` : (ends ?? starts ?? '');
        const replacedOn = paper.replaced_at ? formatPaperDate(paper.replaced_at, this.locale, false) : null;
        let replaced = null;
        if (replacedOn && paper.replaced_by) {
            replaced = this.intl.t('vehicle-papers.panel.replaced-on-by', { date: replacedOn, name: paper.replaced_by });
        } else if (replacedOn) {
            replaced = this.intl.t('vehicle-papers.panel.replaced-on', { date: replacedOn });
        }
        return { paper, name: paper.kind_name ?? paper.title, number: paper.number, line: [period, replaced].filter(Boolean).join(' · ') };
    }

    apply(response = {}) {
        this.documents = response.documents ?? [];
        this.slots = response.slots ?? [];
        this.other = response.other ?? [];
        this.history = response.history ?? [];
        this.kinds = response.kinds ?? [];
        // An older server sends only `documents`: show them all, with nothing missing.
        this.configured = response.configured === true && Array.isArray(response.slots);
    }

    @task *load() {
        try {
            const response = yield this.fetch.get(PAPERS_ENDPOINTS.vehicle(this.vehicle.id), {}, { namespace: 'int/v1' });
            this.apply(response);
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        }
    }

    @task *remove(paper) {
        try {
            const response = yield this.fetch.delete(PAPERS_ENDPOINTS.paper(this.vehicle.id, paper.id), {}, { namespace: 'int/v1' });
            this.apply(response);
            this.notifications.success(this.intl.t('vehicle-documents.deleted'));
            this.vehiclePapers.refreshCount();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** "Insurance certificate" reads "insurance certificate" mid-sentence; "MOT certificate" keeps its capitals. */
    inSentence(name) {
        if (!name) return '';
        return name.length > 1 && name[1] === name[1].toLowerCase() ? name[0].toLowerCase() + name.slice(1) : name;
    }

    footNote(kind) {
        if (kind?.driver_carries === false) {
            return this.intl.t('vehicle-papers.form.office-only-note');
        }
        if (this.driverFirstName) {
            return this.intl.t('vehicle-papers.form.driver-sees', { name: this.driverFirstName });
        }
        return this.intl.t('vehicle-papers.form.drivers-see');
    }

    /** Opens the modal. `mode`: add, renew or correct. */
    openForm(mode, row = {}) {
        const kind = row.kind ? this.fullKind(row.kind) : null;
        const form = new PaperForm({
            vehicle: this.vehicle,
            mode,
            kind: row.needed || (kind && mode !== 'add') ? kind : null,
            kinds: this.kinds,
            paper: row.paper ?? null,
        });
        const name = this.inSentence(row.name ?? kind?.name ?? '');
        const titles = {
            add: name ? this.intl.t('vehicle-papers.form.add-title', { name }) : this.intl.t('vehicle-papers.form.add-other-title'),
            renew: this.intl.t('vehicle-papers.form.renew-title', { name }),
            correct: this.intl.t('vehicle-papers.form.correct-title', { name }),
        };
        let renewNote = null;
        if (mode === 'renew' && row.paper) {
            const ends = row.paper.expires_at ? formatPaperDate(row.paper.expires_at, this.locale) : null;
            renewNote = this.intl.t(ends ? 'vehicle-papers.form.renew-note' : 'vehicle-papers.form.renew-note-no-end', {
                name,
                number: row.paper.number || '—',
                date: ends,
            });
        }

        this.formSheet.show('modals/vehicle-paper-form', {
            title: titles[mode],
            vehicleLine: this.vehicleLine,
            needed: Boolean(row.needed),
            renewNote,
            footNote: this.footNote(form.kind),
            acceptButtonText: mode === 'renew' ? this.intl.t('vehicle-papers.form.save-renewal') : this.intl.t('vehicle-documents.save'),
            form,
            keepOpen: true,
            sheetSize: 'lg',
            decline: () => form.discard(),
            confirm: async (modal) => {
                if (!form.canSave) {
                    return;
                }
                modal.startLoading();
                try {
                    const response = await form.save(this.fetch);
                    this.apply(response);
                    this.notifications.success(mode === 'renew' ? this.intl.t('vehicle-papers.form.renewed', { name }) : this.intl.t('vehicle-documents.saved'));
                    this.vehiclePapers.refreshCount();
                    modal.done();
                } catch (error) {
                    if (error?.message !== 'upload-failed') {
                        this.notifications.serverError(error);
                    }
                    modal.stopLoading();
                }
            },
        });
    }

    @action add(row) {
        this.openForm('add', row);
    }

    @action addOther() {
        this.openForm('add', { needed: false });
    }

    @action renew(row) {
        this.openForm('renew', row);
    }

    @action correct(row) {
        this.openForm('correct', row);
    }

    @action view(paper) {
        if (paper?.file?.url) {
            window.open(paper.file.url, '_blank', 'noopener');
        }
    }

    @action toggleHistory(key) {
        this.openHistory = { ...this.openHistory, [key]: !this.openHistory[key] };
    }

    @action confirmRemove(row) {
        const paper = row.paper;
        this.modalsManager.confirm({
            title: this.intl.t('vehicle-documents.delete-title', { title: row.name ?? paper.title }),
            body: row.needed ? this.intl.t('vehicle-papers.panel.delete-needed-body') : this.intl.t('vehicle-documents.delete-body'),
            acceptButtonText: this.intl.t('vehicle-papers.panel.delete-confirm'),
            acceptButtonScheme: 'danger',
            acceptButtonIcon: 'trash',
            declineButtonText: this.intl.t('common.cancel'),
            confirm: async (modal) => {
                modal.startLoading();
                await this.remove.perform(paper);
                modal.done();
            },
        });
    }
}
