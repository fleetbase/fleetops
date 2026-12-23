import SheetPanelHeaderComponent from '../../utils/sheet-panel-header';
import { metaLine, pills } from '../../utils/sheet-pills';
import { humanizeStatus } from '../../utils/orders-canvas-context';
import { get } from '@ember/object';

const SEVERITY_TONES = { info: 'info', notice: 'info', low: 'neutral', warning: 'warn', medium: 'warn', high: 'critical', error: 'critical', critical: 'critical' };

function firstPresent(...values) {
    return values.find((value) => value !== undefined && value !== null && value !== '');
}

/**
 * The connectivity event sheet's header: the event type, its device and
 * provider on the meta line, severity and processed state as pills, and
 * "Mark Processed" beside the header actions while the event is unprocessed.
 */
export default class DeviceEventPanelHeaderComponent extends SheetPanelHeaderComponent {
    get resource() {
        return this.args.resource;
    }

    get eventType() {
        return firstPresent(get(this.resource ?? {}, 'event_type'), get(this.resource ?? {}, 'type'));
    }

    get title() {
        return humanizeStatus(this.eventType) || 'Event';
    }

    get severity() {
        return firstPresent(get(this.resource ?? {}, 'severity'), 'info');
    }

    get deviceName() {
        const resource = this.resource ?? {};
        return firstPresent(get(resource, 'device_name'), get(resource, 'device_id'), get(resource, 'ident'));
    }

    get providerName() {
        const resource = this.resource ?? {};
        return firstPresent(get(resource, 'telematic_name'), get(resource, 'provider'));
    }

    get occurredAt() {
        return get(this.resource ?? {}, 'occurred_at');
    }

    get sheetMeta() {
        return metaLine(get(this.resource ?? {}, 'public_id'), this.deviceName, this.providerName);
    }

    get sheetPills() {
        const severity = String(this.severity).toLowerCase();
        return pills(
            { key: 'severity', label: humanizeStatus(severity), tone: SEVERITY_TONES[severity] ?? 'info' },
            this.args.isProcessed ? { key: 'processed', label: 'Processed', tone: 'ok' } : { key: 'processed', label: 'Unprocessed', tone: 'warn' }
        );
    }
}
