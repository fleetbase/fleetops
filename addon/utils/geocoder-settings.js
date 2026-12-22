/**
 * What the geocoder panels share: the system admin's (Admin::GeocoderSettings)
 * and an organization's (Organization::GeocoderSettings). Both are drawn from
 * the settings schema each provider declares on the server.
 */

/**
 * A provider's fields as the panels render them, from its settings schema,
 * the values entered so far and which of its secrets are saved.
 */
export function geocoderFields(provider, values = {}, secrets = {}, idPrefix = 'fleetops-geocoder') {
    return (provider?.schema ?? []).map((field) => {
        const isSecret = field.type === 'secret';
        const secretSet = isSecret && secrets[field.key] === true;

        return {
            ...field,
            id: `${idPrefix}-${provider.key}-${field.key}`,
            label: field.required ? field.label : `${field.label} (optional)`,
            value: values[field.key] || '',
            isSelect: field.type === 'select',
            inputType: isSecret ? 'password' : field.type === 'url' ? 'url' : 'text',
            placeholder: secretSet ? 'Saved · leave empty to keep it' : (field.default ?? ''),
            secretSet,
        };
    });
}

/**
 * A test lookup's answer in one line: the address found and its point, or why it failed.
 */
export function geocoderTestMessage(result) {
    if (!result) {
        return '';
    }

    if (result.status !== 'ok') {
        return result.error ?? 'The lookup failed.';
    }

    const { address, latitude, longitude } = result.result ?? {};
    const point = latitude === null || latitude === undefined ? 'no coordinates' : `${latitude}, ${longitude}`;

    return `${address || 'Found'} · ${point}`;
}
