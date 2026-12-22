import buildAssetDescriptors from './assets';
import buildPeopleDescriptors from './people';
import buildConnectivityDescriptors from './connectivity';
import buildMaintenanceDescriptors from './maintenance';
import buildOperationsDescriptors from './operations';
import buildFuelDescriptors from './fuel';
import buildSubRecordDescriptors from './sub-records';
import buildMapMarkerDescriptors from './map-marker';
import buildPolymorphicDescriptors from './polymorphic';

/**
 * Every FleetOps resource descriptor. Model names that are only polymorphic
 * subtypes of another model (attachable-vehicle, facilitator-driver,
 * customer-contact, …) are aliases on the concrete descriptor rather than
 * descriptors of their own.
 */
/** The tag every sample record shows beside its name (server/src/Support/SampleData.php). */
export const SAMPLE_BADGE = { key: 'sample', label: 'Sample', class: 'fb-sample-badge' };

export function isSampleRecord(record) {
    const meta = record?.meta ?? (typeof record?.get === 'function' ? record.get('meta') : null);
    return meta?.sample === true;
}

/** A descriptor's badges, with Sample first on sample records. */
export function withSampleBadge(badges) {
    return (record, ...rest) => {
        let list = typeof badges === 'function' ? badges(record, ...rest) : badges;
        list = Array.isArray(list) ? list : [];
        return isSampleRecord(record) ? [SAMPLE_BADGE, ...list] : list;
    };
}

export function buildFleetOpsResourceDescriptors(owner) {
    return [
        ...buildAssetDescriptors(owner),
        ...buildPeopleDescriptors(owner),
        ...buildConnectivityDescriptors(owner),
        ...buildMaintenanceDescriptors(owner),
        ...buildOperationsDescriptors(owner),
        ...buildFuelDescriptors(owner),
        ...buildSubRecordDescriptors(owner),
        ...buildMapMarkerDescriptors(),
        ...buildPolymorphicDescriptors(owner),
    ].map((descriptor) => ({
        ...descriptor,
        badges: withSampleBadge(descriptor.badges),
        components: {
            identity: `cell/${descriptor.key}-identity`,
            ...(descriptor.components ?? {}),
        },
    }));
}

export default buildFleetOpsResourceDescriptors;
