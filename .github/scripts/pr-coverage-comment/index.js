/**
 * Create or update a PR comment with coverage check results.
 *
 * This script posts coverage results as a comment on pull requests,
 * replacing any existing coverage comment to avoid clutter.
 */

const fs = require('fs');
const path = require('path');

const COMMENT_TITLE = '### Test Coverage Report';

/**
 * The step outcomes the `Tests` workflow writes to its status files.
 *
 * @since TBD
 *
 * @type {string[]}
 */
const ALLOWED_STATUSES = ['success', 'failure', 'cancelled', 'skipped'];

/**
 * The most characters one report's text and code fences may take in the comment.
 *
 * GitHub refuses a comment body over 65536 characters. Two reports at this
 * size, plus the title, headings and footer, stay well under that.
 *
 * @since TBD
 *
 * @type {number}
 */
const MAX_REPORT_LENGTH = 30000;

/**
 * The largest artifact file read, in bytes. A larger file counts as missing.
 *
 * @since TBD
 *
 * @type {number}
 */
const MAX_ARTIFACT_FILE_SIZE = 10 * 1024 * 1024;

/**
 * Turn a status read from the upstream artifact into an allowed value.
 *
 * The artifact comes from the PR's own run, so its content is not trusted.
 * Surrounding whitespace (the newline `echo` writes) is ignored. Anything that
 * is not an allowed status is treated as 'failure', so it can never show a
 * check as passed.
 *
 * @since TBD
 *
 * @param {*} status Status read from the artifact.
 *
 * @return {string} One of ALLOWED_STATUSES.
 */
function normalizeStatus(status) {
	const value = typeof status === 'string' ? status.trim() : '';

	return ALLOWED_STATUSES.includes(value) ? value : 'failure';
}

/**
 * Make a code fence that the text cannot close.
 *
 * A fenced block only ends at a line of at least as many backticks as opened
 * it, so a fence longer than every backtick run in the text holds it all.
 *
 * @since TBD
 *
 * @param {string} text Text that goes inside the fence.
 *
 * @return {string} A run of backticks, at least three long.
 */
function fenceFor(text) {
	const runs = text.match(/`+/g) || [];
	const longest = runs.reduce((max, run) => Math.max(max, run.length), 0);

	return '`'.repeat(Math.max(3, longest + 1));
}

/**
 * Put a report in a code block, cut to MAX_REPORT_LENGTH with a note.
 *
 * The room for the text is what MAX_REPORT_LENGTH leaves after the fences
 * that the whole report needs. A cut never makes the fence longer, so the
 * block stays within the limit.
 *
 * @since TBD
 *
 * @param {string} report The report text, already trimmed.
 *
 * @return {string} Markdown for the code block and any truncation note.
 */
function fenceReport(report) {
	const room = Math.max(0, MAX_REPORT_LENGTH - 2 * (fenceFor(report).length + 1));
	let shown = report;

	if (shown.length > room) {
		shown = shown.slice(0, room);

		// Do not leave half of a surrogate pair at the end.
		if (/[\uD800-\uDBFF]$/.test(shown)) {
			shown = shown.slice(0, -1);
		}
	}

	const fence = fenceFor(shown);
	let block = `${fence}\n${shown}\n${fence}\n`;

	if (shown.length < report.length) {
		block += `\n*Output truncated: showing the first ${shown.length} of ${report.length} characters. The full output is in the workflow run log.*\n`;
	}

	return block;
}

/**
 * Read one file from the downloaded coverage artifact.
 *
 * The artifact comes from the PR's own run, so only a regular file (never a
 * symlink) of at most MAX_ARTIFACT_FILE_SIZE bytes is read. Anything else,
 * a missing file included, counts as missing.
 *
 * @since TBD
 *
 * @param {string} dir  The directory the artifact was downloaded to.
 * @param {string} file The file name inside it.
 *
 * @return {string|null} The file content, or null when it counts as missing.
 */
function readArtifactFile(dir, file) {
	const filePath = path.join(dir, file);

	try {
		const stat = fs.lstatSync(filePath);

		if (!stat.isFile() || stat.size > MAX_ARTIFACT_FILE_SIZE) {
			return null;
		}

		return fs.readFileSync(filePath, 'utf8');
	} catch {
		return null;
	}
}

/**
 * Read the statuses and reports from the downloaded coverage artifact.
 *
 * A missing status stays empty, which normalizeStatus() treats as a failure.
 * A missing report gets a note that names it, because a failed check and a
 * report that went missing are different problems.
 *
 * @since TBD
 *
 * @param {string} dir The directory the artifact was downloaded to.
 *
 * @return {{phpOutput: string, jsOutput: string, phpStatus: string, jsStatus: string}} The artifact data.
 */
function readCoverageArtifact(dir) {
	return {
		phpOutput:
			readArtifactFile(dir, 'php-coverage-output.txt') ??
			'No PHP coverage output in the upstream artifact.',
		jsOutput:
			readArtifactFile(dir, 'js-coverage-output.txt') ??
			'No JavaScript coverage output in the upstream artifact.',
		phpStatus: readArtifactFile(dir, 'php-status.txt') ?? '',
		jsStatus: readArtifactFile(dir, 'js-status.txt') ?? '',
	};
}

/**
 * Format the coverage output for display in markdown.
 *
 * @param {string} phpOutput PHP coverage check output.
 * @param {string} jsOutput  JavaScript coverage check output.
 * @param {string} phpStatus PHP coverage check status ('success', 'failure', 'cancelled' or 'skipped').
 * @param {string} jsStatus  JavaScript coverage check status ('success', 'failure', 'cancelled' or 'skipped').
 * @return {string} Formatted markdown comment body.
 */
function formatCoverageComment(phpOutput, jsOutput, phpStatus, jsStatus) {
	phpStatus = normalizeStatus(phpStatus);
	jsStatus = normalizeStatus(jsStatus);

	const overallStatus = phpStatus === 'success' && jsStatus === 'success';
	const statusIcon = overallStatus ? '✅' : '❌';
	const statusText = overallStatus ? 'All coverage checks passed!' : 'Coverage checks need attention';

	let body = `${statusIcon} **${statusText}**\n\n`;

	// Add PHP coverage section.
	if (phpOutput && phpOutput.trim()) {
		const phpStatusIcon = phpStatus === 'success' ? '✅' : '❌';
		body += `<details${phpStatus === 'failure' ? ' open' : ''}>\n`;
		body += `<summary>${phpStatusIcon} <strong>PHP Coverage</strong></summary>\n\n`;
		body += fenceReport(phpOutput.trim());
		body += '</details>\n\n';
	}

	// Add JavaScript coverage section.
	if (jsOutput && jsOutput.trim()) {
		const jsStatusIcon = jsStatus === 'success' ? '✅' : '❌';
		body += `<details${jsStatus === 'failure' ? ' open' : ''}>\n`;
		body += `<summary>${jsStatusIcon} <strong>JavaScript Coverage</strong></summary>\n\n`;
		body += fenceReport(jsOutput.trim());
		body += '</details>\n\n';
	}

	// Add footer.
	body += '---\n';
	body += '*This comment is automatically updated on each push.*';

	return body;
}

/**
 * Main function to create or update the PR coverage comment.
 *
 * @param {Object} github  An authenticated GitHub API instance.
 * @param {Object} context The context of the event.
 * @param {string} phpOutput PHP coverage check output.
 * @param {string} jsOutput  JavaScript coverage check output.
 * @param {string} phpStatus PHP coverage check status; see normalizeStatus().
 * @param {string} jsStatus  JavaScript coverage check status; see normalizeStatus().
 * @param {number} [prNumberOverride] Explicit PR number; required when called from a workflow_run
 *   context where context.payload.pull_request is not present. From workflow_run, pass only
 *   the number that .github/scripts/workflow-run-pr resolved from the event, never one read
 *   from the upstream artifact.
 */
async function createCoverageComment(github, context, phpOutput, jsOutput, phpStatus, jsStatus, prNumberOverride) {
	const prNumber = prNumberOverride ?? context.payload.pull_request.number;

	const repoData = {
		owner: context.repo.owner,
		repo: context.repo.repo,
	};

	// Format the comment body.
	const commentBody = formatCoverageComment(phpOutput, jsOutput, phpStatus, jsStatus);

	// Check if a coverage comment already exists. Every page is read, so a
	// busy PR does not get a second coverage comment.
	const comments = await github.paginate(github.rest.issues.listComments, {
		issue_number: prNumber,
		per_page: 100,
		...repoData,
	});

	const existingComment = comments.find(
		(comment) =>
			comment.user.login === 'github-actions[bot]' &&
			comment.body.startsWith(COMMENT_TITLE)
	);

	const commentObject = {
		body: `${COMMENT_TITLE}\n\n${commentBody}`,
		...repoData,
	};

	// If an existing comment is found, update it instead of creating a new one.
	if (existingComment) {
		await github.rest.issues.updateComment({
			comment_id: existingComment.id,
			...commentObject,
		});
	} else {
		await github.rest.issues.createComment({
			issue_number: prNumber,
			...commentObject,
		});
	}
}

module.exports = createCoverageComment;
module.exports.formatCoverageComment = formatCoverageComment;
module.exports.normalizeStatus = normalizeStatus;
module.exports.readArtifactFile = readArtifactFile;
module.exports.readCoverageArtifact = readCoverageArtifact;
