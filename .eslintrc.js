'use strict';

module.exports = {
    root: true,
    parser: '@babel/eslint-parser',
    parserOptions: {
        ecmaVersion: 'latest',
        sourceType: 'module',
        requireConfigFile: false,
        babelOptions: {
            plugins: [['@babel/plugin-proposal-decorators', { decoratorsBeforeExport: true }]],
        },
    },
    plugins: ['ember'],
    extends: ['eslint:recommended', 'plugin:ember/recommended', 'plugin:prettier/recommended'],
    env: {
        browser: true,
    },
    globals: {
        socketClusterClient: 'readonly',
        L: 'readonly',
    },
    rules: {
        'ember/no-array-prototype-extensions': 'off',
        'ember/no-computed-properties-in-native-classes': 'off',
        'ember/no-controller-access-in-routes': 'off',
        'ember/no-empty-glimmer-component-classes': 'off',
        'ember/no-get': 'off',
        'ember/classic-decorator-no-classic-methods': 'off',
        'no-prototype-builtins': 'off',
        'n/no-unpublished-require': [
            'error',
            {
                allowModules: ['resolve'],
            },
        ],
    },
    overrides: [
        // node files
        {
            files: [
                './.eslintrc.js',
                './.prettierrc.js',
                './.stylelintrc.js',
                './.template-lintrc.js',
                './ember-cli-build.js',
                './index.js',
                './testem.js',
                './blueprints/*/index.js',
                './config/**/*.js',
                './tests/dummy/config/**/*.js',
            ],
            parserOptions: {
                sourceType: 'script',
            },
            env: {
                browser: false,
                node: true,
            },
            extends: ['plugin:n/recommended'],
        },
        // The console's extensions generator copies addon/extension.js verbatim into the host
        // app, where engine modules do not exist yet. A relative or engine import there breaks
        // console boot ("Failed to create an instance of 'service:universe/extension-manager'").
        {
            files: ['./addon/extension.js'],
            rules: {
                'no-restricted-imports': [
                    'error',
                    {
                        patterns: [
                            {
                                group: ['./*', '../*', '@fleetbase/fleetops-engine', '@fleetbase/fleetops-engine/*'],
                                message: 'extension.js is copied into the host app: import only host-available modules such as @fleetbase/ember-core/*.',
                            },
                        ],
                    },
                ],
            },
        },
    ],
};
