import { module, test } from 'qunit';
import spreadsheetLibrary from '@fleetbase/fleetops-engine/utils/spreadsheet-library';
import OrchestratorImport from '@fleetbase/fleetops-engine/components/modals/orchestrator-import';

/** The import component's own reading of a file, without the component around it. */
function reader() {
    return Object.assign(Object.create(null), {
        intl: { t: (key) => key },
        _readFileAsArrayBuffer: (file) => file.arrayBuffer(),
        _readSheet: OrchestratorImport.prototype._readSheet,
        _parseXlsx: OrchestratorImport.prototype._parseXlsx,
    });
}

module('Unit | Utility | spreadsheet-library', function () {
    test('an Excel file is read with the library, downloaded on use', async function (assert) {
        const XLSX = await spreadsheetLibrary.load();
        const workbook = XLSX.utils.book_new();
        const sheet = XLSX.utils.aoa_to_sheet([
            ['Reference *', 'City'],
            ['A-1', 'Singapore'],
        ]);
        XLSX.utils.book_append_sheet(workbook, sheet, 'Orders');
        const file = new File([XLSX.write(workbook, { type: 'array', bookType: 'xlsx' })], 'orders.xlsx');

        const { columns, rows } = await reader()._parseXlsx(file);

        assert.deepEqual(columns, ['Reference', 'City']);
        assert.deepEqual(rows, [{ Reference: 'A-1', City: 'Singapore' }]);
    });

    test('a reader that cannot be downloaded is said', async function (assert) {
        const load = spreadsheetLibrary.load;
        spreadsheetLibrary.load = () => Promise.resolve(null);
        try {
            await assert.rejects(reader()._parseXlsx(new File([], 'orders.xlsx')), /spreadsheet-reader-unavailable/);
        } finally {
            spreadsheetLibrary.load = load;
        }
    });
});
