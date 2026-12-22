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
import LeadTimeControl from '@src/components/LeadTimeControl';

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
		__experimentalNumberControl: ( { label, value, onChange } ) => (
			<input aria-label={ label } type="number" value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
		),
	};
} );

describe( 'LeadTimeControl component', () => {
	const mockChange = jest.fn();
	const Field = ( { initial } ) => {
		const [ value, setValue ] = useState( initial );

		return (
			<LeadTimeControl
				label="Opens"
				unitLabel="Unit"
				help="Before it starts."
				value={ value }
				onChange={ ( next ) => {
					mockChange( next );
					setValue( next );
				} }
			/>
		);
	};

	it( 'shows the amount and unit, and saves changes to either', () => {
		render( <Field initial="P2W" /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( 2 );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( 'weeks' );
		expect( screen.getByText( 'Before it starts.' ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '1' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( 'P1W' );
		expect( screen.getByText( 'week' ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: 'hours' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( 'PT1H' );
	} );

	it( 'keeps the unit while there is no amount', () => {
		render( <Field initial="PT3H" /> );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '' );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( 'hours' );

		fireEvent.change( screen.getByLabelText( 'Unit' ), { target: { value: 'weeks' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( '' );

		fireEvent.change( screen.getByLabelText( 'Opens' ), { target: { value: '4' } } );
		expect( mockChange ).toHaveBeenLastCalledWith( 'P4W' );
	} );

	it( 'starts at days when there is none', () => {
		render( <Field initial="" /> );

		expect( screen.getByLabelText( 'Opens' ) ).toHaveValue( null );
		expect( screen.getByLabelText( 'Unit' ) ).toHaveValue( 'days' );
	} );
} );
