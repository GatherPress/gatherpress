/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

const mockControls = {};

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: () => ( { className: 'block-props' } ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	Placeholder: ( { label } ) => <p>{ label }</p>,
	TextControl: ( { label, onChange } ) => {
		mockControls[ label ] = onChange;
		return null;
	},
	RangeControl: ( { label, onChange } ) => {
		mockControls[ label ] = onChange;
		return null;
	},
} ) );

jest.mock( '@wordpress/icons', () => ( { mapMarker: 'icon' } ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/events-map/edit';

describe( 'events-map edit', () => {
	it( 'renders a placeholder and writes every setting back', () => {
		const setAttributes = jest.fn();
		const { getByText } = render(
			<Edit
				attributes={ {
					latitude: '',
					longitude: '',
					numberOfEvents: 10,
					height: 400,
				} }
				setAttributes={ setAttributes }
			/>,
		);

		expect( getByText( 'Events Map' ) ).toBeTruthy();

		mockControls[ 'Default latitude' ]( '52.5' );
		mockControls[ 'Default longitude' ]( '13.4' );
		mockControls[ 'Number of events' ]( 20 );
		mockControls[ 'Map height (px)' ]( 500 );

		expect( setAttributes.mock.calls ).toEqual( [
			[ { latitude: '52.5' } ],
			[ { longitude: '13.4' } ],
			[ { numberOfEvents: 20 } ],
			[ { height: 500 } ],
		] );
	} );
} );
