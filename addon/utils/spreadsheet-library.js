import LazyLibrary, { importModules } from '@fleetbase/ember-ui/utils/lazy-library';

/** SheetJS (xlsx), downloaded when the first Excel file is read. */
export default new LazyLibrary('The spreadsheet reader', async () => {
    const [xlsx] = await importModules({ xlsx: () => import('xlsx') });
    return xlsx;
});
