import DashboardCardComponent from '../../utils/dashboard-card';

/**
 * <Widget::TodaysSchedule />
 *
 * "Today's schedule" (S2, C2_Dashboard): the next scheduled orders through
 * tonight, each with its time, driver and route, from
 * `fleet-ops/analytics/dashboard-schedule`.
 */
export default class WidgetTodaysScheduleComponent extends DashboardCardComponent {
    get endpoint() {
        return 'dashboard-schedule';
    }

    get items() {
        return (this.data?.items ?? []).map((item) => ({ ...item, time: time(item.scheduled_at), detail: [item.label ?? item.id, item.route].filter(Boolean).join(' · ') }));
    }

    get unscheduled() {
        return this.data?.unscheduled ?? 0;
    }
}

/** HH:mm in the browser's time zone. */
export function time(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '';
    }
    return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
}
