/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import domReady from '@wordpress/dom-ready';

/**
 * Internal dependencies
 */
import { hasEventPastNotice, watchEventPast } from '@src/helpers/event';
import { watchOccurrenceSaveRefusal } from '@src/supports/occurrence-save-refusal';

jest.mock( '@wordpress/dom-ready', () => jest.fn() );

/**
 * The post editor's store, or null outside the post editor.
 *
 * @since TBD
 * @type {Object|null}
 */
let mockEditPost;

jest.mock( '@wordpress/data', () => ( {
	select: () => mockEditPost,
	dispatch: () => mockEditPost,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	hasEventPastNotice: jest.fn(),
	watchEventPast: jest.fn(),
} ) );

jest.mock( '@src/components/EmailNotificationManager', () => () => 'Email notices' );
jest.mock( '@src/supports/occurrence-save-refusal', () => ( {
	watchOccurrenceSaveRefusal: jest.fn(),
} ) );
jest.mock( '@src/commands', () => ( {} ) );
jest.mock( '@src/stores', () => ( {} ) );
jest.mock( '@src/supports/occurrence-save', () => ( {} ) );
jest.mock( '@src/supports/post-id-override', () => ( {} ) );
jest.mock( '@src/supports/post-date-override', () => ( {} ) );
jest.mock( '@src/supports/block-guard', () => ( {} ) );
jest.mock( '@src/formats/tooltip', () => ( {} ) );

require( '@src/editor' );

const [ onReady ] = domReady.mock.lastCall;

/**
 * Starts the editor.
 *
 * @since TBD
 *
 * @return {Promise<void>} Once it has rendered.
 */
const start = () => act( async () => onReady() );
const managers = () => document.querySelectorAll( '#gatherpress-email-notification-manager' );

describe( 'editor startup', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		document.body.innerHTML = '';
		mockEditPost = null;
	} );

	it( 'shows the past-event notice and keeps it in step with the schedule', async () => {
		await start();

		expect( hasEventPastNotice ).toHaveBeenCalledTimes( 1 );
		expect( watchEventPast ).toHaveBeenCalledTimes( 1 );
		expect( watchOccurrenceSaveRefusal ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'watches for changes to email about, once', async () => {
		await start();
		expect( managers() ).toHaveLength( 1 );
		expect( managers()[ 0 ].textContent ).toBe( 'Email notices' );
		expect( managers()[ 0 ].style.display ).toBe( 'none' );

		await start();
		expect( managers() ).toHaveLength( 1 );
	} );

	it.each( [
		[ 'opens the sidebar when it is closed', false, 1 ],
		[ 'leaves an open sidebar alone', true, 0 ],
	] )( '%s', async ( _, isOpen, times ) => {
		mockEditPost = { isEditorSidebarOpened: () => isOpen, openGeneralSidebar: jest.fn() };
		await start();

		expect( mockEditPost.openGeneralSidebar ).toHaveBeenCalledTimes( times );
	} );
} );
