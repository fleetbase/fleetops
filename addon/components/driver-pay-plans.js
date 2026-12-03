import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { emptyRule, setPath, describeBase, describeExtras, describeLimits, describeBonusShort } from '../utils/driver-pay-format';

/**
 * Settings › Driver pay: the organisation's pay plans (each driver is on one; anyone without
 * one gets the default), the payout day and currency for every plan, and the side panel for
 * one plan. "New plan" and "Edit plan" open the plan editor in place of the list.
 */
export default class DriverPayPlansComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service modalsManager;

    @tracked loaded = false;
    @tracked loadFailed = false;
    @tracked plans = [];
    @tracked currency = 'USD';
    @tracked payoutWeekday = 1;
    @tracked payoutSettings = {};
    @tracked selectedId = null;
    @tracked editing = null;
    @tracked planDrivers = [];
    @tracked addingDrivers = false;
    @tracked pendingDrivers = [];
    @tracked deleting = null;
    @tracked affectedNote = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get rows() {
        return this.plans.map((plan) => ({
            plan,
            isSelected: plan.id === this.selectedId,
            summary: plan.pays_per_job === false ? this.intl.t('driver-pay.no-pay-per-job') : plan.summary,
            shown: plan.shows_pay !== false,
        }));
    }

    get isEmpty() {
        return this.loaded && !this.loadFailed && this.plans.length === 0;
    }

    get selectedPlan() {
        return this.plans.find((plan) => plan.id === this.selectedId) ?? null;
    }

    get defaultPlan() {
        return this.plans.find((plan) => plan.is_default) ?? null;
    }

    get details() {
        const plan = this.selectedPlan;
        if (!plan) {
            return null;
        }
        const rule = plan.rule ?? {};
        const bonuses = (rule.bonuses ?? []).filter((bonus) => bonus.on !== false).map((bonus) => describeBonusShort(bonus, this.currency, this.intl));
        return {
            salaried: plan.pays_per_job === false,
            shown: plan.shows_pay !== false,
            base: describeBase(rule, this.currency, this.intl),
            extras: describeExtras(rule, this.currency, this.intl),
            limits: describeLimits(rule, this.currency, this.intl),
            bonuses: bonuses.length ? bonuses.join(' · ') : this.intl.t('driver-pay.no-bonuses-short'),
        };
    }

    get driverChips() {
        return this.planDrivers.slice(0, 3);
    }

    get moreDrivers() {
        const count = Math.max(Number(this.selectedPlan?.driver_count ?? 0), this.planDrivers.length) - this.driverChips.length;
        return count > 0 ? count : 0;
    }

    get driversHeading() {
        return this.intl.t('driver-pay.drivers-on-plan', { count: this.selectedPlan?.driver_count ?? this.planDrivers.length });
    }

    get weekdayOptions() {
        return [1, 2, 3, 4, 5, 6, 7].map((value) => ({
            value,
            label: this.intl.t('driver-pay.payout-week-on', { day: this.intl.t(`driver-pay-settings.weekday-${value}`) }),
            selected: Number(this.payoutWeekday) === value,
        }));
    }

    get moveToOptions() {
        const deleting = this.deleting?.plan;
        return this.plans
            .filter((plan) => plan.id !== deleting?.id)
            .map((plan) => ({
                value: plan.id,
                label: plan.is_default ? this.intl.t('driver-pay.plan-default-suffix', { name: plan.name }) : plan.name,
                selected: plan.id === this.deleting?.moveTo,
            }));
    }

    get deletingText() {
        return this.intl.t('driver-pay.delete-in-use', { count: this.deleting?.drivers ?? 0 });
    }

    get deletingTitle() {
        return this.intl.t('driver-pay.delete-title', { name: this.deleting?.plan?.name ?? '' });
    }

    @task *load() {
        try {
            const response = yield this.fetch.get('fleet-ops/driver-pay/plans');
            this.plans = response?.plans ?? [];
            this.currency = response?.currency ? String(response.currency).toUpperCase() : 'USD';
            this.payoutWeekday = Number(response?.payout_weekday ?? 1) || 1;
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        }
        try {
            const { driverPaySettings } = yield this.fetch.get('fleet-ops/settings/driver-pay-settings');
            this.payoutSettings = driverPaySettings ?? {};
        } catch (error) {
            this.payoutSettings = {};
        }
        this.loaded = true;
        if (this.selectedId && !this.selectedPlan) {
            this.selectedId = null;
        }
    }

    @task *loadDrivers(planId) {
        try {
            const { drivers } = yield this.fetch.get(`fleet-ops/driver-pay/plans/${planId}/drivers`);
            this.planDrivers = drivers ?? [];
        } catch (error) {
            this.planDrivers = [];
        }
    }

    @action select(plan) {
        this.selectedId = plan.id;
        this.addingDrivers = false;
        this.pendingDrivers = [];
        this.deleting = null;
        this.planDrivers = [];
        this.loadDrivers.perform(plan.id);
    }

    @action closeDrawer() {
        this.selectedId = null;
        this.deleting = null;
        this.addingDrivers = false;
    }

    /** "New plan", or one of the starting points when pay isn't set up yet. */
    @action newPlan(start) {
        let rule = emptyRule();
        if (start === 'fixed') {
            rule = setPath(rule, 'base.type', 'fixed');
        } else if (start === 'hourly') {
            rule = setPath(rule, 'base.type', 'hourly');
        } else if (start === 'distance') {
            rule = setPath(setPath(rule, 'base.type', 'none'), 'extras.per_km.on', true);
        }
        this.affectedNote = null;
        this.editing = { id: null, name: '', description: '', pays_per_job: true, shows_pay: true, rule };
    }

    @action editPlan() {
        this.affectedNote = null;
        this.editing = this.selectedPlan;
    }

    @action duplicatePlan() {
        const plan = this.selectedPlan;
        this.affectedNote = null;
        this.editing = { ...plan, id: null, is_default: false, pays_per_job: true, shows_pay: true, name: this.intl.t('driver-pay.copy-of', { name: plan.name }) };
    }

    @action cancelEdit() {
        this.editing = null;
    }

    @action async saved(plan, affected) {
        this.editing = null;
        if (affected) {
            this.affectedNote = this.intl.t('driver-pay.affected', { finished: affected.finished_this_week ?? 0, inProgress: affected.in_progress ?? 0 });
        }
        this.notifications.success(this.intl.t('driver-pay.plan-saved'));
        await this.load.perform();
        if (plan?.id) {
            const fresh = this.plans.find((item) => item.id === plan.id);
            if (fresh) {
                this.select(fresh);
            }
        }
    }

    @action dismissAffected() {
        this.affectedNote = null;
    }

    @task *makeDefault() {
        try {
            yield this.fetch.post(`fleet-ops/driver-pay/plans/${this.selectedId}/default`);
            this.notifications.success(this.intl.t('driver-pay.default-changed'));
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action startAddDrivers() {
        this.addingDrivers = true;
        this.pendingDrivers = [];
    }

    @action cancelAddDrivers() {
        this.addingDrivers = false;
        this.pendingDrivers = [];
    }

    @action setPendingDrivers(drivers) {
        this.pendingDrivers = drivers ?? [];
    }

    @task *addDrivers() {
        const ids = this.pendingDrivers.map((driver) => driver.public_id ?? driver.id).filter(Boolean);
        if (!ids.length) {
            return;
        }
        try {
            yield this.fetch.post(`fleet-ops/driver-pay/plans/${this.selectedId}/drivers`, { driver_ids: ids });
            this.notifications.success(this.intl.t('driver-pay.drivers-added', { count: ids.length }));
            this.addingDrivers = false;
            this.pendingDrivers = [];
            const planId = this.selectedId;
            yield this.load.perform();
            yield this.loadDrivers.perform(planId);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Delete: a plan with drivers on it asks where to move them first. */
    @action deletePlan() {
        const plan = this.selectedPlan;
        if (!plan) {
            return;
        }
        if (plan.is_default) {
            this.notifications.warning(this.intl.t('driver-pay.delete-default'));
            return;
        }
        if (Number(plan.driver_count) > 0) {
            this.deleting = { plan, drivers: Number(plan.driver_count), moveTo: this.defaultPlan?.id ?? null };
            return;
        }
        this.modalsManager.confirm({
            title: this.intl.t('driver-pay.delete-title', { name: plan.name }),
            body: this.intl.t('driver-pay.delete-body'),
            acceptButtonText: this.intl.t('driver-pay.delete'),
            acceptButtonType: 'danger',
            confirm: async (modal) => {
                modal.startLoading();
                await this.destroyPlan.perform(plan, null);
                modal.done();
            },
        });
    }

    @action setMoveTo(event) {
        this.deleting = { ...this.deleting, moveTo: event.target.value };
    }

    @action cancelDelete() {
        this.deleting = null;
    }

    @action moveAndDelete() {
        this.destroyPlan.perform(this.deleting.plan, this.deleting.moveTo);
    }

    @task *destroyPlan(plan, moveTo) {
        const query = moveTo ? `?move_to=${encodeURIComponent(moveTo)}` : '';
        try {
            yield this.fetch.delete(`fleet-ops/driver-pay/plans/${plan.id}${query}`, {}, { rawError: true });
            this.notifications.success(this.intl.t('driver-pay.deleted', { name: plan.name }));
            this.deleting = null;
            this.selectedId = null;
            yield this.load.perform();
        } catch (error) {
            if (error?.code === 'plan_in_use') {
                this.deleting = { plan, drivers: Number(error.drivers ?? plan.driver_count ?? 0), moveTo: moveTo ?? this.defaultPlan?.id ?? null };
            } else if (error?.code === 'plan_is_default') {
                this.notifications.warning(this.intl.t('driver-pay.delete-default'));
            } else {
                this.notifications.error(error?.error ?? error?.message ?? this.intl.t('driver-pay.delete-failed'));
            }
        }
    }

    @action setPayoutWeekday(event) {
        this.payoutWeekday = Number(event.target.value) || 1;
        this.savePayouts.perform();
    }

    @action setCurrency(currency) {
        const code = currency?.code ?? currency;
        if (!code) {
            return;
        }
        this.currency = String(code).toUpperCase();
        this.savePayouts.perform();
    }

    @task({ restartable: true }) *savePayouts() {
        try {
            const driverPaySettings = { ...this.payoutSettings, payoutWeekday: this.payoutWeekday, currency: this.currency };
            const response = yield this.fetch.post('fleet-ops/settings/driver-pay-settings', { driverPaySettings });
            this.payoutSettings = response?.driverPaySettings ?? driverPaySettings;
            this.notifications.success(this.intl.t('driver-pay.payouts-saved'));
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
