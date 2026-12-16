import { module, test } from 'qunit';
import loadJointJs, { resetJointJsLoaderForTesting } from '@fleetbase/fleetops-engine/utils/load-jointjs';

const JOINT_SRC = '/engines-dist/joint.min.js';
const LAYOUT_SRC = '/engines-dist/DirectedGraph.min.js';

module('Unit | Utility | load-jointjs', function (hooks) {
    hooks.beforeEach(function () {
        this.originalJoint = window.joint;
        this.originalAppendChild = document.body.appendChild;
        this.appended = [];
        // Keep the scripts out of the page: the test fires their load / error events itself.
        document.body.appendChild = (element) => {
            if (element?.tagName === 'SCRIPT') {
                this.appended.push(element);
                return element;
            }
            return this.originalAppendChild.call(document.body, element);
        };
        delete window.joint;
        resetJointJsLoaderForTesting();
    });

    hooks.afterEach(function () {
        document.body.appendChild = this.originalAppendChild;
        if (this.originalJoint === undefined) {
            delete window.joint;
        } else {
            window.joint = this.originalJoint;
        }
        resetJointJsLoaderForTesting();
    });

    const srcs = (scripts) => scripts.map((script) => script.getAttribute('src'));

    test('it resolves with the joint global at once when JointJS is already loaded', async function (assert) {
        const joint = { dia: {} };
        window.joint = joint;

        assert.strictEqual(await loadJointJs(), joint);
        assert.deepEqual(this.appended, [], 'no script is added');
    });

    test('it loads JointJS, then its directed-graph layout, once for every caller', async function (assert) {
        const first = loadJointJs();
        const second = loadJointJs();
        assert.strictEqual(first, second, 'callers share the one load');

        await Promise.resolve();
        assert.deepEqual(srcs(this.appended), [JOINT_SRC], 'the layout waits for JointJS');

        const joint = { dia: {} };
        window.joint = joint;
        this.appended[0].dispatchEvent(new Event('load'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.deepEqual(srcs(this.appended), [JOINT_SRC, LAYOUT_SRC]);

        this.appended[1].dispatchEvent(new Event('load'));
        assert.strictEqual(await first, joint);

        assert.strictEqual(await loadJointJs(), joint, 'a later graph resolves without loading again');
        assert.strictEqual(this.appended.length, 2);
    });

    test('a failed load rejects and the next graph tries again', async function (assert) {
        const failing = loadJointJs();
        await Promise.resolve();
        this.appended[0].dispatchEvent(new Event('error'));

        await assert.rejects(failing, /Failed to load \/engines-dist\/joint\.min\.js/);
        assert.strictEqual(this.appended.length, 1, 'the layout is not loaded after JointJS fails');

        const retry = loadJointJs();
        assert.notStrictEqual(retry, failing, 'a new load starts');
        await Promise.resolve();
        assert.deepEqual(srcs(this.appended), [JOINT_SRC, JOINT_SRC]);

        window.joint = { dia: {} };
        this.appended[1].dispatchEvent(new Event('load'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        this.appended[2].dispatchEvent(new Event('load'));
        assert.strictEqual(await retry, window.joint);
    });
});
