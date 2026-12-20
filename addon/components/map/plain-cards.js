import Component from '@glimmer/component';
import { getOwner } from '@ember/application';
import { action } from '@ember/object';
import registerComponent from '@fleetbase/ember-core/utils/register-component';
import MapMarkerCardsComponent from './marker-cards';
import MapMarkerCardLabelComponent from './marker-card/label';
import MapMarkerCardLiveComponent from './marker-card/live';
import MapMarkerCardCustomComponent from './marker-card/custom';
import PlainMapCards from '../../utils/plain-map-cards';

/**
 * `Map::PlainCards`: goes around a Leaflet map that is not the live map and gives its markers, areas
 * and lines the labels and cards of the live map. It yields what each layer hands to its `@onAdd`:
 *
 *     <Map::PlainCards as |onLayer|>
 *         <LeafletMap … as |layers|>
 *             <layers.marker @onAdd={{fn onLayer (hash id=@place.id type="place" record=@place)}} />
 *         </LeafletMap>
 *     </Map::PlainCards>
 *
 * Over a map drawn without templates (`class="is-over"`) it takes its layers instead. Storefront
 * and the customer portal render it outside Fleet-Ops' engine, so it brings its own parts.
 *
 * @arg markers Optional: `[{ id, layer, card }]`; see utils/marker-cards for what an entry says
 * @arg onOpen  Optional: `(entry)`, the Open of a record's card; without it there is none
 */
export default class MapPlainCardsComponent extends Component {
    cards = new PlainMapCards({ onOpen: this.args.onOpen ?? null });

    constructor() {
        super(...arguments);
        const owner = getOwner(this);
        registerComponent(owner, MapMarkerCardsComponent, { as: 'map/marker-cards' });
        registerComponent(owner, MapMarkerCardLabelComponent, { as: 'map/marker-card/label' });
        registerComponent(owner, MapMarkerCardLiveComponent, { as: 'map/marker-card/live' });
        registerComponent(owner, MapMarkerCardCustomComponent, { as: 'map/marker-card/custom' });
        this.bindMarkers();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.cards.dispose();
    }

    @action bindMarkers() {
        for (const { layer, ...entry } of this.args.markers ?? []) {
            this.cards.bind(layer, entry);
        }
    }
}
