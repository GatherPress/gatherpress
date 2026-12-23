/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { hasEventPastNotice, watchEventPast } from '@src/helpers/event';
import { watchOccurrenceSaveRefusal } from '@src/supports/occurrence-save-refusal';

jest.mock( '@wordpress/dom-ready', () => ( callback ) => callback() );

jest.mock( '@wordpress/data', () => ( {
	select: () => null,
	dispatch: () => null,
} ) );

jest.mock( '@src/helpers/event', () => ( {
	hasEventPastNotice: jest.fn(),
	watchEventPast: jest.fn(),
} ) );

jest.mock( '@src/components/EmailNotificationManager', () => () => null );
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

describe( 'editor startup', () => {
	it( 'shows the past-event notice and keeps it in step with the schedule', () => {
		global.wp = {
			element: {
				createRoot: () => ( { render: jest.fn() } ),
				createElement: jest.fn(),
			},
		};

		require( '@src/editor' );

		expect( hasEventPastNotice ).toHaveBeenCalledTimes( 1 );
		expect( watchEventPast ).toHaveBeenCalledTimes( 1 );
		expect( watchOccurrenceSaveRefusal ).toHaveBeenCalledTimes( 1 );
	} );
} );
