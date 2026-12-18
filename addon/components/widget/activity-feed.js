import DashboardCardComponent from '../../utils/dashboard-card';
import { time } from './todays-schedule';

/** The dot's colour by status code: done is green, trouble amber, the rest blue. */
export function dotColor(code) {
    const value = String(code ?? '').toUpperCase();
    if (/COMPLETED|DELIVERED|ARRIVED/.test(value)) {
        return '#22C55E';
    }
    if (/FAIL|CANCEL|STALE|EXCEPTION/.test(value)) {
        return '#F59E0B';
    }
    return '#60A5FA';
}

/** The time for today's changes, the date and the time for older ones. */
export function when(iso) {
    const date = new Date(iso ?? NaN);
    const at = time(iso ?? NaN);
    if (!at || date.toDateString() === new Date().toDateString()) {
        return at;
    }
    return `${date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}, ${at}`;
}

/**
 * <Widget::ActivityFeed />
 *
 * "Activity" (S2, C2_Dashboard): the latest order status changes, from
 * `fleet-ops/analytics/dashboard-activity`.
 */
export default class WidgetActivityFeedComponent extends DashboardCardComponent {
    get endpoint() {
        return 'dashboard-activity';
    }

    get items() {
        return (this.data?.items ?? []).map((item) => ({
            text: [item.tracking, item.details || item.status].filter(Boolean).join(' · '),
            time: when(item.created_at),
            style: `background-color: ${dotColor(item.code)}`,
        }));
    }
}
