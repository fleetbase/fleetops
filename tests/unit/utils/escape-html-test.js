import { module, test } from 'qunit';
import escapeHtml from '@fleetbase/fleetops-engine/utils/escape-html';

module('Unit | Utility | escape-html', function () {
    test('it turns markup into text', function (assert) {
        assert.strictEqual(escapeHtml(`<b title="a" data-x='b'>Q&A</b>`), '&lt;b title=&quot;a&quot; data-x=&#39;b&#39;&gt;Q&amp;A&lt;/b&gt;');
    });

    test('numbers become text and nothing becomes an empty string', function (assert) {
        assert.strictEqual(escapeHtml(42), '42');
        assert.strictEqual(escapeHtml(null), '');
        assert.strictEqual(escapeHtml(undefined), '');
    });
});
