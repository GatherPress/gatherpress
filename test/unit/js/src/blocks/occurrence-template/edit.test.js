/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div data-testid="date" data-context={ JSON.stringify( value ) }>{ children }</div>
	),
	useBlockProps: () => ( { className: 'block-editor-block-list__block is-selected is-style-card', style: { color: 'red' } } ),
	useInnerBlocksProps: ( props ) => ( { ...props, 'data-testid': 'editable' } ),
	__experimentalUseBlockPreview: ( { props } ) => ( { ...props, 'data-testid': 'preview' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) => callback( () => ( { getBlocks: () => [] } ) ),
} ) );

/**
 * Internal dependencies
 */
import Edit, { getPreviewClassName } from '@src/blocks/occurrence-template/edit';

const date = ( day ) => ( { recurrence_id: `202701${ day }T190000`, timezone: 'UTC' } );
const renderEdit = ( eventDates ) => render( <Edit context={ { 'gatherpress/nearbyOccurrences': eventDates } } clientId="a" /> );

describe( 'Occurrence Template Edit', () => {
	it( 'edits the occurrence being viewed and previews the others in the same style', () => {
		renderEdit( { active: date( 12 ).recurrence_id, occurrences: [ date( 11 ), date( 12 ) ], postId: 5, postType: 'event' } );

		const [ first, second ] = screen.getAllByTestId( 'date' );

		expect( first.firstChild.dataset.testid ).toBe( 'preview' );
		expect( first.firstChild.className ).toBe( 'is-style-card' );
		expect( first.firstChild.style.color ).toBe( 'red' );
		expect( second.firstChild.dataset.testid ).toBe( 'editable' );
		expect( second.firstChild.className ).toContain( 'gatherpress--is-active' );
		expect( JSON.parse( first.dataset.context ) ).toEqual( {
			postId: 5,
			postType: 'event',
			'gatherpress/occurrence': { ...date( 11 ), post_id: 5 },
		} );
	} );

	it.each( [
		[ 'no event', undefined ],
		[ 'an event that does not repeat', { active: '', occurrences: [] } ],
		[ 'occurrences that failed to load', { postId: 5 } ],
	] )( 'shows sample rows with %s', ( label, eventDates ) => {
		renderEdit( eventDates );

		expect( screen.getAllByTestId( 'editable' ) ).toHaveLength( 1 );
		expect( screen.getAllByTestId( 'preview' ) ).toHaveLength( 2 );
	} );

	it( 'keeps only the classes that style the block', () => {
		expect(
			getPreviewClassName( 'block-editor-block-list__block wp-block is-hovered has-child-selected has-base-color is-style-card mine' ),
		).toBe( 'wp-block has-base-color is-style-card mine' );
	} );
} );
