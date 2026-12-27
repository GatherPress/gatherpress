/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/add-to-calendar/edit';

/**
 * Whether the block is in a template.
 *
 * @since TBD
 * @type {boolean}
 */
let mockIsTemplate;

jest.mock( '@wordpress/data', () => ( { useSelect: ( callback ) => callback() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => <div data-testid="context" data-post={ value.postId }>{ children }</div>,
	InnerBlocks: () => <p>Calendars</p>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'add-to-calendar' } ),
} ) );
jest.mock( '@src/blocks/add-to-calendar/template', () => [] );
jest.mock( '@src/helpers/editor', () => ( { isInFSETemplate: () => mockIsTemplate } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.5,
	hasValidEventId: ( select, postId ) => [ 10, 20 ].includes( postId ),
	usePostTypeSupports: ( support, postType ) => 'gatherpress_event' === postType,
} ) );

describe( 'Add to Calendar block', () => {
	beforeEach( () => {
		mockIsTemplate = false;
	} );

	it.each( [
		[ 'in an event', {}, { postId: 10, postType: 'gatherpress_event' }, 1 ],
		[ 'in a Query Loop row', {}, { postId: 10, postType: 'gatherpress_event', queryId: 1 }, 1 ],
		[ 'on a page, set to an event', { postId: 20 }, { postId: 3, postType: 'page' }, 1 ],
		[ 'on a page', {}, { postId: 3, postType: 'page' }, 0.5 ],
		[ "set to an event that doesn't exist", { postId: 404 }, { postId: 10, postType: 'gatherpress_event' }, 0.5 ],
		[ 'without a context', undefined, undefined, 0.5 ],
	] )( 'is dimmed without an event to add: %s', ( place, attributes, context, opacity ) => {
		render( <Edit attributes={ attributes } context={ context } /> );

		expect( screen.getByTestId( 'add-to-calendar' ) ).toHaveStyle( { opacity } );
	} );

	it( "isn't dimmed in a template", () => {
		mockIsTemplate = true;
		render( <Edit attributes={ {} } context={ {} } /> );

		expect( screen.getByTestId( 'add-to-calendar' ) ).toHaveStyle( { opacity: 1 } );
	} );

	it( 'gives its blocks the event it is set to, and otherwise leaves them theirs', () => {
		const context = { postId: 10, postType: 'gatherpress_event', queryId: 1 };
		const { rerender } = render( <Edit attributes={ { postId: 20 } } context={ context } /> );

		expect( screen.getByTestId( 'context' ) ).toHaveAttribute( 'data-post', '20' );

		rerender( <Edit attributes={ {} } context={ context } /> );
		expect( screen.queryByTestId( 'context' ) ).toBeNull();
		expect( screen.getByText( 'Calendars' ) ).toBeInTheDocument();
	} );
} );
