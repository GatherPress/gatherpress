/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PatternPicker from '@src/components/PatternPicker';

jest.mock( '@wordpress/blocks', () => ( {
	createBlock: ( name, attributes, innerBlocks ) => ( { name, attributes, innerBlocks } ),
} ) );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockPreview: ( { blocks } ) => <output>{ JSON.stringify( blocks ) }</output>,
} ) );
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick } ) => <button onClick={ onClick }>{ children }</button>,
	Modal: ( { title, children, onRequestClose } ) => (
		<div role="dialog" aria-label={ title }>
			<button onClick={ onRequestClose }>Close</button>
			{ children }
		</div>
	),
	Placeholder: ( { label, instructions, children } ) => (
		<section aria-label={ label }>{ instructions }{ children }</section>
	),
} ) );

const patterns = [
	{
		name: 'grid',
		title: 'Grid',
		template: [ [ 'core/group', { layout: 'grid' }, [ [ 'core/paragraph' ] ] ] ],
	},
	{ name: 'list', title: 'List', template: [] },
];

const button = ( name ) => screen.getByRole( 'button', { name } );

describe( 'The pattern picker', () => {
	it( 'shows a preview of each pattern, and picks one', () => {
		const onPick = jest.fn();

		render( <PatternPicker label="RSVP" instructions="Choose one." patterns={ patterns } onPick={ onPick } /> );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();

		fireEvent.click( button( 'Choose' ) );
		expect( screen.getByRole( 'dialog', { name: 'Choose a pattern' } ) ).toBeTruthy();
		expect( JSON.parse( button( 'Grid' ).querySelector( 'output' ).textContent ) ).toEqual( [
			{
				name: 'core/group',
				attributes: { layout: 'grid' },
				innerBlocks: [ { name: 'core/paragraph', attributes: {}, innerBlocks: [] } ],
			},
		] );

		fireEvent.click( button( 'Grid' ) );
		expect( onPick ).toHaveBeenCalledWith( expect.objectContaining( { name: 'grid' } ) );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'closes without picking', () => {
		const onPick = jest.fn();

		render( <PatternPicker patterns={ patterns } onPick={ onPick } /> );
		fireEvent.click( button( 'Choose' ) );
		fireEvent.click( button( 'Close' ) );

		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( onPick ).not.toHaveBeenCalled();
	} );

	it( 'starts blank, unless the block has no use for that', () => {
		const onStartBlank = jest.fn();
		const { rerender } = render( <PatternPicker patterns={ patterns } onStartBlank={ onStartBlank } /> );

		fireEvent.click( button( 'Start blank' ) );
		expect( onStartBlank ).toHaveBeenCalled();

		rerender( <PatternPicker patterns={ patterns } showStartBlank={ false } /> );
		expect( screen.queryByRole( 'button', { name: 'Start blank' } ) ).toBeNull();
	} );

	it( "uses the block's own words", () => {
		render(
			<PatternPicker
				patterns={ patterns }
				chooseLabel="Pick a layout"
				startBlankLabel="Empty"
				modalTitle="Layouts"
			/>,
		);

		expect( button( 'Empty' ) ).toBeTruthy();
		fireEvent.click( button( 'Pick a layout' ) );
		expect( screen.getByRole( 'dialog', { name: 'Layouts' } ) ).toBeTruthy();
	} );
} );
