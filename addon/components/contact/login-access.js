import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { formatDistanceToNow, isValid } from 'date-fns';
import { hasLinkedUser, isStaffLinked, linkedUserStatus, loadedUser } from '../../utils/profile-login-actions';
import consoleRouter from '../../utils/console-router';

const TONES = { active: 'ok', pending: 'warn', staff: 'info' };

/** "2 days ago", or null for someone who has not signed in. */
export function lastSignIn(contact) {
    const lastLogin = loadedUser(contact)?.last_login;
    const date = lastLogin ? new Date(lastLogin) : null;

    return date && isValid(date) ? formatDistanceToNow(date, { addSuffix: true }) : null;
}

/**
 * Whether a customer or contact can sign in, and the account actions that fit: the same ones
 * the sheet's menu has. A team member's login is managed in IAM.
 */
export default class ContactLoginAccessComponent extends Component {
    @service contactActions;
    /** Wherever this is rendered: in the engine, or in a panel the console renders. */
    get hostRouter() {
        return consoleRouter(this);
    }
    @service intl;
    @service('universe/extension-manager') extensionManager;

    get state() {
        const contact = this.args.resource;
        if (!hasLinkedUser(contact)) {
            return 'none';
        }

        if (isStaffLinked(contact)) {
            return 'staff';
        }

        const status = linkedUserStatus(contact);
        return ['active', 'pending'].includes(status) ? status : 'inactive';
    }

    get tone() {
        return TONES[this.state] ?? 'neutral';
    }

    get label() {
        return this.intl.t(`contact.login.${this.state}`);
    }

    get text() {
        const lastLogin = lastSignIn(this.args.resource);
        return this.state === 'active' && lastLogin ? this.intl.t('contact.login.signed-in', { ago: lastLogin }) : this.intl.t(`contact.login.${this.state}-text`);
    }

    get loginActions() {
        const contact = this.args.resource;
        const button = (name, fn, isDanger = false) => ({ name, text: this.intl.t(`contact.login.actions.${name}`), fn: () => fn.call(this.contactActions, contact), isDanger });
        const { openResetPasswordModal, confirmSendCredentials, confirmDeactivatePortalLogin, confirmReactivatePortalLogin } = this.contactActions;

        switch (this.state) {
            case 'active':
                return [button('reset-password', openResetPasswordModal), button('deactivate', confirmDeactivatePortalLogin, true)];
            case 'pending':
                return [button('send-credentials', confirmSendCredentials), button('reset-password', openResetPasswordModal)];
            case 'inactive':
                return [button('reactivate', confirmReactivatePortalLogin)];
            default:
                return [];
        }
    }

    get canOpenIam() {
        return this.state === 'staff' && this.extensionManager.isInstalled('@fleetbase/iam-engine');
    }

    @action openIam() {
        this.hostRouter.transitionTo('console.iam.users');
    }
}
