import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { next } from '@ember/runloop';
import { task, timeout } from 'ember-concurrency';

/**
 * A new organization's first visit to the map, over the canvas (application.hbs):
 *
 * - The welcome card: send your first delivery (your own phone plays the driver),
 *   fill it with sample data, or look around first.
 * - The first-delivery coach, five steps beside the map: you as the driver, the
 *   app on your phone, an order to yourself, accepting it, and your tools.
 * - "Set up, n of 4": the getting-started jobs, after the welcome or the coach.
 * - The sample banner while sample data is there, with Remove, and a nudge to
 *   remove it once the first real order is out.
 *
 * Where someone is in it is kept per person and organization in the browser.
 */
export const COACH_STEPS = ['driver', 'app', 'order', 'accept', 'tools'];

/** Extensions suggested for each answer to "What kind of business is it?" (internals sign-up). */
export const EXTENSIONS_BY_BUSINESS = {
    courier: ['storefront', 'customer-portal', 'ledger'],
    freight: ['samsara', 'pallet', 'ledger'],
    '3pl': ['pallet', 'customer-portal', 'ledger'],
    retail: ['storefront', 'customer-portal', 'quickbooks'],
    food: ['storefront', 'customer-portal', 'xero'],
    field_service: ['samsara', 'ledger', 'quickbooks'],
    healthcare: ['customer-portal', 'samsara', 'ledger'],
    other: ['storefront', 'samsara', 'ledger'],
};

/** Fleetbase Navigator in the stores. */
export const NAVIGATOR_STORES = {
    ios: 'https://apps.apple.com/app/id1554208255',
    android: 'https://play.google.com/store/apps/details?id=io.fleetbase.navigator',
};

export const EXTENSIONS = {
    storefront: { name: 'Storefront', what: 'Take orders from your own shop and app', icon: 'store' },
    'customer-portal': { name: 'Customer Portal', what: 'Customers book and track their own orders', icon: 'users' },
    ledger: { name: 'Ledger', what: 'Invoices and payments for each order', icon: 'file-invoice-dollar' },
    samsara: { name: 'Samsara', what: 'Trackers and dashcams you already have', icon: 'satellite-dish' },
    pallet: { name: 'Pallet', what: 'Warehouses, stock and picking', icon: 'boxes-stacked' },
    quickbooks: { name: 'QuickBooks', what: 'Send invoices to your accounting', icon: 'calculator' },
    xero: { name: 'Xero', what: 'Send invoices to your accounting', icon: 'calculator' },
};

const POLL_MS = 4000;
/** How long the coach waits for the phone before it says so. */
const PHONE_PATIENCE_MS = 120000;

export default class OnboardingCanvasComponent extends Component {
    @service gettingStarted;
    @service sampleData;
    @service currentUser;
    @service fetch;
    @service store;
    @service hostRouter;
    @service modalsManager;
    @service notifications;
    @service canvasShell;
    @service mapManager;

    /** `null`, `welcome`, `adding`, `coach`, `done` */
    @tracked view = null;
    @tracked coachStep = 'driver';
    @tracked driverId = null;
    @tracked orderId = null;
    @tracked failed = null;
    @tracked phoneLate = false;
    @tracked driverOnline = false;
    @tracked appLink = null;
    @tracked appLinkFailed = false;
    beaconId = null;
    @tracked setupOpen = false;
    @tracked nudgeDismissed = false;
    @tracked removedNote = false;
    @tracked business = null;
    @tracked state = {};

    constructor() {
        super(...arguments);
        this.state = this.#read();
        this.coachStep = this.state.step ?? 'driver';
        this.driverId = this.state.driverId ?? null;
        this.orderId = this.state.orderId ?? null;
        this.nudgeDismissed = this.state.nudgeDismissed === true;
        // After this render: the loads change task state that this render may already have read.
        next(this, () => {
            if (!this.isDestroying && !this.isDestroyed) {
                this.start.perform();
            }
        });
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.start.cancelAll();
        this.watchPhone.cancelAll();
        this.watchOrder.cancelAll();
        this.showMyPhone.cancelAll();
        this.#endBeacon();
    }

    get isCanvas() {
        return this.canvasShell.isCanvas !== false;
    }

    get steps() {
        return this.gettingStarted.steps;
    }

    get progress() {
        return this.gettingStarted.progress;
    }

    get stores() {
        return NAVIGATOR_STORES;
    }

    get coachIndex() {
        return Math.max(COACH_STEPS.indexOf(this.coachStep), 0);
    }

    get coachNumber() {
        return this.coachIndex + 1;
    }

    get coachDots() {
        return COACH_STEPS.map((step, index) => ({ step, done: index < this.coachIndex, current: index === this.coachIndex }));
    }

    get me() {
        const user = this.currentUser.user;
        return {
            name: user?.name ?? user?.get?.('name'),
            email: user?.email ?? user?.get?.('email'),
            phone: user?.phone ?? user?.get?.('phone'),
        };
    }

    /** The set-up list offers the first-delivery walkthrough until it is finished. */
    get offerCoach() {
        return this.state.coach !== 'done';
    }

    /** After the welcome or the coach: the set-up list stays until every job is done. */
    get showSetup() {
        return (
            this.view === null &&
            this.gettingStarted.data &&
            !this.gettingStarted.isCompleted &&
            !this.gettingStarted.setupHidden &&
            (this.state.welcomed || this.state.coach === 'skipped' || this.state.coach === 'done')
        );
    }

    /** The coach was skipped part-way: a pill offers to carry on. */
    get showCarryOn() {
        return this.view === null && this.state.coach === 'paused';
    }

    get showSampleBanner() {
        return this.view !== 'adding' && this.sampleData.added;
    }

    /** Sample data is there and the organization's own first order is out. */
    get showNudge() {
        if (!this.showSampleBanner || this.nudgeDismissed || !this.sampleData.canChange) {
            return false;
        }
        return this.steps.find((step) => step.key === 'create_order')?.completed === true;
    }

    get sampleSummary() {
        const counts = this.sampleData.counts;
        return `${counts.drivers} drivers and ${counts.orders} orders are sample data`;
    }

    get suggestedExtensions() {
        const keys = EXTENSIONS_BY_BUSINESS[this.business] ?? EXTENSIONS_BY_BUSINESS.other;
        return keys.map((key) => ({ key, ...EXTENSIONS[key] }));
    }

    /** Loads the checklist and decides whether this is a first visit. */
    @task *start() {
        // The load drops a second call: wait on the one already running instead.
        const load = this.gettingStarted.load;
        yield load.isRunning ? load.last : load.perform();
        const data = this.gettingStarted.data;
        if (!data) {
            return;
        }

        if (this.state.coach === 'running') {
            this.view = 'coach';
            this.#resumeCoach();
            return;
        }

        // A first visit: nothing of their own yet, no sample, and no answer to the welcome.
        const own = (key) => this.steps.find((step) => step.key === key)?.completed === true;
        if (!this.state.welcomed && !this.state.coach && !own('add_driver') && !own('create_order') && !this.sampleData.added) {
            this.view = 'welcome';
        }

        this.loadBusiness.perform();
    }

    /** The business answer from the Cloud sign-up, when there is one. */
    @task *loadBusiness() {
        try {
            const response = yield this.fetch.get('onboarding/profile', {}, { namespace: '__' });
            this.business = response?.profile?.business_type ?? null;
        } catch {
            this.business = null;
        }
    }

    // ---------------------------------------------------------------- welcome

    @action lookAround() {
        this.#save({ welcomed: true });
        this.view = null;
    }

    @task({ drop: true }) *addSample() {
        this.failed = null;
        this.view = 'adding';
        try {
            yield this.sampleData.add.perform();
            this.#save({ welcomed: true });
            this.view = null;
        } catch {
            this.failed = 'sample';
            this.view = 'welcome';
        }
    }

    // ---------------------------------------------------------------- coach

    /** Put the set-up list away without finishing it. Settings > Sample data brings it back. */
    @action hideSetup() {
        this.setupOpen = false;
        this.gettingStarted.hideSetup();
        this.notifications.info('Set-up list hidden. Bring it back from Fleet-Ops Settings, Sample data.');
    }

    /** From the set-up list: the walkthrough, where it was left off. */
    @action openCoach() {
        this.setupOpen = false;
        this.startCoach();
    }

    @action startCoach() {
        this.#save({ welcomed: true, coach: 'running', step: this.coachStep });
        this.view = 'coach';
        this.#resumeCoach();
    }

    @action pauseCoach() {
        this.watchPhone.cancelAll();
        this.watchOrder.cancelAll();
        this.showMyPhone.cancelAll();
        this.#save({ coach: 'paused' });
        this.view = null;
    }

    @action finishCoach() {
        this.watchPhone.cancelAll();
        this.watchOrder.cancelAll();
        this.showMyPhone.cancelAll();
        this.#save({ coach: 'done' });
        this.view = null;
        this.gettingStarted.load.perform();
    }

    @action goToStep(step) {
        this.failed = null;
        this.coachStep = step;
        this.#save({ step });
        this.#resumeCoach();
    }

    get canGoBack() {
        return this.coachIndex > 0;
    }

    /** One step back. What was done there stays done: the step says so and offers Next. */
    @action backStep() {
        if (this.canGoBack) {
            this.goBackTo({ step: COACH_STEPS[this.coachIndex - 1], done: true });
        }
    }

    /** A finished step's dot goes back to it. The step left behind stops waiting on the phone or the order. */
    @action goBackTo(dot) {
        if (dot.done) {
            this.watchPhone.cancelAll();
            this.watchOrder.cancelAll();
            this.goToStep(dot.step);
        }
    }

    /** Step 1: the signed-in person becomes a driver, so their own phone can take the order. */
    @task({ drop: true }) *addMeAsDriver() {
        this.failed = null;
        const me = this.me;
        try {
            const driver = this.store.createRecord('driver', { name: me.name, email: me.email, phone: me.phone, status: 'active' });
            yield driver.save();
            this.driverId = driver.id;
            this.#save({ driverId: driver.id });
            this.goToStep('app');
        } catch (error) {
            this.failed = error?.message ?? 'You could not be added as a driver.';
        }
    }

    /**
     * The QR that sets the app up for this server. Only those allowed to see the server's access
     * key get it (system administrators, or staff once a platform token is set): everyone else
     * installs Navigator from the store and signs in, which the step then says instead.
     */
    @task *loadAppLink() {
        this.appLinkFailed = false;
        try {
            this.appLink = yield this.fetch.get('fleet-ops/navigator/get-link-app');
        } catch {
            this.appLink = null;
            this.appLinkFailed = true;
        }
    }

    /**
     * Step 2, once the phone is online: the map goes to it and its marker pulses, for as long as
     * the step is in view. The live map may draw the marker a moment later, or draw it again, so
     * the pulse is put back on it while the step lasts.
     */
    @task({ restartable: true }) *showMyPhone(driver) {
        if (!this.mapManager.showInView(driver, { zoom: 16 })) {
            this.mapManager.focusResource(driver, 16);
        }
        try {
            while (this.coachStep === 'app') {
                if (this.mapManager.setMarkerBeacon(driver.id, true)) {
                    this.beaconId = driver.id;
                }
                yield timeout(this.beaconId ? 2000 : 400);
            }
        } finally {
            this.#endBeacon();
        }
    }

    #endBeacon() {
        if (this.beaconId) {
            this.mapManager.setMarkerBeacon(this.beaconId, false);
            this.beaconId = null;
        }
    }

    /** Step 2: waits for the driver to be online on their phone. */
    @task({ restartable: true }) *watchPhone() {
        this.phoneLate = false;
        this.driverOnline = false;
        const started = Date.now();
        while (this.driverId) {
            try {
                const driver = yield this.store.findRecord('driver', this.driverId, { reload: true });
                if (driver.online) {
                    this.driverOnline = true;
                    this.showMyPhone.perform(driver);
                    return;
                }
            } catch {
                // Try again on the next round.
            }
            this.phoneLate = Date.now() - started > PHONE_PATIENCE_MS;
            yield timeout(POLL_MS);
        }
    }

    @action openNewOrder() {
        this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.new');
        this.watchOrder.perform();
    }

    /** Steps 3 and 4: finds the order sent to the driver, then waits for it to be accepted. */
    @task({ restartable: true }) *watchOrder() {
        while (this.driverId) {
            try {
                if (!this.orderId) {
                    const orders = yield this.store.query('order', { driver: this.driverId, limit: 1, sort: '-created_at' });
                    const order = orders?.firstObject ?? orders?.[0];
                    if (order) {
                        this.orderId = order.id;
                        this.#save({ orderId: order.id });
                        if (this.coachStep === 'order') {
                            this.goToStep('accept');
                            return;
                        }
                    }
                } else {
                    const order = yield this.store.findRecord('order', this.orderId, { reload: true });
                    // Only the accept step moves on by itself: one gone back to waits for Next.
                    if (this.coachStep === 'accept' && !['created', 'dispatched', 'pending'].includes(order.status)) {
                        this.goToStep('tools');
                        return;
                    }
                }
            } catch {
                // Try again on the next round.
            }
            yield timeout(POLL_MS);
        }
    }

    @action openExtensions() {
        this.hostRouter.transitionTo('console.extensions');
    }

    @action addDrivers() {
        this.finishCoach();
        this.hostRouter.transitionTo('console.fleet-ops.management.drivers.index.new');
    }

    // ---------------------------------------------------------------- set-up list

    @action toggleSetup() {
        this.setupOpen = !this.setupOpen;
    }

    @action openStep(step) {
        this.setupOpen = false;
        if (step.key === 'driver_app') {
            this.coachStep = this.driverId ? 'app' : 'driver';
            this.startCoach();
            return;
        }
        if (step.route) {
            try {
                this.hostRouter.transitionTo(step.route);
            } catch {
                // A route that is not there in this console: the list stays.
            }
        }
    }

    // ---------------------------------------------------------------- sample

    @action confirmRemoveSample() {
        const counts = this.sampleData.counts;
        this.modalsManager.confirm({
            title: 'Remove the sample data?',
            body: `${counts.drivers} drivers, ${counts.vehicles} vehicles, ${counts.orders} orders, ${counts.customers} customers and their history go. Everything you made stays.`,
            acceptButtonText: 'Remove sample data',
            acceptButtonType: 'danger',
            declineButtonText: 'Keep it for now',
            confirm: async (modal) => {
                modal.startLoading();
                try {
                    await this.sampleData.remove.perform();
                    this.removedNote = true;
                    this.hideRemovedNote.perform();
                    modal.done();
                } catch (error) {
                    modal.stopLoading();
                    this.notifications.serverError(error);
                }
            },
        });
    }

    @action keepSample() {
        this.nudgeDismissed = true;
        this.#save({ nudgeDismissed: true });
    }

    @task *hideRemovedNote() {
        yield timeout(4000);
        this.removedNote = false;
    }

    // ---------------------------------------------------------------- state

    #resumeCoach() {
        if (this.coachStep === 'app') {
            if (!this.appLink) {
                this.loadAppLink.perform();
            }
            this.watchPhone.perform();
        } else if ((this.coachStep === 'order' && !this.orderId) || this.coachStep === 'accept') {
            this.watchOrder.perform();
        } else if (this.coachStep === 'tools') {
            this.loadBusiness.perform();
        }
    }

    get #key() {
        return `fleetops:first-visit:${this.currentUser.companyId ?? 'company'}:${this.currentUser.id ?? 'user'}`;
    }

    #read() {
        try {
            return JSON.parse(window.localStorage.getItem(this.#key) ?? '{}') ?? {};
        } catch {
            return {};
        }
    }

    #save(changes) {
        this.state = { ...this.state, ...changes };
        try {
            window.localStorage.setItem(this.#key, JSON.stringify(this.state));
        } catch {
            // Private mode: it lasts for this visit.
        }
    }
}
