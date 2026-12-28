const { test, expect } = require( '../helpers/playwright' );
const { RequestUtils } = require( '@wordpress/e2e-test-utils-playwright' );
const { openAs } = require( '../helpers/people' );
const { deleteEvent, scheduleDay, seedEvent } = require( '../helpers/repeating-event' );
const { createEvent } = require( '../helpers/rsvp-event' );
const { openOccurrence, save } = require( '../helpers/schedule-editor' );

/**
 * What a visitor sees of an event.
 */
test.describe( 'Event display', () => {
	let requestUtils;
	let eventId;

	/**
	 * Choose the date the site shows for events, on the settings page.
	 *
	 * @param {Object}  page    The page, logged in as an administrator.
	 * @param {boolean} enabled Whether to show the event's date.
	 */
	const setEventDates = async ( page, enabled ) => {
		await page.goto( '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_events_settings' );
		await page
			.getByRole( 'checkbox', { name: 'Display Event date instead of publish date for Events.' } )
			.setChecked( enabled );
		await page.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	};

	test.beforeAll( async () => {
		const { baseURL, storageState } = test.info().project.use;

		requestUtils = await RequestUtils.setup( { baseURL, storageStatePath: storageState } );
	} );

	test.beforeEach( () => {
		eventId = null;
	} );

	test.afterEach( async () => {
		if ( eventId ) {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test.afterAll( () => requestUtils.request.dispose() );

	test( 'shows a visitor when the event is, and offers it for their calendar', async ( { browser } ) => {
		eventId = await createEvent( requestUtils, {
			title: `Event display ${ Date.now() }`,
			content: '<!-- wp:gatherpress/event-date /-->',
		} );

		const context = await browser.newContext( {
			baseURL: test.info().project.use.baseURL,
			storageState: { cookies: [], origins: [] },
		} );
		const page = await context.newPage();
		const day = new Date( Date.now() + ( 7 * 24 * 60 * 60 * 1000 ) ).toLocaleDateString( 'en-US', {
			dateStyle: 'long',
			timeZone: 'UTC',
		} );

		await page.goto( `/?p=${ eventId }` );
		await expect( page.locator( '.wp-block-gatherpress-event-date' ) ).toHaveText(
			new RegExp( `^\\s*${ day } 6:00 pm to 8:00 pm E[SD]T\\s*$` ),
		);

		const response = await context.request.get( new URL( 'ical/', page.url() ).href );
		const calendar = await response.text();

		expect( response.headers()[ 'content-type' ] ).toContain( 'text/calendar' );
		expect( calendar ).toMatch( /DTSTART[^\r\n]*T180000|DTSTART:\d{8}T2[23]0000Z/ );

		await context.close();
	} );

	// The time zone in the end format is left out, since the start has it (#3035).
	test( 'leaves no empty brackets where the end time drops its time zone', async ( { page, browser } ) => {
		eventId = await createEvent( requestUtils, {
			title: `Event format ${ Date.now() }`,
			content: '<!-- wp:gatherpress/event-date {"showTimezone":"no"} /-->',
		} );

		await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );

		const block = page
			.frameLocator( 'iframe[name="editor-canvas"]' )
			.getByRole( 'document', { name: 'Block: Event Date' } );

		await block.click();

		for ( const name of [ 'Start date format', 'End date format' ] ) {
			await page.getByRole( 'combobox', { name } ).selectOption( { label: 'Custom…' } );
			await page.getByRole( 'textbox', { name: 'Custom format' } ).last().fill( 'F j, Y g:i a (T)' );
		}

		await expect( block ).toHaveText( / to 8:00 pm\s*$/ );
		await save( page );

		const visitor = await openAs( browser, test.info().project.use.baseURL, `/?p=${ eventId }` );

		await expect( visitor.locator( '.wp-block-gatherpress-event-date' ) ).toHaveText(
			/ 6:00 pm \(E[SD]T\) to 8:00 pm\s*$/,
		);
		await visitor.context().close();
	} );

	test( 'shows event dates instead of publish dates in a list, when the site asks for them', async ( {
		page,
		browser,
	} ) => {
		const title = `Event list ${ Date.now() }`;
		const query = JSON.stringify( {
			queryId: 1,
			query: { postType: 'gatherpress_event', perPage: 1, inherit: false, search: title },
		} );

		eventId = await createEvent( requestUtils, { title, content: '' } );

		const { meta } = await requestUtils.rest( { path: `/wp/v2/gatherpress_events/${ eventId }` } );
		const day = new Date( `${ meta.gatherpress_datetime_start.slice( 0, 10 ) }T00:00:00Z` ).toLocaleDateString(
			'en-US',
			{ year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' },
		);
		const eventDate = new RegExp( `^\\s*${ day } 6:00 pm to 8:00 pm E[SD]T\\s*$` );

		const { id: pageId } = await requestUtils.createPage( {
			title,
			status: 'publish',
			content: `
				<!-- wp:query ${ query } --><div class="wp-block-query">
				<!-- wp:post-template --><!-- wp:post-date /--><!-- /wp:post-template -->
				</div><!-- /wp:query -->
			`,
		} );

		try {
			await setEventDates( page, true );
			await page.goto( `/wp-admin/post.php?post=${ pageId }&action=edit` );

			const date = page
				.frameLocator( 'iframe[name="editor-canvas"]' )
				.locator( '.wp-block-post-date' )
				.filter( { visible: true } );

			await expect( date ).toHaveText( eventDate );

			// The block can still be linked to its event.
			await date.click();
			await page.getByRole( 'checkbox', { name: 'Link to event' } ).check();
			await save( page );

			const visitor = await openAs( browser, test.info().project.use.baseURL, `/?page_id=${ pageId }` );

			const link = visitor.locator( '.wp-block-query .wp-block-post-date' ).getByRole( 'link' );

			await expect( link ).toHaveText( eventDate );
			await link.click();
			await expect( visitor.getByRole( 'heading', { name: title, level: 1 } ) ).toBeVisible();
			await visitor.context().close();
		} finally {
			await setEventDates( page, false );
			await requestUtils.rest( {
				path: `/wp/v2/pages/${ pageId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test( 'lets an organizer add a date picked by hand, when the site shows event dates', async ( { page } ) => {
		// With some content, since an empty event can open WordPress's pattern chooser over the editor.
		eventId = await createEvent( requestUtils, {
			title: `Picked date ${ Date.now() }`,
			content: '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
		} );

		try {
			await setEventDates( page, true );
			await page.goto( `/wp-admin/post.php?post=${ eventId }&action=edit` );
			await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId() );
			// As the inserter adds WordPress's Date block, which has no date yet.
			await page.evaluate( () =>
				window.wp.data
					.dispatch( 'core/block-editor' )
					.insertBlocks( window.wp.blocks.createBlock( 'core/post-date' ) ),
			);

			const date = page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( '.wp-block-post-date' );

			await date.click();
			await page.getByRole( 'button', { name: 'Change Date' } ).click();
			await page.getByRole( 'spinbutton', { name: 'Year' } ).fill( '2020' );
			await page.getByRole( 'spinbutton', { name: 'Year' } ).blur();
			await expect( date ).toHaveText( /^\s*\w+ \d+, 2020\s*$/ );

			const picked = ( await date.textContent() ).trim();

			await page.keyboard.press( 'Escape' );
			await save( page );
			await page.goto( `/?p=${ eventId }` );
			await expect( page.locator( '.entry-content .wp-block-post-date' ) ).toHaveText( picked );
		} finally {
			await setEventDates( page, false );
		}
	} );

	test( 'leaves the viewed event out of its own list, after the list is copied to another event', async ( { page } ) => {
		const stamp = Date.now();
		const list = `<!-- wp:query ${ JSON.stringify( {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				perPage: 50,
				postType: 'gatherpress_event',
				gatherpress_event_query: 'upcoming',
				include_unfinished: 1,
				order: 'asc',
				orderBy: 'datetime',
				inherit: false,
			},
		} ) } --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title {"level":3} /--><!-- /wp:post-template --></div><!-- /wp:query -->`;
		const original = `Original ${ stamp }`;
		const copy = `Copy ${ stamp }`;
		const originalId = await createEvent( requestUtils, { title: original, content: list } );

		try {
			const openList = async ( id ) => {
				await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );

				const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );

				await expect( canvas.locator( '.wp-block-query h3' ).first() ).toBeVisible();
				await page.evaluate( () => {
					const { dispatch, select } = window.wp.data;

					dispatch( 'core/block-editor' ).selectBlock(
						select( 'core/block-editor' ).getBlocks()[ 0 ].clientId,
					);
					dispatch( 'core/interface' ).enableComplementaryArea( 'core', 'edit-post/block' );
				} );

				return canvas.locator( '.wp-block-query' );
			};
			const exclude = page.getByRole( 'checkbox', { name: 'Exclude Current Event' } );

			await openList( originalId );
			await exclude.check();
			await save( page );

			const { content } = await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ originalId }`,
				params: { context: 'edit' },
			} );

			eventId = await createEvent( requestUtils, { title: copy, content: content.raw } );
			await page.goto( `/?p=${ eventId }` );

			const titles = page.locator( '.wp-block-query h3' );

			await expect( titles.filter( { hasText: original } ) ).toBeVisible();
			await expect( titles.filter( { hasText: copy } ) ).toHaveCount( 0 );

			const editorList = await openList( eventId );

			await expect( exclude ).toBeChecked();

			// The editor also keeps a hidden preview of the event whose blocks it shows for editing.
			const shown = editorList.locator( 'h3' ).filter( { visible: true } );

			await expect( shown.filter( { hasText: original } ) ).toBeVisible();
			await expect( shown.filter( { hasText: copy } ) ).toHaveCount( 0 );
		} finally {
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ originalId }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );

	test( "shows each occurrence's date instead of the publish date, but keeps a date picked by hand", async ( {
		page,
		browser,
	} ) => {
		// One saved before WordPress 6.9, a Post Date block, and a date picked by hand.
		const blocks = `
			<!-- wp:post-date /-->
			<!-- wp:post-date {"metadata":{"bindings":{"datetime":{"source":"core/post-data","args":{"field":"date"}}}}} /-->
			<!-- wp:post-date {"datetime":"2020-05-01T12:00:00"} /-->
		`;
		const event = await seedEvent( requestUtils, 'Repeating dates', [], { content: blocks } );
		const dates = [ 0, 7 ].map( ( offset ) => `${ scheduleDay( offset ).label } 7:00 pm to 8:00 pm` );
		const query = JSON.stringify( {
			queryId: 1,
			namespace: 'gatherpress-event-query',
			query: {
				postType: 'gatherpress_event',
				perPage: 2,
				inherit: false,
				search: event.title,
				gatherpress_event_query: 'upcoming',
				order: 'asc',
				orderBy: 'datetime',
			},
		} );
		const shownWith = ( date ) => [ date, date, /^\s*May 1, 2020\s*$/ ];
		let list;

		try {
			list = await requestUtils.createPage( {
				title: event.title,
				status: 'publish',
				content: `
					<!-- wp:query ${ query } --><div class="wp-block-query">
					<!-- wp:post-template --><!-- wp:post-title {"isLink":true} /-->${ blocks }<!-- /wp:post-template -->
					</div><!-- /wp:query -->
				`,
			} );
			await setEventDates( page, true );

			const visitor = await openAs( browser, test.info().project.use.baseURL, `/?page_id=${ list.id }` );
			const rows = visitor.locator( '.wp-block-query' );

			await expect( rows.locator( '.wp-block-post-date' ) ).toContainText( dates.flatMap( shownWith ) );
			await rows.getByRole( 'link', { name: event.title } ).nth( 1 ).click();
			await expect( visitor.locator( '.entry-content .wp-block-post-date' ) ).toContainText(
				shownWith( dates[ 1 ] ),
			);
			await visitor.context().close();

			await openOccurrence( page, event.eventId, `${ scheduleDay( 7 ).label } 7:00 pm` );
			await expect(
				page.frameLocator( 'iframe[name="editor-canvas"]' ).locator( '.wp-block-post-date' ),
			).toContainText( shownWith( dates[ 1 ] ) );
		} finally {
			await setEventDates( page, false );
			await deleteEvent( requestUtils, event );

			if ( list ) {
				await requestUtils.rest( {
					path: `/wp/v2/pages/${ list.id }`,
					method: 'DELETE',
					params: { force: true },
				} );
			}
		}
	} );

	test( "gives a password-protected venue's calendar feed only with its password", async ( { browser } ) => {
		const title = `Members night ${ Date.now() }`;
		const venue = await requestUtils.rest( {
			path: '/wp/v2/gatherpress_venues',
			method: 'POST',
			data: { title: `Clubhouse ${ Date.now() }`, status: 'publish', password: 'open-sesame' },
		} );

		let page;

		try {
			const [ { id: termId } ] = await requestUtils.rest( {
				path: '/wp/v2/_gatherpress_venue',
				params: { slug: `_${ venue.slug }` },
			} );

			eventId = await createEvent( requestUtils, { title, content: '' } );
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_events/${ eventId }`,
				method: 'POST',
				data: { _gatherpress_venue: [ termId ] },
			} );

			page = await openAs( browser, test.info().project.use.baseURL, venue.link );
			const feed = new URL( 'feed/ical/', venue.link ).href;
			const locked = await page.context().request.get( feed );

			expect( locked.status(), 'The feed without the password' ).toBe( 404 );
			expect( await locked.text() ).not.toContain( title );

			await page.getByLabel( 'Password' ).fill( 'open-sesame' );
			await page.getByRole( 'button', { name: 'Enter' } ).click();
			await expect( page.getByLabel( 'Password' ) ).toHaveCount( 0 );

			const opened = await page.context().request.get( feed );

			expect( opened.status(), 'The feed with the password' ).toBe( 200 );
			expect( await opened.text() ).toContain( `SUMMARY:${ title }` );
		} finally {
			await page?.context().close();
			await requestUtils.rest( {
				path: `/wp/v2/gatherpress_venues/${ venue.id }`,
				method: 'DELETE',
				params: { force: true },
			} );
		}
	} );
} );
