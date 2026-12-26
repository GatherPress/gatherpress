/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

const mockUpdate = jest.fn();
let mockControlProps;
let mockEditor;

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: ( callback ) => callback( () => mockEditor ),
	useDispatch: () => ( { updateBlockAttributes: mockUpdate } ),
} ) );
jest.mock( '@src/variations/core/query/components', () => ( {
	ShadowSourceFilterControls: ( props ) => {
		mockControlProps = props;
		return <p>Filter by current venue</p>;
	},
} ) );
jest.mock( '@src/blocks/calendar/hooks/use-event-post-types', () => ( {
	useEventPostTypes: () => [ { slug: 'gatherpress_event' } ],
} ) );

/**
 * Internal dependencies
 */
import { ShadowSourceFilterControls } from '@src/blocks/calendar/panels/shadow-source-filter-controls';

const QUERY = { attributes: { query: { postType: 'gatherpress_event' } } };
const shown = ( props ) => {
	const { container, unmount } = render( <ShadowSourceFilterControls clientId="calendar" { ...props } /> );
	const text = container.textContent;

	unmount();

	return text;
};

describe( 'ShadowSourceFilterControls', () => {
	beforeEach( () => {
		mockUpdate.mockClear();
		mockControlProps = undefined;
		mockEditor = { getBlockParentsByBlockName: () => [ 'outer', 'query' ], getBlock: () => QUERY };
	} );

	it( 'shows only when the calendar follows a post in a Query Loop', () => {
		expect( shown() ).toBe( '' );
		expect( shown( { dateRangeSource: 'selected' } ) ).toBe( '' );
		expect( shown( { dateRangeSource: 'selected', postId: 5 } ) ).toBe( 'Filter by current venue' );
		expect( shown( { dateRangeSource: 'context' } ) ).toBe( 'Filter by current venue' );

		mockEditor.getBlock = () => null;
		expect( shown( { dateRangeSource: 'context' } ) ).toBe( '' );

		mockEditor.getBlockParentsByBlockName = () => [];
		expect( shown( { dateRangeSource: 'context' } ) ).toBe( '' );
	} );

	it( 'changes the closest Query Loop', () => {
		shown( { dateRangeSource: 'context', context: { postId: 9, postType: 'gatherpress_venue' } } );

		expect( mockControlProps.attributes ).toBe( QUERY.attributes );
		expect( mockControlProps.context ).toEqual( { postId: 9, postType: 'gatherpress_venue' } );

		mockControlProps.setAttributes( { query: { shadow_filter: true } } );
		expect( mockUpdate ).toHaveBeenCalledWith( 'query', { query: { shadow_filter: true } } );
	} );

	it( 'takes a chosen event as the source, not the post being edited', () => {
		const context = { postId: 9, postType: 'gatherpress_venue' };

		shown( { dateRangeSource: 'selected', postId: 5, context } );
		expect( mockControlProps.context ).toEqual( { postId: 5, postType: 'gatherpress_event' } );

		shown( { dateRangeSource: 'selected', postId: 5, sourcePostType: 'session', context } );
		expect( mockControlProps.context ).toEqual( { postId: 5, postType: 'session' } );
	} );
} );
