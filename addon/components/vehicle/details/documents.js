import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

const TYPES = ['insurance', 'registration', 'roadworthiness', 'operator_licence', 'permit', 'tax', 'other'];
const STATUS_COLORS = { valid: 'success', expiring: 'warning', expired: 'danger', no_expiry: 'info' };

const blankDraft = () => ({ document_type: 'insurance', title: '', number: '', issuer: '', holder: '', expires_at: '', notes: '' });

/**
 * A vehicle's papers: insurance, registration, roadworthiness, operator licence,
 * permits. The organization keeps them here; the vehicle's driver reads them in
 * the Navigator app and shows them at the roadside, so each has a kind, a
 * number, who issued it and when it ends.
 *
 * Each paper is a file uploaded with the vehicle as its subject, described by
 * `/int/v1/vehicles/{id}/documents`.
 */
export default class VehicleDetailsDocumentsComponent extends Component {
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;

    @tracked documents = [];
    @tracked editing = null; // null, 'new', or the id of the paper being edited
    @tracked draft = blankDraft();
    @tracked pickedFile = null;

    acceptedFileTypes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic'];

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get vehicle() {
        return this.args.resource ?? this.args.vehicle;
    }

    get types() {
        return TYPES.map((value) => ({ value, label: this.intl.t(`vehicle-documents.type-${value}`) }));
    }

    get rows() {
        return this.documents.map((document) => ({
            ...document,
            typeLabel: this.intl.t(`vehicle-documents.type-${document.type}`),
            statusLabel: this.intl.t(`vehicle-documents.status-${document.status}`),
            statusColor: STATUS_COLORS[document.status] ?? 'info',
            isEditing: this.editing === document.id,
        }));
    }

    get canSave() {
        return this.editing === 'new' ? Boolean(this.pickedFile) : true;
    }

    @task *load() {
        try {
            const { documents } = yield this.fetch.get(`vehicles/${this.vehicle.id}/documents`, {}, { namespace: 'int/v1' });
            this.documents = documents ?? [];
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *save() {
        const attributes = { ...this.draft };
        try {
            let result;
            if (this.editing === 'new') {
                const file = yield this.fetch.uploadFile.perform(this.pickedFile, {
                    path: `uploads/fleet-ops/vehicle-documents/${this.vehicle.public_id ?? this.vehicle.id}`,
                    subject_uuid: this.vehicle.id,
                    subject_type: 'fleet-ops:vehicle',
                    type: 'vehicle_document',
                });
                if (!file) return;
                result = yield this.fetch.post(`vehicles/${this.vehicle.id}/documents`, { ...attributes, file: file.id }, { namespace: 'int/v1' });
            } else {
                result = yield this.fetch.put(`vehicles/${this.vehicle.id}/documents/${this.editing}`, attributes, { namespace: 'int/v1' });
            }
            this.documents = result.documents ?? this.documents;
            this.notifications.success(this.intl.t('vehicle-documents.saved'));
            this.stopEditing();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *remove(document) {
        try {
            const result = yield this.fetch.delete(`vehicles/${this.vehicle.id}/documents/${document.id}`, {}, { namespace: 'int/v1' });
            this.documents = result.documents ?? this.documents.filter((d) => d.id !== document.id);
            this.notifications.success(this.intl.t('vehicle-documents.deleted'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action startAdding() {
        this.editing = 'new';
        this.draft = blankDraft();
        this.pickedFile = null;
    }

    @action startEditing(document) {
        this.editing = document.id;
        this.pickedFile = null;
        this.draft = {
            document_type: document.type,
            title: document.title ?? '',
            number: document.number ?? '',
            issuer: document.issuer ?? '',
            holder: document.holder ?? '',
            expires_at: document.expires_at ?? '',
            notes: document.notes ?? '',
        };
    }

    @action stopEditing() {
        this.editing = null;
        this.draft = blankDraft();
        this.pickedFile = null;
    }

    @action setField(key, event) {
        this.draft = { ...this.draft, [key]: event?.target ? event.target.value : event };
    }

    @action pickFile(file) {
        this.pickedFile = file;
    }

    @action view(document) {
        if (document.file?.url) {
            window.open(document.file.url, '_blank', 'noopener');
        }
    }

    @action confirmRemove(document) {
        this.modalsManager.confirm({
            title: this.intl.t('vehicle-documents.delete-title', { title: document.title }),
            body: this.intl.t('vehicle-documents.delete-body'),
            confirm: async (modal) => {
                modal.startLoading();
                await this.remove.perform(document);
                modal.done();
            },
        });
    }
}
