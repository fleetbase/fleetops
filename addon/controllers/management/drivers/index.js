import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action, get } from '@ember/object';
import { buildIdentityStub } from '../../../utils/identity-cell-resource';
import relationValue from '../../../utils/relation-value';

export default class ManagementDriversIndexController extends Controller {
    @service driverActions;
    @service issueActions;
    @service fleetActions;
    @service vendorActions;
    @service vehicleActions;
    @service notifications;
    @service tableContext;
    @service intl;
    @service appCache;
    @service sampleData;

    /** query params */
    @tracked queryParams = this.driverActions.queryParamsFor([
        'page',
        'limit',
        'sort',
        'query',
        'name',
        'drivers_license_number',
        'vehicle',
        'fleet',
        'vendor',
        'phone',
        'country',
        'public_id',
        'internal_id',
        'created_at',
        'updated_at',
        'status',
    ]);
    @tracked page = 1;
    @tracked limit;
    @tracked sort = '-created_at';
    @tracked public_id;
    @tracked internal_id;
    @tracked name;
    @tracked vehicle;
    @tracked fleet;
    @tracked drivers_license_number;
    @tracked phone;
    @tracked status;
    @tracked created_at;
    @tracked updated_at;
    @tracked layout = this.appCache.get('fleetops:drivers:layout', 'table');
    @tracked table;

    hasAssignedVehicle(driver) {
        return Boolean(driver?.vehicle_uuid || driver?.vehicle?.id || driver?.vehicle?.uuid || driver?.vehicle_name);
    }

    async resolveAssignedVehicle(vehicle) {
        if (!vehicle) {
            return null;
        }

        if (typeof vehicle.then === 'function') {
            return await vehicle;
        }

        if (typeof vehicle.loadResource === 'function') {
            return (await vehicle.loadResource()) ?? vehicle;
        }

        return vehicle;
    }

    /** action buttons */
    get actionButtons() {
        return [
            {
                id: 'more',
                component: 'dropdown-button',
                icon: 'display',
                layoutSwitch: true,
                selected: `${this.layout}-view`,
                size: 'xs',
                items: [
                    {
                        id: 'table-view',
                        label: this.intl.t('common.table-view'),
                        viewLabel: this.intl.t('common.table'),
                        icon: 'table-list',
                        onClick: () => this.changeLayout('table'),
                    },
                    {
                        id: 'grid-view',
                        label: this.intl.t('common.grid-view'),
                        viewLabel: this.intl.t('common.grid'),
                        icon: 'grip',
                        onClick: () => this.changeLayout('grid'),
                    },
                ],
                renderInPlace: true,
                helpText: 'Change the layout',
            },
            {
                id: 'refresh',
                icon: 'refresh',
                onClick: this.driverActions.refresh,
                helpText: this.intl.t('common.refresh'),
            },
            {
                id: 'create',
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.driverActions.transition.create,
                permission: 'fleet-ops create driver',
            },
            {
                id: 'import',
                text: this.intl.t('common.import'),
                type: 'magic',
                icon: 'upload',
                onClick: this.driverActions.import,
                permission: 'fleet-ops import driver',
            },
            {
                id: 'export',
                text: this.intl.t('common.export'),
                icon: 'long-arrow-up',
                iconClass: 'rotate-icon-45',
                wrapperClass: 'hidden md:flex',
                onClick: this.driverActions.export,
                permission: 'fleet-ops export driver',
            },
        ];
    }

    /** bulk actions */
    get bulkActions() {
        const selected = this.tableContext.getSelectedRows();

        return [
            {
                id: 'bulk-delete',
                label: this.intl.t('common.delete-selected-count', { count: selected.length }),
                class: 'text-red-500',
                fn: this.driverActions.bulkDelete,
                permission: 'fleet-ops delete driver',
            },
        ];
    }

    /** columns */
    get columns() {
        return [
            {
                id: 'name',
                sticky: true,
                label: this.intl.t('column.name'),
                valuePath: 'name',
                cellComponent: 'cell/driver-identity',
                permission: 'fleet-ops view driver',
                action: this.driverActions.transition.view,
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'public-id',
                label: this.intl.t('column.id'),
                valuePath: 'public_id',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                hidden: false,
                filterComponent: 'filter/string',
            },
            {
                id: 'phone',
                label: this.intl.t('column.phone'),
                valuePath: 'phone',
                cellComponent: 'table/cell/base',
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'phone',
                filterComponent: 'filter/string',
            },
            {
                id: 'drivers-license-number',
                label: this.intl.t('column.license'),
                valuePath: 'drivers_license_number',
                cellComponent: 'table/cell/base',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'vehicle-display-name',
                label: this.intl.t('column.vehicle'),
                cellComponent: 'cell/vehicle-identity',
                permission: 'fleet-ops view vehicle',
                action: async (vehicle) => {
                    try {
                        const resolvedVehicle = await this.resolveAssignedVehicle(vehicle);
                        if (resolvedVehicle) this.vehicleActions.panel.view(resolvedVehicle);
                    } catch (err) {
                        this.notifications.serverError(err);
                    }
                },
                valuePath: 'vehicle.display_name',
                emptyText: '-',
                resourcePath: (driver) =>
                    get(driver, 'vehicle_assigned') ?? relationValue(driver, 'vehicle') ?? buildIdentityStub(driver, { type: 'vehicle', load: () => driver.loadVehicle?.() }),
                modelNamePath: 'display_name',
                resizable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select vehicle to filter by',
                filterParam: 'vehicle',
                model: 'vehicle',
            },
            {
                id: 'internal-id',
                label: this.intl.t('column.internal-id'),
                valuePath: 'internal_id',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'vendor-name',
                label: this.intl.t('column.vendor'),
                cellComponent: 'cell/vendor-identity',
                permission: 'fleet-ops view vendor',
                action: this.vendorActions.panel.view,
                // Driver list responses already include the vendor_name accessor,
                // while the vendor relationship itself is not eager loaded, so a
                // stub carries the name until the vendor is loaded on demand.
                valuePath: 'vendor_name',
                resourcePath: (driver) => relationValue(driver, 'vendor') ?? buildIdentityStub(driver, { type: 'vendor', load: () => driver.loadVendor?.() }),
                modelNamePath: 'name',
                resizable: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select vendor to filter by',
                filterParam: 'vendor',
                model: 'vendor',
            },
            {
                id: 'fleets',
                label: this.intl.t('column.fleet'),
                cellComponent: 'table/cell/link-list',
                cellComponentLabelPath: 'name',
                action: this.fleetActions.panel.view,
                valuePath: 'fleets',
                resizable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/model',
                filterComponentPlaceholder: 'Select fleet to filter by',
                filterParam: 'fleet',
                model: 'fleet',
            },
            {
                id: 'country',
                label: this.intl.t('column.country'),
                valuePath: 'country',
                cellComponent: 'table/cell/country',
                cellClassNames: 'uppercase',
                resizable: true,
                hidden: true,
                sortable: true,
                filterable: true,
                filterParam: 'country',
                filterComponent: 'filter/multi-option',
                filterFetchOptions: 'lookup/countries',
                filterOptionLabel: 'name',
                filterOptionValue: 'cca2',
                multiOptionSearchEnabled: true,
                multiOptionSearchPlaceholder: this.intl.t('common.search-countries'),
            },
            {
                id: 'status',
                label: this.intl.t('column.status'),
                valuePath: 'status',
                cellComponent: 'table/cell/status',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/multi-option',
                filterFetchOptions: 'drivers/statuses',
            },
            {
                id: 'created-at',
                label: this.intl.t('column.created-at'),
                valuePath: 'createdAt',
                sortParam: 'created_at',
                filterParam: 'created_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'updated-at',
                label: this.intl.t('column.updated-at'),
                valuePath: 'updatedAt',
                sortParam: 'updated_at',
                filterParam: 'updated_at',
                resizable: true,
                sortable: true,
                hidden: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'row-actions',
                label: '',
                cellComponent: 'table/cell/dropdown',
                ddButtonText: false,
                ddButtonIcon: 'ellipsis-h',
                ddButtonIconPrefix: 'fas',
                ddMenuLabel: this.intl.t('common.resource-actions', { resource: this.intl.t('resource.driver') }),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    {
                        id: 'view',
                        label: this.intl.t('common.view-resource', { resource: this.intl.t('resource.driver') }),
                        icon: 'eye',
                        fn: this.driverActions.transition.view,
                        permission: 'fleet-ops view driver',
                    },
                    {
                        id: 'edit',
                        label: this.intl.t('common.edit-resource', { resource: this.intl.t('resource.driver') }),
                        icon: 'pencil',
                        fn: this.driverActions.transition.edit,
                        permission: 'fleet-ops update driver',
                    },
                    {
                        separator: true,
                    },
                    {
                        id: 'assign-order',
                        label: this.intl.t('driver.actions.assign-order'),
                        icon: 'clipboard-list',
                        fn: this.driverActions.assignOrder,
                        permission: 'fleet-ops assign-order-for driver',
                    },
                    {
                        id: 'assign-vehicle',
                        label: this.intl.t('driver.actions.assign-vehicle'),
                        icon: 'car',
                        fn: this.driverActions.assignVehicle,
                        permission: 'fleet-ops assign-vehicle-for driver',
                    },
                    {
                        id: 'unassign-orders',
                        label: this.intl.t('driver.actions.unassign-orders'),
                        icon: 'user-minus',
                        fn: this.driverActions.unassignOrders,
                        permission: 'fleet-ops assign-order-for driver',
                        isVisible: (driver) => Number(driver.assigned_orders_count) > 0,
                    },
                    {
                        id: 'unassign-vehicle',
                        label: this.intl.t('driver.actions.unassign-vehicle'),
                        icon: 'link-slash',
                        fn: this.driverActions.unassignVehicle,
                        permission: 'fleet-ops assign-vehicle-for driver',
                        isVisible: (driver) => this.hasAssignedVehicle(driver),
                    },
                    {
                        id: 'locate',
                        label: this.intl.t('driver.actions.locate-driver'),
                        icon: 'location-dot',
                        fn: this.driverActions.locate,
                        permission: 'fleet-ops view driver',
                    },
                    {
                        id: 'create-issue',
                        label: this.intl.t('driver.actions.create-issue'),
                        icon: 'triangle-exclamation',
                        fn: this.createIssue,
                        permission: 'fleet-ops create issue',
                    },
                    {
                        separator: true,
                    },
                    ...this.driverActions.accountRowActionItems(),
                    {
                        separator: true,
                    },
                    {
                        id: 'delete',
                        label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.driver') }),
                        icon: 'trash',
                        fn: this.driverActions.delete,
                        permission: 'fleet-ops delete driver',
                    },
                ],
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
            },
        ];
    }

    @action changeLayout(layout) {
        this.layout = layout;
        this.appCache.set('fleetops:drivers:layout', layout);
    }

    @action createIssue(driver) {
        this.issueActions.modal.create({
            driver,
            driver_uuid: driver.id,
            title: `Issue reported for ${driver.name}`,
        });
    }
}
