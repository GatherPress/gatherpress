/**
 * Tests for the coverage PR comment script.
 *
 * The workflow calls the default export, so most tests go through it and read
 * the body it posts.
 */

/**
 * External dependencies
 */
import fs from 'fs';
import os from 'os';
import path from 'path';
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import createCoverageComment from '../../../../../../.github/scripts/pr-coverage-comment';

const { readArtifactFile, readCoverageArtifact } = createCoverageComment;

// GitHub refuses a comment body longer than this.
const GITHUB_COMMENT_LIMIT = 65536;

/**
 * Build a GitHub client that records the comment it is asked to create.
 *
 * @since 0.37.3
 *
 * @param {Array} existing Comments already on the PR.
 *
 * @return {Object} Mock client.
 */
function makeGithub( existing = [] ) {
	return {
		// Like Octokit's paginate: call the method and return every item.
		paginate: jest.fn( async ( method, params ) => ( await method( params ) ).data ),
		rest: {
			issues: {
				listComments: jest.fn().mockResolvedValue( { data: existing } ),
				createComment: jest.fn().mockResolvedValue( {} ),
				updateComment: jest.fn().mockResolvedValue( {} ),
			},
		},
	};
}

const context = { repo: { owner: 'GatherPress', repo: 'gatherpress' }, payload: {} };

/**
 * Run the default export and return the posted body.
 *
 * @since 0.37.3
 *
 * @param {string} phpOutput PHP report.
 * @param {string} jsOutput  JavaScript report.
 * @param {string} phpStatus PHP status.
 * @param {string} jsStatus  JavaScript status.
 *
 * @return {Promise<string>} The comment body.
 */
async function postedBody( phpOutput, jsOutput, phpStatus, jsStatus ) {
	const github = makeGithub();
	await createCoverageComment( github, context, phpOutput, jsOutput, phpStatus, jsStatus, 5 );
	return github.rest.issues.createComment.mock.calls[ 0 ][ 0 ].body;
}

/**
 * Find the code block that holds a report, and return its fence and content.
 *
 * Walks the body the way CommonMark does: a fence opens with a run of three or
 * more backticks, and only a line of at least as many backticks closes it.
 *
 * @since 0.37.3
 *
 * @param {string} body Comment body.
 *
 * @return {Array<{fence: string, content: string}>} Each code block.
 */
function codeBlocks( body ) {
	const lines = body.split( '\n' );
	const blocks = [];
	let open = null;
	let content = [];

	for ( const line of lines ) {
		if ( null === open ) {
			const match = /^(`{3,})$/.exec( line );
			if ( match ) {
				open = match[ 1 ];
				content = [];
			}
			continue;
		}

		const close = /^(`{3,})\s*$/.exec( line );
		if ( close && close[ 1 ].length >= open.length ) {
			blocks.push( { fence: open, content: content.join( '\n' ) } );
			open = null;
			continue;
		}
		content.push( line );
	}

	return blocks;
}

describe( 'createCoverageComment', () => {
	it( 'posts on the PR number it is given', async () => {
		const github = makeGithub();

		await createCoverageComment( github, context, 'php', 'js', 'success', 'success', 5 );

		expect( github.rest.issues.listComments ).toHaveBeenCalledWith(
			expect.objectContaining( { issue_number: 5 } ),
		);
		expect( github.rest.issues.createComment ).toHaveBeenCalledWith(
			expect.objectContaining( { issue_number: 5 } ),
		);
	} );

	it( 'falls back to the pull_request payload when no number is given', async () => {
		const github = makeGithub();

		await createCoverageComment(
			github,
			{ ...context, payload: { pull_request: { number: 8 } } },
			'php',
			'js',
			'success',
			'success',
		);

		expect( github.rest.issues.createComment ).toHaveBeenCalledWith(
			expect.objectContaining( { issue_number: 8 } ),
		);
	} );

	it( 'updates the bot comment that is already there', async () => {
		const github = makeGithub( [
			{
				id: 99,
				user: { login: 'github-actions[bot]' },
				body: '### Test Coverage Report\n\nold',
			},
		] );

		await createCoverageComment( github, context, 'php', 'js', 'success', 'success', 5 );

		expect( github.rest.issues.updateComment ).toHaveBeenCalledWith(
			expect.objectContaining( { comment_id: 99 } ),
		);
		expect( github.rest.issues.createComment ).not.toHaveBeenCalled();
	} );

	it( 'keeps a report that holds ``` and ```` runs inside its code block', async () => {
		const report = [
			'line one',
			'```',
			'</details>',
			'**injected** [link](https://example.com)',
			'````',
			'last line',
		].join( '\n' );

		const body = await postedBody( report, 'js ok', 'failure', 'success' );
		const blocks = codeBlocks( body );

		expect( blocks[ 0 ].content ).toBe( report );
		expect( blocks[ 0 ].fence ).toBe( '`````' );
		expect( blocks[ 1 ].content ).toBe( 'js ok' );
		expect( blocks[ 1 ].fence ).toBe( '```' );
	} );

	it( 'caps a long report and says it was cut', async () => {
		const longReport = 'x'.repeat( 100000 );

		const body = await postedBody( longReport, longReport, 'failure', 'failure' );
		const blocks = codeBlocks( body );

		expect( body.length ).toBeLessThan( GITHUB_COMMENT_LIMIT );
		expect( blocks ).toHaveLength( 2 );
		expect( blocks[ 0 ].content.length ).toBeLessThan( longReport.length );
		expect( body ).toContain( 'of 100000 characters' );
	} );

	it( 'stays under the comment limit when a report is one long run of backticks', async () => {
		const backticks = '`'.repeat( 100000 );

		const body = await postedBody( backticks, backticks, 'failure', 'failure' );

		expect( body.length ).toBeLessThan( GITHUB_COMMENT_LIMIT );
		expect( codeBlocks( body ) ).toHaveLength( 2 );
	} );

	it( 'does not cut a character made of two UTF-16 units in half', async () => {
		// The room for a plain report is 30000 minus two fences of three
		// backticks plus their newlines: 29992. The emoji starts at 29991.
		const report = 'x'.repeat( 29991 ) + '😀' + 'y'.repeat( 100 );

		const body = await postedBody( report, 'js', 'failure', 'success' );
		const shown = codeBlocks( body )[ 0 ].content;

		expect( shown ).toBe( 'x'.repeat( 29991 ) );
		expect( body ).toContain( 'showing the first 29991 of 30093 characters' );
	} );

	it( 'does not add a truncation note to a short report', async () => {
		const body = await postedBody( 'php ok', 'js ok', 'success', 'success' );

		expect( body ).not.toContain( 'truncated' );
	} );
} );

describe( 'coverage statuses', () => {
	it.each( [
		[ 'success', 'success', '✅ **All coverage checks passed!**' ],
		[ 'failure', 'success', '❌ **Coverage checks need attention**' ],
		[ 'cancelled', 'success', '❌ **Coverage checks need attention**' ],
		[ 'skipped', 'success', '❌ **Coverage checks need attention**' ],
	] )( 'renders php=%s js=%s', async ( php, js, headline ) => {
		const body = await postedBody( 'php', 'js', php, js );

		expect( body ).toContain( headline );
	} );

	it( 'opens the details of a failed report only', async () => {
		const body = await postedBody( 'php', 'js', 'failure', 'cancelled' );

		expect( body ).toContain( '<details open>\n<summary>❌ <strong>PHP Coverage' );
		expect( body ).toContain( '<details>\n<summary>❌ <strong>JavaScript Coverage' );
	} );

	it( 'treats a status outside the allowed list as a failure', async () => {
		const body = await postedBody( 'php', 'js', 'success\npwned', 'yes' );

		expect( body ).toContain( '❌ **Coverage checks need attention**' );
		expect( body ).toContain( '<details open>\n<summary>❌ <strong>PHP Coverage' );
		expect( body ).toContain( '<details open>\n<summary>❌ <strong>JavaScript Coverage' );
		expect( body ).not.toContain( 'pwned' );
	} );
} );

describe( 'normalizeStatus', () => {
	const { normalizeStatus } = createCoverageComment;

	it.each( [ 'success', 'failure', 'cancelled', 'skipped' ] )(
		'accepts %s',
		( status ) => {
			expect( normalizeStatus( status ) ).toBe( status );
		},
	);

	it( 'ignores the newline a status file ends with', () => {
		expect( normalizeStatus( 'success\n' ) ).toBe( 'success' );
	} );

	it.each( [ [ 'neutral' ], [ 'SUCCESS' ], [ '' ], [ undefined ], [ 'success\nfailure' ] ] )(
		'turns %p into failure',
		( status ) => {
			expect( normalizeStatus( status ) ).toBe( 'failure' );
		},
	);
} );

describe( 'formatCoverageComment', () => {
	const { formatCoverageComment } = createCoverageComment;

	it( 'is exported and leaves out an empty report', () => {
		const body = formatCoverageComment( '', '  ', 'success', 'success' );

		expect( body ).not.toContain( '<details' );
		expect( body ).toContain( 'All coverage checks passed!' );
	} );
} );

describe( 'readArtifactFile', () => {
	let dir;

	beforeEach( () => {
		dir = fs.mkdtempSync( path.join( os.tmpdir(), 'coverage-artifact-' ) );
	} );

	afterEach( () => {
		fs.rmSync( dir, { recursive: true, force: true } );
	} );

	it( 'reads a regular file', () => {
		fs.writeFileSync( path.join( dir, 'php-status.txt' ), 'success\n' );

		expect( readArtifactFile( dir, 'php-status.txt' ) ).toBe( 'success\n' );
	} );

	it( 'returns null for a missing file', () => {
		expect( readArtifactFile( dir, 'php-status.txt' ) ).toBeNull();
	} );

	it( 'returns null for a symlink, even to a readable file', () => {
		const secret = path.join( dir, 'secret.txt' );
		fs.writeFileSync( secret, 'token' );
		fs.symlinkSync( secret, path.join( dir, 'php-coverage-output.txt' ) );

		expect( readArtifactFile( dir, 'php-coverage-output.txt' ) ).toBeNull();
	} );

	it( 'returns null for a directory', () => {
		fs.mkdirSync( path.join( dir, 'js-status.txt' ) );

		expect( readArtifactFile( dir, 'js-status.txt' ) ).toBeNull();
	} );

	it( 'returns null for a file over 10 MB and reads one at exactly 10 MB', () => {
		const limit = 10 * 1024 * 1024;
		fs.writeFileSync( path.join( dir, 'big.txt' ), '' );
		fs.truncateSync( path.join( dir, 'big.txt' ), limit + 1 );
		fs.writeFileSync( path.join( dir, 'edge.txt' ), '' );
		fs.truncateSync( path.join( dir, 'edge.txt' ), limit );

		expect( readArtifactFile( dir, 'big.txt' ) ).toBeNull();
		expect( readArtifactFile( dir, 'edge.txt' ) ).toHaveLength( limit );
	} );
} );

describe( 'readCoverageArtifact', () => {
	let dir;

	beforeEach( () => {
		dir = fs.mkdtempSync( path.join( os.tmpdir(), 'coverage-artifact-' ) );
	} );

	afterEach( () => {
		fs.rmSync( dir, { recursive: true, force: true } );
	} );

	it( 'reads the statuses and reports', () => {
		fs.writeFileSync( path.join( dir, 'php-coverage-output.txt' ), 'PHP report' );
		fs.writeFileSync( path.join( dir, 'js-coverage-output.txt' ), 'JS report' );
		fs.writeFileSync( path.join( dir, 'php-status.txt' ), 'success\n' );
		fs.writeFileSync( path.join( dir, 'js-status.txt' ), 'failure\n' );

		expect( readCoverageArtifact( dir ) ).toEqual( {
			phpOutput: 'PHP report',
			jsOutput: 'JS report',
			phpStatus: 'success\n',
			jsStatus: 'failure\n',
		} );
	} );

	it( 'names each missing report and leaves missing statuses empty', () => {
		expect( readCoverageArtifact( dir ) ).toEqual( {
			phpOutput: 'No PHP coverage output in the upstream artifact.',
			jsOutput: 'No JavaScript coverage output in the upstream artifact.',
			phpStatus: '',
			jsStatus: '',
		} );
	} );
} );
