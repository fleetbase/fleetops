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
            time: time(item.created_at),
            style: `background-color: ${dotColor(item.code)}`,
        }));
    }
}
