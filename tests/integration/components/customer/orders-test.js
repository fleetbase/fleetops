import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | customer/orders', function (hooks) {
    setupRenderingTest(hooks);

    test('it renders the orders panel with nothing selected', async function (assert) {
        await render(hbs`<Customer::Orders />`);

        assert.dom().includesText('Orders');
        assert.dom().includesText('Select an Order to view Details');
    });
});
