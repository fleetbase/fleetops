import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

export default class GettingStartedService extends Service {
    @service fetch;
    @service currentUser;

    @tracked data = null;
    @tracked error = null;
    #hidden = null;
    @tracked hiddenRevision = 0;

    /**
     * The person put the set-up list away before finishing it. Kept on this browser, for them in
     * this organization; Settings > Sample data brings it back.
     */
    get setupHidden() {
        // Read again whenever it is changed here.
        this.hiddenRevision;
        try {
            return window.localStorage.getItem(this.#hiddenKey) === '1';
        } catch {
            return this.#hidden === true;
        }
    }

    hideSetup() {
        this.#setHidden(true);
    }

    showSetup() {
        this.#setHidden(false);
    }

    #setHidden(hidden) {
        this.#hidden = hidden;
        try {
            if (hidden) {
                window.localStorage.setItem(this.#hiddenKey, '1');
            } else {
                window.localStorage.removeItem(this.#hiddenKey);
            }
        } catch {
            // Private mode: it lasts for this visit.
        }
        this.hiddenRevision++;
    }

    get #hiddenKey() {
        return `fleetops:setup-hidden:${this.currentUser.companyId ?? 'company'}:${this.currentUser.id ?? 'user'}`;
    }

    get isCompleted() {
        return this.data?.is_completed === true;
    }

    get steps() {
        return this.data?.steps ?? [];
    }

    get recommendations() {
        return this.data?.recommendations ?? [];
    }

    get progress() {
        return this.data?.progress ?? { completed: 0, total: 0, percent: 0 };
    }

    get nextStepKey() {
        return this.data?.next_step;
    }

    get nextStep() {
        return this.steps.find((step) => step.key === this.nextStepKey) ?? this.steps.find((step) => !step.completed);
    }

    @task({ drop: true }) *load() {
        try {
            this.data = yield this.fetch.get('fleet-ops/getting-started/status');
            this.error = null;
        } catch (error) {
            this.error = error?.message ?? 'Failed to load getting started status';
        }
    }
}
