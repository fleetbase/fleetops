import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * `Map::MarkerCard::Custom`: the card of a marker that says itself what it shows: a stop, a past
 * position, a food truck. Its name, badge and picture are read by the `map-marker` descriptor, so
 * it looks like every other card.
 *
 * @arg entry `{ id, card }`; see utils/marker-cards for what a card may say
 * @arg cards The map's MarkerCards
 */
export default class MapMarkerCardCustomComponent extends Component {
    @service intl;
    @service abilities;
    @service notifications;
    @service resourceRegistry;

    get card() {
        return this.args.entry.card;
    }

    get live() {
        const readings = (this.card.live ?? []).filter((reading) => reading?.value);
        return readings.length ? readings : null;
    }

    get canView() {
        const { onOpen, opens } = this.card;
        return Boolean(onOpen || (opens?.record && this.abilities.can(`fleet-ops view ${opens.type}`)));
    }

    get quickActions() {
        const { actions: own = [], point } = this.card;
        const { cards, entry } = this.args;

        return [...own, point && cards.onCenter ? { key: 'center', label: this.intl.t('live-map.card.center'), icon: 'crosshairs', fn: () => cards.onCenter(entry), keepOpen: true } : null];
    }

    @action async onView() {
        const { onOpen, opens } = this.card;
        if (onOpen) {
            onOpen();
            return;
        }

        try {
            await this.resourceRegistry.open(opens.record, { resourceType: opens.type });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
