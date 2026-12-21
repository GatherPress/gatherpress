/**
 * Tests for the shared lookup that finds the pull request of a `workflow_run`
 * event from trusted event data.
 */

/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	resolveWorkflowRunPr,
	resolveWorkflowRunPrWithArtifact,
	runHasArtifact,
} from '../../../../../../.github/scripts/workflow-run-pr';

const BASE_OWNER = 'GatherPress';
const BASE_REPO = 'gatherpress';

/**
 * Build a pull request as `pulls.list` returns it.
 *
 * @since 0.37.3
 *
 * @param {number}      number   PR number.
 * @param {string}      sha      Head commit SHA.
 * @param {string|null} fullName Head repository full name, or null when the fork is gone.
 * @param {string}      ref      Head branch name.
 *
 * @return {Object} Pull request object.
 */
function pullRequest( number, sha, fullName, ref = 'fix/thing' ) {
	return {
		number,
		head: {
			ref,
			sha,
			repo: null === fullName ? null : { full_name: fullName },
		},
	};
}

/**
 * Build a `workflow_run` context.
 *
 * @since 0.37.3
 *
 * @param {Object} overrides Values that replace the defaults on the run.
 *
 * @return {Object} Context as actions/github-script passes it.
 */
function makeContext( overrides = {} ) {
	return {
		repo: { owner: BASE_OWNER, repo: BASE_REPO },
		payload: {
			workflow_run: {
				id: 42,
				head_branch: 'fix/thing',
				head_sha: 'aaa111',
				head_repository: {
					full_name: 'forker/gatherpress',
					owner: { login: 'forker' },
				},
				...overrides,
			},
		},
	};
}

/**
 * Build a GitHub client whose `pulls.list` returns the given pull requests.
 *
 * @since 0.37.3
 *
 * @param {Array} pulls Pull requests to return.
 *
 * @return {Object} Mock client.
 */
function makeGithub( pulls ) {
	return {
		rest: {
			pulls: {
				list: jest.fn().mockResolvedValue( { data: pulls } ),
			},
			actions: {
				listWorkflowRunArtifacts: jest.fn(),
			},
		},
	};
}

/**
 * Build a stand-in for @actions/core.
 *
 * @since 0.37.3
 *
 * @return {Object} Mock core.
 */
function makeCore() {
	return { notice: jest.fn() };
}

describe( 'resolveWorkflowRunPr', () => {
	it( 'returns the number of a fork pull request whose head matches the run', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'aaa111', 'forker/gatherpress' ),
		] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBe( 7 );
		expect( github.rest.pulls.list ).toHaveBeenCalledWith(
			expect.objectContaining( {
				owner: BASE_OWNER,
				repo: BASE_REPO,
				state: 'open',
				head: 'forker:fix/thing',
			} ),
		);
		expect( core.notice ).not.toHaveBeenCalled();
	} );

	it( 'returns the number of a same-repository pull request', async () => {
		const github = makeGithub( [
			pullRequest( 12, 'bbb222', 'GatherPress/gatherpress' ),
		] );
		const context = makeContext( {
			head_sha: 'bbb222',
			head_repository: {
				full_name: 'GatherPress/gatherpress',
				owner: { login: 'GatherPress' },
			},
		} );

		const number = await resolveWorkflowRunPr( github, context, makeCore() );

		expect( number ).toBe( 12 );
		expect( github.rest.pulls.list ).toHaveBeenCalledWith(
			expect.objectContaining( { head: 'GatherPress:fix/thing' } ),
		);
	} );

	it( 'skips with a notice when the pull request head has moved past the run', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'newer999', 'forker/gatherpress' ),
		] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'newer push' ),
		);
	} );

	it( 'keeps only the pull request from the run head repository when another fork uses the same branch name', async () => {
		// `pulls.list` filters by owner:branch, but the check must not trust
		// that filter alone: a PR from another fork with the same branch name
		// and SHA is still refused.
		const github = makeGithub( [
			pullRequest( 3, 'aaa111', 'someone-else/gatherpress' ),
			pullRequest( 7, 'aaa111', 'forker/gatherpress' ),
		] );

		const number = await resolveWorkflowRunPr(
			github,
			makeContext(),
			makeCore(),
		);

		expect( number ).toBe( 7 );
	} );

	it( 'resolves each fork to its own pull request when two forks open same-named branches', async () => {
		// This stand-in filters on `head` the way the API does.
		const pulls = [
			{ ...pullRequest( 3, 'ccc333', 'victim/gatherpress' ), user: 'victim' },
			{ ...pullRequest( 7, 'aaa111', 'forker/gatherpress' ), user: 'forker' },
		];
		const github = makeGithub( [] );
		github.rest.pulls.list.mockImplementation( async ( { head } ) => ( {
			data: pulls.filter( ( pr ) => `${ pr.user }:fix/thing` === head ),
		} ) );

		const forkerRun = await resolveWorkflowRunPr(
			github,
			makeContext(),
			makeCore(),
		);
		const victimRun = await resolveWorkflowRunPr(
			github,
			makeContext( {
				head_sha: 'ccc333',
				head_repository: {
					full_name: 'victim/gatherpress',
					owner: { login: 'victim' },
				},
			} ),
			makeCore(),
		);

		expect( forkerRun ).toBe( 7 );
		expect( victimRun ).toBe( 3 );
	} );

	it( 'refuses with a notice when more than one open pull request matches', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'aaa111', 'forker/gatherpress' ),
			pullRequest( 8, 'aaa111', 'forker/gatherpress' ),
		] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'More than one' ),
		);
	} );

	it( 'skips with a notice when the head repository was deleted', async () => {
		const github = makeGithub( [ pullRequest( 7, 'aaa111', null ) ] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr(
			github,
			makeContext( { head_repository: null } ),
			core,
		);

		expect( number ).toBeNull();
		expect( github.rest.pulls.list ).not.toHaveBeenCalled();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'head repository' ),
		);
	} );

	it( 'refuses a pull request whose head repository is gone even when the SHA matches', async () => {
		const github = makeGithub( [ pullRequest( 7, 'aaa111', null ) ] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'No open pull request' ),
		);
	} );

	it( 'refuses a pull request whose head branch is not the run\'s even when the SHA and repository match', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'aaa111', 'forker/gatherpress', 'other-branch' ),
		] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'No open pull request' ),
		);
	} );

	it( 'skips with a notice when no open pull request exists for the head', async () => {
		const github = makeGithub( [] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr( github, makeContext(), core );

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'No open pull request' ),
		);
	} );

	it( 'skips with a notice when the event has no workflow run', async () => {
		const github = makeGithub( [] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr(
			github,
			{ repo: { owner: BASE_OWNER, repo: BASE_REPO }, payload: {} },
			core,
		);

		expect( number ).toBeNull();
		expect( github.rest.pulls.list ).not.toHaveBeenCalled();
		expect( core.notice ).toHaveBeenCalled();
	} );

	it( 'skips with a notice when the run has no head branch or SHA', async () => {
		const github = makeGithub( [] );
		const core = makeCore();

		const number = await resolveWorkflowRunPr(
			github,
			makeContext( { head_branch: null } ),
			core,
		);

		expect( number ).toBeNull();
		expect( github.rest.pulls.list ).not.toHaveBeenCalled();
		expect( core.notice ).toHaveBeenCalled();
	} );
} );

describe( 'runHasArtifact', () => {
	it( 'is true when the run holds an artifact with the exact name', async () => {
		const github = makeGithub( [] );
		github.rest.actions.listWorkflowRunArtifacts.mockResolvedValue( {
			data: { artifacts: [ { name: 'gatherpress-pr-7' } ] },
		} );

		const found = await runHasArtifact(
			github,
			makeContext(),
			'gatherpress-pr-7',
		);

		expect( found ).toBe( true );
		expect( github.rest.actions.listWorkflowRunArtifacts ).toHaveBeenCalledWith(
			expect.objectContaining( {
				owner: BASE_OWNER,
				repo: BASE_REPO,
				run_id: 42,
				name: 'gatherpress-pr-7',
			} ),
		);
	} );

	it( 'is false when the run only holds an artifact for another pull request', async () => {
		const github = makeGithub( [] );
		github.rest.actions.listWorkflowRunArtifacts.mockResolvedValue( {
			data: { artifacts: [ { name: 'gatherpress-pr-3' } ] },
		} );

		const found = await runHasArtifact(
			github,
			makeContext(),
			'gatherpress-pr-7',
		);

		expect( found ).toBe( false );
	} );
} );

describe( 'resolveWorkflowRunPrWithArtifact', () => {
	const artifactName = ( pr ) => `gatherpress-pr-${ pr }`;

	it( 'returns the pull request number when the run holds its artifact', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'aaa111', 'forker/gatherpress' ),
		] );
		github.rest.actions.listWorkflowRunArtifacts.mockResolvedValue( {
			data: { artifacts: [ { name: 'gatherpress-pr-7' } ] },
		} );
		const core = makeCore();

		const number = await resolveWorkflowRunPrWithArtifact(
			github,
			makeContext(),
			core,
			artifactName,
		);

		expect( number ).toBe( 7 );
		expect( github.rest.actions.listWorkflowRunArtifacts ).toHaveBeenCalledWith(
			expect.objectContaining( { name: 'gatherpress-pr-7' } ),
		);
		expect( core.notice ).not.toHaveBeenCalled();
	} );

	it( 'skips with a notice when the run holds only another pull request\'s artifact', async () => {
		const github = makeGithub( [
			pullRequest( 7, 'aaa111', 'forker/gatherpress' ),
		] );
		github.rest.actions.listWorkflowRunArtifacts.mockResolvedValue( {
			data: { artifacts: [ { name: 'gatherpress-pr-3' } ] },
		} );
		const core = makeCore();

		const number = await resolveWorkflowRunPrWithArtifact(
			github,
			makeContext(),
			core,
			artifactName,
		);

		expect( number ).toBeNull();
		expect( core.notice ).toHaveBeenCalledWith(
			'Run 42 has no gatherpress-pr-7 artifact. No comment is posted.',
		);
	} );

	it( 'does not look for an artifact when no pull request matches', async () => {
		const github = makeGithub( [] );
		const core = makeCore();

		const number = await resolveWorkflowRunPrWithArtifact(
			github,
			makeContext(),
			core,
			artifactName,
		);

		expect( number ).toBeNull();
		expect( github.rest.actions.listWorkflowRunArtifacts ).not.toHaveBeenCalled();
		expect( core.notice ).toHaveBeenCalledWith(
			expect.stringContaining( 'No open pull request' ),
		);
	} );
} );
