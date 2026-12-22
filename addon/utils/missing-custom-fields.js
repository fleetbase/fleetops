/** The labels of the required custom fields that are still empty. */
export default function missingCustomFields(manager) {
    if (typeof manager?.validateRequired !== 'function') {
        return [];
    }
    try {
        const { missing = [] } = manager.validateRequired() ?? {};
        return missing.map((item) => item.label ?? item.name ?? item.field?.label ?? item.customField?.label ?? 'a required field');
    } catch {
        return [];
    }
}
