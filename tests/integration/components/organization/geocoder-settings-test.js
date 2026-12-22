import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, select, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const url = { key: 'url', label: 'Server URL', type: 'url', required: true, help: null, default: null, options: [] };
const apiKey = { key: 'api_key', label: 'API key', type: 'secret', required: false, help: 'Only for a hosted server that asks for one.', default: null, options: [] };
const layer = { key: 'layer', label: 'Layer', type: 'select', required: true, help: null, default: 'address', options: [{ value: 'address', label: 'Addresses' }, { value: 'venue', label: 'Venues' }] }; // prettier-ignore

const system = {
    allowed: true,
    provider: null,
    settings: { photon: { url: '', api_key: '', layer: 'address' }, pelias: { url: '' }, nominatim: { url: '' } },
    secrets: { photon: { api_key: false } },
    providers: [
        { key: 'photon', name: 'Photon', description: 'Open-source geocoder built on OpenStreetMap data.', available: true, schema: [url, apiKey, layer] },
        { key: 'pelias', name: 'Pelias', description: 'Open-source geocoder.', available: true, schema: [url] },
        { key: 'nominatim', name: 'Nominatim', available: false, schema: [url] },
    ],
    source: 'system',
    active_provider: 'google',
    active_provider_name: 'Google Maps',
    system_provider: 'google',
    system_provider_name: 'Google Maps',
};

const own = {
    ...system,
    provider: 'photon',
    settings: { ...system.settings, photon: { url: 'https://photon.example.com', api_key: '', layer: 'venue' } },
    secrets: { photon: { api_key: true } },
    source: 'organization',
    active_provider: 'photon',
    active_provider_name: 'Photon',
};

class FetchStubService extends Service {
    calls = [];
    settings = system;
    testResponse = { status: 'ok', provider: 'photon', result: { address: '1 Unter den Linden, Berlin, DE', latitude: 52.517, longitude: 13.3889 } };

    get(path) {
        this.calls.push(['get', path]);

        return this.settings instanceof Error ? Promise.reject(this.settings) : Promise.resolve(this.settings);
    }

    post(path, body) {
        this.calls.push(['post', path, body]);

        if (path === 'fleet-ops/settings/geocoder-test') {
            return this.testResponse instanceof Error ? Promise.reject(this.testResponse) : Promise.resolve(this.testResponse);
        }

        return this.saveResponse instanceof Error ? Promise.reject(this.saveResponse) : Promise.resolve(this.saveResponse ?? own);
    }

    delete(path) {
        this.calls.push(['delete', path]);

        return this.clearResponse instanceof Error ? Promise.reject(this.clearResponse) : Promise.resolve(system);
    }

    get changes() {
        return this.calls.filter(([method]) => method !== 'get');
    }
}

class NotificationsStubService extends Service {
    successes = [];
    errors = [];

    success(message) {
        this.successes.push(message);
    }

    serverError(error) {
        this.errors.push(error);
    }
}

class AbilitiesStubService extends Service {
    denied = [];

    can(ability) {
        return !this.denied.includes(ability);
    }
}

module('Integration | Component | organization/geocoder-settings', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStubService);
        this.owner.register('service:notifications', NotificationsStubService);
        this.owner.register('service:abilities', AbilitiesStubService);
    });

    test('allowed, it offers the system geocoder and the providers the administrator allows', async function (assert) {
        await render(hbs`<Organization::GeocoderSettings />`);

        assert.dom('[data-test-geocoder-in-use]').includesText('System · Google Maps');
        assert.dom('[data-test-geocoder-use-system]').doesNotExist();
        assert.dom('[data-test-geocoder-not-allowed]').doesNotExist();
        assert.dom('[data-test-geocoder-provider]').hasValue('');
        assert.dom('[data-test-geocoder-provider] option').exists({ count: 4 });
        assert.dom('[data-test-geocoder-provider] option:first-child').hasText('System geocoder · Google Maps');
        // Google is not offered, and a provider that is not installed cannot be chosen
        assert.dom('[data-test-geocoder-provider] option[value="google"]').doesNotExist();
        assert.dom('[data-test-geocoder-provider] option[value="nominatim"]').isDisabled();
        assert.dom('[data-test-geocoder-provider] option[value="nominatim"]').hasText('Nominatim · not installed');
        // The system geocoder has nothing for the organization to fill in or test
        assert.dom('[data-test-geocoder-field]').doesNotExist();
        assert.dom('[data-test-geocoder-test]').doesNotExist();
    });

    test('switching provider draws that provider fields from its schema', async function (assert) {
        await render(hbs`<Organization::GeocoderSettings />`);

        await select('[data-test-geocoder-provider]', 'photon');
        assert.dom('[data-test-geocoder-field]').exists({ count: 3 });
        assert.dom('[data-test-geocoder-field="url"]').includesText('Server URL');
        assert.dom('[data-test-geocoder-field="url"] input').hasAttribute('type', 'url');
        assert.dom('[data-test-geocoder-field="api_key"]').includesText('API key (optional)');
        assert.dom('[data-test-geocoder-field="api_key"] input').hasAttribute('type', 'password');
        assert.dom('[data-test-geocoder-field="layer"] select').hasValue('address');
        assert.dom('[data-test-geocoder-test]').isDisabled();

        await select('[data-test-geocoder-provider]', 'pelias');
        assert.dom('[data-test-geocoder-field]').exists({ count: 1 });
        assert.dom('[data-test-geocoder-field="url"] input').hasValue('');

        await select('[data-test-geocoder-provider]', '');
        assert.dom('[data-test-geocoder-field]').doesNotExist();
        assert.dom('[data-test-geocoder-test]').doesNotExist();
    });

    test('it saves the chosen provider with its own fields only, and goes back to the system geocoder', async function (assert) {
        await render(hbs`<Organization::GeocoderSettings />`);
        const fetch = this.owner.lookup('service:fetch');
        const notifications = this.owner.lookup('service:notifications');
        // The page's settings bar saves and discards through the draft the panel registers
        const draft = () => this.owner.lookup('service:settings-draft').sources[0];
        const save = async () => {
            await draft().save();
            await settled();
        };

        await select('[data-test-geocoder-provider]', 'pelias');
        await fillIn('[data-test-geocoder-field="url"] input', 'https://pelias.example.com');
        await select('[data-test-geocoder-provider]', 'photon');
        await fillIn('[data-test-geocoder-field="url"] input', 'https://photon.example.com');
        await fillIn('[data-test-geocoder-field="api_key"] input', 'secret-key');
        await select('[data-test-geocoder-field="layer"] select', 'venue');
        await save();

        assert.deepEqual(fetch.changes[0], [
            'post',
            'fleet-ops/settings/geocoder-settings',
            { provider: 'photon', providers: { photon: { url: 'https://photon.example.com', api_key: 'secret-key', layer: 'venue' } } },
        ]);
        assert.deepEqual(notifications.successes, ['Geocoder settings saved.']);
        // What the server answered is shown: its own geocoder, the key saved but never sent back
        assert.dom('[data-test-geocoder-in-use]').includesText('Your own · Photon');
        assert.dom('[data-test-geocoder-provider]').hasValue('photon');
        assert.dom('[data-test-geocoder-field="api_key"] input').hasValue('');
        assert.dom('[data-test-geocoder-field="api_key"] input').hasAttribute('placeholder', 'Saved · leave empty to keep it');

        // Removing the saved key sends false for it
        await click('[data-test-geocoder-remove-secret="api_key"]');
        assert.dom('[data-test-geocoder-remove-secret]').doesNotExist();
        await save();
        assert.false(fetch.changes[1][2].providers.photon.api_key);

        // A refused save is reported and nothing changes
        fetch.saveResponse = new Error('Photon: Server URL must not point to a private, loopback or reserved address.');
        await fillIn('[data-test-geocoder-field="url"] input', 'http://10.0.0.5');
        await save();
        assert.deepEqual(notifications.errors, [fetch.saveResponse]);

        await click('[data-test-geocoder-use-system]');
        assert.deepEqual(fetch.changes[3], ['delete', 'fleet-ops/settings/geocoder-settings']);
        assert.dom('[data-test-geocoder-in-use]').includesText('System · Google Maps');
        assert.dom('[data-test-geocoder-provider]').hasValue('');
        assert.dom('[data-test-geocoder-use-system]').doesNotExist();
        assert.strictEqual(notifications.successes[2], 'This organization uses the system geocoder.');

        // Choosing the system geocoder and saving clears it too
        fetch.settings = own;
        await draft().discard();
        await settled();
        assert.dom('[data-test-geocoder-provider]').hasValue('photon');
        await select('[data-test-geocoder-provider]', '');
        await save();
        assert.deepEqual(fetch.changes[4], ['delete', 'fleet-ops/settings/geocoder-settings']);

        fetch.clearResponse = new Error('Unauthorized');
        await save();
        assert.strictEqual(notifications.errors[1], fetch.clearResponse);
    });

    test('it looks an address up with the unsaved settings and shows the result or the error', async function (assert) {
        this.owner.lookup('service:fetch').settings = own;
        await render(hbs`<Organization::GeocoderSettings />`);
        const fetch = this.owner.lookup('service:fetch');

        await fillIn('[data-test-geocoder-field="url"] input', 'https://try.example.com');
        await fillIn('[data-test-geocoder-test-address]', 'Unter den Linden 1, Berlin');
        await click('[data-test-geocoder-test]');

        assert.deepEqual(fetch.changes[0], [
            'post',
            'fleet-ops/settings/geocoder-test',
            { provider: 'photon', settings: { url: 'https://try.example.com', api_key: '', layer: 'venue' }, address: 'Unter den Linden 1, Berlin' },
        ]);
        assert.dom('[data-test-geocoder-test-result="ok"]').hasText('1 Unter den Linden, Berlin, DE · 52.517, 13.3889');

        fetch.testResponse = { status: 'error', provider: 'photon', error: 'Connection refused' };
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('Connection refused');

        // A refused request (a private address, say) shows the server's message
        fetch.testResponse = new Error('Photon: Server URL must not point to a private, loopback or reserved address.');
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('Photon: Server URL must not point to a private, loopback or reserved address.');

        fetch.testResponse = new Error('');
        fetch.testResponse.message = undefined;
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('The lookup could not be run.');

        // Choosing another provider clears the answer
        await select('[data-test-geocoder-provider]', 'pelias');
        assert.dom('[data-test-geocoder-test-result]').doesNotExist();
    });

    test('not allowed, it is read-only and says why', async function (assert) {
        this.owner.lookup('service:fetch').settings = { ...system, allowed: false, providers: [], settings: {}, secrets: {}, active_provider_name: 'Photon', system_provider_name: 'Photon' };
        await render(hbs`<Organization::GeocoderSettings />`);

        assert.dom('[data-test-geocoder-in-use]').includesText('System · Photon');
        assert.dom('[data-test-geocoder-not-allowed]').includesText('Your administrator has not allowed organizations to use their own geocoder');
        assert.dom('[data-test-geocoder-provider]').doesNotExist();
        assert.dom('[data-test-geocoder-field]').doesNotExist();
        assert.dom('[data-test-geocoder-test]').doesNotExist();
        assert.dom('[data-test-geocoder-use-system]').doesNotExist();
    });

    test('settings saved before the administrator switched organizations off can still be removed', async function (assert) {
        this.owner.lookup('service:fetch').settings = { ...system, allowed: false, provider: 'photon', providers: [], settings: {}, secrets: {} };
        await render(hbs`<Organization::GeocoderSettings />`);

        assert.dom('[data-test-geocoder-in-use]').includesText('System · Google Maps');
        assert.dom('[data-test-geocoder-in-use]').includesText('Your saved geocoder is not in use');
        assert.dom('[data-test-geocoder-not-allowed]').exists();

        await click('[data-test-geocoder-use-system]');
        assert.deepEqual(this.owner.lookup('service:fetch').changes, [['delete', 'fleet-ops/settings/geocoder-settings']]);
    });

    test('a role that may only view the settings cannot change them', async function (assert) {
        this.owner.lookup('service:abilities').denied = ['fleet-ops update geocoder-settings'];
        this.owner.lookup('service:fetch').settings = own;
        await render(hbs`<Organization::GeocoderSettings />`);

        assert.dom('[data-test-geocoder-in-use]').includesText('Your own · Photon');
        assert.dom('[data-test-geocoder-provider]').isDisabled();
        assert.dom('[data-test-geocoder-field="url"] input').isDisabled();
        assert.dom('[data-test-geocoder-field="layer"] select').isDisabled();
        assert.dom('[data-test-geocoder-remove-secret]').doesNotExist();
        assert.dom('[data-test-geocoder-use-system]').doesNotExist();
        assert.dom('[data-test-geocoder-test]').doesNotExist();
    });

    test('it says which geocoder is in use, and shows nothing when the settings cannot be read', async function (assert) {
        const fetch = this.owner.lookup('service:fetch');

        fetch.settings = { ...system, source: 'custom', active_provider_name: 'Custom geocoder', system_provider_name: 'Custom geocoder' };
        await render(hbs`<Organization::GeocoderSettings />`);
        assert.dom('[data-test-geocoder-in-use] .fleetops-geocoder-in-use').hasText('Custom geocoder');

        fetch.settings = { ...system, source: null, active_provider_name: null, system_provider_name: null };
        await render(hbs`<Organization::GeocoderSettings />`);
        assert.dom('[data-test-geocoder-in-use]').includesText('None is set up');
        assert.dom('[data-test-geocoder-provider] option:first-child').hasText('System geocoder');

        fetch.settings = new Error('Unauthorized');
        await render(hbs`<Organization::GeocoderSettings />`);
        assert.dom('[data-test-fleetops-organization-geocoder]').doesNotExist();
        assert.deepEqual(this.owner.lookup('service:notifications').errors, []);
    });
});
