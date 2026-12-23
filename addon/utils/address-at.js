export const ADDRESS_KEYS = ['name', 'street1', 'street2', 'city', 'province', 'postal_code', 'neighborhood', 'district', 'building', 'country', 'address'];

/** The address at a point, as attributes a place takes; empty when it cannot be found. */
export default async function addressAt(fetch, { lat, lng }) {
    try {
        const found = await fetch.get('geocoder/reverse', { coordinates: `${lat},${lng}`, single: true });
        return Array.isArray(found) || !found ? {} : Object.fromEntries(ADDRESS_KEYS.filter((key) => found[key]).map((key) => [key, found[key]]));
    } catch {
        return {};
    }
}
