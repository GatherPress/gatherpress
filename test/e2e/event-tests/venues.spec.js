const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { expectSentConfig } = require( '../helpers/config' );
const { openAs } = require( '../helpers/people' );
const { deleteEvent, seedEvent } = require( '../helpers/repeating-event' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { openPanel, save } = require( '../helpers/schedule-editor' );
const { answerAddressLookups, createVenue, getCalendarLocation, VENUE_BLOCK } = require( '../helpers/venue' );

/**
 * Where an event is, as an organizer sets it and a visitor sees it.
 */
test.describe( 'Venues', () => {
	let requestUtils;
	let eventId;
	let suffix;

	const setVenue = ( termId, id = eventId ) =>
		requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ id }`,
			method: 'POST',
			data: { _gatherpress_venue: [ termId ] },
		} );

	const updateVenue = ( id, data ) =>
		requestUtils.rest( { path: `/wp/v2/gatherpress_venues/${ id }`, method: 'POST', data } );

	const visitEvent = ( browser ) => openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }` );

	const openVenueSettings = async ( page, postId ) => {
		await answerAddressLookups( page );
		await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit` );
		await openPanel( page, 'Venue settings' );
	};

	// The field is read-only until it's clicked, which keeps the browser's autofill away.
	const fillAddress = async ( panel, address ) => {
		const field = panel.getByRole( 'combobox', { name: 'Address' } );

		await field.click();
		await field.fill( address );
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
	} );

	test.beforeEach( async () => {
		suffix = Date.now();
		eventId = await createEvent( requestUtils, { title: `Venue event ${ suffix }`, content: VENUE_BLOCK } );
	} );

	test.afterEach( async () => {
		const venues = await requestUtils.rest( {
			path: '/wp/v2/gatherpress_venues',
			params: { search: suffix, status: 'any' },
		} );

		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'DELETE',
			params: { force: true },
		} );

		for ( const { id } of venues ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_venues/${ id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'an organizer adds a new venue from the event, and a visitor sees where it is', async ( { page, browser } ) => {
		const name = `Town Hall ${ suffix }`;

		await openVenueSettings( page, eventId );
		await page.getByRole( 'button', { name: 'Add New Venue' } ).click();
		await page.getByRole( 'textbox', { name: 'Venue name' } ).fill( name );

		const form = page.locator( '.gatherpress-venue-settings' );

		await fillAddress( form, '12 Main Street, Springfield' );
		await form.getByRole( 'button', { name: 'Save', exact: true } ).click();
		await expect( form.getByRole( 'combobox', { name: 'Choose a Venue' } ) ).toHaveValue( name );
		// The form has a Save button too, until it has closed.
		await expect( form.getByRole( 'textbox', { name: 'Venue name' } ) ).toHaveCount( 0 );
		await save( page );

		const visitor = await visitEvent( browser );
		const venue = visitor.locator( '.wp-block-gatherpress-venue' );

		await expect( venue ).toContainText( name );
		await expect( venue ).toContainText( '12 Main Street, Springfield' );
		expect( await getCalendarLocation( visitor ) ).toBe( `${ name }, 12 Main Street, Springfield` );
		await visitor.context().close();
	} );

	test( 'an organizer moves an event to another venue', async ( { page, browser } ) => {
		const library = await createVenue( requestUtils, { title: `Library ${ suffix }`, address: '1 Book Road' } );

		await createVenue( requestUtils, { title: `Theater ${ suffix }`, address: '2 Stage Lane' } );
		await setVenue( library.termId );
		await openVenueSettings( page, eventId );

		const picker = page.getByRole( 'combobox', { name: 'Choose a Venue' } );

		await expect( picker ).toHaveValue( `Library ${ suffix }` );
		await picker.click();
		await picker.fill( `Theater ${ suffix }` );
		await page.getByRole( 'option', { name: `Theater ${ suffix }` } ).click();
		await save( page );

		const visitor = await visitEvent( browser );
		const venue = visitor.locator( '.wp-block-gatherpress-venue' );

		await expect( venue ).toContainText( `Theater ${ suffix }` );
		await expect( venue ).toContainText( '2 Stage Lane' );
		await expect( venue ).not.toContainText( 'Library' );
		expect( await getCalendarLocation( visitor ) ).toBe( `Theater ${ suffix }, 2 Stage Lane` );
		await visitor.context().close();
	} );

	test( "a page that lists an event's occurrences doesn't offer to change the event's venue", async ( { page } ) => {
		let pageId = null;
		const { termId } = await createVenue( requestUtils, { title: `Library ${ suffix }`, address: '1 Book Road' } );
		const event = await seedEvent( requestUtils, 'Book club', [], { content: VENUE_BLOCK } );
		const inspector = page.locator( '.block-editor-block-inspector' );
		const selectVenue = async () => {
			await page.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlockCount() );
			await page.evaluate( () => {
				const { getBlocksByName } = window.wp.data.select( 'core/block-editor' );

				window.wp.data.dispatch( 'core/block-editor' ).selectBlock( getBlocksByName( 'gatherpress/venue' )[ 0 ] );
			} );
			await inspector.getByRole( 'tab', { name: 'Settings' } ).click();
		};
		const settings = inspector.getByRole( 'button', { name: 'Venue settings' } );

		await answerAddressLookups( page );

		try {
			await setVenue( termId, event.eventId );
			( { id: pageId } = await requestUtils.rest( {
				path: '/wp/v2/pages',
				method: 'POST',
				data: {
					title: `Occurrences ${ suffix }`,
					status: 'publish',
					content: [
						`<!-- wp:gatherpress/occurrence-selector {"postId":${ event.eventId }} -->`,
						'<!-- wp:group --><div class="wp-block-group"><!-- wp:gatherpress/occurrence-template -->',
						VENUE_BLOCK,
						'<!-- /wp:gatherpress/occurrence-template --></div><!-- /wp:group -->',
						'<!-- /wp:gatherpress/occurrence-selector -->',
					].join( '\n' ),
				},
			} ) );

			// The event's own editor does offer it.
			await page.goto( `/wp-admin/post.php?post=${ event.eventId }&action=edit` );
			await selectVenue();
			await expect( settings ).toBeVisible();

			await page.goto( `/wp-admin/post.php?post=${ pageId }&action=edit` );
			await selectVenue();
			// Once the block shows the event's venue, it has everything it needs to offer the settings.
			await expect(
				page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( '.gatherpress--is-active .wp-block-gatherpress-venue' ),
			).toContainText( '1 Book Road' );
			await expect( settings ).toHaveCount( 0 );
		} finally {
			if ( pageId ) {
				await requestUtils.rest( { path: `/wp/v2/pages/${ pageId }`, method: 'DELETE', params: { force: true } } );
			}
			await deleteEvent( requestUtils, event );
		}
	} );

	test( 'a change to a venue shows on its events', async ( { page, browser } ) => {
		const { id, termId } = await createVenue( requestUtils, {
			title: `Library ${ suffix }`,
			address: '1 Book Road',
		} );

		await setVenue( termId );
		await openVenueSettings( page, id );

		// The editor has the values a map shares with the server (#3246).
		await expectSentConfig( page, {
			mapDefaultAspectRatio: '2/1',
			mapDefaultHeight: 300,
			mapDefaultScale: 'cover',
			mapDefaultType: 'roadmap',
			mapHeightRange: { min: 100, max: 4000 },
			mapScaleOptions: [ 'cover', 'contain', 'fill' ],
			mapTypes: [ 'roadmap', 'satellite', 'hybrid', 'terrain' ],
			mapWidthRange: { min: 100, max: 4000 },
			mapZoomRange: { min: 1, max: 20 },
		} );

		const settings = page.locator( '.gatherpress-venue-settings' );

		await fillAddress( settings, '99 New Road' );
		await settings.getByRole( 'textbox', { name: 'Phone Number' } ).fill( '555-0100' );
		await settings.getByRole( 'textbox', { name: 'Website' } ).fill( 'https://www.library.example/' );
		await save( page );

		const visitor = await visitEvent( browser );
		const venue = visitor.locator( '.wp-block-gatherpress-venue' );

		await expect( venue ).toContainText( '99 New Road' );
		await expect( venue ).not.toContainText( '1 Book Road' );
		await expect( venue.getByRole( 'link', { name: '555-0100' } ) ).toHaveAttribute( 'href', 'tel:555-0100' );
		await expect( venue.getByRole( 'link', { name: 'library.example' } ) ).toHaveAttribute(
			'href',
			'https://www.library.example/',
		);
		expect( await getCalendarLocation( visitor ) ).toBe( `Library ${ suffix }, 99 New Road` );
		await visitor.context().close();
	} );

	test( "a visitor doesn't see a venue that is a draft or has a password", async ( { browser } ) => {
		const { id, termId } = await createVenue( requestUtils, {
			title: `Secret ${ suffix }`,
			address: '7 Hidden Way',
		} );

		await setVenue( termId );

		const visitor = await visitEvent( browser );
		const body = visitor.locator( 'body' );

		await expect( body ).toContainText( '7 Hidden Way' );

		for ( const hidden of [ { status: 'draft' }, { status: 'publish', password: 'sesame' } ] ) {
			await updateVenue( id, hidden );
			await visitor.reload();
			await expect( body ).toContainText( `Venue event ${ suffix }` );
			await expect( body ).not.toContainText( '7 Hidden Way' );
			await expect( body ).not.toContainText( `Secret ${ suffix }` );
			expect( await getCalendarLocation( visitor ) ).toBe( '' );
		}

		await updateVenue( id, { password: '' } );
		await visitor.reload();
		await expect( body ).toContainText( '7 Hidden Way' );
		await visitor.context().close();
	} );

	test( 'a visitor finds an event on the map of an event list by its full title', async ( { browser } ) => {
		const { termId } = await createVenue( requestUtils, { title: `Library ${ suffix }`, address: '1 Book Road' } );
		const query = { postType: 'gatherpress_event', perPage: 5, search: String( suffix ), inherit: false };

		await setVenue( termId );
		await requestUtils.rest( {
			path: `/wp/v2/gatherpress_events/${ eventId }`,
			method: 'POST',
			data: { title: `I <3 <em>Live</em> Q&A ${ suffix }` },
		} );

		const { id: pageId, link } = await requestUtils.rest( {
			path: '/wp/v2/pages',
			method: 'POST',
			data: {
				title: 'Where we meet',
				status: 'publish',
				content: `<!-- wp:query ${ JSON.stringify( { queryId: 1, query } ) } -->
<div class="wp-block-query"><!-- wp:gatherpress/map {"showQueryLoop":true} /--></div>
<!-- /wp:query -->`,
			},
		} );
		const visitor = await visitEvent( browser );

		try {
			// The map's images come from an outside service, which the test doesn't need.
			await visitor.route( /tile\.openstreetmap\.org/, ( route ) => route.abort() );
			await visitor.goto( link );

			const title = `I <3 Live Q&A ${ suffix }`;

			await visitor.getByRole( 'button', { name: title, exact: true } ).click();
			await expect( visitor.getByRole( 'link', { name: title, exact: true } ) ).toBeVisible();
		} finally {
			await visitor.context().close();
			await requestUtils.rest( { path: `/wp/v2/pages/${ pageId }`, method: 'DELETE', params: { force: true } } );
		}
	} );
} );
