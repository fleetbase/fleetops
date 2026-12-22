import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, fillIn, select } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const url = { key: 'url', label: 'Server URL', type: 'url', required: true, help: null, default: 'https://photon.komoot.io', options: [] };
const apiKey = { key: 'api_key', label: 'API key', type: 'secret', required: false, help: 'Only for a hosted server that asks for one.', default: null, options: [] };
const layer = { key: 'layer', label: 'Layer', type: 'select', required: true, help: null, default: 'address', options: [{ value: 'address', label: 'Addresses' }, { value: 'venue', label: 'Venues' }] }; // prettier-ignore

class FetchStubService extends Service {
    posts = [];
    testResponse = { status: 'ok', provider: 'photon', result: { address: '1 Unter den Linden, Berlin, DE', latitude: 52.517, longitude: 13.3889 } };

    settings = {
        provider: 'google',
        timeout: 2,
        google_fallback: true,
        google_configured: true,
        organizations: { enabled: false, providers: [] },
        settings: { google: {}, photon: { url: 'https://photon.komoot.io', api_key: '', layer: 'address' }, pelias: { url: '' } },
        secrets: { photon: { api_key: true } },
        providers: [
            {
                key: 'google',
                name: 'Google Maps',
                description: 'Google Geocoding API. Billed per request.',
                note: 'The Google Maps API key, region and language are set under Services.',
                available: true,
                schema: [],
            },
            {
                key: 'photon',
                name: 'Photon',
                description: 'Open-source geocoder built on OpenStreetMap data.',
                available: true,
                package: 'geocoder-php/photon-provider',
                schema: [url, apiKey, layer],
            },
            { key: 'pelias', name: 'Pelias', description: 'Open-source geocoder.', available: false, package: 'geocoder-php/pelias-provider', schema: [{ ...url, default: null }] },
        ],
    };

    get() {
        return Promise.resolve(this.settings);
    }

    post(path, body) {
        this.posts.push([path, body]);

        if (path === 'fleet-ops/settings/admin-geocoder-test') {
            return this.testResponse instanceof Error ? Promise.reject(this.testResponse) : Promise.resolve(this.testResponse);
        }

        return Promise.resolve({ ...this.settings, provider: body.provider, timeout: body.timeout, google_fallback: body.google_fallback, organizations: body.organizations });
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

module('Integration | Component | admin/geocoder-settings', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:fetch', FetchStubService);
        this.owner.register('service:notifications', NotificationsStubService);
    });

    test('it lists the registered providers and renders the selected one from its schema', async function (assert) {
        await render(hbs`<div id="next-view-section-subheader-actions"></div><Admin::GeocoderSettings />`);

        assert.dom('[data-test-geocoder-provider]').hasValue('google');
        assert.dom('[data-test-geocoder-provider] option').exists({ count: 3 });
        assert.dom('[data-test-geocoder-provider] option[value="pelias"]').isDisabled();
        assert.dom('[data-test-geocoder-provider] option[value="pelias"]').hasText('Pelias · install geocoder-php/pelias-provider');
        // Google has no fields of its own: its key is set under Services
        assert.dom('[data-test-geocoder-note]').includesText('set under Services');
        assert.dom('[data-test-geocoder-field]').doesNotExist();
        assert.dom('[data-test-geocoder-timeout]').doesNotExist();
        assert.dom('[data-test-geocoder-fallback]').doesNotExist();

        await select('[data-test-geocoder-provider]', 'photon');

        assert.dom('[data-test-geocoder-note]').doesNotExist();
        assert.dom('[data-test-geocoder-field]').exists({ count: 3 });
        assert.dom('[data-test-geocoder-field="url"]').includesText('Server URL');
        assert.dom('[data-test-geocoder-field="url"] input').hasValue('https://photon.komoot.io');
        assert.dom('[data-test-geocoder-field="url"] input').hasAttribute('type', 'url');
        assert.dom('[data-test-geocoder-field="api_key"]').includesText('API key (optional)');
        // A saved secret is never sent back: the field is empty and says one is saved
        assert.dom('[data-test-geocoder-field="api_key"] input').hasAttribute('type', 'password');
        assert.dom('[data-test-geocoder-field="api_key"] input').hasValue('');
        assert.dom('[data-test-geocoder-field="api_key"] input').hasAttribute('placeholder', 'Saved · leave empty to keep it');
        assert.dom('[data-test-geocoder-field="layer"] select').hasValue('address');
        assert.dom('[data-test-geocoder-field="layer"] option').exists({ count: 2 });
        assert.dom('[data-test-geocoder-timeout]').hasValue('2');
        assert.dom('[data-test-geocoder-fallback]').includesText('Google is asked when this provider fails or finds nothing');
    });

    test('it saves the provider, its fields, the timeout and the fallback', async function (assert) {
        await render(hbs`<div id="next-view-section-subheader-actions"></div><Admin::GeocoderSettings />`);

        await select('[data-test-geocoder-provider]', 'photon');
        await fillIn('[data-test-geocoder-field="url"] input', 'https://photon.example.com');
        await select('[data-test-geocoder-field="layer"] select', 'venue');
        await fillIn('[data-test-geocoder-timeout]', '5');
        await click('[data-test-geocoder-fallback] [role="checkbox"]');
        await click('#next-view-section-subheader-actions button');

        const fetch = this.owner.lookup('service:fetch');
        assert.deepEqual(fetch.posts[0], [
            'fleet-ops/settings/admin-geocoder-settings',
            {
                provider: 'photon',
                timeout: 5,
                google_fallback: false,
                organizations: { enabled: false, providers: [] },
                // The secret left empty keeps the saved one
                providers: { google: {}, photon: { url: 'https://photon.example.com', api_key: '', layer: 'venue' }, pelias: { url: '' } },
            },
        ]);
        assert.deepEqual(this.owner.lookup('service:notifications').successes, ['Geocoder settings saved.']);
        assert.dom('[data-test-geocoder-provider]').hasValue('photon');

        // Removing the saved secret sends false for it
        await click('[data-test-geocoder-remove-secret="api_key"]');
        assert.dom('[data-test-geocoder-remove-secret]').doesNotExist();
        await fillIn('[data-test-geocoder-timeout]', '');
        await click('#next-view-section-subheader-actions button');

        assert.false(fetch.posts[1][1].providers.photon.api_key);
        assert.strictEqual(fetch.posts[1][1].timeout, 2);
    });

    test('it looks an address up with the unsaved settings and shows the result or the error', async function (assert) {
        await render(hbs`<div id="next-view-section-subheader-actions"></div><Admin::GeocoderSettings />`);
        const fetch = this.owner.lookup('service:fetch');

        assert.dom('[data-test-geocoder-test]').isDisabled();

        await select('[data-test-geocoder-provider]', 'photon');
        await fillIn('[data-test-geocoder-field="url"] input', 'https://photon.example.com');
        await fillIn('[data-test-geocoder-test-address]', 'Unter den Linden 1, Berlin');
        await click('[data-test-geocoder-test]');

        assert.deepEqual(fetch.posts[0], [
            'fleet-ops/settings/admin-geocoder-test',
            { provider: 'photon', settings: { url: 'https://photon.example.com', api_key: '', layer: 'address' }, timeout: 2, address: 'Unter den Linden 1, Berlin' },
        ]);
        assert.dom('[data-test-geocoder-test-result="ok"]').hasText('1 Unter den Linden, Berlin, DE · 52.517, 13.3889');

        fetch.testResponse = { status: 'ok', provider: 'photon', result: { address: '', latitude: null, longitude: null } };
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="ok"]').hasText('Found · no coordinates');

        fetch.testResponse = { status: 'error', provider: 'photon', error: 'Connection timed out after 2 seconds' };
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('Connection timed out after 2 seconds');

        fetch.testResponse = { status: 'error', provider: 'photon' };
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('The lookup failed.');

        // A refused request (a URL that is not http, say) shows the server's message
        fetch.testResponse = new Error('Photon: Server URL must be an http or https URL.');
        await click('[data-test-geocoder-test]');
        assert.dom('[data-test-geocoder-test-result="error"]').hasText('Photon: Server URL must be an http or https URL.');

        // Choosing another provider clears the answer
        await select('[data-test-geocoder-provider]', 'google');
        assert.dom('[data-test-geocoder-test-result]').doesNotExist();
    });

    test('it lets organizations use their own geocoder, with the providers that are switched on', async function (assert) {
        await render(hbs`<div id="next-view-section-subheader-actions"></div><Admin::GeocoderSettings />`);
        const fetch = this.owner.lookup('service:fetch');

        // Off unless switched on, and nothing to tick until then
        assert.dom('[data-test-geocoder-organizations]').includesText('Every organization uses the geocoder chosen above');
        assert.dom('[data-test-geocoder-organization-provider]').doesNotExist();

        await click('[data-test-geocoder-organizations] [role="checkbox"]');
        // Google is never offered to organizations: its key is a system setting
        assert.dom('[data-test-geocoder-organization-provider]').exists({ count: 2 });
        assert.dom('[data-test-geocoder-organization-provider="google"]').doesNotExist();
        assert.dom('[data-test-geocoder-organization-provider="pelias"]').includesText('Not installed · geocoder-php/pelias-provider');

        await click('[data-test-geocoder-organization-provider="photon"] [role="checkbox"]');
        await click('[data-test-geocoder-organization-provider="pelias"] [role="checkbox"]');
        await click('[data-test-geocoder-organization-provider="pelias"] [role="checkbox"]');
        await click('#next-view-section-subheader-actions button');
        assert.deepEqual(fetch.posts[0][1].organizations, { enabled: true, providers: ['photon'] });
        assert.dom('[data-test-geocoder-organizations]').includesText('Only the providers switched on below');

        await click('[data-test-geocoder-organization-provider="photon"] [role="checkbox"]');
        await click('[data-test-geocoder-organizations] [role="checkbox"]');
        await click('#next-view-section-subheader-actions button');
        assert.deepEqual(fetch.posts[1][1].organizations, { enabled: false, providers: [] });

        // With Google alone there is nothing to offer
        fetch.settings = { ...fetch.settings, organizations: { enabled: true, providers: [] }, providers: fetch.settings.providers.slice(0, 1) };
        await render(hbs`<Admin::GeocoderSettings @inSection={{true}} />`);
        assert.dom('[data-test-geocoder-organization-none]').includesText('No provider other than Google is registered');
    });

    test('it reports load and save failures', async function (assert) {
        const failure = new Error('Unauthorized');
        this.owner.register(
            'service:fetch',
            class extends Service {
                get() {
                    return Promise.reject(failure);
                }

                post() {
                    return Promise.reject(failure);
                }
            }
        );

        await render(hbs`<div id="next-view-section-subheader-actions"></div><Admin::GeocoderSettings />`);
        await click('#next-view-section-subheader-actions button');

        assert.deepEqual(this.owner.lookup('service:notifications').errors, [failure, failure]);
        // Google stays selectable when the providers could not be loaded
        assert.dom('[data-test-geocoder-provider]').hasValue('google');
    });

    test('in System admin it is a section of rows with the test lookup outside the draft', async function (assert) {
        this.owner.lookup('service:fetch').settings = { ...this.owner.lookup('service:fetch').settings, provider: 'photon', google_configured: false };

        await render(hbs`<Admin::GeocoderSettings @inSection={{true}} />`);

        assert.dom('[data-test-fleetops-admin-geocoder] [data-test-settings-draft]').exists();
        assert.dom('[data-test-settings-draft] [data-test-geocoder-provider]').hasValue('photon');
        assert.dom('[data-test-settings-draft] [data-test-geocoder-field]').exists({ count: 3 });
        assert.dom('[data-test-geocoder-fallback]').includesText('Needs a Google Maps API key under Services');
        assert.dom('[data-test-settings-draft] [data-test-geocoder-test-address]').doesNotExist();

        await fillIn('[data-test-geocoder-field="api_key"] input', 'new-key');
        await fillIn('[data-test-geocoder-test-address]', 'Berlin');
        await click('[data-test-geocoder-test]');

        const fetch = this.owner.lookup('service:fetch');
        assert.strictEqual(fetch.posts[0][1].settings.api_key, 'new-key');
        assert.dom('[data-test-geocoder-test-result="ok"]').exists();

        await click('[data-test-geocoder-remove-secret="api_key"]');
        await click('[data-test-geocoder-test]');
        assert.false(fetch.posts[1][1].settings.api_key);
    });
});
