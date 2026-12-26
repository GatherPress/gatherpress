/**
 * Reports the JavaScript lines the E2E tests ran, and sums it up with the PHP lines from `report.php`.
 *
 * Writes a browsable report to `coverage/e2e/html-js` and the summary to `coverage/e2e/summary.md`.
 */

/**
 * External dependencies
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { createCoverageMap } = require( 'istanbul-lib-coverage' );
const { createInstrumenter } = require( 'istanbul-lib-instrument' );
const { createContext } = require( 'istanbul-lib-report' );
const reports = require( 'istanbul-reports' );

const ROOT = path.resolve( __dirname, '../../..' );
const OUTPUT = path.join( ROOT, 'coverage/e2e' );

/**
 * How many files the summary lists as missing the most lines.
 *
 * @since TBD
 *
 * @type {number}
 */
const MOST_MISSED = 30;

/**
 * Every JavaScript file in `src/`, with the lines the tests ran.
 *
 * @since TBD
 *
 * @return {Object} The coverage map.
 */
function javascriptMap() {
	const recorded = path.join( OUTPUT, 'js' );
	const runs = fs.existsSync( recorded ) ? fs.readdirSync( recorded ) : [];

	if ( ! runs.length ) {
		throw new Error( 'No page recorded any coverage. Build with E2E_COVERAGE=1 first.' );
	}

	const map = createCoverageMap();
	const instrumenter = createInstrumenter( { esModules: true, parserPlugins: [ 'jsx' ] } );

	// Every line that can run counts as missed until a page ran it.
	fs.readdirSync( path.join( ROOT, 'src' ), { recursive: true } )
		.filter( ( file ) => file.endsWith( '.js' ) )
		.forEach( ( file ) => {
			const full = path.join( ROOT, 'src', file );

			instrumenter.instrumentSync( fs.readFileSync( full, 'utf8' ), full );
			map.addFileCoverage( instrumenter.lastFileCoverage() );
		} );

	runs.forEach( ( run ) =>
		map.merge( JSON.parse( fs.readFileSync( path.join( recorded, run ), 'utf8' ) ) ),
	);

	return map;
}

/**
 * The lines of each JavaScript file, and how many ran.
 *
 * Loading a file runs its top level, so a file is in use only once one of its functions runs.
 *
 * @since TBD
 *
 * @param {Object} map The coverage map.
 *
 * @return {Object} Each file's `lines`, `ran` and `used`, by path.
 */
function javascriptFiles( map ) {
	return Object.fromEntries(
		map
			.files()
			.map( ( file ) => {
				const { lines, functions } = map.fileCoverageFor( file ).toSummary().data;

				return [
					path.relative( ROOT, file ),
					{
						lines: lines.total,
						ran: lines.covered,
						used: 0 < ( functions.total ? functions.covered : lines.covered ),
					},
				];
			} )
			.filter( ( [ , file ] ) => file.lines ),
	);
}

/**
 * A row of the summary's totals.
 *
 * @since TBD
 *
 * @param {string} name  What the files are written in.
 * @param {Object} files The files, by path.
 *
 * @return {string} The row.
 */
function totalRow( name, files ) {
	const all = Object.values( files );
	const lines = all.reduce( ( sum, file ) => sum + file.lines, 0 );
	const ran = all.reduce( ( sum, file ) => sum + file.ran, 0 );
	const unused = all.filter( ( file ) => ! file.used ).length;

	return `| ${ name } | ${ ( ( 100 * ran ) / lines ).toFixed( 1 ) }% | ${ ran } of ${ lines } | ${ unused } of ${ all.length } |`;
}

/**
 * The summary, as Markdown.
 *
 * @since TBD
 *
 * @param {Object} php        The PHP files, by path.
 * @param {Object} javascript The JavaScript files, by path.
 *
 * @return {string} The summary.
 */
function summary( php, javascript ) {
	const files = Object.entries( { ...php, ...javascript } );
	const missed = ( [ , file ] ) => file.lines - file.ran;
	const byMissed = ( a, b ) => missed( b ) - missed( a );
	const unused = files.filter( ( [ , file ] ) => ! file.used ).sort( byMissed );
	const partly = files.filter( ( [ , file ] ) => file.used ).sort( byMissed ).slice( 0, MOST_MISSED );

	return [
		'# What the E2E tests run',
		'',
		"A line that ran isn't always checked by a test, but a line that didn't run never is.",
		'',
		'| | Lines run | Lines | Files no test uses |',
		'|---|---|---|---|',
		totalRow( 'PHP', php ),
		totalRow( 'JavaScript', javascript ),
		'',
		`## The ${ partly.length } files in use that miss the most lines`,
		'',
		'| File | Lines missed | Lines run |',
		'|---|---|---|',
		...partly.map(
			( [ name, file ] ) =>
				`| \`${ name }\` | ${ missed( [ name, file ] ) } | ${ Math.floor( ( 100 * file.ran ) / file.lines ) }% |`,
		),
		'',
		`## The ${ unused.length } files no test uses`,
		'',
		'| File | Lines |',
		'|---|---|',
		...unused.map( ( [ name, file ] ) => `| \`${ name }\` | ${ file.lines } |` ),
		'',
	].join( '\n' );
}

const map = javascriptMap();
const php = JSON.parse( fs.readFileSync( path.join( OUTPUT, 'php.json' ), 'utf8' ) );

reports.create( 'html' ).execute( createContext( { dir: path.join( OUTPUT, 'html-js' ), coverageMap: map } ) );
fs.writeFileSync( path.join( OUTPUT, 'summary.md' ), summary( php, javascriptFiles( map ) ) );
