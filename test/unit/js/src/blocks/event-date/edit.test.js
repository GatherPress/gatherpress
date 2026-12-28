/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { render, fireEvent } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Mocks
 */
jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn( () => ( {
		dateTimeStart: '2026-08-01 18:00:00',
		dateTimeEnd: '2026-08-01 20:00:00',
		timezone: 'UTC',
		isLoading: false,
		isValidEvent: true,
		repeatByDefault: true,
	} ) ),
} ) );

jest.mock( '@wordpress/i18n', () => ( {
	__: ( text ) => text,
	_x: ( text ) => text,
	sprintf: ( text, ...args ) =>
		args.reduce( ( carry, arg ) => carry.replace( '%s', arg ), text ),
} ) );

// The real getSettings(), for the weekday names the repeat summary reads.
jest.mock( '@wordpress/date', () => ( {
	...jest.requireActual( '@wordpress/date' ),
	dateI18n: jest.fn( ( dateFormat ) => `rendered(${ dateFormat })` ),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: jest.fn( () => ( {} ) ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
	// What core's ExternalLink renders, so the test sees what the link does.
	ExternalLink: ( { href, children } ) => (
		<a href={ href } target="_blank" rel="external noreferrer noopener">
			{ children }
			<span aria-label="(opens in a new tab)">&#8599;</span>
		</a>
	),
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RadioControl: () => null,
	Spinner: () => <div>spinner</div>,
	// Rendered rather than stubbed so the separator control's value and
	// placeholder can be asserted. aria-label rather than a wrapping <label>,
	// which getByLabelText reads just the same without tripping
	// jsx-a11y/label-has-associated-control on a mock.
	TextControl: ( { label, value, placeholder, onChange } ) => (
		<input
			type="text"
			aria-label={ label }
			value={ value }
			placeholder={ placeholder }
			onChange={ ( event ) => onChange( event.target.value ) }
		/>
	),
	ToggleControl: ( { label, help, checked, onChange, disabled } ) => (
		<>
			<button
				aria-pressed={ checked }
				disabled={ disabled }
				onClick={ () => ! disabled && onChange( ! checked ) }
			>
				{ label }
			</button>
			{ help && <p>{ help }</p> }
		</>
	),
	ToolbarButton: ( { text } ) => <button>{ text }</button>,
	ToolbarGroup: ( { children } ) => <div>{ children }</div>,
} ) );

jest.mock( '@src/components/DateTimeRange', () => () => null );

// Covered on its own in `components/FormatControl.test.js`; here it would
// only pull `SelectControl` into the components mock for no gain.
jest.mock( '@src/components/FormatControl', () => () => null );

const mockSettings = {
	dateFormat: 'F j, Y',
	timeFormat: 'g:i a',
	showTimezone: false,
	showViewerTimezone: true,
};

let mockConfig = {};

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) => mockConfig[ key ],
	getFromSettings: ( key ) => mockSettings[ key ],
} ) );

jest.mock( '@src/helpers/event', () => ( {
	isEventPostType: () => false,
	DISABLED_FIELD_OPACITY: 0.5,
} ) );

jest.mock( '@src/helpers/editor', () => ( {
	isInFSETemplate: () => false,
} ) );

jest.mock( '@src/helpers/datetime', () => {
	const actualMoment = jest.requireActual( 'moment' );

	return {
		convertPHPToMomentFormat: () => 'YYYY-MM-DD HH:mm',
		createMomentWithTimezone: ( dateTime ) => actualMoment( dateTime ),
		getTimezone: () => 'UTC',
		getUtcOffset: () => '',
		isManualOffset: () => false,
		removeNonTimePHPFormatChars: ( format ) => format,
		removeTimePHPFormatChars: ( format ) => format,
	};
} );

// Only the data selector is stubbed: the viewer time helpers run for real, so
// the preview and the toggle are tested as the editor renders them.
jest.mock( '@src/blocks/event-date/helpers', () => ( {
	...jest.requireActual( '@src/blocks/event-date/helpers' ),
	resolveEventDateData: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/event-date/edit';
import { resolveEventDateData } from '@src/blocks/event-date/helpers';

const baseAttributes = {
	displayType: 'both',
	isLink: false,
	startDateFormat: '',
	endDateFormat: '',
	separator: 'to',
	showTimezone: '',
};

const renderEdit = ( attributes = {}, setAttributes = jest.fn() ) =>
	render(
		<Edit
			attributes={ { ...baseAttributes, ...attributes } }
			setAttributes={ setAttributes }
			context={ {} }
		/>,
	);

describe( 'Event Date Edit isLink', () => {
	it( 'renders the datetime without a link by default', () => {
		const { container } = renderEdit();

		expect(
			container.querySelector( 'a[href="#gatherpress-event-date-pseudo-link"]' ),
		).toBeNull();
	} );

	it( 'wraps the datetime in a pseudo-link when isLink is set', () => {
		const { container } = renderEdit( { isLink: true } );

		const anchor = container.querySelector(
			'a[href="#gatherpress-event-date-pseudo-link"]',
		);

		expect( anchor ).not.toBeNull();
		expect( anchor.textContent ).not.toBe( '' );
	} );

	it( 'prevents navigation when the pseudo-link is clicked', () => {
		const { container } = renderEdit( { isLink: true } );

		const anchor = container.querySelector(
			'a[href="#gatherpress-event-date-pseudo-link"]',
		);

		// fireEvent returns false when preventDefault was called.
		expect( fireEvent.click( anchor ) ).toBe( false );
	} );

	it( 'toggles the isLink attribute from the Link to event control', () => {
		const setAttributes = jest.fn();
		const { getByText } = renderEdit( {}, setAttributes );

		fireEvent.click( getByText( 'Link to event' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { isLink: true } );
	} );

	it( 'toggles the isLink attribute back off', () => {
		const setAttributes = jest.fn();
		const { getByText } = renderEdit( { isLink: true }, setAttributes );

		fireEvent.click( getByText( 'Link to event' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { isLink: false } );
	} );

	it( 'describes what the Link to event toggle does', () => {
		const { getByText } = renderEdit();

		expect(
			getByText( 'Make the date a link to the event page.' ),
		).toBeInTheDocument();
	} );
} );

describe( 'Event Date Edit displayType', () => {
	it( 'reads an empty displayType as both, the way render.php does', () => {
		// Unreachable through the UI, since block.json defaults displayType to
		// "both", but hand-authored and migrated markup can carry the empty
		// string. `Event::get_display_datetime()` renders a full range for it,
		// so the editor has to preview one or the author is shown something no
		// viewer will get.
		const { container } = renderEdit( { displayType: '' } );

		expect( container.textContent ).toContain(
			'2026-08-01 18:00 to 2026-08-01 20:00',
		);
	} );
} );

describe( 'Event Date Edit showViewerTime', () => {
	it( 'renders the toggle disabled when timezone is not appended', () => {
		const { getByText } = renderEdit( { showTimezone: 'no' } );
		const toggle = getByText( 'Show viewer local time' );

		expect( toggle ).toBeDefined();
		expect( toggle.hasAttribute( 'disabled' ) ).toBe( true );
	} );

	it( 'renders the toggle enabled when timezone is appended', () => {
		const setAttributes = jest.fn();
		const { getByText } = renderEdit(
			{ showTimezone: 'yes', showViewerTime: false },
			setAttributes,
		);
		const toggle = getByText( 'Show viewer local time' );

		expect( toggle.hasAttribute( 'disabled' ) ).toBe( false );
		fireEvent.click( toggle );
		expect( setAttributes ).toHaveBeenCalledWith( { showViewerTime: true } );
	} );

	it( 'renders the toggle disabled when event is all day', () => {
		useSelect.mockReturnValueOnce( {
			dateTimeStart: '2026-08-01 00:00:00',
			dateTimeEnd: '2026-08-01 23:59:59',
			timezone: 'UTC',
			isAllDay: true,
			isLoading: false,
			isValidEvent: true,
		} );

		const { getByText } = renderEdit( { showTimezone: 'yes' } );
		const toggle = getByText( 'Show viewer local time' );

		expect( toggle.hasAttribute( 'disabled' ) ).toBe( true );
		expect(
			getByText( 'All-day events do not show viewer local time.' ),
		).toBeInTheDocument();
	} );

	it( 'does not render the toggle when showViewerTimezone is disabled globally', () => {
		mockSettings.showViewerTimezone = false;
		const { queryByText } = renderEdit( { showTimezone: 'yes' } );

		expect( queryByText( 'Show viewer local time' ) ).toBeNull();
		mockSettings.showViewerTimezone = true;
	} );
} );

describe( 'Event Date Edit documentation link', () => {
	it( 'opens the formatting documentation in a new tab and says so', () => {
		const { getByRole } = renderEdit();
		const link = getByRole( 'link', {
			name: /Date\/time formatting documentation/,
		} );

		expect( link.getAttribute( 'href' ) ).toBe(
			'https://wordpress.org/documentation/article/customize-date-and-time-format/',
		);
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
		expect( link.getAttribute( 'rel' ) ).toContain( 'noopener' );
		expect(
			getByRole( 'link', { name: /opens in a new tab/ } ),
		).toBe( link );
	} );
} );

describe( 'Event Date Edit separator control', () => {
	it( 'offers the localized default as a placeholder when unset', () => {
		mockConfig = {};
		const { getByLabelText } = renderEdit( { separator: '' } );
		const input = getByLabelText( 'Separator' );

		expect( input ).toHaveValue( '' );
		expect( input ).toHaveAttribute( 'placeholder', 'to' );
	} );

	it( 'offers the filtered datetimeSeparator from config as a placeholder when unset', () => {
		mockConfig = { datetimeSeparator: ' - ' };
		const { getByLabelText } = renderEdit( { separator: '' } );
		const input = getByLabelText( 'Separator' );

		expect( input ).toHaveValue( '' );
		expect( input ).toHaveAttribute( 'placeholder', ' - ' );
	} );

	it( 'leaves the placeholder empty when the filtered datetimeSeparator is empty', () => {
		mockConfig = { datetimeSeparator: '' };
		const { getByLabelText } = renderEdit( { separator: '' } );

		expect( getByLabelText( 'Separator' ) ).toHaveAttribute( 'placeholder', '' );
	} );

	it( 'shows a custom separator as it was saved', () => {
		const { getByLabelText } = renderEdit( { separator: 'UNTIL' } );

		expect( getByLabelText( 'Separator' ) ).toHaveValue( 'UNTIL' );
	} );

	it( 'reports what is typed into the separator field', () => {
		const setAttributes = jest.fn();
		const { getByLabelText } = renderEdit( { separator: '' }, setAttributes );

		fireEvent.change( getByLabelText( 'Separator' ), {
			target: { value: 'bis' },
		} );

		expect( setAttributes ).toHaveBeenCalledWith( { separator: 'bis' } );
	} );
} );

describe( 'Event Date Edit display rendering', () => {
	// The date line on its own. With isLink on it is the only text inside the
	// pseudo-link, so labels elsewhere in the block can't satisfy a match.
	const dateLine = ( attributes ) =>
		renderEdit( { isLink: true, ...attributes } ).container.querySelector(
			'a[href="#gatherpress-event-date-pseudo-link"]',
		).textContent;

	it( 'renders the default separator when separator attribute is empty', () => {
		mockConfig = {};

		expect( dateLine( { separator: '' } ) ).toBe(
			'2026-08-01 18:00 to 2026-08-01 20:00',
		);
	} );

	it( 'renders the filtered datetimeSeparator from config when separator attribute is empty', () => {
		mockConfig = { datetimeSeparator: '-' };

		expect( dateLine( { separator: '' } ) ).toBe(
			'2026-08-01 18:00 - 2026-08-01 20:00',
		);
	} );

	it( 'renders no separator when the filtered datetimeSeparator is empty', () => {
		mockConfig = { datetimeSeparator: '' };

		expect( dateLine( { separator: '' } ) ).toBe(
			'2026-08-01 18:00 2026-08-01 20:00',
		);
	} );

	it( 'renders the custom separator when separator attribute is specified', () => {
		mockConfig = { datetimeSeparator: '-' };

		expect( dateLine( { separator: 'until' } ) ).toBe(
			'2026-08-01 18:00 until 2026-08-01 20:00',
		);
	} );
} );

describe( 'Event Date Edit status', () => {
	const eventData = {
		dateTimeStart: '2026-08-01 18:00:00',
		dateTimeEnd: '2026-08-01 20:00:00',
		timezone: 'UTC',
		isLoading: false,
		isValidEvent: true,
	};

	it( 'marks a canceled date the way the frontend does', () => {
		mockConfig = {
			eventStatuses: {
				scheduled: { label: 'Scheduled' },
				canceled: { label: 'Canceled', strike_date: true },
			},
		};
		useSelect.mockReturnValueOnce( { ...eventData, status: 'canceled' } );

		renderEdit();

		expect( useBlockProps ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				className: 'gatherpress-event-date--is-canceled gatherpress-event-date--is-struck',
			} ),
		);
	} );

	it( 'leaves a date uncrossed when its status does not strike it', () => {
		mockConfig = {
			eventStatuses: {
				scheduled: { label: 'Scheduled' },
				tentative: { label: 'Tentative' },
			},
		};
		useSelect.mockReturnValueOnce( { ...eventData, status: 'tentative' } );

		renderEdit();

		expect( useBlockProps ).toHaveBeenLastCalledWith(
			expect.objectContaining( { className: 'gatherpress-event-date--is-tentative' } ),
		);
	} );

	it( 'leaves a scheduled date unmarked', () => {
		mockConfig = {};
		useSelect.mockReturnValueOnce( { ...eventData, status: 'scheduled' } );

		renderEdit();

		expect( useBlockProps ).toHaveBeenLastCalledWith(
			expect.objectContaining( { className: undefined } ),
		);
	} );
} );

describe( 'Event Date Edit showRepeat', () => {
	const repeating = {
		dateTimeStart: '2026-08-03 18:00:00',
		dateTimeEnd: '2026-08-03 20:00:00',
		timezone: 'UTC',
		isLoading: false,
		isValidEvent: true,
		repeatPattern: { frequency: 'WEEKLY', interval: 1, weekdays: [ 'MO' ], ends_on: null },
		repeatByDefault: true,
	};

	it( 'shows how a repeating event repeats under its occurrence', () => {
		useSelect.mockReturnValueOnce( repeating );

		const { container, getByText } = renderEdit();
		const repeat = getByText( 'Every week on Monday.' );

		expect( repeat ).toHaveClass( 'gatherpress-event-date__repeat' );

		// Apart from the date and time, which a canceled occurrence strikes.
		expect( container.querySelector( '.gatherpress-event-date__datetime' ) ).not.toContainElement( repeat );
	} );

	it( 'hides it when the block turns it off', () => {
		useSelect.mockReturnValueOnce( repeating );

		const { queryByText } = renderEdit( { showRepeat: false } );

		expect( queryByText( 'Every week on Monday.' ) ).not.toBeInTheDocument();
	} );

	it( 'follows a calendar cell\'s default when unset, and saves true when turned on', () => {
		const setAttributes = jest.fn();

		useSelect.mockReturnValueOnce( { ...repeating, repeatByDefault: false } );

		const { queryByText, getByText } = renderEdit( {}, setAttributes );
		const toggle = getByText( 'Show repeat schedule' );

		expect( queryByText( 'Every week on Monday.' ) ).not.toBeInTheDocument();
		expect( toggle ).toHaveAttribute( 'aria-pressed', 'false' );

		fireEvent.click( toggle );

		expect( setAttributes ).toHaveBeenCalledWith( { showRepeat: true } );
	} );

	it( 'shows it in a calendar cell that turns it on', () => {
		useSelect.mockReturnValueOnce( { ...repeating, repeatByDefault: false } );

		const { getByText } = renderEdit( { showRepeat: true } );

		expect( getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
	} );

	it( 'shows nothing for an event that doesn\'t repeat', () => {
		const { container } = renderEdit();

		expect( container.querySelector( '.gatherpress-event-date__repeat' ) ).toBeNull();
	} );

	it( 'selects the occurrences and the repeat pattern together', () => {
		const blockEditor = { getBlockParents: () => [], getBlockName: () => null };

		resolveEventDateData.mockReturnValueOnce( { ...repeating, repeatPattern: undefined } );
		useSelect.mockImplementationOnce(
			( selector ) => selector( ( store ) => ( 'core/block-editor' === store ? blockEditor : {} ) ),
		);

		const { container } = renderEdit();

		expect( resolveEventDateData ).toHaveBeenCalled();
		expect( container.querySelector( '.gatherpress-event-date__repeat' ) ).toBeNull();
	} );

	it( 'shows the pattern the store holds for a Query Loop row', () => {
		const record = { gatherpress_repeat: { pattern: repeating.repeatPattern } };
		const stores = {
			'core/block-editor': { getBlockParents: () => [], getBlockName: () => null },
			'core/editor': { getCurrentPostId: () => 1, getCurrentPostType: () => 'page' },
			core: {
				getEntityRecord: () => record,
				getPostType: () => ( { supports: { 'gatherpress-event-date': true } } ),
			},
		};

		resolveEventDateData.mockReturnValueOnce( { ...repeating, repeatPattern: undefined } );
		useSelect.mockImplementationOnce( ( selector ) => selector( ( store ) => stores[ store ] ) );

		const { getByText } = render(
			<Edit
				attributes={ baseAttributes }
				setAttributes={ jest.fn() }
				context={ { postId: 7, postType: 'gatherpress_event', queryId: 1 } }
			/>,
		);

		expect( getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
	} );

	it( 'toggles the showRepeat attribute', () => {
		const setAttributes = jest.fn();
		const { getByText } = renderEdit( {}, setAttributes );

		fireEvent.click( getByText( 'Show repeat schedule' ) );
		expect( setAttributes ).toHaveBeenCalledWith( { showRepeat: false } );
	} );
} );

describe( 'Event Date Edit in a row for one occurrence', () => {
	const occurrence = {
		post_id: 5,
		recurrence_id: '20261216T180000',
		start: '2026-12-16 18:00:00',
		end: '2026-12-16 19:00:00',
		is_all_day: false,
		timezone: 'UTC',
	};
	const renderInRow = ( context, attributes = {} ) =>
		render(
			<Edit
				attributes={ { ...baseAttributes, ...attributes } }
				setAttributes={ jest.fn() }
				context={ context }
			/>,
		);

	it( 'shows the row\'s occurrence for the row\'s event', () => {
		const { container } = renderInRow( { postId: 5, 'gatherpress/occurrence': occurrence } );

		expect( container.textContent ).toContain( '2026-12-16 18:00 to 2026-12-16 19:00' );
	} );

	it( 'shows the row\'s occurrence when the block names the row\'s event, as the server does', () => {
		const { container } = renderInRow( { postId: 5, 'gatherpress/occurrence': occurrence }, { postId: 5 } );

		expect( container.textContent ).toContain( '2026-12-16 18:00 to 2026-12-16 19:00' );
	} );

	it( 'shows its own event\'s occurrence when the block names another event', () => {
		const { container } = renderInRow( { postId: 5, 'gatherpress/occurrence': occurrence }, { postId: 9 } );

		expect( container.textContent ).toContain( '2026-08-01 18:00 to 2026-08-01 20:00' );
	} );

	it( 'follows the row when its occurrence changes', () => {
		const { container, rerender } = renderInRow( { postId: 5, 'gatherpress/occurrence': occurrence } );

		rerender(
			<Edit
				attributes={ baseAttributes }
				setAttributes={ jest.fn() }
				context={ {
					postId: 5,
					'gatherpress/occurrence': {
						...occurrence,
						start: '2026-12-23 18:00:00',
						end: '2026-12-23 19:00:00',
					},
				} }
			/>,
		);

		expect( container.textContent ).toContain( '2026-12-23 18:00 to 2026-12-23 19:00' );
	} );
} );
