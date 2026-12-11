import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

export default class MaintenanceInspectionSubmissionsIndexDetailsController extends Controller {
    @service inspectionSubmissionActions;
    @service hostRouter;
    @service('universe/menu-service') menuService;
    @service intl;
    @tracked overlay;

    get tabs() {
        const registeredTabs = this.menuService.getMenuItems('fleet-ops:component:inspection-submission:details');

        return [
            { route: 'maintenance.inspection-submissions.index.details.index', label: this.intl.t('inspection.record.overview') },
            { route: 'maintenance.inspection-submissions.index.details.photos', label: this.intl.t('inspection.record.photos') },
            { route: 'maintenance.inspection-submissions.index.details.audit', label: this.intl.t('inspection.record.audit') },
            ...(isArray(registeredTabs) ? registeredTabs : []),
        ];
    }

    /**
     * Editing is the one action worth a button of its own; the rest sit behind
     * the ellipsis, which is what the vehicle panel does. Five buttons
     * overflowed the overlay header and pushed the title out of sight.
     */
    get actionButtons() {
        return [
            { id: 'edit', icon: 'edit', fn: this.edit, permission: 'fleet-ops update inspection-submission' },
            {
                id: 'more',
                icon: 'ellipsis-h',
                iconPrefix: 'fas',
                renderInPlace: true,
                items: this.followUpItems,
            },
        ];
    }

    /**
     * A submission raises one issue and one work order, and the server enforces
     * that — `createIssueFromFailures()` hands back what already exists. The
     * console kept offering both anyway, so the same click reported success
     * over and over while creating nothing. What is already raised is linked
     * from the Follow Up panel instead of offered again here.
     */
    get followUpItems() {
        return this.inspectionSubmissionActions.followUpItems(this.model, {
            onDeleted: () => this.hostRouter.transitionTo('console.fleet-ops.maintenance.inspection-submissions.index'),
        });
    }

    @action edit() {
        return this.hostRouter.transitionTo('console.fleet-ops.maintenance.inspection-submissions.index.edit', this.model);
    }
}
