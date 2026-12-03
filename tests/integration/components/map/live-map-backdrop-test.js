import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { BackdropTarget } from '@fleetbase/fleetops-engine/utils/canvas-shell';

module('Integration | Component | map/live-map-backdrop', function (hooks) {
    setupRenderingTest(hooks);

    test('it hands its element to the backdrop target and takes it back when removed', async function (assert) {
        this.target = new BackdropTarget();
        this.show = true;

        await render(hbs`{{#if this.show}}<Map::LiveMapBackdrop @target={{this.target}} />{{/if}}`);

        const element = this.element.querySelector('[data-test-fleetops-live-map-backdrop]');
        assert.ok(element, 'renders the target element');
        assert.strictEqual(this.target.element, element, 'publishes it after render');

        this.set('show', false);
        await settled();
        assert.strictEqual(this.target.element, null, 'clears it when destroyed');
    });

    test('it uses the shared holder by default', async function (assert) {
        const { liveMapBackdropTarget } = await import('@fleetbase/fleetops-engine/utils/canvas-shell');
        this.show = true;

        await render(hbs`{{#if this.show}}<Map::LiveMapBackdrop />{{/if}}`);
        assert.strictEqual(liveMapBackdropTarget.element, this.element.querySelector('.fleetops-live-map-backdrop'));

        this.set('show', false);
        await settled();
        assert.strictEqual(liveMapBackdropTarget.element, null);
    });
});
