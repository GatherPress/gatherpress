/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Autocomplete from '@src/components/Autocomplete';

/**
 * What the site has, by kind and name.
 *
 * @since TBD
 * @type {Object}
 */
let mockRecords;
const mockField = jest.fn();

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) =>
		callback( () => ( { getEntityRecords: ( kind, name ) => mockRecords[ `${ kind }/${ name }` ] } ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	FormTokenField: ( props ) => {
		mockField( props );

		return (
			<input
				aria-label={ props.label }
				disabled={ props.disabled }
				onChange={ ( event ) => props.onChange( [ ...props.value, event.target.value ] ) }
			/>
		);
	},
} ) );

const page = ( id, rendered ) => ( { id, slug: `page-${ id }`, title: { rendered } } );

/**
 * Shows the field.
 *
 * @since TBD
 *
 * @param {Object} fieldOptions The field's options.
 * @param {Array}  saved        The saved choices.
 * @param {Object} attrs        Other attributes.
 *
 * @return {HTMLElement} The field.
 */
const show = ( fieldOptions = {}, saved = [], attrs = {} ) => {
	const { container } = render(
		<Autocomplete
			attrs={ { name: 'setting', option: 'setting-id', value: JSON.stringify( saved ), fieldOptions, ...attrs } }
		/>,
	);

	return container;
};
const type = ( value ) => fireEvent.change( screen.getByRole( 'textbox' ), { target: { value } } );
const field = () => mockField.mock.lastCall[ 0 ];
const toSave = ( container ) => JSON.parse( container.querySelector( 'input[type="hidden"][name="setting"]' ).value );

beforeEach( () => {
	mockField.mockClear();
	mockRecords = {
		'postType/page': [ page( 6, 'What&#8217;s on &#038; where' ), page( 7, 'About' ), page( 8, '' ) ],
		'postType/post': [ page( 9, 'News' ) ],
		'root/user': [ { id: 1, slug: 'mia', name: 'Mia' } ],
	};
} );

describe( 'The setting that picks a page or people', () => {
	it( 'offers pages by their name as people read it, and saves the one picked', () => {
		const container = show( { type: 'page' } );

		expect( field().suggestions ).toEqual( [ 'What’s on & where', 'About' ] );

		type( 'What’s on & where' );
		expect( field().value ).toEqual( toSave( container ) );
		expect( toSave( container ) ).toEqual( [ { id: 6, slug: 'page-6', value: 'What’s on & where' } ] );
	} );

	it( 'keeps earlier choices, and reads one saved with its characters encoded', () => {
		const container = show( { type: 'page' }, [ { id: 6, slug: 'page-6', value: 'What&#8217;s on &#038; where' } ] );

		expect( field().value[ 0 ].value ).toBe( 'What’s on & where' );

		type( 'About' );
		expect( toSave( container ).map( ( { id } ) => id ) ).toEqual( [ 6, 7 ] );
	} );

	it( 'picks nothing for a name that is not there', () => {
		const container = show( { type: 'page' } );

		type( 'Nowhere' );
		type( 'constructor' );
		expect( toSave( container ) ).toEqual( [] );
	} );

	it( 'offers people, or posts when the setting names no type', () => {
		show( { type: 'user' } );
		expect( field().suggestions ).toEqual( [ 'Mia' ] );

		show();
		expect( field() ).toMatchObject( { suggestions: [ 'News' ], label: 'Select Posts' } );
	} );

	it( 'offers nothing until the list loads', () => {
		mockRecords = {};
		show( { type: 'page' } );

		expect( field().suggestions ).toEqual( [] );
	} );

	it( 'limits how many can be picked, and says so when that is one', () => {
		show( { type: 'page', label: 'Archive', limit: 1, max_suggestions: 5 } );

		expect( field() ).toMatchObject( { label: 'Archive', maxLength: 1, maxSuggestions: 5 } );
		expect( screen.getByText( 'Choose only one item.' ) ).toBeTruthy();
	} );

	it( 'cannot be changed where the network sets it, and still saves its value', () => {
		const saved = [ { id: 7, slug: 'page-7', value: 'About' } ];
		const container = show( { type: 'page' }, saved, { disabled: true } );

		expect( screen.getByRole( 'textbox' ).disabled ).toBe( true );
		expect( toSave( container ) ).toEqual( saved );
	} );
} );
