import Component from '@glimmer/component';

/**
 * <Widget::KpiCard @slug="orders_created" @metrics={{this.metrics}} @title="Orders today" @caption="created since 00:00" />
 *
 * One card of the dashboard's KPI strip (S2, C2_Dashboard): a label, a big
 * number and a caption beside it. The strip loads the figures for all its cards.
 *
 * - `@metrics` the loaded metrics by slug; the card waits while there are none.
 * - `@error` why they did not load.
 * - `@ofSlug` a second metric shown as the denominator: "2 / 5".
 * - `@tone` `info` or `warn` colours the number (and `warn` the card's border) when it is not zero.
 * - `@icon` sits beside the label; `@route` makes the card a link.
 *
 * A metric with `delta_pct` shows its change on the period before.
 */
export default class WidgetKpiCardComponent extends Component {
    get metric() {
        return this.args.metrics?.[this.args.slug];
    }

    get value() {
        return Number(this.metric?.value) || 0;
    }

    get total() {
        return this.args.ofSlug ? Number(this.args.metrics?.[this.args.ofSlug]?.value) || 0 : null;
    }

    get hasTotal() {
        return this.total !== null;
    }

    get toneClass() {
        return this.args.tone && this.value > 0 ? `is-${this.args.tone}` : '';
    }

    /** "+12%" and whether that is up; null without a comparison or a change. */
    get delta() {
        const percent = this.metric?.delta_pct;
        if (typeof percent !== 'number' || percent === 0) {
            return null;
        }
        return { text: `${percent > 0 ? '+' : ''}${percent}%`, direction: percent > 0 ? 'up' : 'down' };
    }
}
