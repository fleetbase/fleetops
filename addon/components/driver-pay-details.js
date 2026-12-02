import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import { formatMoney, formatSignedMoney, getPath, setPath, leaves } from '../utils/driver-pay-format';

/** The values that can be changed for one driver only, and how each is shown. */
const OVERRIDE_FIELDS = [
    { path: 'base.percent', kind: 'percent', baseType: 'fee_share' },
    { path: 'base.amount', kind: 'money', baseType: 'fixed' },
    { path: 'base.amount', kind: 'money', baseType: 'hourly' },
    { path: 'extras.per_km.amount', kind: 'money' },
    { path: 'extras.per_waypoint.amount', kind: 'money' },
    { path: 'extras.per_item.amount', kind: 'money' },
    { path: 'extras.attempt.amount', kind: 'money' },
    { path: 'extras.waiting.amount_per_min', kind: 'money' },
    { path: 'limits.min', kind: 'money' },
    { path: 'limits.max', kind: 'money' },
];

/**
 * The Pay tab on a driver: the plan they are on, anything changed for them only, the next
 * payout, this week's figures, and each job with how its pay was worked out; a job's pay can
 * be adjusted with a reason.
 *
 * @argument {DriverModel} driver
 */
export default class DriverPayDetailsComponent extends Component {
    @service fetch;
    @service intl;
    @service notifications;

    @tracked data = null;
    @tracked plans = [];
    @tracked currency = 'USD';
    @tracked loadFailed = false;
    @tracked expanded = {};
    @tracked overrideDraft = null;
    @tracked adjusting = null;

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    get driverId() {
        return this.args.driver?.public_id ?? this.args.driver?.id;
    }

    get firstName() {
        const name = this.data?.driver?.name ?? this.args.driver?.name ?? '';
        return String(name).split(' ')[0] || name;
    }

    get defaultPlan() {
        return this.plans.find((plan) => plan.is_default) ?? null;
    }

    get selectedPlanId() {
        const id = this.data?.plan?.id ?? null;
        return id && id !== this.defaultPlan?.id ? id : '';
    }

    get planOptions() {
        const label = (plan) => (plan.pays_per_job === false ? this.intl.t('driver-pay.plan-salaried-suffix', { name: plan.name }) : plan.name);
        const options = [];
        if (this.defaultPlan) {
            options.push({ value: '', label: this.intl.t('driver-pay.plan-default-suffix', { name: label(this.defaultPlan) }), selected: this.selectedPlanId === '' });
        }
        for (const plan of this.plans) {
            if (plan.is_default) {
                continue;
            }
            options.push({ value: plan.id, label: label(plan), selected: this.selectedPlanId === plan.id });
        }
        return options;
    }

    get effectivePlan() {
        return this.data?.effective_plan ?? null;
    }

    /** The plan doesn't pay per job (salaried outside Fleetbase). */
    get isSalaried() {
        return this.effectivePlan?.pays_per_job === false;
    }

    /** The server's summary says both how the plan pays and whether drivers see it. */
    get planSummary() {
        return this.effectivePlan?.summary ?? '';
    }

    get title() {
        return this.intl.t('driver-pay.how-paid', { name: this.firstName });
    }

    get justForTitle() {
        return this.intl.t('driver-pay.just-for', { name: this.firstName });
    }

    get changeForText() {
        return this.intl.t('driver-pay.change-for-only', { name: this.firstName });
    }

    formatValue(path, value) {
        if (value === null || value === undefined || value === '') {
            return path === 'limits.max' ? this.intl.t('driver-pay.no-limit') : '—';
        }
        if (typeof value === 'boolean') {
            return this.intl.t(value ? 'driver-pay.on' : 'driver-pay.off');
        }
        if (path.endsWith('percent')) {
            return `${value}%`;
        }
        if (path.endsWith('free_minutes')) {
            return this.intl.t('driver-pay.minutes', { count: value });
        }
        if (path.endsWith('amount') || path.endsWith('amount_per_min') || path.startsWith('limits.')) {
            return formatMoney(value, this.currency);
        }
        return String(value);
    }

    labelFor(path) {
        const key = `driver-pay.override-${path.replace(/\./g, '-').replace(/_/g, '-')}`;
        return this.intl.exists(key) ? this.intl.t(key) : path;
    }

    get overrideRows() {
        const override = this.data?.override;
        if (!override) {
            return [];
        }
        const planRule = this.effectivePlan?.rule ?? {};
        return leaves(override).map(([path, value]) => ({
            path,
            label: this.labelFor(path),
            value: this.formatValue(path, value),
            instead: this.formatValue(path, getPath(planRule, path)),
        }));
    }

    get overrideSince() {
        if (!this.data?.override) {
            return null;
        }
        const date = this.data.override_at ? this.formatDay(this.data.override_at, { weekday: 'short', day: 'numeric', month: 'short' }) : '';
        const by = this.data.override_by ?? '';
        return [date, by ? this.intl.t('driver-pay.by', { name: by }) : ''].filter(Boolean).join(' · ');
    }

    get overrideFieldOptions() {
        const baseType = this.effectivePlan?.rule?.base?.type ?? 'fee_share';
        return OVERRIDE_FIELDS.filter((field) => !field.baseType || field.baseType === baseType).map((field) => ({
            ...field,
            label: this.labelFor(field.path),
            selected: this.overrideDraft?.path === field.path,
        }));
    }

    get overrideDraftIsPercent() {
        return this.overrideDraft?.kind === 'percent';
    }

    get nextPayout() {
        const payout = this.data?.next_payout;
        if (!payout) {
            return null;
        }
        return { date: this.formatDay(payout.date, { weekday: 'long', day: 'numeric', month: 'short' }), amount: formatMoney(payout.amount ?? 0, this.currency) };
    }

    get kpis() {
        const week = this.data?.week;
        if (!week) {
            return null;
        }
        const tipped = (this.data.jobs ?? []).filter((job) => (job.lines ?? []).some((line) => line.key === 'tip' && Number(line.amount) > 0)).length;
        const target = week.target;
        return {
            total: formatMoney(week.total ?? 0, this.currency),
            jobs: this.intl.t('driver-pay.jobs-count', { count: week.jobs ?? 0 }),
            average: formatMoney(week.average ?? 0, this.currency),
            tips: formatMoney(week.tips ?? 0, this.currency),
            tipped: this.intl.t('driver-pay.jobs-count', { count: tipped }),
            target: target ? `${target.done ?? 0} / ${target.goal ?? 0}` : '—',
            targetNote: target
                ? this.intl.t('driver-pay.target-note', { amount: formatMoney(target.bonus ?? 0, this.currency), goal: target.goal ?? 0 })
                : this.intl.t('driver-pay.no-target'),
        };
    }

    get jobs() {
        return (this.data?.jobs ?? []).map((job) => {
            const lines = (job.lines ?? []).map((line) => ({ ...line, amountText: formatMoney(line.amount ?? 0, this.currency) }));
            return {
                job,
                id: job.order_id,
                finished: this.formatDay(job.finished_at, { weekday: 'short', hour: '2-digit', minute: '2-digit' }),
                tracking: job.tracking_number ?? job.order_id,
                failed: job.outcome === 'attempt_failed',
                lines,
                brief: lines.map((line) => line.label).join(' · '),
                total: formatMoney(job.total ?? 0, this.currency),
                adjusted: job.adjusted
                    ? this.intl.t('driver-pay.adjusted-by', { amount: formatSignedMoney(job.adjusted.amount, this.currency), name: job.adjusted.by ?? '', reason: job.adjusted.reason ?? '' })
                    : null,
                isOpen: Boolean(this.expanded[job.order_id]),
                isAdjusting: this.adjusting?.orderId === job.order_id,
            };
        });
    }

    formatDay(value, options) {
        if (!value) {
            return '';
        }
        const date = new Date(value);
        if (isNaN(date.getTime())) {
            return String(value);
        }
        try {
            return new Intl.DateTimeFormat(undefined, options).format(date);
        } catch (error) {
            return date.toLocaleString();
        }
    }

    @task *load() {
        try {
            const [driverPay, plans] = yield Promise.all([this.fetch.get(`fleet-ops/driver-pay/drivers/${this.driverId}`), this.fetch.get('fleet-ops/driver-pay/plans')]);
            this.data = driverPay;
            this.plans = plans?.plans ?? [];
            this.currency = plans?.currency ? String(plans.currency).toUpperCase() : 'USD';
            this.loadFailed = false;
        } catch (error) {
            this.loadFailed = true;
        }
    }

    @task *update(changes) {
        try {
            const payload = { plan_id: this.selectedPlanId || null, override: this.data?.override ?? null, ...changes };
            this.data = yield this.fetch.put(`fleet-ops/driver-pay/drivers/${this.driverId}`, payload);
            this.notifications.success(this.intl.t('driver-pay.driver-saved'));
            return true;
        } catch (error) {
            this.notifications.serverError(error);
            return false;
        }
    }

    @action choosePlan(event) {
        this.update.perform({ plan_id: event.target.value || null });
    }

    @action startOverride() {
        const first = this.overrideFieldOptions[0];
        this.overrideDraft = { path: first.path, kind: first.kind, value: getPath(this.effectivePlan?.rule ?? {}, first.path) ?? 0 };
    }

    @action setOverrideField(event) {
        const field = this.overrideFieldOptions.find((item) => item.path === event.target.value) ?? this.overrideFieldOptions[0];
        this.overrideDraft = { path: field.path, kind: field.kind, value: getPath(this.effectivePlan?.rule ?? {}, field.path) ?? 0 };
    }

    @action setOverridePercent(event) {
        this.overrideDraft = { ...this.overrideDraft, value: Math.max(0, Math.min(100, Number(event.target.value) || 0)) };
    }

    @action setOverrideMoney(value) {
        this.overrideDraft = { ...this.overrideDraft, value: Number(value) || 0 };
    }

    @action cancelOverride() {
        this.overrideDraft = null;
    }

    @action async saveOverride() {
        const draft = this.overrideDraft;
        const override = setPath(this.data?.override ?? {}, draft.path, draft.value);
        if (await this.update.perform({ override })) {
            this.overrideDraft = null;
        }
    }

    @action removeOverride(path) {
        let override = {};
        for (const [leafPath, value] of leaves(this.data?.override ?? {})) {
            if (leafPath !== path) {
                override = setPath(override, leafPath, value);
            }
        }
        this.update.perform({ override: Object.keys(override).length ? override : null });
    }

    @action toggleJob(orderId) {
        this.expanded = { ...this.expanded, [orderId]: !this.expanded[orderId] };
    }

    @action startAdjust(orderId, event) {
        event?.stopPropagation?.();
        this.adjusting = { orderId, direction: 'add', amount: 0, reason: '' };
    }

    @action cancelAdjust() {
        this.adjusting = null;
    }

    @action setAdjust(key, eventOrValue) {
        const value = eventOrValue?.target ? eventOrValue.target.value : eventOrValue;
        this.adjusting = { ...this.adjusting, [key]: key === 'amount' ? Number(value) || 0 : value };
    }

    get canSaveAdjust() {
        return this.adjusting && Number(this.adjusting.amount) > 0 && String(this.adjusting.reason ?? '').trim().length > 0;
    }

    @task *saveAdjust() {
        const { orderId, direction, amount, reason } = this.adjusting;
        const signed = direction === 'remove' ? -Math.abs(amount) : Math.abs(amount);
        try {
            const row = yield this.fetch.post(`fleet-ops/driver-pay/drivers/${this.driverId}/jobs/${orderId}/adjust`, { amount: signed, reason: reason.trim() });
            const updated = row?.job ?? row;
            if (updated && this.data) {
                this.data = { ...this.data, jobs: (this.data.jobs ?? []).map((job) => (job.order_id === orderId ? { ...job, ...updated } : job)) };
            }
            this.adjusting = null;
            this.notifications.success(this.intl.t('driver-pay.adjusted-saved'));
            yield this.load.perform();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action exportJobs() {
        const quote = (value) => `"${String(value ?? '').replace(/"/g, '""')}"`;
        const rows = [[this.intl.t('driver-pay.col-finished'), this.intl.t('driver-pay.col-order'), this.intl.t('driver-pay.col-worked-out'), this.intl.t('driver-pay.col-pay')]];
        for (const row of this.jobs) {
            const detail = [row.failed ? this.intl.t('driver-pay.couldnt-deliver') : null, ...row.lines.map((line) => `${line.label} ${line.amountText}`), row.adjusted]
                .filter(Boolean)
                .join('; ');
            rows.push([row.job.finished_at ?? '', row.tracking, detail, row.total]);
        }
        const csv = rows.map((cells) => cells.map(quote).join(',')).join('\n');
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `driver-pay-${this.driverId}.csv`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }
}
