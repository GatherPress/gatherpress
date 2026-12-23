/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/panels/occurrence-override/event-image';

jest.mock( '@wordpress/data', () => ( { useDispatch: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick } ) => (
		<button type="button" onClick={ onClick }>
			{ children }
		</button>
	),
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
} ) );

const editPost = jest.fn();
const Control = applyFilters( 'editor.PostFeaturedImage', ( { label } ) => <p>{ label }</p> );
const eventImageButton = () => screen.queryByRole( 'button', { name: /^Use the featured image of the / } );

/**
 * Have the editor hold a post.
 *
 * @since TBD
 *
 * @param {number}           imageId The featured image picked in the editor.
 * @param {Object|undefined} series  An occurrence's event, as `gatherpress_series`.
 *
 * @return {void}
 */
const editing = ( imageId, series ) => {
	useSelect.mockImplementation( ( callback ) =>
		callback( () => ( {
			getCurrentPostAttribute: () => series,
			getEditedPostAttribute: () => imageId,
		} ) ),
	);
};

describe( "bringing back the event's featured image on an occurrence", () => {
	beforeEach( () => {
		editPost.mockReset();
		useDispatch.mockReturnValue( { editPost } );
	} );

	it( "picks the event's image, then goes away and keeps focus by the image", () => {
		editing( 0, { featured_media: 42 } );

		const { rerender } = render( <Control label="The image" /> );

		expect( eventImageButton() ).toHaveTextContent( 'Use the featured image of the event' );

		fireEvent.click( eventImageButton() );

		expect( editPost ).toHaveBeenCalledWith( { featured_media: 42 } );

		editing( 42, { featured_media: 42 } );
		rerender( <Control label="The image" /> );

		expect( eventImageButton() ).toBeNull();
		expect( document.activeElement ).toContainElement( screen.getByText( 'The image' ) );
		expect( document.body ).not.toHaveFocus();
	} );

	it( 'names the event as its post type does', () => {
		editing( 0, { featured_media: 42, singular_name: 'Production' } );
		render( <Control label="The image" /> );

		expect( eventImageButton() ).toHaveTextContent( 'Use the featured image of the production' );
	} );

	it.each( [
		[ 'the occurrence has its own image', 7, { featured_media: 42 } ],
		[ 'the event has no image', 0, { featured_media: 0 } ],
		[ 'the occurrence has lost its event', 0, null ],
		[ 'the post is not an occurrence', 0, undefined ],
	] )( 'offers nothing when %s', ( _, imageId, series ) => {
		editing( imageId, series );
		render( <Control label="The image" /> );

		expect( screen.getByText( 'The image' ) ).toBeInTheDocument();
		expect( eventImageButton() ).toBeNull();
	} );
} );
