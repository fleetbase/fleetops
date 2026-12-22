import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, get } from '@ember/object';
import { task } from 'ember-concurrency';
import config from 'ember-get-config';

const PLATFORM_FIELDS = ['minimum_version', 'latest_version', 'required_from', 'store_url', 'install_url'];

/**
 * System admin › Platform › Navigator app (NV1): what belongs to the server, not an
 * organization. The instance link and QR drivers scan, the server address and platform
 * token the link carries, the update policy every organization inherits, and the build
 * identity. Review access and sharing the link with drivers act on one organization, so
 * they are in Fleet-Ops settings › Navigator app instead.
 */
export default class AdminNavigatorAppComponent extends Component {
    @service fetch;
    @service notifications;
    @service hostRouter;

    @tracked link = null;
    @tracked linkFailed = false;
    @tracked token = null;

    @tracked ios = this.emptyPlatform();
    @tracked android = this.emptyPlatform();
    @tracked notes = ['', '', ''];
    @tracked isEditingPolicy = false;
    #saved = null;

    constructor() {
        super(...arguments);
        this.loadLink.perform();
        this.loadToken.perform();
        this.loadPolicy.perform();
    }

    // ── App link ──────────────────────────────────────────────────────────

    @task *loadLink() {
        this.linkFailed = false;
        try {
            this.link = yield this.fetch.get('fleet-ops/navigator/get-link-app');
        } catch {
            this.linkFailed = true;
        }
    }

    /** The platform token's status (core: settings/platform-api-token), for its rotated date. */
    @task *loadToken() {
        try {
            this.token = yield this.fetch.get('settings/platform-api-token');
        } catch {
            this.token = null;
        }
    }

    /** Where the console reaches the API, to compare with the host the link hands the app. */
    get apiHost() {
        return get(config, 'API.host') || window.location.origin;
    }

    origin(url) {
        try {
            return new URL(url).origin;
        } catch {
            return url ?? '';
        }
    }

    /** The link's host and the API's differ (on this instance: https://localhost against http://localhost:8000). */
    get hostMismatch() {
        return Boolean(this.link?.host) && this.origin(this.link.host) !== this.origin(this.apiHost);
    }

    get serverSub() {
        if (!this.link) {
            return '';
        }
        return this.hostMismatch ? `${this.link.host} · the API answers on ${this.origin(this.apiHost)}` : `${this.link.host} · the same address the console uses`;
    }

    get tokenSub() {
        const rotated = this.token?.rotated_at ? ` · rotated ${this.shortDate(this.token.rotated_at)}` : '';
        if (this.link?.usesPlatformToken) {
            return `The app presents it before sign-in${rotated}`;
        }
        return this.tokenConfigured ? `Set${rotated}, but this link still carries an organization’s API key` : 'The link carries an organization’s API key until the platform token is set';
    }

    get tokenConfigured() {
        return Boolean(this.token?.configured ?? this.link?.usesPlatformToken);
    }

    /** The custom scheme the app is built with: the deep link's own scheme. */
    get linkScheme() {
        const deepLink = this.link?.deepLink ?? '';
        return deepLink.includes('://') ? deepLink.split('://')[0] : '—';
    }

    shortDate(value) {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
    }

    @action copy(value, message) {
        if (!value) {
            return;
        }
        navigator.clipboard?.writeText(value);
        this.notifications.success(message);
    }

    @action downloadQrCode() {
        if (!this.link?.qrCodeSvg) {
            return;
        }
        const url = URL.createObjectURL(new Blob([this.link.qrCodeSvg], { type: 'image/svg+xml' }));
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = 'navigator-app-link.svg';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        URL.revokeObjectURL(url);
    }

    @action openApiAccess() {
        this.hostRouter.transitionTo('console.admin.virtual', 'security', { queryParams: { view: 'api-access' } });
    }

    // ── Update policy (admin-navigator-app-version) ──────────────────────

    emptyPlatform() {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, '']));
    }

    clean(platform = {}) {
        return Object.fromEntries(PLATFORM_FIELDS.map((field) => [field, platform?.[field] ?? '']));
    }

    fill(values = {}) {
        this.ios = { ...this.emptyPlatform(), ...this.clean(values.ios) };
        this.android = { ...this.emptyPlatform(), ...this.clean(values.android) };
        const notes = Array.isArray(values.release_notes) ? values.release_notes : [];
        this.notes = [0, 1, 2].map((index) => notes[index] ?? '');
        this.#saved = values;
    }

    /** The table: one row per platform, its fields as they stand. */
    get policyRows() {
        return [
            { key: 'ios', title: 'iOS', values: this.ios, storePlaceholder: 'itms-apps://…' },
            { key: 'android', title: 'Android', values: this.android, storePlaceholder: 'market://…' },
        ];
    }

    get notesCount() {
        return this.notes.filter((note) => String(note ?? '').trim()).length;
    }

    @task *loadPolicy() {
        try {
            const { navigatorAppVersion } = yield this.fetch.get('fleet-ops/settings/admin-navigator-app-version');
            this.fill(navigatorAppVersion);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action editPolicy() {
        this.isEditingPolicy = true;
    }

    @action cancelPolicy() {
        this.fill(this.#saved ?? {});
        this.isEditingPolicy = false;
    }

    @action setField(platform, field, event) {
        this[platform] = { ...this[platform], [field]: event.target.value };
    }

    @action setNote(index, event) {
        const notes = [...this.notes];
        notes[index] = event.target.value;
        this.notes = notes;
    }

    /** Invalid entries are dropped on save: versions are dotted numbers, dates YYYY-MM-DD, links http(s), itms-apps:// or market://. */
    @task *savePolicy() {
        try {
            const { navigatorAppVersion } = yield this.fetch.post('fleet-ops/settings/admin-navigator-app-version', {
                navigatorAppVersion: { ios: this.ios, android: this.android, release_notes: this.notes },
            });
            this.fill(navigatorAppVersion);
            this.isEditingPolicy = false;
            this.notifications.success('Navigator app update policy saved.');
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
