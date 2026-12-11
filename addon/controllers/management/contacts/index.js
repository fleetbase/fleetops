import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { buildIdentityStub } from '../../../utils/identity-cell-resource';
import relationValue from '../../../utils/relation-value';

export default class ManagementContactsIndexController extends Controller {
    @service contactActions;
    @service tableContext;
    @service intl;
    @service appCache;

    /** query params */
    /**
     * This tab's table registry, e.g. `fleet-ops:contact:table`. The contacts
     * header (`management/contacts.hbs`) renders for whichever tab is open.
     */
    get tableRegistry() {
        return this.contactActions.tableRegistry;
    }

    @tracked queryParams = this.contactActions.queryParamsFor([
        'page',
        'limit',
        'sort',
        'query',
        'public_id',
        'internal_id',
        'created_by',
        'updated_by',
        'status',
        'title',
        'email',
        'phone',
    ]);
    @tracked page = 1;
    @tracked limit;
    @tracked sort = '-created_at';
    @tracked public_id;
    @tracked internal_id;
    @tracked title;
    @tracked email;
    @tracked phone;
    @tracked status;
    @tracked table;
    @tracked layout = this.appCache.get(this.layoutCacheKey, 'table');

    /** cache key that remembers the chosen layout per listing */
    get layoutCacheKey() {
        return 'fleetops:contacts:layout';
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
                        onClick: () => this.setLayout('table'),
                    },
                    {
                        id: 'grid-view',
                        label: this.intl.t('common.grid-view'),
                        viewLabel: this.intl.t('common.grid'),
                        icon: 'grip',
                        onClick: () => this.setLayout('grid'),
                    },
                ],
                renderInPlace: true,
                helpText: this.intl.t('common.change-layout'),
            },
            {
                id: 'refresh',
                icon: 'refresh',
                onClick: this.contactActions.refresh,
                helpText: this.intl.t('common.refresh'),
            },
            {
                id: 'create',
                text: this.intl.t('common.new'),
                type: 'primary',
                icon: 'plus',
                onClick: this.contactActions.transition.create,
                permission: 'fleet-ops create contact',
            },
            {
                id: 'import',
                text: this.intl.t('common.import'),
                type: 'magic',
                icon: 'upload',
                onClick: this.contactActions.import,
                permission: 'fleet-ops import contact',
            },
            {
                id: 'export',
                text: this.intl.t('common.export'),
                icon: 'long-arrow-up',
                iconClass: 'rotate-icon-45',
                wrapperClass: 'hidden md:flex',
                onClick: this.contactActions.export,
                permission: 'fleet-ops export contact',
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
                fn: this.contactActions.bulkDelete,
                permission: 'fleet-ops delete contact',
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
                cellComponent: 'cell/contact-identity',
                action: this.contactActions.transition.view,
                permission: 'fleet-ops view contact',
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
                filterComponent: 'filter/string',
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
                id: 'title',
                label: this.intl.t('column.title'),
                valuePath: 'title',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                hidden: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'email',
                label: this.intl.t('column.email'),
                valuePath: 'email',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'phone',
                label: this.intl.t('column.phone'),
                valuePath: 'phone',
                cellComponent: 'click-to-copy',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/string',
            },
            {
                id: 'address',
                label: this.intl.t('column.address'),
                valuePath: 'address',
                cellComponent: 'cell/place-identity',
                permission: 'fleet-ops view place',
                resourcePath: (contact) => relationValue(contact, 'place') ?? buildIdentityStub(contact, { type: 'place', nameKey: 'address', load: () => contact.get('place') }),
                resizable: true,
                sortable: true,
                filterable: true,
                filterParam: 'address',
                filterComponent: 'filter/string',
            },
            {
                id: 'created-at',
                label: this.intl.t('column.created'),
                valuePath: 'createdAt',
                sortParam: 'created_at',
                resizable: true,
                sortable: true,
                filterable: true,
                filterComponent: 'filter/date',
            },
            {
                id: 'updated-at',
                label: this.intl.t('column.updated'),
                valuePath: 'updatedAt',
                sortParam: 'updated_at',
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
                ddMenuLabel: this.intl.t('common.resource-actions', { resource: this.intl.t('resource.contact') }),
                cellClassNames: 'overflow-visible',
                wrapperClass: 'flex items-center justify-end mx-2',
                sticky: 'right',
                width: 60,
                actions: [
                    {
                        id: 'view',
                        label: this.intl.t('common.view-resource', { resource: this.intl.t('resource.contact') }),
                        icon: 'eye',
                        fn: this.contactActions.transition.view,
                        permission: 'fleet-ops view contact',
                    },
                    {
                        id: 'edit',
                        label: this.intl.t('common.edit-resource', { resource: this.intl.t('resource.contact') }),
                        icon: 'pencil',
                        fn: this.contactActions.transition.edit,
                        permission: 'fleet-ops update contact',
                    },
                    {
                        separator: true,
                    },
                    ...this.contactActions.accountRowActionItems(),
                    {
                        separator: true,
                    },
                    {
                        id: 'delete',
                        label: this.intl.t('common.delete-resource', { resource: this.intl.t('resource.contact') }),
                        icon: 'trash',
                        fn: this.contactActions.delete,
                        permission: 'fleet-ops delete contact',
                    },
                ],
                sortable: false,
                filterable: false,
                resizable: false,
                searchable: false,
            },
        ];
    }

    @action setLayout(layout) {
        this.layout = layout;
        this.appCache.set(this.layoutCacheKey, layout);
    }
}
