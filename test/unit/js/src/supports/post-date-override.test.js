/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { createEvent, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { addEventDate, withEventDate } from '@src/supports/post-date-override';
import { getFromSettings } from '@src/helpers/editor-settings';

/**
 * The post being edited, and whether the posts have loaded.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = {};

/**
 * The saved events.
 *
 * @since TBD
 * @type {Object<number, Object>}
 */
const mockEvents = {
	20: {
		status: 'publish',
		meta: {
			gatherpress_datetime_start: '2027-07-04 10:00:00',
			gatherpress_datetime_end: '2027-07-04 12:00:00',
			gatherpress_timezone: 'America/New_York',
		},
	},
	30: {
		status: 'publish',
		meta: {
			gatherpress_datetime_start: '2027-06-01 00:00:00',
			gatherpress_datetime_end: '2027-06-01 23:59:59',
			gatherpress_timezone: 'America/New_York',
			gatherpress_is_all_day: true,
			gatherpress_show_timezone: 'never',
		},
	},
	40: { status: 'publish', meta: {} },
};

jest.mock( '@wordpress/data', () => {
	const select = ( store ) => ( {
		core: {
			getEntityRecord: ( kind, type, id ) => mockEvents[ id ],
			getPostType: ( slug ) => ( {
				supports: 'gatherpress_event' === slug ? { 'gatherpress-event-date': true } : {},
			} ),
			hasFinishedResolution: () => mockState.hasLoaded,
		},
		'core/editor': {
			getCurrentPostId: () => mockState.postId,
			getCurrentPostType: () => mockState.postType,
			getEditedPostAttribute: () => undefined,
		},
		'gatherpress/datetime': {
			getDateTimeStart: () => '2027-01-02 09:00:00',
			getDateTimeEnd: () => '2027-01-02 10:00:00',
			getTimezone: () => 'America/New_York',
		},
	}[ store ] );

	return { select, useSelect: ( callback ) => callback( select ) };
} );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	AlignmentControl: ( { value, onChange } ) => (
		<button aria-label={ `Align, now ${ value }` } onClick={ () => onChange( 'right' ) } />
	),
	BlockControls: ( { children } ) => children,
	InspectorControls: ( { children } ) => <aside>{ children }</aside>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'block' } ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	Spinner: () => <span>Loading</span>,
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ ( event ) => onChange( event.target.checked ) } />
	),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( name ) =>
		( {
			nonTimeFormatChars: [ 'd', 'D', 'j', 'S', 'l', 'F', 'm', 'M', 'n', 'Y', 'P', 'T', ',' ],
			timeFormatChars: [ 'g', 'G', 'h', 'H', 'i', 's', 'a', 'A' ],
		} )[ name ],
	getFromSettings: jest.fn(),
} ) );

const Edit = withEventDate( () => 'Own date' );
const boundTo = ( field, source = 'core/post-data' ) => ( {
	metadata: { bindings: { datetime: { source, args: { field } } } },
} );
const PUBLISH_DATE = boundTo( 'date' );
const EVENT = { postId: 20, postType: 'gatherpress_event', queryId: 1 };

/**
 * The text a Date block shows.
 *
 * @since TBD
 *
 * @param {Object} context    The block's context.
 * @param {Object} attributes The block's attributes.
 *
 * @return {string} The text.
 */
const shown = ( context, attributes = PUBLISH_DATE ) => {
	const { container, unmount } = render( <Edit context={ context } attributes={ attributes } /> );
	const { textContent } = container;

	unmount();

	return textContent;
};

/**
 * Changes the site's settings.
 *
 * @since TBD
 *
 * @param {Object} changes The settings to change.
 *
 * @return {void}
 */
const setSettings = ( changes = {} ) => {
	const settings = {
		dateFormat: 'F j, Y',
		timeFormat: 'g:i a',
		showTimezone: true,
		useEventDateForPublish: true,
		...changes,
	};

	getFromSettings.mockImplementation( ( name ) => settings[ name ] );
};

beforeEach( () => {
	Object.assign( mockState, { postId: 1, postType: 'page', hasLoaded: true } );
	setSettings();
} );

describe( 'A Date block of an event, on a site showing event dates', () => {
	it( "shows the date of its list row's event", () => {
		expect( shown( EVENT ) ).toBe( 'July 4, 2027 10:00 am to 12:00 pm EDT' );
	} );

	it( "leaves out an all-day event's times, and the time zone where the event does", () => {
		expect( shown( { ...EVENT, postId: 30 } ) ).toBe( 'June 1, 2027' );
	} );

	it( 'follows the date of the event being edited, but not in a list', () => {
		Object.assign( mockState, { postId: 20, postType: 'gatherpress_event' } );

		expect( shown( { ...EVENT, queryId: undefined } ) ).toBe( 'January 2, 2027 9:00 am to 10:00 am EST' );
		expect( shown( EVENT ) ).toBe( 'July 4, 2027 10:00 am to 12:00 pm EDT' );
	} );

	it( "shows its row's own occurrence", () => {
		const occurrence = { post_id: 20, start: '2027-07-11 10:00:00', end: '2027-07-11 12:00:00' };

		expect( shown( { ...EVENT, 'gatherpress/occurrence': occurrence } ) ).toBe(
			'July 11, 2027 10:00 am to 12:00 pm EDT',
		);
	} );

	it( 'shows neither date while the event loads', () => {
		mockState.hasLoaded = false;

		expect( shown( EVENT ) ).toBe( 'Loading' );
	} );

	it( 'keeps its link and alignment', () => {
		render( <Edit context={ EVENT } attributes={ { ...PUBLISH_DATE, isLink: true, textAlign: 'center' } } /> );

		const link = screen.getByRole( 'link', { name: /^July 4/ } );
		const click = createEvent.click( link );

		// Following it would leave the editor.
		fireEvent( link, click );
		expect( click.defaultPrevented ).toBe( true );
		expect( screen.getByTestId( 'block' ).className ).toBe( 'has-text-align-center' );
	} );

	it( 'can be linked to the event, or not', () => {
		const setAttributes = jest.fn();
		const { rerender } = render( <Edit context={ EVENT } attributes={ PUBLISH_DATE } setAttributes={ setAttributes } /> );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Link to event', checked: false } ) );
		expect( setAttributes ).toHaveBeenLastCalledWith( { isLink: true } );

		rerender( <Edit context={ EVENT } attributes={ { ...PUBLISH_DATE, isLink: true } } setAttributes={ setAttributes } /> );
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Link to event', checked: true } ) );
		expect( setAttributes ).toHaveBeenLastCalledWith( { isLink: false } );
	} );

	it( 'can be aligned where the block has no other setting for it', () => {
		const setAttributes = jest.fn();
		const attributes = { textAlign: { type: 'string' } };
		const { edit: OldEdit } = addEventDate( { edit: () => null, attributes }, 'core/post-date' );
		const { rerender } = render( <Edit context={ EVENT } attributes={ PUBLISH_DATE } /> );

		expect( screen.queryByRole( 'button' ) ).toBeNull();

		rerender( <OldEdit context={ EVENT } attributes={ { ...PUBLISH_DATE, textAlign: 'center' } } setAttributes={ setAttributes } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Align, now center' } ) );
		expect( setAttributes ).toHaveBeenCalledWith( { textAlign: 'right' } );
	} );
} );

describe( 'A Date block keeps its own date', () => {
	it( 'when the site shows publish dates', () => {
		setSettings( { useEventDateForPublish: false } );

		expect( shown( EVENT ) ).toBe( 'Own date' );
	} );

	it( 'for a post, or an event without a date', () => {
		expect( shown( { postId: 1, postType: 'page' } ) ).toBe( 'Own date' );
		expect( shown( { ...EVENT, postId: 40 } ) ).toBe( 'Own date' );
	} );

	it.each( [
		[ 'the modified date', boundTo( 'modified' ) ],
		[ 'a date picked by hand', { datetime: '2027-05-01T12:00:00' } ],
		[ 'a date from another source', boundTo( 'date', 'core/post-meta' ) ],
		// WordPress's own edit gives it today's date, and the picker to change it.
		[ 'no date yet, as it was just added', {} ],
	] )( 'when it shows %s', ( what, attributes ) => {
		expect( shown( EVENT, attributes ) ).toBe( 'Own date' );
	} );

	it( "when it's picked by hand, in one occurrence's editor", () => {
		const occurrence = { post_id: 20, start: '2027-07-11 10:00:00', end: '2027-07-11 12:00:00' };

		expect(
			shown( { ...EVENT, 'gatherpress/occurrence': occurrence }, { datetime: '2027-05-01T12:00:00' } ),
		).toBe( 'Own date' );
	} );
} );

describe( 'addEventDate', () => {
	const edit = () => null;

	it( 'gives the Date block its row’s occurrence, and leaves other blocks alone', () => {
		const title = { edit };

		expect( addEventDate( title, 'core/post-title' ) ).toBe( title );

		const date = addEventDate( { edit, usesContext: [ 'postId' ] }, 'core/post-date' );

		expect( date.usesContext ).toEqual( [ 'postId', 'gatherpress/occurrence' ] );
		expect( date.edit ).not.toBe( edit );
		expect( addEventDate( { edit }, 'core/post-date' ).usesContext ).toEqual( [ 'gatherpress/occurrence' ] );
	} );
} );
