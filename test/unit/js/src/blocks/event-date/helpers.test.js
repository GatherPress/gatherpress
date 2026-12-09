/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';

jest.mock( '@src/helpers/event', () => ( {
	findEventPostById: jest.fn(),
} ) );

jest.mock( '@src/blocks/event-date/viewer-time', () => ( {
	getViewerTimeLabel: jest.fn( () => 'converted' ),
} ) );

/**
 * Internal dependencies
 */
import { findEventPostById } from '@src/helpers/event';
import { getViewerTimeLabel } from '@src/blocks/event-date/viewer-time';
import {
	getViewerTimeHelp,
	getViewerTimePreview,
	isTimezoneAppended,
	resolveEventDateData,
	rowOccurrence,
	selectRepeatPattern,
	showsRepeatByDefault,
	withOccurrence,
} from '@src/blocks/event-date/helpers';

/**
 * Regression coverage for #1733 — event-date block uses the live datetime
 * store for all blocks in an editor session, including query-loop instances
 * that should show their own contextual post's dates.
 *
 * resolveEventDateData is the selector body extracted from the edit.js
 * useSelect call so the routing logic can be tested without rendering the
 * full block component.
 */
describe( 'resolveEventDateData', () => {
	let mockDatetimeStore;
	let mockCoreStore;
	let mockSelect;
	let mockEditedMeta;

	beforeEach( () => {
		findEventPostById.mockReset();

		mockDatetimeStore = {
			getDateTimeStart: jest.fn( () => '2025-01-15 09:00:00' ),
			getDateTimeEnd: jest.fn( () => '2025-01-15 11:00:00' ),
			getTimezone: jest.fn( () => 'America/New_York' ),
		};

		mockCoreStore = {
			getPostType: jest.fn( () => ( {
				supports: { 'gatherpress-event-date': true },
			} ) ),
			hasFinishedResolution: jest.fn( () => true ),
			getEntityRecord: jest.fn( () => ( {
				status: 'publish',
				meta: {
					gatherpress_datetime_start: '2025-06-10 14:00:00',
					gatherpress_datetime_end: '2025-06-10 16:00:00',
					gatherpress_timezone: 'America/Chicago',
				},
			} ) ),
		};

		mockEditedMeta = {};

		mockSelect = jest.fn( ( store ) => {
			if ( 'gatherpress/datetime' === store ) {
				return mockDatetimeStore;
			}
			if ( 'core' === store ) {
				return mockCoreStore;
			}
			if ( 'core/editor' === store ) {
				return {
					getCurrentPostType: () => 'gatherpress_event',
					getCurrentPostId: () => 42,
					getEditedPostAttribute: () => mockEditedMeta,
				};
			}
			return {};
		} );
	} );

	describe( 'direct event editing (no query loop)', () => {
		it( 'reads from gatherpress/datetime store when editing a standalone event block', () => {
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				undefined,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-01-15 09:00:00' );
			expect( result.dateTimeEnd ).toBe( '2025-01-15 11:00:00' );
			expect( result.timezone ).toBe( 'America/New_York' );
			expect( result.isValidEvent ).toBe( true );
			expect( result.isLoading ).toBe( false );
		} );

		it( 'reads from gatherpress/datetime store when contextQueryId is undefined', () => {
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				undefined,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-01-15 09:00:00' );
		} );
	} );

	describe( 'inside a query loop (contextQueryId is a number)', () => {
		it( 'fetches from entity record instead of datetime store when queryId is 0', () => {
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				0,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).not.toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-06-10 14:00:00' );
			expect( result.timezone ).toBe( 'America/Chicago' );
		} );

		it( 'fetches from entity record instead of datetime store when queryId is a positive integer', () => {
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				1,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).not.toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-06-10 14:00:00' );
		} );

		it( 'returns isValidEvent false for an unpublished queried post', () => {
			mockCoreStore.getEntityRecord.mockReturnValue( {
				status: 'draft',
				meta: {
					gatherpress_datetime_start: '2025-06-10 14:00:00',
					gatherpress_datetime_end: '2025-06-10 16:00:00',
					gatherpress_timezone: 'UTC',
				},
			} );

			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				0,
				42,
				false,
			);

			expect( result.isValidEvent ).toBe( false );
		} );
	} );

	describe( 'inside a venue/source-context block (#1794)', () => {
		it( 'fetches the source post entity record, not the edited event datetime store, when the venue context overrides postId/postType', () => {
			// A gatherpress/venue block with sourcePostType "gatherpress_production"
			// wraps its inner blocks in a context override: postId = production id,
			// postType = gatherpress_production. While editing an event, the nested
			// event-date block must show the production's date, not the host event's.
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_production',
				undefined,
				777,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).not.toHaveBeenCalled();
			expect( mockCoreStore.getEntityRecord ).toHaveBeenCalledWith(
				'postType',
				'gatherpress_production',
				777,
			);
			expect( result.dateTimeStart ).toBe( '2025-06-10 14:00:00' );
			expect( result.timezone ).toBe( 'America/Chicago' );
			expect( result.isValidEvent ).toBe( true );
		} );

		it( 'still uses the live datetime store for the host event-date block when its postId is the edited post', () => {
			// The event's own event-date block (postId === edited post id) keeps
			// live-updating from the datetime store, even though a sibling venue
			// block exists elsewhere in the content.
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				undefined,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-01-15 09:00:00' );
		} );
	} );

	describe( 'edge cases', () => {
		it( 'returns isValidEvent false when postId is null', () => {
			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				undefined,
				null,
				false,
			);

			expect( result.isValidEvent ).toBe( false );
			expect( result.isLoading ).toBe( false );
			expect( mockDatetimeStore.getDateTimeStart ).not.toHaveBeenCalled();
		} );

		it( 'returns isValidEvent false when post type does not support event-date', () => {
			mockCoreStore.getPostType.mockReturnValue( {
				supports: {},
			} );

			const result = resolveEventDateData(
				mockSelect,
				'post',
				0,
				42,
				false,
			);

			expect( result.isValidEvent ).toBe( false );
			expect( result.isLoading ).toBe( false );
		} );

		it( 'returns isValidEvent false and empty dates when entity record is null', () => {
			mockCoreStore.getEntityRecord.mockReturnValue( null );

			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				1,
				42,
				false,
			);

			expect( result.isValidEvent ).toBe( false );
			expect( result.dateTimeStart ).toBeUndefined();
			expect( result.dateTimeEnd ).toBeUndefined();
			expect( result.timezone ).toBeUndefined();
			expect( result.isLoading ).toBe( false );
		} );

		it( 'returns isLoading true while entity record resolution is pending', () => {
			mockCoreStore.hasFinishedResolution.mockReturnValue( false );

			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				1,
				42,
				false,
			);

			expect( result ).toEqual( {
				dateTimeStart: undefined,
				dateTimeEnd: undefined,
				timezone: undefined,
				isAllDay: false,
				timezonePreference: '',
				status: '',
				isLoading: true,
				isValidEvent: false,
			} );
		} );

		it( 'returns isValidEvent false when postId override target is not found', () => {
			mockCoreStore.getPostType.mockReturnValue( { supports: {} } );
			findEventPostById.mockReturnValue( null );

			const result = resolveEventDateData(
				mockSelect,
				'page',
				undefined,
				99,
				true,
			);

			expect( findEventPostById ).toHaveBeenCalledWith( mockSelect, 99 );
			expect( result ).toEqual( {
				dateTimeStart: undefined,
				dateTimeEnd: undefined,
				timezone: undefined,
				isAllDay: false,
				timezonePreference: '',
				status: '',
				isLoading: false,
				isValidEvent: false,
			} );
		} );

		it( 'resolves postId override target from non-event host when outside a query loop', () => {
			mockCoreStore.getPostType.mockReturnValue( { supports: {} } );
			findEventPostById.mockReturnValue( {
				meta: {
					gatherpress_datetime_start: '2025-08-01 10:00:00',
					gatherpress_datetime_end: '2025-08-01 12:00:00',
					gatherpress_timezone: 'Europe/London',
				},
			} );

			const result = resolveEventDateData(
				mockSelect,
				'page',
				undefined,
				99,
				true,
			);

			expect( findEventPostById ).toHaveBeenCalledWith( mockSelect, 99 );
			expect( result.dateTimeStart ).toBe( '2025-08-01 10:00:00' );
			expect( result.isValidEvent ).toBe( true );
			expect( result.isLoading ).toBe( false );
		} );

		it( 'falls back to editor post type when contextPostType is null', () => {
			const result = resolveEventDateData(
				mockSelect,
				null,
				undefined,
				42,
				false,
			);

			// Editor post type 'gatherpress_event' supports event-date, so
			// live-store path fires.
			expect( mockDatetimeStore.getDateTimeStart ).toHaveBeenCalled();
			expect( result.isValidEvent ).toBe( true );
		} );

		it( 'does not use datetime store in site editor even when contextPostType is an event type', () => {
			// In the site editor the editor document type is wp_template, not an
			// event. isDirectEditingEvent must check the editor type, not the
			// context type, so the live-store path is skipped correctly.
			mockSelect = jest.fn( ( store ) => {
				if ( 'gatherpress/datetime' === store ) {
					return mockDatetimeStore;
				}
				if ( 'core' === store ) {
					return {
						...mockCoreStore,
						getPostType: jest.fn( ( type ) => {
							if ( 'wp_template' === type ) {
								return { supports: {} };
							}
							return { supports: { 'gatherpress-event-date': true } };
						} ),
					};
				}
				if ( 'core/editor' === store ) {
					return { getCurrentPostType: () => 'wp_template' };
				}
				return {};
			} );

			const result = resolveEventDateData(
				mockSelect,
				'gatherpress_event',
				undefined,
				42,
				false,
			);

			expect( mockDatetimeStore.getDateTimeStart ).not.toHaveBeenCalled();
			expect( result.dateTimeStart ).toBe( '2025-06-10 14:00:00' );
		} );
	} );

	describe( 'all day', () => {
		it( 'reports the edited post as all day while it is being edited', () => {
			// From the edited meta rather than the saved record, so the block
			// follows the toggle as it is flipped.
			mockEditedMeta = { gatherpress_is_all_day: true };

			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', undefined, 42, false )
					.isAllDay,
			).toBe( true );
		} );

		it( 'reports a queried event as all day from its own record', () => {
			mockCoreStore.getEntityRecord = jest.fn( () => ( {
				status: 'publish',
				meta: {
					gatherpress_datetime_start: '2025-06-10 00:00:00',
					gatherpress_datetime_end: '2025-06-10 23:59:59',
					gatherpress_timezone: 'America/Chicago',
					gatherpress_is_all_day: true,
				},
			} ) );

			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', 1, 99, false ).isAllDay,
			).toBe( true );
		} );

		it( 'reports an override target as all day from its own record', () => {
			mockCoreStore.getPostType.mockReturnValue( { supports: {} } );
			findEventPostById.mockReturnValue( {
				meta: {
					gatherpress_datetime_start: '2025-06-10 00:00:00',
					gatherpress_datetime_end: '2025-06-10 23:59:59',
					gatherpress_timezone: 'Europe/London',
					gatherpress_is_all_day: true,
				},
			} );

			expect(
				resolveEventDateData( mockSelect, 'page', undefined, 99, true ).isAllDay,
			).toBe( true );
		} );
	} );

	describe( 'status', () => {
		it( 'reads the edited status while the event is being edited', () => {
			const editorSelect = ( store ) =>
				'core/editor' === store
					? {
						getCurrentPostType: () => 'gatherpress_event',
						getCurrentPostId: () => 42,
						getEditedPostAttribute: ( key ) =>
							'gatherpress_status' === key ? 'canceled' : mockEditedMeta,
					}
					: mockSelect( store );

			expect(
				resolveEventDateData( editorSelect, 'gatherpress_event', undefined, 42, false ).status,
			).toBe( 'canceled' );
		} );

		it( 'reads a queried event from its own record', () => {
			mockCoreStore.getEntityRecord = jest.fn( () => ( {
				status: 'publish',
				gatherpress_status: 'postponed',
				meta: {},
			} ) );

			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', 1, 99, false ).status,
			).toBe( 'postponed' );
		} );

		it( 'reads an override target from its own record', () => {
			mockCoreStore.getPostType.mockReturnValue( { supports: {} } );
			findEventPostById.mockReturnValue( { gatherpress_status: 'canceled', meta: {} } );

			expect(
				resolveEventDateData( mockSelect, 'page', undefined, 99, true ).status,
			).toBe( 'canceled' );
		} );

		it( 'reports no status when the record has none', () => {
			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', 1, 99, false ).status,
			).toBe( '' );
		} );
	} );

	describe( 'timezone preference', () => {
		it( 'reads the edited post while it is being edited', () => {
			mockEditedMeta = { gatherpress_show_timezone: 'always' };

			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', undefined, 42, false )
					.timezonePreference,
			).toBe( 'always' );
		} );

		it( 'reads a queried event from its own record', () => {
			mockCoreStore.getEntityRecord = jest.fn( () => ( {
				status: 'publish',
				meta: {
					gatherpress_datetime_start: '2025-06-10 14:00:00',
					gatherpress_datetime_end: '2025-06-10 16:00:00',
					gatherpress_timezone: 'America/Chicago',
					gatherpress_show_timezone: 'never',
				},
			} ) );

			expect(
				resolveEventDateData( mockSelect, 'gatherpress_event', 1, 99, false )
					.timezonePreference,
			).toBe( 'never' );
		} );

		it( 'reads an override target from its own record', () => {
			mockCoreStore.getPostType.mockReturnValue( { supports: {} } );
			findEventPostById.mockReturnValue( {
				meta: {
					gatherpress_datetime_start: '2025-08-01 10:00:00',
					gatherpress_datetime_end: '2025-08-01 12:00:00',
					gatherpress_timezone: 'Europe/London',
					gatherpress_show_timezone: 'always',
				},
			} );

			expect(
				resolveEventDateData( mockSelect, 'page', undefined, 99, true )
					.timezonePreference,
			).toBe( 'always' );
		} );
	} );
} );

describe( 'isTimezoneAppended', () => {
	it( 'follows the event preference first', () => {
		expect( isTimezoneAppended( 'always', 'no', false ) ).toBe( true );
		expect( isTimezoneAppended( 'never', 'yes', true ) ).toBe( false );
	} );

	it( 'follows the block attribute, then the site setting', () => {
		expect( isTimezoneAppended( '', 'yes', false ) ).toBe( true );
		expect( isTimezoneAppended( '', 'no', true ) ).toBe( false );
		expect( isTimezoneAppended( '', '', true ) ).toBe( true );
		expect( isTimezoneAppended( '', '', undefined ) ).toBe( false );
	} );
} );

describe( 'getViewerTimeHelp', () => {
	it( 'explains why the toggle is disabled, or what it does', () => {
		expect( getViewerTimeHelp( { isAllDay: true, isTimezoneAppended: true } ) ).toBe(
			'All-day events do not show viewer local time.',
		);
		expect( getViewerTimeHelp( { isAllDay: false, isTimezoneAppended: false } ) ).toBe(
			'Time zone must be appended to show viewer local time.',
		);
		expect( getViewerTimeHelp( { isAllDay: false, isTimezoneAppended: true } ) ).toContain(
			'in a tooltip',
		);
	} );
} );

describe( 'getViewerTimePreview', () => {
	const args = {
		isEnabled: true,
		start: '2030-06-15 18:00:00',
		end: '2030-06-15 20:00:00',
		timezone: 'America/New_York',
		separator: '',
		isAllDay: false,
	};

	beforeEach( () => {
		getViewerTimeLabel.mockClear();
	} );

	it( 'is empty when the block shows no viewer time', () => {
		expect( getViewerTimePreview( { ...args, isEnabled: false } ) ).toBe( '' );
		expect( getViewerTimePreview( { ...args, isAllDay: true } ) ).toBe( '' );
		expect( getViewerTimeLabel ).not.toHaveBeenCalled();
	} );

	it( 'converts the shown times to GMT for the label', () => {
		expect( getViewerTimePreview( args ) ).toBe( 'converted' );
		expect( getViewerTimeLabel ).toHaveBeenCalledWith(
			expect.objectContaining( {
				startGmt: '2030-06-15 22:00:00',
				endGmt: '2030-06-16 00:00:00',
				eventTimezone: 'America/New_York',
				rangeFormat: '%1$s to %2$s your time',
				singleFormat: '%s your time',
			} ),
		);
	} );

	it( 'leaves out a time the block does not show, and uses the block separator', () => {
		getViewerTimePreview( { ...args, end: null, separator: 'until' } );

		expect( getViewerTimeLabel ).toHaveBeenCalledWith(
			expect.objectContaining( {
				endGmt: '',
				rangeFormat: '%1$s until %2$s your time',
			} ),
		);
	} );
} );

describe( 'selectRepeatPattern', () => {
	const pattern = { frequency: 'WEEKLY', weekdays: [ 'MO' ] };
	const select = ( edited, record ) => ( store ) => ( {
		'core/editor': {
			getCurrentPostId: () => 7,
			getCurrentPostType: () => 'gatherpress_event',
			getEditedPostAttribute: () => edited,
		},
		core: {
			getEntityRecord: () => record,
			getPostType: ( slug ) => ( {
				supports: { 'gatherpress-event-date': 'gatherpress_event' === slug },
			} ),
		},
	}[ store ] );

	it( 'is null without a post', () => {
		expect( selectRepeatPattern( select(), undefined, undefined, null ) ).toBeNull();
	} );

	it( 'reads the edited value for the event being edited', () => {
		expect( selectRepeatPattern( select( { pattern } ), undefined, undefined, 7 ) ).toBe( pattern );
		expect( selectRepeatPattern( select( undefined ), undefined, undefined, 7 ) ).toBeNull();
	} );

	it( 'reads the saved value for another event, such as a Query Loop row', () => {
		const record = { gatherpress_repeat: { pattern } };

		expect( selectRepeatPattern( select( null, record ), 'gatherpress_event', 3, 7 ) ).toBe( pattern );
		expect( selectRepeatPattern( select( null, record ), undefined, undefined, 9 ) ).toBe( pattern );
		expect( selectRepeatPattern( select( null, undefined ), undefined, 3, 9 ) ).toBeNull();
	} );

	it( 'finds the event an override on a page names, as the date does', () => {
		const lookup = select( null, undefined );

		findEventPostById.mockReturnValue( { gatherpress_repeat: { pattern } } );

		expect( selectRepeatPattern( lookup, 'page', undefined, 9, true ) ).toBe( pattern );
		expect( findEventPostById ).toHaveBeenCalledWith( lookup, 9 );

		// An override on an event host reads the record directly.
		findEventPostById.mockClear();

		expect( selectRepeatPattern( lookup, 'gatherpress_event', undefined, 9, true ) ).toBeNull();
		expect( findEventPostById ).not.toHaveBeenCalled();

		findEventPostById.mockReturnValue( null );

		expect( selectRepeatPattern( lookup, 'page', undefined, 9, true ) ).toBeNull();
	} );
} );

describe( 'showsRepeatByDefault', () => {
	// Parents nearest first, as getBlockParents( clientId, true ) returns them.
	const select = ( names ) => () => ( {
		getBlockParents: ( clientId, ascending ) => ( ascending ? Object.keys( names ) : [] ),
		getBlockName: ( id ) => names[ id ],
	} );

	it( 'is on outside a calendar', () => {
		expect( showsRepeatByDefault( select( { a: 'core/group' } ), 'x' ) ).toBe( true );
	} );

	it( 'is off in a calendar day cell', () => {
		expect(
			showsRepeatByDefault( select( { a: 'core/group', b: 'gatherpress/calendar-entries' } ), 'x' ),
		).toBe( false );
	} );

	it( 'is on in the entry\'s modal', () => {
		const names = { a: 'gatherpress/modal-content', b: 'gatherpress/modal', c: 'gatherpress/calendar-entries' };

		expect( showsRepeatByDefault( select( names ), 'x' ) ).toBe( true );
		expect( showsRepeatByDefault( select( { a: 'gatherpress/modal', b: 'gatherpress/calendar-entries' } ), 'x' ) ).toBe(
			true,
		);
	} );
} );

describe( 'withOccurrence', () => {
	const data = {
		dateTimeStart: '2026-12-02 18:00:00',
		dateTimeEnd: '2026-12-02 19:00:00',
		isAllDay: false,
		timezone: 'UTC',
		isValidEvent: true,
	};
	const occurrence = {
		post_id: 5,
		recurrence_id: '20261216',
		start: '2026-12-16 00:00:00',
		end: '2026-12-16 23:59:59',
		is_all_day: true,
		timezone: 'America/Los_Angeles',
	};

	it( 'keeps the event\'s date outside a dated row', () => {
		expect( withOccurrence( data, undefined, 5 ) ).toBe( data );
		expect( withOccurrence( data, {}, 5 ) ).toBe( data );
	} );

	it( 'keeps the date of another event than the row\'s', () => {
		expect( withOccurrence( data, occurrence, 9 ) ).toBe( data );
	} );

	it( 'shows the row\'s date', () => {
		expect( withOccurrence( data, occurrence, 5 ) ).toEqual( {
			dateTimeStart: '2026-12-16 00:00:00',
			dateTimeEnd: '2026-12-16 23:59:59',
			isAllDay: true,
			timezone: 'America/Los_Angeles',
			isValidEvent: true,
		} );
		expect( withOccurrence( data, { ...occurrence, timezone: undefined }, 5 ).timezone ).toBe( 'UTC' );
	} );
} );

describe( 'rowOccurrence', () => {
	const occurrence = { post_id: 5, start: '2026-12-16 18:00:00' };
	const context = { postId: 5, 'gatherpress/occurrence': occurrence };

	it( 'gives the row\'s date', () => {
		expect( rowOccurrence( context, {} ) ).toBe( occurrence );
		expect( rowOccurrence( context, undefined ) ).toBe( occurrence );
	} );

	it( 'gives a block that names its event no row date, even the row\'s own event', () => {
		expect( rowOccurrence( context, { postId: 5 } ) ).toBeUndefined();
		expect( rowOccurrence( context, { postId: 9 } ) ).toBeUndefined();
	} );

	it( 'gives nothing outside a row', () => {
		expect( rowOccurrence( undefined, {} ) ).toBeUndefined();
	} );
} );
