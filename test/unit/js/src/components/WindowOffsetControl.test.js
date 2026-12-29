/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import WindowOffsetControl from '@src/components/WindowOffsetControl';
import { printConfig } from '../../print-config';

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) => ( {
		rsvpWindowUnits: [
			{ hours: 1, name: 'Hours' },
			{ hours: 24, name: 'Days' },
			{ hours: 168, name: 'Weeks' },
			{ hours: 336, name: 'Fortnights' },
		],
		defaultRsvpWindowUnit: 24,
	}[ key ] ),
} ) );

jest.mock( '@wordpress/components', () => {
	const BaseControl = ( { children, help } ) => <div>{ children }<p>{ help }</p></div>;
	BaseControl.VisualLabel = ( { children } ) => <legend>{ children }</legend>;

	return {
		BaseControl,
		Flex: ( { children } ) => <div>{ children }</div>,
		FlexBlock: ( { children } ) => <div>{ children }</div>,
		FlexItem: ( { children } ) => <div>{ children }</div>,
		SelectControl: ( { label, value, options, onChange } ) => (
			<select aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>{ option.label }</option>
				) ) }
			</select>
		),
		__experimentalNumberControl: ( { label, max, value, onChange } ) => (
			<input aria-label={ label } type="number" max={ max } value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
		),
	};
} );

describe( 'WindowOffsetControl component', () => {
	const mockChange = jest.fn();
	const Field = ( { initial, min } ) => {
		const [ value, setValue ] = useState( initial );

		return (
			<WindowOffsetControl
				label="Opens"
				unitLabel="Unit"
				help="Before it starts."
				value={ value }
				min={ min }
				onChange={ ( next ) => {
					mockChange( next );
					setValue( next );
				} }
			/>
		);
	};

	it( 'stops at the largest amount the server sends', () => {
		printConfig( { rsvpWindowMaxAmount: 50 } );
		render( <Field initial="2*24" /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveAttribute( 'max', '50' );
	} );

	it( 'shows the amount and unit, and saves changes to either', () => {
		render( <Field initial="2*168" /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( 2 );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( '168' );
		expect( screen.getByText( 'Before it starts.' ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '1' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '1*168' );

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: '1' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '1*1' );
	} );

	it( 'keeps the unit while there is no amount', () => {
		render( <Field initial="3*1" /> );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '' );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( '1' );

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: '168' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '' );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '4' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '4*168' );

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: '336' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '4*336' );
		expect( screen.getByText( 'Fortnights' ) ).toBeInTheDocument();
	} );

	it( 'keeps an amount of 0 when its unit changes, where 0 is allowed', () => {
		render( <Field initial="0*24" min={ 0 } /> );

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: '168' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '0*168' );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '' } } );
		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: '1' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '' );
	} );

	it( 'starts at days when there is none', () => {
		render( <Field initial="" /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( null );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( '24' );
	} );
} );
