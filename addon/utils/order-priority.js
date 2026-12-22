/** An order's priority is 0 to 100, 50 unless it is set; the planner takes the highest first. */
export const PRIORITY_STEPS = [
    { value: 0, label: 'Lowest' },
    { value: 25, label: 'Low' },
    { value: 50, label: 'Normal' },
    { value: 75, label: 'High' },
    { value: 100, label: 'Urgent' },
];

export const NORMAL_PRIORITY = 50;

/** `null`, blank and what is no number are the default. */
export function priorityOf(value) {
    const number = value === null || value === undefined || value === '' ? NaN : Number(value);
    return Number.isFinite(number) ? Math.min(100, Math.max(0, Math.round(number))) : NORMAL_PRIORITY;
}

/** The step a priority is nearest to; halfway, the higher one. */
export function priorityStep(value) {
    const priority = priorityOf(value);
    return PRIORITY_STEPS.reduce((nearest, step) => (Math.abs(step.value - priority) <= Math.abs(nearest.value - priority) ? step : nearest));
}
