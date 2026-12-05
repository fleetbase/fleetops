import Controller from '@ember/controller';

/** An order's tracking statuses as activity-feed changes, only its own (not its children's). */
export function orderChanges(order) {
    const own = order?.tracking_number_uuid;
    return (order?.tracking_statuses ?? [])
        .filter((status) => !own || status.tracking_number_uuid === own)
        .map((status) => ({ title: status.status, detail: status.details, at: status.created_at }));
}

export default class OperationsOrdersIndexDetailsActivityController extends Controller {
    get changes() {
        return orderChanges(this.model);
    }
}
