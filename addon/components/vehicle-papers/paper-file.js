import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { guidFor } from '@ember/object/internals';
import { ACCEPTED_FILE_TYPES } from '../../utils/vehicle-papers';

/**
 * The paper itself, beside what it says: a drop zone until a file is chosen, then the
 * file (a photo, or the PDF's first page as the browser shows it) with its name and size
 * and Replace. A paper being corrected shows its own file and keeps it.
 */
export default class VehiclePapersPaperFileComponent extends Component {
    @service intl;

    uid = guidFor(this);
    accept = ACCEPTED_FILE_TYPES.join(',');

    get form() {
        return this.args.form;
    }

    get canReplace() {
        return this.form.mode !== 'correct';
    }

    get fileErrorText() {
        if (this.form.fileError === 'size') {
            return this.intl.t('vehicle-papers.form.file-size');
        }
        return this.form.fileError ? this.intl.t('vehicle-papers.form.file-type') : null;
    }

    get sizeText() {
        const size = Number(this.form.file?.size);
        if (!size) {
            return '';
        }
        if (size >= 1024 * 1024) {
            return `${(size / (1024 * 1024)).toFixed(1)} MB`;
        }
        return `${Math.max(1, Math.round(size / 1024))} KB`;
    }

    @action pick(upload) {
        this.form.pick(upload);
    }
}
