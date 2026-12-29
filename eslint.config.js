/**
 * ESLint flat config.
 *
 * `wp-scripts lint-js` only reads flat config, and falls back to the config
 * bundled with @wordpress/scripts when a project has none. That default turns
 * on Prettier, which formats against WordPress's own spacing, so the rules
 * this project has always linted with are spelled out here instead.
 *
 * The plugin is resolved through @wordpress/scripts rather than declared
 * again, so the linter and its rules always come from one place.
 */

/**
 * External dependencies
 */
const path = require( 'path' );

const scriptsDir = path.dirname(
	require.resolve( '@wordpress/scripts/package.json' ),
);
const requireFromScripts = ( name ) =>
	require( require.resolve( name, { paths: [ scriptsDir ] } ) );

const wpPlugin = requireFromScripts( '@wordpress/eslint-plugin' );
const globals = requireFromScripts( 'globals' );

// Without an initial value, reduce() throws on an empty array and starts from the first item's type.
// A spread may supply no argument at all, so it doesn't count as one.
const reduceInitialValue = {
	selector: [
		'CallExpression',
		":matches([callee.computed=false][callee.property.name=/^reduce(Right)?$/], [callee.property.type='Literal'][callee.property.value=/^reduce(Right)?$/])",
		":matches([arguments.length<2], [arguments.0.type='SpreadElement'], [arguments.1.type='SpreadElement'])",
	].join( '' ),
	message: 'Pass reduce() an initial value.',
};

module.exports = [
	{
		ignores: [
			// Dot directories were outside ESLint's reach under eslintrc, and
			// the CI helper scripts in here are Node, not plugin source.
			'.github/**',
			'build/**',
			'coverage/**',
			'node_modules/**',
			'playwright-report/**',
			'test-results/**',
			'vendor/**',
		],
	},
	...wpPlugin.configs[ 'recommended-with-formatting' ],
	{
		languageOptions: {
			globals: {
				...globals.browser,
			},
		},
		settings: {
			// A script module WordPress resolves in the browser, from `src/config/index.js`.
			'import/core-modules': [ '@gatherpress/config' ],
		},
		rules: {
			'@wordpress/i18n-text-domain': [
				'error',
				{ allowedTextDomain: 'gatherpress' },
			],
			'jsdoc/no-undefined-types': [
				'error',
				{ definedTypes: [ 'JSX', 'Component' ] },
			],
			'no-restricted-syntax': [ 'error', reduceInitialValue ],
			yoda: [ 'error', 'always', { exceptRange: true } ],
		},
	},
	{
		files: [ 'test/e2e/**/*.spec.js' ],
		rules: {
			'no-restricted-syntax': [
				'error',
				reduceInitialValue,
				{
					selector:
						"CallExpression[callee.name='require'][arguments.0.value='@playwright/test']",
					message:
						'Require test and expect from ../helpers/playwright, so the E2E coverage report counts the spec.',
				},
			],
		},
	},
	{
		// View scripts run on the front end, where markup set as a string
		// runs whatever it carries. Build elements instead, and pass HTML
		// from GatherPress's own endpoints through buildTrustedHtml().
		files: [ 'src/**/view.js' ],
		rules: {
			'no-restricted-syntax': [
				'error',
				reduceInitialValue,
				{
					selector:
						'AssignmentExpression[left.property.name=/^(innerHTML|outerHTML)$/]',
					message:
						'Build elements instead of setting innerHTML or outerHTML. For trusted HTML from a GatherPress endpoint, use buildTrustedHtml() from src/helpers/globals.js.',
				},
				{
					selector:
						'CallExpression[callee.property.name=/^(insertAdjacentHTML|createContextualFragment)$/]',
					message:
						'Build elements instead of inserting an HTML string. For trusted HTML from a GatherPress endpoint, use buildTrustedHtml() from src/helpers/globals.js.',
				},
				{
					selector:
						"CallExpression[callee.object.name='document'][callee.property.name=/^write(ln)?$/]",
					message: 'Build elements instead of calling document.write().',
				},
			],
		},
	},
];
