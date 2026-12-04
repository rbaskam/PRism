import prettier from 'eslint-config-prettier';
import vue from 'eslint-plugin-vue';

import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';

export default defineConfigWithVueTs(
    vue.configs['flat/essential'],
    vueTsConfigs.recommended,
    {
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'nativephp', 'storage', 'tailwind.config.js', 'resources/js/components/ui/*'],
    },
    {
        rules: {
            'vue/multi-word-component-names': 'off',
            '@typescript-eslint/no-explicit-any': 'off',
            'no-restricted-syntax': [
                'error',
                {
                    // The second argument must be written out, with a list of at least one prop under `only`.
                    selector:
                        "CallExpression[callee.name='usePoll']:not(:has(> ObjectExpression.arguments:nth-child(2):has(> Property[key.name='only']:has(> ArrayExpression.value[elements.length>0]))))",
                    message:
                        'Name the props a poll reloads with `only`. A poll that reloads the whole page counts as the user being active, so the app would never lock itself while that page is open.',
                },
                {
                    selector: "CallExpression[callee.object.name='router'][callee.property.name='poll']",
                    message:
                        'Use usePoll() with `only`, which this rule can check: a poll that reloads the whole page keeps the app from locking itself.',
                },
            ],
        },
    },
    prettier,
);
