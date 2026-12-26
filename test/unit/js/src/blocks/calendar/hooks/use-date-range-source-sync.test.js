/**
 * External dependencies.
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { renderHook } from '@testing-library/react';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

jest.mock( '@src/helpers/event', () => ( {
	usePostTypeSupports: jest.fn(),
} ) );

jest.mock( '@src/blocks/calendar/hooks/use-source-post-dates', () => ( {
	useSourcePostDates: jest.fn( () => ( {
		hasPost: false,
		startDate: '',
		endDate: '',
		effectivePostId: 0,
	} ) ),
} ) );

/**
 * WordPress dependencies.
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies.
 */
import { usePostTypeSupports } from '@src/helpers/event';
import { useDateRangeSourceSync } from '@src/blocks/calendar/hooks/use-date-range-source-sync';
import { useSourcePostDates } from '@src/blocks/calendar/hooks/use-source-post-dates';

/**
 * Give the post type of the editor a load state and an event date support.
 *
 * @param {Object}  state
 * @param {boolean} state.resolved   Whether the post type has loaded.
 * @param {boolean} state.supported  Whether the post type supports event dates.
 * @param {string}  state.editorType Post type that the editor edits.
 *
 * @return {jest.Mock} The hasFinishedResolution mock.
 */
const givePostType = ( { resolved, supported, editorType = 'page' } ) => {
	const hasFinishedResolution = jest.fn( () => resolved );

	useSelect.mockImplementation( ( callback ) =>
		callback( ( storeName ) =>
			'core/editor' === storeName
				? { getCurrentPostType: () => editorType }
				: { hasFinishedResolution },
		),
	);
	usePostTypeSupports.mockReturnValue( supported );

	return hasFinishedResolution;
};

/**
 * Render the hook for a calendar with the "Current" date source.
 *
 * @param {Object} context Block context.
 *
 * @return {jest.Mock} The setAttributes mock.
 */
const renderCurrentSource = ( context = { postType: 'gatherpress_event' } ) => {
	const setAttributes = jest.fn();

	renderHook( () =>
		useDateRangeSourceSync( {
			attributes: { dateRangeSource: 'context' },
			setAttributes,
			context,
			startOfWeek: 1,
		} ),
	);

	return setAttributes;
};

describe( 'useDateRangeSourceSync', () => {
	beforeEach( () => {
		useSelect.mockReset();
		usePostTypeSupports.mockReset();
	} );

	it( 'keeps the "Current" source while the post type loads', () => {
		const hasFinishedResolution = givePostType( {
			resolved: false,
			supported: false,
		} );

		expect( renderCurrentSource() ).not.toHaveBeenCalled();
		expect( hasFinishedResolution ).toHaveBeenCalledWith( 'getPostType', [
			'gatherpress_event',
		] );
	} );

	it( 'resets the "Current" source when the loaded post type has no event dates', () => {
		givePostType( { resolved: true, supported: false } );

		expect( renderCurrentSource() ).toHaveBeenCalledWith( {
			dateRangeSource: 'default',
		} );
	} );

	it( 'keeps the "Current" source when the post type has event dates', () => {
		givePostType( { resolved: true, supported: true } );

		expect( renderCurrentSource() ).not.toHaveBeenCalled();
	} );

	it( 'checks the post type of the editor when the block context has none', () => {
		const hasFinishedResolution = givePostType( {
			resolved: false,
			supported: false,
			editorType: 'wp_template',
		} );

		renderCurrentSource( {} );

		expect( hasFinishedResolution ).toHaveBeenCalledWith( 'getPostType', [
			'wp_template',
		] );
	} );

	describe( 'with an event to follow', () => {
		const setAttributes = jest.fn();
		const event = ( startDate, endDate, effectivePostId = 5 ) => ( { hasPost: true, startDate, endDate, effectivePostId } );

		/**
		 * Render the hook for a calendar that follows an event.
		 *
		 * @param {Object} attributes The calendar's attributes.
		 * @param {Object} dates      The event's dates.
		 *
		 * @return {Object} The render result.
		 */
		const follow = ( attributes, dates ) => {
			useSourcePostDates.mockReturnValue( dates );

			return renderHook( ( props ) =>
				useDateRangeSourceSync( {
					attributes: { dateRangeSource: 'selected', postId: 5, ...props },
					setAttributes,
					context: {},
					startOfWeek: 1,
				} ), { initialProps: attributes } );
		};

		beforeEach( () => {
			setAttributes.mockClear();
			givePostType( { resolved: true, supported: true } );
		} );

		it( 'shows the days the event takes, and saves them', () => {
			const { result } = follow(
				{ viewType: 'day', unitCount: 1, selectedDate: '2027-01-01', dateModifier: 2 },
				event( '2027-03-01', '2027-03-03' ),
			);

			expect( result.current ).toMatchObject( {
				hasPostDates: true,
				effectiveUnitCount: 3,
				effectiveSelectedDate: '2027-03-01',
				effectiveDateModifier: 0,
			} );
			expect( setAttributes.mock.calls ).toEqual( [ [ { unitCount: 3, selectedDate: '2027-03-01', dateModifier: 0 } ] ] );
		} );

		it( 'changes nothing when the calendar already shows the event', () => {
			follow( { selectedDate: '2027-03-01' }, event( '2027-03-01', '2027-03-03' ) );

			expect( setAttributes ).not.toHaveBeenCalled();
		} );

		it.each( [
			[ 'day', '2027-04-03' ],
			[ 'week', '2027-04-20' ],
			[ 'month', '2027-06-30' ],
		] )( 'switches to the %s view for another event that ends %s', ( viewType, endDate ) => {
			const start = 'month' === viewType ? 'day' : 'month';
			const { rerender } = follow( { viewType: start, selectedDate: '2027-04-01' }, event( '2027-04-01', endDate ) );

			// The calendar opens with the view it was saved with.
			expect( setAttributes ).not.toHaveBeenCalledWith( { viewType } );

			useSourcePostDates.mockReturnValue( event( '2027-04-01', endDate, 6 ) );
			rerender( { viewType: start, selectedDate: '2027-04-01' } );
			expect( setAttributes ).toHaveBeenCalledWith( { viewType } );

			// Once, so the organizer can choose another view.
			setAttributes.mockClear();
			rerender( { viewType: 'week' === start ? 'day' : start, selectedDate: '2027-04-01' } );
			expect( setAttributes ).not.toHaveBeenCalledWith( { viewType } );
		} );

		it( 'keeps a view that already suits another event', () => {
			const { rerender } = follow( { viewType: 'month', selectedDate: '2027-04-01' }, event( '2027-04-01', '2027-06-30' ) );

			useSourcePostDates.mockReturnValue( event( '2027-04-01', '2027-06-30', 6 ) );
			rerender( { viewType: 'month', selectedDate: '2027-04-01' } );

			expect( setAttributes ).not.toHaveBeenCalledWith( expect.objectContaining( { viewType: expect.anything() } ) );
		} );
	} );

	it( 'follows the current date without a source or a post type', () => {
		givePostType( { resolved: false, supported: false, editorType: '' } );
		useSourcePostDates.mockReturnValue( { hasPost: false, startDate: '', endDate: '', effectivePostId: 0 } );

		const { result } = renderHook( () =>
			useDateRangeSourceSync( { attributes: {}, setAttributes: jest.fn(), context: {}, startOfWeek: 1 } ),
		);

		expect( result.current ).toMatchObject( { hasPostDates: false, effectiveUnitCount: 1, effectiveSelectedDate: '' } );
	} );
} );
