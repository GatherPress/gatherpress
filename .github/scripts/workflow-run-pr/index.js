/**
 * Find the pull request that a `workflow_run` event belongs to.
 *
 * The comment workflows run on `workflow_run` with `pull-requests: write`.
 * Anything the upstream `pull_request` run produced (artifact files, artifact
 * names) comes from workflow files the PR's branch controls, so a fork could
 * put another PR's number there. This module reads only the event's own data,
 * which the PR cannot change: the head repository, the head branch and the
 * head SHA of the run.
 *
 * `workflow_run.pull_requests` is not used: it is empty for fork PRs.
 */

/**
 * Find the open pull request whose head is the head of the triggering run.
 *
 * Lists the open PRs whose head is `<head owner>:<head branch>`, then keeps
 * only the PR whose head branch, head SHA and head repository are the run's.
 * The second check does not trust the `head` filter alone.
 *
 * Returns null, after a notice, when no PR matches (a newer push replaced the
 * run, or the PR is closed), when the head repository is gone, or when more
 * than one PR matches. The caller then skips the comment and the job still
 * succeeds.
 *
 * @since TBD
 *
 * @param {Object} github  An authenticated GitHub API instance.
 * @param {Object} context The context of the `workflow_run` event.
 * @param {Object} core    The @actions/core module.
 *
 * @return {Promise<number|null>} The PR number, or null when no single PR matches.
 */
async function resolveWorkflowRunPr( github, context, core ) {
	const run = context.payload?.workflow_run;

	if ( ! run ) {
		core.notice( 'The event has no workflow run. No comment is posted.' );
		return null;
	}

	const headRepo = run.head_repository;

	if ( ! headRepo?.full_name || ! headRepo?.owner?.login ) {
		core.notice(
			`Run ${ run.id } has no head repository (the fork was deleted). No comment is posted.`,
		);
		return null;
	}

	if ( ! run.head_branch || ! run.head_sha ) {
		core.notice( `Run ${ run.id } has no head branch or head SHA. No comment is posted.` );
		return null;
	}

	const head = `${ headRepo.owner.login }:${ run.head_branch }`;

	const { data: pulls } = await github.rest.pulls.list( {
		owner: context.repo.owner,
		repo: context.repo.repo,
		state: 'open',
		head,
		per_page: 100,
	} );

	const matches = pulls.filter(
		( pr ) =>
			pr.head?.ref === run.head_branch &&
			pr.head?.sha === run.head_sha &&
			pr.head?.repo?.full_name === headRepo.full_name,
	);

	if ( 0 === matches.length ) {
		core.notice(
			`No open pull request from ${ head } has head ${ run.head_sha }. A newer push has replaced run ${ run.id }, or the pull request is closed. No comment is posted.`,
		);
		return null;
	}

	if ( 1 < matches.length ) {
		core.notice(
			`More than one open pull request (${ matches
				.map( ( pr ) => `#${ pr.number }` )
				.join( ', ' ) }) has head ${ head } at ${ run.head_sha }. No comment is posted.`,
		);
		return null;
	}

	return matches[ 0 ].number;
}

/**
 * Check that the triggering run holds an artifact with this exact name.
 *
 * @since TBD
 *
 * @param {Object} github  An authenticated GitHub API instance.
 * @param {Object} context The context of the `workflow_run` event.
 * @param {string} name    The artifact name to look for.
 *
 * @return {Promise<boolean>} True when the run holds the artifact.
 */
async function runHasArtifact( github, context, name ) {
	const { data } = await github.rest.actions.listWorkflowRunArtifacts( {
		owner: context.repo.owner,
		repo: context.repo.repo,
		run_id: context.payload.workflow_run.id,
		name,
		per_page: 100,
	} );

	return data.artifacts.some( ( artifact ) => name === artifact.name );
}

/**
 * Find the PR of the triggering run, and check the run holds that PR's artifact.
 *
 * The upstream run names its artifact after a PR number, but a fork can edit
 * the workflow that names it. The number therefore comes from
 * resolveWorkflowRunPr(), and the run must hold the artifact for that number,
 * because the comment links to it by name.
 *
 * @since TBD
 *
 * @param {Object}   github       An authenticated GitHub API instance.
 * @param {Object}   context      The context of the `workflow_run` event.
 * @param {Object}   core         The @actions/core module.
 * @param {Function} artifactName Builds the artifact name from a PR number.
 *
 * @return {Promise<number|null>} The PR number, or null, after a notice, when
 *                                no single PR matches or the run lacks its
 *                                artifact.
 */
async function resolveWorkflowRunPrWithArtifact( github, context, core, artifactName ) {
	const number = await resolveWorkflowRunPr( github, context, core );

	if ( ! number ) {
		return null;
	}

	const name = artifactName( number );

	if ( ! ( await runHasArtifact( github, context, name ) ) ) {
		core.notice(
			`Run ${ context.payload.workflow_run.id } has no ${ name } artifact. No comment is posted.`,
		);
		return null;
	}

	return number;
}

module.exports = {
	resolveWorkflowRunPr,
	resolveWorkflowRunPrWithArtifact,
	runHasArtifact,
};
