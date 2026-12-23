import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | order/canvas-card', function (hooks) {
    setupRenderingTest(hooks);

    test('classic layout: only the block renders, with no wrapper', async function (assert) {
        await render(hbs`<div id="host"><Order::CanvasCard @kind="table"><p class="inner">Rows</p></Order::CanvasCard></div>`);

        assert.dom('[data-test-fleetops-canvas-card]').doesNotExist();
        assert.dom('#host > p.inner').hasText('Rows', 'the block is a direct child of the parent');
    });

    test('canvas layout: the block renders in a floating card', async function (assert) {
        await render(hbs`<Order::CanvasCard @enabled={{true}} @kind="board" @label="Order Board"><p class="inner">Cards</p></Order::CanvasCard>`);

        assert.dom('section.fleetops-canvas-card.fleetops-canvas-card-board[data-test-fleetops-canvas-card="board"]').hasAttribute('aria-label', 'Order Board');
        assert.dom('.fleetops-canvas-card > p.inner').hasText('Cards');
    });

    test('canvas layout without a kind', async function (assert) {
        await render(hbs`<Order::CanvasCard @enabled={{true}}>x</Order::CanvasCard>`);
        assert.dom('.fleetops-canvas-card-default[data-test-fleetops-canvas-card="default"]').exists();
    });
});
