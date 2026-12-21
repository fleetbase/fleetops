import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { majorUnits, minorUnits } from '../../utils/carrier-format';

/**
 * Connects an account with a carrier, or changes one, in a sheet. The fields are the ones the carrier's
 * extension declared. A secret is never read back: an empty one keeps what is saved.
 *
 * `@carrier` its profile, `@account` when changing one, `@onClose(saved)`.
 */
export default class CarrierAccountFormComponent extends Component {
    @service carrierDispatch;
    @service notifications;

    @tracked draft = this.fresh();
    @tracked saved = null;
    @tracked error = null;
    @tracked isSaving = false;
    @tracked isCopied = false;

    fresh() {
        const { carrier, account } = this.args;
        const values = {};
        for (const field of carrier.fields ?? []) {
            values[field.key] = field.type === 'secret' ? '' : (account?.values?.[field.key] ?? field.default ?? (field.type === 'toggle' ? false : ''));
        }
        return {
            name: account?.name ?? '',
            source: account?.credentials_source ?? '',
            values,
            is_sandbox: account?.is_sandbox ?? false,
            is_on: account ? Boolean(account.is_enabled && account.fleetops?.is_on) : true,
            markup_percent: account?.fleetops?.markup_percent ? String(account.fleetops.markup_percent) : '',
            markup_min: account?.fleetops?.markup_min ? majorUnits(account.fleetops.markup_min) : '',
        };
    }

    get account() {
        return this.saved ?? this.args.account ?? null;
    }

    get title() {
        return this.account ? `Change ${this.account.name}` : `Connect ${this.args.carrier.name}`;
    }

    get isShared() {
        return Boolean(this.draft.source);
    }

    get fields() {
        const kept = this.account?.secrets ?? {};
        return (this.args.carrier.fields ?? []).map((field) => {
            const isKept = field.type === 'secret' && Boolean(kept[field.key]);
            return {
                ...field,
                id: `carrier-field-${field.key}`,
                value: this.draft.values[field.key],
                inputType: field.type === 'secret' ? 'password' : field.type === 'number' ? 'number' : 'text',
                isToggle: field.type === 'toggle',
                isSelect: field.type === 'select',
                hint: isKept ? 'Saved. Type a new one to replace it.' : (field.placeholder ?? ''),
                isNeeded: Boolean(field.required) && !isKept,
                choices: (field.options ?? []).map((option) => {
                    const value = option?.value ?? option?.id ?? option;
                    return { value, label: option?.label ?? option?.name ?? value, isOn: String(value) === String(this.draft.values[field.key]) };
                }),
            };
        });
    }

    /** What the carrier said when the keys were saved and it did not take them. */
    get failed() {
        return this.saved && this.saved.status !== 'connected' ? (this.saved.status_message ?? 'The connection could not be tested.') : null;
    }

    get missing() {
        if (this.isShared) {
            return null;
        }
        const field = this.fields.find((one) => one.isNeeded && (one.value === '' || one.value === null || one.value === undefined));
        return field ? `${field.label} is needed.` : null;
    }

    /** What a carrier's price of 20.00 becomes with this markup, as an example under the fields. */
    get example() {
        const percent = Number(this.draft.markup_percent) || 0;
        const least = minorUnits(this.draft.markup_min) ?? 0;
        if (!percent && !least) {
            return 'The customer is quoted the carrier’s price.';
        }
        const added = Math.max(Math.round((2000 * percent) / 100), least);
        return `A carrier’s price of 20.00 is quoted as ${((2000 + added) / 100).toFixed(2)}.`;
    }

    set(key, value) {
        this.draft = { ...this.draft, [key]: value };
        this.error = null;
    }

    @action type(key, event) {
        this.set(key, event.target.value);
    }

    @action check(key, event) {
        this.set(key, event.target.checked);
    }

    @action typeField(field, event) {
        const value = field.isToggle ? event.target.checked : event.target.value;
        this.draft = { ...this.draft, values: { ...this.draft.values, [field.key]: value } };
        this.error = null;
    }

    @action setSource(id) {
        this.set('source', id);
    }

    @action async copyAddress() {
        await navigator.clipboard?.writeText(this.account.webhook_url);
        this.isCopied = true;
    }

    @action cancel() {
        this.args.onClose?.(Boolean(this.saved));
    }

    @action async save(event) {
        event?.preventDefault();
        if (this.missing) {
            this.error = this.missing;
            return;
        }
        const { draft, account } = this;
        const least = minorUnits(draft.markup_min);
        if (draft.markup_min !== '' && least === null) {
            this.error = 'The least to add is an amount of 0 or more.';
            return;
        }
        const data = {
            name: draft.name.trim() || null,
            credentials_source: draft.source || null,
            values: draft.values,
            is_sandbox: draft.is_sandbox,
            fleetops: { is_on: draft.is_on, markup_percent: draft.markup_percent === '' ? 0 : draft.markup_percent, markup_min: least ?? 0 },
        };
        this.isSaving = true;
        try {
            const body = await this.carrierDispatch.saveAccount(account ? data : { ...data, carrier: this.args.carrier.key }, account?.id ?? null);
            if (body.account?.status === 'connected' || !draft.is_on) {
                this.notifications.success(`${body.account.name} is ${body.account.status === 'connected' ? 'connected' : 'saved'}.`);
                this.args.onClose?.(true);
                return;
            }
            // it is saved, and the carrier said no: the form stays, with what the carrier said
            this.saved = body.account;
            const values = { ...draft.values };
            for (const field of this.args.carrier.fields ?? []) {
                if (field.type === 'secret') {
                    values[field.key] = '';
                }
            }
            this.draft = { ...draft, name: body.account.name, values };
        } catch (error) {
            this.error = this.carrierDispatch.reason(error);
        } finally {
            this.isSaving = false;
        }
    }
}
