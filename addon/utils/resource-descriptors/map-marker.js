/**
 * What a marker on a map that is no record of its own says (a stop, a past position, a food truck of
 * Storefront; see utils/marker-cards), read like a record so its card looks like every other.
 */
export default function buildMapMarkerDescriptors() {
    return [
        {
            key: 'map-marker',
            labelKey: 'resource.map-marker',
            icon: 'location-dot',
            modelNames: ['map-marker'],
            title: (card) => card.name,
            identifier: (card) => card.identifier,
            image: ({ number, image, icon }) => (number ? { component: 'map/marker-card/number' } : (image ?? { icon })),
            online: (card) => (typeof card.online === 'boolean' ? card.online : undefined),
            status: (card) => card.badge,
        },
    ];
}
