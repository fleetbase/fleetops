import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { PAPERS_ENDPOINTS, copyKind, blankKind, serializeKind, defaultNotify } from '../../utils/vehicle-papers';

/**
 * Settings › Vehicle papers: the kinds of paper the organisation's vehicles need, and
 * who in the office is told when one turns amber or ends.
 *
 * Kinds keep their order: it is the order of the slots on a vehicle's Papers tab and of
 * the columns on Maintenance › Papers. Every change is saved whole to
 * `POST settings/vehicle-papers-settings` ({ kinds, notify }); the server gives new kinds
 * their lasting ids. Before the organisation has saved kinds once (`configured: false`)
 * the page starts from the usual papers for its country, all ticked and editable.
 */
export default class VehiclePapersSettingsComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service modalsManager;
    @service abilities;
    @service store;
    @service currentUser;
    @service vehiclePapers;

    @tracked loaded = false;
    @tracked loadFailed = false;
    @tracked kinds = [];
    @tracked notify = defaultNotify();
    @tracked configured = false;
    @tracked vehicleTypes = [];
    @tracked country = null;

    /** First run: the rows offered, each `{ key, kind, picked }`. */
    @tracked starterRows = [];

    /** The kind open in the drawer (a copy), and the index it came from (null when new). */
    @tracked editingKind = null;
    @tracked editingIndex = null;

    /** Telling dispatch, as edited, before Save. */
    @tracked notifyDraft = defaultNotify();
    @tracked recipientNames = {};
    @tracked addingRecipient = false;

    constructor() {
        super(...arguments);
        this.load.perform();
        this.args.onRegister?.(this);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.args.onRegister?.(null, this);
    }

    /** The settings bar's Save: who is told, as drafted. Resolves false when it fails. */
    saveNotifyForPage() {
        if (!this.notifyChanged) {
            return Promise.resolve(true);
        }
        return this.persist.perform(this.kinds, this.notifyDraft, this.intl.t('vehicle-papers.settings.notify-saved'));
    }

    /** The settings bar's Discard: who is told, as saved. */
    discardNotify() {
        this.notifyDraft = defaultNotify(this.notify);
        this.addingRecipient = false;
    }

    get drawerKinds() {
        return this.editingKind ? [this.editingKind] : [];
    }

    get canEdit() {
        return this.abilities.can('fleet-ops update vehicle');
    }

    get isFirstRun() {
        return this.loaded && !this.loadFailed && !this.configured;
    }

    get pickedStarterCount() {
        return this.starterRows.filter((row) => row.picked && row.kind.name.trim() !== '').length;
    }

    get rows() {
        return this.kinds.map((kind, index) => ({
            kind,
            index,
            isFirst: index === 0,
            isLast: index === this.kinds.length - 1,
            numberLabel: kind.number_label,
            ends: kind.ends !== false,
            amber: kind.ends !== false ? this.intl.t('vehicle-papers.settings.amber-days', { days: kind.warn_days }) : null,
            neededBy: this.neededByText(kind),
            neededByNone: kind.needed_by === 'none' || (kind.needed_by === 'types' && !(kind.vehicle_types ?? []).length),
            officeOnly: kind.driver_carries === false,
        }));
    }

    get kindsCountText() {
        return this.intl.t('vehicle-papers.settings.kinds-count', { count: this.kinds.length });
    }

    get recipients() {
        const roles = this.notifyDraft.roles.map((id) => ({
            type: 'role',
            id,
            label: this.intl.t('vehicle-papers.settings.recipient-role', { name: this.recipientNames[`role:${id}`] ?? id }),
        }));
        const people = this.notifyDraft.people.map((id) => ({ type: 'person', id, label: this.recipientNames[`person:${id}`] ?? id }));
        return [...roles, ...people];
    }

    get notifyChanged() {
        return JSON.stringify(this.notifyDraft) !== JSON.stringify(this.notify);
    }

    neededByText(kind) {
        if (kind.needed_by === 'all') {
            return this.intl.t('vehicle-papers.settings.needed-by-all-short');
        }
        if (kind.needed_by === 'types' && (kind.vehicle_types ?? []).length) {
            return kind.vehicle_types.join(', ');
        }
        return this.intl.t('vehicle-documents.status-not_needed');
    }

    /** "Policy number · Ends · 30 days · Every vehicle", for a starter row. */
    starterSummary(kind) {
        const parts = [];
        parts.push(kind.number_label || this.intl.t('vehicle-papers.settings.no-number'));
        if (kind.ends !== false) {
            parts.push(this.intl.t('vehicle-papers.settings.starter-ends'));
            parts.push(this.intl.t('vehicle-papers.settings.starter-days', { days: kind.warn_days }));
        } else {
            parts.push(this.intl.t('vehicle-papers.settings.starter-no-end'));
        }
        if (kind.driver_carries === false) {
            parts.push(this.intl.t('vehicle-papers.settings.starter-office-only'));
        }
        parts.push(this.neededByText(kind));
        return parts.join(' · ');
    }

    get starterView() {
        return this.starterRows.map((row) => ({ ...row, summary: this.starterSummary(row.kind) }));
    }

    @task *load(country = null) {
        try {
            const params = country ? { country } : {};
            const response = yield this.fetch.get(PAPERS_ENDPOINTS.settings, params, { namespace: 'int/v1' });
            this.apply(response, { keepCountry: Boolean(country) });
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        } finally {
            this.loaded = true;
        }
    }

    apply(response = {}, { keepCountry = false } = {}) {
        this.kinds = (response.kinds ?? []).map((kind) => copyKind(kind));
        this.notify = defaultNotify(response.notify ?? {});
        this.notifyDraft = defaultNotify(this.notify);
        this.configured = response.configured === true;
        this.vehicleTypes = response.vehicle_types ?? [];
        if (!keepCountry) {
            this.country = response.country ?? this.currentUser.company?.country ?? null;
        }

        // Kinds that came from papers already on the vehicles stay ticked at the top, so
        // starting from the country's set never loses a paper's name.
        const existing = this.kinds.map((kind, index) => ({ key: `kept-${kind.id ?? index}`, kind: copyKind(kind), picked: true, kept: true }));
        const taken = new Set(this.kinds.map((kind) => kind.name.trim().toLowerCase()));
        const starter = (response.starter ?? [])
            .filter((kind) => !taken.has((kind.name ?? '').trim().toLowerCase()))
            .map((kind, index) => ({ key: `starter-${index}-${kind.name}`, kind: copyKind({ ...kind, id: null }), picked: true, kept: false }));
        this.starterRows = [...existing, ...starter];

        this.loadRecipientNames.perform();
    }

    /** Names for the chips under "To": the settings hold role ids and people's public ids. */
    @task *loadRecipientNames() {
        const names = { ...this.recipientNames };
        for (const id of this.notifyDraft.roles) {
            if (names[`role:${id}`]) continue;
            try {
                const role = yield this.store.findRecord('role', id);
                names[`role:${id}`] = role?.name ?? id;
            } catch (error) {
                names[`role:${id}`] = id;
            }
        }
        for (const id of this.notifyDraft.people) {
            if (names[`person:${id}`]) continue;
            try {
                const user = yield this.store.findRecord('user', id);
                names[`person:${id}`] = user?.name ?? id;
            } catch (error) {
                names[`person:${id}`] = id;
            }
        }
        this.recipientNames = names;
    }

    /** Saves kinds and telling dispatch together, as the server keeps them. */
    @task({ enqueue: true }) *persist(kinds, notify, successMessage) {
        try {
            const response = yield this.fetch.post(PAPERS_ENDPOINTS.settings, { kinds: kinds.map(serializeKind), notify }, { namespace: 'int/v1' });
            this.apply(response);
            this.notifications.success(successMessage ?? this.intl.t('vehicle-papers.settings.saved'));
            this.vehiclePapers.refreshCount();
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            // Show what is saved, not what was tried.
            yield this.load.perform(this.configured ? null : this.country);
            return false;
        }
    }

    // First run

    @action changeCountry(country) {
        this.country = country;
        this.load.perform(country);
    }

    @action toggleStarter(row, event) {
        this.starterRows = this.starterRows.map((item) => (item === row ? { ...item, picked: event.target.checked } : item));
    }

    @action renameStarter(row, event) {
        this.starterRows = this.starterRows.map((item) => (item === row ? { ...item, kind: { ...item.kind, name: event.target.value } } : item));
    }

    @action addStarterKinds() {
        const kinds = this.starterRows.filter((row) => row.picked && row.kind.name.trim() !== '').map((row) => row.kind);
        this.persist.perform(kinds, this.notify, this.intl.t('vehicle-papers.settings.started', { count: kinds.length }));
    }

    /** Start from nothing: keep only the kinds papers already use, so none loses its name. */
    @action startFromNothing() {
        const kept = this.starterRows.filter((row) => row.kept).map((row) => row.kind);
        this.persist.perform(kept, this.notify);
    }

    // Kinds table

    @action addKind() {
        this.editingKind = blankKind();
        this.editingIndex = null;
    }

    @action editKind(row) {
        this.editingKind = copyKind(row.kind);
        this.editingIndex = row.index;
    }

    @action closeDrawer() {
        this.editingKind = null;
        this.editingIndex = null;
    }

    @action async saveKind(kind) {
        const kinds = [...this.kinds];
        if (this.editingIndex === null) {
            kinds.push(kind);
        } else {
            kinds[this.editingIndex] = kind;
        }
        const saved = await this.persist.perform(kinds, this.notify, this.intl.t('vehicle-papers.settings.kind-saved', { name: kind.name }));
        if (saved) {
            this.closeDrawer();
        }
    }

    @action moveKind(row, step) {
        const target = row.index + step;
        if (target < 0 || target >= this.kinds.length) {
            return;
        }
        const kinds = [...this.kinds];
        [kinds[row.index], kinds[target]] = [kinds[target], kinds[row.index]];
        this.kinds = kinds;
        this.persist.perform(kinds, this.notify, this.intl.t('vehicle-papers.settings.order-saved'));
    }

    @action confirmRemoveKind(kind) {
        const index = this.kinds.findIndex((item) => (kind.id ? item.id === kind.id : item === kind));
        this.modalsManager.confirm({
            title: this.intl.t('vehicle-papers.settings.delete-title', { name: kind.name }),
            body: this.intl.t('vehicle-papers.settings.delete-body'),
            acceptButtonText: this.intl.t('vehicle-papers.settings.delete-confirm'),
            acceptButtonScheme: 'danger',
            acceptButtonIcon: 'trash',
            declineButtonText: this.intl.t('common.cancel'),
            confirm: async (modal) => {
                modal.startLoading();
                const kinds = this.kinds.filter((item, i) => i !== index);
                const saved = await this.persist.perform(kinds, this.notify, this.intl.t('vehicle-papers.settings.kind-deleted', { name: kind.name }));
                modal.done();
                if (saved) {
                    this.closeDrawer();
                }
            },
        });
    }

    // Telling dispatch

    @action setNotify(key, event) {
        const value = event?.target ? (event.target.type === 'checkbox' ? event.target.checked : event.target.value) : event;
        this.notifyDraft = { ...this.notifyDraft, [key]: value };
    }

    @action setSummary(event) {
        this.notifyDraft = { ...this.notifyDraft, weekly_summary: event.target.value === 'weekly' };
    }

    @action toggleAddingRecipient() {
        this.addingRecipient = !this.addingRecipient;
    }

    @action addRole(role) {
        if (!role) return;
        const id = role.id;
        this.recipientNames = { ...this.recipientNames, [`role:${id}`]: role.name };
        if (!this.notifyDraft.roles.includes(id)) {
            this.notifyDraft = { ...this.notifyDraft, roles: [...this.notifyDraft.roles, id] };
        }
        this.addingRecipient = false;
    }

    @action addPerson(user) {
        if (!user) return;
        const id = user.public_id ?? user.id;
        this.recipientNames = { ...this.recipientNames, [`person:${id}`]: user.name };
        if (!this.notifyDraft.people.includes(id)) {
            this.notifyDraft = { ...this.notifyDraft, people: [...this.notifyDraft.people, id] };
        }
        this.addingRecipient = false;
    }

    @action removeRecipient(recipient) {
        const key = recipient.type === 'role' ? 'roles' : 'people';
        this.notifyDraft = { ...this.notifyDraft, [key]: this.notifyDraft[key].filter((id) => id !== recipient.id) };
    }

    @action saveNotify() {
        this.persist.perform(this.kinds, this.notifyDraft, this.intl.t('vehicle-papers.settings.notify-saved'));
    }
}
