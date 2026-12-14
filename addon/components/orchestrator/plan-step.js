import { action } from '@ember/object';
import OrchestratorPhaseBuilderComponent from './phase-builder';

/**
 * Orchestrator::PlanStep
 *
 * The canvas window's Plan step (O2): the phase builder restyled into the
 * window. It keeps the builder's phase editing (mode, engine, strategy,
 * packing, order statuses, auto-commit) and adds the run's scope, the
 * constraints the canvas applies to every phase and "Run on N orders".
 *
 * Arguments of Orchestrator::PhaseBuilder, plus:
 * @arg dayLabel / orderCount / poolCount / selectedOrderCount / vehicleCount / driverCount
 * @arg loadLabel          - The run's weight against the vehicles' capacity, e.g. "1,240 kg of 3,000 kg capacity"
 * @arg constraints        - { respectCapacity, respectSkills, returnToDepot, balanceWorkload }
 * @arg onSetConstraint(key, value)
 * @arg pickupsFirst / onSetPickupsFirst(value)   - phase option `pickups_first`
 * @arg startAt                                   - phase option `start_at`
 * @arg runError / isRunning / onRun() / onGoTo(step)
 */
export default class OrchestratorPlanStepComponent extends OrchestratorPhaseBuilderComponent {
    engineName(id) {
        if (!id) return this.intl.t('orchestrator.canvas.engine-default');
        return (this.args.availableEngines ?? []).find((engine) => engine.id === id)?.name ?? id;
    }

    /** The engine the default pass runs: the one chosen in Orchestrator settings. */
    get defaultEngineName() {
        return this.engineName(this.args.defaultEngine ?? 'greedy');
    }

    /** Edit the default pass: it becomes a phase of its own, so its engine and options can be set. */
    @action editDefaultPhase() {
        const phase = this._defaultPhase('allocate');
        this.args.onPhasesChange?.([phase]);
        this.editingIndex = 0;
        this.draftPhase = { ...phase };
    }

    get phaseRows() {
        return (this.args.phases ?? []).map((phase, index) => {
            const parts = [this.engineName(phase.engine)];
            if (phase.mode === 'assign_vehicles' && phase.engine === 'vroom') {
                parts.push(this.allocationStrategyOptions.find((o) => o.value === phase.allocationStrategy)?.label);
                if (phase.allocationStrategy === 'capacity_only') {
                    parts.push(this.vehiclePackingOptions.find((o) => o.value === phase.vehiclePacking)?.label);
                }
            }
            parts.push((phase.orderStatuses ?? []).map((status) => this.orderStatusOptions.find((o) => o.value === status)?.label ?? status).join(', '));
            if (phase.autoCommit) parts.push(this.intl.t('orchestrator.auto-commit'));
            return { phase, index, number: index + 1, label: phase.label, detail: parts.filter(Boolean).join(' · '), editing: this.editingIndex === index, icon: this.modeIcon(phase.mode) };
        });
    }

    get constraintRows() {
        const c = this.args.constraints ?? {};
        const t = (key) => this.intl.t(`orchestrator.canvas.${key}`);
        return [
            { key: 'respectCapacity', label: this.intl.t('orchestrator.respect-capacity'), hint: t('hint-capacity'), on: c.respectCapacity },
            { key: 'respectSkills', label: this.intl.t('orchestrator.respect-skills'), hint: t('hint-skills'), on: c.respectSkills },
            { key: 'returnToDepot', label: t('return-to-start'), hint: t('hint-return'), on: c.returnToDepot },
            { key: 'balanceWorkload', label: this.intl.t('orchestrator.balance-workload'), hint: t('hint-balance'), on: c.balanceWorkload },
        ];
    }

    @action toggleConstraint(key, value) {
        this.args.onSetConstraint?.(key, value);
    }

    @action setDraftStatus(status) {
        this.toggleDraftOrderStatus(status);
    }
}
