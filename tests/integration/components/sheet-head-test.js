import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Component from '@glimmer/component';
import { setComponentTemplate } from '@ember/component';
import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';

class ContextBarStub {
    @tracked _crumbs = null;
    @tracked defaultCrumbs = [];
    get crumbs() {
        return this._crumbs ?? this.defaultCrumbs;
    }
    get hasCustomCrumbs() {
        return this._crumbs !== null;
    }
    setCrumbs(crumbs) {
        this._crumbs = crumbs ? crumbs.map((crumb) => ({ ...crumb })) : null;
    }
}

module('Integration | Component | sheet-head', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register(
            'component:layout/resource/panel/header-actions',
            setComponentTemplate(hbs`<div data-test-header-actions data-buttons={{@actionButtons.length}}>{{yield}}</div>`, class extends Component {})
        );
    });

    test('tile, title, meta, pills and the header actions with the yielded block', async function (assert) {
        this.pills = [
            { key: 'status', label: 'In Maintenance', tone: 'warn' },
            { key: 'type', label: 'Leased' },
        ];
        this.header = { actionButtons: [{}, {}] };
        await render(hbs`<SheetHead class="extra" @icon="trailer" @title="TR-9" @meta="ABC-123 · Flatbed" @pills={{this.pills}} @header={{this.header}}>more</SheetHead>`);

        assert.dom('[data-test-sheet-head]').hasClass('fleetops-sheet-head').hasClass('extra');
        assert.dom('[data-test-sheet-tile] svg').exists('the icon fills the tile without a photo');
        assert.dom('[data-test-sheet-title]').hasText('TR-9');
        assert.dom('[data-test-sheet-meta]').hasText('ABC-123 · Flatbed');
        assert.dom('[data-test-sheet-pill="status"]').hasText('In Maintenance').hasClass('is-warn');
        assert.dom('[data-test-sheet-pill="type"]').hasClass('is-neutral', 'a pill without a tone is neutral');
        assert.dom('[data-test-header-actions]').hasText('more').hasAttribute('data-buttons', '2');
    });

    test('a photo replaces the icon; no meta and no pills render nothing for them', async function (assert) {
        this.none = [];
        await render(hbs`<SheetHead @photoUrl="https://example.test/p.png" @title="Amara Chen" @pills={{this.none}} />`);

        assert.dom('[data-test-sheet-tile] img').hasAttribute('src', 'https://example.test/p.png');
        assert.dom('[data-test-sheet-tile] svg').doesNotExist();
        assert.dom('[data-test-sheet-meta]').doesNotExist();
        assert.dom('.fleetops-sheet-pills').doesNotExist();
    });

    module('naming the record in the context bar', function (hooks) {
        hooks.beforeEach(function () {
            this.contextBar = new ContextBarStub();
            const contextBar = this.contextBar;
            this.owner.register(
                'service:canvas-shell',
                class extends Service {
                    contextBar = contextBar;
                }
            );
        });

        test('the default "Details" crumb takes the title, follows it, and is handed back on close', async function (assert) {
            this.contextBar.defaultCrumbs = [
                { label: 'Fleet-Ops', route: 'console.fleet-ops' },
                { label: 'Drivers', route: 'console.fleet-ops.management.drivers.index' },
                { label: 'Details', route: 'console.fleet-ops.management.drivers.index.details', models: ['d1'] },
            ];
            this.title = 'Amara Chen';
            this.show = true;
            await render(hbs`{{#if this.show}}<SheetHead @title={{this.title}} />{{/if}}`);

            assert.deepEqual(
                this.contextBar.crumbs.map((crumb) => crumb.label),
                ['Fleet-Ops', 'Drivers', 'Amara Chen']
            );
            assert.deepEqual(this.contextBar.crumbs[2].models, ['d1'], 'the crumb keeps its route and models');

            this.set('title', 'Ben Ong');
            await settled();
            assert.strictEqual(this.contextBar.crumbs[2].label, 'Ben Ong', 'a new record renames it');

            this.set('show', false);
            await settled();
            assert.false(this.contextBar.hasCustomCrumbs, 'closing goes back to the defaults');
        });

        test("a page's own crumbs, a non-details page or no title are left alone", async function (assert) {
            this.contextBar.defaultCrumbs = [{ label: 'Details', route: 'console.fleet-ops.x.details' }];
            this.contextBar.setCrumbs([{ label: 'Orders' }, { label: 'FLE1' }]);
            const own = this.contextBar.crumbs;
            await render(hbs`<SheetHead @title="FLE1 header" />`);
            assert.strictEqual(this.contextBar.crumbs, own, 'custom crumbs win');

            this.contextBar.setCrumbs(null);
            this.contextBar.defaultCrumbs = [{ label: 'Settings', route: 'console.fleet-ops.settings' }];
            await render(hbs`<SheetHead @title="Something" />`);
            assert.false(this.contextBar.hasCustomCrumbs, 'not a details route');

            this.contextBar.defaultCrumbs = [{ label: 'Details', route: 'console.fleet-ops.x.details' }];
            await render(hbs`<SheetHead />`);
            assert.false(this.contextBar.hasCustomCrumbs, 'no title');
        });
    });
});
