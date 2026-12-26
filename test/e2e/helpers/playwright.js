const fs = require( 'fs' );
const path = require( 'path' );
const base = require( '@playwright/test' );
const { createCoverageMap } = require( 'istanbul-lib-coverage' );

const DIRECTORY = path.resolve( __dirname, '../../../coverage/e2e/js' );

/**
 * Records the GatherPress JavaScript that runs in a browser context's pages.
 *
 * A page reports what it ran as it goes away, and any page still open is asked before it closes.
 *
 * @since TBD
 *
 * @param {Object} context The browser context.
 * @param {Object} map     The coverage map to add to.
 *
 * @return {Promise<void>}
 */
async function record( context, map ) {
	const add = ( json ) => json && map.merge( JSON.parse( json ) );
	const ask = ( page ) =>
		Promise.all(
			page.frames().map( ( frame ) =>
				frame
					.evaluate( () => JSON.stringify( window.__coverage__ ) )
					// The frame went away, so it has already reported.
					.then( add, () => {} ),
			),
		);

	await context.exposeBinding( 'gatherpressCoverage', ( source, json ) => add( json ) );
	await context.addInitScript( () => {
		window.addEventListener( 'pagehide', () => {
			if ( window.__coverage__ ) {
				window.gatherpressCoverage( JSON.stringify( window.__coverage__ ) );
			}
		} );
	} );

	const closeContext = context.close.bind( context );

	context.close = async ( options ) => {
		await Promise.all( context.pages().map( ask ) );
		await closeContext( options );
	};

	context.on( 'page', ( page ) => {
		const closePage = page.close.bind( page );

		page.close = async ( options ) => {
			await ask( page );
			await closePage( options );
		};
	} );
}

/**
 * Playwright's `test`, which also records the JavaScript each test runs when `E2E_COVERAGE` is set.
 *
 * Every spec uses this one, so the E2E coverage report counts it.
 *
 * @since TBD
 */
const test = process.env.E2E_COVERAGE
	? base.test.extend( {
		browser: [
			async ( { browser }, use ) => {
				const map = createCoverageMap();
				const newContext = browser.newContext.bind( browser );

				browser.newContext = async ( options ) => {
					const context = await newContext( options );
					await record( context, map );
					return context;
				};

				await use( browser );

				browser.newContext = newContext;
				fs.mkdirSync( DIRECTORY, { recursive: true } );
				fs.writeFileSync( path.join( DIRECTORY, `${ process.pid }-${ Date.now() }.json` ), JSON.stringify( map ) );
			},
			{ scope: 'worker' },
		],
	} )
	: base.test;

module.exports = { test, expect: base.expect };
