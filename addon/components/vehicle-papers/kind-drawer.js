import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { copyKind } from '../../utils/vehicle-papers';

/**
 * One kind of paper, edited in a drawer beside the kinds table: its name, what its number
 * is called, whether it ends and when it turns amber, which vehicles need it, and whether
 * the driver carries it. Nothing changes in the table until Save kind; every choice that
 * changes vehicles says so before it is saved.
 */
export default class VehiclePapersKindDrawerComponent extends Component {
    @service intl;
    @service abilities;

    @tracked draft = copyKind(this.args.kind);
    original = copyKind(this.args.kind);

    get canEdit() {
        return this.abilities.can('fleet-ops update vehicle');
    }

    get title() {
        return this.args.isNew ? this.intl.t('vehicle-papers.kind.new-title') : this.original.name;
    }

    get nameTaken() {
        const name = this.draft.name.trim().toLowerCase();
        if (!name) {
            return false;
        }
        return (this.args.kinds ?? []).some((kind) => kind.name.trim().toLowerCase() === name && (this.args.isNew || kind.id !== this.original.id));
    }

    get warnDaysValid() {
        if (!this.draft.ends) {
            return true;
        }
        const days = Number(this.draft.warn_days);
        return Number.isInteger(days) && days >= 1 && days <= 365;
    }

    get canSave() {
        const name = this.draft.name.trim();
        return this.canEdit && name.length > 0 && name.length <= 80 && !this.nameTaken && this.warnDaysValid && !(this.draft.needed_by === 'types' && !this.draft.vehicle_types.length);
    }

    get typesOffered() {
        return (this.args.vehicleTypes ?? []).filter((type) => type && !this.draft.vehicle_types.includes(type));
    }

    /** What this kind will do to vehicles once saved, said before Save (state 7). */
    get effect() {
        const { draft, original } = this;
        const wasNeeded = original.needed_by;
        if (draft.needed_by === 'all' && (this.args.isNew || wasNeeded !== 'all')) {
            return { tone: 'warning', text: this.intl.t('vehicle-papers.kind.effect-all') };
        }
        if (draft.needed_by === 'types' && draft.vehicle_types.length) {
            const added = draft.vehicle_types.filter((type) => wasNeeded !== 'all' && !(original.vehicle_types ?? []).includes(type));
            if (added.length) {
                return { tone: 'warning', text: this.intl.t('vehicle-papers.kind.effect-types', { types: added.join(', ') }) };
            }
        }
        if (draft.needed_by === 'none' && !this.args.isNew && wasNeeded !== 'none') {
            return { tone: 'info', text: this.intl.t('vehicle-papers.kind.effect-none') };
        }
        return null;
    }

    get renamed() {
        return !this.args.isNew && this.original.name.trim() !== '' && this.draft.name.trim() !== this.original.name.trim();
    }

    get officeOnlyNote() {
        return this.draft.driver_carries === false;
    }

    @action setText(key, event) {
        this.draft = { ...this.draft, [key]: event.target.value };
    }

    @action setEnds(ends) {
        this.draft = { ...this.draft, ends };
    }

    @action setNeededBy(neededBy) {
        this.draft = { ...this.draft, needed_by: neededBy };
    }

    @action addType(event) {
        const type = event.target.value;
        event.target.value = '';
        if (type && !this.draft.vehicle_types.includes(type)) {
            this.draft = { ...this.draft, needed_by: 'types', vehicle_types: [...this.draft.vehicle_types, type] };
        }
    }

    @action removeType(type) {
        this.draft = { ...this.draft, vehicle_types: this.draft.vehicle_types.filter((item) => item !== type) };
    }

    @action setDriverCarries(event) {
        this.draft = { ...this.draft, driver_carries: event.target.checked };
    }

    @action save() {
        if (!this.canSave) {
            return;
        }
        this.args.onSave?.({ ...this.draft, name: this.draft.name.trim() });
    }

    @action remove() {
        this.args.onDelete?.(this.args.kind);
    }

    @action close() {
        this.args.onClose?.();
    }
}
