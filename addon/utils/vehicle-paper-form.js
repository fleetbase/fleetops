import { tracked } from '@glimmer/tracking';
import { PAPERS_ENDPOINTS, ACCEPTED_FILE_TYPES, MAX_FILE_BYTES, toInputDate } from './vehicle-papers';

/**
 * What one paper says, as it is typed: for adding a paper to a slot, renewing one
 * (the old paper is kept as history: `replaces`), or correcting one. Shared by the
 * vehicle's Papers tab (a modal) and Maintenance › Papers (a drawer).
 *
 * `mode` is `add`, `renew` or `correct`. `kind` is the slot's kind when the paper fills
 * one; for another paper the kind is picked from `kinds`, or left empty and named.
 */
export default class PaperForm {
    @tracked kindId = null;
    @tracked title = '';
    @tracked number = '';
    @tracked issuer = '';
    @tracked holder = '';
    @tracked issued_at = '';
    @tracked expires_at = '';
    @tracked notes = '';
    @tracked upload = null;
    @tracked previewUrl = null;
    @tracked fileError = null;

    constructor({ vehicle, mode = 'add', kind = null, kinds = [], paper = null, fixedKind = false } = {}) {
        this.vehicle = vehicle;
        this.mode = mode;
        this.kinds = kinds;
        this.paper = paper;
        this.slotKind = kind;
        this.fixedKind = fixedKind || Boolean(kind);
        this.kindId = kind?.id ?? paper?.kind_id ?? null;

        if (paper && mode === 'correct') {
            this.title = paper.title ?? '';
            this.number = paper.number ?? '';
            this.issuer = paper.issuer ?? '';
            this.holder = paper.holder ?? '';
            this.issued_at = toInputDate(paper.issued_at);
            this.expires_at = toInputDate(paper.expires_at);
            this.notes = paper.notes ?? '';
        }

        if (paper && mode === 'renew') {
            // The same insurer and holder, as a rule; the number and dates are the new paper's.
            this.issuer = paper.issuer ?? '';
            this.holder = paper.holder ?? '';
        }
    }

    /** The kind the paper is filed under, or null for a paper named by its title. */
    get kind() {
        if (this.slotKind) {
            return this.slotKind;
        }
        return this.kinds.find((kind) => kind.id && kind.id === this.kindId) ?? null;
    }

    get numberLabel() {
        return this.kind ? this.kind.number_label : null;
    }

    /** A kind with no number field (`number_label: null`) shows none; a paper named by hand always can have one. */
    get hasNumber() {
        return !this.kind || Boolean(this.kind.number_label);
    }

    get ends() {
        return this.kind ? this.kind.ends !== false : true;
    }

    get warnDays() {
        return this.kind?.warn_days ?? 30;
    }

    get needsTitle() {
        return !this.kind;
    }

    get needsFile() {
        return this.mode !== 'correct';
    }

    /** The file shown on the left: the one just picked, else the paper's own. */
    get file() {
        if (this.upload) {
            return { name: this.upload.name, size: this.upload.size, type: this.upload.type, url: this.previewUrl, isNew: true };
        }
        const file = this.paper?.file;
        if (file && this.mode === 'correct') {
            return { name: file.original_filename, size: file.file_size, type: file.content_type, url: file.url, isNew: false };
        }
        return null;
    }

    get isImage() {
        return Boolean(this.file?.type?.startsWith('image/')) && this.file?.type !== 'image/heic';
    }

    get isPdf() {
        return this.file?.type === 'application/pdf';
    }

    get canSave() {
        if (this.needsFile && !this.upload) {
            return false;
        }
        if (this.needsTitle && this.title.trim() === '') {
            return false;
        }
        return !this.fileError;
    }

    setField(key, value) {
        this[key] = value;
    }

    /** A file from the picker or the drop zone; a second one replaces the first. */
    pick(upload) {
        if (!upload || upload === this.upload) {
            return;
        }
        const type = upload.type || upload.file?.type || '';
        if (type && !ACCEPTED_FILE_TYPES.includes(type)) {
            this.fileError = 'type';
            upload.queue?.remove?.(upload);
            return;
        }
        if (upload.size > MAX_FILE_BYTES) {
            this.fileError = 'size';
            upload.queue?.remove?.(upload);
            return;
        }
        this.fileError = null;
        this.release();
        if (this.upload && this.upload !== upload) {
            this.upload.queue?.remove?.(this.upload);
        }
        this.upload = upload;
        try {
            this.previewUrl = upload.file ? URL.createObjectURL(upload.file) : null;
        } catch (error) {
            this.previewUrl = null;
        }
    }

    release() {
        if (this.previewUrl) {
            try {
                URL.revokeObjectURL(this.previewUrl);
            } catch (error) {
                // Nothing to free.
            }
            this.previewUrl = null;
        }
    }

    /** Leaving without saving: let go of the picked file. */
    discard() {
        this.release();
        this.upload?.queue?.remove?.(this.upload);
        this.upload = null;
    }

    attributes() {
        const attributes = {
            kind_id: this.kind?.id ?? null,
            title: this.kind ? this.title || null : this.title.trim(),
            number: this.hasNumber ? this.number.trim() : '',
            issuer: this.issuer.trim(),
            holder: this.holder.trim(),
            issued_at: this.issued_at || '',
            expires_at: this.ends ? this.expires_at || '' : '',
            notes: this.notes.trim(),
        };
        if (this.mode === 'renew' && this.paper?.id) {
            attributes.replaces = this.paper.id;
        }
        return attributes;
    }

    /**
     * Uploads the file (for a new or renewed paper) and saves what it says.
     * Returns the vehicle's papers as the server now has them.
     */
    async save(fetch) {
        const vehicleId = this.vehicle.id ?? this.vehicle.uuid;
        const attributes = this.attributes();

        if (this.mode === 'correct') {
            return fetch.put(PAPERS_ENDPOINTS.paper(vehicleId, this.paper.id), attributes, { namespace: 'int/v1' });
        }

        const file = await fetch.uploadFile.perform(this.upload, {
            path: `uploads/fleet-ops/vehicle-documents/${this.vehicle.public_id ?? vehicleId}`,
            subject_uuid: this.vehicle.uuid ?? vehicleId,
            subject_type: 'fleet-ops:vehicle',
            type: 'vehicle_document',
        });
        if (!file) {
            throw new Error('upload-failed');
        }
        const response = await fetch.post(PAPERS_ENDPOINTS.vehicle(vehicleId), { ...attributes, file: file.id }, { namespace: 'int/v1' });
        this.release();
        return response;
    }
}
