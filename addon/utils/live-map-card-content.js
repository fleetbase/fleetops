import { isArray } from '@ember/array';
import { dasherize } from '@ember/string';
import titleize from 'ember-cli-string-helpers/utils/titleize';
import escapeHtml from './escape-html';

function resolveStatusClass(status) {
    const statusKey = escapeHtml(dasherize(status ?? 'default'));

    return `status-badge ${statusKey}-status-badge status-badge-${statusKey}`;
}

function titleizeStatus(status) {
    if (!status) {
        return '-';
    }

    return titleize(`${status}`.replace(/[_-]+/g, ' '));
}

function buildStatusBadge(status, label = status) {
    return `
        <div class="${resolveStatusClass(status)} shadow-none ml-auto">
            <span class="rounded-full text-[9px] px-1.5 py-0.5">${escapeHtml(titleizeStatus(label))}</span>
        </div>`;
}

function toPlainArray(value) {
    if (!value) {
        return [];
    }

    if (typeof value.toArray === 'function') {
        return value.toArray();
    }

    return isArray(value) ? Array.from(value) : [];
}

/**
 * Stacked list of attached assets (trailers, devices) with an online dot per row,
 * or a dash when nothing is attached. Names are user data, so they are escaped.
 */
function buildAttachmentList(items, resolveName) {
    if (items.length === 0) {
        return '-';
    }

    return items
        .map((item) => {
            const onlineClass = item.online ? 'bg-green-400' : 'bg-gray-500';

            return `
                <div class="flex items-center gap-1 min-w-0">
                    <span class="inline-block w-1.5 h-1.5 rounded-full shrink-0 ${onlineClass}"></span>
                    <span class="truncate">${escapeHtml(resolveName(item))}</span>
                </div>`;
        })
        .join('');
}

function buildMetaCell(label, value, valueClass = '') {
    const shouldTruncate = valueClass.split(' ').includes('truncate');
    const flowClass = shouldTruncate ? 'min-w-0 w-full' : 'whitespace-normal break-words';

    return `
        <div class="rounded bg-gray-900 shadow-md px-1.5 py-1 min-w-0">
            <div class="text-[9px] font-semibold uppercase text-gray-400 leading-none">${label}</div>
            <div class="text-[11px] text-white leading-tight ${flowClass} ${valueClass}">${value ?? '-'}</div>
        </div>`;
}

function buildLiveMapCard(content, framed = false) {
    const frameClasses = framed ? 'relative rounded-lg bg-gray-900 shadow-lg p-1.5 text-white' : '';
    const closeButton = framed ? '<button type="button" class="fleetops-google-popover__close" data-fleetops-google-popover-close aria-label="Close">&times;</button>' : '';

    return `<div class="w-[280px] max-w-[calc(100vw-2rem)] ${frameClasses}">${closeButton}${content}</div>`;
}

function resolveDriverStatus(driver) {
    return driver.meta?.status_label ?? titleizeStatus(driver.status);
}

function resolveDriverLocation(driver) {
    return driver.meta?.location_coordinates ?? resolveLocationCoordinates(driver.location);
}

function resolveDriverSpeed(driver) {
    return driver.meta?.speed_label ?? `${driver.speed ?? '-'} km/h`;
}

function resolveDriverHeading(driver) {
    return driver.meta?.heading_label ?? driver.heading ?? '-';
}

function resolveDriverId(driver) {
    return driver.public_id ?? driver.id ?? '-';
}

function resolveVehicleNumber(vehicle) {
    return vehicle.internal_id ?? vehicle.public_id ?? vehicle.plate_number ?? vehicle.serial_number ?? vehicle.vin ?? '-';
}

function resolveTrailerName(trailer) {
    return trailer.displayName ?? trailer.display_name ?? trailer.name ?? trailer.public_id ?? '-';
}

function resolveDeviceName(device) {
    return device.displayName ?? device.display_name ?? device.name ?? device.device_id ?? device.public_id ?? '-';
}

export function resolveVehicleTrailers(vehicle) {
    return toPlainArray(vehicle.trailers);
}

export function resolveVehicleDevices(vehicle) {
    return toPlainArray(vehicle.devices);
}

function resolveVehicleStatus(vehicle) {
    return vehicle.meta?.status_label ?? vehicle.current_status ?? vehicle.status ?? '-';
}

function resolveVehicleLocation(vehicle) {
    return vehicle.meta?.location_coordinates ?? resolveLocationCoordinates(vehicle.location);
}

function resolveVehicleSpeed(vehicle) {
    return vehicle.meta?.speed_label ?? `${vehicle.speed ?? '-'} km/h`;
}

function resolveVehicleHeading(vehicle) {
    return vehicle.meta?.heading_label ?? vehicle.heading ?? '-';
}

function resolveLocationCoordinates(location) {
    if (!location) {
        return '-';
    }

    if (location?.coordinates && isArray(location.coordinates)) {
        const [lng, lat] = location.coordinates;
        return Number.isFinite(lat) && Number.isFinite(lng) ? `${formatCoordinate(lat)} ${formatCoordinate(lng)}` : '-';
    }

    if (isArray(location) && location.length >= 2) {
        const [lat, lng] = location;
        return Number.isFinite(lat) && Number.isFinite(lng) ? `${formatCoordinate(lat)} ${formatCoordinate(lng)}` : '-';
    }

    return '-';
}

function formatCoordinate(coordinate) {
    return `${Math.round(coordinate * 10000) / 10000}`;
}

export function buildDriverLiveMapContent(driver, framed = false) {
    const status = resolveDriverStatus(driver);
    const onlineClass = driver.online ? 'bg-green-400' : 'bg-red-500';

    return buildLiveMapCard(
        `
            <div class="fleetops-google-hover-tooltip__title mb-1.5 flex items-center gap-1.5">
                <span class="inline-block w-2 h-2 rounded-full ${onlineClass}"></span>
                <span>${escapeHtml(driver.name ?? '-')}</span>
                ${buildStatusBadge(driver.status, status)}
            </div>
            <div class="grid grid-cols-2 gap-1">
                ${buildMetaCell('ID', escapeHtml(resolveDriverId(driver)))}
                ${buildMetaCell('Phone', escapeHtml(driver.phone ?? '-'))}
                ${buildMetaCell('Vehicle', escapeHtml(driver.vehicle_name ?? '-'))}
                ${buildMetaCell('Email', escapeHtml(driver.email ?? '-'), 'truncate')}
                ${buildMetaCell('Order', escapeHtml(driver.meta?.current_order_reference ?? '-'))}
                ${buildMetaCell('Speed', escapeHtml(resolveDriverSpeed(driver)))}
                ${buildMetaCell('Heading', escapeHtml(resolveDriverHeading(driver)))}
                ${buildMetaCell('Location', escapeHtml(resolveDriverLocation(driver)))}
            </div>
        `,
        framed
    );
}

export function buildVehicleLiveMapContent(vehicle, framed = false) {
    const status = resolveVehicleStatus(vehicle);
    const onlineClass = vehicle.online ? 'bg-green-400' : 'bg-red-500';

    return buildLiveMapCard(
        `
            <div class="fleetops-google-hover-tooltip__title mb-1.5 flex items-center gap-1.5">
                <span class="inline-block w-2 h-2 rounded-full ${onlineClass}"></span>
                <span>${escapeHtml(vehicle.displayName ?? '-')}</span>
                ${buildStatusBadge(vehicle.status, status)}
            </div>
            <div class="grid grid-cols-2 gap-1">
                ${buildMetaCell('Vehicle #', escapeHtml(resolveVehicleNumber(vehicle)))}
                ${buildMetaCell('Driver', escapeHtml(vehicle.driver_name ?? vehicle.driver?.name ?? '-'))}
                ${buildMetaCell('Trailers', buildAttachmentList(resolveVehicleTrailers(vehicle), resolveTrailerName))}
                ${buildMetaCell('Devices', buildAttachmentList(resolveVehicleDevices(vehicle), resolveDeviceName))}
                ${buildMetaCell('Order', escapeHtml(vehicle.meta?.current_order_reference ?? '-'))}
                ${buildMetaCell('Speed', escapeHtml(resolveVehicleSpeed(vehicle)))}
                ${buildMetaCell('Heading', escapeHtml(resolveVehicleHeading(vehicle)))}
                ${buildMetaCell('Location', escapeHtml(resolveVehicleLocation(vehicle)))}
            </div>
        `,
        framed
    );
}

export function buildPlaceInfoWindowContent(place) {
    return `
        <div class="fleetops-google-popover fleetops-google-popover--compact">
            <div class="fleetops-google-popover__body">
                <div class="fleetops-google-popover__title">${escapeHtml(place.name ?? place.address ?? '-')}</div>
                <div class="fleetops-google-popover__meta">${escapeHtml(place.address)}</div>
            </div>
        </div>`;
}

export function buildPlaceTooltipContent(place) {
    return `
        <div class="fleetops-google-hover-tooltip__title">${escapeHtml(place.name ?? place.address ?? '-')}</div>
        <div class="fleetops-google-hover-tooltip__meta">${escapeHtml(place.address)}</div>
    `;
}
