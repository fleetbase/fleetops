import { changeKind } from './activity-kinds';

/** Steps shown on the line: the flow's first and last, and those around where the order is. */
const MOST_ON_LINE = 5;

/** What a proof photo may be. */
export const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

/** @param {Array<{ code, label, state }>} line */
export function shortLine(line = []) {
    if (line.length <= MOST_ON_LINE) {
        return line;
    }
    const found = line.findIndex(({ state }) => state === 'now');
    const at = found === -1 ? line.length - 1 : found;
    const from = Math.min(Math.max(1, at - 1), line.length - MOST_ON_LINE + 1);
    return [line[0], ...line.slice(from, from + MOST_ON_LINE - 2), line.at(-1)];
}

/** The stop as the server finds it: its own id, as one place can be two stops of an order. */
export const stopKey = (stop) => stop?.waypoint?.waypoint_public_id ?? stop?.place?.id ?? stop?.place?.public_id ?? null;

/**
 * What may be said to have happened: the flow's next steps, a failed attempt, or something of
 * the operator's own.
 *
 * @param {Object} answer from `orders/{id}/activity-steps`
 */
export function stepCards(answer) {
    if (!answer || answer.is_finished) {
        return [];
    }
    const steps = (answer.steps ?? []).map((step, index) => ({
        key: `step:${step.code}`,
        kind: 'step',
        activity: step,
        icon: changeKind(step).icon,
        title: step._resolved_status || step.status,
        line: step._resolved_details || step.details || null,
        short: index === 0 ? 'Next' : null,
        effects: step.effects ?? [],
        needsProof: Boolean(step.require_pod),
        takesProof: Boolean(step.require_pod || step.complete),
        needsInspection: Boolean(step.require_inspection),
        inspection: step.inspection_form_name ?? null,
    }));
    const attempt = answer.attempt?.allowed
        ? [
              {
                  key: 'attempt',
                  kind: 'attempt',
                  icon: 'triangle-exclamation',
                  title: 'Could not deliver',
                  line: 'Records a failed attempt',
                  effects: answer.attempt.effects ?? [],
                  takesProof: false,
              },
          ]
        : [];
    const own =
        answer.own_allowed === false
            ? []
            : [
                  {
                      key: 'own',
                      kind: 'own',
                      icon: 'pencil',
                      title: 'Something else',
                      line: 'Your own status and text',
                      effects: [{ icon: 'wave-square', text: `It is written in the activity, and becomes the ${answer.by_stop ? 'stop' : 'order'}’s status.` }],
                      takesProof: false,
                  },
              ];
    return [...steps, ...attempt, ...own];
}

/** `Waiting for the lift` is `waiting_for_the_lift` for the flow. */
export const codeFrom = (status) =>
    String(status ?? '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');

/**
 * What is still missing before it can be saved, or null.
 *
 * @param {Object} card one of `stepCards`
 * @param {{ photos: Number, skipsProof: Boolean, skipsInspection: Boolean, reason: String, status: String, isEarlier: Boolean, at: String }} draft
 */
export function missingFrom(card, draft) {
    if (!card) {
        return 'Choose what happened';
    }
    if (card.needsProof && !draft.photos && !draft.skipsProof) {
        return 'A photo is needed first';
    }
    if (card.needsInspection && !draft.skipsInspection) {
        return 'An inspection is needed first';
    }
    if (card.kind === 'attempt' && !draft.reason) {
        return 'Say what went wrong';
    }
    if (card.kind === 'own' && !codeFrom(draft.status)) {
        return 'Give it a status';
    }
    return draft.isEarlier && !draft.at ? 'Give the time' : null;
}

/** What the button says. */
export function saveLabel(card, draft) {
    if (!card) {
        return 'Save';
    }
    if (card.kind === 'attempt') {
        return 'Record the attempt';
    }
    if (card.kind === 'own') {
        return 'Add activity';
    }
    return `Mark as ${String(card.title)
        .replace(/^order\s+/i, '')
        .toLowerCase()}${card.needsProof && draft.skipsProof ? ', without proof' : ''}`;
}

/** A finished order's steps to go back to, each with what that means. */
export function correctionCards(answer, stops = []) {
    const last = stops.at(-1);
    return (answer?.corrections ?? []).map((step, index) => ({
        ...step,
        line:
            step.code === 'canceled'
                ? 'It should not have been delivered'
                : index === 0 && last
                  ? `Go back to ${stops.length > 2 ? `stop ${last.label}, ` : ''}${last.name}`
                  : 'Go back to an earlier step',
    }));
}

const two = (number) => String(number).padStart(2, '0');

/** A date as a `datetime-local` field has it. */
export function fieldTime(value) {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '' : `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}T${two(date.getHours())}:${two(date.getMinutes())}`;
}
