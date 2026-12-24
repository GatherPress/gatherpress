/**
 * Creates a member with an account of their own.
 *
 * @since TBD
 *
 * @param {Object} requestUtils The REST utilities, logged in as an administrator.
 * @param {string} name         The member's name.
 *
 * @return {Promise<Object>} The member's `id`, `email`, `username` and `password`.
 */
async function createPerson( requestUtils, name ) {
	const username = `${ name.toLowerCase() }-${ Date.now() }`;
	const person = { username, email: `${ username }@example.test`, password: `e2e-${ username }` };
	const { id } = await requestUtils.rest( {
		path: '/wp/v2/users',
		method: 'POST',
		data: { ...person, name },
	} );

	return { ...person, id };
}

/**
 * Deletes a member.
 *
 * @since TBD
 *
 * @param {Object} requestUtils The REST utilities, logged in as an administrator.
 * @param {number} id           The member's user ID.
 *
 * @return {Promise<void>}
 */
async function deletePerson( requestUtils, id ) {
	await requestUtils.rest( {
		path: `/wp/v2/users/${ id }`,
		method: 'DELETE',
		params: { force: true, reassign: false },
	} );
}

/**
 * Opens a page in a browser session of its own, as a member or as a visitor without an account.
 *
 * @since TBD
 *
 * @param {Object}      browser The browser.
 * @param {string}      baseURL The site's address.
 * @param {string}      path    The page's path or address.
 * @param {Object|null} person  What `createPerson()` gave, or null for a visitor.
 *
 * @return {Promise<Object>} Their page. Closing its context ends the session.
 */
async function openAs( browser, baseURL, path, person = null ) {
	const context = await browser.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );

	if ( person ) {
		await context.request.post( '/wp-login.php', { form: { log: person.username, pwd: person.password } } );
	}

	const page = await context.newPage();

	await page.goto( path );

	return page;
}

module.exports = { createPerson, deletePerson, openAs };
