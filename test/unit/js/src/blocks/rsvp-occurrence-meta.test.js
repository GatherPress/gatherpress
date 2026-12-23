/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { getEventMeta } from '@src/helpers/event';
import RsvpEdit from '@src/blocks/rsvp/edit';
import RsvpCountEdit from '@src/blocks/rsvp-count/edit';
import RsvpFormEdit from '@src/blocks/rsvp-form/edit';
import RsvpResponseEdit from '@src/blocks/rsvp-response/edit';

jest.mock( '@wordpress/data', () => {
	// Every selector returns nothing but a block's inner blocks, so each block renders its empty state.
	const select = new Proxy(
		{},
		{
			get: ( target, name ) =>
				'getBlocks' === name ? () => [] : () => undefined,
		},
	);

	return {
		select: () => select,
		dispatch: () => new Proxy( {}, { get: () => () => {} } ),
		useSelect: ( callback ) =>
			'function' === typeof callback ? callback( () => select ) : select,
		useDispatch: () => new Proxy( {}, { get: () => () => {} } ),
	};
} );
jest.mock( '@wordpress/block-editor', () => {
	const Stub = ( { children } ) => children ?? null;

	return {
		BlockControls: Stub,
		InnerBlocks: Object.assign( Stub, { Content: Stub } ),
		InspectorControls: Stub,
		useBlockProps: () => ( {} ),
		useInnerBlocksProps: ( props ) => props,
		store: 'core/block-editor',
	};
} );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
jest.mock( '@wordpress/blocks', () => ( {
	createBlock: () => ( {} ),
	getBlockTypes: () => [],
	serialize: () => '',
} ) );
jest.mock(
	'@wordpress/components',
	() => new Proxy( {}, { get: () => () => null } ),
);
jest.mock( '@wordpress/api-fetch', () => jest.fn( () => new Promise( () => {} ) ) );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: () => null,
	PatternChooserModal: () => null,
} ) );
jest.mock( '@src/blocks/rsvp-response/rsvp-manager', () => () => null );
jest.mock( '@src/helpers/event', () => ( {
	...jest.requireActual( '@src/helpers/event' ),
	getEventMeta: jest.fn( () => ( {} ) ),
	usePostTypeSupports: () => true,
} ) );

const occurrence = {
	post_id: 10,
	recurrence_id: '20990112T190000',
	override: { meta: { gatherpress_guest_limit: 0 } },
};

describe( "RSVP blocks pass their row's occurrence to getEventMeta", () => {
	afterEach( () => getEventMeta.mockClear() );

	it.each( [
		[ 'RSVP', RsvpEdit ],
		[ 'RSVP Count', RsvpCountEdit ],
		[ 'RSVP Form', RsvpFormEdit ],
		[ 'RSVP Response', RsvpResponseEdit ],
	] )( '%s', ( name, Edit ) => {
		render(
			<Edit
				attributes={ { singularLabel: '%d', pluralLabel: '%d' } }
				setAttributes={ () => {} }
				clientId="block"
				context={ {
					postId: 10,
					postType: 'gatherpress_event',
					queryId: 1,
					'gatherpress/occurrence': occurrence,
				} }
			/>,
		);

		expect( getEventMeta ).toHaveBeenCalledWith(
			expect.any( Function ),
			10,
			expect.anything(),
			{ gatherpress_guest_limit: 0 },
			occurrence,
		);
	} );
} );
