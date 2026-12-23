import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { inject as service } from '@ember/service';
import { metaLine, pills } from '../../utils/sheet-pills';
import { hasLinkedUser, isStaffLinked, linkedUserStatus } from '../../utils/profile-login-actions';

const LOGIN_TONES = { active: 'ok', pending: 'warn' };

export default class ContactPanelHeaderComponent extends SheetPanelHeaderComponent {
    @service contactSummary;
    @service intl;

    get isCustomer() {
        return this.args.resource?.type === 'customer';
    }

    /** Where other extensions add pills of their own, each drawn as a `fleetops-sheet-pill`. */
    get pillsRegistry() {
        return `fleet-ops:component:${this.isCustomer ? 'customer' : 'contact'}:header:pills`;
    }

    get sheetMeta() {
        const r = this.args.resource;
        return metaLine(this.isCustomer ? this.intl.t('resource.customer') : r?.title, r?.email, r?.phone);
    }

    get vendorPills() {
        const vendors = this.isCustomer ? [] : (this.contactSummary.vendors(this.args.resource) ?? []);
        return vendors.map((vendor) => ({ key: `vendor-${vendor.id}`, label: vendor.name, tone: 'info' }));
    }

    get loginPill() {
        const r = this.args.resource;
        if (!hasLinkedUser(r)) {
            return null;
        }

        if (isStaffLinked(r)) {
            return { key: 'login', label: this.intl.t('contact.login.staff'), tone: 'info' };
        }

        const status = linkedUserStatus(r);
        const known = `contact.login.pill-${status}`;
        return { key: 'login', label: this.intl.exists(known) ? this.intl.t(known) : this.intl.t('contact.login.pill-inactive'), tone: LOGIN_TONES[status] ?? 'neutral' };
    }

    get sheetPills() {
        return pills(this.vendorPills, this.loginPill);
    }
}
