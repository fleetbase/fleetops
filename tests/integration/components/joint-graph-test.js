import { module, test } from 'qunit';
import { setupRenderingTest } from 'dummy/tests/helpers';
import { render, waitUntil } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | joint-graph', function (hooks) {
    setupRenderingTest(hooks);

    test('it renders', async function (assert) {
        // Set any properties with this.set('myProperty', 'value');
        // Handle any actions with this.set('myAction', function(val) { ... });

        await render(hbs`<JointGraph />`);

        assert.dom().hasText('');

        // Template block usage:
        await render(hbs`
      <JointGraph>
        template block text
      </JointGraph>
    `);

        assert.dom().hasText('template block text');
    });

    test('the graph is set up once JointJS has loaded, and handed to @onSetup', async function (assert) {
        const original = window.joint;
        class Graph {
            constructor(attributes, options) {
                this.options = options;
            }
        }
        class Paper {
            constructor(options) {
                this.options = options;
            }
        }
        window.joint = { shapes: { standard: {} }, dia: { Graph, Paper } };

        try {
            this.onSetup = ({ paper, graph, el }) => (this.setUp = { paper, graph, el });
            await render(hbs`<JointGraph @fullSize={{false}} @panning={{false}} @responsive={{false}} @width={{300}} @height={{200}} @onSetup={{this.onSetup}} />`);
            await waitUntil(() => this.setUp);

            const { paper, graph, el } = this.setUp;
            assert.true(graph instanceof Graph);
            assert.true(paper instanceof Paper);
            assert.strictEqual(el, document.querySelector('.joint-js-paper'), 'drawn into the component element');
            assert.strictEqual(paper.options.model, graph);
            assert.strictEqual(paper.options.width, 300);
            assert.strictEqual(paper.options.height, 200);
            assert.strictEqual(paper.options.cellViewNamespace, window.joint.shapes);
        } finally {
            if (original === undefined) {
                delete window.joint;
            } else {
                window.joint = original;
            }
        }
    });
});
