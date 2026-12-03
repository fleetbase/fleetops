import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { guidFor } from '@ember/object/internals';

/**
 * The fields of one paper, beside its file: the kind, the number (named by the kind:
 * "Policy number", "Disc number"), who issued it, the holder, the dates and notes.
 * `@form` is a PaperForm (utils/vehicle-paper-form). `@compact` lays the fields in one
 * column, for a drawer.
 */
export default class VehiclePapersPaperFieldsComponent extends Component {
    @service intl;

    uid = guidFor(this);

    get form() {
        return this.args.form;
    }

    get numberLabel() {
        return this.form.numberLabel || this.intl.t('vehicle-documents.field-number');
    }

    /** Kinds offered for a paper that doesn't fill a slot: every kind, then "Something else". */
    get kindOptions() {
        return (this.form.kinds ?? []).filter((kind) => kind.id).map((kind) => ({ id: kind.id, name: kind.name, selected: kind.id === this.form.kindId }));
    }

    get previousNumber() {
        return this.form.mode === 'renew' ? this.form.paper?.number : null;
    }

    @action set(key, event) {
        this.form.setField(key, event?.target ? event.target.value : event);
    }

    @action pickKind(event) {
        this.form.setField('kindId', event.target.value || null);
    }
}
