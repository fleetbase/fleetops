import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

const WARNING_STATUSES = ['error', 'degraded', 'disconnected'];

export default class TelematicHubComponent extends Component {
    @service telematicActions;
    @service hostRouter;
    @tracked table;
    @tracked columns = this.args.columns ?? [];

    get integrations() {
        return Array.from(this.args.integrations ?? []);
    }

    get providers() {
        return Array.from(this.args.providers ?? []);
    }

    get connectedProviderKeys() {
        return new Set(this.integrations.map((integration) => integration.provider).filter(Boolean));
    }

    get hasProviderConnections() {
        return this.integrations.length > 0;
    }

    get providerCards() {
        const connected = this.connectedProviderKeys;

        return this.providers.map((provider) => {
            const integration = this.integrations.find((record) => record.provider === provider.key);

            return {
                ...provider,
                connected: connected.has(provider.key),
                integration,
            };
        });
    }

    get activeProviderCount() {
        return this.integrations.filter((integration) => !['disabled', 'archived'].includes(integration.status)).length;
    }

    get syncedDeviceCount() {
        return this.integrations.reduce((total, integration) => total + Number(integration.meta?.last_sync_total ?? 0), 0);
    }

    get unattachedDeviceCount() {
        return this.integrations.reduce((total, integration) => total + Number(integration.meta?.unattached_devices_count ?? 0), 0);
    }

    get healthWarningCount() {
        return this.integrations.filter((integration) => WARNING_STATUSES.includes(integration.status) || integration.meta?.last_error || integration.meta?.last_sync_error).length;
    }

    /** The stat strip under the window bar: four figures, each with its next step. */
    get kpiWidgets() {
        const providers = this.connectedProviderKeys.size;
        return [
            {
                label: 'Connections',
                value: this.activeProviderCount,
                help: `${providers} provider${providers === 1 ? '' : 's'}`,
                action: 'Connect',
                routeAction: 'create',
            },
            { label: 'Synced devices', value: this.syncedDeviceCount, help: 'Discovered from providers', action: 'Review', routeAction: 'devices' },
            {
                label: 'Unattached devices',
                value: this.unattachedDeviceCount,
                help: this.unattachedDeviceCount > 0 ? 'Need a vehicle' : 'All attached',
                action: 'Attach',
                routeAction: 'attachments',
                isWarning: this.unattachedDeviceCount > 0,
            },
            {
                label: 'Health warnings',
                value: this.healthWarningCount,
                help: this.healthWarningCount > 0 ? 'Stale or failing feeds' : 'All feeds healthy',
                action: 'Review',
                routeAction: 'health',
                isWarning: this.healthWarningCount > 0,
            },
        ];
    }

    /** The table header's buttons: reload and connect a provider. */
    get actionButtons() {
        return [
            { id: 'refresh', icon: 'refresh', helpText: 'Reload', onClick: this.refresh },
            {
                id: 'create',
                text: 'Connect provider',
                type: 'primary',
                icon: 'plus',
                permission: 'fleet-ops create telematic',
                onClick: () => this.telematicActions.transition.create(),
            },
        ];
    }

    statusForProvider(provider) {
        if (provider.connected) {
            return provider.integration?.status ?? 'connected';
        }

        return 'not-connected';
    }

    @action openProvider(provider) {
        if (provider.integration) {
            return this.telematicActions.transition.view(provider.integration);
        }

        return this.telematicActions.transition.create(provider.key);
    }

    @action refresh() {
        return this.telematicActions.refresh();
    }

    @action setupTable(table) {
        this.table = table;
    }

    @action runKpiAction(widget) {
        if (widget.routeAction === 'create') {
            return this.telematicActions.transition.create();
        }

        const integration = this.integrations[0];

        if (!integration) {
            return this.telematicActions.transition.create();
        }

        return this.telematicActions.transition.view(integration);
    }
}
