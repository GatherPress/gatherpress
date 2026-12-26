const { expect } = require( '@playwright/test' );

const PLUGIN = 'gatherpress-e2e-mail-log/mail-log';

/**
 * Starts or stops keeping emails. Stopping deletes those kept.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils The REST utilities, logged in as an administrator.
 * @param {boolean} active       Whether to keep emails.
 *
 * @return {Promise<void>}
 */
async function setMailLog( requestUtils, active ) {
	await requestUtils.rest( {
		path: `/wp/v2/plugins/${ PLUGIN }`,
		method: 'PUT',
		data: { status: active ? 'active' : 'inactive' },
	} );
}

/**
 * Checks every email sent about an event, after running the jobs that send them.
 *
 * @since TBD
 *
 * @param {Object}  requestUtils      The REST utilities, logged in as an administrator.
 * @param {string}  title             The event's title, which no other event has.
 * @param {Array[]} rows              Each email's address, subject and the texts it has, in any order.
 * @param {Object}  options           Options.
 * @param {boolean} options.reminders Whether to run the hourly check for reminders first.
 *
 * @return {Promise<Object[]>} The emails, each with its `to`, `subject` and `message`.
 */
async function expectEmails( requestUtils, title, rows, { reminders = false } = {} ) {
	const mails = await requestUtils.rest( {
		path: '/gatherpress-e2e/v1/mail',
		params: { search: title, ...( reminders && { reminders: 1 } ) },
	} );
	const key = ( to, subject ) => `${ to }: ${ subject }`;

	expect( mails.map( ( { to, subject } ) => key( to, subject ) ).sort() ).toEqual(
		rows.map( ( [ to, subject ] ) => key( to, subject ) ).sort(),
	);

	// One person can get two emails with the same subject, such as a reminder
	// before and after the event moves. Each row takes an email no other row
	// took, preferring one that has all its texts, so that two rows are never
	// checked against the same email.
	const unmatched = [ ...mails ];

	for ( const [ to, subject, texts ] of rows ) {
		const candidates = unmatched.filter( ( mail ) => key( mail.to, mail.subject ) === key( to, subject ) );
		const mail = candidates.find( ( { message } ) => texts.every( ( text ) => message.includes( text ) ) ) ??
			candidates[ 0 ];

		unmatched.splice( unmatched.indexOf( mail ), 1 );

		for ( const text of texts ) {
			expect( mail.message, `The email to ${ to }` ).toContain( text );
		}
	}

	return mails;
}

module.exports = { expectEmails, setMailLog };
