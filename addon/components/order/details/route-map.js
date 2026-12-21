import OrderFormCanvasMapComponent from '../form/canvas-map';

/** What a route being edited says over the map: how it goes, a better order beside it, and the place being picked. */
export default class OrderDetailsRouteMapComponent extends OrderFormCanvasMapComponent {
    get engine() {
        const { engines = [], proposal } = this.args;
        return engines.find(({ key }) => key === proposal?.engine) ?? null;
    }

    get choosesEngine() {
        return this.args.proposal?.mode === 'shortest' && (this.args.engines?.length ?? 0) > 1;
    }
}
