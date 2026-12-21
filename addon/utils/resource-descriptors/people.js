import { sharedDescriptors } from './shared';

/**
 * Drivers, vendors, contacts, customers and fleets.
 */
export default function buildPeopleDescriptors(owner) {
    return [...sharedDescriptors(owner, ['driver', 'vendor', 'contact', 'customer', 'fleet'])];
}
