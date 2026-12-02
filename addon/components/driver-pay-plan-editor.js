import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { guidFor } from '@ember/object/internals';
import { cloneRule, setPath, describeBonus, formatMoney, BASE_TYPES } from '../utils/driver-pay-format';

/**
 * Creating or editing one pay plan (Settings › Driver pay › New plan / Edit plan): a name,
 * whether it pays per job and whether drivers see their pay in the app, then (paying per
 * job) the rule in four parts (base, extras, limits, bonuses) with
 * the live preview beside it. A change to a plan in use applies from the moment of saving.
 *
 * @argument {Object} plan the plan being edited; no id for a new plan or a duplicate
 * @argument {String} currency the pay currency (never empty)
 * @argument {Function} onSaved receives (plan, affected)
 * @argument {Function} onCancel
 */
export default class DriverPayPlanEditorComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;
    @service modalsManager;
    @service hostRouter;

    @tracked name = '';
    @tracked paysPerJob = true;
    @tracked showsPay = true;
    @tracked rule;
    @tracked saveFailed = false;
    @tracked driverShifts = true;
    @tracked bonusDraft = null;

    id = guidFor(this);

    constructor() {
        super(...arguments);
        const plan = this.args.plan ?? {};
        this.name = plan.name ?? '';
        this.paysPerJob = plan.pays_per_job !== false;
        this.showsPay = plan.shows_pay !== false;
        this.rule = cloneRule(plan.rule);
        this.loadShifts.perform();
    }

    get currency() {
        return this.args.currency || 'USD';
    }

    get isNew() {
        return !this.args.plan?.id;
    }

    get title() {
        return this.isNew ? this.intl.t('driver-pay.new-plan') : this.args.plan.name;
    }

    get baseOptions() {
        return BASE_TYPES.map((type) => ({ type, label: this.intl.t(`driver-pay.base-${type}`), pressed: this.rule.base.type === type }));
    }

    get feeBasisOptions() {
        return ['delivery_fee', 'delivery_fee_with_tax', 'order_total'].map((value) => ({
            value,
            label: this.intl.t(`driver-pay.fee-basis-${value}`),
            selected: this.rule.base.fee_basis === value,
        }));
    }

    get hourlyBasisOptions() {
        return ['shift', 'on_job'].map((value) => ({
            value,
            label: this.intl.t(`driver-pay.hourly-basis-${value}`),
            selected: (this.rule.base.hourly_basis ?? 'on_job') === value,
        }));
    }

    get isFixed() {
        return this.rule.base.type === 'fixed';
    }

    get isShare() {
        return this.rule.base.type === 'fee_share';
    }

    get isHourly() {
        return this.rule.base.type === 'hourly';
    }

    get isNone() {
        return this.rule.base.type === 'none';
    }

    /** Hourly on shift, while shifts are off for drivers: nothing would be counted. */
    get hourlyWithoutShifts() {
        return this.isHourly && this.rule.base.hourly_basis === 'shift' && this.driverShifts === false;
    }

    get waitingDescription() {
        return this.intl.t('driver-pay.extra-waiting-help', { minutes: this.rule.extras.waiting.free_minutes ?? 0 });
    }

    get maxBelowMin() {
        const min = Number(this.rule.limits.min) || 0;
        const max = Number(this.rule.limits.max) || 0;
        return max > 0 && min > 0 && max < min;
    }

    get maxBelowMinText() {
        return this.intl.t('driver-pay.max-below-min', { max: formatMoney(this.rule.limits.max, this.currency), min: formatMoney(this.rule.limits.min, this.currency) });
    }

    get canSave() {
        return this.name.trim().length > 0 && !this.maxBelowMin;
    }

    get bonuses() {
        return this.rule.bonuses.map((bonus) => ({
            ...bonus,
            label: bonus.name || this.intl.t(bonus.type === 'weekly_target' ? 'driver-pay.bonus-type-weekly_target' : 'driver-pay.bonus-type-time_window'),
            description: describeBonus(bonus, this.currency, this.intl),
        }));
    }

    get bonusIsWindow() {
        return this.bonusDraft?.type !== 'weekly_target';
    }

    get bonusDays() {
        const days = this.bonusDraft?.days ?? [];
        return [1, 2, 3, 4, 5, 6, 7].map((day) => ({ day, label: this.intl.t(`driver-pay.day-short-${day}`), checked: days.includes(day) }));
    }

    get bonusTypeOptions() {
        return ['time_window', 'weekly_target'].map((value) => ({ value, label: this.intl.t(`driver-pay.bonus-type-${value}`), selected: this.bonusDraft?.type === value }));
    }

    @task *loadShifts() {
        try {
            const { navigatorAppSettings } = yield this.fetch.get('fleet-ops/settings/navigator-app-settings');
            this.driverShifts = navigatorAppSettings?.driverShifts !== false;
        } catch (error) {
            this.driverShifts = true;
        }
    }

    @action set(path, value) {
        this.rule = setPath(this.rule, path, value);
    }

    @action setName(event) {
        this.name = event.target.value;
    }

    @action setPaysPerJob(on) {
        this.paysPerJob = on;
    }

    @action setShowsPay(on) {
        this.showsPay = on;
    }

    @action setBaseType(type) {
        this.set('base.type', type);
    }

    @action setPercent(event) {
        const value = Math.max(0, Math.min(100, Number(event.target.value) || 0));
        this.set('base.percent', value);
    }

    @action setFromSelect(path, event) {
        this.set(path, event.target.value);
    }

    @action setNumber(path, event) {
        this.set(path, Math.max(0, parseInt(event.target.value, 10) || 0));
    }

    @action setMoney(path, value) {
        this.set(path, Number(value) || 0);
    }

    @action toggle(path, on) {
        this.set(path, on);
    }

    @action toggleBonus(id, on) {
        this.rule = { ...this.rule, bonuses: this.rule.bonuses.map((bonus) => (bonus.id === id ? { ...bonus, on } : bonus)) };
    }

    @action removeBonus(id) {
        this.rule = { ...this.rule, bonuses: this.rule.bonuses.filter((bonus) => bonus.id !== id) };
    }

    @action startBonus() {
        this.bonusDraft = { id: null, type: 'time_window', name: '', on: true, amount: 0, from: '20:00', to: '23:59', days: [1, 2, 3, 4, 5, 6, 7], jobs: 60 };
    }

    @action editBonus(bonus) {
        const original = this.rule.bonuses.find((item) => item.id === bonus.id);
        this.bonusDraft = { days: [1, 2, 3, 4, 5, 6, 7], jobs: 60, from: '20:00', to: '23:59', ...original };
    }

    @action cancelBonus() {
        this.bonusDraft = null;
    }

    @action setBonus(key, eventOrValue) {
        let value = eventOrValue?.target ? eventOrValue.target.value : eventOrValue;
        if (key === 'jobs') {
            value = Math.max(1, parseInt(value, 10) || 0);
        }
        if (key === 'amount') {
            value = Number(value) || 0;
        }
        this.bonusDraft = { ...this.bonusDraft, [key]: value };
    }

    @action toggleBonusDay(day) {
        const days = this.bonusDraft.days ?? [];
        this.bonusDraft = { ...this.bonusDraft, days: days.includes(day) ? days.filter((item) => item !== day) : [...days, day].sort() };
    }

    @action saveBonus() {
        const draft = { ...this.bonusDraft };
        if (!draft.name?.trim()) {
            draft.name = this.intl.t(`driver-pay.bonus-type-${draft.type}`);
        }
        const bonus =
            draft.type === 'weekly_target'
                ? { id: draft.id, type: 'weekly_target', name: draft.name, on: draft.on !== false, amount: draft.amount, jobs: draft.jobs }
                : { id: draft.id, type: 'time_window', name: draft.name, on: draft.on !== false, amount: draft.amount, from: draft.from, to: draft.to, days: draft.days };
        if (bonus.id) {
            this.rule = { ...this.rule, bonuses: this.rule.bonuses.map((item) => (item.id === bonus.id ? bonus : item)) };
        } else {
            bonus.id = `b${Date.now().toString(36)}`;
            this.rule = { ...this.rule, bonuses: [...this.rule.bonuses, bonus] };
        }
        this.bonusDraft = null;
    }

    @action turnOnShifts() {
        this.hostRouter.transitionTo('console.fleet-ops.settings.navigator-app');
    }

    @action payByTimeOnJob() {
        this.set('base.hourly_basis', 'on_job');
    }

    @action cancel() {
        if (typeof this.args.onCancel === 'function') {
            this.args.onCancel();
        }
    }

    /** What is sent: "at most" of zero means no limit. */
    get payload() {
        const rule = { ...this.rule, limits: { ...this.rule.limits, max: Number(this.rule.limits.max) > 0 ? Number(this.rule.limits.max) : null } };
        return { name: this.name.trim(), description: this.args.plan?.description ?? '', pays_per_job: this.paysPerJob, shows_pay: this.showsPay, rule };
    }

    @action save() {
        if (!this.canSave) {
            return;
        }
        if (this.isNew) {
            return this.persist.perform();
        }
        this.modalsManager.confirm({
            title: this.intl.t('driver-pay.save-confirm-title'),
            body: this.intl.t('driver-pay.save-confirm-body', { name: this.name.trim() }),
            acceptButtonText: this.intl.t('driver-pay.save-from-now'),
            confirm: async (modal) => {
                modal.startLoading();
                await this.persist.perform();
                modal.done();
            },
        });
    }

    @task *persist() {
        try {
            const response = this.isNew
                ? yield this.fetch.post('fleet-ops/driver-pay/plans', { plan: this.payload })
                : yield this.fetch.put(`fleet-ops/driver-pay/plans/${this.args.plan.id}`, { plan: this.payload });
            this.saveFailed = false;
            if (typeof this.args.onSaved === 'function') {
                this.args.onSaved(response?.plan, response?.affected ?? null);
            }
        } catch (error) {
            this.saveFailed = true;
        }
    }
}
