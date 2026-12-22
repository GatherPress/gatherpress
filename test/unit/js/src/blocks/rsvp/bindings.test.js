/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock( '@wordpress/blocks', () => ( {
	registerBlockBindingsSource: jest.fn(),
} ) );

jest.mock( '@wordpress/hooks', () => ( {
	addFilter: jest.fn(),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <div>{ children }</div>,
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	SelectControl: ( { label, value, options, onChange } ) => (
		<select
			aria-label={ label }
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	),
} ) );

/**
 * WordPress dependencies
 */
import { registerBlockBindingsSource } from '@wordpress/blocks';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/blocks/rsvp/bindings';

describe( 'RSVP window binding', () => {
	const source = registerBlockBindingsSource.mock.calls[ 0 ][ 0 ];
	const BlockEdit = addFilter.mock.calls[ 0 ][ 2 ]( () => <p>Block</p> );

	it( 'shows a placeholder for each bound attribute', () => {
		expect( source.name ).toBe( 'gatherpress/rsvp-window' );
		expect(
			source.getValues( {
				bindings: {
					content: { args: { key: 'opens_date' } },
					text: {},
				},
			} ),
		).toEqual( { content: '[date]', text: 'RSVPs open on [date].' } );
	} );

	it( 'offers the choice only on a block bound to it', () => {
		render( <BlockEdit attributes={ {} } /> );

		expect( screen.getByText( 'Block' ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Text' ) ).not.toBeInTheDocument();
	} );

	it( 'switches to the date and keeps the rest of the metadata', () => {
		const setAttributes = jest.fn();
		const content = { source: 'gatherpress/rsvp-window' };

		render(
			<BlockEdit
				attributes={ { metadata: { name: 'Opening', bindings: { content } } } }
				setAttributes={ setAttributes }
			/>,
		);

		expect( screen.getByLabelText( 'Text' ) ).toHaveValue( 'opens_message' );
		fireEvent.change( screen.getByLabelText( 'Text' ), { target: { value: 'opens_date' } } );

		expect( setAttributes ).toHaveBeenCalledWith( {
			metadata: {
				name: 'Opening',
				bindings: { content: { ...content, args: { key: 'opens_date' } } },
			},
		} );
	} );
} );
