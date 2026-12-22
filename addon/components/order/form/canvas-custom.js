import Component from '@glimmer/component';
import missingCustomFields from '../../../utils/missing-custom-fields';

/**
 * F1 · The order type's own fields.
 *
 * - `@manager`: the custom fields manager; `@subject`: whose values they start with
 * - `@section`, `@onToggle(section)`; `@was`: those changed, of an order being edited
 */
export default class OrderFormCanvasCustomComponent extends Component {
    get groups() {
        return this.args.manager?.customFieldGroups ?? [];
    }

    get title() {
        const [group, ...others] = this.groups;
        return others.length ? 'Custom fields' : (group?.name ?? 'Custom fields');
    }

    get needs() {
        const count = missingCustomFields(this.args.manager).length;
        return count ? `${count} required` : null;
    }

    get line() {
        const count = this.groups.reduce((total, group) => total + (group.customFields?.length ?? 0), 0);
        return `${count} ${count === 1 ? 'field' : 'fields'}`;
    }
}
