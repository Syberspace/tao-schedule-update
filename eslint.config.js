const js = require( '@eslint/js' );
const wordpress = require( '@wordpress/eslint-plugin' );
const globals = require( 'globals' );
const { defineConfig } = require( 'eslint/config' );

module.exports = defineConfig(
	js.configs.recommended,
	{
		files: [ 'js/*.js' ],
		extends: wordpress.configs.recommended,
		languageOptions: {
			sourceType: 'script',
			globals: { ...globals.browser, jQuery: 'readonly', TAOScheduleUpdate: 'readonly' },
		},
		rules: { curly: 'error', 'guard-for-in': 'error', 'no-new': 'error' },
	},
	{
		files: [ 'eslint.config.js', 'tests/ci/*.mjs' ],
		languageOptions: { globals: { ...globals.node, window: 'readonly', wp: 'readonly' } },
	}
);
