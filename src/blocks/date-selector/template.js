/**
 * The default template of a date: its start, linking to its page.
 *
 * In a short format, so several dates fit side by side. An all-day date drops the time.
 *
 * The same as `Date_Selector::TEMPLATE` on the server.
 *
 * @since TBD
 *
 * @type {Array}
 */
export const TEMPLATE = [
	[
		'gatherpress/event-date',
		{ displayType: 'start', isLink: true, startDateFormat: 'M j, g:i a', showRepeat: false },
	],
];
