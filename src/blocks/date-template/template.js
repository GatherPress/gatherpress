/**
 * The blocks a date starts with: its start, linking to its page.
 *
 * In a short format, so several dates fit side by side. An all-day date drops the time, and the "@" with it
 * because it is escaped.
 *
 * The same as `Date_Template::TEMPLATE` on the server.
 *
 * @since TBD
 *
 * @type {Array}
 */
export const TEMPLATE = [
	[
		'gatherpress/event-date',
		{ displayType: 'start', isLink: true, startDateFormat: 'M j \\@ g:i A', showRepeat: false },
	],
];
