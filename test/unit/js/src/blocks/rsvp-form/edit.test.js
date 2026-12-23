/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-form/edit';

let mockNeverCloses;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: () => null,
	InnerBlocks: () => null,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: () => ( {} ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	SelectControl: ( { value, options, onChange } ) => (
		<select aria-label="Preview" value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>{ option.label }</option>
			) ) }
		</select>
	),
	ToolbarButton: () => null,
	ToolbarGroup: () => null,
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( {} ),
	useSelect: ( callback ) =>
		callback( () => ( { getBlocks: () => [], getBlock: () => null, getBlockParents: () => [], getEditedPostAttribute: () => ( {} ) } ) ),
} ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: jest.fn(), getBlockTypes: () => [] } ) );
jest.mock( '@wordpress/hooks', () => ( { applyFilters: ( name, value ) => value } ) );
jest.mock( '@src/blocks/rsvp-form/templates/standard-rsvp-form', () => [] );
jest.mock( '@src/components/WindowDateHelp', () => () => null );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: () => null,
	PatternChooserModal: () => null,
} ) );
jest.mock( '@src/helpers/occurrence-override', () => ( { getOccurrenceOverride: () => null } ) );
jest.mock( '@src/helpers/editor', () => ( {
	getEditorDocument: () => global.document,
	isInFSETemplate: () => false,
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: () => 'enabled' } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	getEventMeta: () => ( { enableRsvp: true, enableOpenRsvp: true } ),
	hasValidEventId: () => true,
	isOpenRsvpEnabled: () => true,
	isRsvpEnabledForEvent: () => true,
} ) );
jest.mock( '@src/supports/window-date', () => {
	const { useEffect } = require( '@wordpress/element' );

	return {
		WindowDateProvider: ( { preview } ) => <output>{ preview }</output>,
		useUnsetStates: () => ( { not_open_yet: false, closed: mockNeverCloses } ),
		useUnsetStateReset: ( unsetStates, current, reset ) =>
			useEffect( () => {
				if ( unsetStates[ current ] ) {
					reset();
				}
			} ),
	};
} );

describe( 'RSVP Form block edit', () => {
	const block = () => (
		<Edit
			attributes={ { patternPicked: true } }
			clientId="form"
			context={ { postId: 5 } }
			setAttributes={ jest.fn() }
		/>
	);

	beforeEach( () => {
		mockNeverCloses = false;
	} );

	it( 'tells its blocks which state is previewed, and leaves Closed when Closes is cleared', () => {
		const { rerender } = render( block() );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'default' );

		fireEvent.change( screen.getByLabelText( 'Preview' ), { target: { value: 'closed' } } );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'closed' );

		mockNeverCloses = true;
		rerender( block() );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'default' );
		expect( screen.queryByText( /^Closed/ ) ).not.toBeInTheDocument();
	} );
} );
