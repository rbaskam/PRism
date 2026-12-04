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
                    selector: "CallExpression[callee.name='usePoll']:not(:has(Property[key.name='only']))",
                    message:
                        'Name the props a poll reloads with `only`. A poll that reloads the whole page counts as the user being active, so the app would never lock itself while that page is open.',
                },
            ],
        },
    },
    prettier,
);
