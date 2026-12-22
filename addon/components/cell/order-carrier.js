import Component from '@glimmer/component';

/** Table cell: the carrier a booking put on the order (`meta.carrier`: name, logo). */
export default class CellOrderCarrierComponent extends Component {
    get carrier() {
        const carrier = this.args.row?.meta?.carrier;
        return carrier?.name ? carrier : null;
    }
}
