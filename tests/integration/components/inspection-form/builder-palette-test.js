import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, click, findAll } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { PALETTE } from '@fleetbase/fleetops-engine/components/inspection-form/builder';
import { INSPECTION_FIELD_TYPES } from '@fleetbase/fleetops-engine/utils/inspection-field-types';

module('Integration | Component | inspection-form/builder (palette, H4)', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.opened = [];
        const opened = this.opened;
        this.owner.register(
            'service:resource-context-panel',
            class extends Service {
                open(definition) {
                    opened.push(definition);
                }
                close() {}
            }
        );
        this.groups = [];
        this.onChange = (groups) => this.set('groups', groups);
    });

    test('the palette offers every field type, once', function (assert) {
        const types = PALETTE.flatMap((section) => section.types);
        assert.deepEqual([...types].sort(), [...INSPECTION_FIELD_TYPES].sort());
    });

    test('it shows on the canvas only', async function (assert) {
        await render(hbs`<InspectionForm::Builder @resource={{hash}} @groups={{this.groups}} @onChange={{this.onChange}} @isCanvas={{false}} />`);
        assert.dom('[data-test-inspection-palette]').doesNotExist();

        await render(hbs`<InspectionForm::Builder @resource={{hash}} @groups={{this.groups}} @onChange={{this.onChange}} @isCanvas={{true}} />`);
        assert.dom('[data-test-inspection-palette]').exists();
        assert.strictEqual(findAll('[data-test-inspection-palette-item]').length, INSPECTION_FIELD_TYPES.length + 1, 'each type, and a new group');
    });

    test('a type adds a field to the last group, making one when there is none, and opens its editor', async function (assert) {
        await render(hbs`<InspectionForm::Builder @resource={{hash}} @groups={{this.groups}} @onChange={{this.onChange}} @isCanvas={{true}} />`);

        await click('[data-test-inspection-palette-item="signature"]');
        assert.strictEqual(this.groups.length, 1, 'a group to hold it');
        assert.strictEqual(this.opened.length, 1);
        assert.strictEqual(this.opened[0].content, 'inspection-field/form');
        assert.strictEqual(this.opened[0].state.field.type, 'signature');
        assert.strictEqual(this.opened[0].state.field.label, 'Signature');

        await this.opened[0].saveTask.perform(null, {});
        assert.strictEqual(this.groups[0].fields.length, 1, 'saving the editor adds it');

        await click('[data-test-inspection-palette-item="group"]');
        await click('[data-test-inspection-palette-item="number"]');
        assert.strictEqual(this.groups.length, 2);
        assert.strictEqual(this.opened[1].state.field.type, 'number', 'into the new, last group');
    });
});
